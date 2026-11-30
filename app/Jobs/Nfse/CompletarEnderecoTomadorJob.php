<?php

namespace App\Jobs\Nfse;

use App\Services\Nfse\CompletarEnderecoTomadorNfse;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class CompletarEnderecoTomadorJob implements ShouldQueue
{
    use Batchable, Queueable;

    public int $tries = 1;
    public int $timeout = 850;
    public bool $failOnTimeout = true;

    public function __construct(public int $operadoraId, public int $empresaId, public int $usuarioId, public int $tomadorId)
    {
        $this->onConnection('database')->onQueue('automacoes');
    }

    public static function chave(string $batch, int $tomador): string
    {
        return 'nfse:endereco-xml:'.$batch.':'.$tomador;
    }

    public function handle(CompletarEnderecoTomadorNfse $service): void
    {
        if ($this->batch()?->cancelled()) return;
        $resultado = $service->processar($this->operadoraId, $this->empresaId, $this->usuarioId, $this->tomadorId);
        if ($this->batchId) Cache::put(self::chave($this->batchId, $this->tomadorId), $resultado, now()->addDays(2));
    }

    public function failed(?\Throwable $e): void
    {
        if ($this->batchId) Cache::put(self::chave($this->batchId, $this->tomadorId), 'falha', now()->addDays(2));
    }
}
