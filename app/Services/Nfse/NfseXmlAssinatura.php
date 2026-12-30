<?php

namespace App\Services\Nfse;

use App\Services\AutomacaoFiscal\Sefaz\NfseConsultaXmlException;
use DOMXPath;

final class NfseXmlAssinatura
{
    /** Confere integridade e assinatura com o certificado incorporado; não atesta cadeia ICP-Brasil. */
    public function validar(DOMXPath $xp, string $chave): void
    {
        $xp->registerNamespace('n', 'http://www.sped.fazenda.gov.br/nfse');
        $xp->registerNamespace('s', 'http://www.w3.org/2000/09/xmldsig#');
        $inf = $xp->query('/n:NFSe/n:infNFSe');
        $sig = $xp->query('/n:NFSe/s:Signature');
        if ($inf->length !== 1 || $sig->length !== 1 || $inf->item(0)->getAttribute('Id') !== 'NFS'.$chave) {
            throw new NfseConsultaXmlException('XML_ASSINATURA_NAO_SUPORTADA', 'Assinatura do XML autorizado ausente ou não suportada.');
        }
        $get = fn ($q) => $xp->evaluate('string('.$q.')');
        $base = '/n:NFSe/s:Signature/s:SignedInfo';
        $methods = [
            'http://www.w3.org/TR/2001/REC-xml-c14n-20010315' => [false, false],
            'http://www.w3.org/2001/10/xml-exc-c14n#' => [true, false],
            'http://www.w3.org/2001/10/xml-exc-c14n#WithComments' => [true, true],
        ];
        $canonical = $methods[$get($base.'/s:CanonicalizationMethod/@Algorithm')] ?? null;
        $transforms = $xp->query($base.'/s:Reference/s:Transforms/s:Transform');
        // Sem transformação de canonicalização declarada, o XMLDSig aplica C14N inclusivo ao resultado do
        // enveloped-signature; é como assinam sistemas de prefeitura (ex.: ISSDIGITAL).
        $digestCanonical = match ($transforms->length) {
            1 => $methods['http://www.w3.org/TR/2001/REC-xml-c14n-20010315'],
            2 => $methods[$transforms->item(1)->getAttribute('Algorithm')] ?? null,
            default => null,
        };
        // A Sefin Nacional assina com RSA-SHA256. Sistemas próprios de prefeituras (ambGer 1)
        // ainda compartilham NFS-e assinadas com RSA-SHA1; o par SHA-1 vale só para elas.
        $algoritmos = [
            'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256' => ['http://www.w3.org/2001/04/xmlenc#sha256', 'sha256', OPENSSL_ALGO_SHA256],
        ];
        if (trim($get('/n:NFSe/n:infNFSe/n:ambGer')) === '1') {
            $algoritmos['http://www.w3.org/2000/09/xmldsig#rsa-sha1'] = ['http://www.w3.org/2000/09/xmldsig#sha1', 'sha1', OPENSSL_ALGO_SHA1];
        }
        $algoritmo = $algoritmos[$get($base.'/s:SignatureMethod/@Algorithm')] ?? null;
        if (! $canonical || ! $digestCanonical || ! $algoritmo || $xp->query($base.'/s:Reference')->length !== 1
            || $get($base.'/s:Reference/@URI') !== '#NFS'.$chave
            || $transforms->item(0)->getAttribute('Algorithm') !== 'http://www.w3.org/2000/09/xmldsig#enveloped-signature'
            || $get($base.'/s:Reference/s:DigestMethod/@Algorithm') !== $algoritmo[0]) {
            throw new NfseConsultaXmlException('XML_ASSINATURA_NAO_SUPORTADA', 'Assinatura do XML autorizado ausente ou não suportada.');
        }
        [, $hash, $openssl] = $algoritmo;
        $digest = base64_encode(hash($hash, $inf->item(0)->C14N(...$digestCanonical), true));
        $cert = "-----BEGIN CERTIFICATE-----\n".chunk_split(preg_replace('/\s/', '', $get('/n:NFSe/s:Signature/s:KeyInfo/s:X509Data/s:X509Certificate')), 64, "\n")."-----END CERTIFICATE-----\n";
        $signature = base64_decode($get('/n:NFSe/s:Signature/s:SignatureValue'), true);
        if (! hash_equals($digest, $get($base.'/s:Reference/s:DigestValue')) || ! is_string($signature)
            || @openssl_verify($xp->query($base)->item(0)->C14N(...$canonical), $signature, $cert, $openssl) !== 1) {
            throw new NfseConsultaXmlException('XML_INTEGRIDADE_INVALIDA', 'A assinatura ou a integridade do XML autorizado é inválida.');
        }
    }
}
