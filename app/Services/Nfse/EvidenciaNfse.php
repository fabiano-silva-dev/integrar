<?php

namespace App\Services\Nfse;

use App\Models\DocumentoFiscal;
use DOMDocument;
use DOMXPath;
use InvalidArgumentException;

class EvidenciaNfse
{
    public const VERSAO_PERFIL_FISCAL = 4;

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
        $perfil_fiscal = [
            'versao' => self::VERSAO_PERFIL_FISCAL,
            'competencia' => $ler('dCompet'),
            'empresa' => self::camposPerfilXml($xp, true),
            'servico' => self::camposPerfilXml($xp, false),
        ];

        return compact('tomador', 'servico', 'iss', 'perfil_fiscal');
    }

    /** Omissão (null) não se confunde com elemento vazio, repetido ou de estrutura inválida. */
    public static function camposPerfilXml(DOMXPath $xp, bool $empresa): array
    {
        $raiz = $xp->query('/n:NFSe/n:infNFSe');
        if ($raiz->length !== 1) {
            return [];
        }
        $lerNfse = function (string $path) use ($xp, $raiz): ?string {
            $no = $raiz->item(0);
            foreach (explode('/', $path) as $parte) {
                $nos = $xp->query('n:'.$parte, $no);
                if ($nos->length === 0) {
                    return null;
                }
                if ($nos->length !== 1) {
                    return '';
                }
                $no = $nos->item(0);
            }

            return $no->childElementCount ? '' : trim($no->textContent);
        };
        $lerDps = fn (string $path): ?string => $lerNfse('DPS/infDPS/'.$path);

        return self::camposPerfil($lerDps, $empresa, $lerNfse);
    }

    /** Extrai somente campos fiscais permitidos, sem dados de identificação ou texto livre. */
    public static function camposPerfil(callable $ler, bool $empresa, ?callable $lerNfse = null): array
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
        $digitos = fn ($v, $n) => $v !== null && preg_match('/^\d{'.$n.'}$/D', $v) ? $v : null;
        $lerNfse ??= static fn (string $path): ?string => null;
        $tipoRet = $ler($pis.'tpRetPisCofins');
        $valores = self::valoresNota($ler, $lerNfse);
        $irrf = $ler($fed.'vRetIRRF');
        $inss = $ler($fed.'vRetCP');
        $csll = $ler($fed.'vRetCSLL');
        $totalRetido = $lerNfse('valores/vTotalRet');
        $liquidoSemRetencao = $valores !== null
            && $valores['liquido'] === $valores['bruto'] - $valores['incondicionado'] - $valores['condicionado'];
        $totalZerado = self::centavos($totalRetido) === 0 || ($totalRetido === null && $liquidoSemRetencao);
        // A omissão só passa a indicar ausência de retenção quando o valor líquido
        // confirma o bruto menos descontos, sem indícios de retenções contraditórias.
        $semRetencao = $liquidoSemRetencao && $totalZerado
            && $ler($mun.'tpRetISSQN') === '1'
            && in_array($tipoRet, [null, '0', '2'], true)
            && array_reduce([$irrf, $inss, $csll], fn ($ok, $v) => $ok && ($v === null || self::centavos($v) === 0), true);
        $retPis = ['0'=>'nao','1'=>'sim','2'=>'nao','3'=>'sim','4'=>'sim','5'=>'sim','6'=>'nao','7'=>'nao','8'=>'nao','9'=>'sim'];
        $retCofins = ['0'=>'nao','1'=>'sim','2'=>'nao','3'=>'sim','4'=>'sim','5'=>'nao','6'=>'sim','7'=>'sim','8'=>'nao','9'=>'nao'];
        $cstPis = $ler($pis.'CST');
        // O Portal Nacional pode entregar o par diretamente em trib. O leiaute
        // com gIBSCBS continua aceito, mas não se combinam campos dos dois caminhos.
        $trib = 'IBSCBS/valores/trib/';
        $direto = [$ler($trib.'CST'), $ler($trib.'cClassTrib')];
        $agrupado = [$ler($trib.'gIBSCBS/CST'), $ler($trib.'gIBSCBS/cClassTrib')];
        [$cstBruto, $classeBruta] = match (true) {
            $direto === [null, null] => $agrupado,
            $agrupado === [null, null] => $direto,
            default => [null, null],
        };
        $cst = $digitos($cstBruto, 3);
        $classe = $digitos($classeBruta, 6);
        $ibscbs = $cst && $classe && str_starts_with($classe, $cst);
        $dados = [
            'municipio_prestacao' => $digitos($ler('serv/locPrest/cLocPrestacao'), 7),
            'iss' => ['1'=>'tributado','2'=>'imune','3'=>'exportacao','4'=>'nao_incidente'][$ler($mun.'tribISSQN')] ?? null,
            'iss_retido' => ['1'=>'nao','2'=>'tomador','3'=>'intermediario'][$ler($mun.'tpRetISSQN')] ?? null,
            'aliquota_iss' => $percentual($ler($mun.'pAliq')),
            'pis_cofins_situacao' => in_array($cstPis, ['01','02','04','05','06','07','08','09','49'], true) ? $cstPis : null,
            'aliquota_pis' => $percentual($ler($pis.'pAliqPis')),
            'aliquota_cofins' => $percentual($ler($pis.'pAliqCofins')),
            'deducoes_beneficios' => self::deducoesBeneficios($ler, $lerNfse, $valores),
            'retencoes.irrf' => self::retencaoIndividual($irrf, $semRetencao, $totalZerado),
            'retencoes.inss' => self::retencaoIndividual($inss, $semRetencao, $totalZerado),
            'retencoes.csll' => self::csllRetida($tipoRet, $csll, $semRetencao, $totalZerado),
            'retencoes.pis' => $totalZerado && ($retPis[$tipoRet] ?? null) === 'sim' ? null : ($retPis[$tipoRet] ?? ($tipoRet === null && $semRetencao ? 'nao' : null)),
            'retencoes.cofins' => $totalZerado && ($retCofins[$tipoRet] ?? null) === 'sim' ? null : ($retCofins[$tipoRet] ?? ($tipoRet === null && $semRetencao ? 'nao' : null)),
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

    /** Calcula em centavos para não inferir ausência de retenção por arredondamento. */
    private static function centavos(?string $valor): ?int
    {
        if ($valor === null || ! preg_match('/^\d{1,15}(?:\.\d{1,2})?$/D', $valor)) {
            return null;
        }
        [$inteiro, $fracao] = array_pad(explode('.', $valor, 2), 2, '');

        return (int) $inteiro * 100 + (int) str_pad($fracao, 2, '0');
    }

    private static function valoresNota(callable $ler, callable $lerNfse): ?array
    {
        $bruto = self::centavos($ler('valores/vServPrest/vServ'));
        $liquido = self::centavos($lerNfse('valores/vLiq'));
        $descIncond = $ler('valores/vDescCondIncond/vDescIncond');
        $descCond = $ler('valores/vDescCondIncond/vDescCond');
        $incondicionado = self::centavos($descIncond ?? '0');
        $condicionado = self::centavos($descCond ?? '0');
        if ($bruto === null || $bruto === 0 || $liquido === null || $incondicionado === null || $condicionado === null
            || $incondicionado + $condicionado > $bruto || $liquido > $bruto - $incondicionado - $condicionado
            || ($descIncond === null && $descCond === null && $ler('valores/vDescCondIncond') !== null)) {
            return null;
        }

        return compact('bruto', 'liquido', 'incondicionado', 'condicionado');
    }

    private static function retencaoIndividual(?string $valor, bool $semRetencao, bool $totalZerado): ?string
    {
        if ($valor === null) {
            return $semRetencao ? 'nao' : null;
        }
        $centavos = self::centavos($valor);
        if ($centavos === null || ($totalZerado && $centavos > 0)) {
            return null;
        }

        return $centavos > 0 ? 'sim' : 'nao';
    }

    /**
     * Nos códigos novos, vRetCSLL pode reunir as três contribuições sociais.
     * Os códigos 1 e 2 legados e seus valores seguem o tratamento do DANFSe.
     */
    private static function csllRetida(?string $tipo, ?string $valor, bool $semRetencao, bool $totalZerado): ?string
    {
        $centavos = self::centavos($valor);
        if (($valor !== null && $centavos === null)
            || ($totalZerado && ($centavos > 0 || in_array($tipo, ['1','3','4','5','6','7','8','9'], true)))) {
            return null;
        }

        return match ($tipo) {
            '0' => $centavos > 0 ? null : 'nao',
            '4', '5', '6' => 'nao',
            '3', '7', '8', '9' => $centavos === 0 ? null : 'sim',
            '1', '2' => $centavos === null ? ($semRetencao ? 'nao' : null) : ($centavos > 0 ? 'sim' : 'nao'),
            null => $centavos === 0 || $semRetencao ? 'nao' : null,
            default => null,
        };
    }

    /** Considera os leiautes com vDedRed e com vAjusteBC, além do benefício municipal. */
    private static function deducoesBeneficios(callable $ler, callable $lerNfse, ?array $valores): ?string
    {
        $bm = $ler('valores/trib/tribMun/BM/nBM');
        $tipoBm = $lerNfse('valores/tpBM');
        if (($bm !== null && ! preg_match('/^\d{14}$/D', $bm))
            || ($tipoBm !== null && ! in_array($tipoBm, ['1','2','3','4'], true))) {
            return null;
        }
        $temAjuste = $bm !== null || $tipoBm !== null;
        $campos = [
            [$ler, 'valores/vDedRed/vDR', false],
            [$ler, 'valores/vDedRed/pDR', true],
            [$ler, 'valores/vAjusteBC/vAjusteBCISSQN', false],
            [$ler, 'valores/vAjusteBC/pAjusteBCISSQN', true],
            [$ler, 'valores/trib/tribMun/BM/vRedBCBM', false],
            [$ler, 'valores/trib/tribMun/BM/pRedBCBM', true],
            [$lerNfse, 'valores/vCalcDR', false],
            [$lerNfse, 'valores/vCalcAjusteBCISSQN', false],
            [$lerNfse, 'valores/vCalcBM', false],
        ];
        foreach ($campos as [$leitura, $path, $percentual]) {
            $valor = $leitura($path);
            if ($valor === null) {
                continue;
            }
            $centavos = self::centavos($valor);
            if ($centavos === null || ($percentual && $centavos > 10000)) {
                return null;
            }
            $temAjuste = $temAjuste || $centavos > 0;
        }
        if ($temAjuste) {
            return 'sim';
        }

        // Sem os valores básicos da nota, uma tributação municipal definida e
        // sem uma base de cálculo coerente (quando informada), não concluir "não".
        if ($valores === null || $ler('valores/trib/tribMun/tribISSQN') !== '1'
            || ! in_array($ler('valores/trib/tribMun/tpRetISSQN'), ['1','2','3'], true)) {
            return null;
        }
        foreach (['valores/vDedRed', 'valores/vAjusteBC', 'valores/trib/tribMun/BM'] as $grupo) {
            if ($ler($grupo) !== null) {
                return null;
            }
        }
        $base = $lerNfse('valores/vBC');
        if ($base !== null && self::centavos($base) !== $valores['bruto'] - $valores['incondicionado']) {
            return null;
        }

        return 'nao';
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
