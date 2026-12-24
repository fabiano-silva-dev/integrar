<?php

namespace App\Models\EmissorVirtual;

use Illuminate\Database\Eloquent\Model;

/** Preferências do escritório no Emissor Virtual; filtradas sempre por empresa_operadora_id explícito (EscritorioEmissorVirtual). */
class Escritorio extends Model
{
    protected $table = 'emissor_virtual_escritorios';

    protected $fillable = ['empresa_operadora_id', 'nome_atendimento', 'mensagem_saudacao', 'mensagem_abertura', 'atualizado_por'];
}
