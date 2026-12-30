<?php

namespace App\Models\Nfse;

class RecorrenciaInterpretacao extends RegistroNfse
{
    public const VALIDA = 'valida';

    /** A IA respondeu fora do formato ou sem apoio nas notas: a sugestão segue só com o cálculo, sem nova consulta. */
    public const INVALIDA = 'invalida';

    protected $table = 'nfse_recorrencia_interpretacoes';
    protected $fillable = ['chave', 'impressao', 'status', 'resultado', 'provedor', 'modelo', 'versao'];
    protected $casts = ['resultado' => 'array'];
}
