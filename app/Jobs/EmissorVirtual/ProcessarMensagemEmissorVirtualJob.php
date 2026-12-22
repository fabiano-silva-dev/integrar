<?php

namespace App\Jobs\EmissorVirtual;

use App\Services\EmissorVirtual\ConversaEmissorVirtual;
use App\Services\OperadoraContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessarMensagemEmissorVirtualJob implements ShouldQueue
{
    use Queueable;

    // Uma nova tentativa poderia repetir respostas ao cliente; falhas ficam registradas na mensagem.
    public int $tries = 1;

    public int $timeout = 240;

    public function __construct(public readonly int $mensagemId)
    {
        $this->onQueue((string) config('emissor_virtual.fila_mensagens', 'documentos'));
    }

    public function handle(ConversaEmissorVirtual $conversa): void
    {
        // Rotina sem sessão: o escritório é resolvido explicitamente em cada consulta.
        OperadoraContext::disableScope();
        try {
            $conversa->processar($this->mensagemId);
        } catch (\Throwable $e) {
            \App\Models\EmissorVirtual\Mensagem::withoutGlobalScopes()->whereKey($this->mensagemId)->where('status', 'recebida')
                ->update(['status' => 'falha', 'erro' => mb_substr($e::class, 0, 500), 'processada_em' => now()]);
            throw $e;
        } finally {
            OperadoraContext::enableScope();
        }
    }
}
