<?php

namespace App\Services\Nfse;

/** Consolida todo o período em memória por padrões distintos, sem reter uma cópia de cada nota. */
class ConsolidacaoFiscalOnboardingNfse
{
    private const MAX_GRUPOS = 8;
    private const MAX_PADROES = 4;
    private const MAX_VALORES = 8;

    /**
     * A chave do tomador é usada apenas localmente para contar clientes distintos.
     * O retorno não contém chaves de notas, clientes, descrições livres ou IDs de cadastro.
     */
    public function consolidar(iterable $linhas): array
    {
        $total = $semTomador = 0;
        $frequencias = $candidatos = $meses = $clientes = $grupos = [];
        foreach ($linhas as $linha) {
            $total++;
            $campos = $linha['campos'];
            foreach ($campos as $campo => $valor) {
                $frequencias[$campo] ??= [];
                if ($valor !== null) {
                    $frequencias[$campo][$valor] = ($frequencias[$campo][$valor] ?? 0) + 1;
                }
            }

            $mes = $linha['mes'] ?? null;
            if ($mes !== null) {
                $meses[$mes] = ($meses[$mes] ?? 0) + 1;
            }
            $tomador = $linha['tomador'] ?? null;
            $tipo = $tomador ? explode(':', $tomador, 2)[0] : 'sem_identificacao';
            if ($tomador) {
                $clientes[$tomador] = $tipo;
            } else {
                $semTomador++;
            }

            // Mesmo código fiscal, municipal e NBS: família de análise, não unificação automática de cadastros.
            $servico = $linha['servico'] ?? [];
            ksort($servico);
            $chave = $linha['familia'] ?? json_encode($servico, JSON_THROW_ON_ERROR);
            $grupo = &$grupos[$chave];
            $grupo ??= ['servico' => $servico, 'notas' => 0, 'clientes' => [], 'tipos' => [], 'padroes' => []];
            $grupo['notas']++;
            $grupo['tipos'][$tipo] = ($grupo['tipos'][$tipo] ?? 0) + 1;

            $padrao = array_filter($linha['padrao'] ?? $campos, fn ($v) => $v !== null);
            ksort($padrao);
            $chavePadrao = json_encode([$tipo, $padrao], JSON_THROW_ON_ERROR);
            if ($tomador) {
                $grupo['clientes'][$tomador][$chavePadrao] = true;
            }
            $p = &$grupo['padroes'][$chavePadrao];
            $p ??= ['tipo_tomador' => $tipo, 'campos' => $padrao, 'notas' => 0, 'clientes' => [], 'meses' => []];
            $p['notas']++;
            if ($tomador) {
                $p['clientes'][$tomador] = true;
            }
            if ($mes !== null) {
                $p['meses'][$mes] = ($p['meses'][$mes] ?? 0) + 1;
            }
            unset($p, $grupo);
        }

        // A redução posterior é somente para o tamanho do prompt. Candidatos e conflitos
        // consideram todas as notas, inclusive padrões raros e não exibidos no resumo.
        $faltantes = $outrosValores = [];
        ksort($frequencias);
        foreach ($frequencias as $campo => &$valores) {
            $faltantes[$campo] = $total - array_sum($valores);
            if ($faltantes[$campo] === 0 && count($valores) === 1) {
                $candidatos[$campo] = (string) array_key_first($valores);
            }
            ksort($valores);
            arsort($valores, SORT_NUMERIC);
            $outrosValores[$campo] = array_sum(array_slice($valores, self::MAX_VALORES, null, true));
            $valores = array_slice($valores, 0, self::MAX_VALORES, true);
        }
        unset($valores);
        ksort($meses);

        ksort($grupos);
        uasort($grupos, fn ($a, $b) => $b['notas'] <=> $a['notas']);
        $gruposResumidos = [];
        $totalPadroes = 0;
        foreach ($grupos as $grupo) {
            $totalPadroes += count($grupo['padroes']);
            if (count($gruposResumidos) >= self::MAX_GRUPOS) {
                continue;
            }
            $padroes = $grupo['padroes'];
            ksort($padroes);
            uasort($padroes, fn ($a, $b) => $b['notas'] <=> $a['notas']);
            $resumidos = [];
            foreach (array_slice($padroes, 0, self::MAX_PADROES) as $p) {
                $p['tomadores_distintos'] = count($p['clientes']);
                unset($p['clientes']);
                ksort($p['meses']);
                $resumidos[] = $p;
            }
            ksort($grupo['tipos']);
            $gruposResumidos[] = [
                'servico' => $grupo['servico'], 'notas' => $grupo['notas'],
                'tomadores_distintos' => count($grupo['clientes']),
                'tomadores_com_padrao_variavel' => count(array_filter($grupo['clientes'], fn ($p) => count($p) > 1)),
                'notas_por_tipo_tomador' => $grupo['tipos'],
                'total_padroes' => count($padroes), 'padroes' => $resumidos,
                'notas_em_outros_padroes' => $grupo['notas'] - array_sum(array_column($resumidos, 'notas')),
            ];
        }
        $tipos = array_count_values($clientes);

        return [
            'amostra' => $total, 'frequencias' => $frequencias, 'candidatos' => $candidatos,
            'campos_ausentes' => array_filter($faltantes), 'notas_com_outros_valores' => array_filter($outrosValores),
            'meses' => $meses,
            'tomadores' => ['distintos' => count($clientes), 'cpf' => $tipos['cpf'] ?? 0, 'cnpj' => $tipos['cnpj'] ?? 0, 'notas_sem_identificacao' => $semTomador],
            'servicos' => [
                'total_grupos' => count($grupos), 'total_padroes' => $totalPadroes,
                'notas_em_outros_grupos' => $total - array_sum(array_column($gruposResumidos, 'notas')),
                'grupos' => $gruposResumidos,
            ],
        ];
    }
}
