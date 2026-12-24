<?php

namespace App\Models\EmissorVirtual;

use Illuminate\Database\Eloquent\Model;

/** Preferências do escritório no Emissor Virtual; filtradas sempre por empresa_operadora_id explícito (EscritorioEmissorVirtual). */
class Escritorio extends Model
{
    protected $table = 'emissor_virtual_escritorios';

    protected $fillable = ['empresa_operadora_id', 'nome_atendimento', 'telefone_contato', 'mensagem_saudacao', 'mensagem_abertura', 'mensagem_humano', 'mensagem_nao_entendi', 'mensagem_encerramento', 'atualizado_por'];
}
