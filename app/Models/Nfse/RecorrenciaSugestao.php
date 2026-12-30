<?php

namespace App\Models\Nfse;

class RecorrenciaSugestao extends RegistroNfse
{
    public const CRIADA = 'criada';

    public const IGNORADA = 'ignorada';

    protected $table = 'nfse_recorrencia_sugestoes';
    protected $fillable = ['chave', 'status', 'recorrencia_id', 'valor', 'ultima_competencia', 'evidencias', 'versao_analise', 'usuario_id'];
    protected $casts = ['evidencias' => 'array', 'valor' => 'decimal:2'];
}
