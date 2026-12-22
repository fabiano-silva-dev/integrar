<?php

namespace App\Models\EmissorVirtual;

use App\Models\Concerns\BelongsToOperadora;
use Illuminate\Database\Eloquent\Model;

class Evento extends Model
{
    use BelongsToOperadora;

    public const UPDATED_AT = null;

    protected $table = 'emissor_virtual_eventos';

    protected $fillable = ['empresa_operadora_id', 'empresa_id', 'solicitacao_id', 'tipo', 'dados', 'usuario_id'];

    protected $casts = ['dados' => 'array'];
}
