<?php

namespace App\Support;

/**
 * Régimen de retenciones del IGV: el cliente designado por SUNAT como agente de retención se queda con una parte
 * del importe de la factura y la paga a SUNAT a nombre del proveedor. Las cifras del régimen viven aquí.
 */
final class Retenciones
{
    /** Porcentaje que retiene el agente (fijo; no se edita por producto ni por venta). */
    public const PORCENTAJE = 3.0;

    /** Importe (en soles) que el total de la factura debe SUPERAR para que haya retención. */
    public const MINIMO = 700.0;

    /** Código del catálogo 53 de SUNAT con que se informa en el XML: "Retención del IGV". */
    public const CODIGO_CARGO = '62';

    /** Texto de la representación impresa. */
    public const LEYENDA_IMPRESA = 'Operación sujeta a retención del IGV';
}
