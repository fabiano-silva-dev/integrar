<?php

namespace App\Http\Controllers\Nfse;

use App\Models\Nfse\Nota;
use App\Services\Nfse\DanfseVisualizacao;
use App\Services\Nfse\PreparacaoNfse;
use App\Services\Nfse\PortalWebNfseRunner;
use App\Services\Nfse\ValidacaoPortalNfse;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class DanfseVisualizacaoController
{
    public function __invoke(int $empresa, int $nota, PreparacaoNfse $preparo, ValidacaoPortalNfse $acesso, PortalWebNfseRunner $runner, DanfseVisualizacao $gerador): Response
    {
        abort_unless($preparo->podeEmitir() && (int) session('empresa_selecionada_id') === $empresa, 403);
        $prestador = $preparo->empresa($empresa);
        $registro = Nota::daEmpresa($prestador)->where('status', 'emitida')->findOrFail($nota);
        $chave = $registro->portal['chave'] ?? '';
        abort_unless(is_string($chave) && preg_match('/^\d{50}$/D', $chave), 422, 'Nota sem chave de acesso confirmada.');

        try {
            $entrada = $acesso->entradaParaConsulta((int) $prestador->empresa_operadora_id, $empresa, auth()->id(), false);
        } catch (ValidationException) {
            abort(422, 'Configure o acesso ao Portal Nacional para consultar a nota.');
        }
        $resultado = $runner->lerVisualizacao(['access' => $entrada, 'chave' => $chave, 'danfse' => true]);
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
            $pdf = $gerador->gerar($chave, $resultado['secoes'] ?? []);
        } catch (\Throwable) {
            abort(422, 'Não foi possível gerar o PDF com os dados exibidos pelo portal. Consulte a nota no Portal Nacional.');
        }

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$chave.'-DANFSe.pdf"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
