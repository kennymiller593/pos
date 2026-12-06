<?php

namespace App\Jobs;

use App\Mail\OrdenCompraEnviada;
use App\Models\OrdenCompra;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;

/**
 * Genera el PDF y manda la orden de compra o de servicio al proveedor fuera del ciclo de la
 * petición (dispatchAfterResponse), para no hacer esperar a quien la envía.
 */
class EnviarOrdenCompraPorCorreo implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public readonly string $ordenId, public readonly string $email) {}

    /** @return array<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(): void
    {
        $orden = OrdenCompra::with('empresa')->find($this->ordenId);

        // una orden anulada después de pedir el envío ya no se manda
        if ($orden && $orden->estado !== 'anulada') {
            Mail::to($this->email)->send(new OrdenCompraEnviada($orden));
        }
    }
}
