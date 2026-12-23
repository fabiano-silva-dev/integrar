<?php

namespace App\Models\Nfse;

use Illuminate\Database\Eloquent\SoftDeletes;

class Nota extends RegistroNfse
{
    use SoftDeletes;

    protected $table = 'nfse_notas';

    protected $fillable = ['tomador_id', 'servico_id', 'usuario_id', 'intencao', 'competencia', 'descricao', 'valor', 'status', 'snapshot'];

    protected $casts = ['competencia' => 'date', 'valor' => 'decimal:2', 'snapshot' => 'array', 'portal' => 'array', 'versao' => 'integer'];

    public function podeExcluirRascunho(): bool
    {
        $portal = $this->portal ?? [];

        return ! $this->trashed() && $this->status === 'rascunho' && $this->lote_id === null
            && $this->importacao_id === null && $this->recorrencia_id === null
            && ! in_array($portal['estado'] ?? '', ['salvando', 'emitindo', 'emitida', 'incerta'], true)
            && empty($portal['tentativa_emissao']) && empty($portal['comando_emissao_registrado'])
            && empty($portal['chave']);
    }

    public function situacaoOperacional(): string
    {
        return match ($this->portal['estado'] ?? '') {
            'salvando' => 'Salvando no Portal Nacional',
            'emitindo' => 'Nota em processamento',
            'incerta' => 'Emissão pendente de confirmação',
            'erro' => ($this->portal['codigo'] ?? '') === 'PORTAL_REJECTED' ? 'Nota rejeitada pelo portal' : 'Nota com pendências no portal',
            'salva' => ($this->portal['versao'] ?? null) === $this->versao ? 'Rascunho salvo no Portal Nacional — pronto para emissão' : 'Nota alterada — conferir novamente',
            default => match ($this->status) {
                'rascunho' => 'Rascunho salvo localmente',
                'em_lote' => 'Nota conferida — lote #'.$this->lote_id.' preparado',
                'emitida' => match ($this->portal['cancelamento']['estado'] ?? null) {
                    'cancelada' => 'NFS-e cancelada',
                    'enviando', 'incerto' => 'Cancelamento pendente de confirmação',
                    default => 'Nota emitida',
                },
                'rejeitada' => 'Nota rejeitada',
                'descartada' => 'Nota descartada',
                default => 'Nota com pendências',
            },
        };
    }
}
