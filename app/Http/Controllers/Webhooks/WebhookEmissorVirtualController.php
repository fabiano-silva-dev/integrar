<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Services\EmissorVirtual\AutorizacaoEmissorVirtual;
use App\Services\EmissorVirtual\ReceptorEmissorVirtual;
use App\Services\OperadoraContext;
use App\Services\Plataforma\CredenciaisPlataforma;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WebhookEmissorVirtualController extends Controller
{
    public function __invoke(Request $request, ReceptorEmissorVirtual $receptor, CredenciaisPlataforma $credenciais): JsonResponse
    {
        abort_unless(AutorizacaoEmissorVirtual::moduloHabilitado(), 404);
        // Segredo exigido em qualquer ambiente e somente por cabeçalho; fica nas configurações da plataforma.
        if (! $credenciais->segredoWebhookValido($request->header('x-emissor-virtual-token'))) {
            return response()->json(['mensagem' => 'Não autorizado.'], 401);
        }
        OperadoraContext::disableScope();
        try {
            $aceitas = $receptor->receber($request->all());
        } finally {
            OperadoraContext::enableScope();
        }

        return response()->json(['recebido' => true, 'aceitas' => $aceitas]);
    }
}
