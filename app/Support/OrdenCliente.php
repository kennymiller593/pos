<?php

namespace App\Support;

/**
 * Número de orden de compra (o de servicio) del cliente, opción por empresa (empresas.orden_cliente_activo).
 *
 * Es el número que el cliente pone en su orden y exige ver en la factura. Se escribe al cotizar y al vender;
 * se imprime en el comprobante y, en factura y boleta, va al XML como cac:OrderReference/cbc:ID.
 */
class OrdenCliente
{
    /** Largo máximo (el de las columnas cotizaciones.orden_compra_cliente y comprobantes.orden_compra_cliente). */
    public const MAXIMO = 20;

    /** De 2 a 20 caracteres: letras, números, espacio, punto, guion, guion bajo y barra; empieza por letra o número. */
    public const PATRON = '/^[A-Za-z0-9][A-Za-z0-9 ._\/-]{1,19}$/D';

    public const MENSAJE = 'El n.º de orden de compra del cliente lleva de 2 a 20 caracteres: letras, números, espacio, punto, guion, guion bajo o barra, y empieza por una letra o un número.';

    /**
     * Reglas del campo "orden_compra_cliente" de un formulario (opcional). El texto se valida ya recortado
     * (Laravel recorta los textos de la petición).
     *
     * @return list<string>
     */
    public static function reglas(): array
    {
        return ['nullable', 'string', 'max:'.self::MAXIMO, 'regex:'.self::PATRON];
    }

    /**
     * Mensajes de esas reglas.
     *
     * @return array<string, string>
     */
    public static function mensajes(): array
    {
        return [
            'orden_compra_cliente.string' => self::MENSAJE,
            'orden_compra_cliente.max' => self::MENSAJE,
            'orden_compra_cliente.regex' => self::MENSAJE,
        ];
    }

    /**
     * El número tal como se guarda: recortado, o null si no hay nada que guardar (vacío, o un valor que no
     * cumple el formato: quien llama ya lo validó, esto solo evita guardar o enviar a SUNAT algo inesperado).
     */
    public static function normalizar(mixed $valor): ?string
    {
        if (! is_string($valor) && ! is_int($valor)) {
            return null;
        }

        $valor = trim((string) $valor);

        return $valor !== '' && preg_match(self::PATRON, $valor) === 1 ? $valor : null;
    }
}
