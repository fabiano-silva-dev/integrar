<?php

namespace App\Models\EmissorVirtual;

use App\Models\Concerns\BelongsToOperadora;
use Illuminate\Database\Eloquent\Model;

/**
 * Um atendimento do número (etapa 6a): da primeira mensagem até a despedida, 2 horas sem mensagem
 * ou a devolução do atendimento humano. O histórico enviado à IA vem só do atendimento aberto.
 */
class Atendimento extends Model
{
    use BelongsToOperadora;

    public const MOTIVOS = ['despedida' => 'Despedida', 'inatividade' => 'Sem mensagens por 2 horas', 'humano_devolvido' => 'Devolvido pela equipe'];

    protected $table = 'emissor_virtual_atendimentos';

    protected $fillable = ['remetente_numero', 'simulacao', 'empresa_id', 'inicio', 'ultima_mensagem_em', 'fim', 'motivo_fim', 'mensagens', 'chamadas_ia', 'historico'];

    protected $casts = ['simulacao' => 'boolean', 'inicio' => 'datetime', 'ultima_mensagem_em' => 'datetime', 'fim' => 'datetime', 'historico' => 'array'];
}
