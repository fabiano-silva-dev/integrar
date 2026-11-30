<?php

namespace App\Models\Nfse;

class Atividade extends RegistroNfse
{
    protected $table = 'nfse_atividades';

    protected $fillable = ['usuario_id', 'acao', 'entidade', 'registro_id', 'dados'];

    protected $casts = ['dados' => 'array'];
}
