<?php

namespace Tests\Unit;

use App\Services\AutomacaoFiscal\Sefaz\NfseConsultaXmlException;
use App\Services\Nfse\NfseXmlAssinatura;
use PHPUnit\Framework\TestCase;

class NfseXmlAssinaturaTest extends TestCase
{
    private const CHAVE = '43169071265453426000146000000000001026071782936897';

    private const C14N = 'http://www.w3.org/TR/2001/REC-xml-c14n-20010315';

    private const EXC_C14N = 'http://www.w3.org/2001/10/xml-exc-c14n#WithComments';

    private function xml(string $ambGer, string $assinatura, string $digestAlg, string $hash, int $openssl, string $c14n, bool $transformC14n = true): \DOMXPath
    {
        $ns = 'http://www.w3.org/2000/09/xmldsig#';
        $inclusivo = $c14n === self::C14N;
        $doc = new \DOMDocument;
        $doc->loadXML('<NFSe xmlns="http://www.sped.fazenda.gov.br/nfse" versao="1.00"><infNFSe Id="NFS'.self::CHAVE.'"><ambGer>'.$ambGer.'</ambGer><nNFSe>10</nNFSe><cStat>100</cStat></infNFSe></NFSe>');
        $inf = $doc->documentElement->firstChild;
        $digest = base64_encode(hash($hash, $inf->C14N(! $inclusivo, ! $inclusivo), true));
        $transforms = '<Transform Algorithm="'.$ns.'enveloped-signature"/>'.($transformC14n ? '<Transform Algorithm="'.$c14n.'"/>' : '');
        $fragment = $doc->createDocumentFragment();
        $fragment->appendXML('<Signature xmlns="'.$ns.'"><SignedInfo><CanonicalizationMethod Algorithm="'.$c14n.'"/><SignatureMethod Algorithm="'.$assinatura.'"/><Reference URI="#NFS'.self::CHAVE.'"><Transforms>'.$transforms.'</Transforms><DigestMethod Algorithm="'.$digestAlg.'"/><DigestValue>'.$digest.'</DigestValue></Reference></SignedInfo><SignatureValue/><KeyInfo><X509Data><X509Certificate/></X509Data></KeyInfo></Signature>');
        $doc->documentElement->appendChild($fragment);
        $xp = new \DOMXPath($doc);
        $xp->registerNamespace('s', $ns);
        $private = openssl_pkey_new(['private_key_bits' => 2048]);
        $cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'Fixture municipal'], $private), null, $private, 1);
        openssl_x509_export($cert, $pem);
        openssl_sign($xp->query('//s:SignedInfo')->item(0)->C14N(! $inclusivo, ! $inclusivo), $signature, $private, $openssl);
        $xp->query('//s:SignatureValue')->item(0)->textContent = base64_encode($signature);
        $xp->query('//s:X509Certificate')->item(0)->textContent = preg_replace('/-----[^-]+-----|\s/', '', $pem);

        return $xp;
    }

    private function sha1(string $ambGer): \DOMXPath
    {
        return $this->xml($ambGer, 'http://www.w3.org/2000/09/xmldsig#rsa-sha1', 'http://www.w3.org/2000/09/xmldsig#sha1', 'sha1', OPENSSL_ALGO_SHA1, self::C14N);
    }

    private function codigo(\DOMXPath $xp): ?string
    {
        try {
            (new NfseXmlAssinatura)->validar($xp, self::CHAVE);

            return null;
        } catch (NfseConsultaXmlException $e) {
            return $e->codigoTecnico;
        }
    }

    public function test_aceita_rsa_sha1_de_nfse_gerada_pelo_sistema_da_prefeitura(): void
    {
        $this->assertNull($this->codigo($this->sha1('1')));
    }

    public function test_aceita_referencia_so_com_enveloped_signature_usando_c14n_inclusivo_padrao(): void
    {
        // Formato do ISSDIGITAL: a referência declara só enveloped-signature.
        $xp = $this->xml('1', 'http://www.w3.org/2000/09/xmldsig#rsa-sha1', 'http://www.w3.org/2000/09/xmldsig#sha1', 'sha1', OPENSSL_ALGO_SHA1, self::C14N, false);
        $this->assertNull($this->codigo($xp));
        $xp->query('//*[local-name()="nNFSe"]')->item(0)->textContent = '11';
        $this->assertSame('XML_INTEGRIDADE_INVALIDA', $this->codigo($xp), 'Sem a transformação declarada, a integridade continua conferida.');
    }

    public function test_rejeita_nfse_municipal_sha1_adulterada(): void
    {
        $xp = $this->sha1('1');
        $xp->query('//*[local-name()="nNFSe"]')->item(0)->textContent = '11';
        $this->assertSame('XML_INTEGRIDADE_INVALIDA', $this->codigo($xp));
    }

    public function test_sha1_nao_e_aceito_fora_do_sistema_da_prefeitura(): void
    {
        $this->assertSame('XML_ASSINATURA_NAO_SUPORTADA', $this->codigo($this->sha1('2')));
    }

    public function test_nao_mistura_assinatura_sha256_com_digest_sha1(): void
    {
        $xp = $this->xml('1', 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256', 'http://www.w3.org/2000/09/xmldsig#sha1', 'sha1', OPENSSL_ALGO_SHA256, self::C14N);
        $this->assertSame('XML_ASSINATURA_NAO_SUPORTADA', $this->codigo($xp));
    }

    public function test_mantem_rsa_sha256_da_sefin_nacional(): void
    {
        $xp = $this->xml('2', 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256', 'http://www.w3.org/2001/04/xmlenc#sha256', 'sha256', OPENSSL_ALGO_SHA256, self::EXC_C14N);
        $this->assertNull($this->codigo($xp));
    }
}
