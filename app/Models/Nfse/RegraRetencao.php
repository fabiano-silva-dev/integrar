<?php

namespace App\Models\Nfse;

class RegraRetencao extends RegistroNfse
{
    protected $table = 'nfse_regras_retencao';

    protected $casts = ['contexto' => 'array'];
}
