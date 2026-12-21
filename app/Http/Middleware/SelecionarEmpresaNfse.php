<?php

namespace App\Http\Middleware;

use App\Models\Empresa;
use App\Services\OperadoraContext;
use Closure;
use Illuminate\Http\Request;

class SelecionarEmpresaNfse
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->isMethod('GET') && $request->routeIs('nfse.central', 'nfse.acessos', 'nfse.perfis-tributarios', 'nfse.preparacao', 'nfse.simulacoes', 'nfse.homologacao', 'nfse.fila-homologacao')) {
            $tenant = OperadoraContext::id();
            if (! $tenant || ! Empresa::query()->where('empresa_operadora_id', $tenant)->emissorasNfse()->whereKey(session('empresa_selecionada_id'))->exists()) {
                return new \Illuminate\Http\RedirectResponse(route('nfse.inicio'));
            }
        }

        return $next($request);
    }
}
