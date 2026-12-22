<?php

namespace App\Mail;

use Illuminate\Mail\Attachment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class NotaEmitidaEmissorVirtual extends Mailable
{
    public function __construct(
        public readonly string $prestador,
        public readonly string $valor,
        private readonly string $pdf,
        private readonly string $arquivo,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'NFS-e emitida por '.$this->prestador);
    }

    public function content(): Content
    {
        return new Content(text: 'mail.nota-emitida-emissor-virtual');
    }

    /** @return list<Attachment> */
    public function attachments(): array
    {
        return [Attachment::fromData(fn () => $this->pdf, $this->arquivo)->withMime('application/pdf')];
    }
}
