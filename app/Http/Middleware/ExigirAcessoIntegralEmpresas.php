<?php

namespace App\Http\Middleware;

use App\Services\AcessoEmpresas;
use Closure;
use Illuminate\Http\Request;

class ExigirAcessoIntegralEmpresas
{
    public function handle(Request $request, Closure $next)
    {
        AcessoEmpresas::autorizarIntegral();

        return $next($request);
    }
}
