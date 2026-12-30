<?php

namespace App\Services\Nfse;

use App\Models\Empresa;
use App\Models\Nfse\Recorrencia;
use App\Models\Nfse\RecorrenciaInterpretacao;
use App\Models\Nfse\RecorrenciaReajuste;
use App\Models\Nfse\RecorrenciaSugestao;
use App\Models\Nfse\Servico;
use App\Models\Nfse\Tomador;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Sugere contratos de recorrência a partir das NFS-e já emitidas (acervo): agrupa por tomador e serviço,
 * monta a série mensal, propõe valor, dia e início e explica a confiança. Quando o escritório tem IA, a leitura
 * validada dela separa cobranças eventuais e serviços distintos e propõe descrição; o valor segue calculado
 * pelas notas. Nada é emitido; só contratos são criados.
 */
class AssistenteRecorrenciasNfse
{
    public const VERSAO = 'det-2';

    public const MESES = 6;

    private const PALAVRAS_DE_PERIODO = ['a', 'ao', 'aos', 'as', 'o', 'os', 'de', 'do', 'da', 'dos', 'das', 'e', 'em', 'no', 'na', 'para', 'pelo', 'pela',
        'mes', 'mês', 'meses', 'referente', 'referentes', 'ref', 'refer', 'relativo', 'relativa', 'competencia', 'competência', 'periodo', 'período', 'ano'];

    /** Variação aceita em relação ao valor sugerido (10%); parâmetro de calibração, não regra legal. */
    public const TOLERANCIA = 0.10;

    private const LIMITE_NOTAS = 8000;

    public const CONFIANCAS = ['alta' => 'Alta', 'media' => 'Média', 'baixa' => 'Baixa'];

    public function __construct(private PreparacaoNfse $preparo, private RecorrenciasNfse $recorrencias) {}

    public function analisar(int $empresaId, ?CarbonImmutable $hoje = null, bool $comDadosIa = false): array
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
        // O grupo fiscal do acervo (nfse_grupo) inclui a descrição inteira e muda todo mês quando ela traz a competência;
        // a série usa a família do serviço: código de tributação mais a descrição sem números nem nomes de mês.
        $familias = $notas->mapWithKeys(fn ($n) => [$n->id => self::familia($n->nfse_evidencia['servico'] ?? null)]);
        // Uma família aponta para um serviço quando todas as notas vinculadas concordam.
        $servicoDoGrupo = $notas->filter(fn ($n) => $n->nfse_servico_id && $familias[$n->id])->groupBy(fn ($n) => $familias[$n->id])
            ->map(fn ($g) => $g->pluck('nfse_servico_id')->unique())->filter(fn ($ids) => $ids->count() === 1)->map->first();
        $servicos = Servico::daEmpresa($empresa)->whereIn('id', $notas->pluck('nfse_servico_id')->merge($servicoDoGrupo->values())->filter()->unique())->get()->keyBy('id');

        $grupos = [];
        $semIdentificacao = 0;
        $semXml = $notas->filter(fn ($n) => in_array($n->competencia, $meses, true) && ! $familias[$n->id])->count();
        foreach ($notas as $n) {
            $doc = $documento($n);
            $tomador = $n->nfse_tomador_id ? $tomadores->get($n->nfse_tomador_id) : $porDocumento->get($doc);
            $chaveTomador = $tomador ? 't:'.$tomador->id : (preg_match('/^(\d{11}|\d{14})$/D', $doc) ? 'd:'.$doc : null);
            if (! $chaveTomador) {
                $semIdentificacao++;
                continue;
            }
            $familia = $familias[$n->id];
            $chaveServico = $familia ?? ($n->nfse_servico_id ? 's:'.$n->nfse_servico_id : 'x');
            $grupos[$chaveTomador.'|'.$chaveServico][] = ['nota' => $n, 'tomador' => $tomador, 'servico_id' => $n->nfse_servico_id ?? ($familia ? $servicoDoGrupo->get($familia) : null)];
        }
        // Nota ainda sem XML conferido não tem família: entra na série do tomador quando ele tem uma única família conhecida.
        foreach (array_keys($grupos) as $chave) {
            [$tomadorChave, $servicoChave] = explode('|', $chave, 2);
            if (str_starts_with($servicoChave, 'f:')) {
                continue;
            }
            $outras = array_values(array_filter(array_keys($grupos), fn ($k) => str_starts_with($k, $tomadorChave.'|f:')));
            if (count($outras) === 1) {
                $grupos[$outras[0]] = array_merge($grupos[$outras[0]], $grupos[$chave]);
                unset($grupos[$chave]);
            }
        }
        foreach ($grupos as &$itensDoGrupo) {
            usort($itensDoGrupo, fn ($a, $b) => [$a['nota']->competencia, $a['nota']->data_emissao, $a['nota']->id] <=> [$b['nota']->competencia, $b['nota']->data_emissao, $b['nota']->id]);
        }
        unset($itensDoGrupo);

        $contratos = Recorrencia::daEmpresa($empresa)->where(fn ($q) => $q->whereNull('fim')->orWhere('fim', '>=', $atual->toDateString()))->get();
        $precos = RecorrenciaReajuste::daEmpresa($empresa)->whereIn('recorrencia_id', $contratos->pluck('id'))->where('vigencia', '<=', $atual->toDateString())
            ->orderByDesc('vigencia')->get()->unique('recorrencia_id')->keyBy('recorrencia_id');
        $interpretacoes = RecorrenciaInterpretacao::daEmpresa($empresa)->whereIn('chave', array_keys($grupos))->get()->keyBy('chave');
        $leitor = app(InterpretacaoIaRecorrenciasNfse::class);

        // A leitura da IA só vale para as mesmas notas que ela viu; um grupo pode virar mais de uma sugestão.
        $partes = [];
        foreach ($grupos as $chave => $itens) {
            $itens = collect($itens);
            $janela = $itens->filter(fn ($i) => in_array($i['nota']->competencia, $meses, true));
            if ($janela->isEmpty()) {
                continue;
            }
            $servicoId = $janela->pluck('servico_id')->filter()->last();
            $nomes = $itens->map(fn ($i) => $i['tomador']?->nome)->merge($itens->map(fn ($i) => $i['nota']->nome_destinatario))->filter()->unique()->values()->all();
            [$dados, $ids] = $leitor->dados($janela, $servicoId ? $servicos->get($servicoId)?->nome : null, $nomes);
            $impressao = $leitor->impressao($dados);
            $registro = $interpretacoes->get($chave);
            $leitura = $registro && hash_equals($registro->impressao, $impressao) ? $registro : null;
            $resultado = $leitura?->status === RecorrenciaInterpretacao::VALIDA ? $leitura->resultado : null;
            $ia = ['estado' => $resultado ? 'aplicada' : ($leitura ? 'invalida' : 'sem'), 'base' => $chave,
                'elegivel' => ! $leitura && $janela->count() >= 2 && $janela->count() <= InterpretacaoIaRecorrenciasNfse::MAX_NOTAS,
                'dados' => $comDadosIa ? ['dados' => $dados, 'ids' => $ids, 'impressao' => $impressao] : null];
            foreach ($this->partes($chave, $itens, $resultado) as [$chaveParte, $itensParte, $leituraParte]) {
                $partes[] = [$chaveParte, $itensParte, $leituraParte, $ia];
            }
        }
        $decisoes = RecorrenciaSugestao::daEmpresa($empresa)->whereIn('chave', array_column($partes, 0))->get()->keyBy('chave');

        $candidatos = [];
        foreach ($partes as [$chave, $itens, $leitura, $ia]) {
            $c = $this->candidato($chave, $itens, $meses, $cobertos, $atual, $servicos, $contratos, $precos, $decisoes->get($chave), $leitura);
            if (! $c) {
                continue;
            }
            $c['ia'] = ['estado' => $ia['estado'], 'base' => $ia['base'], 'elegivel' => $ia['elegivel'] && ! in_array($c['estado'], ['existente', 'ignorada'], true),
                'tipo' => $leitura['tipo'] ?? null, 'justificativa' => $leitura['justificativa'] ?? null, 'alertas' => $leitura['alertas'] ?? [],
                'dividida' => $leitura['dividida'] ?? false];
            if ($ia['dados'] && $c['ia']['elegivel']) {
                $c['ia']['dados'] = $ia['dados'];
            }
            $candidatos[] = $c;
        }
        $ordem = ['apta' => 0, 'pendente' => 1, 'baixa' => 2, 'existente' => 3, 'ignorada' => 4];
        usort($candidatos, fn ($a, $b) => [$ordem[$a['estado']], array_search($a['confianca'], array_keys(self::CONFIANCAS)), mb_strtolower($a['tomador'])]
            <=> [$ordem[$b['estado']], array_search($b['confianca'], array_keys(self::CONFIANCAS)), mb_strtolower($b['tomador'])]);

        return [
            'meses' => $meses, 'cobertos' => $cobertos, 'atual' => $atual->format('Y-m'), 'notas' => $notas->whereIn('competencia', $meses)->count(),
            'sem_identificacao' => $semIdentificacao, 'sem_xml' => $semXml, 'limite_excedido' => $limiteExcedido, 'candidatos' => $candidatos,
            'ia_pendentes' => count(array_filter($candidatos, fn ($c) => $c['ia']['elegivel'])),
        ];
    }

    /**
     * Separa o grupo conforme as linhas de serviço validadas da IA. Notas do mês atual (fora do que a IA viu)
     * ficam com a linha de valor mais próximo; as eventuais acompanham a primeira linha, fora da mensalidade.
     *
     * @return list<array{0: string, 1: Collection, 2: ?array}>
     */
    private function partes(string $chave, Collection $itens, ?array $resultado): array
    {
        $linhas = $resultado['linhas'] ?? [];
        $leitura = fn (?array $linha, bool $dividida) => $resultado === null ? null : [
            'tipo' => $resultado['tipo'], 'eventuais' => $resultado['eventuais'], 'descricao' => $linha['descricao'] ?? null, 'rotulo' => $linha['rotulo'] ?? null,
            'justificativa' => $resultado['justificativa'], 'alertas' => $resultado['alertas'], 'dividida' => $dividida,
        ];
        if (count($linhas) < 2) {
            return [[$chave, $itens, $leitura($linhas[0] ?? null, false)]];
        }
        $daLinha = [];
        foreach ($linhas as $k => $linha) {
            foreach ($linha['notas'] as $id) {
                $daLinha[$id] = $k;
            }
        }
        $eventuais = array_flip($resultado['eventuais']);
        $porLinha = array_fill(0, count($linhas), []);
        $soltas = [];
        foreach ($itens as $i) {
            $id = $i['nota']->id;
            match (true) {
                isset($daLinha[$id]) => $porLinha[$daLinha[$id]][] = $i,
                isset($eventuais[$id]) => $porLinha[0][] = $i,
                default => $soltas[] = $i,
            };
        }
        $medianas = array_map(fn ($lista) => (float) $this->mediana(array_map(fn ($i) => (string) $i['nota']->valor_total,
            array_filter($lista, fn ($i) => isset($daLinha[$i['nota']->id])))), $porLinha);
        foreach ($soltas as $i) {
            $alvo = collect($medianas)->sortBy(fn ($m) => abs($m - (float) $i['nota']->valor_total))->keys()->first();
            $porLinha[$alvo][] = $i;
        }
        $partes = [];
        foreach ($porLinha as $k => $lista) {
            // Chave estável pela descrição típica da linha, para guardar decisões entre análises.
            $chaveLinha = $chave.'|l:'.substr(sha1($this->modelo(array_filter($lista, fn ($i) => isset($daLinha[$i['nota']->id])))), 0, 10);
            while (isset($partes[$chaveLinha])) {
                $chaveLinha .= 'x';
            }
            $partes[$chaveLinha] = [$chaveLinha, collect($lista), $leitura($linhas[$k], true)];
        }

        return array_values($partes);
    }

    /**
     * Interpreta com a IA do escritório um lote das sugestões ainda sem leitura e guarda o resultado validado.
     * Falha ou resposta inválida nunca impede o uso das sugestões calculadas.
     *
     * @return array{estado: string, restantes: int, processadas: int}
     */
    public function interpretar(int $empresaId): array
    {
        $empresa = $this->preparo->empresa($empresaId);
        $consulta = app(ConsultaIaNfse::class);
        if (! $consulta->disponivel($empresa->empresa_operadora_id)) {
            return ['estado' => 'indisponivel', 'restantes' => 0, 'processadas' => 0];
        }
        $trava = Cache::lock('nfse-rec-ia:'.$empresa->empresa_operadora_id.':'.$empresa->id, 120);
        if (! $trava->get()) {
            return ['estado' => 'ocupado', 'restantes' => $this->analisar($empresa->id)['ia_pendentes'], 'processadas' => 0];
        }
        try {
            $todas = array_values(array_filter($this->analisar($empresa->id, null, true)['candidatos'], fn ($c) => $c['ia']['elegivel']));
            $lote = array_slice($todas, 0, InterpretacaoIaRecorrenciasNfse::LOTE);
            if ($lote === []) {
                return ['estado' => 'concluida', 'restantes' => 0, 'processadas' => 0];
            }
            $dados = [];
            foreach ($lote as $k => $c) {
                $dados['s'.($k + 1)] = $c['ia']['dados']['dados'];
            }
            $resposta = $consulta->consultar($empresa->empresa_operadora_id, InterpretacaoIaRecorrenciasNfse::INSTRUCAO, ['sugestoes' => $dados], 40);
            if ($resposta === null) {
                return ['estado' => 'falhou', 'restantes' => count($todas), 'processadas' => 0];
            }
            $leitor = app(InterpretacaoIaRecorrenciasNfse::class);
            foreach ($lote as $k => $c) {
                $resultado = $leitor->validar($resposta['dados']['sugestoes']['s'.($k + 1)] ?? null, $c['ia']['dados']['dados'], $c['ia']['dados']['ids']);
                $registro = RecorrenciaInterpretacao::daEmpresa($empresa)->where('chave', $c['ia']['base'])->first() ?? new RecorrenciaInterpretacao(['chave' => $c['ia']['base']]);
                $registro->fill(['impressao' => $c['ia']['dados']['impressao'], 'status' => $resultado ? RecorrenciaInterpretacao::VALIDA : RecorrenciaInterpretacao::INVALIDA,
                    'resultado' => $resultado, 'provedor' => $resposta['provedor'], 'modelo' => mb_substr($resposta['modelo'], 0, 100),
                    'versao' => InterpretacaoIaRecorrenciasNfse::VERSAO]);
                $registro->empresa_id = $empresa->id;
                $registro->empresa_operadora_id = $empresa->empresa_operadora_id;
                $registro->save();
            }
            $restantes = count($todas) - count($lote);

            return ['estado' => $restantes > 0 ? 'andamento' : 'concluida', 'restantes' => $restantes, 'processadas' => count($lote)];
        } finally {
            $trava->release();
        }
    }

    /**
     * Quantas sugestões prontas o acervo indica e o valor mensal delas, para o aviso fora do assistente.
     * Só reanalisa quando mudam notas, contratos, decisões, leituras da IA ou cadastros.
     *
     * @return array{quantidade: int, valor: string}
     */
    public function resumo(int $empresaId): array
    {
        $empresa = $this->preparo->empresa($empresaId);
        $marca = fn ($q) => [$q->max('updated_at'), $q->count()];
        $estado = [
            CarbonImmutable::now()->format('Y-m'), app(AcervoHistoricoNfse::class)->notas($empresa)->max('id'),
            $marca(app(AcervoHistoricoNfse::class)->notas($empresa)), $marca(Recorrencia::daEmpresa($empresa)), $marca(RecorrenciaReajuste::daEmpresa($empresa)),
            $marca(RecorrenciaSugestao::daEmpresa($empresa)), $marca(RecorrenciaInterpretacao::daEmpresa($empresa)),
            $marca(Tomador::daEmpresa($empresa)), $marca(Servico::daEmpresa($empresa)),
        ];
        $chave = 'nfse-rec-sugestoes:'.self::VERSAO.':'.$empresa->empresa_operadora_id.':'.$empresa->id.':'.hash('sha256', json_encode($estado));

        return Cache::remember($chave, now()->addDays(7), function () use ($empresa) {
            $prontas = collect($this->analisar($empresa->id)['candidatos'])->where('estado', 'apta');

            return ['quantidade' => $prontas->count(), 'valor' => ConferenciaNfse::total($prontas->map(fn ($c) => (object) ['valor' => $c['valor']])->all())];
        });
    }

    private function candidato(string $chave, Collection $itens, array $meses, array $cobertos, CarbonImmutable $atual, Collection $servicos,
        Collection $contratos, Collection $precos, ?RecorrenciaSugestao $decisao, ?array $leitura = null): ?array
    {
        $janela = $itens->filter(fn ($i) => in_array($i['nota']->competencia, $meses, true));
        if ($janela->isEmpty()) {
            return null;
        }
        // Cobranças que a IA leu como eventuais ficam fora da mensalidade; se seriam todas, vale o cálculo puro.
        $eventuais = array_flip($leitura['eventuais'] ?? []);
        $mensais = $janela->reject(fn ($i) => isset($eventuais[$i['nota']->id]));
        if ($mensais->isEmpty()) {
            $mensais = $janela;
            $eventuais = [];
        }
        $valor = fn ($i) => (string) $i['nota']->valor_total;
        $medianaGeral = $this->mediana($mensais->map($valor)->all());
        // Em cada mês fica a nota mais próxima do valor típico; as demais são cobranças adicionais.
        $ocorrencias = $extras = [];
        foreach ($mensais->groupBy(fn ($i) => $i['nota']->competencia) as $mes => $doMes) {
            $ordenadas = $doMes->sortBy(fn ($i) => [abs((float) $valor($i) - (float) $medianaGeral), $i['nota']->id])->values();
            $ocorrencias[$mes] = $ordenadas->first();
            foreach ($ordenadas->slice(1) as $extra) {
                $extras[] = $extra;
            }
        }
        ksort($ocorrencias);
        $valores = array_values(array_map($valor, $ocorrencias));
        $n = count($valores);
        $varios = count(array_filter($mensais->groupBy(fn ($i) => $i['nota']->competencia)->all(), fn ($g) => count($g) > 1));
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
        $nEventuais = $janela->filter(fn ($i) => isset($eventuais[$i['nota']->id]))->count();
        if ($nEventuais > 0) {
            $favor[] = 'A IA separou '.$nEventuais.' '.($nEventuais === 1 ? 'cobrança eventual, que ficou' : 'cobranças eventuais, que ficaram').' fora da mensalidade';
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
        if (($leitura['tipo'] ?? null) === 'eventual') {
            $confianca = 'baixa';
            $contra[] = 'Pela descrição, a IA entende que são cobranças eventuais, não mensalidade';
        } elseif (($leitura['tipo'] ?? null) === 'incerto' && $confianca === 'alta') {
            $confianca = 'media';
        }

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
        $descricao = $leitura['descricao'] ?? $this->descricao($ocorrencias, $servico);
        $dividida = (bool) ($leitura['dividida'] ?? false);

        [$pendencia, $textoPendencia] = match (true) {
            ! $tomador => ['tomador', 'Tomador sem cadastro'],
            ! $tomador->ativo => ['tomador_inativo', 'Tomador inativo'],
            ! $servico => ['servico', 'Serviço não identificado: escolha o serviço do contrato'],
            ! $servico->ativo => ['servico', 'Serviço inativo: escolha outro serviço'],
            default => [null, null],
        };
        // Linhas separadas pela IA podem ter o mesmo serviço: aí só o contrato de valor equivalente corresponde.
        $existente = $tomador && $servico ? $contratos->first(fn ($r) => (int) $r->tomador_id === (int) $tomador->id && (int) $r->servico_id === (int) $servico->id
            && (! $dividida || (($p = $precos->get($r->id)) && $this->proximo((string) $p->valor, $sugerido, self::TOLERANCIA)))) : null;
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
        $idsExtras = array_flip(array_map(fn ($i) => $i['nota']->id, $extras)) + $eventuais;
        $evidencias = $janela->map(fn ($i) => $i['nota']->id)->sort()->values()->all();
        sort($evidencias);
        $base = [
            'chave' => $chave, 'estado' => $estado, 'confianca' => $confianca, 'pendencia' => $pendencia, 'texto_pendencia' => $textoPendencia,
            'tomador' => $tomador?->nome ?? (string) $ultimaNota->nome_destinatario, 'tomador_id' => $tomador?->id,
            'documento' => $tomador?->documento ?? preg_replace('/\D/', '', (string) $ultimaNota->cnpj_destinatario),
            'servico' => $servico?->nome ?? ($descricaoXml !== '' ? mb_strimwidth($descricaoXml, 0, 60, '…') : 'Serviço não identificado'),
            'servico_id' => $servico?->id, 'valor' => $sugerido, 'reajuste' => $reajuste, 'dia' => $dia, 'inicio' => $inicio, 'descricao' => $descricao,
            'rotulo' => $leitura['rotulo'] ?? null, 'dividida' => $dividida,
            'meses_cobrados' => $n, 'meses_cobertos' => $cob,
            'serie' => array_map(fn ($m) => isset($ocorrencias[$m]) ? (string) $ocorrencias[$m]['nota']->valor_total : null, array_combine($meses, $meses)),
            'notas' => array_map(fn ($i) => ['id' => $i['nota']->id, 'numero' => (string) $i['nota']->numero, 'competencia' => $i['nota']->competencia,
                'data' => $i['nota']->data_emissao?->format('Y-m-d'), 'valor' => (string) $i['nota']->valor_total,
                'descricao' => trim((string) ($i['nota']->nfse_evidencia['servico']['descricao'] ?? '')), 'extra' => isset($idsExtras[$i['nota']->id]),
                'eventual' => isset($eventuais[$i['nota']->id])],
                $janela->sortBy(fn ($i) => [$i['nota']->competencia, $i['nota']->id])->values()->all()),
            'a_favor' => $favor, 'contra' => $contra, 'ultima_competencia' => $ultimaCompetencia, 'evidencias' => $evidencias,
            'existente' => $existente ? ['id' => $existente->id, 'referencia' => $existente->referencia] : null,
        ];
        $base['hash'] = hash('sha256', json_encode(array_intersect_key($base, array_flip(['chave', 'valor', 'dia', 'inicio', 'tomador_id', 'servico_id', 'evidencias', 'descricao', 'rotulo'])), JSON_THROW_ON_ERROR));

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
                $resumo = ['chave' => $chave, 'tomador' => $c['tomador'] ?? 'Sugestão', 'servico' => $c['rotulo'] ?? $c['servico'] ?? ''];
                if (! $c || ! hash_equals($c['hash'], (string) $item['hash'])) {
                    $pendencias[] = $resumo + ['motivo' => 'As notas desta sugestão mudaram. Abra o assistente de novo e revise.'];
                    continue;
                }
                $servicoId = (int) ($item['servico_id'] ?? 0) ?: $c['servico_id'];
                if ($c['estado'] === 'existente' || ($c['tomador_id'] && $servicoId && $this->sobreposto($empresa, $c, $servicoId, $item))) {
                    $existentes[] = $resumo;
                    continue;
                }
                if (! in_array($c['estado'], ['apta', 'pendente', 'baixa'], true) || in_array($c['pendencia'], ['tomador', 'tomador_inativo'], true) || ! $servicoId) {
                    $pendencias[] = $resumo + ['motivo' => $c['texto_pendencia'] ?? 'Esta sugestão não está pronta para virar contrato.'];
                    continue;
                }
                try {
                    $r = DB::transaction(fn () => $this->recorrencias->cadastrar($empresa->id, [
                        'referencia' => $item['referencia'] ?? null, 'rotulo' => $c['rotulo'], 'tomador_id' => $c['tomador_id'], 'servico_id' => $servicoId, 'inicio' => $item['inicio'] ?? $c['inicio'],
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

    /** Contrato vigente do mesmo tomador e serviço; para linhas separadas pela IA, só o de valor equivalente. */
    private function sobreposto(Empresa $empresa, array $c, int $servicoId, array $item): bool
    {
        $inicio = ($item['inicio'] ?? $c['inicio']).'-01';
        $contratos = Recorrencia::daEmpresa($empresa)->where('tomador_id', $c['tomador_id'])->where('servico_id', $servicoId)
            ->where(fn ($q) => $q->whereNull('fim')->orWhere('fim', '>=', $inicio))->lockForUpdate()->pluck('id');
        if (! $c['dividida'] || $contratos->isEmpty()) {
            return $contratos->isNotEmpty();
        }
        $valor = (string) ($item['valor'] ?? $c['valor']);

        return RecorrenciaReajuste::daEmpresa($empresa)->whereIn('recorrencia_id', $contratos)->orderByDesc('vigencia')->get()
            ->unique('recorrencia_id')->contains(fn ($p) => $this->proximo((string) $p->valor, $valor, self::TOLERANCIA));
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
            'evidencias' => $c['evidencias'], 'versao_analise' => self::VERSAO.(($c['ia']['estado'] ?? null) === 'aplicada' ? '+'.InterpretacaoIaRecorrenciasNfse::VERSAO : '')]);
        $registro->empresa_id = $empresa->id;
        $registro->empresa_operadora_id = $empresa->empresa_operadora_id;
        $registro->usuario_id = auth()->id();
        $registro->save();
    }

    /**
     * Família do serviço para formar a série mensal: código de tributação nacional e descrição sem números
     * (competência, vencimento, valores) nem nomes de mês. Null quando a nota não tem XML conferido.
     */
    public static function familia(mixed $servico): ?string
    {
        $codigo = is_array($servico) ? preg_replace('/\D/', '', (string) ($servico['codigo_tributacao_nacional'] ?? '')) : '';
        if (strlen($codigo) !== 6) {
            return null;
        }
        $texto = mb_strtolower((string) ($servico['descricao'] ?? ''));
        $texto = preg_replace('/\d+/u', ' ', $texto);
        $texto = preg_replace('/\b(janeiro|fevereiro|mar[cç]o|abril|maio|junho|julho|agosto|setembro|outubro|novembro|dezembro)\b/u', ' ', $texto);
        $texto = preg_replace('/\b(jan|fev|mar|abr|mai|jun|jul|ago|set|out|nov|dez)\b(?=\s*[\/\-.])/u', ' ', $texto);
        // Palavras de ligação e de referência ao período variam de mês a mês sem mudar o serviço.
        $palavras = array_diff(preg_split('/[^\p{L}]+/u', $texto, -1, PREG_SPLIT_NO_EMPTY), self::PALAVRAS_DE_PERIODO);

        return 'f:'.$codigo.':'.substr(sha1(implode(' ', $palavras)), 0, 16);
    }

    /** Descrição reutilizável: troca o mês/ano de cada nota por {mes}/{ano}; sem isso, usa o modelo do serviço cadastrado. */
    private function descricao(array $ocorrencias, ?Servico $servico): string
    {
        $modelo = $this->modelo($ocorrencias);
        if (str_contains($modelo, '{mes}') && DescricaoNfse::temConteudo($modelo)) {
            return mb_substr($modelo, 0, 2000);
        }

        return $servico?->descricao ?: mb_substr($modelo, 0, 2000);
    }

    /** Texto mais frequente das notas, com o mês/ano da competência trocado por {mes}/{ano}. */
    private function modelo(iterable $itens): string
    {
        return (string) collect($itens)->map(function ($i) {
            $texto = trim(preg_replace('/\s+/u', ' ', (string) ($i['nota']->nfse_evidencia['servico']['descricao'] ?? '')));
            [$ano, $m] = explode('-', $i['nota']->competencia);

            return preg_replace('~\b0?'.(int) $m.'/'.$ano.'\b~', '{mes}/{ano}', $texto);
        })->filter()->countBy()->sortDesc()->keys()->first();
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
