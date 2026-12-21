<?php

namespace App\Support;

/**
 * Descripción de una línea escrita al vender, opción por empresa (empresas.descripcion_venta_activo): el cajero
 * cambia el nombre con que sale un producto en esa venta ("SERVICIO" → "SERVICIO DE ESCAPE").
 *
 * Lo escrito queda en comprobante_detalles.descripcion: sale en el ticket, en el A4/A5 y va en el XML a SUNAT.
 * El producto del catálogo no cambia, salvo que el cajero marque "Guardar también en el producto".
 */
class DescripcionVenta
{
    /** Largo máximo de lo escrito: el del nombre de un producto (productos.nombre), porque puede guardarse ahí. */
    public const MAXIMO = 200;

    /** Lo escrito tal como se guarda: en una línea y sin espacios de más; null si queda vacío. */
    public static function limpiar(mixed $valor): ?string
    {
        if (! is_string($valor) && ! is_int($valor)) {
            return null;
        }

        // sin saltos de línea ni caracteres de control, y los espacios seguidos como uno solo
        $texto = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\p{Cc}\p{Cf}]/u', ' ', (string) $valor)));

        return $texto === '' ? null : trim(mb_substr($texto, 0, self::MAXIMO));
    }
}
