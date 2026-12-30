<?php

namespace App\Models\EmissorVirtual;

use App\Models\Nfse\Nota;
use App\Models\Nfse\RegistroNfse;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PedidoCancelamento extends RegistroNfse
{
    /** Pedidos que ainda esperam o escritório (ou a confirmação da SEFIN). */
    public const ABERTOS = ['aguardando_escritorio', 'em_confirmacao'];

    public const ROTULOS = [
        'aguardando_motivo' => 'Aguardando o motivo', 'aguardando_confirmacao' => 'Aguardando confirmação no WhatsApp', 'aguardando_escritorio' => 'Aguardando o escritório',
        'em_confirmacao' => 'Cancelamento a confirmar na SEFIN', 'cancelada' => 'Nota cancelada', 'recusado' => 'Recusado pelo escritório',
        'desistiu' => 'Desistência do solicitante', 'expirado' => 'Expirado sem motivo',
    ];

    protected $table = 'emissor_virtual_cancelamentos';

    protected $fillable = ['empresa_id', 'nota_id', 'canal_id', 'remetente_id', 'remetente_numero', 'estado', 'motivo', 'resposta', 'decidido_por', 'decidido_em', 'expira_em'];

    protected $casts = ['decidido_em' => 'datetime', 'expira_em' => 'datetime'];

    public function nota(): BelongsTo
    {
        return $this->belongsTo(Nota::class, 'nota_id')->withoutGlobalScopes();
    }

    public function rotuloEstado(): string
    {
        return self::ROTULOS[$this->estado] ?? $this->estado;
    }
}
