<?php

namespace App\Jobs\EmissorVirtual;

use App\Models\EmissorVirtual\Canal;
use App\Models\EmissorVirtual\Remetente;
use App\Services\EmissorVirtual\ConsultaNotasEmissorVirtual;
use App\Services\EmissorVirtual\MensageiroEmissorVirtual;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** PDF pedido pelo WhatsApp (número da nota ou cliente). Só reenvia o documento de uma nota já emitida. */
class EnviarPdfNotaEmissorVirtualJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 180;

    public function __construct(
        public readonly int $operadoraId,
        public readonly int $canalId,
        public readonly int $remetenteId,
        public readonly int $notaId,
    ) {
        $this->onQueue((string) config('emissor_virtual.fila_mensagens', 'documentos'));
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(ConsultaNotasEmissorVirtual $consulta): void
    {
        $consulta->enviarPdf($this->operadoraId, $this->canalId, $this->remetenteId, $this->notaId);
    }

    public function failed(?\Throwable $exception): void
    {
        $canal = Canal::withoutGlobalScopes()->where('empresa_operadora_id', $this->operadoraId)->find($this->canalId);
        $remetente = Remetente::withoutGlobalScopes()->where('empresa_operadora_id', $this->operadoraId)->find($this->remetenteId);
        if ($canal && $remetente) {
            app(MensageiroEmissorVirtual::class)->texto($canal, (string) $remetente->numero, null, 'Não consegui enviar o PDF agora. Tente de novo mais tarde ou fale com o escritório.');
        }
    }
}
