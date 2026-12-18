<?php

namespace App\Services\Nfse;

use App\Models\DocumentoFiscal;
use App\Models\Empresa;
use App\Services\AutomacaoFiscal\AnaliseFiscalService;
use App\Services\AutomacaoFiscal\Sefaz\NfseConsultaXmlException;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Storage;

class XmlAcervoNfse
{
    public const CONFIRMADO = 'confirmado';

    public const INCONCLUSIVO = 'inconclusivo';

    public const DIVERGENTE = 'divergente';

    /**
     * Verifica a identidade e a integridade do XML original antes de disponibilizá-lo
     * na Central. A assinatura é conferida com o certificado incorporado; não
     * representa validação da cadeia ICP-Brasil nem da situação fiscal atual.
     */
    public function verificar(Empresa $empresa, DocumentoFiscal $nota, string $xml): string
    {
        $chave = AnaliseFiscalService::normalizarChaveNfse($nota->chave_acesso);
        if (! $chave || $nota->tipo_documento !== 'nfse' || $nota->entrada_saida !== 'S'
            || (int) $nota->empresa_id !== (int) $empresa->id
            || (int) $nota->empresa_operadora_id !== (int) $empresa->empresa_operadora_id
            || $xml === '' || strlen($xml) > 8388608 || stripos($xml, '<!DOCTYPE') !== false) {
            return self::DIVERGENTE;
        }
        $doc = new DOMDocument;
        if (! @$doc->loadXML($xml, LIBXML_NONET) || $doc->doctype !== null) {
            return self::DIVERGENTE;
        }
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('n', 'http://www.sped.fazenda.gov.br/nfse');
        $root = '/n:NFSe/n:infNFSe';
        $dps = $root.'/n:DPS/n:infDPS';
        $inf = $xp->query($root);
        if ($inf->length !== 1 || $inf->item(0)->getAttribute('Id') !== 'NFS'.$chave) {
            return self::DIVERGENTE;
        }
        // XPath string() escolheria silenciosamente o primeiro valor repetido.
        foreach ([$root.'/n:emit', $root.'/n:emit/n:CNPJ | '.$root.'/n:emit/n:CPF',
            $root.'/n:cStat', $root.'/n:DPS', $dps, $dps.'/n:prest', $dps.'/n:toma',
            $dps.'/n:prest/n:CNPJ | '.$dps.'/n:prest/n:CPF',
            $dps.'/n:toma/n:CNPJ | '.$dps.'/n:toma/n:CPF',
            $dps.'/n:tpAmb', $dps.'/n:dCompet', $dps.'/n:valores/n:vServPrest/n:vServ'] as $campo) {
            if ($xp->query($campo)->length > 1) {
                return self::DIVERGENTE;
            }
        }
        $get = fn ($q) => trim($xp->evaluate('string('.$q.')'));
        $cnpj = preg_replace('/\D/', '', (string) $empresa->cnpj);
        $emitente = $get($root.'/n:emit/n:CNPJ | '.$root.'/n:emit/n:CPF');
        $prestador = $get($dps.'/n:prest/n:CNPJ | '.$dps.'/n:prest/n:CPF');
        $ambiente = $get($dps.'/n:tpAmb');
        $status = $get($root.'/n:cStat');
        $competencia = $get($dps.'/n:dCompet');
        $tomador = $get($dps.'/n:toma/n:CNPJ | '.$dps.'/n:toma/n:CPF');
        $tomadorListado = preg_replace('/\D/', '', (string) $nota->cnpj_destinatario);
        $valor = $get($dps.'/n:valores/n:vServPrest/n:vServ');
        if (($emitente !== '' && $emitente !== $cnpj) || ($prestador !== '' && $prestador !== $cnpj)
            || ($ambiente !== '' && $ambiente !== '1') || ($status !== '' && $status !== '100')
            || ($nota->competencia && $competencia !== '' && substr($competencia, 0, 7) !== (string) $nota->competencia)
            || (in_array(strlen($tomadorListado), [11, 14], true) && $tomador !== '' && $tomador !== $tomadorListado)
            || ($nota->valor_total !== null && $valor !== '' && (! is_numeric($valor) || number_format((float) $valor, 2, '.', '') !== (string) $nota->valor_total))) {
            return self::DIVERGENTE;
        }
        if (! in_array(strlen($cnpj), [11, 14], true) || $emitente !== $cnpj || $prestador !== $cnpj || $ambiente !== '1' || $status !== '100'
            || (in_array(strlen($tomadorListado), [11, 14], true) && $tomador === '')
            || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $competencia, $data)
            || ! checkdate((int) $data[2], (int) $data[3], (int) $data[1])
            || ! preg_match('/^[0-9]+(?:\.[0-9]{1,2})?$/D', $valor)) {
            return self::INCONCLUSIVO;
        }
        try {
            app(NfseXmlAssinatura::class)->validar($xp, $chave);
        } catch (NfseConsultaXmlException $e) {
            return $e->codigoTecnico === 'XML_INTEGRIDADE_INVALIDA' ? self::DIVERGENTE : self::INCONCLUSIVO;
        }

        return self::CONFIRMADO;
    }

    public function ler(Empresa $empresa, DocumentoFiscal $nota): ?string
    {
        $chave = AnaliseFiscalService::normalizarChaveNfse($nota->chave_acesso);
        $esperado = $empresa->empresa_operadora_id.'/automacao-fiscal/nfse/'.$empresa->id.'/'.$chave.'.xml';
        if (! $chave || (int) $nota->empresa_id !== (int) $empresa->id || (int) $nota->empresa_operadora_id !== (int) $empresa->empresa_operadora_id || $nota->xml_storage_path !== $esperado || ! $nota->temXmlPersistido()) {
            return null;
        }
        $xml = Storage::get($esperado);

        return is_string($xml) ? $xml : null;
    }
}
