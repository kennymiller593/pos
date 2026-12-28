<?php

namespace App\Models;

use App\Support\DisenoComprobante;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

class Empresa extends Model
{
    use HasUuids;

    /** Afectacion con la que el Nuevo RUS emite lo gravado (catalogo 07: exonerado, operacion onerosa). */
    public const AFECTACION_RUS = '20';

    /** Rubros que al registrarse arrancan con el módulo de variantes encendido (se puede apagar en Configuración → Empresa). */
    public const RUBROS_CON_VARIANTES = ['ropa', 'celulares'];

    /** Rubros que al registrarse arrancan con el módulo de series / IMEI encendido (se puede apagar en Configuración → Empresa). */
    public const RUBROS_CON_SERIES = ['celulares'];

    protected $table = 'empresas';

    public const CREATED_AT = 'creado_en';

    public const UPDATED_AT = 'actualizado_en';

    protected $fillable = [
        'ruc',
        'razon_social',
        'nombre_comercial',
        'regimen_tributario',
        'rubro_codigo',
        'logo_url',
        // opción: logo en negro y recortado en los tickets térmicos
        'ticket_logo_negro',
        'cuentas_bancarias',
        'pie_cotizacion',
        'color_menu',
        'color_menu_zona',
        // diseño del PDF de comprobantes (plantilla, color, frase, teléfono, correo, código, pie)
        'pdf_config',
        'cobros_qr',
        'puntos_activo',
        'puntos_soles_por_punto',
        'puntos_valor',
        'puntos_minimo_canje',
        'mezclas_activo',
        'variantes_activo',
        'series_activo',
        'canal_venta_activo',
        'moneda_usd_activo',
        // opción: detracciones (SPOT) en facturas, con la cuenta de detracciones del Banco de la Nación
        'detraccion_activo',
        'detraccion_cuenta_bn',
        // opción: retenciones del IGV en facturas a clientes que son agentes de retención
        'retencion_activo',
        // opción: datos para el contador (base, IGV y no gravado) al registrar una compra
        'compras_contable_activo',
        // opción: n.º de orden de compra del cliente al cotizar y al vender
        'orden_cliente_activo',
        // opción: dato adicional de la venta con nombre propio ("Placa", "Mesa"…), solo impreso
        'dato_extra_activo',
        'dato_extra_nombre',
        // opción: editar la descripción de una línea al vender ("SERVICIO" → "SERVICIO DE ESCAPE")
        'descripcion_venta_activo',
        // opción: ICBPER, el impuesto a las bolsas de plástico (el producto bolsa se marca en su ficha)
        'icbper_activo',
        // opción: órdenes de compra y de servicio a proveedores, y quién las firma
        'ordenes_compra_activo',
        'orden_firma_nombre',
        'orden_firma_cargo',
        'orden_firma_url',
        'tienda_slug',
        'tienda_publicada',
        'tienda_config',
        'tienda_dominio',
        'tienda_dominio_estado',
        'tienda_dominio_externo_id',
        'tienda_dominio_detalle',
        'tienda_dominio_activado_en',
        'gre_client_id',
        'gre_client_secret',
        'usuario_sol',
        'certificado_digital',
        'clave_sol',
        'clave_certificado',
        'facturacion_electronica',
        'entorno_sunat',
        'certificado_vence_en',
        'firma_modo',
        'pse_proveedor',
        'pse_usuario',
        'pse_clave',
        'pse_external_id',
        'pse_entorno',
        'pse_registrado_en',
        'activo',
    ];

    protected $hidden = [
        'certificado_digital',
        'clave_sol',
        'clave_certificado',
        'gre_client_secret',
        'pse_clave',
    ];

    /** Sus XML los firma un PSE (con el certificado del proveedor) y no su certificado propio. */
    public function firmaConPse(): bool
    {
        return $this->firma_modo === 'pse';
    }

    /** Activó el canal de venta o tiene ventas con ese dato: si la apaga, su historial sigue visible. */
    public function usaCanalVenta(): bool
    {
        return $this->canal_venta_activo || Comprobante::where('empresa_id', $this->id)->whereNotNull('canal_venta')->exists();
    }

    protected function casts(): array
    {
        return [
            'activo' => 'boolean',
            'facturacion_electronica' => 'boolean',
            'puntos_activo' => 'boolean',
            'puntos_soles_por_punto' => 'decimal:2',
            'puntos_valor' => 'decimal:2',
            'puntos_minimo_canje' => 'integer',
            'mezclas_activo' => 'boolean',
            'variantes_activo' => 'boolean',
            'ticket_logo_negro' => 'boolean',
            'series_activo' => 'boolean',
            'canal_venta_activo' => 'boolean',
            'moneda_usd_activo' => 'boolean',
            'detraccion_activo' => 'boolean',
            'retencion_activo' => 'boolean',
            'compras_contable_activo' => 'boolean',
            'orden_cliente_activo' => 'boolean',
            'dato_extra_activo' => 'boolean',
            'descripcion_venta_activo' => 'boolean',
            'icbper_activo' => 'boolean',
            'ordenes_compra_activo' => 'boolean',
            'tienda_publicada' => 'boolean',
            // adicional de pago: solo lo cambia la plataforma (no es fillable a proposito)
            'tienda_habilitada' => 'boolean',
            'tienda_dominio_habilitado' => 'boolean',
            'tienda_config' => 'array',
            'pdf_config' => 'array',
            'cobros_qr' => 'array',
            'tienda_dominio_activado_en' => 'datetime',
            'clave_sol' => 'encrypted',
            'gre_client_secret' => 'encrypted',
            'clave_certificado' => 'encrypted',
            // la llave privada de firma no puede quedar en claro en un backup
            'certificado_digital' => 'encrypted',
            'certificado_vence_en' => 'date',
            'pse_clave' => 'encrypted',
            'pse_registrado_en' => 'datetime',
        ];
    }

    /**
     * Diseño del PDF de comprobantes de la empresa, completo (lo no elegido toma su valor predeterminado).
     *
     * @return array{plantilla: string, color: ?string, lema: ?string, telefono: ?string, correo: ?string, mostrar_codigo: bool, pie: ?string}
     */
    public function disenoPdf(): array
    {
        return DisenoComprobante::normalizar($this->pdf_config);
    }

    /**
     * Logo listo para incrustar en PDFs: data-URI si es un archivo subido,
     * la URL tal cual si es externa, o null si no hay logo.
     */
    public function logoParaPdf(): ?string
    {
        if (! $this->logo_url) {
            return null;
        }

        if (! str_starts_with($this->logo_url, '/storage/')) {
            return $this->logo_url;
        }

        $ruta = substr($this->logo_url, strlen('/storage/'));
        $disco = Storage::disk('public');

        if (! $disco->exists($ruta)) {
            return null;
        }

        return 'data:'.$disco->mimeType($ruta).';base64,'.base64_encode($disco->get($ruta));
    }

    /**
     * Logo para los tickets térmicos. Normalmente es el mismo de los PDF; con ticket_logo_negro va en negro puro
     * y sin bordes vacíos, porque la ticketera casi no marca los colores claros. Si no se puede convertir, el original.
     */
    public function logoParaTicket(): ?string
    {
        $original = $this->logoParaPdf();
        if (! $this->ticket_logo_negro || ! $original || ! str_starts_with($original, 'data:')) {
            return $original;
        }

        $contenido = (string) base64_decode(substr($original, strpos($original, ',') + 1));
        [$ancho, $alto] = @getimagesizefromstring($contenido) ?: [0, 0];
        if (! $ancho || ! $alto || $ancho * $alto > 16_000_000 || self::orientacionExif($contenido) !== 1) {
            return $original;
        }
        $imagen = @imagecreatefromstring($contenido);
        if (! $imagen) {
            return $original;
        }

        // sobre fondo blanco (un PNG transparente saldría negro) y a un tamaño suficiente para 203 ppp
        $escala = min(1, 640 / max($ancho, $alto));
        [$w, $h] = [max(1, (int) round($ancho * $escala)), max(1, (int) round($alto * $escala))];
        $lienzo = imagecreatetruecolor($w, $h);
        [$blanco, $negro] = [0xFFFFFF, 0x000000];
        imagefill($lienzo, 0, 0, $blanco);
        imagecopyresampled($lienzo, $imagen, 0, 0, 0, 0, $w, $h, $ancho, $alto);

        [$x1, $y1, $x2, $y2, $marcados] = [$w, $h, -1, -1, 0];
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $c = imagecolorat($lienzo, $x, $y);
                $luz = 0.299 * (($c >> 16) & 255) + 0.587 * (($c >> 8) & 255) + 0.114 * ($c & 255);
                if ($luz >= 205) {
                    imagesetpixel($lienzo, $x, $y, $blanco);

                    continue;
                }
                imagesetpixel($lienzo, $x, $y, $negro);
                [$x1, $y1, $x2, $y2] = [min($x1, $x), min($y1, $y), max($x2, $x), max($y2, $y)];
                $marcados++;
            }
        }

        // sin nada que marcar, o con fondo de color (saldría un bloque negro): el original
        if ($marcados === 0 || $marcados > $w * $h * 0.7) {
            return $original;
        }

        $recorte = imagecrop($lienzo, ['x' => $x1, 'y' => $y1, 'width' => $x2 - $x1 + 1, 'height' => $y2 - $y1 + 1]);
        if (! $recorte) {
            return $original;
        }
        ob_start();
        imagepng($recorte);

        return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }

    /** Alto máximo del logo en el ticket (mm); en negro va más bajo, porque ya no trae bordes vacíos. */
    public function altoLogoTicket(int $ancho): int
    {
        return $this->ticket_logo_negro ? ($ancho === 58 ? 18 : 22) : ($ancho === 58 ? 24 : 30);
    }

    /**
     * Papel y márgenes del ticket en PDF. Con ticket_logo_negro y rollo de 80 mm la página mide los 72 mm que la
     * ticketera imprime de verdad: el visor de PDF no reduce, y una página de 80 pierde los importes de la derecha.
     *
     * @return array<string, string>
     */
    public function papelTicketPdf(int $ancho): array
    {
        $angosto = $this->ticket_logo_negro && $ancho === 80;

        return [
            'page-width' => ($angosto ? 72 : $ancho).'mm',
            'margin-top' => '3',
            'margin-bottom' => '3',
            'margin-left' => $angosto ? '1' : '4',
            'margin-right' => $angosto ? '1' : '4',
        ];
    }

    /** Margen superior (mm) del ticket en impresión directa. */
    public function margenSuperiorTicket(): int
    {
        return $this->ticket_logo_negro ? 1 : 3;
    }

    /**
     * Imagen de la firma de las órdenes de compra lista para el PDF (data-URI), o null si no hay o ya no está.
     * Solo se aceptan las subidas a nuestro almacenamiento.
     */
    public function firmaOrdenParaPdf(): ?string
    {
        $url = $this->orden_firma_url;
        if (! $url || ! str_starts_with($url, '/storage/')) {
            return null;
        }

        $ruta = substr($url, strlen('/storage/'));
        $disco = Storage::disk('public');

        return $disco->exists($ruta) ? 'data:'.$disco->mimeType($ruta).';base64,'.base64_encode($disco->get($ruta)) : null;
    }

    /**
     * Logo liviano para la cabecera y el pie de la tienda: el original puede pesar varios cientos de KB
     * y ahí se muestra a menos de 70 px. Se genera la primera vez; si no se puede, queda el original.
     */
    public function logoLigero(): ?string
    {
        if (! $this->logo_url || ! str_starts_with($this->logo_url, '/storage/')) {
            return $this->logo_url;
        }

        $disco = Storage::disk('public');
        $ruta = substr($this->logo_url, strlen('/storage/'));
        $ligero = self::rutaLogoLigero($ruta);

        if ($disco->exists($ligero)) {
            return Storage::url($ligero);
        }
        if (! $disco->exists($ruta) || ! function_exists('imagewebp')) {
            return $this->logo_url;
        }

        $contenido = (string) $disco->get($ruta);
        [$ancho, $alto] = @getimagesizefromstring($contenido) ?: [0, 0];
        $escala = $ancho && $alto ? 192 / max($ancho, $alto) : 1; // se muestra a 64 px: así se ve nítido en pantallas densas

        // chico, enorme (abrirlo agotaría la memoria en una página pública) o girado por EXIF (GD lo perdería): el original
        if ($escala >= 1 || $ancho * $alto > 16_000_000 || self::orientacionExif($contenido) !== 1) {
            return $this->logo_url;
        }

        $imagen = @imagecreatefromstring($contenido);
        if (! $imagen) {
            return $this->logo_url;
        }

        imagepalettetotruecolor($imagen);
        $reducido = imagescale($imagen, max(1, (int) round($ancho * $escala)), max(1, (int) round($alto * $escala)), IMG_BICUBIC);
        if (! $reducido) {
            return $this->logo_url;
        }
        imagealphablending($reducido, false);
        imagesavealpha($reducido, true);
        ob_start();
        $convertido = imagewebp($reducido, null, 85);
        $webp = (string) ob_get_clean();

        // el disco no lanza error si no puede escribir: sin archivo válido, queda el original
        return $convertido && $webp !== '' && $disco->put($ligero, $webp) ? Storage::url($ligero) : $this->logo_url;
    }

    /** La orientación EXIF de un JPG; 1 (derecho) si no tiene o no se puede leer. */
    private static function orientacionExif(string $contenido): int
    {
        if (! function_exists('exif_read_data') || ! str_starts_with($contenido, "\xFF\xD8")) {
            return 1;
        }

        return (int) (@exif_read_data('data://image/jpeg;base64,'.base64_encode($contenido))['Orientation'] ?? 1);
    }

    /** "logos/abc.jpg" -> "logos/ligeros/abc.webp" */
    public static function rutaLogoLigero(string $ruta): string
    {
        return pathinfo($ruta, PATHINFO_DIRNAME).'/ligeros/'.pathinfo($ruta, PATHINFO_FILENAME).'.webp';
    }

    public function rubro(): BelongsTo
    {
        return $this->belongsTo(Rubro::class, 'rubro_codigo', 'codigo');
    }

    public function sucursales(): HasMany
    {
        return $this->hasMany(Sucursal::class, 'empresa_id');
    }

    public function usuarios(): HasMany
    {
        return $this->hasMany(Usuario::class, 'empresa_id');
    }

    public function clientes(): HasMany
    {
        return $this->hasMany(Cliente::class, 'empresa_id');
    }

    public function productos(): HasMany
    {
        return $this->hasMany(Producto::class, 'empresa_id');
    }

    public function proveedores(): HasMany
    {
        return $this->hasMany(Proveedor::class, 'empresa_id');
    }

    public function categorias(): HasMany
    {
        return $this->hasMany(Categoria::class, 'empresa_id');
    }

    public function marcas(): HasMany
    {
        return $this->hasMany(Marca::class, 'empresa_id');
    }

    public function cajas(): HasMany
    {
        return $this->hasMany(Caja::class, 'empresa_id');
    }

    public function comprobantes(): HasMany
    {
        return $this->hasMany(Comprobante::class, 'empresa_id');
    }

    public function compras(): HasMany
    {
        return $this->hasMany(Compra::class, 'empresa_id');
    }

    public function suscripciones(): HasMany
    {
        return $this->hasMany(Suscripcion::class, 'empresa_id');
    }

    /** Nuevo RUS: solo boletas (nunca facturas) y sin discriminar IGV. */
    public function esRus(): bool
    {
        return $this->regimen_tributario === 'RUS';
    }
}
