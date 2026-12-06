<?php

namespace App\Mail;

use App\Models\OrdenCompra;
use App\Services\OrdenCompraService;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Attachment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Orden de compra o de servicio en PDF enviada al proveedor. */
class OrdenCompraEnviada extends Mailable
{
    use Queueable;
    use SerializesModels;

    public function __construct(public readonly OrdenCompra $orden) {}

    public function envelope(): Envelope
    {
        $empresa = $this->orden->empresa;

        return new Envelope(
            subject: "{$this->orden->titulo()} {$this->orden->codigo()} · ".($empresa->nombre_comercial ?: $empresa->razon_social),
        );
    }

    public function content(): Content
    {
        return new Content(view: 'mail.orden-compra', with: [
            'orden' => $this->orden,
            'empresa' => $this->orden->empresa,
        ]);
    }

    /** @return array<int, Attachment> */
    public function attachments(): array
    {
        return [
            Attachment::fromData(
                fn () => app(OrdenCompraService::class)->pdf($this->orden)->output(),
                "{$this->orden->codigo()}.pdf",
            )->withMime('application/pdf'),
        ];
    }
}
