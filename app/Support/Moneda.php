<?php

namespace App\Support;

/**
 * Monedas en que se puede emitir un documento: soles (por defecto) o dólares, si la empresa lo activó.
 * La caja y los reportes van siempre en soles; la moneda es del comprobante, la cotización y su deuda.
 */
final class Moneda
{
    public const PEN = 'PEN';

    public const USD = 'USD';

    public const TODAS = [self::PEN, self::USD];

    /** Normaliza lo que llega (null, vacío, CHAR(3) con espacios): cualquier cosa que no sea USD es PEN. */
    public static function normalizar(?string $moneda): string
    {
        return strtoupper(trim((string) $moneda)) === self::USD ? self::USD : self::PEN;
    }

    public static function esDolares(?string $moneda): bool
    {
        return self::normalizar($moneda) === self::USD;
    }

    /** S/ o US$ */
    public static function simbolo(?string $moneda): string
    {
        return self::esDolares($moneda) ? 'US$' : 'S/';
    }

    /** "Soles" o "Dólares americanos" */
    public static function nombre(?string $moneda): string
    {
        return self::esDolares($moneda) ? 'Dólares americanos' : 'Soles';
    }

    /** "S/ 1,234.50" o "US$ 1,234.50" */
    public static function formato(float|string|null $monto, ?string $moneda = self::PEN): string
    {
        return self::simbolo($moneda).' '.number_format((float) $monto, 2);
    }

    /** Equivalente en soles de un importe en la moneda del documento. */
    public static function enSoles(float|string|null $monto, float|string|null $tipoCambio): float
    {
        // regla única: se convierte y se redondea al céntimo cada importe (como ROUND(numeric, 2) en la base de datos).
        // El redondeo previo a 6 decimales (2 del importe + 4 del tipo de cambio) quita el ruido del punto flotante,
        // para que un medio céntimo exacto (2.50 × 3.774 = 9.435) suba igual que en SQL
        return round(round((float) $monto * (float) ($tipoCambio ?: 1), 6), 2);
    }
}
