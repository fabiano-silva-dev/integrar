<?php

namespace App\Services\Nfse\Dps;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;

class RetornoSefinRestrita
{
    public static function chaveValida(string $chave): bool
    {
        // Aceita posições alfanuméricas somente para consulta no endpoint restrito.
        // A futura alteração do formato oficial será homologada antes de produção.
        return (bool) preg_match('/^[A-Z0-9]{50}$/D', $chave);
    }

    /**
     * Confere a assinatura XMLDSig da SEFIN na NFS-e (exc-c14n, RSA-SHA256) e o certificado do ambiente.
     * Usada quando a NFS-e chega por outro meio que não a resposta da API, como o download no Emissor Nacional.
     */
    public static function assinaturaSefinValida(string $xml, int $ambiente, string $raiz = 'NFSe', string $grupo = 'infNFSe'): bool
    {
        try {
            return self::conferirAssinaturaSefin($xml, $ambiente, $raiz, $grupo);
        } catch (\Throwable) {
            return false;
        }
    }

    private static function conferirAssinaturaSefin(string $xml, int $ambiente, string $raiz, string $grupo): bool
    {
        $xp = self::xpath($xml, 8388608);
        $xp->registerNamespace('s', 'http://www.w3.org/2000/09/xmldsig#');
        $sig = '/n:'.$raiz.'/s:Signature';
        $inf = $xp->query('/n:'.$raiz.'/n:'.$grupo);
        $info = $xp->query($sig.'/s:SignedInfo');
        if ($inf->length !== 1 || $info->length !== 1
            || self::unico($xp, $sig.'/s:SignedInfo/s:Reference/@URI') !== '#'.$inf->item(0)->getAttribute('Id')
            || self::unico($xp, $sig.'/s:SignedInfo/s:SignatureMethod/@Algorithm') !== 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256'
            || self::unico($xp, $sig.'/s:SignedInfo/s:Reference/s:DigestMethod/@Algorithm') !== 'http://www.w3.org/2001/04/xmlenc#sha256') {
            return false;
        }
        // Canonicalização declarada: exclusiva ou inclusiva, com ou sem comentários.
        [$exclusiva, $comentarios] = match (self::unico($xp, $sig.'/s:SignedInfo/s:CanonicalizationMethod/@Algorithm')) {
            'http://www.w3.org/2001/10/xml-exc-c14n#WithComments' => [true, true],
            'http://www.w3.org/2001/10/xml-exc-c14n#' => [true, false],
            'http://www.w3.org/TR/2001/REC-xml-c14n-20010315#WithComments' => [false, true],
            'http://www.w3.org/TR/2001/REC-xml-c14n-20010315' => [false, false],
            default => [null, null],
        };
        if ($exclusiva === null) {
            return false;
        }
        $digest = base64_encode(hash('sha256', (string) $inf->item(0)->C14N($exclusiva, $comentarios), true));
        if (! hash_equals(self::unico($xp, $sig.'/s:SignedInfo/s:Reference/s:DigestValue'), $digest)) {
            return false;
        }
        $pem = "-----BEGIN CERTIFICATE-----\n".chunk_split(preg_replace('/\s+/', '', self::unico($xp, $sig.'/s:KeyInfo/s:X509Data/s:X509Certificate')), 64)."-----END CERTIFICATE-----\n";
        $cert = openssl_x509_parse($pem);
        $cn = strtoupper((string) ($cert['subject']['CN'] ?? ''));
        if (! $cert || ($cert['issuer']['O'] ?? null) !== 'ICP-Brasil' || ! str_ends_with($cn, '.NFSE.GOV.BR')
            || ($ambiente === 1) !== str_contains($cn, '.PRODUCAO.')) {
            return false;
        }
        $assinatura = base64_decode(preg_replace('/\s+/', '', self::unico($xp, $sig.'/s:SignatureValue')), true);

        return is_string($assinatura) && openssl_verify((string) $info->item(0)->C14N($exclusiva, $comentarios), $assinatura, $pem, OPENSSL_ALGO_SHA256) === 1;
    }

    /**
     * Confere o evento devolvido pela SEFIN para o pedido transmitido: mesmo pedido (Id e resumo da assinatura),
     * mesma NFS-e, mesmo ambiente e o tipo de evento esperado. Devolve o XML do evento e o número sequencial.
     *
     * @return array{xml: string, sequencia: int, id: string}
     */
    public static function confirmarEvento(array $json, string $idPedido, string $resumoPedido, string $chave, string $tipo, int $ambiente): array
    {
        if ((int) ($json['tipoAmbiente'] ?? 0) !== $ambiente || ! is_string($json['eventoXmlGZipB64'] ?? null)) {
            throw new RuntimeException('Resposta do evento incompleta.');
        }
        $gzip = base64_decode($json['eventoXmlGZipB64'], true);
        $xml = is_string($gzip) && strlen($gzip) <= 4194304 ? @gzdecode($gzip, 8388608) : false;
        if (! is_string($xml) || $xml === '') {
            throw new RuntimeException('XML do evento ilegível.');
        }
        $ev = self::xpath($xml, 8388608);
        $idEvento = self::unico($ev, '/n:evento/n:infEvento/@Id');
        $resumo = '/s:Signature/s:SignedInfo/s:Reference/s:DigestValue';
        if (! preg_match('/^EVT'.preg_quote($chave.$tipo, '/').'(\d{3})$/D', $idEvento, $m)
            || self::unico($ev, '/n:evento/n:infEvento/n:pedRegEvento/n:infPedReg/@Id') !== $idPedido
            || self::unico($ev, '/n:evento/n:infEvento/n:pedRegEvento/n:infPedReg/n:chNFSe') !== $chave
            || self::unico($ev, '/n:evento/n:infEvento/n:pedRegEvento/n:infPedReg/n:tpAmb') !== (string) $ambiente
            || $ev->query('/n:evento/n:infEvento/n:pedRegEvento/n:infPedReg/n:e'.$tipo)->length !== 1
            || (int) self::unico($ev, '/n:evento/n:infEvento/n:nSeqEvento') !== (int) $m[1]
            || $resumoPedido === '' || ! hash_equals($resumoPedido, self::unico($ev, '/n:evento/n:infEvento/n:pedRegEvento'.$resumo))) {
            throw new RuntimeException('O evento devolvido não corresponde ao pedido transmitido.');
        }

        return ['xml' => $xml, 'sequencia' => (int) $m[1], 'id' => $idEvento];
    }

    public static function validarDps(string $xml, int $ambiente = 2): DOMXPath
    {
        $xp = self::xpath($xml, 1048576);
        if (! in_array($ambiente, [1, 2], true) || $xp->query('/n:DPS/n:infDPS')->length !== 1
            || self::unico($xp, '/n:DPS/n:infDPS/n:tpAmb') !== (string) $ambiente
            || $xp->query('/n:DPS/s:Signature')->length !== 1
            || $xp->query('//n:subst')->length !== 0) {
            throw new RuntimeException('DPS fora do escopo restrito.');
        }
        return $xp;
    }

    public static function json(array $resposta): array
    {
        $body = $resposta['body'] ?? '';
        if (! is_string($body) || strlen($body) > 12582912) {
            return [];
        }
        $j = json_decode($body, true);
        return is_array($j) ? $j : [];
    }

    public static function codigos(array $json): array
    {
        $codigos = [];
        foreach (array_slice(is_array($json['erros'] ?? null) ? $json['erros'] : [], 0, 20) as $erro) {
            $codigo = is_array($erro) ? ($erro['codigo'] ?? null) : null;
            if (is_string($codigo) && preg_match('/^[A-Z0-9_-]{1,20}$/D', $codigo)) {
                $codigos[] = $codigo;
            }
        }
        return array_values(array_unique($codigos));
    }

    /** Confirma apenas resposta coerente com o documento enviado, no mesmo ambiente. */
    public static function confirmar(array $json, string $dpsXml, string $id, ?string $chaveConsultada = null, int $ambiente = 2): array
    {
        $chave = $json['chaveAcesso'] ?? $chaveConsultada;
        // Em produção a SEFIN devolve em idDps o Id da NFS-e ("NFS" + chave), e não o da DPS enviada.
        // A DPS é conferida abaixo pelo infDPS/@Id e pelo conteúdo integral dentro do XML autorizado.
        if (! is_string($chave) || ! self::chaveValida($chave)
            || ($chaveConsultada !== null && $chave !== $chaveConsultada)
            || (isset($json['idDps']) && $json['idDps'] !== $id && $json['idDps'] !== 'NFS'.$chave)
            || (isset($json['tipoAmbiente']) && (string) $json['tipoAmbiente'] !== (string) $ambiente)) {
            throw new RuntimeException('Identidade da resposta não confirmada.');
        }
        $b64 = $json['nfseXmlGZipB64'] ?? null;
        if (! is_string($b64) || strlen($b64) > 12582912 || ! is_string($bin = base64_decode($b64, true))
            || ! str_starts_with($bin, "\x1f\x8b") || ! is_string($xml = self::descompactar($bin))) {
            throw new RuntimeException('XML retornado indisponível.');
        }
        $origem = self::validarDps($dpsXml, $ambiente);
        $retorno = self::xpath($xml, 8388608);
        $prefixo = '/n:NFSe/n:infNFSe';
        $inf = $prefixo.'/n:DPS/n:infDPS';
        if (self::unico($retorno, $prefixo.'/@Id') !== 'NFS'.$chave
            || self::unico($retorno, $prefixo.'/n:cStat') !== '100'
            || self::unico($retorno, $inf.'/@Id') !== $id
            || self::unico($origem, '/n:DPS/n:infDPS/@Id') !== $id
            || self::unico($retorno, $inf.'/n:tpAmb') !== (string) $ambiente) {
            throw new RuntimeException('Identidade ou situação da NFS-e divergente.');
        }
        $a = $origem->query('/n:DPS/n:infDPS')->item(0);
        $b = $retorno->query($inf)->item(0);
        // Comparação conservadora de todo o conteúdo da DPS, ignorando prefixos e indentação.
        if (! $a instanceof DOMElement || ! $b instanceof DOMElement || self::estrutura($a) !== self::estrutura($b)) {
            throw new RuntimeException('DPS retornada diverge do conteúdo aprovado.');
        }
        $docTag = $origem->query('/n:DPS/n:infDPS/n:prest/n:CNPJ')->length === 1 ? 'CNPJ' : 'CPF';
        if (self::unico($retorno, $prefixo.'/n:emit/n:'.$docTag) !== self::unico($origem, '/n:DPS/n:infDPS/n:prest/n:'.$docTag)) {
            throw new RuntimeException('Prestador retornado divergente.');
        }
        return ['chave' => $chave, 'xml' => $xml];
    }

    private static function descompactar(string $bin): string|false
    {
        // GZIP malformado é retorno não confirmado, não aviso PHP nem conteúdo de log.
        set_error_handler(static fn () => true, E_WARNING);
        try {
            return gzdecode($bin, 8388608);
        } finally {
            restore_error_handler();
        }
    }

    private static function estrutura(DOMElement $node): array
    {
        $attrs = [];
        foreach ($node->attributes as $attr) {
            $attrs[($attr->namespaceURI ?? '').':'.$attr->localName] = $attr->value;
        }
        ksort($attrs);
        $filhos = [];
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $filhos[] = self::estrutura($child);
            }
        }
        return [$node->namespaceURI, $node->localName, $attrs, $filhos === [] ? $node->textContent : $filhos];
    }

    private static function xpath(string $xml, int $max): DOMXPath
    {
        $dom = new DOMDocument;
        if ($xml === '' || strlen($xml) > $max || stripos($xml, '<!DOCTYPE') !== false || ! @$dom->loadXML($xml, LIBXML_NONET) || $dom->doctype) {
            throw new RuntimeException('XML inválido.');
        }
        $xp = new DOMXPath($dom);
        $xp->registerNamespace('n', GeradorDps::NS);
        $xp->registerNamespace('s', AssinadorDps::NS);
        return $xp;
    }

    private static function unico(DOMXPath $xp, string $path): string
    {
        $n = $xp->query($path);
        if (! $n || $n->length !== 1 || $n->item(0)->nodeValue === '') {
            throw new RuntimeException('Campo XML ausente ou ambíguo.');
        }
        return $n->item(0)->nodeValue;
    }
}
