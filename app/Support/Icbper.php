<?php

namespace App\Support;

/**
 * ICBPER: impuesto al consumo de las bolsas de plástico (Ley 30884). Es un monto fijo por bolsa que paga
 * quien la recibe; no depende del precio de la bolsa ni lleva IGV. Opción por empresa (empresas.icbper_activo):
 * el producto "bolsa" se marca con productos.es_bolsa_plastica.
 */
final class Icbper
{
    /** Soles por bolsa. La ley lo subió S/ 0.10 por año desde 2019 y quedó en S/ 0.50 desde 2023. */
    public const MONTO = 0.50;

    /** Código del tributo en el catálogo 05 de SUNAT. */
    public const TRIBUTO = '7152';

    /**
     * Impuesto por cada unidad vendida de la línea, en la moneda del comprobante. Una presentación
     * que trae varias bolsas ("Paquete x100") paga por todas: el factor multiplica el monto.
     */
    public static function porUnidad(float $factor = 1, string $moneda = Moneda::PEN, float $tipoCambio = 1): float
    {
        $soles = self::MONTO * ($factor > 0 ? $factor : 1);

        return round(Moneda::esDolares($moneda) && $tipoCambio > 0 ? $soles / $tipoCambio : $soles, 2);
    }

    /** Impuesto de una línea: se arma desde el monto por unidad para que cantidad × unitario cierre exacto en el XML. */
    public static function deLinea(float $cantidad, float $factor = 1, string $moneda = Moneda::PEN, float $tipoCambio = 1): float
    {
        return round($cantidad * self::porUnidad($factor, $moneda, $tipoCambio), 2);
    }
}
