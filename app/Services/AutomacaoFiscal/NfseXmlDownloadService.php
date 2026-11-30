<?php

namespace App\Services\AutomacaoFiscal;

use App\Jobs\AutomacaoFiscal\BaixarNfseXmlJob;
use App\Models\CertificadoDigital;
use App\Models\DocumentoFiscal;
use App\Models\EmpresaIntegracao;
use App\Models\Nfse\AcessoEmissao;
use App\Services\Nfse\PortalWebNfseRunner;
use App\Services\Nfse\ValidacaoPortalNfse;
use App\Services\AutomacaoFiscal\Sefaz\NfseSefinNacionalClient;
use App\Services\OperadoraStorage;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Download persistente do XML da NFS-e nacional pelo Emissor Web ou Sefin.
 */
class NfseXmlDownloadService
{
    public const FONTE_PORTAL = 'portal-nacional-nfse';

    public function __construct(
        private readonly NfseSefinNacionalClient $sefin,
        private readonly CertificadoDigitalService $certificados,
    ) {}

    public function chaveNfseValida(DocumentoFiscal|string|null $documentoOuChave): bool
    {
        $chave = $documentoOuChave instanceof DocumentoFiscal
            ? AnaliseFiscalService::normalizarChaveAcesso($documentoOuChave->chave_acesso)
            : AnaliseFiscalService::normalizarChaveAcesso($documentoOuChave);

        return $chave !== null && strlen($chave) === 50;
    }

    public function documentoElegivel(DocumentoFiscal $documento): bool
    {
        if ((string) $documento->tipo_documento !== 'nfse' || ! $this->chaveNfseValida($documento)) {
            return false;
        }

        return $this->acessoEmissao($documento) !== null || $this->resolverCertificadoEmpresa($documento) !== null;
    }

    /**
     * @param  list<int>  $documentoIds
     */
    public function enfileirarPendentes(array $documentoIds, ?int $operadoraId = null): int
    {
        if (config('automacao_fiscal.fake_mode', true)) {
            return 0;
        }

        $ids = array_values(array_unique(array_filter($documentoIds, fn ($id) => (int) $id > 0)));
        if ($ids === []) {
            return 0;
        }

        $enfileirados = 0;
        $docs = DocumentoFiscal::withoutGlobalScope('operadora')
            ->whereIn('id', $ids)
            ->when($operadoraId !== null, fn ($q) => $q->where('empresa_operadora_id', $operadoraId))
            ->where('tipo_documento', 'nfse')
            ->get();

        foreach ($docs as $documento) {
            if ($documento->temXmlPersistido()) {
                continue;
            }
            if (! $this->documentoElegivel($documento)) {
                continue;
            }

            BaixarNfseXmlJob::dispatch(
                (int) $documento->id,
                $operadoraId ?? (int) $documento->empresa_operadora_id,
                usuarioId: auth()->id(),
            );
            $enfileirados++;
        }

        return $enfileirados;
    }

    /**
     * @param  (callable(array<string, mixed>): void)|null  $onEvent
     * @return array{xml: string, nome_arquivo: string, chave: string, certificado_id: int, fonte: string, storage_path?: string}
     */
    public function baixar(
        DocumentoFiscal $documento,
        ?callable $onEvent = null,
        bool $forcar = false,
        ?int $usuarioId = null,
    ): array {
        if ((string) $documento->tipo_documento !== 'nfse') {
            throw new RuntimeException('Download de XML disponível apenas para NFS-e.');
        }

        $chave = AnaliseFiscalService::normalizarChaveAcesso($documento->chave_acesso);
        if ($chave === null || strlen($chave) !== 50) {
            throw new RuntimeException('Chave de acesso da NFS-e inválida (esperado 50 dígitos).');
        }

        if (! $forcar && $documento->temXmlPersistido()) {
            $xml = Storage::get((string) $documento->xml_storage_path);
            if (is_string($xml) && $xml !== '') {
                $this->emitirEvento($onEvent, 'info', 'RUN_FINISHED', 'XML já estava gravado; nova consulta dispensada.', [
                    'fonte' => (string) ($documento->xml_fonte ?: NfseSefinNacionalClient::FONTE),
                ]);

                return [
                    'xml' => $xml,
                    'nome_arquivo' => $chave.'-nfse.xml',
                    'chave' => $chave,
                    'certificado_id' => 0,
                    'fonte' => (string) ($documento->xml_fonte ?: NfseSefinNacionalClient::FONTE),
                    'storage_path' => (string) $documento->xml_storage_path,
                ];
            }
        }

        if (config('automacao_fiscal.fake_mode', true)) {
            throw new RuntimeException('Download real de NFS-e está desligado no modo fake.');
        }

        $acesso = $this->acessoEmissao($documento);
        if ($acesso) {
            $entrada = app(ValidacaoPortalNfse::class)->entradaParaConsulta(
                (int) $documento->empresa_operadora_id, (int) $documento->empresa_id,
                $usuarioId ?? auth()->id(), true
            );
            $resultado = null;
            // Só o certificado próprio explicitamente configurado pode usar a Sefin primeiro.
            if ($entrada['mode'] === 'certificado_proprio') {
                $certificado = CertificadoDigital::withoutGlobalScope('operadora')
                    ->where('empresa_operadora_id', $documento->empresa_operadora_id)
                    ->where('empresa_id', $documento->empresa_id)
                    ->where('ativo', true)->where('tipo', 'A1')
                    ->where('valido_de', '<=', now())->where('valido_ate', '>', now())
                    ->find($acesso->certificado_digital_id);
                if ($certificado && preg_replace('/\D/', '', (string) $certificado->documento_titular) === $entrada['companyDocument']) {
                    try {
                        $resultado = $this->baixarPorChave($chave, $certificado, $onEvent);
                        $this->validarXmlPortal($resultado['xml'], $chave);
                    } catch (RuntimeException) {
                        $resultado = null;
                        $this->emitirEvento($onEvent, 'warn', 'NAVIGATION_STARTED', 'Sefin indisponível para esta nota; tentando pelo Emissor Web.');
                    }
                }
            }
            if ($resultado === null) {
                $resultado = $this->baixarPeloPortal($entrada, $chave, $onEvent);
            }
            unset($entrada);
        } else {
            // Compatibilidade com integrações antigas sem configuração de emissão.
            $certificado = $this->resolverCertificadoEmpresa($documento);
            if (! $certificado) {
                throw new RuntimeException('Configure o acesso em Emissão de NFS-e > Acesso para emissão.');
            }
            $resultado = $this->baixarPorChave($chave, $certificado, $onEvent);
        }
        $path = $this->persistirXml($documento, $resultado['xml'], $resultado['fonte']);
        $resultado['storage_path'] = $path;

        return $resultado;
    }

    /**
     * @param  (callable(array<string, mixed>): void)|null  $onEvent
     * @return array{xml: string, nome_arquivo: string, chave: string, certificado_id: int, fonte: string}
     */
    public function baixarPorChave(
        string $chaveAcesso,
        CertificadoDigital $certificado,
        ?callable $onEvent = null,
    ): array {
        if (config('automacao_fiscal.fake_mode', true)) {
            throw new RuntimeException('Download da NFS-e na Sefin está desligado no modo fake.');
        }

        $chave = $this->sefin->normalizarChave($chaveAcesso);

        $this->emitirEvento($onEvent, 'info', 'NAVIGATION_STARTED', 'Consultando Sefin Nacional por chave…', [
            'fonte' => NfseSefinNacionalClient::FONTE,
            'url' => $this->sefin->montarUrl($chave),
        ]);

        $xml = $this->sefin->baixarXmlPorChave($chave, $certificado);

        $this->emitirEvento($onEvent, 'info', 'RUN_FINISHED', 'XML obtido via Sefin Nacional.', [
            'fonte' => NfseSefinNacionalClient::FONTE,
        ]);

        return [
            'xml' => $xml,
            'nome_arquivo' => $chave.'-nfse.xml',
            'chave' => $chave,
            'certificado_id' => (int) $certificado->id,
            'fonte' => NfseSefinNacionalClient::FONTE,
        ];
    }

    private function acessoEmissao(DocumentoFiscal $documento): ?AcessoEmissao
    {
        return AcessoEmissao::withoutGlobalScope('operadora')
            ->where('empresa_operadora_id', $documento->empresa_operadora_id)
            ->where('empresa_id', $documento->empresa_id)->first();
    }

    private function baixarPeloPortal(#[\SensitiveParameter] array $entrada, string $chave, ?callable $onEvent): array
    {
        $this->emitirEvento($onEvent, 'info', 'NAVIGATION_STARTED', 'Autenticando no Emissor Web com o acesso de emissão.');
        $ret = app(PortalWebNfseRunner::class)->baixarXml(['access' => $entrada, 'chave' => $chave]);
        $representante = str_ends_with($entrada['mode'], '_representante');
        if (($ret['code'] ?? null) !== 'ACCESS_CONFIRMED'
            || ($ret['identityConfirmed'] ?? false) !== true
            || ($ret['representationConfirmed'] ?? null) !== $representante) {
            throw new RuntimeException(match ($ret['code'] ?? '') {
                'REPRESENTATION_NOT_CONFIRMED' => 'Procuração ou representação da empresa não confirmada no Portal Nacional.',
                'IDENTITY_MISMATCH' => 'O Portal Nacional não confirmou a identidade da empresa.',
                'LOGIN_REJECTED' => 'O Portal Nacional recusou a credencial.',
                'MANUAL_REQUIRED' => 'O Portal Nacional exige confirmação manual.',
                default => 'Não foi possível baixar o XML pelo Emissor Web da NFS-e.',
            });
        }
        $this->emitirEvento($onEvent, 'info', 'AUTHENTICATION_CONFIRMED', 'Identidade da empresa confirmada no Emissor Web.');
        if ($representante) {
            $this->emitirEvento($onEvent, 'info', 'ROLE_SELECTION_CONFIRMED', 'Representação da empresa confirmada.');
        }
        $b64 = $ret['xmlBase64'] ?? null;
        $xml = is_string($b64) && strlen($b64) <= 11184812 ? base64_decode($b64, true) : false;
        if (! is_string($xml)) {
            throw new RuntimeException('O Emissor Web não retornou um XML válido.');
        }
        $this->validarXmlPortal($xml, $chave);
        $this->emitirEvento($onEvent, 'info', 'RUN_FINISHED', 'XML obtido pelo Emissor Web da NFS-e.', ['fonte' => self::FONTE_PORTAL]);

        return ['xml' => $xml, 'nome_arquivo' => $chave.'-nfse.xml', 'chave' => $chave,
            'certificado_id' => 0, 'fonte' => self::FONTE_PORTAL];
    }

    private function validarXmlPortal(string $xml, string $chave): void
    {
        if ($xml === '' || strlen($xml) > 8388608 || stripos($xml, '<!DOCTYPE') !== false) {
            throw new RuntimeException('O download retornou XML inválido.');
        }
        $doc = new \DOMDocument;
        if (! @$doc->loadXML($xml, LIBXML_NONET) || $doc->doctype !== null) {
            throw new RuntimeException('O download retornou conteúdo que não é XML de NFS-e.');
        }
        $xp = new \DOMXPath($doc);
        $xp->registerNamespace('n', 'http://www.sped.fazenda.gov.br/nfse');
        $nodes = $xp->query('/n:NFSe/n:infNFSe');
        if (! $nodes || $nodes->length !== 1 || $nodes->item(0)->getAttribute('Id') !== 'NFS'.$chave) {
            throw new RuntimeException('O XML retornado não corresponde à chave de acesso solicitada.');
        }
    }

    public function resolverCertificadoEmpresa(DocumentoFiscal $documento): ?CertificadoDigital
    {
        $integracao = EmpresaIntegracao::withoutGlobalScope('operadora')
            ->where('empresa_id', $documento->empresa_id)
            ->where('empresa_operadora_id', $documento->empresa_operadora_id)
            ->where('ativo', true)
            ->whereHas('portal', static fn ($q) => $q->where('codigo', 'nfse_nacional'))
            ->with('certificadoDigital')
            ->first();

        if (! $integracao) {
            return null;
        }

        return $this->certificados->resolverParaIntegracao($integracao);
    }

    public function persistirXml(DocumentoFiscal $documento, string $xml, string $fonte): string
    {
        $chave = AnaliseFiscalService::normalizarChaveAcesso($documento->chave_acesso) ?? (string) $documento->id;
        $relative = OperadoraStorage::put(
            'automacao-fiscal/nfse/'.$documento->empresa_id,
            $chave.'.xml',
            $xml,
            (int) $documento->empresa_operadora_id
        );

        $documento->forceFill([
            'xml_storage_path' => $relative,
            'xml_baixado_em' => now(),
            'xml_fonte' => $fonte,
            'xml_erro' => null,
        ])->save();

        return $relative;
    }

    public function registrarErro(DocumentoFiscal $documento, string $mensagem): void
    {
        $documento->forceFill([
            'xml_erro' => mb_substr($mensagem, 0, 2000),
        ])->save();
    }

    /**
     * @param  (callable(array<string, mixed>): void)|null  $onEvent
     * @param  array<string, mixed>  $metadata
     */
    private function emitirEvento(?callable $onEvent, string $level, string $eventType, string $message, array $metadata = []): void
    {
        if (! $onEvent) {
            return;
        }

        $onEvent([
            'type' => 'event',
            'level' => $level,
            'eventType' => $eventType,
            'message' => $message,
            'metadata' => $metadata,
        ]);
    }
}
