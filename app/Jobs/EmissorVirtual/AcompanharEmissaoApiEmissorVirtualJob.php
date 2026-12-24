<?php

namespace App\Jobs\EmissorVirtual;

use App\Services\EmissorVirtual\EmissaoEmissorVirtual;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Acompanha a nota enviada pela API nacional (lote em segundo plano) e avisa o solicitante ao final.
 * Só lê o resultado: nunca transmite nem repete a emissão.
 */
class AcompanharEmissaoApiEmissorVirtualJob implements ShouldQueue
{
    use Queueable;

    /** Cerca de 50 minutos: 10 consultas a cada 15 s e depois a cada minuto. */
    public const MAXIMO_TENTATIVAS = 60;

    public int $tries = 1;

    public function __construct(public readonly int $solicitacaoId, public readonly int $tentativa = 1)
    {
        $this->onQueue((string) config('emissor_virtual.fila_emissao', 'default'));
    }

    public static function intervalo(int $tentativa): int
    {
        return $tentativa <= 10 ? 15 : 60;
    }

    public function handle(EmissaoEmissorVirtual $emissao): void
    {
        try {
            if ($emissao->acompanharApi($this->solicitacaoId)) {
                return;
            }
        } catch (\Throwable $e) {
            Log::warning('Emissor Virtual: falha ao acompanhar a emissão pela API.', ['solicitacao_id' => $this->solicitacaoId, 'tipo' => $e::class]);
        }
        if ($this->tentativa >= self::MAXIMO_TENTATIVAS) {
            $emissao->acompanhamentoEsgotado($this->solicitacaoId);

            return;
        }
        self::dispatch($this->solicitacaoId, $this->tentativa + 1)->delay(now()->addSeconds(self::intervalo($this->tentativa + 1)));
    }
}
