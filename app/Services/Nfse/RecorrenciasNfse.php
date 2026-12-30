<?php

namespace App\Services\Nfse;

use App\Models\DocumentoFiscal;
use App\Models\DocumentoFiscalColeta;
use App\Models\Empresa;
use App\Models\Nfse\Configuracao;
use App\Models\Nfse\Faturamento;
use App\Models\Nfse\Lote;
use App\Models\Nfse\Nota;
use App\Models\Nfse\Recorrencia;
use App\Models\Nfse\RecorrenciaConciliacao;
use App\Models\Nfse\RecorrenciaPausa;
use App\Models\Nfse\RecorrenciaReajuste;
use App\Models\Nfse\Servico;
use App\Models\Nfse\Tomador;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RecorrenciasNfse
{
    public const LIMITE = 200;

    /**
     * Notas por faturamento. Acima do tamanho de um lote (BLOCO), a emissão segue em blocos
     * persistidos, um após o outro. Medido localmente: prévia de 1.000 contratos em 13 consultas (~0,2 s), mas preparar
     * 1.000 notas segura a empresa por ~11 s; 500 (~5,6 s) é o volume liberado até homologar volumes reais.
     */
    public const LIMITE_FATURAMENTO = 500;

    /** Contratos vigentes que a lista do mês mostra: a prévia faz consultas agrupadas, sem custo por contrato. */
    public const LIMITE_VIGENTES = 1000;

    public const BLOCO = ConferenciaNfse::LIMITE;

    /** Grupos que o usuário vê na lista de faturamento; a situação detalhada aparece como texto da linha. */
    public const GRUPOS = ['emitir' => 'Para emitir', 'atencao' => 'Precisa de atenção', 'andamento' => 'Em andamento', 'faturado' => 'Faturado', 'fora' => 'Fora deste mês'];

    private const GRUPO_DA_SITUACAO = [
        'pendente' => 'emitir', 'rascunho' => 'emitir', 'preparada' => 'emitir',
        'emitindo' => 'andamento', 'faturada' => 'faturado', 'faturada_fora' => 'faturado',
        'incerta' => 'atencao', 'erro' => 'atencao', 'cadastro' => 'atencao', 'duplicidade' => 'atencao',
        'pausada' => 'fora', 'descartada' => 'fora', 'cancelada' => 'fora',
    ];

    public function __construct(private PreparacaoNfse $preparo) {}

    public function cadastrar(int $empresaId, array $dados): Recorrencia
    {
        $empresa = $this->preparo->empresa($empresaId);
        $dados['referencia'] = trim((string) ($dados['referencia'] ?? ''));
        $v = Validator::make($dados, [
            'referencia' => 'nullable|string|max:100',
            'rotulo' => 'nullable|string|max:80',
            'tomador_id' => 'required|integer|min:1',
            'servico_id' => 'required|integer|min:1',
            'inicio' => 'required|date_format:Y-m',
            'fim' => 'nullable|date_format:Y-m|after_or_equal:inicio',
            'dia' => 'required|integer|min:1|max:31',
            ...$this->regrasPreco(),
        ])->validate();
        $inicio = $this->mes($v['inicio'])->toDateString();
        $fim = filled($v['fim'] ?? null) ? $this->mes($v['fim'])->toDateString() : null;
        return DB::transaction(function () use ($empresa, $v, $inicio, $fim) {
            $empresa = $this->bloquear($empresa);
            $tomador = Tomador::daEmpresa($empresa)->where('ativo', true)->lockForUpdate()->findOrFail($v['tomador_id']);
            $servico = Servico::daEmpresa($empresa)->where('ativo', true)->lockForUpdate()->findOrFail($v['servico_id']);
            $referencia = filled($v['referencia'] ?? null) ? $v['referencia'] : $this->referenciaLivre($empresa, $tomador->nome.' — '.(filled($v['rotulo'] ?? null) ? $v['rotulo'] : $servico->nome));
            if (Recorrencia::daEmpresa($empresa)->where('referencia', $referencia)->lockForUpdate()->first()) {
                $this->falhar('Já existe um contrato com esta referência.');
            }
            $r = new Recorrencia([
                'referencia' => $referencia, 'tomador_id' => $v['tomador_id'], 'servico_id' => $v['servico_id'],
                'inicio' => $inicio, 'fim' => $fim, 'dia' => $v['dia'],
            ]);
            $this->gravar($empresa, $r);
            $this->novoPreco($empresa, $r, $inicio, $v);
            return $r;
        });
    }

    private function referenciaLivre(Empresa $empresa, string $base): string
    {
        $base = Str::limit(trim($base), 90, '');
        $existentes = Recorrencia::daEmpresa($empresa)->where('referencia', 'like', str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $base).'%')
            ->lockForUpdate()->pluck('referencia')->map(fn ($r) => mb_strtolower($r))->all();
        $referencia = $base;
        for ($n = 2; in_array(mb_strtolower($referencia), $existentes, true); $n++) {
            $referencia = $base.' ('.$n.')';
        }

        return $referencia;
    }

    public function reajustar(int $empresaId, int $id, string $mes, array $dados): void
    {
        $empresa = $this->preparo->empresa($empresaId);
        $vigencia = $this->mes($mes)->toDateString();
        $v = Validator::make($dados, $this->regrasPreco())->validate();
        DB::transaction(function () use ($empresa, $id, $vigencia, $v) {
            $empresa = $this->bloquear($empresa);
            $r = Recorrencia::daEmpresa($empresa)->lockForUpdate()->findOrFail($id);
            $this->validarVigencia($r, $vigencia);
            if (RecorrenciaReajuste::daEmpresa($empresa)->where('recorrencia_id', $id)->where('vigencia', $vigencia)->lockForUpdate()->first()) {
                $this->falhar('Já existe uma condição de preço para esta competência. Não é possível sobrescrever o histórico.');
            }
            $this->novoPreco($empresa, $r, $vigencia, $v);
        });
    }

    public function pausar(int $empresaId, int $id, string $mes, bool $pausada): void
    {
        $empresa = $this->preparo->empresa($empresaId);
        $competencia = $this->mes($mes)->toDateString();
        DB::transaction(function () use ($empresa, $id, $competencia, $pausada) {
            $empresa = $this->bloquear($empresa);
            $r = Recorrencia::daEmpresa($empresa)->lockForUpdate()->findOrFail($id);
            $this->validarVigencia($r, $competencia);
            if (Nota::daEmpresa($empresa)->where('recorrencia_id', $id)->where('recorrencia_competencia', $competencia)->lockForUpdate()->first()) {
                $this->falhar('Esta competência já tem histórico de nota. Use a central de conferência.');
            }
            $pausa = RecorrenciaPausa::daEmpresa($empresa)->where('recorrencia_id', $id)->where('competencia', $competencia)->lockForUpdate()->first()
                ?? new RecorrenciaPausa(['recorrencia_id' => $id, 'competencia' => $competencia]);
            $pausa->pausada = $pausada;
            $this->gravar($empresa, $pausa);
        });
    }

    public function encerrar(int $empresaId, int $id, string $mes): void
    {
        $empresa = $this->preparo->empresa($empresaId);
        $fim = $this->mes($mes)->toDateString();
        DB::transaction(function () use ($empresa, $id, $fim) {
            $empresa = $this->bloquear($empresa);
            $r = Recorrencia::daEmpresa($empresa)->lockForUpdate()->findOrFail($id);
            $this->validarVigencia($r, $fim);
            if (Nota::daEmpresa($empresa)->where('recorrencia_id', $id)->where('recorrencia_competencia', '>', $fim)->lockForUpdate()->first()) {
                $this->falhar('Existem notas posteriores ao encerramento informado.');
            }
            $r->fim = $fim;
            $r->save();
        });
    }

    public function previa(int $empresaId, string $mes): array
    {
        return $this->montarPrevia($this->preparo->empresa($empresaId), $this->mes($mes), false);
    }

    public function gerar(int $empresaId, string $mes, string $conferencia): int
    {
        $empresa = $this->preparo->empresa($empresaId);
        $inicio = $this->mes($mes);
        return DB::transaction(function () use ($empresa, $inicio, $conferencia) {
            $empresa = $this->bloquear($empresa);
            $previa = $this->montarPrevia($empresa, $inicio, true);
            if (! hash_equals($previa['conferencia'], $conferencia) || $previa['aptas'] === 0) {
                $this->falhar('A previsão mudou ou não há itens aptos. Confira novamente.');
            }
            foreach ($previa['linhas'] as $linha) {
                if ($linha['status'] === 'apta') {
                    $this->notaDaOcorrencia($empresa, $inicio, $linha);
                }
            }
            return $previa['aptas'];
        });
    }

    /**
     * Garante a nota de cada contrato selecionado (cria o rascunho quando ainda não existe) e separa o que
     * pode ser emitido do que precisa de atenção. Não transmite nada: devolve o resumo para a confirmação.
     *
     * @param  array<int, string>  $selecao  ID do contrato => hash da linha exibida ao usuário
     */
    public function prepararFaturamento(int $empresaId, string $mes, array $selecao): array
    {
        abort_unless($this->preparo->podeEmitir(), 403);
        $empresa = $this->preparo->empresaEmissora($empresaId);
        $inicio = $this->mes($mes);
        Validator::make(['ids' => array_keys($selecao), 'hashes' => array_values($selecao)], [
            'ids' => 'required|array|min:1|max:'.self::LIMITE_FATURAMENTO, 'ids.*' => 'integer|min:1', 'hashes.*' => 'required|string|size:64',
        ], ['ids.required' => 'Selecione ao menos um contrato para emitir.',
            'ids.max' => 'Selecione até '.number_format(self::LIMITE_FATURAMENTO, 0, ',', '.').' contratos por vez.'])->validate();

        return DB::transaction(function () use ($empresa, $inicio, $selecao) {
            $empresa = $this->bloquear($empresa);
            $this->exigirSemFaturamentoAtivo($empresa);
            $linhas = collect($this->montarPrevia($empresa, $inicio, true)['linhas'])->keyBy('id');
            $mudaram = collect($selecao)->filter(fn ($hash, $id) => ! $linhas->has($id)
                || ! hash_equals($linhas->get($id)['hash'], (string) $hash) || $linhas->get($id)['grupo'] !== 'emitir');
            if ($mudaram->isNotEmpty()) {
                $referencias = $mudaram->keys()->map(fn ($id) => $linhas->get($id)['referencia'] ?? 'contrato #'.$id)->take(5)->implode(', ');
                $this->falhar('A situação de '.$referencias.($mudaram->count() > 5 ? ' e outros' : '').' mudou desde que a lista foi aberta. Confira a lista atualizada e emita novamente.');
            }
            $conferencia = app(ConferenciaNfse::class);
            $itens = $pendencias = [];
            foreach (array_keys($selecao) as $id) {
                $linha = $linhas->get($id);
                $resumo = ['recorrencia_id' => $linha['id'], 'referencia' => $linha['referencia'], 'tomador' => $linha['tomador'], 'servico' => $linha['servico']];
                try {
                    $nota = DB::transaction(fn () => $this->notaDaOcorrencia($empresa, $inicio, $linha));
                } catch (ValidationException $e) {
                    $pendencias[] = $resumo + ['motivo' => (string) collect($e->errors())->flatten()->first()];
                    continue;
                }
                $alertas = $nota->status === 'rascunho' ? $conferencia->alertas($empresa, $nota, true) : [];
                if ($alertas !== []) {
                    $pendencias[] = $resumo + ['motivo' => implode('; ', $alertas).'. Revise a nota antes de emitir.'];
                    continue;
                }
                $itens[] = $resumo + ['nota_id' => $nota->id, 'versao' => (int) $nota->versao, 'preparada' => $nota->status === 'em_lote', 'valor' => (string) $nota->valor];
            }

            return ['mes' => $inicio->format('Y-m'), 'itens' => $itens, 'pendencias' => $pendencias,
                'total' => ConferenciaNfse::total(array_map(fn ($i) => (object) $i, $itens))];
        });
    }

    /**
     * Emite exatamente as notas confirmadas: prepara o lote interno (ou reúne as já conferidas) e inicia a
     * transmissão na mesma transação. Qualquer alteração desde a confirmação cancela a operação inteira.
     * Acima de um lote, grava o faturamento em blocos e inicia o primeiro; os demais seguem por continuarFaturamento().
     *
     * @param  array<int, array{nota_id: int, versao: int, preparada: bool}>  $itens
     */
    public function emitirFaturamento(int $empresaId, string $mes, array $itens): int
    {
        abort_unless($this->preparo->podeEmitir(), 403);
        $empresa = $this->preparo->empresaEmissora($empresaId);
        $inicio = $this->mes($mes);
        Validator::make(['itens' => $itens], [
            'itens' => 'required|array|min:1|max:'.self::LIMITE_FATURAMENTO, 'itens.*.nota_id' => 'required|integer|min:1',
            'itens.*.versao' => 'required|integer|min:1', 'itens.*.preparada' => 'required|boolean',
        ])->validate();
        $itens = array_values(array_map(fn ($i) => ['nota_id' => (int) $i['nota_id'], 'versao' => (int) $i['versao'], 'preparada' => (bool) $i['preparada']], $itens));
        [$rascunhos, $preparadas] = $this->versoes($itens);

        return DB::transaction(function () use ($empresa, $inicio, $itens, $rascunhos, $preparadas) {
            $empresa = $this->bloquear($empresa);
            $this->exigirSemFaturamentoAtivo($empresa);
            if (Lote::daEmpresa($empresa)->where('status', 'emitindo')->lockForUpdate()->exists()) {
                $this->falhar('Já existe uma emissão em andamento nesta empresa. Aguarde a conclusão para emitir novas notas.');
            }
            $ids = [...array_keys($rascunhos), ...array_keys($preparadas)];
            $notas = Nota::daEmpresa($empresa)->whereIn('id', $ids)->whereNotNull('recorrencia_id')
                ->where('recorrencia_competencia', $inicio->toDateString())->lockForUpdate()->get();
            $conferencia = app(ConferenciaNfse::class);
            // A lista é refeita sob lock: pausa, nota do acervo ou outra mudança desde a confirmação impede a emissão.
            $aptas = collect($this->montarPrevia($empresa, $inicio, true)['linhas'])->where('grupo', 'emitir')->pluck('nota_id')->filter()->flip();
            if ($notas->count() !== count($ids) || $notas->contains(fn ($n) => ! $aptas->has($n->id))
                || $notas->contains(fn ($n) => $n->status === 'rascunho' && $conferencia->alertas($empresa, $n, true) !== [])) {
                $this->falhar('As notas mudaram desde a confirmação. Confira a lista atualizada e emita novamente.');
            }
            if (count($itens) <= self::BLOCO) {
                return $this->iniciarBloco($empresa, $inicio, $rascunhos, $preparadas);
            }
            $blocos = array_map(fn ($parte) => ['itens' => $parte, 'lote_id' => null, 'status' => 'aguardando', 'pendencias' => []], array_chunk($itens, self::BLOCO));
            [$primeirosRascunhos, $primeirasPreparadas] = $this->versoes($blocos[0]['itens']);
            $loteId = $this->iniciarBloco($empresa, $inicio, $primeirosRascunhos, $primeirasPreparadas);
            $blocos[0] = ['lote_id' => $loteId, 'status' => 'emitindo'] + $blocos[0];
            $this->gravar($empresa, new Faturamento(['competencia' => $inicio->toDateString(), 'status' => Faturamento::ANDAMENTO,
                'quantidade' => count($itens), 'blocos' => $blocos]));

            return $loteId;
        });
    }

    /** @return array{0: array<int, int>, 1: array<int, int>} versões dos rascunhos e das notas já preparadas */
    private function versoes(array $itens): array
    {
        $versoes = fn (bool $preparada) => collect($itens)->where('preparada', $preparada)->mapWithKeys(fn ($i) => [(int) $i['nota_id'] => (int) $i['versao']])->all();

        return [$versoes(false), $versoes(true)];
    }

    /** Prepara o lote interno só com estas notas (ou reúne as já conferidas) e inicia a transmissão. */
    private function iniciarBloco(Empresa $empresa, CarbonImmutable $inicio, array $rascunhos, array $preparadas): int
    {
        $conferencia = app(ConferenciaNfse::class);
        $lote = $rascunhos === [] ? null : $conferencia->prepararLote($empresa->id, $inicio->format('Y-m'), $rascunhos, '');
        if ($preparadas !== []) {
            $todas = $preparadas;
            if ($lote) {
                foreach (Nota::daEmpresa($empresa)->where('lote_id', $lote->id)->get(['id', 'versao']) as $nota) {
                    $todas[$nota->id] = (int) $nota->versao;
                }
            }
            $lote = $conferencia->reunirPreparadas($empresa->id, $todas);
        }
        app(EmissaoLoteNfse::class)->iniciar($empresa->id, $lote->id);

        return $lote->id;
    }

    private function exigirSemFaturamentoAtivo(Empresa $empresa): void
    {
        if (Faturamento::daEmpresa($empresa)->whereIn('status', Faturamento::ATIVOS)->lockForUpdate()->exists()) {
            $this->falhar('Há um faturamento em blocos em andamento nesta empresa. Continue ou encerre esse faturamento antes de emitir novas notas.');
        }
    }

    /**
     * Segue o faturamento em blocos: quando o lote do bloco atual termina, confere de novo as notas do próximo e o inicia.
     * Para em interrupção do portal ou do canal até o usuário decidir; nota alterada ou já emitida fica de fora, como pendência.
     * Chamado pela tela enquanto o usuário acompanha; nada é iniciado em segundo plano sem uma sessão com permissão de emitir.
     *
     * @return string|null emitindo, aguardando (outra emissão na empresa), interrompido, concluido ou null sem faturamento ativo
     */
    public function continuarFaturamento(int $empresaId, bool $aposInterrupcao = false): ?string
    {
        abort_unless($this->preparo->podeEmitir(), 403);
        $empresa = $this->preparo->empresaEmissora($empresaId);

        return DB::transaction(function () use ($empresa, $aposInterrupcao) {
            $empresa = $this->bloquear($empresa);
            $faturamento = Faturamento::daEmpresa($empresa)->whereIn('status', Faturamento::ATIVOS)->lockForUpdate()->first();
            if (! $faturamento) {
                return null;
            }
            $blocos = $faturamento->blocos;
            $atual = array_search('emitindo', array_column($blocos, 'status'), true);
            if ($atual !== false) {
                $lote = Lote::daEmpresa($empresa)->lockForUpdate()->find($blocos[$atual]['lote_id']);
                if ($lote?->status === 'emitindo') {
                    return 'emitindo';
                }
                $blocos[$atual]['status'] = match ($lote?->status) {
                    'concluido' => 'concluido',
                    'interrompido' => 'interrompido',
                    default => 'com_pendencias',
                };
                if ($blocos[$atual]['status'] === 'interrompido') {
                    $faturamento->update(['blocos' => $blocos, 'status' => Faturamento::INTERROMPIDO]);

                    return 'interrompido';
                }
            }
            if ($faturamento->status === Faturamento::INTERROMPIDO && ! $aposInterrupcao) {
                $faturamento->update(['blocos' => $blocos]);

                return 'interrompido';
            }
            if (Lote::daEmpresa($empresa)->where('status', 'emitindo')->lockForUpdate()->exists()) {
                $faturamento->update(['blocos' => $blocos]);

                return 'aguardando';
            }
            $inicio = CarbonImmutable::parse($faturamento->competencia)->startOfMonth();
            $aptas = collect($this->montarPrevia($empresa, $inicio, true)['linhas'])->where('grupo', 'emitir')->pluck('nota_id')->filter()->flip();
            foreach ($blocos as $k => $bloco) {
                if ($bloco['status'] !== 'aguardando') {
                    continue;
                }
                [$validos, $pendencias] = $this->conferirBloco($empresa, $inicio, $bloco['itens'], $aptas);
                $blocos[$k]['pendencias'] = $pendencias;
                if ($validos === []) {
                    $blocos[$k]['status'] = 'descartado';

                    continue;
                }
                [$rascunhos, $preparadas] = $this->versoes($validos);
                try {
                    $loteId = DB::transaction(fn () => $this->iniciarBloco($empresa, $inicio, $rascunhos, $preparadas));
                } catch (ValidationException $e) {
                    $blocos[$k]['status'] = 'interrompido';
                    $blocos[$k]['motivo'] = (string) collect($e->errors())->flatten()->first();
                    $faturamento->update(['blocos' => $blocos, 'status' => Faturamento::INTERROMPIDO]);

                    return 'interrompido';
                }
                $blocos[$k]['lote_id'] = $loteId;
                $blocos[$k]['status'] = 'emitindo';
                $faturamento->update(['blocos' => $blocos, 'status' => Faturamento::ANDAMENTO]);

                return 'emitindo';
            }
            $faturamento->update(['blocos' => $blocos, 'status' => Faturamento::CONCLUIDO]);

            return 'concluido';
        });
    }

    /** Notas do bloco que continuam como confirmadas; as demais viram pendência com o motivo. */
    private function conferirBloco(Empresa $empresa, CarbonImmutable $inicio, array $itens, \Illuminate\Support\Collection $aptas): array
    {
        $notas = Nota::daEmpresa($empresa)->whereIn('id', array_column($itens, 'nota_id'))->whereNotNull('recorrencia_id')
            ->where('recorrencia_competencia', $inicio->toDateString())->lockForUpdate()->get()->keyBy('id');
        $conferencia = app(ConferenciaNfse::class);
        $validos = $pendencias = [];
        foreach ($itens as $item) {
            $nota = $notas->get($item['nota_id']);
            $motivo = match (true) {
                ! $nota || ! $aptas->has($nota->id) => 'A nota mudou de situação desde a confirmação (emitida, pausada ou com pendência). Confira na lista.',
                (int) $nota->versao !== (int) $item['versao'] || $nota->status !== ($item['preparada'] ? 'em_lote' : 'rascunho') => 'A nota foi alterada depois da confirmação. Confira e emita de novo.',
                $nota->status === 'rascunho' && $conferencia->alertas($empresa, $nota, true) !== [] => 'A nota passou a ter alertas na conferência. Revise antes de emitir.',
                default => null,
            };
            if ($motivo === null) {
                $validos[] = $item;
            } else {
                $pendencias[] = ['nota_id' => (int) $item['nota_id'], 'motivo' => $motivo];
            }
        }

        return [$validos, $pendencias];
    }

    /** Encerra o faturamento em blocos: os blocos que ainda não começaram não são emitidos e as notas voltam para a lista. */
    public function encerrarFaturamento(int $empresaId): void
    {
        abort_unless($this->preparo->podeEmitir(), 403);
        $empresa = $this->preparo->empresaEmissora($empresaId);
        DB::transaction(function () use ($empresa) {
            $empresa = $this->bloquear($empresa);
            $faturamento = Faturamento::daEmpresa($empresa)->whereIn('status', Faturamento::ATIVOS)->lockForUpdate()->firstOrFail();
            $blocos = array_map(fn ($b) => $b['status'] === 'aguardando' ? ['status' => 'descartado'] + $b : $b, $faturamento->blocos);
            $emitindo = in_array('emitindo', array_column($blocos, 'status'), true)
                && Lote::daEmpresa($empresa)->whereIn('id', array_column($blocos, 'lote_id'))->where('status', 'emitindo')->exists();
            if ($emitindo) {
                $this->falhar('Um bloco está sendo emitido agora. Aguarde ele terminar para encerrar o faturamento.');
            }
            $faturamento->update(['blocos' => $blocos, 'status' => Faturamento::ENCERRADO]);
        });
    }

    /** Resumo do faturamento em blocos ativo, para a tela; null quando não há. */
    public function faturamentoEmBlocos(int $empresaId): ?array
    {
        $empresa = $this->preparo->empresaEmissora($empresaId);
        $f = Faturamento::daEmpresa($empresa)->whereIn('status', Faturamento::ATIVOS)->latest('id')->first();
        if (! $f) {
            return null;
        }
        $blocos = collect($f->blocos);
        $atual = $blocos->search(fn ($b) => in_array($b['status'], ['emitindo', 'interrompido'], true));
        $emitindo = $atual !== false && $blocos[$atual]['status'] === 'emitindo'
            && Lote::daEmpresa($empresa)->whereKey($blocos[$atual]['lote_id'])->where('status', 'emitindo')->exists();

        return [
            'id' => $f->id, 'status' => $f->status, 'competencia' => CarbonImmutable::parse($f->competencia)->format('Y-m'),
            'quantidade' => (int) $f->quantidade, 'blocos' => $blocos->count(),
            'bloco_atual' => $atual === false ? $blocos->filter(fn ($b) => $b['status'] !== 'aguardando')->count() : $atual + 1,
            'restantes' => $blocos->where('status', 'aguardando')->sum(fn ($b) => count($b['itens'])),
            'pendencias' => $blocos->sum(fn ($b) => count($b['pendencias'] ?? [])),
            'motivo' => $atual !== false ? ($blocos[$atual]['motivo'] ?? null) : null,
            'emitindo' => $emitindo,
        ];
    }

    /**
     * Ajusta a nota do contrato no mês. Somente nesta competência: cria ou altera o rascunho da ocorrência, sem
     * tocar no contrato. Daqui em diante: registra nova condição de preço e atualiza o rascunho do mês, se houver.
     */
    public function ajustarMes(int $empresaId, string $mes, int $id, string $hash, array $dados, bool $daquiEmDiante): void
    {
        abort_unless($this->preparo->podeEmitir(), 403);
        $empresa = $this->preparo->empresaEmissora($empresaId);
        $inicio = $this->mes($mes);
        $regras = $this->regrasPreco() + ($daquiEmDiante ? [] : ['data' => ['required', 'date_format:Y-m-d',
            'after_or_equal:'.$inicio->toDateString(), 'before_or_equal:'.$inicio->endOfMonth()->toDateString()]]);
        $v = Validator::make($dados, $regras, [
            'data.after_or_equal' => 'A data precisa estar dentro de '.$inicio->format('m/Y').'.',
            'data.before_or_equal' => 'A data precisa estar dentro de '.$inicio->format('m/Y').'.',
            'valor.regex' => 'Informe o valor com até duas casas decimais.', 'valor.gt' => 'O valor precisa ser maior que zero.',
        ])->validate();

        DB::transaction(function () use ($empresa, $inicio, $id, $hash, $v, $daquiEmDiante) {
            $empresa = $this->bloquear($empresa);
            $linha = collect($this->montarPrevia($empresa, $inicio, true)['linhas'])->firstWhere('id', $id);
            if (! $linha || ! hash_equals($linha['hash'], $hash)) {
                $this->falhar('A situação deste contrato mudou. Feche e abra o ajuste novamente.');
            }
            $nota = $linha['nota_id'] ? Nota::daEmpresa($empresa)->lockForUpdate()->findOrFail($linha['nota_id']) : null;
            if ($linha['grupo'] !== 'emitir' || ($nota && ($nota->status !== 'rascunho' || $nota->lote_id !== null))) {
                $this->falhar('Só é possível ajustar notas que ainda não foram conferidas ou emitidas.');
            }
            $data = $daquiEmDiante ? $linha['data'] : $v['data'];
            if ($daquiEmDiante) {
                $r = Recorrencia::daEmpresa($empresa)->lockForUpdate()->findOrFail($id);
                if (RecorrenciaReajuste::daEmpresa($empresa)->where('recorrencia_id', $id)->where('vigencia', $inicio->toDateString())->lockForUpdate()->first()) {
                    $this->falhar('O contrato já tem uma condição de preço começando em '.$inicio->format('m/Y').'. Para mudar só este mês, escolha "Somente neste mês".');
                }
                $this->novoPreco($empresa, $r, $inicio->toDateString(), $v);
            }
            $dadosNota = ['tomador_id' => $linha['tomador_id'], 'servico_id' => $linha['servico_id'], 'competencia' => $data,
                'descricao' => DescricaoNfse::renderizar($v['descricao'], $data), 'valor' => $v['valor']];
            if ($nota) {
                $this->preparo->salvarRascunho($empresa->id, $nota->intencao, $dadosNota, $nota->id, (int) $nota->versao);
            } elseif (! $daquiEmDiante) {
                $this->notaDaOcorrencia($empresa, $inicio, ['nota_id' => null, 'id' => $id, 'dados' => $dadosNota]);
            }
        });
    }

    /**
     * Registra a decisão do usuário sobre notas do acervo parecidas com a do contrato: "faturada" vincula a nota
     * do acervo (e descarta o rascunho interno, se houver); "liberada" confirma que são outras cobranças.
     */
    public function conciliar(int $empresaId, string $mes, int $id, string $hash, string $decisao, ?int $documentoId = null): void
    {
        abort_unless($this->preparo->podeEmitir(), 403);
        abort_unless(in_array($decisao, [RecorrenciaConciliacao::FATURADA, RecorrenciaConciliacao::LIBERADA], true), 422);
        $empresa = $this->preparo->empresaEmissora($empresaId);
        $inicio = $this->mes($mes);
        DB::transaction(function () use ($empresa, $inicio, $id, $hash, $decisao, $documentoId) {
            $empresa = $this->bloquear($empresa);
            $linha = collect($this->montarPrevia($empresa, $inicio, true)['linhas'])->firstWhere('id', $id);
            if (! $linha || ! hash_equals($linha['hash'], $hash) || $linha['acervo'] === [] || $linha['conciliacao'] !== null) {
                $this->falhar('A situação deste contrato mudou. Confira a lista atualizada.');
            }
            $candidatos = collect($linha['acervo'])->pluck('id')->map(fn ($v) => (int) $v)->sort()->values()->all();
            if ($decisao === RecorrenciaConciliacao::FATURADA) {
                if (! in_array((int) $documentoId, $candidatos, true)) {
                    $this->falhar('Escolha uma das notas do acervo listadas.');
                }
                $nota = $linha['nota_id'] ? Nota::daEmpresa($empresa)->lockForUpdate()->findOrFail($linha['nota_id']) : null;
                if ($nota && $nota->status !== 'descartada') {
                    $conferencia = app(ConferenciaNfse::class);
                    if (! $conferencia->podeDescartar($nota)) {
                        $this->falhar('A nota deste contrato já foi conferida ou enviada. Abra a nota para resolver.');
                    }
                    $conferencia->descartar($empresa->id, $inicio->format('Y-m'), [$nota->id => (int) $nota->versao]);
                }
            }
            // Uma liberação anterior é revista quando surge nota nova no acervo: a decisão do mês é atualizada, não duplicada.
            $registro = RecorrenciaConciliacao::daEmpresa($empresa)->where('recorrencia_id', $id)->where('competencia', $inicio->toDateString())->lockForUpdate()->first()
                ?? new RecorrenciaConciliacao(['recorrencia_id' => $id, 'competencia' => $inicio->toDateString()]);
            if ($registro->exists && $registro->decisao !== RecorrenciaConciliacao::LIBERADA) {
                $this->falhar('A situação deste contrato mudou. Confira a lista atualizada.');
            }
            $registro->fill(['decisao' => $decisao, 'documento_fiscal_id' => $decisao === RecorrenciaConciliacao::FATURADA ? (int) $documentoId : null,
                'documentos_revisados' => $candidatos]);
            $this->gravar($empresa, $registro);
        });
    }

    /** Desfaz a decisão sobre o acervo. Não é permitido quando o rascunho interno já foi descartado por ela. */
    public function desfazerConciliacao(int $empresaId, string $mes, int $id): void
    {
        abort_unless($this->preparo->podeEmitir(), 403);
        $empresa = $this->preparo->empresaEmissora($empresaId);
        $competencia = $this->mes($mes)->toDateString();
        DB::transaction(function () use ($empresa, $id, $competencia) {
            $empresa = $this->bloquear($empresa);
            $conciliacao = RecorrenciaConciliacao::daEmpresa($empresa)->where('recorrencia_id', $id)->where('competencia', $competencia)->lockForUpdate()->first();
            if (! $conciliacao) {
                return;
            }
            if (Nota::daEmpresa($empresa)->where('recorrencia_id', $id)->where('recorrencia_competencia', $competencia)->lockForUpdate()->exists()
                && $conciliacao->decisao === RecorrenciaConciliacao::FATURADA) {
                $this->falhar('O rascunho deste mês foi descartado quando a nota do acervo foi vinculada. Não é possível desfazer.');
            }
            $conciliacao->delete();
        });
    }

    /** Data da última leitura do acervo de NFS-e da empresa (as notas emitidas fora depois disso ainda não aparecem). */
    public function acervoAtualizadoEm(int $empresaId): ?CarbonImmutable
    {
        $empresa = $this->preparo->empresa($empresaId);
        $ultima = DocumentoFiscalColeta::query()->where('empresa_operadora_id', $empresa->empresa_operadora_id)
            ->where('empresa_id', $empresa->id)->where('origem', 'like', 'nfse%')->max('created_at');

        return $ultima ? CarbonImmutable::parse($ultima) : null;
    }

    /** Situação atual de notas de recorrência, para o acompanhamento da emissão. */
    public function situacaoNotas(int $empresaId, array $ids): array
    {
        $empresa = $this->preparo->empresaEmissora($empresaId);
        $notas = Nota::daEmpresa($empresa)->whereIn('id', $ids)->whereNotNull('recorrencia_id')->get();
        $lotes = Lote::daEmpresa($empresa)->whereIn('id', $notas->pluck('lote_id')->filter()->unique())->get()->keyBy('id');

        return $notas->mapWithKeys(function (Nota $nota) use ($lotes) {
            [$situacao, $detalhe] = $this->situacaoDaNota($nota, $lotes->get($nota->lote_id));

            return [$nota->id => ['situacao' => $situacao, 'grupo' => self::GRUPO_DA_SITUACAO[$situacao], 'detalhe' => $detalhe,
                'tomador' => data_get($nota->snapshot, 'tomador.nome'), 'valor' => (string) $nota->valor,
                'chave' => is_string($nota->portal['chave'] ?? null) ? $nota->portal['chave'] : null]];
        })->all();
    }

    private function notaDaOcorrencia(Empresa $empresa, CarbonImmutable $inicio, array $linha): Nota
    {
        if ($linha['nota_id']) {
            return Nota::daEmpresa($empresa)->lockForUpdate()->findOrFail($linha['nota_id']);
        }
        $nota = $this->preparo->salvarRascunho($empresa->id, (string) Str::uuid(), $linha['dados']);
        $nota->recorrencia_id = $linha['id'];
        $nota->recorrencia_competencia = $inicio->toDateString();
        $nota->save();

        return $nota;
    }

    private function montarPrevia(Empresa $empresa, CarbonImmutable $inicio, bool $lock): array
    {
        $mes = $inicio->toDateString();
        $bloquear = fn ($q) => $lock ? $q->lockForUpdate() : $q;
        $contratos = $bloquear(Recorrencia::daEmpresa($empresa)->where('inicio', '<=', $mes)
            ->where(fn ($q) => $q->whereNull('fim')->orWhere('fim', '>=', $mes))->orderBy('id')->limit(self::LIMITE_VIGENTES + 1))->get();
        if ($contratos->count() > self::LIMITE_VIGENTES) {
            $this->falhar('Mais de '.number_format(self::LIMITE_VIGENTES, 0, ',', '.').' contratos vigentes. Faturamento nesse volume ainda não está habilitado.');
        }
        // Consultas agrupadas: o custo não cresce com o número de contratos.
        $ids = $contratos->pluck('id');
        $tomadores = $bloquear(Tomador::daEmpresa($empresa)->whereIn('id', $contratos->pluck('tomador_id')->unique()))->get()->keyBy('id');
        $servicos = $bloquear(Servico::daEmpresa($empresa)->whereIn('id', $contratos->pluck('servico_id')->unique()))->get()->keyBy('id');
        $precos = $bloquear(RecorrenciaReajuste::daEmpresa($empresa)->whereIn('recorrencia_id', $ids)->where('vigencia', '<=', $mes)
            ->orderByDesc('vigencia'))->get()->unique('recorrencia_id')->keyBy('recorrencia_id');
        $pausas = $bloquear(RecorrenciaPausa::daEmpresa($empresa)->whereIn('recorrencia_id', $ids)->where('competencia', $mes))->get()->keyBy('recorrencia_id');
        $notas = $bloquear(Nota::daEmpresa($empresa)->whereIn('recorrencia_id', $ids)->where('recorrencia_competencia', $mes))->get()->keyBy('recorrencia_id');
        $lotes = $bloquear(Lote::daEmpresa($empresa)->whereIn('id', $notas->pluck('lote_id')->filter()->unique()))->get()->keyBy('id');
        $outraOrigem = $bloquear(Nota::daEmpresa($empresa)->whereNull('recorrencia_id')->where('status', '!=', 'descartada')
            ->whereIn('tomador_id', $contratos->pluck('tomador_id')->unique())
            ->whereBetween('competencia', [$mes, $inicio->endOfMonth()->toDateString()]))->get(['id', 'tomador_id', 'servico_id'])
            ->map(fn ($n) => $n->tomador_id.':'.$n->servico_id)->flip();
        $conciliacoes = $bloquear(RecorrenciaConciliacao::daEmpresa($empresa)->whereIn('recorrencia_id', $ids)->where('competencia', $mes))->get()->keyBy('recorrencia_id');
        $acervo = $this->acervoDoMes($empresa, $inicio, $tomadores);
        $linhas = [];
        foreach ($contratos as $r) {
            $tomador = $tomadores->get($r->tomador_id);
            $servico = $servicos->get($r->servico_id);
            $preco = $precos->get($r->id);
            $pausada = (bool) $pausas->get($r->id)?->pausada;
            $existente = $notas->get($r->id);
            $data = $inicio->day(min($r->dia, $inicio->daysInMonth))->toDateString();
            $descricao = DescricaoNfse::renderizar($preco?->descricao ?? '', $data);
            [$impedimento, $correcao] = match (true) {
                ! $tomador => ['Tomador indisponível. Confira o contrato.', null],
                ! $tomador->ativo => ['Tomador inativo. Reative o cadastro do tomador para emitir.', 'tomador'],
                ! $servico => ['Serviço indisponível. Confira o contrato.', null],
                ! $servico->ativo => ['Serviço inativo. Reative o cadastro do serviço para emitir.', 'servico'],
                ! $preco => ['Contrato sem valor para esta competência. Registre uma nova condição de preço.', 'preco'],
                trim($descricao) === '' => ['Descrição da nota vazia. Registre uma nova condição com a descrição.', 'preco'],
                mb_strlen($descricao) > 2000 => ['Descrição da nota com mais de 2.000 caracteres.', 'preco'],
                default => [null, null],
            };
            $duplicidade = $outraOrigem->has($r->tomador_id.':'.$r->servico_id)
                ? 'Já existe nota avulsa ou importada deste tomador e serviço no mês. Confira antes de emitir.' : null;
            $status = match (true) {
                $existente !== null => 'gerada',
                $pausada => 'pausada',
                $impedimento !== null => 'impedida',
                $duplicidade !== null => 'outra_origem',
                default => 'apta',
            };
            [$situacao, $detalhe] = match (true) {
                $existente !== null => $this->situacaoDaNota($existente, $lotes->get($existente->lote_id)),
                $pausada => ['pausada', 'Pausado nesta competência'],
                $impedimento !== null => ['cadastro', $impedimento],
                default => ['pendente', null],
            };
            if (in_array($situacao, ['rascunho', 'preparada'], true) && $preco
                && (bccomp((string) $existente->valor, (string) $preco->valor, 2) !== 0 || $existente->descricao !== $descricao)) {
                $detalhe = 'Ajustado só neste mês (contrato: R$ '.number_format((float) $preco->valor, 2, ',', '.').')';
            }
            if ($duplicidade !== null && in_array($situacao, ['pendente', 'rascunho', 'preparada'], true)) {
                [$situacao, $detalhe, $correcao] = ['duplicidade', $duplicidade, 'notas'];
            }
            $linha = [
                'id' => $r->id, 'referencia' => $r->referencia, 'tomador' => $tomador?->nome ?? 'Indisponível',
                'documento' => $tomador?->documento, 'tomador_id' => $r->tomador_id, 'servico_id' => $r->servico_id,
                'servico' => $servico?->nome ?? 'Indisponível', 'valor' => $existente ? (string) $existente->valor : $preco?->valor,
                'descricao' => $existente ? $existente->descricao : $descricao, 'data' => $data, 'status' => $status,
                'situacao' => $situacao, 'grupo' => self::GRUPO_DA_SITUACAO[$situacao], 'detalhe' => $detalhe,
                'correcao' => in_array($situacao, ['cadastro', 'duplicidade'], true) ? $correcao : null,
                'nota_id' => $existente?->id, 'nota_status' => $existente?->status, 'nota_versao' => $existente ? (int) $existente->versao : null,
                'dados' => $status === 'apta' ? ['tomador_id' => $r->tomador_id, 'servico_id' => $r->servico_id, 'competencia' => $data, 'descricao' => $descricao, 'valor' => $preco->valor] : null,
                'cadastro_hash' => hash('sha256', json_encode([$tomador?->getAttributes(), $servico?->getAttributes()], JSON_THROW_ON_ERROR)),
                'acervo' => [], 'conciliacao' => $conciliacoes->get($r->id)?->decisao, 'acervo_documento_id' => $conciliacoes->get($r->id)?->documento_fiscal_id,
                'acervo_revisados' => $conciliacoes->get($r->id)?->documentos_revisados ?? [],
            ];
            $linhas[] = $linha;
        }
        $linhas = $this->conciliarAcervo($linhas, $acervo);
        $linhas = $this->marcarContratosRepetidos($linhas);
        foreach ($linhas as &$linha) {
            $linha['hash'] = hash('sha256', json_encode(array_intersect_key($linha, array_flip(['situacao', 'valor', 'descricao', 'data', 'nota_id', 'nota_versao',
                'cadastro_hash', 'tomador_id', 'servico_id', 'acervo', 'conciliacao'])), JSON_THROW_ON_ERROR));
            unset($linha['acervo_revisados']);
        }
        unset($linha);
        $aptas = array_filter($linhas, fn ($l) => $l['status'] === 'apta');
        $total = ConferenciaNfse::total(array_map(fn ($l) => (object) ['valor' => $l['valor']], $aptas));
        $resultado = ['mes' => $mes, 'linhas' => $linhas, 'aptas' => count($aptas), 'total' => $total];
        $resultado['conferencia'] = hash('sha256', json_encode($resultado, JSON_THROW_ON_ERROR));
        return $resultado;
    }

    /**
     * Notas autorizadas no acervo (emitidas pelo portal ou outro sistema) dos tomadores dos contratos, na competência.
     * As emitidas pelo próprio IntegraExpert são reconhecidas pela chave e ficam de fora para não contar duas vezes.
     */
    private function acervoDoMes(Empresa $empresa, CarbonImmutable $inicio, $tomadores): \Illuminate\Support\Collection
    {
        $documentos = $tomadores->pluck('documento')->filter()->values()->all();
        if ($tomadores->isEmpty()) {
            return collect();
        }
        $chavesInternas = Nota::daEmpresa($empresa)->where('status', 'emitida')
            ->whereBetween('competencia', [$inicio->toDateString(), $inicio->endOfMonth()->toDateString()])->get(['id', 'portal'])
            ->map(fn ($n) => $n->portal['chave'] ?? null)->filter()->flip();
        $porDocumento = $tomadores->filter(fn ($t) => filled($t->documento))->mapWithKeys(fn ($t) => [$t->documento => $t->id]);

        return DocumentoFiscal::query()->where('empresa_operadora_id', $empresa->empresa_operadora_id)->where('empresa_id', $empresa->id)
            ->where('tipo_documento', 'nfse')->where('entrada_saida', 'S')->where('competencia', $inicio->format('Y-m'))
            ->where('situacao', 'P100_GERADA')->whereNull('cancelado_em')
            ->where(fn ($q) => $q->whereIn('nfse_tomador_id', $tomadores->keys())
                ->orWhereIn(DB::raw("replace(replace(replace(cnpj_destinatario, '.', ''), '/', ''), '-', '')"), $documentos))
            ->orderBy('data_emissao')->orderBy('id')
            ->get(['id', 'numero', 'valor_total', 'data_emissao', 'nfse_tomador_id', 'nfse_servico_id', 'cnpj_destinatario', 'chave_acesso'])
            ->reject(fn ($d) => filled($d->chave_acesso) && $chavesInternas->has($d->chave_acesso))
            ->map(fn ($d) => ['id' => $d->id, 'numero' => (string) $d->numero, 'valor' => (string) $d->valor_total,
                'data' => $d->data_emissao?->format('Y-m-d'), 'servico_id' => $d->nfse_servico_id,
                'tomador_id' => $d->nfse_tomador_id ?? $porDocumento->get(preg_replace('/\D/', '', (string) $d->cnpj_destinatario))])
            ->values();
    }

    /**
     * Cruza cada contrato com as notas do acervo do mesmo tomador. Uma única nota, de mesmo valor, que só serve a
     * este contrato é tratada como faturada fora; qualquer outro caso parecido bloqueia a emissão até o usuário decidir.
     */
    private function conciliarAcervo(array $linhas, \Illuminate\Support\Collection $acervo): array
    {
        $elegiveis = ['pendente', 'rascunho', 'preparada', 'descartada', 'cadastro'];
        $vinculados = collect($linhas)->where('conciliacao', RecorrenciaConciliacao::FATURADA)->pluck('acervo_documento_id')->filter()->flip();
        $candidatos = [];
        foreach ($linhas as $i => $l) {
            $candidatos[$i] = $acervo->filter(fn ($d) => (int) $d['tomador_id'] === (int) $l['tomador_id']
                && ($d['servico_id'] === null || (int) $d['servico_id'] === (int) $l['servico_id'])
                && ! $vinculados->has($d['id']))->values();
        }
        $disputados = collect($candidatos)->filter(fn ($c, $i) => in_array($linhas[$i]['situacao'], $elegiveis, true))
            ->flatMap(fn ($c) => $c->pluck('id'))->countBy();
        $moeda = fn ($v) => 'R$ '.number_format((float) $v, 2, ',', '.');
        foreach ($linhas as $i => &$l) {
            if (! in_array($l['situacao'], $elegiveis, true)) {
                continue;
            }
            if ($l['conciliacao'] === RecorrenciaConciliacao::FATURADA) {
                $doc = $acervo->firstWhere('id', $l['acervo_documento_id']);
                [$l['situacao'], $l['detalhe'], $l['correcao']] = $doc
                    ? ['faturada_fora', 'NFS-e nº '.$doc['numero'].' emitida fora do IntegraExpert', 'acervo']
                    : ['duplicidade', 'A nota do acervo vinculada a este mês foi cancelada ou não está mais disponível. Desfaça o vínculo para emitir.', 'acervo'];
                $l['acervo'] = $doc ? [$doc] : [];
            } else {
                $c = $candidatos[$i];
                if ($l['conciliacao'] === RecorrenciaConciliacao::LIBERADA && $c->pluck('id')->diff($l['acervo_revisados'])->isEmpty()) {
                    $c = collect();
                }
                if ($c->isEmpty()) {
                    continue;
                }
                $l['acervo'] = $c->all();
                $l['conciliacao'] = null;
                $unica = $c->count() === 1 ? $c->first() : null;
                if ($unica && $disputados->get($unica['id']) === 1 && in_array($l['situacao'], ['pendente', 'descartada', 'cadastro'], true)
                    && $l['valor'] !== null && bccomp((string) $unica['valor'], (string) $l['valor'], 2) === 0) {
                    [$l['situacao'], $l['detalhe'], $l['correcao']] = ['faturada_fora', 'NFS-e nº '.$unica['numero'].' emitida fora do IntegraExpert', 'acervo'];
                } else {
                    $l['situacao'] = 'duplicidade';
                    $l['correcao'] = 'acervo';
                    $l['detalhe'] = $unica
                        ? 'Já existe a NFS-e nº '.$unica['numero'].' de '.$moeda($unica['valor']).' para este tomador no mês, emitida fora do IntegraExpert. Confira se é esta cobrança.'
                        : 'Já existem '.$c->count().' NFS-e deste tomador no mês emitidas fora do IntegraExpert. Confira se alguma é esta cobrança.';
                }
            }
            $l['grupo'] = self::GRUPO_DA_SITUACAO[$l['situacao']];
            if ($l['status'] === 'apta') {
                $l['status'] = 'outra_origem';
                $l['dados'] = null;
            }
        }

        return $linhas;
    }

    /** Dois contratos que gerariam a mesma nota no mês (tomador, serviço, valor e descrição) não são emitidos sem revisão. */
    private function marcarContratosRepetidos(array $linhas): array
    {
        $chave = fn ($l) => implode('|', [$l['tomador_id'], $l['servico_id'], $l['valor'], $l['descricao']]);
        $repetidas = collect($linhas)->where('grupo', 'emitir')->countBy($chave)->filter(fn ($n) => $n > 1);
        foreach ($linhas as &$linha) {
            if ($linha['grupo'] === 'emitir' && $repetidas->has($chave($linha))) {
                $linha['situacao'] = 'duplicidade';
                $linha['grupo'] = 'atencao';
                $linha['detalhe'] = 'Outro contrato gera a mesma nota neste mês (tomador, serviço, valor e descrição). Confira os contratos.';
                $linha['correcao'] = 'contratos';
            }
        }

        return $linhas;
    }

    /** @return array{0: string, 1: ?string} situação detalhada e texto para o usuário */
    private function situacaoDaNota(Nota $nota, ?Lote $lote): array
    {
        $portal = $nota->portal ?? [];
        $estado = $portal['estado'] ?? '';
        $item = $lote?->emissao['itens'][$nota->id] ?? [];
        $itemStatus = $item['status'] ?? '';

        return match (true) {
            $nota->status === 'emitida' => ($portal['cancelamento']['estado'] ?? null) === 'cancelada'
                ? ['cancelada', 'NFS-e cancelada']
                : ['faturada', filled($portal['numero_nfse'] ?? null) ? 'NFS-e nº '.$portal['numero_nfse'] : 'NFS-e emitida'],
            $nota->status === 'descartada' => ['descartada', 'Nota descartada'],
            $itemStatus === 'incerta' || $estado === 'incerta' => ['incerta', 'Aguardando confirmação da emissão. Não emita novamente.'],
            $itemStatus === 'erro' => ['erro', (string) ($item['mensagem'] ?? 'Emissão não concluída. Abra a nota para corrigir.')],
            in_array($estado, ['salvando', 'emitindo'], true) || $lote?->status === 'emitindo' => ['emitindo', 'Emissão em andamento'],
            $estado === 'erro' || $nota->status === 'rejeitada' => ['erro', (string) ($portal['mensagem'] ?? 'Emissão não concluída. Abra a nota para corrigir.')],
            $nota->status === 'rascunho' && $nota->lote_id === null => ['rascunho', null],
            $nota->status === 'em_lote' && $lote?->status === 'preparado' && empty($lote->emissao['token'])
                && in_array($itemStatus, ['', 'pendente'], true) && empty($portal['tentativa_emissao'])
                && empty($portal['comando_emissao_registrado']) && empty($portal['chave']) => ['preparada', null],
            default => ['erro', 'Emissão não concluída. Abra a nota para continuar.'],
        };
    }

    private function mes(string $mes): CarbonImmutable
    {
        Validator::make(['mes' => $mes], ['mes' => ['required', 'date_format:Y-m', 'regex:/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D']])->validate();
        return CarbonImmutable::createFromFormat('!Y-m', $mes);
    }

    private function validarVigencia(Recorrencia $r, string $mes): void
    {
        if ($mes < $r->inicio->toDateString() || ($r->fim && $mes > $r->fim->toDateString())) {
            $this->falhar('Competência fora da vigência do contrato.');
        }
    }

    private function regrasPreco(): array
    {
        return ['valor' => ['required', 'regex:/^\d{1,13}(\.\d{1,2})?$/D', 'numeric', 'gt:0'], 'descricao' => 'required|string|max:2000'];
    }

    private function novoPreco(Empresa $empresa, Recorrencia $r, string $vigencia, array $v): void
    {
        $this->gravar($empresa, new RecorrenciaReajuste(['recorrencia_id' => $r->id, 'vigencia' => $vigencia, 'valor' => $v['valor'], 'descricao' => $v['descricao']]));
    }

    private function gravar(Empresa $empresa, Model $registro): void
    {
        $registro->empresa_id = $empresa->id;
        $registro->empresa_operadora_id = $empresa->empresa_operadora_id;
        $registro->usuario_id = auth()->id();
        $registro->save();
    }

    private function bloquear(Empresa $empresa): Empresa
    {
        $empresa = Empresa::query()->where('empresa_operadora_id', $empresa->empresa_operadora_id)->where('ativo', true)->lockForUpdate()->findOrFail($empresa->id);
        if (! Configuracao::daEmpresa($empresa)->where('habilitado_preparo', true)->lockForUpdate()->first(['id'])) {
            $this->falhar('Habilite a preparação de NFS-e para esta empresa.');
        }
        return $empresa;
    }

    private function falhar(string $mensagem): never
    {
        throw ValidationException::withMessages(['recorrencia' => $mensagem]);
    }
}
