<?php

namespace App\Services\Pse;

use RuntimeException;

/**
 * El PSE no pudo atender el pedido. "reintentable" distingue una caída o un límite pasajero (el comprobante
 * queda pendiente y se vuelve a intentar) de un rechazo que no se arregla solo (credenciales, saldo, datos).
 * El mensaje es apto para mostrarse al usuario.
 */
class ErrorPse extends RuntimeException
{
    public function __construct(string $mensaje, public readonly bool $reintentable = true)
    {
        parent::__construct($mensaje);
    }
}
