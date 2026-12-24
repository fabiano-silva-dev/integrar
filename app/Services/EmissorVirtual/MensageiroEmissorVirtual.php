<?php

namespace App\Services\EmissorVirtual;

use App\Models\EmissorVirtual\Canal;
use App\Models\EmissorVirtual\Mensagem;
use App\Models\EmissorVirtual\Solicitacao;
use Illuminate\Support\Str;

/** Envia respostas pelo número do escritório e registra cada saída, inclusive as que falharam. */
class MensageiroEmissorVirtual
{
    public function __construct(private readonly TransporteWhatsapp $transporte) {}

    public function texto(Canal $canal, string $numero, ?Solicitacao $solicitacao, string $texto): bool
    {
        return $this->textoRegistrado($canal, $numero, $solicitacao, $texto)->status === 'enviada';
    }

    /** Devolve o registro da saída: a ordem dos ids mostra o que o solicitante já tinha recebido. */
    public function textoRegistrado(Canal $canal, string $numero, ?Solicitacao $solicitacao, string $texto): Mensagem
    {
        return $this->registrar($canal, $numero, $solicitacao, 'texto', $texto, null,
            fn () => $this->transporte->enviarTexto($canal, $numero, $texto));
    }

    public function documento(Canal $canal, string $numero, ?Solicitacao $solicitacao, string $binario, string $nomeArquivo, string $legenda, ?int $empresaId = null): bool
    {
        return $this->registrar($canal, $numero, $solicitacao, 'pdf', $legenda, ['arquivo' => $nomeArquivo, 'bytes' => strlen($binario)],
            fn () => $this->transporte->enviarDocumento($canal, $numero, base64_encode($binario), $nomeArquivo, $legenda), $empresaId)->status === 'enviada';
    }

    /** Aviso relativo a uma solicitação já encerrada na conversa (emissão, entrega). */
    public function avisar(Solicitacao $solicitacao, string $texto): bool
    {
        $canal = $this->canal($solicitacao);

        return $canal !== null && $this->texto($canal, (string) $solicitacao->remetente_numero, $solicitacao, $texto);
    }

    public function canal(Solicitacao $solicitacao): ?Canal
    {
        if ($solicitacao->simulacao || ! $solicitacao->canal_id) {
            return null;
        }

        return Canal::withoutGlobalScopes()->where('empresa_operadora_id', $solicitacao->empresa_operadora_id)->find($solicitacao->canal_id);
    }

    private function registrar(Canal $canal, string $numero, ?Solicitacao $solicitacao, string $tipo, string $texto, ?array $midia, callable $enviar, ?int $empresaId = null): Mensagem
    {
        $status = 'enviada';
        $provedorId = null;
        $erro = null;
        try {
            $provedorId = $enviar();
        } catch (\Throwable $e) {
            // A mensagem do provedor pode conter dados do destinatário: guarda-se só o tipo da falha.
            $status = 'falha';
            $erro = mb_substr($e::class, 0, 500);
        }
        return Mensagem::withoutGlobalScopes()->create([
            'empresa_operadora_id' => $canal->empresa_operadora_id, 'canal_id' => $canal->id, 'empresa_id' => $solicitacao?->empresa_id ?? $empresaId,
            'solicitacao_id' => $solicitacao?->id, 'direcao' => 'saida', 'provedor_id' => $provedorId ?: 'saida-'.Str::uuid(),
            'remetente_numero' => $numero, 'tipo' => $tipo, 'status' => $status, 'texto' => mb_substr($texto, 0, 4000),
            'midia' => $midia, 'erro' => $erro, 'processada_em' => now(),
        ]);
    }
}
