<?php

namespace App\Http\Controllers\Nfse;

use App\Models\Nfse\Nota;
use App\Services\Nfse\DanfseNotaNfse;
use App\Services\Nfse\PreparacaoNfse;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class DanfseVisualizacaoController
{
    public function __invoke(int $empresa, int $nota, PreparacaoNfse $preparo, DanfseNotaNfse $gerador): Response
    {
        abort_unless($preparo->podeEmitir() && (int) session('empresa_selecionada_id') === $empresa, 403);
        $prestador = $preparo->empresaEmissora($empresa);
        $registro = Nota::daEmpresa($prestador)->where('status', 'emitida')->findOrFail($nota);
        try {
            $pdf = $gerador->gerar($prestador, $registro, auth()->id());
        } catch (HttpExceptionInterface $e) {
            if ($e->getStatusCode() !== 422) {
                throw $e;
            }
            return response(view('nfse.erro-danfse', ['mensagem' => $e->getMessage() ?: 'Não foi possível gerar o DANFSe.', 'nota' => $registro])->render(), 422, [
                'Cache-Control' => 'private, no-store, max-age=0',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }
        $chave = $registro->portal['chave'];
        $disposicao = request()->boolean('download') ? 'attachment' : 'inline';

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposicao.'; filename="'.$chave.'-DANFSe.pdf"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
