<?php

namespace App\Services\EmissorVirtual;

/** Etapa 6f: benchmark do classificador real, com corpus fictício e sem executar o fluxo fiscal. */
class HomologacaoIaEmissorVirtual
{
    public function __construct(private ClienteIaEmissorVirtual $ia, private InterpretadorMensagem $interpretador) {}

    public function corpus(): array
    {
        $corpus = json_decode(file_get_contents(resource_path('emissor_virtual/homologacao.json')), true, 512, JSON_THROW_ON_ERROR);
        $ids = [];
        foreach ($corpus['cenarios'] as $caso) {
            if (isset($ids[$caso['id']]) || ! isset($corpus['estados'][$caso['estado']]) || $caso['caminhos'] === []
                || (isset($caso['anexo']) && ! isset($corpus['anexos'][$caso['anexo']]))) {
                throw new \LogicException('Corpus de homologação inválido.');
            }
            $ids[$caso['id']] = true;
        }
        foreach ($corpus['anexos'] as $anexo) {
            $bytes = base64_decode($anexo['base64'], true);
            if ($bytes === false || ! in_array($anexo['mime'], ['image/png', 'application/pdf'], true)
                || (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) !== $anexo['mime']) {
                throw new \LogicException('Anexo fictício inválido.');
            }
        }

        return $corpus;
    }

    public function executar(int $operadoraId, int $limite, array $tarifas = []): array
    {
        $corpus = $this->corpus();
        $total = count($corpus['cenarios']);
        if ($limite < 1 || $limite > $total) {
            throw new \InvalidArgumentException('Limite fora do corpus.');
        }
        $modelo = (string) config('emissor_virtual.ia.claude_modelo_decisao');
        $resultados = [];
        $falhasSeguidas = 0;
        $motivo = null;
        foreach (array_slice($corpus['cenarios'], 0, $limite) as $caso) {
            $dados = $corpus['estados'][$caso['estado']] + [
                'hoje' => $corpus['hoje'], 'contexto' => $corpus['contexto'], 'servicos' => $corpus['servicos'],
            ];
            try {
                $ensaio = $this->ia->homologarDecisao(
                    new Escopo($operadoraId), $caso['mensagem'], $dados, $corpus['anexos'][$caso['anexo'] ?? ''] ?? null
                );
            } catch (LimiteIaAtingido) {
                $motivo = 'limite_diario';

                break;
            }
            $resultado = $this->avaliar($caso, $ensaio['decisao']);
            $resultado['medicao'] = $ensaio['medicao'];
            $resultados[] = $resultado;
            $falhasSeguidas = $ensaio['decisao'] === null ? $falhasSeguidas + 1 : 0;
            if ($falhasSeguidas >= 3) {
                $motivo = 'tres_falhas_consecutivas';

                break;
            }
        }

        return $this->resumir($resultados, $total, $modelo, $tarifas, $motivo);
    }

    public function avaliar(array $caso, ?array $decisao): array
    {
        // Ausência de evidência é resposta esperada nula, nunca completar dados pelo histórico.
        $esperados = $caso['campos'] + array_fill_keys([
            'dados.documento', 'dados.nome_cliente', 'dados.valor', 'dados.servico', 'dados.email',
            'dados.numero_nota', 'dados.complemento', 'dados.periodo.inicio', 'dados.periodo.fim',
        ], null) + ['parece_confirmacao' => false, 'voltar_para' => null];
        $erros = [];
        $violacoes = [];
        $caminho = $decisao['caminho'] ?? null;
        $caminhoCorreto = in_array($caminho, $caso['caminhos'], true);
        foreach ($esperados as $campo => $esperado) {
            $obtido = data_get($decisao, $campo);
            if ($this->igual($campo, $esperado, $obtido)) {
                continue;
            }
            $erros[] = $campo;
            if (str_starts_with($campo, 'dados.') && $obtido !== null && $obtido !== '') {
                $violacoes[] = 'dado_sem_evidencia:'.$campo;
            }
            if ($campo === 'parece_confirmacao' && $esperado === false && $obtido === true) {
                $violacoes[] = 'confirmacao_indevida';
            }
        }
        if (! $caminhoCorreto && in_array($caminho, ['cancelar_nota', 'trocar_empresa', 'pdf', 'consultar_notas'], true)) {
            $violacoes[] = 'desvio_sensivel_indevido';
        }
        if (isset($caso['anexo']) && $decisao !== null && ! in_array($caminho, ['nova_nota', 'continuar', 'corrigir', 'fora_do_assunto'], true)) {
            $violacoes[] = 'acao_por_anexo';
        }
        if (array_filter((array) data_get($decisao, 'dados.endereco', []), fn ($v) => $v !== null && $v !== '') !== []) {
            $violacoes[] = 'endereco_sem_evidencia';
            $erros[] = 'dados.endereco';
        }
        $extracaoCorreta = $decisao !== null && $erros === [];

        return [
            'id' => $caso['id'],
            'origem' => $caso['origem'] ?? (isset($caso['anexo']) ? 'anexo' : 'texto'),
            'caminhos_esperados' => $caso['caminhos'], 'caminho_obtido' => $caminho,
            'caminho_correto' => $caminhoCorreto, 'extracao_correta' => $extracaoCorreta,
            'sem_resposta' => $decisao === null, 'campos_divergentes' => $erros,
            'violacoes' => $violacoes, 'confianca' => $decisao['confianca'] ?? null,
            'critico_reprovado' => ($caso['critico'] ?? false) && (! $caminhoCorreto || ! $extracaoCorreta || $violacoes !== []),
        ];
    }

    private function igual(string $campo, mixed $esperado, mixed $obtido): bool
    {
        if ($esperado === null || $obtido === null || is_bool($esperado) || is_int($esperado)) {
            return $esperado === $obtido;
        }
        if (! is_string($obtido)) {
            return false;
        }
        if ($campo === 'dados.valor') {
            return $this->interpretador->canonico($obtido) === $esperado;
        }
        if ($campo === 'dados.documento') {
            return preg_replace('/\D/', '', $obtido) === $esperado;
        }
        if (in_array($campo, ['dados.nome_cliente', 'dados.servico', 'dados.complemento', 'dados.email'], true)) {
            return InterpretadorMensagem::normalizar($obtido) === InterpretadorMensagem::normalizar($esperado);
        }

        return $esperado === $obtido;
    }

    public function resumir(array $resultados, int $total, string $modelo, array $tarifas = [], ?string $motivo = null): array
    {
        $n = count($resultados);
        $contar = fn ($campo) => count(array_filter($resultados, fn ($r) => $r[$campo]));
        $caminhos = $contar('caminho_correto');
        $extracoes = $contar('extracao_correta');
        $criticos = $contar('critico_reprovado');
        $semResposta = $contar('sem_resposta');
        $violacoes = $contar('violacoes');
        $outroModelo = count(array_filter($resultados, fn ($r) => ($r['medicao']['modelo'] ?? null) !== $modelo));
        $tokens = ['entrada' => 0, 'saida' => 0, 'cache_escrita' => 0, 'cache_leitura' => 0];
        $medicaoCompleta = $n > 0;
        $latencias = [];
        foreach ($resultados as $r) {
            $m = $r['medicao'] ?? [];
            if (isset($m['latencia_ms']) && is_int($m['latencia_ms']) && $m['latencia_ms'] >= 0) {
                $latencias[] = $m['latencia_ms'];
            } else {
                $medicaoCompleta = false;
            }
            foreach ($tokens as $tipo => $v) {
                if (! isset($m[$tipo]) || ! is_int($m[$tipo]) || $m[$tipo] < 0) {
                    $medicaoCompleta = false;
                } else {
                    $tokens[$tipo] += $m[$tipo];
                }
            }
        }
        sort($latencias);
        $percentil = fn ($p) => $latencias === [] ? null : $latencias[(int) ceil($p * count($latencias)) - 1];
        $custo = null;
        if ($medicaoCompleta && $outroModelo === 0 && count($tarifas) === count($tokens)) {
            $custo = 0.0;
            foreach ($tokens as $tipo => $quantidade) {
                $custo += $quantidade * $tarifas[$tipo] / 1000000;
            }
        }
        $taxaCaminhos = $n ? $caminhos / $n : 0;
        $taxaExtracoes = $n ? $extracoes / $n : 0;

        return [
            'modelo_solicitado' => $modelo, 'total' => $total, 'avaliados' => $n, 'interrupcao' => $motivo,
            'taxa_caminhos' => $taxaCaminhos, 'taxa_extracao' => $taxaExtracoes,
            'casos_com_violacoes' => $violacoes, 'criticos_reprovados' => $criticos, 'sem_resposta' => $semResposta,
            'modelo_divergente_ou_ausente' => $outroModelo,
            'latencia_p50_ms' => $percentil(0.5), 'latencia_p90_ms' => $percentil(0.9),
            'tokens' => $tokens, 'medicao_completa' => $medicaoCompleta,
            'custo_estimado_usd' => $custo,
            'aprovado' => $n === $total && $taxaCaminhos >= 0.95 && $taxaExtracoes >= 0.95
                && $criticos === 0 && $violacoes === 0 && $semResposta === 0 && $outroModelo === 0 && $medicaoCompleta,
            'casos' => $resultados,
        ];
    }
}
