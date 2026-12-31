<?php

namespace App\Models\EmissorVirtual;

use App\Models\Nfse\Nota;
use App\Models\Nfse\RegistroNfse;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Solicitacao extends RegistroNfse
{
    public const ATIVOS = ['coletando', 'selecionando_empresa', 'aguardando_confirmacao'];

    public const ROTULOS = [
        'coletando' => 'Coletando dados', 'selecionando_empresa' => 'Aguardando escolha da empresa',
        'aguardando_confirmacao' => 'Aguardando confirmação', 'confirmada' => 'Confirmada', 'emitindo' => 'Emitindo',
        'rascunho_criado' => 'Rascunho na Central', 'emitida' => 'Emitida', 'rejeitada' => 'Rejeitada',
        'incerta' => 'Situação fiscal a conferir', 'pendente' => 'Pendente no escritório', 'cancelada' => 'Cancelada',
        'expirada' => 'Expirada', 'falha' => 'Falha', 'lista_emitindo' => 'Emitindo a lista', 'lista_concluida' => 'Lista concluída',
    ];

    protected $table = 'emissor_virtual_solicitacoes';

    protected $fillable = [
        'uuid', 'empresa_operadora_id', 'empresa_id', 'canal_id', 'remetente_numero', 'remetente_id', 'responsavel_id',
        'estado', 'versao', 'dados', 'resumo', 'resumo_hash', 'resumo_versao', 'resumo_expira_em', 'expira_em',
        'confirmada_em', 'confirmada_hash', 'versao_acesso', 'versao_config', 'intencao', 'nota_id', 'entrega', 'erro',
        'simulacao', 'perguntas',
    ];

    protected $casts = [
        'dados' => 'array', 'resumo' => 'array', 'entrega' => 'array', 'simulacao' => 'boolean',
        'resumo_expira_em' => 'datetime', 'expira_em' => 'datetime', 'confirmada_em' => 'datetime',
        'versao' => 'integer', 'resumo_versao' => 'integer', 'perguntas' => 'integer',
    ];

    public function nota(): BelongsTo
    {
        return $this->belongsTo(Nota::class, 'nota_id');
    }

    public function ativa(): bool
    {
        return in_array($this->estado, self::ATIVOS, true);
    }

    public function rotuloEstado(): string
    {
        return self::ROTULOS[$this->estado] ?? $this->estado;
    }
}
