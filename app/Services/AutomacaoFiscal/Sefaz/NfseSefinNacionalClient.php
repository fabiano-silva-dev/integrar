<?php

namespace App\Services\AutomacaoFiscal\Sefaz;

use App\Models\CertificadoDigital;
use App\Services\AutomacaoFiscal\AnaliseFiscalService;
use App\Services\AutomacaoFiscal\CertificadoDigitalService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Contracts\Cache\LockTimeoutException;
use RuntimeException;

/**
 * Cliente REST da Sefin Nacional — GET /nfse/{chaveAcesso} com mTLS do contribuinte.
 */
class NfseSefinNacionalClient
{
    public const FONTE = 'ws-sefin-nacional';

    private const INTERVALOS_TENTATIVAS = [2, 4];

    private const LIMITE_CONSULTA_SEGUNDOS = 40;

    public function __construct(
        private readonly CertificadoDigitalService $certificados,
    ) {}

    public function baixarXmlPorChave(string $chaveAcesso, CertificadoDigital $certificado): string
    {
        $chave = $this->normalizarChave($chaveAcesso);
        $url = $this->montarUrl($chave);
        return $this->consultarComTentativas('sefin', $chave, function (int $limite) use ($url, $certificado, $chave): string {
            $raw = $this->getJson($url, $certificado, false, $limite);

            return $this->interpretarRespostaHttp($raw['http'], $raw['body'], $chave);
        });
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
        $acervo = new NfseAdnAcervo($certificado, $cnpj);

        if (($xml = $acervo->xml($chave)) !== null) {
            return $xml;
        }

        try {
            return Cache::lock($acervo->chaveLock(), 120)->block(45, function () use ($chave, $cnpj, $certificado, $acervo): string {
                // Outro worker pode ter preenchido o acervo enquanto aguardávamos o lock.
                if (($xml = $acervo->xml($chave)) !== null) {
                    return $xml;
                }

                return $this->consultarComTentativas('adn', $chave, fn (int $limite): string => $this->buscarNoAdn($chave, $cnpj, $certificado, $limite, $acervo));
            });
        } catch (LockTimeoutException) {
            throw new NfseConsultaXmlException('ADN_EM_SINCRONIZACAO', 'O ADN está sendo sincronizado por outra consulta. Tente novamente em instantes.', true);
        }
    }

    /** Pré-carrega lotes disponíveis, sem presumir cobertura de um período de emissão. */
    public function sincronizarAdn(string $cnpj, CertificadoDigital $certificado): void
    {
        $acervo = new NfseAdnAcervo($certificado, $cnpj);
        // As várias janelas do onboarding não devem repetir a mesma varredura.
        if (! Cache::add($acervo->chaveLock().':preparo', true, now()->addMinutes(30))) {
            return;
        }
        Cache::lock($acervo->chaveLock(), 120)->block(45, function () use ($cnpj, $certificado, $acervo): void {
            $this->buscarNoAdn(null, $cnpj, $certificado, hrtime(true) + self::LIMITE_CONSULTA_SEGUNDOS * 1_000_000_000, $acervo);
        });
    }

    private function buscarNoAdn(?string $chave, string $cnpj, CertificadoDigital $certificado, int $limite, NfseAdnAcervo $acervo): string
    {
        $espera = $acervo->chaveLock().':espera';
        if ($codigo = Cache::get($espera)) {
            if ($chave === null) {
                return '';
            }
            throw new NfseConsultaXmlException($codigo, 'Distribuição ADN aguardando nova janela de consulta.');
        }
        $nsu = $acervo->nsu();
        // O cursor só avança depois de armazenar TODOS os XMLs do lote.
        for ($pagina = 0; $pagina < 20; $pagina++) {
            $url = 'https://adn.nfse.gov.br/contribuintes/DFe/'.$nsu.'?'.http_build_query(['cnpjConsulta' => $cnpj, 'lote' => 'true']);
            $raw = $this->getJson($url, $certificado, false, $limite);
            $json = $this->decodificarJson($raw['body']);
            $this->verificarHttpTransitorio($raw['http']);
            if ($raw['http'] === 429) {
                Cache::put($espera, 'ADN_LIMITE_CONSUMO', now()->addHour());
                throw new NfseConsultaXmlException('ADN_LIMITE_CONSUMO', 'O ADN atingiu o limite de consultas. O último NSU foi preservado; aguarde antes de tentar novamente.', http: 429);
            }
            if ($raw['http'] === 404 && ($json['StatusProcessamento'] ?? '') === 'NENHUM_DOCUMENTO_LOCALIZADO') {
                Cache::put($espera, 'XML_AINDA_NAO_DISTRIBUIDO', now()->addMinutes(30));
                break;
            }
            if ($raw['http'] !== 200 || ($json['StatusProcessamento'] ?? '') !== 'DOCUMENTOS_LOCALIZADOS'
                || ! is_array($json['LoteDFe'] ?? null)) {
                throw new NfseConsultaXmlException('ADN_CONSULTA_RECUSADA', 'O ADN não permitiu recuperar o XML autorizado (HTTP '.$raw['http'].'). Confira a procuração para distribuição de documentos.', http: $raw['http']);
            }
            $proximo = $nsu;
            foreach ($json['LoteDFe'] as $documento) {
                if (! is_array($documento)) {
                    throw new NfseConsultaXmlException('ADN_DOCUMENTO_INVALIDO', 'O ADN retornou um documento inválido.', http: 200);
                }
                $numero = (string) ($documento['NSU'] ?? '');
                if (! ctype_digit($numero) || strlen($numero) > 18) {
                    throw new NfseConsultaXmlException('ADN_NSU_INVALIDO', 'O ADN retornou um NSU inválido.', http: 200);
                }
                $proximo = max($proximo, (int) $numero);
                if (($documento['TipoDocumento'] ?? '') === 'NFSE') {
                    $chaveLote = $this->normalizarChave((string) ($documento['ChaveAcesso'] ?? ''));
                    $xml = $this->decodificarXmlGzipBase64((string) ($documento['ArquivoXml'] ?? ''));
                    $acervo->guardar($chaveLote, $xml);
                }
            }
            if ($proximo <= $nsu) {
                throw new NfseConsultaXmlException('ADN_SEM_AVANCO_NSU', 'A distribuição do ADN não avançou o NSU.', http: 200);
            }
            $acervo->avancar($proximo);
            $nsu = $proximo;
            if ($chave !== null && ($xml = $acervo->xml($chave)) !== null) {
                return $xml;
            }
        }
        if ($chave === null) {
            return '';
        }
        if ($pagina === 20) {
            throw new NfseConsultaXmlException('ADN_LIMITE_PAGINACAO', 'O XML ainda não foi localizado nos lotes do ADN. O progresso foi salvo; tente novamente para continuar a partir do último NSU.');
        }
        throw new NfseConsultaXmlException('XML_AINDA_NAO_DISTRIBUIDO', 'A nota está emitida, mas o XML não foi localizado na distribuição do ADN. A disponibilização pode estar pendente; tente novamente mais tarde.', false, 404);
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
            throw new NfseConsultaXmlException('XML_VAZIO', 'O ambiente nacional retornou XML vazio.', true, 200);
        }

        $bin = base64_decode($b64, true);
        if ($bin === false || $bin === '') {
            throw new NfseConsultaXmlException('XML_BASE64_INVALIDO', 'O ambiente nacional retornou XML com codificação inválida.', http: 200);
        }

        $xml = str_starts_with(ltrim($bin), '<') ? $bin : @gzdecode($bin, 8388608);
        if (! is_string($xml) || $xml === '' || ! str_contains($xml, '<')) {
            throw new NfseConsultaXmlException('XML_COMPACTACAO_INVALIDA', 'Não foi possível descompactar o XML da NFS-e.', http: 200);
        }

        return $xml;
    }

    public function interpretarRespostaHttp(int $http, string $body, string $chaveEsperada = ''): string
    {
        $json = $this->decodificarJson($body);

        if ($http === 400 && ($json['erro']['codigo'] ?? null) === 'E2406') {
            throw new NfseChaveNaoSuportadaException;
        }

        $this->verificarHttpTransitorio($http);

        if ($http === 401) {
            throw new NfseConsultaXmlException('CERTIFICADO_RECUSADO', 'Sefin Nacional: certificado de cliente não aceito (HTTP 401).', http: $http);
        }
        if ($http === 403) {
            throw new NfseConsultaXmlException('ACESSO_NEGADO', 'Sefin Nacional: acesso não autorizado para o certificado ou procurador (HTTP 403).', http: $http);
        }
        if ($http === 404) {
            throw new NfseConsultaXmlException('XML_NAO_LOCALIZADO', 'Sefin Nacional: NFS-e não encontrada no ADN para esta chave (HTTP 404).', true, $http);
        }
        if ($http !== 200) {
            throw new NfseConsultaXmlException('HTTP_SEFIN', 'Sefin Nacional HTTP '.$http.'.', http: $http);
        }
        if ($json === [] && trim($body) !== '{}') {
            throw new NfseConsultaXmlException('RESPOSTA_JSON_INVALIDA', 'Sefin Nacional retornou uma resposta inválida.', http: 200);
        }

        $b64 = (string) ($json['nfseXmlGZipB64'] ?? $json['NfseXmlGZipB64'] ?? '');
        $xml = $this->decodificarXmlGzipBase64($b64);

        if ($chaveEsperada !== '' && ! str_contains(preg_replace('/\D+/', '', $xml) ?? '', $chaveEsperada)) {
            $chaveJson = AnaliseFiscalService::normalizarChaveAcesso((string) ($json['chaveAcesso'] ?? '')) ?? '';
            if ($chaveJson !== '' && $chaveJson !== $chaveEsperada) {
                throw new NfseConsultaXmlException('CHAVE_DIVERGENTE', 'Sefin Nacional retornou XML de outra chave de acesso.', http: 200);
            }
        }

        return $xml;
    }

    private function verificarHttpTransitorio(int $http): void
    {
        if (in_array($http, [408, 500, 502, 503, 504], true)) {
            throw new NfseConsultaXmlException('HTTP_TRANSITORIO', 'Ambiente nacional temporariamente indisponível (HTTP '.$http.').', true, $http);
        }
    }

    private function consultarComTentativas(string $origem, string $chave, callable $consulta): string
    {
        $limite = hrtime(true) + self::LIMITE_CONSULTA_SEGUNDOS * 1_000_000_000;
        $referencia = hash('sha256', $chave);

        for ($tentativa = 1; ; $tentativa++) {
            $inicio = hrtime(true);
            $contexto = ['origem' => $origem, 'chave_sha256' => $referencia, 'tentativa' => $tentativa];
            try {
                $xml = $consulta($limite);
                Log::info('nfse.consulta_xml.tentativa', $contexto + [
                    'codigo' => 'XML_RECUPERADO', 'http' => 200, 'curl' => null,
                    'duracao_ms' => (int) ((hrtime(true) - $inicio) / 1_000_000), 'nova_tentativa' => false,
                ]);

                return $xml;
            } catch (NfseChaveNaoSuportadaException $e) {
                Log::info('nfse.consulta_xml.tentativa', $contexto + [
                    'codigo' => 'E2406', 'http' => 400, 'curl' => null,
                    'duracao_ms' => (int) ((hrtime(true) - $inicio) / 1_000_000), 'nova_tentativa' => false,
                ]);
                throw $e;
            } catch (NfseConsultaXmlException $e) {
                $intervalo = self::INTERVALOS_TENTATIVAS[$tentativa - 1] ?? null;
                $repetir = $e->transitorio && $intervalo !== null
                    && hrtime(true) + ($intervalo + 1) * 1_000_000_000 < $limite;
                Log::warning('nfse.consulta_xml.tentativa', $contexto + [
                    'codigo' => $e->codigoTecnico, 'http' => $e->http, 'curl' => $e->curl,
                    'duracao_ms' => (int) ((hrtime(true) - $inicio) / 1_000_000), 'nova_tentativa' => $repetir,
                ]);
                if (! $repetir) throw $e;
                $this->aguardarNovaTentativa($intervalo);
            }
        }
    }

    protected function aguardarNovaTentativa(int $segundos): void
    {
        sleep($segundos);
    }

    /**
     * @return array{http: int, body: string}
     */
    protected function getJson(string $url, CertificadoDigital $certificado, bool $diagnostico = false, ?int $limite = null): array
    {
        try {
            $mtls = $this->certificados->materializarCredenciaisMtls($certificado);
        } catch (\Throwable $e) {
            if ($diagnostico) {
                throw new NfseConsultaDiagnosticoException('CREDENCIAL_INDISPONIVEL');
            }
            throw new NfseConsultaXmlException('CREDENCIAL_INDISPONIVEL', 'Não foi possível preparar o certificado digital.');
        }

        try {
            $timeout = max(1, (int) config('automacao_fiscal.nfse_sefin_timeout_s', 30)) * 1000;
            if ($limite !== null) {
                $restante = (int) (($limite - hrtime(true)) / 1_000_000);
                if ($restante <= 0) {
                    throw new NfseConsultaXmlException('LIMITE_DURACAO', 'Tempo limite da recuperação do XML atingido.');
                }
                $timeout = min($timeout, $restante);
            }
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
                CURLOPT_CONNECTTIMEOUT_MS => min($timeout, max(1, (int) config('automacao_fiscal.nfse_sefin_connect_timeout_s', 10)) * 1000),
                CURLOPT_TIMEOUT_MS => $timeout,
            ]);

            $body = curl_exec($ch);
            $errno = curl_errno($ch);
            // O diagnóstico mantém a reconexão anterior. A consulta de XML usa
            // o orçamento único de tentativas, sem reconexões internas adicionais.
            if ($diagnostico && $body === false && in_array($errno, [CURLE_RECV_ERROR, CURLE_GOT_NOTHING], true)) {
                curl_setopt($ch, CURLOPT_FRESH_CONNECT, true);
                $body = curl_exec($ch);
                $errno = curl_errno($ch);
            }
            $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($errno !== 0) {
                if ($diagnostico) {
                    throw new NfseConsultaDiagnosticoException('CURL_SEFIN', $http ?: null, $errno);
                }
                $transitorio = in_array($errno, [CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT,
                    CURLE_OPERATION_TIMEDOUT, CURLE_PARTIAL_FILE, CURLE_SEND_ERROR, CURLE_RECV_ERROR, CURLE_GOT_NOTHING], true);
                throw new NfseConsultaXmlException($transitorio ? 'CURL_TRANSITORIO' : 'CURL_FALHA',
                    'Falha de comunicação com o ambiente nacional (cURL '.$errno.').', $transitorio, $http ?: null, $errno);
            }
            if (! is_string($body) || $body === '') {
                if ($diagnostico) {
                    throw new NfseConsultaDiagnosticoException($http >= 400 ? 'HTTP_SEFIN' : 'RESPOSTA_INVALIDA', $http ?: null);
                }
                // Preservar o status HTTP mesmo quando o servidor não envia corpo.
                if ($http >= 400) return ['http' => $http, 'body' => ''];
                throw new NfseConsultaXmlException('RESPOSTA_VAZIA', 'Ambiente nacional retornou resposta vazia.', true, $http ?: null);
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

}
