<?php

namespace App\Services\AutomacaoFiscal\Sefaz;

use App\Models\CertificadoDigital;
use App\Services\AutomacaoFiscal\AnaliseFiscalService;
use App\Services\AutomacaoFiscal\CertificadoDigitalService;
use RuntimeException;

/**
 * Cliente REST da Sefin Nacional — GET /nfse/{chaveAcesso} com mTLS do contribuinte.
 */
class NfseSefinNacionalClient
{
    public const FONTE = 'ws-sefin-nacional';

    public function __construct(
        private readonly CertificadoDigitalService $certificados,
    ) {}

    public function baixarXmlPorChave(string $chaveAcesso, CertificadoDigital $certificado): string
    {
        $chave = $this->normalizarChave($chaveAcesso);
        $url = $this->montarUrl($chave);
        $raw = $this->getJson($url, $certificado);

        return $this->interpretarRespostaHttp($raw['http'], $raw['body'], $chave);
    }

    /**
     * Consulta de diagnóstico: endpoints oficiais fixos, sem POST nem alteração da coleta.
     * Não equivale a autorização de emissão.
     */
    public function consultarXmlParaDiagnostico(string $chave, CertificadoDigital $certificado, string $ambiente): string
    {
        if (! preg_match('/^\d{50}$/D', $chave)) {
            throw new RuntimeException('Chave inválida.');
        }
        $base = match ($ambiente) {
            'restrita' => 'https://sefin.producaorestrita.nfse.gov.br/API/SefinNacional',
            'producao' => 'https://sefin.nfse.gov.br/SefinNacional',
            default => throw new RuntimeException('Ambiente inválido.'),
        };
        $raw = $this->getJson($base.'/nfse/'.$chave, $certificado, true);
        if ($raw['http'] !== 200) {
            throw new NfseConsultaDiagnosticoException('HTTP_SEFIN', $raw['http']);
        }
        $json = $this->decodificarJson($raw['body']);
        $b64 = $json['nfseXmlGZipB64'] ?? $json['NfseXmlGZipB64'] ?? null;
        if (! is_string($b64) || strlen($b64) > 8388608) {
            throw new NfseConsultaDiagnosticoException('RESPOSTA_INVALIDA', 200);
        }
        $bin = base64_decode($b64, true);
        $xml = is_string($bin) ? (str_starts_with(ltrim($bin), '<') ? $bin : @gzdecode($bin, 8388608)) : false;
        if (! is_string($xml) || strlen($xml) > 8388608) {
            throw new NfseConsultaDiagnosticoException('RESPOSTA_INVALIDA', 200);
        }
        return $xml;
    }

    public function montarUrl(string $chaveAcesso): string
    {
        $chave = $this->normalizarChave($chaveAcesso);
        $base = rtrim((string) config('automacao_fiscal.nfse_sefin_url', 'https://sefin.nfse.gov.br/SefinNacional'), '/');

        return $base.'/nfse/'.$chave;
    }

    public function baixarXmlNoAdn(string $chaveAcesso, string $cnpj, CertificadoDigital $certificado): string
    {
        $chave = $this->normalizarChave($chaveAcesso);
        if (! preg_match('/^\d{14}$/D', $cnpj)) throw new RuntimeException('CNPJ de consulta ao ADN inválido.');
        $nsu = 0;
        // O NSU é do contribuinte consultado, não o NSU do certificado procurador.
        for ($pagina = 0; $pagina < 20; $pagina++) {
            $url = 'https://adn.nfse.gov.br/contribuintes/DFe/'.$nsu.'?'.http_build_query(['cnpjConsulta' => $cnpj, 'lote' => 'true']);
            $raw = $this->getJson($url, $certificado);
            $json = $this->decodificarJson($raw['body']);
            if ($raw['http'] === 404 && ($json['StatusProcessamento'] ?? '') === 'NENHUM_DOCUMENTO_LOCALIZADO') break;
            if ($raw['http'] !== 200 || ($json['StatusProcessamento'] ?? '') !== 'DOCUMENTOS_LOCALIZADOS'
                || ! is_array($json['LoteDFe'] ?? null)) {
                throw new RuntimeException('O ADN não permitiu recuperar o XML autorizado (HTTP '.$raw['http'].'). Confira a procuração para distribuição de documentos.');
            }
            $proximo = $nsu;
            foreach ($json['LoteDFe'] as $documento) {
                if (! is_array($documento)) throw new RuntimeException('O ADN retornou um documento inválido.');
                $numero = (string) ($documento['NSU'] ?? '');
                if (! ctype_digit($numero) || strlen($numero) > 18) throw new RuntimeException('O ADN retornou um NSU inválido.');
                $proximo = max($proximo, (int) $numero);
                if (($documento['ChaveAcesso'] ?? '') === $chave && ($documento['TipoDocumento'] ?? '') === 'NFSE') {
                    return $this->decodificarXmlGzipBase64((string) ($documento['ArquivoXml'] ?? ''));
                }
            }
            if ($proximo <= $nsu) break;
            $nsu = $proximo;
        }
        throw new RuntimeException('A nota está emitida, mas o XML não foi localizado na distribuição do ADN. A disponibilização pode estar pendente; tente novamente mais tarde.');
    }

    public function normalizarChave(string $chaveAcesso): string
    {
        $chave = strtoupper(preg_replace('/\s+/', '', trim($chaveAcesso)));
        if (! preg_match('/^[A-Z0-9]{50}$/D', $chave)) {
            throw new RuntimeException('Chave de acesso da NFS-e inválida (esperado 50 caracteres).');
        }

        return $chave;
    }

    public function decodificarXmlGzipBase64(string $b64): string
    {
        $b64 = trim($b64);
        if ($b64 === '') {
            throw new RuntimeException('Sefin Nacional retornou XML vazio.');
        }

        $bin = base64_decode($b64, true);
        if ($bin === false || $bin === '') {
            throw new RuntimeException('Sefin Nacional: nfseXmlGZipB64 inválido.');
        }

        $xml = str_starts_with(ltrim($bin), '<') ? $bin : @gzdecode($bin, 8388608);
        if (! is_string($xml) || $xml === '' || ! str_contains($xml, '<')) {
            throw new RuntimeException('Sefin Nacional: não foi possível descompactar o XML da NFS-e.');
        }

        return $xml;
    }

    public function interpretarRespostaHttp(int $http, string $body, string $chaveEsperada = ''): string
    {
        $json = $this->decodificarJson($body);

        if ($http === 400 && ($json['erro']['codigo'] ?? null) === 'E2406') {
            throw new NfseChaveNaoSuportadaException;
        }

        if ($http === 401) {
            throw new RuntimeException('Sefin Nacional: certificado de cliente não aceito (HTTP 401).');
        }
        if ($http === 403) {
            throw new RuntimeException(
                'Sefin Nacional: o certificado não é prestador, tomador nem intermediário desta NFS-e (HTTP 403).'
                .$this->sufixoErro($json)
            );
        }
        if ($http === 404) {
            throw new RuntimeException(
                'Sefin Nacional: NFS-e não encontrada no ADN para esta chave (HTTP 404).'
                .$this->sufixoErro($json)
            );
        }
        if ($http >= 400) {
            throw new RuntimeException(
                'Sefin Nacional HTTP '.$http.': '.($this->mensagemErro($json) ?: mb_substr(strip_tags($body), 0, 300))
            );
        }

        $b64 = (string) ($json['nfseXmlGZipB64'] ?? $json['NfseXmlGZipB64'] ?? '');
        $xml = $this->decodificarXmlGzipBase64($b64);

        if ($chaveEsperada !== '' && ! str_contains(preg_replace('/\D+/', '', $xml) ?? '', $chaveEsperada)) {
            $chaveJson = AnaliseFiscalService::normalizarChaveAcesso((string) ($json['chaveAcesso'] ?? '')) ?? '';
            if ($chaveJson !== '' && $chaveJson !== $chaveEsperada) {
                throw new RuntimeException('Sefin Nacional retornou XML de outra chave de acesso.');
            }
        }

        return $xml;
    }

    /**
     * @return array{http: int, body: string}
     */
    protected function getJson(string $url, CertificadoDigital $certificado, bool $diagnostico = false): array
    {
        try {
            $mtls = $this->certificados->materializarCredenciaisMtls($certificado);
        } catch (\Throwable $e) {
            if ($diagnostico) {
                throw new NfseConsultaDiagnosticoException('CREDENCIAL_INDISPONIVEL');
            }
            throw $e;
        }

        try {
            $ch = curl_init($url);
            if ($ch === false) {
                throw new RuntimeException('Falha ao iniciar cURL para a Sefin Nacional.');
            }

            curl_setopt_array($ch, [
                CURLOPT_HTTPGET => true,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => [
                    'Accept: application/json',
                ],
                CURLOPT_SSLCERT => $mtls['cert'],
                CURLOPT_SSLKEY => $mtls['key'],
                CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT => (int) config('automacao_fiscal.nfse_sefin_connect_timeout_s', 10),
                CURLOPT_TIMEOUT => (int) config('automacao_fiscal.nfse_sefin_timeout_s', 30),
            ]);

            $body = curl_exec($ch);
            $errno = curl_errno($ch);
            // Somente consultas GET: uma reconexão quando o servidor encerra o socket.
            // Este cliente não transmite DPS nem repete comandos de emissão.
            if ($body === false && in_array($errno, [CURLE_RECV_ERROR, CURLE_GOT_NOTHING], true)) {
                curl_setopt($ch, CURLOPT_FRESH_CONNECT, true);
                $body = curl_exec($ch);
                $errno = curl_errno($ch);
            }
            $error = curl_error($ch);
            $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($errno !== 0) {
                if ($diagnostico) {
                    throw new NfseConsultaDiagnosticoException('CURL_SEFIN', $http ?: null, $errno);
                }
                throw new RuntimeException('Falha de comunicação com a Sefin Nacional: '.$error);
            }
            if (! is_string($body) || $body === '') {
                if ($diagnostico) {
                    throw new NfseConsultaDiagnosticoException($http >= 400 ? 'HTTP_SEFIN' : 'RESPOSTA_INVALIDA', $http ?: null);
                }
                throw new RuntimeException('Sefin Nacional retornou resposta vazia (HTTP '.$http.').');
            }

            return ['http' => $http, 'body' => $body];
        } finally {
            ($mtls['cleanup'])();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decodificarJson(string $body): array
    {
        $decoded = json_decode($body, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function mensagemErro(array $json): string
    {
        if (isset($json['erros'][0]['descricao']) && is_string($json['erros'][0]['descricao'])) {
            return $json['erros'][0]['descricao'];
        }
        if (isset($json['mensagem']) && is_string($json['mensagem'])) {
            return $json['mensagem'];
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function sufixoErro(array $json): string
    {
        $msg = $this->mensagemErro($json);

        return $msg !== '' ? ' '.$msg : '';
    }
}
