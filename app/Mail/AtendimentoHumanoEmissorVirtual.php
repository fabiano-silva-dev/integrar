<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Aviso ao responsável: alguém pediu para falar com uma pessoa pelo WhatsApp do Emissor Virtual. */
class AtendimentoHumanoEmissorVirtual extends Mailable implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $numero,
        public readonly string $remetente,
        public readonly string $empresas,
        public readonly string $mensagem,
        public readonly string $pausaAte,
        public readonly string $painel,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Pedido de atendimento pelo WhatsApp'.($this->empresas !== '' ? ' - '.$this->empresas : ''));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.atendimento-humano-emissor-virtual');
    }
}
