<?php

namespace App\Models\Nfse;

class RecorrenciaConciliacao extends RegistroNfse
{
    public const FATURADA = 'faturada';

    public const LIBERADA = 'liberada';

    protected $table = 'nfse_recorrencia_conciliacoes';
    protected $fillable = ['recorrencia_id', 'competencia', 'decisao', 'documento_fiscal_id', 'documentos_revisados', 'usuario_id'];
    protected $casts = ['competencia' => 'date', 'documentos_revisados' => 'array'];
}
