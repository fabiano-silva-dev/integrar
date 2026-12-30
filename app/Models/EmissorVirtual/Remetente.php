<?php

namespace App\Models\EmissorVirtual;

use App\Models\Nfse\RegistroNfse;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Remetente extends RegistroNfse
{
    protected $table = 'emissor_virtual_remetentes';

    protected $fillable = ['numero', 'nome', 'responsavel_id', 'ativo', 'pode_cancelar_nfse', 'revogado_em', 'criado_por'];

    protected $casts = ['ativo' => 'boolean', 'pode_cancelar_nfse' => 'boolean', 'revogado_em' => 'datetime'];

    public function responsavel(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsavel_id');
    }
}
