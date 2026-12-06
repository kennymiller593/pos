<?php

namespace App\Support;

/**
 * Catálogo 54 de SUNAT: bienes y servicios sujetos a detracción (SPOT). Vive en el código, no en una tabla.
 *
 * El porcentaje de cada entrada solo se propone: el del producto y el del ajuste al cobrar se pueden editar.
 * El monto mínimo es el importe de la operación (en soles) que hay que SUPERAR para que la detracción aplique.
 *
 * No están (necesitan otro tipo de operación y datos extra en el XML): 001 Azúcar y melaza de caña, 003 Alcohol
 * etílico, 004 Recursos hidrobiológicos, 016 Aceite de pescado, 017 Harina de pescado, 026 y 028 Transporte de
 * pasajeros y 027 Transporte de carga.
 */
final class Detracciones
{
    /** Único medio de pago que se informa: catálogo 59, depósito en cuenta. */
    public const MEDIO_PAGO = '001';

    public const MEDIO_PAGO_NOMBRE = 'Depósito en cuenta';

    /** Tipo de operación (catálogo 51) de una factura sujeta a detracción. */
    public const TIPO_OPERACION = '1001';

    /** Leyenda del catálogo 52 que acompaña a la factura sujeta a detracción. */
    public const LEYENDA_CODIGO = '2006';

    public const LEYENDA = 'Operación sujeta a detracción';

    /** Texto de la representación impresa. */
    public const LEYENDA_IMPRESA = 'Operación sujeta al Sistema de Pago de Obligaciones Tributarias con el Gobierno Central';

    public const MINIMO = 700.0;

    /** código => [nombre, porcentaje sugerido] */
    private const CATALOGO = [
        '005' => ['Maíz amarillo duro', 4],
        '008' => ['Madera', 4],
        '009' => ['Arena y piedra', 10],
        '010' => ['Residuos, subproductos, desechos, recortes y desperdicios', 15],
        '011' => ['Bienes gravados con el IGV por renuncia a la exoneración', 10],
        '012' => ['Intermediación laboral y tercerización', 12],
        '014' => ['Carnes y despojos comestibles', 4],
        '019' => ['Arrendamiento de bienes muebles', 10],
        '020' => ['Mantenimiento y reparación de bienes muebles', 12],
        '021' => ['Movimiento de carga', 10],
        '022' => ['Otros servicios empresariales', 12],
        '023' => ['Leche', 4],
        '024' => ['Comisión mercantil', 10],
        '025' => ['Fabricación de bienes por encargo', 10],
        '030' => ['Contratos de construcción', 4],
        '031' => ['Oro gravado con el IGV', 10],
        '032' => ['Páprika y otros frutos de los géneros capsicum o pimienta', 10],
        '034' => ['Minerales metálicos no auríferos', 10],
        '035' => ['Bienes exonerados del IGV', 1.5],
        '036' => ['Oro y demás minerales metálicos exonerados del IGV', 1.5],
        '037' => ['Demás servicios gravados con el IGV', 12],
        '039' => ['Minerales no metálicos', 10],
        '040' => ['Bien inmueble gravado con IGV', 4],
        '041' => ['Plomo', 15],
    ];

    /**
     * Las entradas que se pueden elegir, para selectores.
     *
     * @return list<array{codigo: string, nombre: string, porcentaje: float, minimo: float}>
     */
    public static function disponibles(): array
    {
        $lista = [];
        foreach (self::CATALOGO as $codigo => [$nombre, $porcentaje]) {
            $lista[] = [
                'codigo' => (string) $codigo,
                'nombre' => $nombre,
                'porcentaje' => (float) $porcentaje,
                'minimo' => self::MINIMO,
            ];
        }

        return $lista;
    }

    /** @return list<string> */
    public static function codigos(): array
    {
        return array_map('strval', array_keys(self::CATALOGO));
    }

    public static function valido(?string $codigo): bool
    {
        return isset(self::CATALOGO[self::normalizar($codigo)]);
    }

    /** Nombre del bien o servicio, sin el código; null si el código no está en el catálogo. */
    public static function nombre(?string $codigo): ?string
    {
        return self::CATALOGO[self::normalizar($codigo)][0] ?? null;
    }

    /** Como se imprime y se muestra: "019 Arrendamiento de bienes muebles". */
    public static function etiqueta(?string $codigo): string
    {
        $codigo = self::normalizar($codigo);

        return trim($codigo.' '.(self::nombre($codigo) ?? ''));
    }

    /** Porcentaje que se propone para el código; null si el código no está en el catálogo. */
    public static function sugerido(?string $codigo): ?float
    {
        $entrada = self::CATALOGO[self::normalizar($codigo)] ?? null;

        return $entrada ? (float) $entrada[1] : null;
    }

    /** Importe en soles que la operación debe superar para que aplique la detracción. */
    public static function minimo(?string $codigo): float
    {
        return self::MINIMO;
    }

    private static function normalizar(?string $codigo): string
    {
        return trim((string) $codigo);
    }
}
