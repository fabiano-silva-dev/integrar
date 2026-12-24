<?php

namespace App\Models\EmissorVirtual;

use App\Models\Concerns\BelongsToOperadora;
use Illuminate\Database\Eloquent\Model;

/**
 * Contexto da conversa de um número com o escritório (D-28): o que foi tratado por último, para resolver
 * "aquela nota" e retomar o pedido. Guarda só referências; vale 2 horas a partir da última mensagem.
 */
class Conversa extends Model
{
    use BelongsToOperadora;

    protected $table = 'emissor_virtual_conversas';

    protected $fillable = ['remetente_numero', 'simulacao', 'ultima_intencao', 'ultima_solicitacao_id', 'ultima_nota_id', 'expira_em'];

    protected $casts = ['simulacao' => 'boolean', 'expira_em' => 'datetime'];

    public function vigente(): bool
    {
        return (bool) $this->expira_em?->isFuture();
    }
}
