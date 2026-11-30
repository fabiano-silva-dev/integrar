<?php

namespace App\Jobs\Nfse;

use App\Services\Nfse\EmissaoLoteNfse;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class EmitirNotaLoteJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 340;
    public bool $failOnTimeout = true;

    public function __construct(public int $operadoraId, public int $empresaId, public int $loteId, public int $notaId, public string $token)
    {
        $this->timeout = max(340, min(900, (int) config('queue.connections.database.retry_after', 960) - 60));
        $this->onConnection('database')->onQueue('default');
    }

    public function handle(EmissaoLoteNfse $service): void
    {
        $service->processar($this->operadoraId, $this->empresaId, $this->loteId, $this->notaId, $this->token, $this->timeout);
    }

    public function failed(?\Throwable $exception): void
    {
        app(EmissaoLoteNfse::class)->interromper($this->operadoraId, $this->empresaId, $this->loteId, $this->notaId, $this->token);
    }
}
