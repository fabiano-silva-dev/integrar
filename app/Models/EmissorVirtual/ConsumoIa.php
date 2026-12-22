<?php

namespace App\Models\EmissorVirtual;

use App\Models\Concerns\BelongsToOperadora;
use Illuminate\Database\Eloquent\Model;

class ConsumoIa extends Model
{
    use BelongsToOperadora;

    protected $table = 'emissor_virtual_consumos_ia';

    protected $fillable = [
        'empresa_operadora_id', 'empresa_id', 'solicitacao_id', 'mensagem_id', 'modalidade', 'provedor', 'modelo',
        'status', 'unidades_entrada', 'unidades_saida', 'latencia_ms',
    ];
}
