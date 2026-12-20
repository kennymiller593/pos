<?php

namespace App\Support;

use App\Models\Empresa;

/**
 * Dato adicional de la venta, opción por empresa (empresas.dato_extra_activo), con el nombre que la empresa
 * elige (empresas.dato_extra_nombre): "Placa" en un lubricentro, "Mesa" en un restaurante…
 *
 * Se escribe al cobrar y sale impreso en el ticket y en el A4/A5. No va al XML de SUNAT.
 */
class DatoExtra
{
    /** Largo máximo del nombre (empresas.dato_extra_nombre y comprobantes.dato_extra_nombre). */
    public const MAXIMO_NOMBRE = 30;

    /** Largo máximo de lo que se escribe al vender (comprobantes.dato_extra_valor). */
    public const MAXIMO_VALOR = 60;

    /** El nombre del dato si la empresa lo tiene activo y con nombre; null si no lo usa. */
    public static function nombreDe(Empresa $empresa): ?string
    {
        return $empresa->dato_extra_activo ? self::limpiar($empresa->dato_extra_nombre, self::MAXIMO_NOMBRE) : null;
    }

    /** El nombre tal como se guarda: en una línea, sin espacios de más ni dos puntos al final; null si queda vacío. */
    public static function nombre(mixed $valor): ?string
    {
        $nombre = self::limpiar($valor, self::MAXIMO_NOMBRE);

        return $nombre === null ? null : (rtrim($nombre, ' :') ?: null);
    }

    /** Lo escrito al vender tal como se guarda: en una línea y sin espacios de más; null si queda vacío. */
    public static function valor(mixed $valor): ?string
    {
        return self::limpiar($valor, self::MAXIMO_VALOR);
    }

    private static function limpiar(mixed $valor, int $maximo): ?string
    {
        if (! is_string($valor) && ! is_int($valor)) {
            return null;
        }

        // sin saltos de línea ni caracteres de control, y los espacios seguidos como uno solo
        $texto = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\p{Cc}\p{Cf}]/u', ' ', (string) $valor)));

        return $texto === '' ? null : trim(mb_substr($texto, 0, $maximo));
    }
}
