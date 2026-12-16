<?php

namespace App\Services\Nfse;

use App\Models\CertificadoDigital;
use App\Models\Empresa;
use App\Models\EmpresasOperadora;
use App\Models\Nfse\AcessoEmissao;
use App\Models\Nfse\Nota;
use App\Models\User;
use App\Services\AutomacaoFiscal\Sefaz\NfseConsultaXmlException;
use App\Services\AutomacaoFiscal\Sefaz\NfseSefinNacionalClient;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Storage;

class DocumentosAutorizadosNfse
{
    private function contexto(Empresa $empresa, Nota $nota, ?int $usuarioId = null): string
    {
        if (auth()->check() || $usuarioId === null) {
            app(PreparacaoNfse::class)->empresa($empresa->id);
            abort_unless(app(PreparacaoNfse::class)->podeEmitir()
                && ($usuarioId === null || (int) auth()->id() === $usuarioId), 403);
        } else {
            // A exportação é executada na fila, sem sessão HTTP. Revalidar o solicitante.
            $usuario = User::find($usuarioId);
            abort_unless($usuario && $usuario->podeAcessarSistema()
                && in_array($usuario->role, ['operador', 'admin', 'gerente', 'super_admin'], true)
                && ($usuario->isSuperAdmin() || (int) $usuario->empresa_operadora_id === (int) $empresa->empresa_operadora_id)
                && EmpresasOperadora::whereKey($empresa->empresa_operadora_id)->where('ativo', true)->exists()
                && Empresa::withoutGlobalScope('operadora')->where('empresa_operadora_id', $empresa->empresa_operadora_id)
                    ->whereKey($empresa->id)->where('ativo', true)->exists(), 403);
        }
        abort_unless((int) $nota->empresa_id === (int) $empresa->id && (int) $nota->empresa_operadora_id === (int) $empresa->empresa_operadora_id
            && $nota->status === 'emitida' && ! $nota->trashed(), 422);
        $chave = $nota->portal['chave'] ?? '';
        abort_unless(is_string($chave) && preg_match('/^[A-Za-z0-9]{50}$/D', $chave), 422);
        return $chave;
    }

    private function caminho(Empresa $empresa, Nota $nota, ?int $usuarioId = null): string
    {
        $chave = $this->contexto($empresa, $nota, $usuarioId);
        return "nfse-autorizadas/{$empresa->empresa_operadora_id}/{$empresa->id}/{$nota->id}/{$chave}.xml";
    }

    public function possui(Empresa $empresa, Nota $nota): bool
    {
        return Storage::disk('local')->exists($this->caminho($empresa, $nota));
    }

    public function guardarOriginal(Empresa $empresa, Nota $nota, string $xml, string $origem = 'importacao', ?int $usuarioId = null): void
    {
        $this->validar($empresa, $nota, $xml, $usuarioId);
        $path = $this->caminho($empresa, $nota, $usuarioId);
        if (Storage::disk('local')->exists($path)) {
            if (! hash_equals(hash('sha256', Storage::disk('local')->get($path)), hash('sha256', $xml))) {
                throw new NfseConsultaXmlException('XML_ARMAZENADO_DIVERGENTE', 'Já existe um XML autorizado diferente para esta nota.');
            }
            return;
        }
        $directory = '';
        foreach (explode('/', dirname($path)) as $part) {
            $directory = ltrim($directory.'/'.$part, '/');
            Storage::disk('local')->makeDirectory($directory);
            $absolute = Storage::disk('local')->path($directory);
            if (! is_dir($absolute) || ((fileperms($absolute) & 02770) !== 02770 && ! chmod($absolute, 02770))) {
                throw new NfseConsultaXmlException('ARMAZENAMENTO_DIRETORIO', 'Não foi possível preparar o armazenamento privado do XML.');
            }
        }
        if (! Storage::disk('local')->put($path, $xml) || ! chmod(Storage::disk('local')->path($path), 0660)) {
            throw new NfseConsultaXmlException('ARMAZENAMENTO_GRAVACAO', 'Não foi possível armazenar o XML autorizado.');
        }
        app(HistoricoNfse::class)->registrar($empresa, 'guardar_xml_autorizado', 'nfse_notas', $nota->id,
            ['chave' => $nota->portal['chave'], 'sha256' => hash('sha256', $xml), 'origem' => $origem], $usuarioId);
    }

    public function xml(Empresa $empresa, Nota $nota, int $usuarioId): string
    {
        $path = $this->caminho($empresa, $nota, $usuarioId);
        if (! Storage::disk('local')->exists($path)) {
            // A consulta por certificado recupera o original sem o CAPTCHA do download web.
            $entrada = app(ValidacaoPortalNfse::class)->entradaParaConsulta((int) $empresa->empresa_operadora_id, $empresa->id, $usuarioId, false);
            unset($entrada);
            $acesso = AcessoEmissao::withoutGlobalScope('operadora')->daEmpresa($empresa)->first();
            if (! $acesso?->certificado_digital_id) throw new NfseConsultaXmlException('CERTIFICADO_NAO_CONFIGURADO', 'Importe o XML autorizado ou configure um certificado para recuperá-lo pela Sefin.');
            $certificado = CertificadoDigital::withoutGlobalScope('operadora')->where('empresa_operadora_id', $empresa->empresa_operadora_id)
                ->findOrFail($acesso->certificado_digital_id);
            $cliente = app(NfseSefinNacionalClient::class);
            $origem = 'sefin';
            try {
                $xml = $cliente->baixarXmlPorChave($nota->portal['chave'], $certificado);
            } catch (\App\Services\AutomacaoFiscal\Sefaz\NfseChaveNaoSuportadaException) {
                $xml = $cliente->baixarXmlNoAdn($nota->portal['chave'], preg_replace('/\D/', '', $empresa->cnpj), $certificado);
                $origem = 'adn';
            }
            $this->guardarOriginal($empresa, $nota, $xml, $origem, $usuarioId);
        }
        $xml = Storage::disk('local')->get($path);
        $this->validar($empresa, $nota, $xml, $usuarioId);
        return $xml;
    }

    public function validar(Empresa $empresa, Nota $nota, string $xml, ?int $usuarioId = null): void
    {
        $chave = $this->contexto($empresa, $nota, $usuarioId);
        $doc = new DOMDocument;
        if ($xml === '' || strlen($xml) > 8388608 || stripos($xml, '<!DOCTYPE') !== false
            || ! @$doc->loadXML($xml, LIBXML_NONET) || $doc->doctype) throw new NfseConsultaXmlException('XML_INVALIDO', 'XML autorizado inválido.');
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('n', 'http://www.sped.fazenda.gov.br/nfse');
        $xp->registerNamespace('s', 'http://www.w3.org/2000/09/xmldsig#');
        $inf = $xp->query('/n:NFSe/n:infNFSe');
        $sig = $xp->query('/n:NFSe/s:Signature');
        $get = fn ($q) => $xp->evaluate('string('.$q.')');
        $root = '/n:NFSe/n:infNFSe';
        $dps = $root.'/n:DPS/n:infDPS';
        if ($inf->length !== 1 || $sig->length !== 1 || $inf->item(0)->getAttribute('Id') !== 'NFS'.$chave
            || $get($root.'/n:cStat') !== '100' || $get($dps.'/n:tpAmb') !== '1'
            || $get($root.'/n:emit/n:CNPJ') !== preg_replace('/\D/', '', $empresa->cnpj)
            || $get($dps.'/n:prest/n:CNPJ') !== preg_replace('/\D/', '', $empresa->cnpj)
            || $get($dps.'/n:toma/n:CNPJ | '.$dps.'/n:toma/n:CPF') !== data_get($nota->snapshot, 'tomador.documento')
            || $get($dps.'/n:dCompet') !== $nota->competencia->toDateString()
            || $get($dps.'/n:valores/n:vServPrest/n:vServ') !== (string) $nota->valor) {
            throw new NfseConsultaXmlException('XML_DADOS_DIVERGENTES', 'O XML não corresponde à nota autorizada, empresa, tomador, competência ou valor.');
        }
        $base = '/n:NFSe/s:Signature/s:SignedInfo';
        $methods = [
            'http://www.w3.org/TR/2001/REC-xml-c14n-20010315' => [false, false],
            'http://www.w3.org/2001/10/xml-exc-c14n#' => [true, false],
            'http://www.w3.org/2001/10/xml-exc-c14n#WithComments' => [true, true],
        ];
        $canonical = $methods[$get($base.'/s:CanonicalizationMethod/@Algorithm')] ?? null;
        $transforms = $xp->query($base.'/s:Reference/s:Transforms/s:Transform');
        $digestCanonical = $transforms->length === 2 ? ($methods[$transforms->item(1)->getAttribute('Algorithm')] ?? null) : null;
        if (! $canonical || ! $digestCanonical || $xp->query($base.'/s:Reference')->length !== 1
            || $get($base.'/s:Reference/@URI') !== '#NFS'.$chave
            || $transforms->item(0)->getAttribute('Algorithm') !== 'http://www.w3.org/2000/09/xmldsig#enveloped-signature'
            || $get($base.'/s:SignatureMethod/@Algorithm') !== 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256'
            || $get($base.'/s:Reference/s:DigestMethod/@Algorithm') !== 'http://www.w3.org/2001/04/xmlenc#sha256') {
            throw new NfseConsultaXmlException('XML_ASSINATURA_NAO_SUPORTADA', 'Assinatura do XML autorizado ausente ou não suportada.');
        }
        $digest = base64_encode(hash('sha256', $inf->item(0)->C14N(...$digestCanonical), true));
        $cert = "-----BEGIN CERTIFICATE-----\n".chunk_split(preg_replace('/\s/', '', $get('/n:NFSe/s:Signature/s:KeyInfo/s:X509Data/s:X509Certificate')), 64, "\n")."-----END CERTIFICATE-----\n";
        $signature = base64_decode($get('/n:NFSe/s:Signature/s:SignatureValue'), true);
        if (! hash_equals($digest, $get($base.'/s:Reference/s:DigestValue')) || ! is_string($signature)
            || @openssl_verify($xp->query($base)->item(0)->C14N(...$canonical), $signature, $cert, OPENSSL_ALGO_SHA256) !== 1) {
            throw new NfseConsultaXmlException('XML_INTEGRIDADE_INVALIDA', 'A assinatura ou a integridade do XML autorizado é inválida.');
        }
    }
}
