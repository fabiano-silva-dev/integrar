<?php

namespace App\Services\Nfse;

use App\Models\DocumentoFiscal;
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

        // Indexa os campos fiscais uma única vez, junto ao XML conferido pelo worker.
        $lerFiscal = function (string $path) use ($xp, $base): ?string {
            $nodes = $xp->query($base.'n:'.str_replace('/', '/n:', $path));
            return $nodes->length === 1 && ! $nodes->item(0)->childElementCount
                ? trim($nodes->item(0)->textContent) : null;
        };
        $perfil_fiscal = [
            'versao' => 1,
            'empresa' => self::camposPerfil($lerFiscal, true),
            'servico' => self::camposPerfil($lerFiscal, false),
        ];

        return compact('tomador', 'servico', 'iss', 'perfil_fiscal');
    }

    /** Extrai somente campos fiscais permitidos, sem dados de identificação ou texto livre. */
    public static function camposPerfil(callable $ler, bool $empresa): array
    {
        $op = $ler('prest/regTrib/opSimpNac');
        $especial = $ler('prest/regTrib/regEspTrib');
        if ($empresa) {
            $apuracao = $ler('prest/regTrib/regApTribSN');
            return [
                'regime' => ['1' => 'normal', '2' => 'mei', '3' => 'simples_nacional'][$op] ?? null,
                'regApTribSN' => $op === '3' && in_array($apuracao, ['1','2','3'], true) ? $apuracao : null,
                'regime_especial' => $especial === '0' ? 'nao' : (isset(PerfisTributariosNfse::REGIMES_ESPECIAIS[$especial]) ? 'sim' : null),
                'regime_especial_codigo' => in_array($especial, ['1','2','3','4','5','6'], true) ? $especial : null,
            ];
        }
        $mun = 'valores/trib/tribMun/';
        $fed = 'valores/trib/tribFed/';
        $pis = $fed.'piscofins/';
        $percentual = fn ($v) => $v !== null && preg_match('/^\d{1,3}(?:\.\d{1,2})?$/D', $v) && (float) $v <= 100
            ? number_format((float) $v, 2, '.', '') : null;
        $retido = fn ($v) => $v !== null && preg_match('/^\d{1,15}(?:\.\d{1,2})?$/D', $v) ? ((float) $v > 0 ? 'sim' : 'nao') : null;
        $digitos = fn ($v, $n) => $v !== null && preg_match('/^\d{'.$n.'}$/D', $v) ? $v : null;
        $tipoRet = $ler($pis.'tpRetPisCofins');
        $retPis = ['0'=>'nao','1'=>'sim','2'=>'nao','3'=>'sim','4'=>'sim','5'=>'sim','6'=>'nao','7'=>'nao','8'=>'nao','9'=>'sim'];
        $retCofins = ['0'=>'nao','1'=>'sim','2'=>'nao','3'=>'sim','4'=>'sim','5'=>'nao','6'=>'sim','7'=>'sim','8'=>'nao','9'=>'nao'];
        $cstPis = $ler($pis.'CST');
        $cst = $digitos($ler('IBSCBS/valores/trib/gIBSCBS/CST'), 3);
        $classe = $digitos($ler('IBSCBS/valores/trib/gIBSCBS/cClassTrib'), 6);
        $ibscbs = $cst && $classe && str_starts_with($classe, $cst);
        $dados = [
            'municipio_prestacao' => $digitos($ler('serv/locPrest/cLocPrestacao'), 7),
            'iss' => ['1'=>'tributado','2'=>'imune','3'=>'exportacao','4'=>'nao_incidente'][$ler($mun.'tribISSQN')] ?? null,
            'iss_retido' => ['1'=>'nao','2'=>'tomador','3'=>'intermediario'][$ler($mun.'tpRetISSQN')] ?? null,
            'aliquota_iss' => $percentual($ler($mun.'pAliq')),
            'pis_cofins_situacao' => in_array($cstPis, ['01','02','04','05','06','07','08','09','49'], true) ? $cstPis : null,
            'aliquota_pis' => $percentual($ler($pis.'pAliqPis')),
            'aliquota_cofins' => $percentual($ler($pis.'pAliqCofins')),
            'retencoes.irrf' => $retido($ler($fed.'vRetIRRF')),
            'retencoes.inss' => $retido($ler($fed.'vRetCP')),
            'retencoes.csll' => $retido($ler($fed.'vRetCSLL')),
            'retencoes.pis' => $retPis[$tipoRet] ?? null,
            'retencoes.cofins' => $retCofins[$tipoRet] ?? null,
            'ibscbs' => $ibscbs ? 'exigido' : null,
            'cst' => $ibscbs ? $cst : null,
            'cclass_trib' => $ibscbs ? $classe : null,
            'ind_op' => $digitos($ler('IBSCBS/cIndOp'), 6),
        ];
        foreach (['pTotTribFed', 'pTotTribEst', 'pTotTribMun'] as $campo) {
            $dados['percentuais_tributos.'.$campo] = $percentual($ler('valores/trib/totTrib/pTotTrib/'.$campo));
        }
        return $dados;
    }

    public static function versaoXml(DocumentoFiscal $nota): string
    {
        return hash('sha256', (string) $nota->xml_storage_path.'|'.($nota->xml_baixado_em?->format('c') ?? ''));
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
