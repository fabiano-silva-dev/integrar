<?php

namespace App\Services\Nfse;

use App\Models\Empresa;
use App\Models\Nfse\Recorrencia;
use App\Models\Nfse\RecorrenciaReajuste;
use App\Models\Nfse\RecorrenciaSugestao;
use App\Models\Nfse\Servico;
use App\Models\Nfse\Tomador;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Sugere contratos de recorrência a partir das NFS-e já emitidas (acervo), sem IA: agrupa por tomador e serviço,
 * monta a série mensal, propõe valor, dia e início e explica a confiança. Nada é emitido; só contratos são criados.
 */
class AssistenteRecorrenciasNfse
{
    public const VERSAO = 'det-1';

    public const MESES = 6;

    /** Variação aceita em relação ao valor sugerido (10%); parâmetro de calibração, não regra legal. */
    public const TOLERANCIA = 0.10;

    private const LIMITE_NOTAS = 8000;

    public const CONFIANCAS = ['alta' => 'Alta', 'media' => 'Média', 'baixa' => 'Baixa'];

    public function __construct(private PreparacaoNfse $preparo, private RecorrenciasNfse $recorrencias) {}

    public function analisar(int $empresaId, ?CarbonImmutable $hoje = null): array
    {
        $empresa = $this->preparo->empresa($empresaId);
        $atual = ($hoje ?? CarbonImmutable::now())->startOfMonth();
        $fim = $atual->subMonth();
        $inicio = $fim->subMonths(self::MESES - 1);
        $meses = [];
        for ($m = $inicio; $m <= $fim; $m = $m->addMonth()) {
            $meses[] = $m->format('Y-m');
        }

        $notas = app(AcervoHistoricoNfse::class)->notas($empresa)->where('situacao', 'P100_GERADA')->whereNull('cancelado_em')
            ->whereBetween('competencia', [$inicio->format('Y-m'), $atual->format('Y-m')])->where('valor_total', '>', 0)
            ->orderBy('competencia')->orderBy('data_emissao')->orderBy('id')->limit(self::LIMITE_NOTAS + 1)
            ->get(['id', 'numero', 'chave_acesso', 'competencia', 'data_emissao', 'valor_total', 'cnpj_destinatario', 'nome_destinatario',
                'nfse_tomador_id', 'nfse_servico_id', 'nfse_grupo', 'nfse_evidencia']);
        $limiteExcedido = $notas->count() > self::LIMITE_NOTAS;
        // A mesma NFS-e pode chegar por mais de uma coleta: conta uma vez pela chave fiscal.
        $notas = $notas->take(self::LIMITE_NOTAS)->unique(fn ($n) => $n->chave_acesso ?: 'id:'.$n->id)->values();
        $cobertos = $notas->pluck('competencia')->intersect($meses)->unique()->sort()->values()->all();

        $documento = fn ($n) => preg_replace('/\D/', '', (string) ($n->cnpj_destinatario ?: ($n->nfse_evidencia['tomador']['documento'] ?? '')));
        $tomadores = Tomador::daEmpresa($empresa)->where(fn ($q) => $q->whereIn('id', $notas->pluck('nfse_tomador_id')->filter()->unique())
            ->orWhereIn('documento', $notas->map($documento)->filter()->unique()))->get();
        $porDocumento = $tomadores->groupBy('documento')->filter(fn ($g) => $g->count() === 1)->map->first();
        $tomadores = $tomadores->keyBy('id');
        // Um grupo fiscal do acervo aponta para um serviço quando todas as notas vinculadas concordam.
        $servicoDoGrupo = $notas->whereNotNull('nfse_grupo')->whereNotNull('nfse_servico_id')->groupBy('nfse_grupo')
            ->map(fn ($g) => $g->pluck('nfse_servico_id')->unique())->filter(fn ($ids) => $ids->count() === 1)->map->first();
        $servicos = Servico::daEmpresa($empresa)->whereIn('id', $notas->pluck('nfse_servico_id')->merge($servicoDoGrupo->values())->filter()->unique())->get()->keyBy('id');

        $grupos = [];
        $semIdentificacao = 0;
        foreach ($notas as $n) {
            $doc = $documento($n);
            $tomador = $n->nfse_tomador_id ? $tomadores->get($n->nfse_tomador_id) : $porDocumento->get($doc);
            $chaveTomador = $tomador ? 't:'.$tomador->id : (preg_match('/^(\d{11}|\d{14})$/D', $doc) ? 'd:'.$doc : null);
            if (! $chaveTomador) {
                $semIdentificacao++;
                continue;
            }
            $chaveServico = $n->nfse_grupo ? 'g:'.substr($n->nfse_grupo, 0, 40) : ($n->nfse_servico_id ? 's:'.$n->nfse_servico_id : 'x');
            $grupos[$chaveTomador.'|'.$chaveServico][] = ['nota' => $n, 'tomador' => $tomador, 'servico_id' => $n->nfse_servico_id ?? $servicoDoGrupo->get($n->nfse_grupo)];
        }

        $contratos = Recorrencia::daEmpresa($empresa)->where(fn ($q) => $q->whereNull('fim')->orWhere('fim', '>=', $atual->toDateString()))->get();
        $precos = RecorrenciaReajuste::daEmpresa($empresa)->whereIn('recorrencia_id', $contratos->pluck('id'))->where('vigencia', '<=', $atual->toDateString())
            ->orderByDesc('vigencia')->get()->unique('recorrencia_id')->keyBy('recorrencia_id');
        $decisoes = RecorrenciaSugestao::daEmpresa($empresa)->whereIn('chave', array_keys($grupos))->get()->keyBy('chave');

        $candidatos = [];
        foreach ($grupos as $chave => $itens) {
            $c = $this->candidato($chave, collect($itens), $meses, $cobertos, $atual, $servicos, $contratos, $precos, $decisoes->get($chave));
            if ($c) {
                $candidatos[] = $c;
            }
        }
        $ordem = ['apta' => 0, 'pendente' => 1, 'baixa' => 2, 'existente' => 3, 'ignorada' => 4];
        usort($candidatos, fn ($a, $b) => [$ordem[$a['estado']], array_search($a['confianca'], array_keys(self::CONFIANCAS)), mb_strtolower($a['tomador'])]
            <=> [$ordem[$b['estado']], array_search($b['confianca'], array_keys(self::CONFIANCAS)), mb_strtolower($b['tomador'])]);

        return [
            'meses' => $meses, 'cobertos' => $cobertos, 'atual' => $atual->format('Y-m'), 'notas' => $notas->whereIn('competencia', $meses)->count(),
            'sem_identificacao' => $semIdentificacao, 'limite_excedido' => $limiteExcedido, 'candidatos' => $candidatos,
        ];
    }

    private function candidato(string $chave, Collection $itens, array $meses, array $cobertos, CarbonImmutable $atual, Collection $servicos,
        Collection $contratos, Collection $precos, ?RecorrenciaSugestao $decisao): ?array
    {
        $janela = $itens->filter(fn ($i) => in_array($i['nota']->competencia, $meses, true));
        if ($janela->isEmpty()) {
            return null;
        }
        $valor = fn ($i) => (string) $i['nota']->valor_total;
        $medianaGeral = $this->mediana($janela->map($valor)->all());
        // Em cada mês fica a nota mais próxima do valor típico; as demais são cobranças adicionais.
        $ocorrencias = $extras = [];
        foreach ($janela->groupBy(fn ($i) => $i['nota']->competencia) as $mes => $doMes) {
            $ordenadas = $doMes->sortBy(fn ($i) => [abs((float) $valor($i) - (float) $medianaGeral), $i['nota']->id])->values();
            $ocorrencias[$mes] = $ordenadas->first();
            foreach ($ordenadas->slice(1) as $extra) {
                $extras[] = $extra;
            }
        }
        ksort($ocorrencias);
        $valores = array_values(array_map($valor, $ocorrencias));
        $n = count($valores);
        $varios = count(array_filter($janela->groupBy(fn ($i) => $i['nota']->competencia)->all(), fn ($g) => count($g) > 1));
        $moeda = fn ($v) => 'R$ '.ConferenciaNfse::formatarValor((string) $v);
        $favor = $contra = [];
        $revisarUltima = false;
        $reajuste = null;

        // Valor: patamar mais recente repetido (reajuste sustentado), valor habitual ou mediana.
        $ultimo = $valores[$n - 1];
        $sequencia = 1;
        for ($i = $n - 2; $i >= 0 && $this->proximo($valores[$i], $ultimo, 0.005); $i--) {
            $sequencia++;
        }
        $anteriores = array_slice($valores, 0, $n - $sequencia);
        if ($sequencia >= 2) {
            $sugerido = $ultimo;
            if ($anteriores !== []) {
                $antes = $this->habitual($anteriores);
                if (! $this->proximo($antes, $ultimo, 0.01)) {
                    $inicioPatamar = array_keys($ocorrencias)[$n - $sequencia];
                    $reajuste = ['anterior' => $antes, 'percentual' => round(((float) $ultimo / (float) $antes - 1) * 100, 1), 'desde' => $inicioPatamar];
                    $favor[] = ($reajuste['percentual'] >= 0 ? 'Reajuste de ' : 'Redução de ').str_replace('.', ',', (string) abs($reajuste['percentual'])).'% desde '
                        .CarbonImmutable::createFromFormat('!Y-m', $inicioPatamar)->format('m/Y').' (antes '.$moeda($antes).')';
                }
            }
            $favor[] = 'Valor igual nos últimos '.$sequencia.' meses';
        } elseif ($n >= 3 && ! $this->proximo($ultimo, $this->habitual(array_slice($valores, 0, -1)), self::TOLERANCIA)) {
            $sugerido = $this->habitual(array_slice($valores, 0, -1));
            $revisarUltima = true;
            $contra[] = 'A última nota ('.$moeda($ultimo).') ficou fora do padrão. Confira o valor.';
        } else {
            $sugerido = $this->habitual($valores);
        }
        // A última nota já sinalizada como fora do padrão não conta de novo como variação.
        $recentes = array_slice($revisarUltima ? array_slice($valores, 0, -1) : $valores, -3);
        $dispersao = max(array_map(fn ($v) => abs((float) $v - (float) $sugerido) / (float) $sugerido, $recentes));
        if (! $revisarUltima && $dispersao > self::TOLERANCIA) {
            $contra[] = 'Valores variam até '.number_format($dispersao * 100, 0, ',', '.').'% nos últimos meses';
        } elseif (! $revisarUltima && $dispersao > 0.005) {
            $favor[] = 'Variação pequena de valor (até '.number_format($dispersao * 100, 1, ',', '.').'%)';
        }

        $cob = count($cobertos);
        array_unshift($favor, 'Cobrado em '.$n.' de '.$cob.' '.($cob === 1 ? 'mês' : 'meses').' do acervo');
        if ($cob < self::MESES) {
            $contra[] = 'O acervo só tem notas de '.$cob.' dos últimos '.self::MESES.' meses';
        }
        $recente = array_intersect(array_keys($ocorrencias), array_slice($cobertos, -2)) !== [];
        if (! $recente) {
            $contra[] = 'Sem nota nos meses mais recentes do acervo; o contrato pode ter terminado';
        } elseif (! in_array(end($cobertos), array_keys($ocorrencias), true)) {
            $contra[] = 'Sem nota em '.CarbonImmutable::createFromFormat('!Y-m', end($cobertos))->format('m/Y');
        }
        if ($extras !== []) {
            $contra[] = count($extras).' '.(count($extras) === 1 ? 'nota adicional ficou' : 'notas adicionais ficaram').' fora da mensalidade';
        }
        $variosMeses = $n >= 2 && $varios * 2 >= $n;
        if ($variosMeses) {
            $contra[] = 'Mais de uma nota por mês na maioria dos meses; pode haver mais de um contrato';
        }

        $confianca = match (true) {
            $n < 3 || ! $recente || $dispersao > self::TOLERANCIA || $variosMeses => 'baixa',
            $n >= 5 && $cob >= 5 && ! $revisarUltima => 'alta',
            default => 'media',
        };

        $dias = array_map(fn ($i) => (int) $i['nota']->data_emissao?->day ?: 1, array_values($ocorrencias));
        sort($dias);
        $dia = $dias[intdiv(count($dias), 2)];
        if (max($dias) - min($dias) > 10) {
            $contra[] = 'O dia de emissão varia (do dia '.min($dias).' ao '.max($dias).')';
        }
        $jaNoMes = $itens->contains(fn ($i) => $i['nota']->competencia === $atual->format('Y-m'));
        $inicio = $jaNoMes ? $atual->addMonth()->format('Y-m') : $atual->format('Y-m');
        if ($jaNoMes) {
            $favor[] = 'Já faturado em '.$atual->format('m/Y').'; o contrato começa no mês seguinte';
        }

        $ultimaNota = end($ocorrencias)['nota'];
        $tomador = end($ocorrencias)['tomador'];
        $servicoId = collect($ocorrencias)->pluck('servico_id')->filter()->last() ?? $janela->pluck('servico_id')->filter()->last();
        $servico = $servicoId ? $servicos->get($servicoId) : null;
        $descricaoXml = trim((string) ($ultimaNota->nfse_evidencia['servico']['descricao'] ?? ''));
        $descricao = $this->descricao($ocorrencias, $servico);

        [$pendencia, $textoPendencia] = match (true) {
            ! $tomador => ['tomador', 'Tomador sem cadastro'],
            ! $tomador->ativo => ['tomador_inativo', 'Tomador inativo'],
            ! $servico => ['servico', 'Serviço não identificado: escolha o serviço do contrato'],
            ! $servico->ativo => ['servico', 'Serviço inativo: escolha outro serviço'],
            default => [null, null],
        };
        $existente = $tomador && $servico ? $contratos->first(fn ($r) => (int) $r->tomador_id === (int) $tomador->id && (int) $r->servico_id === (int) $servico->id) : null;
        if ($existente && ($preco = $precos->get($existente->id)) && ! $this->proximo((string) $preco->valor, $sugerido, 0.01)) {
            $contra[] = 'O contrato atual está em '.$moeda($preco->valor).'; o acervo indica '.$moeda($sugerido).'. Altere o valor do contrato se for o caso.';
        }
        $ultimaCompetencia = array_key_last($ocorrencias);
        $ignorada = $decisao?->status === RecorrenciaSugestao::IGNORADA && $decisao->ultima_competencia >= $ultimaCompetencia;
        if ($decisao?->status === RecorrenciaSugestao::IGNORADA && ! $ignorada) {
            $favor[] = 'Há notas novas desde que esta sugestão foi ignorada';
        }
        $estado = match (true) {
            $existente !== null || $decisao?->status === RecorrenciaSugestao::CRIADA => 'existente',
            $ignorada => 'ignorada',
            $confianca === 'baixa' => 'baixa',
            $pendencia !== null => 'pendente',
            default => 'apta',
        };
        $idsExtras = array_flip(array_map(fn ($i) => $i['nota']->id, $extras));
        $evidencias = array_merge(array_map(fn ($i) => $i['nota']->id, array_values($ocorrencias)), array_map(fn ($i) => $i['nota']->id, $extras));
        sort($evidencias);
        $base = [
            'chave' => $chave, 'estado' => $estado, 'confianca' => $confianca, 'pendencia' => $pendencia, 'texto_pendencia' => $textoPendencia,
            'tomador' => $tomador?->nome ?? (string) $ultimaNota->nome_destinatario, 'tomador_id' => $tomador?->id,
            'documento' => $tomador?->documento ?? preg_replace('/\D/', '', (string) $ultimaNota->cnpj_destinatario),
            'servico' => $servico?->nome ?? ($descricaoXml !== '' ? mb_strimwidth($descricaoXml, 0, 60, '…') : 'Serviço não identificado'),
            'servico_id' => $servico?->id, 'valor' => $sugerido, 'reajuste' => $reajuste, 'dia' => $dia, 'inicio' => $inicio, 'descricao' => $descricao,
            'meses_cobrados' => $n, 'meses_cobertos' => $cob,
            'serie' => array_map(fn ($m) => isset($ocorrencias[$m]) ? (string) $ocorrencias[$m]['nota']->valor_total : null, array_combine($meses, $meses)),
            'notas' => array_map(fn ($i) => ['id' => $i['nota']->id, 'numero' => (string) $i['nota']->numero, 'competencia' => $i['nota']->competencia,
                'data' => $i['nota']->data_emissao?->format('Y-m-d'), 'valor' => (string) $i['nota']->valor_total,
                'descricao' => trim((string) ($i['nota']->nfse_evidencia['servico']['descricao'] ?? '')), 'extra' => isset($idsExtras[$i['nota']->id])],
                $janela->sortBy(fn ($i) => [$i['nota']->competencia, $i['nota']->id])->values()->all()),
            'a_favor' => $favor, 'contra' => $contra, 'ultima_competencia' => $ultimaCompetencia, 'evidencias' => $evidencias,
            'existente' => $existente ? ['id' => $existente->id, 'referencia' => $existente->referencia] : null,
        ];
        $base['hash'] = hash('sha256', json_encode(array_intersect_key($base, array_flip(['chave', 'valor', 'dia', 'inicio', 'tomador_id', 'servico_id', 'evidencias', 'descricao'])), JSON_THROW_ON_ERROR));

        return $base;
    }

    /**
     * Cria os contratos escolhidos com os dados confirmados pelo usuário. Cada sugestão é conferida de novo; a que mudou,
     * já tem contrato ou foi criada em outra sessão não gera outro. Nenhuma nota é criada nem emitida.
     *
     * @param  array<string, array{hash: string, valor: string, descricao: string, dia: int, inicio: string, fim?: ?string, servico_id?: ?int}>  $itens
     */
    public function criar(int $empresaId, array $itens): array
    {
        $empresa = $this->preparo->empresa($empresaId);
        Validator::make(['itens' => $itens], ['itens' => 'required|array|min:1|max:'.RecorrenciasNfse::LIMITE, 'itens.*.hash' => 'required|string|size:64'],
            ['itens.required' => 'Selecione ao menos uma sugestão.'])->validate();

        return DB::transaction(function () use ($empresa, $itens) {
            Empresa::query()->where('empresa_operadora_id', $empresa->empresa_operadora_id)->where('ativo', true)->lockForUpdate()->findOrFail($empresa->id);
            $candidatos = collect($this->analisar($empresa->id)['candidatos'])->keyBy('chave');
            $criadas = $existentes = $pendencias = [];
            foreach ($itens as $chave => $item) {
                $c = $candidatos->get($chave);
                $resumo = ['chave' => $chave, 'tomador' => $c['tomador'] ?? 'Sugestão', 'servico' => $c['servico'] ?? ''];
                if (! $c || ! hash_equals($c['hash'], (string) $item['hash'])) {
                    $pendencias[] = $resumo + ['motivo' => 'As notas desta sugestão mudaram. Abra o assistente de novo e revise.'];
                    continue;
                }
                $servicoId = (int) ($item['servico_id'] ?? 0) ?: $c['servico_id'];
                if ($c['estado'] === 'existente' || ($c['tomador_id'] && $servicoId && Recorrencia::daEmpresa($empresa)->where('tomador_id', $c['tomador_id'])
                    ->where('servico_id', $servicoId)->where(fn ($q) => $q->whereNull('fim')->orWhere('fim', '>=', ($item['inicio'] ?? $c['inicio']).'-01'))->lockForUpdate()->exists())) {
                    $existentes[] = $resumo;
                    continue;
                }
                if (! in_array($c['estado'], ['apta', 'pendente', 'baixa'], true) || in_array($c['pendencia'], ['tomador', 'tomador_inativo'], true) || ! $servicoId) {
                    $pendencias[] = $resumo + ['motivo' => $c['texto_pendencia'] ?? 'Esta sugestão não está pronta para virar contrato.'];
                    continue;
                }
                try {
                    $r = DB::transaction(fn () => $this->recorrencias->cadastrar($empresa->id, [
                        'referencia' => null, 'tomador_id' => $c['tomador_id'], 'servico_id' => $servicoId, 'inicio' => $item['inicio'] ?? $c['inicio'],
                        'fim' => filled($item['fim'] ?? null) ? $item['fim'] : null, 'dia' => $item['dia'] ?? $c['dia'],
                        'valor' => $item['valor'] ?? $c['valor'], 'descricao' => $item['descricao'] ?? $c['descricao'],
                    ]));
                } catch (ValidationException $e) {
                    $pendencias[] = $resumo + ['motivo' => (string) collect($e->errors())->flatten()->first()];
                    continue;
                }
                $this->registrar($empresa, $c, RecorrenciaSugestao::CRIADA, $r->id, (string) ($item['valor'] ?? $c['valor']));
                $criadas[] = $resumo + ['referencia' => $r->referencia, 'valor' => (string) ($item['valor'] ?? $c['valor'])];
            }

            return ['criadas' => $criadas, 'existentes' => $existentes, 'pendencias' => $pendencias];
        });
    }

    /** Ignora a sugestão até surgirem notas de competências mais novas para o mesmo tomador e serviço. */
    public function ignorar(int $empresaId, string $chave, string $hash): void
    {
        $empresa = $this->preparo->empresa($empresaId);
        DB::transaction(function () use ($empresa, $chave, $hash) {
            Empresa::query()->where('empresa_operadora_id', $empresa->empresa_operadora_id)->lockForUpdate()->findOrFail($empresa->id);
            $c = collect($this->analisar($empresa->id)['candidatos'])->firstWhere('chave', $chave);
            if (! $c || ! hash_equals($c['hash'], $hash) || $c['estado'] === 'existente') {
                throw ValidationException::withMessages(['assistente' => 'Esta sugestão mudou. Confira a lista atualizada.']);
            }
            $this->registrar($empresa, $c, RecorrenciaSugestao::IGNORADA);
        });
    }

    public function restaurar(int $empresaId, string $chave): void
    {
        $empresa = $this->preparo->empresa($empresaId);
        RecorrenciaSugestao::daEmpresa($empresa)->where('chave', $chave)->where('status', RecorrenciaSugestao::IGNORADA)->delete();
    }

    /** Cadastra (a partir da nota do acervo) ou reativa o tomador que impede a sugestão de virar contrato. */
    public function prepararTomador(int $empresaId, string $chave): void
    {
        $empresa = $this->preparo->empresa($empresaId);
        $c = collect($this->analisar($empresa->id)['candidatos'])->firstWhere('chave', $chave);
        abort_unless($c && in_array($c['pendencia'], ['tomador', 'tomador_inativo'], true), 422);
        if ($c['pendencia'] === 'tomador_inativo') {
            $t = Tomador::daEmpresa($empresa)->findOrFail($c['tomador_id']);
            $this->preparo->salvarTomador($empresa->id, $t->id, ['ativo' => true] + $t->only($t->getFillable()));

            return;
        }
        $nota = app(AcervoHistoricoNfse::class)->notas($empresa)->whereKey(end($c['notas'])['id'])->firstOrFail(['id', 'nome_destinatario', 'cnpj_destinatario', 'nfse_evidencia']);
        $campos = array_intersect_key(array_filter($nota->nfse_evidencia['tomador'] ?? [], fn ($v) => $v !== null), array_flip((new Tomador)->getFillable()));
        $campos += ['documento' => $c['documento'], 'nome' => (string) $nota->nome_destinatario];
        if (isset($campos['codigo_municipio_ibge']) && empty($campos['uf'])) {
            $campos['uf'] = app(MunicipiosIbge::class)->uf($campos['codigo_municipio_ibge']);
        }
        $this->preparo->salvarTomador($empresa->id, null, ['ativo' => true] + $campos);
    }

    private function registrar(Empresa $empresa, array $c, string $status, ?int $recorrenciaId = null, ?string $valor = null): void
    {
        $registro = RecorrenciaSugestao::daEmpresa($empresa)->where('chave', $c['chave'])->lockForUpdate()->first() ?? new RecorrenciaSugestao(['chave' => $c['chave']]);
        $registro->fill(['status' => $status, 'recorrencia_id' => $recorrenciaId, 'valor' => $valor, 'ultima_competencia' => $c['ultima_competencia'],
            'evidencias' => $c['evidencias'], 'versao_analise' => self::VERSAO]);
        $registro->empresa_id = $empresa->id;
        $registro->empresa_operadora_id = $empresa->empresa_operadora_id;
        $registro->usuario_id = auth()->id();
        $registro->save();
    }

    /** Descrição reutilizável: troca o mês/ano de cada nota por {mes}/{ano}; sem isso, usa o modelo do serviço cadastrado. */
    private function descricao(array $ocorrencias, ?Servico $servico): string
    {
        $modelos = collect($ocorrencias)->map(function ($i, $mes) {
            $texto = trim(preg_replace('/\s+/u', ' ', (string) ($i['nota']->nfse_evidencia['servico']['descricao'] ?? '')));
            [$ano, $m] = explode('-', $mes);

            return preg_replace('~\b0?'.(int) $m.'/'.$ano.'\b~', '{mes}/{ano}', $texto);
        })->filter()->countBy()->sortDesc();
        $modelo = (string) $modelos->keys()->first();
        if (str_contains($modelo, '{mes}') && DescricaoNfse::temConteudo($modelo)) {
            return mb_substr($modelo, 0, 2000);
        }

        return $servico?->descricao ?: mb_substr($modelo, 0, 2000);
    }

    private function proximo(string $a, string $b, float $tolerancia): bool
    {
        return (float) $b > 0 && abs((float) $a - (float) $b) / (float) $b <= $tolerancia;
    }

    /** Valor que mais se repete; sem repetição, a mediana. */
    private function habitual(array $valores): string
    {
        $contagem = array_count_values(array_map(fn ($v) => number_format((float) $v, 2, '.', ''), $valores));
        arsort($contagem);
        $maisComum = array_key_first($contagem);

        return $contagem[$maisComum] >= 2 ? $maisComum : $this->mediana($valores);
    }

    private function mediana(array $valores): string
    {
        $v = array_map('floatval', $valores);
        sort($v);
        $meio = intdiv(count($v), 2);
        $m = count($v) % 2 ? $v[$meio] : ($v[$meio - 1] + $v[$meio]) / 2;

        return number_format($m, 2, '.', '');
    }
}
