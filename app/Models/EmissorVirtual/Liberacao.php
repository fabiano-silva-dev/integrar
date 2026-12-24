<?php

namespace App\Models\EmissorVirtual;

use App\Models\EmpresasOperadora;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Liberação do Emissor Virtual para um escritório; alterada só pelo superadministrador (LiberacaoEmissorVirtual). */
class Liberacao extends Model
{
    protected $table = 'emissor_virtual_liberacoes';

    protected $fillable = ['empresa_operadora_id', 'modo', 'limite_ia_diario', 'ia_caminho', 'atualizado_por'];

    protected $casts = ['limite_ia_diario' => 'integer'];

    public function operadora(): BelongsTo
    {
        return $this->belongsTo(EmpresasOperadora::class, 'empresa_operadora_id');
    }

    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'atualizado_por');
    }
}
