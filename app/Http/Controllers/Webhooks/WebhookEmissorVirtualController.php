<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Services\EmissorVirtual\AutorizacaoEmissorVirtual;
use App\Services\EmissorVirtual\ReceptorEmissorVirtual;
use App\Services\OperadoraContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WebhookEmissorVirtualController extends Controller
{
    public function __invoke(Request $request, ReceptorEmissorVirtual $receptor): JsonResponse
    {
        abort_unless(AutorizacaoEmissorVirtual::moduloHabilitado(), 404);
        $esperado = (string) config('emissor_virtual.webhook_secret', '');
        $recebido = $request->header('x-emissor-virtual-token');
        // Segredo exigido em qualquer ambiente e somente por cabeçalho.
        if ($esperado === '' || ! is_string($recebido) || ! hash_equals($esperado, $recebido)) {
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
