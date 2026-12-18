<?php

namespace App\Services\AutomacaoFiscal\Sefaz;

use App\Models\CertificadoDigital;
use App\Services\OperadoraStorage;
use Illuminate\Support\Facades\Storage;

final class NfseAdnAcervo
{
    private readonly string $diretorio;

    public function __construct(CertificadoDigital $certificado, private readonly string $cnpj)
    {
        if (! preg_match('/^\d{14}$/D', $cnpj) || (int) $certificado->empresa_operadora_id <= 0 || (int) $certificado->id <= 0) {
            throw new NfseConsultaXmlException('ADN_CONTEXTO_INVALIDO', 'A distribuição do ADN exige contribuinte e certificado vinculados a um escritório.');
        }
        $credencial = hash('sha256', $certificado->id.'|'.$certificado->fingerprint);
        $this->diretorio = OperadoraStorage::diskPath('automacao-fiscal/adn-nfse/'.$cnpj.'/'.$credencial, (int) $certificado->empresa_operadora_id);
    }

    public function chaveLock(): string
    {
        return 'nfse-adn:'.hash('sha256', $this->diretorio);
    }

    public function nsu(): int
    {
        $disk = Storage::disk('local');
        $path = $this->diretorio.'/nsu.txt';
        if (! $disk->exists($path)) {
            return 0;
        }

        $valor = $disk->get($path);
        if (! is_string($valor) || ! preg_match('/^\d{1,18}$/D', $valor)) {
            throw new NfseConsultaXmlException('ADN_CURSOR_INVALIDO', 'O cursor do ADN está inválido. Solicite a revisão do acervo antes de continuar.');
        }

        return (int) $valor;
    }

    public function avancar(int $nsu): void
    {
        $this->gravar($this->diretorio.'/nsu.txt', (string) $nsu);
    }

    public function xml(string $chave): ?string
    {
        $path = $this->caminhoXml($chave);
        $disk = Storage::disk('local');
        if (! $disk->exists($path)) {
            return null;
        }

        $xml = $disk->get($path);
        if (! is_string($xml)) {
            throw new NfseConsultaXmlException('ADN_ACERVO_LEITURA', 'Não foi possível ler o XML armazenado pelo ADN.');
        }
        $this->validar($chave, $xml);

        return $xml;
    }

    public function guardar(string $chave, string $xml): void
    {
        $this->validar($chave, $xml);
        $path = $this->caminhoXml($chave);
        $existente = $this->xml($chave);
        if ($existente !== null) {
            if (! hash_equals(hash('sha256', $existente), hash('sha256', $xml))) {
                throw new NfseConsultaXmlException('ADN_XML_DIVERGENTE', 'O ADN retornou um XML diferente para uma chave já armazenada.');
            }

            return;
        }
        $this->gravar($path, $xml);
    }

    private function caminhoXml(string $chave): string
    {
        if (! preg_match('/^[A-Z0-9]{50}$/D', $chave)) {
            throw new NfseConsultaXmlException('ADN_CHAVE_INVALIDA', 'O ADN retornou uma chave de NFS-e inválida.');
        }

        return $this->diretorio.'/xml/'.$chave.'.xml';
    }

    private function validar(string $chave, string $xml): void
    {
        $doc = new \DOMDocument;
        if ($xml === '' || strlen($xml) > 8388608 || stripos($xml, '<!DOCTYPE') !== false
            || ! @$doc->loadXML($xml, LIBXML_NONET) || $doc->doctype !== null) {
            throw new NfseConsultaXmlException('ADN_XML_INVALIDO', 'O ADN retornou um XML de NFS-e inválido.');
        }
        $xp = new \DOMXPath($doc);
        $xp->registerNamespace('n', 'http://www.sped.fazenda.gov.br/nfse');
        $base = '/n:NFSe/n:infNFSe';
        $inf = $xp->query($base);
        if ($inf->length !== 1 || $inf->item(0)->getAttribute('Id') !== 'NFS'.$chave) {
            throw new NfseConsultaXmlException('ADN_CHAVE_DIVERGENTE', 'A chave do XML não corresponde à chave distribuída pelo ADN.');
        }

        $dps = $base.'/n:DPS/n:infDPS';
        $identidades = $xp->query($base.'/n:emit/n:CNPJ | '.$dps.'/n:prest/n:CNPJ | '.$dps.'/n:toma/n:CNPJ | '.$dps.'/n:interm/n:CNPJ');
        foreach ($identidades as $identidade) {
            if (trim($identidade->textContent) === $this->cnpj) {
                return;
            }
        }

        throw new NfseConsultaXmlException('ADN_CONTRIBUINTE_DIVERGENTE', 'O XML distribuído não identifica o contribuinte consultado como participante da NFS-e.');
    }

    private function gravar(string $path, string $conteudo): void
    {
        $disk = Storage::disk('local');
        $disk->makeDirectory(dirname($path));
        // Web e workers compartilham os arquivos privados pelo grupo da aplicação.
        foreach (array_unique([dirname($this->diretorio, 2), dirname($this->diretorio), $this->diretorio, dirname($path)]) as $diretorio) {
            $absolute = $disk->path($diretorio);
            if (! is_dir($absolute) || ((fileperms($absolute) & 02770) !== 02770 && ! @chmod($absolute, 02770))) {
                throw new NfseConsultaXmlException('ADN_ACERVO_GRAVACAO', 'Não foi possível preparar o diretório privado do ADN.');
            }
        }
        $destino = $disk->path($path);
        $tmp = @tempnam(dirname($destino), '.adn-');
        if ($tmp === false) {
            throw new NfseConsultaXmlException('ADN_ACERVO_GRAVACAO', 'Não foi possível preparar a gravação do acervo do ADN.');
        }
        try {
            // Renomeação atômica: nunca publica um XML ou cursor parcialmente escrito.
            if (! @chmod($tmp, 0660) || @file_put_contents($tmp, $conteudo) !== strlen($conteudo) || ! @rename($tmp, $destino)) {
                throw new NfseConsultaXmlException('ADN_ACERVO_GRAVACAO', 'Não foi possível gravar o acervo do ADN.');
            }
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }
}
