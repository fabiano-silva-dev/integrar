<?php

namespace App\Jobs\AutomacaoFiscal;

use App\Services\Nfse\EnriquecimentoAcervoNfse;
use App\Services\OperadoraContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

class EnriquecerAcervoNfseJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $tries = 30;

    public function __construct(public readonly int $documentoId, public readonly int $operadoraId) {}

    public function middleware(): array
    {
        return [(new WithoutOverlapping('automacao-portal-'.$this->operadoraId))
            ->shared()->releaseAfter(30)->expireAfter(900)];
    }

    public function handle(EnriquecimentoAcervoNfse $service): void
    {
        OperadoraContext::disableScope();
        try {
            $service->processar($this->operadoraId, $this->documentoId);
            $service->tentarDespachar($this->operadoraId);
        } finally {
            OperadoraContext::enableScope();
        }
    }

    public function failed(?Throwable $e): void
    {
        app(EnriquecimentoAcervoNfse::class)->falhar($this->operadoraId, $this->documentoId);
    }
}
