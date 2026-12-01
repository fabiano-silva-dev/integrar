<?php

namespace App\Services\Nfse;

use App\Models\Empresa;
use App\Models\Nfse\Nota;
use Illuminate\Validation\ValidationException;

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
        abort_unless(is_string($chave) && preg_match('/^\d{50}$/D', $chave), 422, 'Nota sem chave de acesso confirmada.');

        try {
            $entrada = $this->acesso->entradaParaConsulta((int) $prestador->empresa_operadora_id, (int) $prestador->id, $usuarioId, false);
        } catch (ValidationException) {
            abort(422, 'Configure o acesso ao Portal Nacional para consultar a nota.');
        }
        $resultado = $this->runner->lerVisualizacao(['access' => $entrada, 'chave' => $chave, 'danfse' => true]);
        $representante = str_ends_with($entrada['mode'], '_representante');
        unset($entrada);
        if (($resultado['code'] ?? null) === 'MANUAL_REQUIRED') {
            abort(422, 'A consulta autenticada exige confirmação manual. Nenhum PDF foi gerado.');
        }
        abort_unless(($resultado['code'] ?? null) === 'ACCESS_CONFIRMED'
            && ($resultado['identityConfirmed'] ?? false) === true
            && ($resultado['representationConfirmed'] ?? null) === $representante
            && ($resultado['chave'] ?? null) === $chave
            && ($resultado['emitenteDocumento'] ?? null) === preg_replace('/\D/', '', (string) $prestador->cnpj),
            422, 'Não foi possível confirmar os dados da NFS-e na página do Portal Nacional.');

        try {
            $pdf = $this->gerador->gerar($chave, $resultado['secoes'] ?? []);
        } catch (\Throwable) {
            abort(422, 'Não foi possível gerar o PDF com os dados exibidos pelo portal. Consulte a nota no Portal Nacional.');
        }

        return $pdf;
    }
}
