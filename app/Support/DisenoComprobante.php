<?php

namespace App\Support;

/**
 * Diseño del PDF de comprobantes que elige cada empresa (Empresa → Comprobante PDF) y se guarda en
 * empresas.pdf_config. Sin nada guardado sale el diseño de siempre.
 */
class DisenoComprobante
{
    /** clasica = el diseño de siempre; recuadros = encabezado, cliente y tabla en recuadros con borde. */
    public const PLANTILLAS = ['clasica', 'recuadros'];

    /** Color de los bordes y títulos cuando la empresa no elige uno. */
    public const COLOR_BASE = '#1c1917';

    /** Tamaño de letra en porcentaje del de siempre (100): lo que se puede elegir. */
    public const TAMANO_MINIMO = 80;

    public const TAMANO_MAXIMO = 150;

    /** Márgenes de la hoja A4 en milímetros: lo que se puede elegir (los de siempre son 12 arriba y 14 a los lados). */
    public const MARGEN_MINIMO = 3;

    public const MARGEN_MAXIMO = 25;

    /** Grosor de los bordes de recuadros y tablas: cuántos píxeles se suman al de siempre. */
    public const BORDES = ['fino' => 0, 'medio' => 0.5, 'grueso' => 1];

    public const PREDETERMINADO = [
        'plantilla' => 'clasica',
        'color' => null,
        'lema' => null,
        'telefono' => null,
        'correo' => null,
        'mostrar_codigo' => false,
        'pie' => null,
        'tamano' => 100,
        // márgenes de la hoja A4 en mm: arriba (y abajo) y a los lados
        'margen_superior' => 12,
        'margen_lateral' => 14,
        // el nombre del producto, en mayúsculas
        'descripcion_mayusculas' => false,
        // grosor de los bordes de recuadros y tablas: fino (el de siempre), medio o grueso
        'borde' => 'fino',
        // los reportes en PDF llevan también el logo, el color y el tamaño de letra
        'reportes' => false,
    ];

    /** Cuánto se amplía el documento según el tamaño de letra elegido. */
    public static function ampliacion(array $diseno): float
    {
        return ((int) ($diseno['tamano'] ?? 100)) / 100;
    }

    /**
     * Opciones de la hoja A4 para wkhtmltopdf según el diseño: el tamaño de letra amplía la hoja entera y los
     * márgenes van en milímetros. Con el diseño de siempre: sin ampliar, 12 mm arriba y abajo y 14 a los lados.
     *
     * @return array<string, string|float>
     */
    public static function opcionesHoja(array $diseno): array
    {
        $diseno = self::normalizar($diseno);

        return [
            'zoom' => self::ampliacion($diseno),
            'margin-top' => (string) $diseno['margen_superior'],
            'margin-bottom' => (string) $diseno['margen_superior'],
            'margin-left' => (string) $diseno['margen_lateral'],
            'margin-right' => (string) $diseno['margen_lateral'],
        ];
    }

    /**
     * La configuración completa a partir de lo guardado o lo enviado: lo que falta o no vale toma su valor
     * predeterminado, así que siempre se puede usar tal cual en la plantilla.
     *
     * @return array{plantilla: string, color: ?string, lema: ?string, telefono: ?string, correo: ?string, mostrar_codigo: bool, pie: ?string, tamano: int, margen_superior: int, margen_lateral: int, descripcion_mayusculas: bool, borde: string, reportes: bool}
     */
    public static function normalizar(mixed $config): array
    {
        $config = is_array($config) ? $config : [];
        $texto = function (string $campo, int $maximo) use ($config): ?string {
            $valor = $config[$campo] ?? null;
            $valor = is_scalar($valor) ? trim((string) $valor) : '';

            return $valor === '' ? null : mb_substr($valor, 0, $maximo);
        };

        $margen = fn (string $campo, int $siempre): int => is_numeric($config[$campo] ?? null)
            ? max(self::MARGEN_MINIMO, min(self::MARGEN_MAXIMO, (int) round((float) $config[$campo])))
            : $siempre;

        $plantilla = $config['plantilla'] ?? null;
        $color = $config['color'] ?? null;

        return [
            'plantilla' => in_array($plantilla, self::PLANTILLAS, true) ? $plantilla : 'clasica',
            'color' => is_string($color) && preg_match('/^#[0-9a-fA-F]{6}$/', $color) ? strtolower($color) : null,
            'lema' => $texto('lema', 160),
            'telefono' => $texto('telefono', 60),
            'correo' => $texto('correo', 120),
            'mostrar_codigo' => filter_var($config['mostrar_codigo'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'pie' => $texto('pie', 500),
            'tamano' => is_numeric($config['tamano'] ?? null) ? max(self::TAMANO_MINIMO, min(self::TAMANO_MAXIMO, (int) round((float) $config['tamano']))) : 100,
            'margen_superior' => $margen('margen_superior', 12),
            'margen_lateral' => $margen('margen_lateral', 14),
            'descripcion_mayusculas' => filter_var($config['descripcion_mayusculas'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'borde' => is_string($config['borde'] ?? null) && isset(self::BORDES[$config['borde']]) ? $config['borde'] : 'fino',
            'reportes' => filter_var($config['reportes'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /** Lo que se guarda en la empresa: null cuando todo quedó en su valor predeterminado. */
    public static function paraGuardar(mixed $config): ?array
    {
        $normal = self::normalizar($config);

        return $normal == self::PREDETERMINADO ? null : $normal;
    }

    /** Reglas de validación de los campos, con el prefijo del formulario ("pdf_config."). */
    public static function reglas(string $prefijo = 'pdf_config.'): array
    {
        return [
            $prefijo.'plantilla' => ['nullable', 'in:'.implode(',', self::PLANTILLAS)],
            $prefijo.'color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            $prefijo.'lema' => ['nullable', 'string', 'max:160'],
            $prefijo.'telefono' => ['nullable', 'string', 'max:60'],
            $prefijo.'correo' => ['nullable', 'email', 'max:120'],
            $prefijo.'mostrar_codigo' => ['nullable', 'boolean'],
            $prefijo.'pie' => ['nullable', 'string', 'max:500'],
            $prefijo.'tamano' => ['nullable', 'integer', 'between:'.self::TAMANO_MINIMO.','.self::TAMANO_MAXIMO],
            $prefijo.'reportes' => ['nullable', 'boolean'],
            $prefijo.'margen_superior' => ['nullable', 'integer', 'between:'.self::MARGEN_MINIMO.','.self::MARGEN_MAXIMO],
            $prefijo.'margen_lateral' => ['nullable', 'integer', 'between:'.self::MARGEN_MINIMO.','.self::MARGEN_MAXIMO],
            $prefijo.'descripcion_mayusculas' => ['nullable', 'boolean'],
            $prefijo.'borde' => ['nullable', 'in:'.implode(',', array_keys(self::BORDES))],
        ];
    }

    public static function mensajes(string $prefijo = 'pdf_config.'): array
    {
        return [
            $prefijo.'color.regex' => 'El color del comprobante no es válido.',
            $prefijo.'lema.max' => 'La frase bajo el nombre no debe pasar de 160 caracteres.',
            $prefijo.'telefono.max' => 'El teléfono no debe pasar de 60 caracteres.',
            $prefijo.'correo.email' => 'Escribe un correo válido para el comprobante.',
            $prefijo.'correo.max' => 'El correo no debe pasar de 120 caracteres.',
            $prefijo.'pie.max' => 'El texto al pie del comprobante no debe pasar de 500 caracteres.',
            $prefijo.'margen_superior.integer' => 'El margen va de '.self::MARGEN_MINIMO.' a '.self::MARGEN_MAXIMO.' mm.',
            $prefijo.'margen_superior.between' => 'El margen va de '.self::MARGEN_MINIMO.' a '.self::MARGEN_MAXIMO.' mm.',
            $prefijo.'margen_lateral.integer' => 'El margen va de '.self::MARGEN_MINIMO.' a '.self::MARGEN_MAXIMO.' mm.',
            $prefijo.'margen_lateral.between' => 'El margen va de '.self::MARGEN_MINIMO.' a '.self::MARGEN_MAXIMO.' mm.',
            $prefijo.'tamano.integer' => 'El tamaño de letra va de '.self::TAMANO_MINIMO.' a '.self::TAMANO_MAXIMO.' %.',
            $prefijo.'tamano.between' => 'El tamaño de letra va de '.self::TAMANO_MINIMO.' a '.self::TAMANO_MAXIMO.' %.',
        ];
    }

    /** Color del texto que se lee bien sobre ese fondo: blanco u oscuro (contraste WCAG). */
    public static function textoSobre(string $hex): string
    {
        $canal = function (int $desde) use ($hex): float {
            $c = hexdec(substr($hex, $desde, 2)) / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        };
        $luminancia = 0.2126 * $canal(1) + 0.7152 * $canal(3) + 0.0722 * $canal(5);

        // el que dé más contraste: blanco (1.05 / (L + 0.05)) u oscuro ((L + 0.05) / 0.05 aprox.)
        return (1.05 / ($luminancia + 0.05)) >= (($luminancia + 0.05) / 0.06) ? '#ffffff' : self::COLOR_BASE;
    }
}
