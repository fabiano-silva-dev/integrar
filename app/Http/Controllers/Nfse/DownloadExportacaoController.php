<?php

namespace App\Http\Controllers\Nfse;

use App\Models\Nfse\Exportacao;
use App\Services\Nfse\ExportacaoNotasNfse;
use App\Services\OperadoraContext;
use Illuminate\Support\Facades\Storage;

class DownloadExportacaoController
{
    public function __invoke(int $exportacao, ExportacaoNotasNfse $service)
    {
        abort_unless(auth()->user()?->podeAcessarSistema(), 403);
        $e = Exportacao::query()->where('empresa_operadora_id', OperadoraContext::requireId())
            ->whereIn('empresa_id', \App\Models\Empresa::query()->emissorasNfse()->select('empresas.id'))
            ->where('usuario_id', auth()->id())->where('expira_em', '>', now())
            ->whereIn('status', ['concluido', 'parcial'])->findOrFail($exportacao);
        $service->empresaAutorizada($e);
        abort_unless(Storage::exists($e->arquivo()), 404);
        $e->update(['lida_em' => now()]);

        return Storage::download($e->arquivo(), 'nfse-'.$e->empresa_id.'-'.$e->id.($e->formato === 'xls' ? '.xls' : '.zip'), [
            'Content-Type' => $e->formato === 'xls' ? 'application/vnd.ms-excel' : 'application/zip',
            'Cache-Control' => 'private, no-store, max-age=0', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
