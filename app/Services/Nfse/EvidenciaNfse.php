<?php

namespace App\Services\Nfse;

use DOMDocument;
use DOMXPath;
use InvalidArgumentException;

class EvidenciaNfse
{
    /** Recebe somente XML já conferido pelo XmlAcervoNfse. */
    public function extrair(string $xml): array
    {
        $doc = new DOMDocument;
        if (! @$doc->loadXML($xml, LIBXML_NONET) || $doc->doctype) {
            throw new InvalidArgumentException('XML inválido.');
        }
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('n', 'http://www.sped.fazenda.gov.br/nfse');
        $base = '/n:NFSe/n:infNFSe/n:DPS/n:infDPS/';
        $ler = function (string $path) use ($xp, $base): ?string {
            $nodes = $xp->query($base.'n:'.str_replace('/', '/n:', $path));
            if ($nodes->length > 1 || ($nodes->length && $nodes->item(0)->childElementCount)) {
                throw new InvalidArgumentException('Campo ambíguo.');
            }
            $valor = trim((string) $nodes->item(0)?->textContent);

            return $valor === '' ? null : $valor;
        };
        $tomador = [];
        foreach (['nome' => 'xNome', 'email' => 'email', 'telefone' => 'fone', 'inscricao_municipal' => 'IM',
            'cep' => 'end/endNac/CEP', 'codigo_municipio_ibge' => 'end/endNac/cMun', 'logradouro' => 'end/xLgr',
            'numero' => 'end/nro', 'complemento' => 'end/xCpl', 'bairro' => 'end/xBairro'] as $campo => $tag) {
            $tomador[$campo] = $ler('toma/'.$tag);
        }
        $cpf = $ler('toma/CPF');
        $cnpj = $ler('toma/CNPJ');
        $tomador['documento'] = ($cpf && $cnpj) || $ler('toma/NIF') || $ler('toma/cNaoNIF') ? null : ($cpf ?? $cnpj);
        $servico = [
            'codigo_tributacao_nacional' => $ler('serv/cServ/cTribNac'),
            'codigo_tributacao_municipal' => $ler('serv/cServ/cTribMun'),
            'nbs' => $ler('serv/cServ/cNBS'),
            'descricao' => $ler('serv/cServ/xDescServ'),
        ];
        $iss = [
            'municipio' => $ler('serv/locPrest/cLocPrestacao'),
            'tributacao' => $ler('valores/trib/tribMun/tribISSQN'),
            'retencao' => $ler('valores/trib/tribMun/tpRetISSQN'),
            'aliquota' => $ler('valores/trib/tribMun/pAliq'),
            'simples' => $ler('prest/regTrib/opSimpNac'),
            'regime' => $ler('prest/regTrib/regEspTrib'),
        ];

        foreach (['incidencia' => 'cLocIncid', 'base' => 'valores/n:vBC', 'aplicada' => 'valores/n:pAliqAplic',
            'valor' => 'valores/n:vISSQN', 'total_retido' => 'valores/n:vTotalRet', 'liquido' => 'valores/n:vLiq'] as $campo => $tag) {
            $nodes = $xp->query('/n:NFSe/n:infNFSe/n:'.$tag);
            $iss[$campo] = $nodes->length === 1 ? trim($nodes->item(0)->textContent) : null;
        }

        return compact('tomador', 'servico', 'iss');
    }

    public function grupo(array $servico): ?string
    {
        if (! preg_match('/^[0-9]{6}$/D', $servico['codigo_tributacao_nacional'] ?? '') || empty($servico['descricao'])) {
            return null;
        }
        $servico['descricao'] = mb_strtolower(preg_replace('/\s+/u', ' ', trim($servico['descricao'])));
        ksort($servico);

        return hash('sha256', json_encode($servico, JSON_THROW_ON_ERROR));
    }
}
