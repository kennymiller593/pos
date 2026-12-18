<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Invitación a trabajar en una empresa. Si la persona ya tiene cuenta, el botón la lleva a aceptarla en su
 * panel; si no, a crear su usuario en esa empresa. Se envía en el momento: el enlace no queda en la tabla jobs.
 */
class InvitacionEmpresa extends Mailable
{
    public function __construct(
        public readonly string $empresa,
        public readonly ?string $rol,
        public readonly string $invitadoPor,
        public readonly string $url,
        public readonly bool $tieneCuenta,
        public readonly int $diasVigencia,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "{$this->empresa} te invitó a su sistema · ".config('app.name'));
    }

    public function content(): Content
    {
        return new Content(view: 'mail.invitacion-empresa');
    }
}
