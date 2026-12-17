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

    public ?string $documento = null;
    public string $nome = '';
    public array $campos = [];

    public function __construct(public int $operadoraId, public int $empresaId, public int $usuarioId, public int $tomadorId, ?string $documento = null, string $nome = '', array $campos = [])
    {
        $this->documento = $documento;
        $this->nome = $nome;
        $this->campos = $campos;
        $this->onConnection('database')->onQueue('automacoes');
    }

    public static function chave(string $batch, int $tomador): string
    {
        return 'nfse:endereco-xml:'.$batch.':'.$tomador;
    }

    public function handle(CompletarEnderecoTomadorNfse $service): void
    {
        if ($this->batch()?->cancelled()) return;
        $informar = function (string $etapa, string $mensagem): void {
            if ($this->batchId) Cache::put(self::chave($this->batchId, $this->tomadorId).':etapa',
                ['id' => $this->tomadorId, 'etapa' => $etapa, 'mensagem' => $mensagem, 'at' => now()->timestamp], now()->addDays(2));
        };
        $informar('iniciando', 'Worker iniciou a busca.');
        $resultado = $this->documento === null
            ? $service->processar($this->operadoraId, $this->empresaId, $this->usuarioId, $this->tomadorId, $informar)
            : $service->processarDocumento($this->operadoraId, $this->empresaId, $this->usuarioId, $this->documento, $this->nome, $this->campos, $informar);
        if ($this->batchId) Cache::put(self::chave($this->batchId, $this->tomadorId), $resultado, now()->addDays(2));
    }

    public function failed(?\Throwable $e): void
    {
        if ($this->batchId) Cache::put(self::chave($this->batchId, $this->tomadorId), 'falha', now()->addDays(2));
    }
}
