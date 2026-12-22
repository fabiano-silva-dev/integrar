<?php

namespace App\Services\EmissorVirtual;

use App\Models\EmissorVirtual\Evento;

class EventosEmissorVirtual
{
    /** Registra a trilha de auditoria sem texto de mensagens nem documentos completos. */
    public function registrar(int $operadoraId, ?int $empresaId, string $tipo, array $dados = [], ?int $solicitacaoId = null, ?int $usuarioId = null): Evento
    {
        return Evento::withoutGlobalScopes()->create([
            'empresa_operadora_id' => $operadoraId,
            'empresa_id' => $empresaId,
            'solicitacao_id' => $solicitacaoId,
            'tipo' => $tipo,
            'dados' => $dados ?: null,
            'usuario_id' => $usuarioId ?? auth()->id(),
        ]);
    }
}
