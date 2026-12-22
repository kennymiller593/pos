<?php

namespace App\Support;

use App\Models\PlataformaAjuste;

/**
 * Widget de chat de la portada pública (la landing), que el superadmin configura sin tocar el código.
 *
 * Solo se guarda la clave del widget y su color, nunca el código que se pegó: el <script> lo arma la
 * portada con la dirección fija del proveedor. Así un código mal pegado no puede romper ni inyectar
 * nada en la portada. Otro proveedor de chat se suma con una entrada más en PROVEEDORES.
 */
class ChatPortada
{
    public const AJUSTE = 'portada_chat';

    public const COLOR = '#244beb';

    /** Cada proveedor: dirección de su script y patrón de la clave del widget (dentro del código pegado o sola). */
    public const PROVEEDORES = [
        'vendeizi' => [
            'nombre' => 'Vendeizi',
            'script' => 'https://vendeizi.com/widget.js',
            'clave' => '/\bwk_[A-Za-z0-9]{16,64}\b/',
        ],
    ];

    /**
     * Lo que pegó el superadmin (el código completo o solo la clave) convertido en proveedor y clave.
     *
     * @return array{proveedor: string, widget: string}|null null si no se reconoce
     */
    public static function reconocer(string $pegado): ?array
    {
        foreach (self::PROVEEDORES as $codigo => $proveedor) {
            if (preg_match($proveedor['clave'], $pegado, $m)) {
                return ['proveedor' => $codigo, 'widget' => $m[0]];
            }
        }

        return null;
    }

    /** El color que viene dentro de un código pegado (data-color="#rrggbb"), si lo trae. */
    public static function colorEnCodigo(string $pegado): ?string
    {
        return preg_match('/data-color\s*=\s*[\'"](#[0-9a-fA-F]{6})[\'"]/', $pegado, $m) ? strtolower($m[1]) : null;
    }

    /**
     * La configuración guardada, tal como la edita el superadmin.
     *
     * @return array{proveedor: string, widget: string, color: string, activo: bool}|null
     */
    public static function guardado(): ?array
    {
        $v = PlataformaAjuste::valor(self::AJUSTE);

        if (! is_array($v) || ! isset(self::PROVEEDORES[$v['proveedor'] ?? '']) || ! is_string($v['widget'] ?? null)) {
            return null;
        }
        // lo guardado se vuelve a comprobar: a la portada solo llega una clave y un color con la forma esperada
        if (! preg_match(self::PROVEEDORES[$v['proveedor']]['clave'], $v['widget'], $m) || $m[0] !== $v['widget']) {
            return null;
        }

        $color = (string) ($v['color'] ?? '');

        return [
            'proveedor' => $v['proveedor'],
            'widget' => $v['widget'],
            'color' => preg_match('/^#[0-9a-fA-F]{6}$/', $color) ? strtolower($color) : self::COLOR,
            'activo' => (bool) ($v['activo'] ?? false),
        ];
    }

    /**
     * Lo que la portada necesita para poner el widget, o null si no hay o está apagado.
     *
     * @return array{script: string, widget: string, color: string}|null
     */
    public static function paraLaPortada(): ?array
    {
        $chat = self::guardado();

        if (! $chat || ! $chat['activo']) {
            return null;
        }

        return ['script' => self::PROVEEDORES[$chat['proveedor']]['script'], 'widget' => $chat['widget'], 'color' => $chat['color']];
    }
}
