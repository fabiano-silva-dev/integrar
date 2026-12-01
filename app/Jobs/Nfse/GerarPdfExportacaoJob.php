<?php

namespace App\Jobs\Nfse;

use App\Services\Nfse\ExportacaoNotasNfse;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class GerarPdfExportacaoJob implements ShouldQueue
{
    use Batchable, Queueable;

    public int $tries = 1;
    public int $timeout = 190;
    public bool $failOnTimeout = true;

    public function __construct(public int $operadoraId, public int $exportacaoId, public int $notaId)
    {
        $this->onConnection('database')->onQueue('default');
    }

    public function handle(ExportacaoNotasNfse $service): void
    {
        if ($this->batch()?->cancelled()) return;
        // A falha individual não interrompe as demais notas do batch.
        $service->gerarPdf($this->operadoraId, $this->exportacaoId, $this->notaId);
    }
}
