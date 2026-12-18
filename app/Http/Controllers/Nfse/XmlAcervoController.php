<?php

namespace App\Http\Controllers\Nfse;

use App\Services\Nfse\AcervoHistoricoNfse;
use App\Services\Nfse\XmlAcervoNfse;
use Illuminate\Http\Response;

class XmlAcervoController
{
    public function __invoke(int $empresa, int $documento, AcervoHistoricoNfse $acervo, XmlAcervoNfse $verificador): Response
    {
        $prestador = $acervo->empresaSelecionada($empresa);
        $nota = $acervo->notas($prestador)->findOrFail($documento);
        abort_unless($nota->nfse_xml_validacao === XmlAcervoNfse::CONFIRMADO, 422, 'XML ainda não conferido.');
        $xml = $verificador->ler($prestador, $nota);
        abort_unless($xml !== null && $verificador->verificar($prestador, $nota, $xml) === XmlAcervoNfse::CONFIRMADO, 422, 'XML indisponível ou divergente.');

        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.preg_replace('/[^A-Za-z0-9]/', '', $nota->chave_acesso).'.xml"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
