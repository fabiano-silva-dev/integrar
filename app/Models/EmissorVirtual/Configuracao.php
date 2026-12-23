<?php

namespace App\Models\EmissorVirtual;

use App\Models\Nfse\RegistroNfse;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Configuracao extends RegistroNfse
{
    protected $table = 'emissor_virtual_configuracoes';

    protected $fillable = [
        'responsavel_id', 'nome_atendimento', 'contexto', 'modelo_segmento', 'modelo_versao',
        'servico_padrao_id', 'servicos_permitidos', 'aliases_servicos', 'descricao_padrao', 'complemento_descricao',
        'permite_cadastro_tomador', 'enviar_pdf_whatsapp', 'enviar_email_tomador',
        'aceita_audio', 'aceita_imagem', 'aceita_pdf', 'teto_valor', 'limite_ia_diario',
    ];

    protected $casts = [
        'ativo' => 'boolean', 'origem' => 'array', 'servicos_permitidos' => 'array', 'aliases_servicos' => 'array',
        'permite_cadastro_tomador' => 'boolean', 'enviar_pdf_whatsapp' => 'boolean', 'enviar_email_tomador' => 'boolean',
        'aceita_audio' => 'boolean', 'aceita_imagem' => 'boolean', 'aceita_pdf' => 'boolean',
        'teto_valor' => 'decimal:2', 'versao' => 'integer', 'simulado_versao' => 'integer', 'ativado_em' => 'datetime',
    ];

    public function responsavel(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsavel_id');
    }

    /** @return list<int> */
    public function idsServicosPermitidos(): array
    {
        return array_values(array_unique(array_map('intval', (array) ($this->servicos_permitidos ?? []))));
    }
}
