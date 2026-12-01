<?php

namespace App\Jobs\Nfse;

use App\Services\Nfse\ExportacaoNotasNfse;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class GerarArquivoExportacaoJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 850;
    public bool $failOnTimeout = true;

    public function __construct(public int $operadoraId, public int $exportacaoId)
    {
        $this->onConnection('database')->onQueue('default');
    }

    public function handle(ExportacaoNotasNfse $service): void
    {
        $service->finalizar($this->operadoraId, $this->exportacaoId);
    }

    public function failed(?\Throwable $e): void
    {
        app(ExportacaoNotasNfse::class)->falhar($this->operadoraId, $this->exportacaoId);
    }
}
