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

    protected $fillable = ['remetente_numero', 'simulacao', 'ultima_intencao', 'ultima_solicitacao_id', 'ultima_nota_id', 'expira_em',
        'humano_desde', 'humano_ate', 'humano_empresa_id', 'humano_mensagem'];

    protected $casts = ['simulacao' => 'boolean', 'expira_em' => 'datetime', 'humano_desde' => 'datetime', 'humano_ate' => 'datetime'];

    public function vigente(): bool
    {
        return (bool) $this->expira_em?->isFuture();
    }

    /** Uma pessoa do escritório está atendendo: as respostas automáticas ficam pausadas (D-23). */
    public function emAtendimentoHumano(): bool
    {
        return (bool) $this->humano_ate?->isFuture();
    }

    public function empresaHumano(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Empresa::class, 'humano_empresa_id')->withoutGlobalScopes();
    }
}
