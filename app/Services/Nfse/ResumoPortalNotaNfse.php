<?php

namespace App\Services\Nfse;

class ResumoPortalNotaNfse
{
    private const SECOES = [
        'Pessoas', 'Informações Gerais', 'Informações do Emitente', 'Tomador/Adquirente do Serviço',
        'Intermediário do Serviço', 'Serviço', 'Serviço Prestado', 'Valores', 'Valores do Serviço Prestado',
        'Tributação Municipal', 'Tributação Federal', 'IBS/CBS', 'Prévia dos valores da NFS-e',
        'ISSQN calculado', 'Valor líquido da NFS-e',
    ];

    /**
     * Somente apresentação: não modifica o texto original, o hash nem os dados fiscais.
     * Rótulos repetidos permanecem na ordem recebida, inclusive em seções repetidas.
     */
    public static function organizar(string $texto): array
    {
        $secoes = [['titulo' => 'Informações do portal', 'itens' => []]];
        $indice = 0;
        $campo = null;

        foreach (preg_split('/\R/u', $texto) ?: [] as $linha) {
            $linha = trim($linha);
            if ($linha === '') continue;

            if (in_array($linha, self::SECOES, true)) {
                $secoes[] = ['titulo' => $linha, 'itens' => []];
                $indice++;
                $campo = null;
                continue;
            }

            if (str_ends_with($linha, ':') && mb_strlen($linha) <= 250) {
                $secoes[$indice]['itens'][] = ['rotulo' => $linha, 'valor' => ''];
                $campo = count($secoes[$indice]['itens']) - 1;
                continue;
            }

            if ($campo !== null) {
                $valor = &$secoes[$indice]['itens'][$campo]['valor'];
                $valor .= ($valor === '' ? '' : "\n").$linha;
                unset($valor);
            } else {
                $secoes[$indice]['itens'][] = ['rotulo' => '', 'valor' => $linha];
            }
        }

        return array_values(array_filter($secoes, fn ($secao) => $secao['itens'] !== []));
    }

    /**
     * Não calcula nem presume valores ausentes. Só destaca valores monetários
     * explicitamente retornados pelo portal e sem resultados contraditórios.
     */
    public static function totais(array $secoes): array
    {
        $rotulos = [
            'Valor líquido da NFS-e' => 'Valor líquido informado',
            'Valor total de tributos retidos' => 'Tributos retidos',
            'ISSQN' => 'ISSQN',
            'Valor IBS Total' => 'IBS total',
            'Valor CBS Total' => 'CBS total',
        ];
        $valores = [];
        foreach ($secoes as $secao) {
            foreach ($secao['itens'] as $item) {
                $rotulo = rtrim($item['rotulo'], ':');
                if (isset($rotulos[$rotulo]) && preg_match('/^R\$\s*[\d.]+,\d{2}$/uD', $item['valor'])) {
                    $valores[$rotulo][] = $item['valor'];
                }
            }
        }
        $totais = [];
        foreach ($rotulos as $rotulo => $titulo) {
            $unicos = array_unique($valores[$rotulo] ?? []);
            if (count($unicos) === 1) $totais[$titulo] = reset($unicos);
        }

        return $totais;
    }
}
