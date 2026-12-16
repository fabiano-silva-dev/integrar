<?php

namespace App\Http\Controllers\Nfse;

use App\Models\Nfse\Nota;
use App\Services\Nfse\DocumentosAutorizadosNfse;
use App\Services\Nfse\PreparacaoNfse;
use Illuminate\Http\Response;
use RuntimeException;

class XmlNotaController
{
    public function __invoke(int $empresa, int $nota, PreparacaoNfse $preparo, DocumentosAutorizadosNfse $documentos): Response
    {
        abort_unless($preparo->podeEmitir() && (int) session('empresa_selecionada_id') === $empresa, 403);
        $prestador = $preparo->empresa($empresa);
        $registro = Nota::daEmpresa($prestador)->where('status', 'emitida')->findOrFail($nota);
        try {
            $xml = $documentos->xml($prestador, $registro, auth()->id());
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }
        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$registro->portal['chave'].'.xml"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
