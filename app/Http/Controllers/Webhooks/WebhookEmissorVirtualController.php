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
        // Token exigido em qualquer ambiente, somente por cabeçalho, e próprio da instância informada no evento.
        if (! $credenciais->tokenWebhookValido(self::instancia($request), $request->header('x-emissor-virtual-token'))) {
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

    public static function instancia(Request $request): ?string
    {
        $instancia = $request->input('instance');

        return is_string($instancia) && $instancia !== '' ? mb_substr($instancia, 0, 120) : null;
    }
}
