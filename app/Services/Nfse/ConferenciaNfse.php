<?php

namespace App\Services\Nfse;

use App\Models\Empresa;
use App\Models\Nfse\ConferenciaEvento;
use App\Models\Nfse\Configuracao;
use App\Models\Nfse\Lote;
use App\Models\Nfse\Nota;
use App\Models\Nfse\Servico;
use App\Models\Nfse\Tomador;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ConferenciaNfse
{
    public const LIMITE = 200;

    public function __construct(private PreparacaoNfse $preparo) {}

    public function consulta(int $empresaId, string $mes): Builder
    {
        $empresa = $this->preparo->empresa($empresaId);
        Validator::make(['mes' => $mes], ['mes' => ['required', 'date_format:Y-m', 'regex:/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D']])->validate();
        $inicio = CarbonImmutable::createFromFormat('!Y-m', $mes);

        return Nota::daEmpresa($empresa)->whereBetween('competencia', [$inicio->toDateString(), $inicio->endOfMonth()->toDateString()]);
    }

    public function selecionadas(int $empresaId, string $mes, array $versoes, bool $bloquear = false): Collection
    {
        Validator::make(['ids' => array_keys($versoes), 'versoes' => array_values($versoes)], ['ids' => 'required|array|min:1|max:'.self::LIMITE, 'ids.*' => 'required|integer|min:1', 'versoes.*' => 'required|integer|min:1'])->validate();
        $query = $this->consulta($empresaId, $mes)->whereIn('id', array_keys($versoes))->orderBy('id');
        $notas = ($bloquear ? $query->lockForUpdate() : $query)->get();
        if ($notas->count() !== count($versoes) || $notas->contains(fn ($n) => $n->status !== 'rascunho' || $n->lote_id !== null || (int) $n->versao !== (int) $versoes[$n->id]
            || in_array($n->portal['estado'] ?? '', ['salvando', 'emitindo', 'incerta', 'emitida'], true))) {
            $this->falhar('A seleção mudou ou contém notas indisponíveis. Selecione novamente.');
        }

        return $notas;
    }

    public function editar(int $empresaId, string $mes, array $versoes, array $dados): void
    {
        $dados = Validator::make($dados, [
            'servico_id' => 'sometimes|required|integer|min:1',
            'tomador_id' => 'sometimes|required|integer|min:1',
            'competencia' => ['sometimes', 'required', 'date_format:Y-m-d', 'regex:/^[1-9]\d{3}-\d{2}-\d{2}$/D'],
            'descricao' => 'sometimes|required|string|max:2000',
            'valor' => ['sometimes', 'required', 'regex:/^\d{1,13}(\.\d{1,2})?$/', 'numeric', 'gt:0'],
        ])->validate();
        if (count($versoes) > 1 && (isset($dados['tomador_id']) || isset($dados['competencia']))) {
            $this->falhar('Tomador e competência somente podem ser alterados individualmente.');
        }
        if ($dados === []) {
            $this->falhar('Informe pelo menos um campo para alterar.');
        }
        DB::transaction(function () use ($empresaId, $mes, $versoes, $dados) {
            $empresa = $this->bloquear($empresaId);
            foreach ($this->selecionadas($empresaId, $mes, $versoes, true) as $nota) {
                $antes = $this->estado($nota);
                if ($nota->recorrencia_id && (
                    (isset($dados['tomador_id']) && (int) $dados['tomador_id'] !== (int) $nota->tomador_id)
                    || (isset($dados['servico_id']) && (int) $dados['servico_id'] !== (int) $nota->servico_id)
                    || (isset($dados['competencia']) && substr($dados['competencia'], 0, 7) !== substr($nota->getRawOriginal('recorrencia_competencia'), 0, 7))
                )) {
                    $this->falhar('Notas recorrentes mantêm o tomador, serviço e mês do contrato. Ajuste somente os dados permitidos.');
                }
                $recalcularPerfil = (isset($dados['servico_id']) && (int) $dados['servico_id'] !== (int) $nota->servico_id)
                    || (isset($dados['competencia']) && $dados['competencia'] !== $nota->competencia->toDateString());
                $nota->fill($dados);
                $snapshot = $this->snapshotAtual($empresa, $nota);
                if ($recalcularPerfil) {
                    $snapshot['tributacao'] = app(PerfisTributariosNfse::class)->dadosParaNota($empresa, $nota->servico_id, $nota->competencia->toDateString());
                    $snapshot['perfis_tributarios'] = app(PerfisTributariosNfse::class)->referenciasParaNota($empresa, $nota->servico_id, $nota->competencia->toDateString());
                } else {
                    $snapshot = $this->snapshotTributacaoAtual($empresa, $nota, $snapshot);
                }
                $nota->snapshot = $snapshot;
                $this->salvarEvento($empresa, $nota, 'editar', $antes);
            }
        });
    }

    public function podeDescartar(Nota $nota): bool
    {
        $portal = $nota->portal ?? [];

        return $nota->status === 'rascunho' && $nota->lote_id === null
            && ! in_array($portal['estado'] ?? '', ['salvando', 'emitindo', 'emitida', 'incerta'], true)
            && empty($portal['tentativa_emissao']) && empty($portal['comando_emissao_registrado'])
            && empty($portal['chave']);
    }

    public function descartar(int $empresaId, string $mes, array $versoes): void
    {
        abort_unless($this->preparo->podeEmitir(), 403);
        DB::transaction(function () use ($empresaId, $mes, $versoes) {
            $empresa = $this->bloquear($empresaId);
            foreach ($this->selecionadas($empresaId, $mes, $versoes, true) as $nota) {
                if (! $this->podeDescartar($nota)) {
                    $this->falhar('Uma das notas não pode ser excluída com segurança. Revise a seleção.');
                }
                $antes = $this->estado($nota);
                $nota->status = 'descartada';
                $this->salvarEvento($empresa, $nota, 'descartar', $antes);
            }
        });
    }

    public function alertas(Empresa $empresa, Nota $nota, bool $bloquear = false): array
    {
        $alertas = [];
        $query = $this->iguais($empresa, (int) $nota->tomador_id, (int) $nota->servico_id, (string) $nota->valor,
            (string) $nota->descricao, $nota->competencia->toDateString())->where('id', '!=', $nota->id);
        if (($bloquear ? $query->lockForUpdate() : $query)->first(['id'])) {
            $alertas[] = 'Possível duplicidade na competência';
        }

        return $alertas;
    }

    /** Notas não descartadas do mês com o mesmo tomador, serviço, valor e descrição. */
    public function iguais(Empresa $empresa, int $tomadorId, int $servicoId, string $valor, string $descricao, string $competencia): \Illuminate\Database\Eloquent\Builder
    {
        $inicio = CarbonImmutable::parse($competencia)->startOfMonth();

        return Nota::daEmpresa($empresa)->where('status', '!=', 'descartada')
            ->whereBetween('competencia', [$inicio->toDateString(), $inicio->endOfMonth()->toDateString()])
            ->where('tomador_id', $tomadorId)->where('servico_id', $servicoId)
            ->where('valor', $valor)->where('descricao', $descricao);
    }

    public function anterior(Empresa $empresa, Nota $nota): ?string
    {
        $inicio = CarbonImmutable::parse($nota->competencia)->startOfMonth()->subMonth();
        $valores = Nota::daEmpresa($empresa)->where('status', '!=', 'descartada')->whereBetween('competencia', [$inicio->toDateString(), $inicio->endOfMonth()->toDateString()])
            ->where('tomador_id', $nota->tomador_id)->where('servico_id', $nota->servico_id)->limit(2)->get(['valor']);

        return $valores->count() === 1 ? $valores->first()->valor : null;
    }

    public function prepararLote(int $empresaId, string $mes, array $versoes, string $justificativa): Lote
    {
        return DB::transaction(function () use ($empresaId, $mes, $versoes, $justificativa) {
            $empresa = $this->bloquear($empresaId);
            $notas = $this->selecionadas($empresaId, $mes, $versoes, true);
            $itens = [];
            $temAlertas = false;
            foreach ($notas as $nota) {
                try {
                    $this->atualizarNotaParaEmissao($empresa, $nota, atualizarCadastros: true);
                } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
                    $this->falhar('O tomador ou serviço da nota #'.$nota->id.' está indisponível. Confira o cadastro.');
                }
                $alertas = $this->alertas($empresa, $nota, true);
                $temAlertas = $temAlertas || $alertas !== [];
                $itens[] = $this->estado($nota) + ['id' => $nota->id, 'alertas' => $alertas];
            }
            $justificativa = trim($justificativa);
            if ($temAlertas) {
                Validator::make(['justificativa' => $justificativa], ['justificativa' => 'required|string|min:10|max:1000'])->validate();
            }
            $lote = new Lote(['competencia' => $mes.'-01', 'status' => 'preparado', 'quantidade' => $notas->count(), 'valor_total' => self::total($notas), 'snapshot' => $itens, 'justificativa_alertas' => $temAlertas ? $justificativa : null, 'usuario_id' => auth()->id()]);
            $lote->empresa_id = $empresa->id;
            $lote->empresa_operadora_id = $empresa->empresa_operadora_id;
            $lote->save();
            foreach ($notas as $nota) {
                $antes = $this->estado($nota);
                $nota->status = 'em_lote';
                $nota->lote_id = $lote->id;
                $this->salvarEvento($empresa, $nota, 'preparar_lote', $antes);
            }

            return $lote;
        });
    }

    /**
     * Reúne somente notas já conferidas de lotes preparados, sem alterar seus dados fiscais.
     */
    public function reunirPreparadas(int $empresaId, array $versoes): Lote
    {
        abort_unless($this->preparo->podeEmitir() && (int) session('empresa_selecionada_id') === $empresaId, 403);

        return DB::transaction(function () use ($empresaId, $versoes) {
            $empresa = $this->bloquear($empresaId);
            if ($versoes === [] || Lote::daEmpresa($empresa)->where('status', 'emitindo')->exists()) {
                $this->falhar('Selecione notas prontas e aguarde outras emissões desta empresa.');
            }
            $ids = array_keys($versoes);
            $selecionadas = Nota::daEmpresa($empresa)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            if ($selecionadas->count() !== count($ids) || $selecionadas->contains(fn ($n) =>
                $n->status !== 'em_lote' || ! $n->lote_id || (int) $n->versao !== (int) $versoes[$n->id]
                || ! empty($n->portal['tentativa_emissao']) || ! empty($n->portal['comando_emissao_registrado'])
                || ! empty($n->portal['chave']) || in_array($n->portal['estado'] ?? '', ['incerta', 'salvando', 'emitindo', 'emitida', 'erro'], true))) {
                $this->falhar('A seleção mudou ou contém notas que não podem ser emitidas. Atualize a lista.');
            }
            $loteIds = $selecionadas->pluck('lote_id')->unique();
            $lotes = Lote::daEmpresa($empresa)->whereIn('id', $loteIds)->orderBy('id')->lockForUpdate()->get();
            if ($lotes->count() !== $loteIds->count()
                || $lotes->contains(fn ($l) => $l->status !== 'preparado' || ! empty($l->emissao['token']))
                || $lotes->map(fn ($l) => $l->competencia->format('Y-m'))->unique()->count() !== 1) {
                $this->falhar('Selecione notas de lotes preparados da mesma competência mensal.');
            }
            $itens = [];
            $restantesPorLote = [];
            foreach ($lotes as $lote) {
                $notas = Nota::daEmpresa($empresa)->where('lote_id', $lote->id)->orderBy('id')->lockForUpdate()->get();
                $snapshot = collect($lote->snapshot)->keyBy('id');
                if ($notas->count() !== (int) $lote->quantidade || $snapshot->count() !== $notas->count()
                    || $notas->contains(fn ($n) => $n->status !== 'em_lote' || ! $snapshot->has($n->id))) {
                    $this->falhar('Um dos lotes mudou após a conferência. Confira novamente.');
                }
                foreach ($notas->whereIn('id', $ids) as $nota) {
                    $anterior = $lote->emissao['itens'][$nota->id] ?? [];
                    $item = $snapshot->get($nota->id);
                    if (! in_array($anterior['status'] ?? 'pendente', ['pendente'], true)
                        || (int) $nota->versao !== (int) ($anterior['versao'] ?? ((int) $item['versao'] + 1))) {
                        $this->falhar('Nota alterada após a conferência. Confira novamente.');
                    }
                    $itens[] = $this->estado($nota) + ['id' => $nota->id, 'alertas' => $item['alertas'] ?? [],
                        'lote_origem_id' => $lote->id, 'justificativa_origem' => $lote->justificativa_alertas];
                }
                $restantesPorLote[$lote->id] = $notas->whereNotIn('id', $ids);
            }
            if ($lotes->count() === 1 && $restantesPorLote[$lotes->first()->id]->isEmpty()) {
                return $lotes->first();
            }
            $novo = new Lote(['competencia' => $lotes->first()->competencia, 'status' => 'preparado',
                'quantidade' => $selecionadas->count(), 'valor_total' => self::total($selecionadas),
                'snapshot' => $itens, 'usuario_id' => auth()->id(),
                'justificativa_alertas' => collect($itens)->contains(fn ($i) => $i['alertas'] !== [])
                    ? 'Justificativas da conferência preservadas nos itens de origem.' : null]);
            $novo->empresa_id = $empresa->id;
            $novo->empresa_operadora_id = $empresa->empresa_operadora_id;
            $novo->save();
            foreach ($selecionadas as $nota) {
                $antes = $this->estado($nota);
                $nota->lote_id = $novo->id;
                $this->salvarEvento($empresa, $nota, 'reagrupar_lote', $antes);
            }
            foreach ($lotes as $lote) {
                $restantes = $restantesPorLote[$lote->id];
                if ($restantes->isEmpty()) {
                    $lote->update(['status' => 'desfeito', 'desfeito_por' => auth()->id(), 'desfeito_em' => now()]);
                    continue;
                }
                $execucao = $lote->emissao;
                if (isset($execucao['itens'])) {
                    $execucao['itens'] = array_diff_key($execucao['itens'], $versoes);
                }
                $lote->update(['quantidade' => $restantes->count(), 'valor_total' => self::total($restantes),
                    'snapshot' => collect($lote->snapshot)->whereIn('id', $restantes->pluck('id'))->values()->all(),
                    'emissao' => $execucao]);
            }

            return $novo;
        });
    }

    public function desfazerLote(int $empresaId, int $loteId): void
    {
        DB::transaction(function () use ($empresaId, $loteId) {
            $empresa = $this->bloquear($empresaId, false);
            $lote = Lote::daEmpresa($empresa)->lockForUpdate()->findOrFail($loteId);
            if ($lote->status !== 'preparado') {
                $this->falhar('Somente lotes preparados podem ser desfeitos.');
            }
            $notas = Nota::daEmpresa($empresa)->where('lote_id', $lote->id)->orderBy('id')->lockForUpdate()->get();
            if ($notas->count() !== (int) $lote->quantidade || $notas->contains(fn ($n) => $n->status !== 'em_lote')) {
                $this->falhar('Lote contém itens em situação incompatível.');
            }
            foreach ($notas as $nota) {
                $antes = $this->estado($nota);
                $nota->status = 'rascunho';
                $nota->lote_id = null;
                $this->salvarEvento($empresa, $nota, 'desfazer_lote', $antes);
            }
            $lote->update(['status' => 'desfeito', 'desfeito_por' => auth()->id(), 'desfeito_em' => now()]);
        });
    }

    public static function total(iterable $notas): string
    {
        $centavos = 0;
        foreach ($notas as $nota) {
            $centavos += (int) str_replace('.', '', $nota->valor);
        }

        return intdiv($centavos, 100).'.'.str_pad((string) ($centavos % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function formatarValor(string $valor): string
    {
        [$inteiro, $decimal] = array_pad(explode('.', $valor, 2), 2, '00');

        return preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $inteiro).','.str_pad($decimal, 2, '0');
    }

    private function bloquear(int $id, bool $exigirHabilitacao = true): Empresa
    {
        $empresa = $this->preparo->empresa($id);
        $empresa = Empresa::query()->where('empresa_operadora_id', $empresa->empresa_operadora_id)->where('ativo', true)->lockForUpdate()->findOrFail($id);
        if ($exigirHabilitacao && ! Configuracao::daEmpresa($empresa)->where('habilitado_preparo', true)->lockForUpdate()->first(['id'])) {
            $this->falhar('Preparação desabilitada para esta empresa.');
        }

        return $empresa;
    }

    private function snapshotAtual(Empresa $empresa, Nota $nota): array
    {
        $tomador = Tomador::daEmpresa($empresa)->where('ativo', true)->lockForUpdate()->findOrFail($nota->tomador_id);
        $servico = Servico::daEmpresa($empresa)->where('ativo', true)->lockForUpdate()->findOrFail($nota->servico_id);
        $snapshot = $this->preparo->snapshot($empresa, $tomador, $servico);
        // A referência acompanha os valores realmente conferidos, não somente a versão vigente.
        if (isset($nota->snapshot['tributacao'])) {
            $snapshot['tributacao'] = $nota->snapshot['tributacao'];
        }
        $snapshot['perfis_tributarios'] = $nota->snapshot['perfis_tributarios'] ?? ['empresa' => null, 'servico' => null];

        return $snapshot;
    }

    public function snapshotTributacaoAtual(Empresa $empresa, Nota $nota, array $snapshot, bool $recarregar = false): array
    {
        $perfis = app(PerfisTributariosNfse::class);
        $competencia = $nota->competencia->toDateString();
        $refs = $perfis->referenciasParaNota($empresa, $nota->servico_id, $competencia);
        $antigas = $snapshot['perfis_tributarios'] ?? ['empresa' => null, 'servico' => null];
        $automatico = $nota->importacao_id !== null || $nota->recorrencia_id !== null;
        $tributacao = $snapshot['tributacao'] ?? [];
        if ($antigas != $refs && ! $automatico && ! $recarregar) {
            $padroes = $perfis->dadosParaNota($empresa, $nota->servico_id, $competencia);
            foreach (PerfisTributariosNfse::CAMPOS_PADRAO_NOTA as $campo) {
                if (filled($tributacao[$campo] ?? null) && (! isset($padroes[$campo]) || (string) $tributacao[$campo] !== (string) $padroes[$campo])) {
                    // Não apagar uma decisão individual sem confirmação.
                    return $snapshot;
                }
            }
        }
        // Versões antigas podiam registrar a referência nova mantendo valores antigos.
        $tributacao = $perfis->completarTributacaoNota($empresa, $nota->servico_id, $competencia, $tributacao, $recarregar || $automatico);
        if ($tributacao || isset($snapshot['tributacao'])) {
            $snapshot['tributacao'] = $tributacao;
        }
        $snapshot['perfis_tributarios'] = $refs;

        return $snapshot;
    }

    /** Chamado somente após bloquear empresa e nota; não altera valor, tomador ou serviço selecionados. */
    public function atualizarNotaParaEmissao(Empresa $empresa, Nota $nota, bool $recarregar = false, bool $atualizarCadastros = false): bool
    {
        if (! in_array($nota->status, ['rascunho', 'em_lote'], true) || ! empty($nota->portal['tentativa_emissao'])
            || in_array($nota->portal['estado'] ?? '', ['salvando', 'emitindo', 'emitida', 'incerta'], true)) {
            $this->falhar('Esta nota não pode ser alterada com segurança.');
        }
        $snapshot = $atualizarCadastros ? $this->snapshotAtual($empresa, $nota) : $nota->snapshot;
        if (! $atualizarCadastros && ($nota->importacao_id !== null || $nota->recorrencia_id !== null)) {
            $servico = Servico::daEmpresa($empresa)->where('ativo', true)->lockForUpdate()->findOrFail($nota->servico_id);
            $snapshot['servico'] = $servico->only($servico->getFillable());
        }
        $snapshot = $this->snapshotTributacaoAtual($empresa, $nota, $snapshot, $recarregar);
        if (self::ordenarSnapshot($snapshot) === self::ordenarSnapshot($nota->snapshot)) {
            return false;
        }
        $antes = $this->estado($nota);
        $nota->snapshot = $snapshot;
        if ($nota->portal) {
            $nota->portal = array_diff_key([...$nota->portal, 'estado' => 'alterada'], array_flip(['resumo', 'hash', 'versao']));
        }
        $this->salvarEvento($empresa, $nota, 'atualizar_tributacao', $antes);

        return true;
    }

    public function atualizarRascunho(int $empresaId, int $notaId, int $versao): void
    {
        abort_unless($this->preparo->podeEmitir() && (int) session('empresa_selecionada_id') === $empresaId, 403);
        DB::transaction(function () use ($empresaId, $notaId, $versao) {
            $empresa = $this->bloquear($empresaId);
            $nota = Nota::daEmpresa($empresa)->where('status', 'rascunho')->whereNull('lote_id')->lockForUpdate()->findOrFail($notaId);
            if ($nota->versao !== $versao) {
                $this->falhar('A nota mudou. Abra novamente.');
            }
            $this->atualizarNotaParaEmissao($empresa, $nota, true, true);
        });
    }

    private static function ordenarSnapshot(array $snapshot): array
    {
        ksort($snapshot);
        foreach ($snapshot as &$valor) {
            if (is_array($valor)) {
                $valor = self::ordenarSnapshot($valor);
            }
        }

        return $snapshot;
    }

    private function estado(Nota $nota): array
    {
        return $nota->only(['tomador_id', 'servico_id', 'competencia', 'descricao', 'valor', 'status', 'snapshot', 'lote_id', 'versao', 'recorrencia_id', 'recorrencia_competencia']);
    }

    private function salvarEvento(Empresa $empresa, Nota $nota, string $acao, array $antes): void
    {
        $nota->versao = (int) $nota->versao + 1;
        $nota->save();
        $evento = new ConferenciaEvento(['nota_id' => $nota->id, 'usuario_id' => auth()->id(), 'acao' => $acao, 'antes' => $antes, 'depois' => $this->estado($nota)]);
        $evento->empresa_id = $empresa->id;
        $evento->empresa_operadora_id = $empresa->empresa_operadora_id;
        $evento->save();
    }

    private function falhar(string $mensagem): never
    {
        throw ValidationException::withMessages(['conferencia' => $mensagem]);
    }
}
