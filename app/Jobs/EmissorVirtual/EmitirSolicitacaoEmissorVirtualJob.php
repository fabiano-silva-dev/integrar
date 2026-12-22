<?php

namespace App\Jobs\EmissorVirtual;

use App\Services\EmissorVirtual\EmissaoEmissorVirtual;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class EmitirSolicitacaoEmissorVirtualJob implements ShouldQueue
{
    use Queueable;

    // Nunca repetir automaticamente: uma nova tentativa poderia duplicar a nota no portal.
    public int $tries = 1;

    public int $timeout = 340;

    public bool $failOnTimeout = true;

    public function __construct(public readonly int $solicitacaoId)
    {
        $this->timeout = max(340, min(900, (int) config('queue.connections.database.retry_after', 960) - 60));
        $this->onQueue((string) config('emissor_virtual.fila_emissao', 'default'));
    }

    public function handle(EmissaoEmissorVirtual $emissao): void
    {
        $emissao->executar($this->solicitacaoId);
    }

    public function failed(?\Throwable $exception): void
    {
        app(EmissaoEmissorVirtual::class)->interrompida($this->solicitacaoId);
    }
}
