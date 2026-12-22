<?php

namespace App\Models\EmissorVirtual;

use App\Models\Concerns\BelongsToOperadora;
use Illuminate\Database\Eloquent\Model;

class Canal extends Model
{
    use BelongsToOperadora;

    protected $table = 'emissor_virtual_canais';

    protected $fillable = ['empresa_operadora_id', 'escopo', 'nome_instancia', 'numero', 'estado', 'conectado_em'];

    protected $casts = ['conectado_em' => 'datetime'];

    public function conectado(): bool
    {
        return $this->estado === 'conectado';
    }
}
