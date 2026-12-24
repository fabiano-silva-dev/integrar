<?php

namespace App\Models\EmissorVirtual;

use App\Models\Concerns\BelongsToOperadora;
use Illuminate\Database\Eloquent\Model;

class Mensagem extends Model
{
    use BelongsToOperadora;

    protected $table = 'emissor_virtual_mensagens';

    protected $fillable = [
        'empresa_operadora_id', 'canal_id', 'empresa_id', 'solicitacao_id', 'atendimento_id', 'direcao', 'provedor_id', 'remetente_numero',
        'tipo', 'status', 'texto', 'midia', 'erro', 'processada_em',
    ];

    protected $casts = ['midia' => 'array', 'processada_em' => 'datetime'];
}
