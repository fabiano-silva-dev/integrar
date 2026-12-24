<?php

namespace App\Services\Nfse;

use App\Models\Empresa;
use App\Models\Nfse\Nota;
use App\Services\AutomacaoFiscal\DanfseNacionalLocal;
use App\Services\AutomacaoFiscal\NfseDanfseGenerator;
use App\Services\AutomacaoFiscal\Sefaz\NfseConsultaXmlException;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class DanfseNotaNfse
{
    public function __construct(
        private DocumentosAutorizadosNfse $documentos,
        private NfseDanfseGenerator $gerador
    ) {}

    public function gerar(Empresa $prestador, Nota $nota, int $usuarioId): string
    {
        abort_unless((int) $nota->empresa_id === (int) $prestador->id
            && (int) $nota->empresa_operadora_id === (int) $prestador->empresa_operadora_id
            && $nota->status === 'emitida', 422);
        $chave = $nota->portal['chave'] ?? '';
        abort_unless(is_string($chave) && preg_match('/^[A-Za-z0-9]{50}$/D', $chave), 422, 'Nota sem chave de acesso confirmada.');

        // Tanto o download individual quanto o lote exigem o XML autorizado.
        // A visualização HTML do portal não contém todos os dados fiscais.
        try {
            $xml = $this->documentos->xml($prestador, $nota, $usuarioId);
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (\App\Services\AutomacaoFiscal\Sefaz\NfseChaveNaoSuportadaException $e) {
            abort(422, $e->getMessage());
        } catch (ValidationException | RuntimeException $e) {
            Log::warning('nfse.danfse.xml_indisponivel', ['nota_id' => $nota->id,
                'empresa_id' => $prestador->id, 'tipo' => get_class($e),
                'chave_sha256' => hash('sha256', strtoupper($chave)),
                'codigo' => $e instanceof NfseConsultaXmlException ? $e->codigoTecnico
                    : ($e instanceof ValidationException ? 'CONFIGURACAO_INVALIDA' : 'FALHA_NAO_CLASSIFICADA'),
                'http' => $e instanceof NfseConsultaXmlException ? $e->http : null,
                'curl' => $e instanceof NfseConsultaXmlException ? $e->curl : null,
            ]);
            if ($e instanceof NfseConsultaXmlException && ($e->transitorio || $e->codigoTecnico === 'LIMITE_DURACAO')) {
                abort(422, 'O XML autorizado continua temporariamente indisponível após as consultas automáticas. Nenhum DANFSe foi gerado. Tente novamente mais tarde.');
            }
            abort(422, 'XML autorizado indisponível ou inválido. Confira o certificado e a procuração ou importe o XML original da nota. Nenhum DANFSe foi gerado.');
        }

        try {
            $cancelada = ($nota->portal['cancelamento']['estado'] ?? null) === 'cancelada';

            return $this->gerador->gerarPdf($xml, $cancelada ? DanfseNacionalLocal::CANCELADA : null);
        } catch (\Throwable $e) {
            Log::error('nfse.danfse.renderizacao_falhou', ['nota_id' => $nota->id,
                'empresa_id' => $prestador->id, 'tipo' => get_class($e)]);
            abort(422, 'Não foi possível renderizar o DANFSe a partir do XML autorizado. Confira a versão do leiaute e o log nfse.danfse.renderizacao_falhou.');
        }
    }
}
