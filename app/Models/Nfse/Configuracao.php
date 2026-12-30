<?php

namespace App\Models\Nfse;

class Configuracao extends RegistroNfse
{
    public const SERIE_DPS_PADRAO = '1';

    protected $table = 'nfse_configuracoes';
    protected $fillable = ['habilitado_preparo', 'regime_tributario', 'serie_dps'];
    protected $casts = ['habilitado_preparo' => 'boolean', 'checklist_dispensas' => 'array'];
}
