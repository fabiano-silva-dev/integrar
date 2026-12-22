<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Valor global da plataforma, sempre criptografado; lido e alterado somente por CredenciaisPlataforma. */
class ConfiguracaoPlataforma extends Model
{
    protected $table = 'configuracoes_plataforma';

    protected $fillable = ['chave', 'valor', 'atualizado_por'];

    protected $hidden = ['valor'];

    protected function casts(): array
    {
        return ['valor' => 'encrypted'];
    }

    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'atualizado_por');
    }
}
