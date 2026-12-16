<?php

namespace App\Services\Nfse;

use App\Models\Empresa;
use App\Models\Nfse\Nota;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Log;

class DanfseNotaNfse
{
    public function __construct(
        private ValidacaoPortalNfse $acesso,
        private PortalWebNfseRunner $runner,
        private DanfseVisualizacao $gerador
    ) {}

    public function gerar(Empresa $prestador, Nota $nota, int $usuarioId): string
    {
        abort_unless((int) $nota->empresa_id === (int) $prestador->id
            && (int) $nota->empresa_operadora_id === (int) $prestador->empresa_operadora_id
            && $nota->status === 'emitida', 422);
        $chave = $nota->portal['chave'] ?? '';
        abort_unless(is_string($chave) && preg_match('/^[A-Za-z0-9]{50}$/D', $chave), 422, 'Nota sem chave de acesso confirmada.');

        $documentos = app(DocumentosAutorizadosNfse::class);
        if ($documentos->possui($prestador, $nota)) {
            return app(\App\Services\AutomacaoFiscal\NfseDanfseGenerator::class)->gerarPdf($documentos->xml($prestador, $nota, $usuarioId));
        }

        try {
            $entrada = $this->acesso->entradaParaConsulta((int) $prestador->empresa_operadora_id, (int) $prestador->id, $usuarioId, false);
        } catch (ValidationException) {
            abort(422, 'Configure o acesso ao Portal Nacional para consultar a nota.');
        }
        $resultado = $this->runner->lerVisualizacao(['access' => $entrada, 'chave' => $chave, 'danfse' => true]);
        $representante = str_ends_with($entrada['mode'], '_representante');
        unset($entrada);
        $codigo = $resultado['code'] ?? 'UNAVAILABLE';
        if (! in_array($codigo, PortalWebNfseRunner::CODIGOS, true)) {
            $codigo = 'UNAVAILABLE';
        }
        if ($codigo !== 'ACCESS_CONFIRMED') {
            Log::warning('nfse.danfse.consulta_falhou', ['nota_id' => $nota->id, 'empresa_id' => $prestador->id, 'codigo' => $codigo]);
            abort(422, match ($codigo) {
                'MANUAL_REQUIRED' => 'A consulta autenticada exige confirmação manual. Nenhum PDF foi gerado.',
                'LOGIN_REJECTED' => 'O Portal Nacional recusou o acesso configurado.',
                'IDENTITY_MISMATCH' => 'Não foi possível confirmar a identidade do prestador no portal.',
                'REPRESENTATION_NOT_CONFIRMED' => 'O portal não confirmou a representação da empresa.',
                'LAYOUT_CHANGED' => 'Não foi possível reconhecer a página de visualização da nota no Portal Nacional.',
                'INVALID_INPUT' => 'O serviço de consulta recusou os parâmetros da nota. Verifique a atualização do runner.',
                default => 'O serviço de consulta ao Portal Nacional está indisponível. Verifique a instalação do runner e tente novamente.',
            });
        }
        abort_unless(($resultado['code'] ?? null) === 'ACCESS_CONFIRMED'
            && ($resultado['identityConfirmed'] ?? false) === true
            && ($resultado['representationConfirmed'] ?? null) === $representante
            && ($resultado['chave'] ?? null) === $chave
            && ($resultado['emitenteDocumento'] ?? null) === preg_replace('/\D/', '', (string) $prestador->cnpj),
            422, 'Não foi possível confirmar os dados da NFS-e na página do Portal Nacional.');

        try {
            $pdf = $this->gerador->gerar($chave, $resultado['secoes'] ?? []);
        } catch (DadosDanfseIncompletos $e) {
            Log::warning('nfse.danfse.campos_ausentes', ['nota_id' => $nota->id, 'empresa_id' => $prestador->id, 'motivo' => $e->getMessage()]);
            abort(422, $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('nfse.danfse.renderizacao_falhou', ['nota_id' => $nota->id, 'empresa_id' => $prestador->id, 'tipo' => get_class($e)]);
            abort(422, 'Falha técnica na renderização do PDF. Verifique o log nfse.danfse.renderizacao_falhou.');
        }

        return $pdf;
    }
}
