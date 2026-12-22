<?php

namespace App\Jobs\EmissorVirtual;

use App\Services\EmissorVirtual\EntregaEmissorVirtual;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class EntregarNotaEmissorVirtualJob implements ShouldQueue
{
    use Queueable;

    // A nota já está emitida; repetir só reenvia o documento. O XML autorizado pode demorar a ficar disponível.
    public int $tries = 4;

    public int $timeout = 180;

    public function __construct(public readonly int $solicitacaoId, public readonly bool $reenvio = false)
    {
        $this->onQueue((string) config('emissor_virtual.fila_mensagens', 'documentos'));
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function handle(EntregaEmissorVirtual $entrega): void
    {
        $entrega->entregar($this->solicitacaoId, $this->reenvio);
    }

    public function failed(?\Throwable $exception): void
    {
        $s = \App\Models\EmissorVirtual\Solicitacao::withoutGlobalScopes()->find($this->solicitacaoId);
        if ($s) {
            $s->forceFill(['entrega' => array_merge((array) ($s->entrega ?? []), ['situacao' => 'falha', 'atualizada_em' => now()->toDateTimeString()])])->save();
            app(\App\Services\EmissorVirtual\MensageiroEmissorVirtual::class)->avisar($s, 'A nota foi emitida, mas não consegui enviar o PDF agora. O escritório vai encaminhar.');
        }
    }
}
