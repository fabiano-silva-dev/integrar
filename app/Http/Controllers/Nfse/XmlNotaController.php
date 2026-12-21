<?php

namespace App\Http\Controllers\Nfse;

use App\Models\Nfse\Nota;
use App\Services\Nfse\DocumentosAutorizadosNfse;
use App\Services\Nfse\PreparacaoNfse;
use Illuminate\Http\Response;
use RuntimeException;
use Illuminate\Validation\ValidationException;

class XmlNotaController
{
    public function __invoke(int $empresa, int $nota, PreparacaoNfse $preparo, DocumentosAutorizadosNfse $documentos): Response
    {
        abort_unless($preparo->podeEmitir() && (int) session('empresa_selecionada_id') === $empresa, 403);
        $prestador = $preparo->empresaEmissora($empresa);
        $registro = Nota::daEmpresa($prestador)->where('status', 'emitida')->findOrFail($nota);
        try {
            $xml = $documentos->xml($prestador, $registro, auth()->id());
        } catch (RuntimeException | ValidationException $e) {
            $mensagem = $e instanceof ValidationException
                ? 'O acesso configurado não permitiu consultar o XML. Confira o cadastro ou importe o XML original autorizado.'
                : $e->getMessage();
            return response(view('nfse.erro-danfse', ['mensagem' => $mensagem, 'nota' => $registro, 'tipoDocumento' => 'XML'])->render(), 422, [
                'Cache-Control' => 'private, no-store, max-age=0',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }
        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$registro->portal['chave'].'.xml"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
