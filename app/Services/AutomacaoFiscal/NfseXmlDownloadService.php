<?php

namespace App\Services\AutomacaoFiscal;

use App\Jobs\AutomacaoFiscal\BaixarNfseXmlJob;
use App\Models\CertificadoDigital;
use App\Models\DocumentoFiscal;
use App\Models\Empresa;
use App\Models\EmpresaIntegracao;
use App\Models\Nfse\AcessoEmissao;
use App\Models\Nfse\Nota;
use App\Services\AutomacaoFiscal\Sefaz\NfseAdnAcervo;
use App\Services\AutomacaoFiscal\Sefaz\NfseChaveNaoSuportadaException;
use App\Services\AutomacaoFiscal\Sefaz\NfseConsultaXmlException;
use App\Services\Nfse\ValidacaoPortalNfse;
use App\Services\Nfse\NfseXmlAssinatura;
use App\Services\AutomacaoFiscal\Sefaz\NfseSefinNacionalClient;
use App\Services\OperadoraStorage;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Download persistente do XML da NFS-e nacional pelo acervo local, Sefin ou ADN.
 */
class NfseXmlDownloadService
{
    public const FONTE_PORTAL = 'portal-nacional-nfse'; // Histórico dos downloads anteriores.

    public const FONTE_ADN = 'ws-adn-nacional';

    public const FONTE_CENTRAL = 'central-nfse';

    public const FONTE_IMPORTACAO = 'importacao-xml-nfse';

    public function __construct(
        private readonly NfseSefinNacionalClient $sefin,
        private readonly CertificadoDigitalService $certificados,
    ) {}

    public function chaveNfseValida(DocumentoFiscal|string|null $documentoOuChave): bool
    {
        $chave = $documentoOuChave instanceof DocumentoFiscal
            ? AnaliseFiscalService::normalizarChaveNfse($documentoOuChave->chave_acesso)
            : AnaliseFiscalService::normalizarChaveNfse($documentoOuChave);

        return $chave !== null && strlen($chave) === 50;
    }

    public function documentoElegivel(DocumentoFiscal $documento): bool
    {
        if ((string) $documento->tipo_documento !== 'nfse' || ! $this->chaveNfseValida($documento)) {
            return false;
        }

        $acesso = $this->acessoEmissao($documento);

        return $this->caminhoXmlCentral($documento, (string) AnaliseFiscalService::normalizarChaveNfse($documento->chave_acesso)) !== null
            || ($acesso && str_starts_with($acesso->modo, 'certificado_') && $acesso->certificado_digital_id)
            || $this->resolverCertificadoEmpresa($documento) !== null;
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
        bool $priorizarAdn = false,
    ): array {
        if ((string) $documento->tipo_documento !== 'nfse') {
            throw new RuntimeException('Download de XML disponível apenas para NFS-e.');
        }

        $chave = AnaliseFiscalService::normalizarChaveNfse($documento->chave_acesso);
        if ($chave === null || strlen($chave) !== 50) {
            throw new RuntimeException('Chave de acesso da NFS-e inválida (esperado 50 caracteres alfanuméricos).');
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

        $central = $this->caminhoXmlCentral($documento, $chave);
        if ($central !== null) {
            $xml = Storage::disk('local')->get($central);
            $this->validarXml($xml, $chave);
            $resultado = ['xml' => $xml, 'nome_arquivo' => $chave.'-nfse.xml', 'chave' => $chave,
                'certificado_id' => 0, 'fonte' => self::FONTE_CENTRAL];
            $this->emitirEvento($onEvent, 'info', 'RUN_FINISHED', 'XML original recuperado da Central de NFS-e.', ['fonte' => self::FONTE_CENTRAL]);
        } else {
            $empresa = Empresa::withoutGlobalScope('operadora')
                ->where('empresa_operadora_id', $documento->empresa_operadora_id)
                ->where('ativo', true)->findOrFail($documento->empresa_id);
            $cnpj = preg_replace('/\D/', '', (string) $empresa->cnpj);
            [$certificado, $representante] = $this->credencialApi($documento, $usuarioId);

            if (! $certificado) {
                throw new RuntimeException('Download pelo navegador desativado devido ao CAPTCHA. Configure um certificado A1 próprio ou do escritório com procuração para distribuição de NFS-e.');
            }

            $acervo = new NfseAdnAcervo($certificado, $cnpj);
            $xmlAcervo = $acervo->xml($chave);
            if ($xmlAcervo !== null) {
                $resultado = ['xml' => $xmlAcervo, 'nome_arquivo' => $chave.'-nfse.xml', 'chave' => $chave,
                    'certificado_id' => (int) $certificado->id, 'fonte' => self::FONTE_ADN];
                $this->emitirEvento($onEvent, 'info', 'RUN_FINISHED', 'XML recuperado do lote de distribuição já armazenado pelo ADN.', ['fonte' => self::FONTE_ADN]);
            } elseif ($representante) {
                $resultado = $this->baixarPeloAdn($chave, $cnpj, $certificado, $onEvent);
            } elseif ($priorizarAdn) {
                try {
                    $resultado = $this->baixarPeloAdn($chave, $cnpj, $certificado, $onEvent);
                } catch (NfseConsultaXmlException $e) {
                    $this->emitirEvento($onEvent, 'warn', 'NAVIGATION_STARTED', 'XML indisponível no ADN; consultando Sefin por chave.', ['codigo' => $e->codigoTecnico]);
                    // Se a Sefin não suporta a chave, preserve o motivo original do ADN.
                    try {
                        $resultado = $this->baixarPorChave($chave, $certificado, $onEvent);
                    } catch (NfseChaveNaoSuportadaException) {
                        throw $e;
                    }
                }
            } else {
                try {
                    $resultado = $this->baixarPorChave($chave, $certificado, $onEvent);
                } catch (NfseChaveNaoSuportadaException) {
                    $resultado = $this->baixarPeloAdn($chave, $cnpj, $certificado, $onEvent);
                } catch (NfseConsultaXmlException $e) {
                    if (! $e->transitorio && ! in_array($e->codigoTecnico, ['ACESSO_NEGADO', 'XML_NAO_LOCALIZADO'], true)) {
                        throw $e;
                    }
                    $this->emitirEvento($onEvent, 'warn', 'NAVIGATION_STARTED', 'Sefin indisponível para esta nota; consultando distribuição do ADN.');
                    $resultado = $this->baixarPeloAdn($chave, $cnpj, $certificado, $onEvent);
                }
            }
            $this->validarXml($resultado['xml'], $chave);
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
        $this->validarXml($xml, $chave);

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

    public function prepararDistribuicao(Empresa $empresa, ?int $usuarioId = null): bool
    {
        if (config('automacao_fiscal.fake_mode', true)) {
            return false;
        }
        $documento = new DocumentoFiscal(['empresa_operadora_id' => $empresa->empresa_operadora_id,
            'empresa_id' => $empresa->id, 'tipo_documento' => 'nfse']);
        [$certificado] = $this->credencialApi($documento, $usuarioId);
        if (! $certificado) {
            return false;
        }
        $this->sefin->sincronizarAdn(preg_replace('/\D/', '', (string) $empresa->cnpj), $certificado);

        return true;
    }

    private function credencialApi(DocumentoFiscal $documento, ?int $usuarioId): array
    {
        $acesso = $this->acessoEmissao($documento);

        if ($acesso && str_starts_with($acesso->modo, 'certificado_')) {
            // Revalida usuário, vigência, titular, escopo e fingerprint sem abrir o navegador.
            $entrada = app(ValidacaoPortalNfse::class)->entradaParaConsulta(
                (int) $documento->empresa_operadora_id, (int) $documento->empresa_id,
                $usuarioId ?? auth()->id(), true
            );
            $representante = str_ends_with($entrada['mode'], '_representante');
            unset($entrada);
            $query = CertificadoDigital::withoutGlobalScope('operadora')
                ->where('empresa_operadora_id', $documento->empresa_operadora_id)
                ->where('ativo', true)->where('tipo', 'A1')
                ->where('valido_de', '<=', now())->where('valido_ate', '>', now());
            $representante ? $query->whereNull('empresa_id') : $query->where('empresa_id', $documento->empresa_id);
            $certificado = $query->find($acesso->certificado_digital_id);
        } else {
            // Senha do portal não autentica nas APIs; aproveita um A1 já vinculado à integração.
            $certificado = $this->resolverCertificadoEmpresa($documento);
            $representante = $certificado && $certificado->empresa_id === null;
        }

        return [$certificado, $representante];
    }

    private function acessoEmissao(DocumentoFiscal $documento): ?AcessoEmissao
    {
        return AcessoEmissao::withoutGlobalScope('operadora')
            ->where('empresa_operadora_id', $documento->empresa_operadora_id)
            ->where('empresa_id', $documento->empresa_id)->first();
    }

    private function caminhoXmlCentral(DocumentoFiscal $documento, string $chave): ?string
    {
        // O acervo da Central só pode ser reaproveitado para a mesma empresa e escritório.
        $nota = Nota::withoutGlobalScope('operadora')
            ->where('empresa_operadora_id', $documento->empresa_operadora_id)
            ->where('empresa_id', $documento->empresa_id)
            ->where('status', 'emitida')
            ->where('portal->chave', $chave)->first();
        if (! $nota || ($nota->portal['chave'] ?? null) !== $chave) {
            return null;
        }

        $path = "nfse-autorizadas/{$documento->empresa_operadora_id}/{$documento->empresa_id}/{$nota->id}/{$chave}.xml";

        return Storage::disk('local')->exists($path) ? $path : null;
    }

    private function baixarPeloAdn(string $chave, string $cnpj, CertificadoDigital $certificado, ?callable $onEvent): array
    {
        $this->emitirEvento($onEvent, 'info', 'NAVIGATION_STARTED', 'Consultando distribuição de documentos do ADN Nacional…', ['fonte' => self::FONTE_ADN]);
        $xml = $this->sefin->baixarXmlNoAdn($chave, $cnpj, $certificado);
        $this->validarXml($xml, $chave);
        $this->emitirEvento($onEvent, 'info', 'RUN_FINISHED', 'XML obtido via ADN Nacional.', ['fonte' => self::FONTE_ADN]);

        return ['xml' => $xml, 'nome_arquivo' => $chave.'-nfse.xml', 'chave' => $chave,
            'certificado_id' => (int) $certificado->id, 'fonte' => self::FONTE_ADN];
    }

    private function validarXml(string $xml, string $chave): \DOMXPath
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

        return $xp;
    }

    public function importarXml(DocumentoFiscal $documento, string $xml): string
    {
        if ($documento->tipo_documento !== 'nfse' || ! $this->chaveNfseValida($documento)) {
            throw new RuntimeException('Selecione uma NFS-e com chave de acesso válida.');
        }
        if ($documento->temXmlPersistido()) {
            throw new RuntimeException('Já existe um XML armazenado para esta nota.');
        }

        $empresa = Empresa::withoutGlobalScope('operadora')
            ->where('empresa_operadora_id', $documento->empresa_operadora_id)
            ->where('ativo', true)->findOrFail($documento->empresa_id);
        $cnpj = preg_replace('/\D/', '', (string) $empresa->cnpj);
        $chave = AnaliseFiscalService::normalizarChaveNfse($documento->chave_acesso);
        $xp = $this->validarXml($xml, $chave);
        $base = '/n:NFSe/n:infNFSe';
        $dps = $base.'/n:DPS/n:infDPS';
        if ($xp->evaluate('string('.$dps.'/n:tpAmb)') !== '1' || $xp->evaluate('string('.$base.'/n:cStat)') !== '100') {
            throw new RuntimeException('Importe o XML autorizado em ambiente de produção.');
        }
        $identidades = $xp->query($base.'/n:emit/n:CNPJ | '.$dps.'/n:prest/n:CNPJ | '.$dps.'/n:toma/n:CNPJ | '.$dps.'/n:interm/n:CNPJ');
        $participante = false;
        foreach ($identidades as $identidade) {
            if (trim($identidade->textContent) === $cnpj && strlen($cnpj) === 14) {
                $participante = true;
                break;
            }
        }
        if (! $participante) {
            throw new RuntimeException('O XML não identifica a empresa como participante da NFS-e.');
        }
        $competencia = $xp->evaluate('string('.$dps.'/n:dCompet)');
        $valor = $xp->evaluate('string('.$dps.'/n:valores/n:vServPrest/n:vServ)');
        if (($documento->competencia && substr($competencia, 0, 7) !== (string) $documento->competencia)
            || ($documento->valor_total !== null && (! is_numeric($valor) || number_format((float) $valor, 2, '.', '') !== (string) $documento->valor_total))) {
            throw new RuntimeException('A competência ou o valor do XML não corresponde à nota listada.');
        }
        app(NfseXmlAssinatura::class)->validar($xp, $chave);

        return $this->persistirXml($documento, $xml, self::FONTE_IMPORTACAO);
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

        $certificado = $this->certificados->resolverParaIntegracao($integracao);
        if ($certificado && ((int) $certificado->empresa_operadora_id !== (int) $documento->empresa_operadora_id
            || ($certificado->empresa_id !== null && (int) $certificado->empresa_id !== (int) $documento->empresa_id))) {
            return null;
        }

        return $certificado;
    }

    public function persistirXml(DocumentoFiscal $documento, string $xml, string $fonte): string
    {
        $chave = AnaliseFiscalService::normalizarChaveNfse($documento->chave_acesso) ?? (string) $documento->id;
        $relative = OperadoraStorage::put(
            'automacao-fiscal/nfse/'.$documento->empresa_id,
            $chave.'.xml',
            $xml,
            (int) $documento->empresa_operadora_id
        );

        if (! Storage::exists($relative) || Storage::get($relative) !== $xml) {
            throw new RuntimeException('Não foi possível armazenar o XML da NFS-e.');
        }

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
