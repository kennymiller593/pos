<?php

namespace App\Models;

use App\Jobs\GenerarMiniaturaProducto;
use App\Services\ImagenProductoService;
use App\Support\Tienda;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Producto extends Model
{
    use HasUuids;
    use SoftDeletes;

    /**
     * Siguiente codigo interno automatico de la empresa: P0001, P0002...
     * Cuenta tambien los eliminados (el UNIQUE de la BD los incluye) y solo
     * los codigos con ese formato, asi los codigos manuales antiguos no estorban.
     */
    public static function siguienteCodigo(string $empresaId): string
    {
        $mayor = (int) static::withTrashed()
            ->where('empresa_id', $empresaId)
            ->whereRaw("codigo_interno ~ '^P[0-9]+$'")
            ->max(DB::raw('CAST(SUBSTRING(codigo_interno FROM 2) AS BIGINT)'));

        return 'P'.str_pad((string) ($mayor + 1), 4, '0', STR_PAD_LEFT);
    }

    /**
     * El nombre de enlace (slug) acompaña al nombre: se genera al crear el producto y se
     * vuelve a generar si le cambian el nombre. Es único dentro de la empresa.
     */
    protected static function booted(): void
    {
        static::saving(function (Producto $producto) {
            if (blank($producto->slug) || $producto->isDirty('nombre')) {
                $producto->slug = static::slugLibre((string) $producto->empresa_id, (string) $producto->nombre, $producto->id);
            }
            // otra foto: la miniatura anterior ya no corresponde
            if ($producto->isDirty('imagen_url')) {
                $producto->imagen_miniatura = null;
            }
        });

        // si le cambian el nombre, la dirección vieja de la tienda (que Google ya conoce) redirige a la nueva
        static::saved(function (Producto $producto) {
            if ($producto->wasChanged('slug') && filled($anterior = $producto->getOriginal('slug'))) {
                static::recordarSlugAnterior((string) $producto->empresa_id, (string) $producto->id, (string) $anterior);
            }
            // la dirección que ahora es vigente deja de ser "anterior" de nadie
            if (($producto->wasRecentlyCreated || $producto->wasChanged('slug')) && filled($producto->slug)) {
                DB::table('producto_slugs_anteriores')->where('empresa_id', $producto->empresa_id)->where('slug', $producto->slug)->delete();
            }
        });

        // la miniatura de la foto (tarjetas de la tienda) se crea en la cola; la anterior se borra
        static::saved(function (Producto $producto) {
            if (! $producto->wasChanged('imagen_url') && ! $producto->wasRecentlyCreated) {
                return;
            }
            if ($anterior = $producto->getOriginal('imagen_miniatura')) {
                app(ImagenProductoService::class)->eliminar($anterior);
            }
            if ($producto->imagen_url) {
                GenerarMiniaturaProducto::dispatch($producto->id, $producto->imagen_url)->afterCommit();
            }
        });
    }

    /**
     * Guarda una dirección vieja de la tienda (/catalogo/{slug}) para que redirija a este producto.
     * Si esa dirección ya apuntaba a otro producto, pasa a apuntar a este (la más reciente manda).
     */
    public static function recordarSlugAnterior(string $empresaId, string $productoId, string $slug): void
    {
        DB::table('producto_slugs_anteriores')->upsert(
            [['empresa_id' => $empresaId, 'producto_id' => $productoId, 'slug' => $slug]],
            ['empresa_id', 'slug'],
            ['producto_id'],
        );
    }

    /** "Úrea 46% x 50 kg" -> "urea-46-x-50-kg"; si otro producto de la empresa ya lo usa, "-2", "-3"... */
    public static function slugLibre(string $empresaId, string $nombre, ?string $propio = null): string
    {
        $base = trim(Str::limit(Tienda::slug($nombre), 200, ''), '-') ?: 'producto';

        $usados = static::withTrashed()
            ->where('empresa_id', $empresaId)
            ->where(fn ($q) => $q->where('slug', $base)->orWhere('slug', 'like', $base.'-%'))
            ->when($propio, fn ($q) => $q->whereKeyNot($propio))
            ->pluck('slug')
            ->all();

        $slug = $base;
        for ($i = 2; in_array($slug, $usados, true); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }

    protected $table = 'productos';

    public const CREATED_AT = 'creado_en';

    public const UPDATED_AT = 'actualizado_en';

    public const DELETED_AT = 'eliminado_en';

    protected $fillable = [
        'empresa_id',
        'categoria_id',
        'marca_id',
        'codigo_interno',
        'nombre',
        'unidad_base_codigo',
        'tipo_afectacion_codigo',
        'permite_fraccion',
        'controla_lote',
        // cada unidad lleva su número de serie o IMEI (módulo opcional: producto_series)
        'controla_serie',
        'controla_stock',
        'stock_minimo',
        // detracción (SPOT): código del catálogo 54 y porcentaje que se propone al facturar (opción por empresa)
        'detraccion_codigo',
        'detraccion_porcentaje',
        // bolsa de plástico: cada unidad vendida suma el ICBPER (opción por empresa)
        'es_bolsa_plastica',
        'atributos',
        // variante de un modelo (producto_grupos): a cuál pertenece y su posición entre las combinaciones
        'grupo_id',
        'variante_orden',
        'imagen_url',
        'activo',
        // tienda en linea
        'en_tienda',
        'destacado',
        'descripcion',
    ];

    protected function casts(): array
    {
        return [
            'permite_fraccion' => 'boolean',
            'controla_lote' => 'boolean',
            'controla_serie' => 'boolean',
            'controla_stock' => 'boolean',
            'es_bolsa_plastica' => 'boolean',
            'stock_minimo' => 'decimal:3',
            'detraccion_porcentaje' => 'decimal:2',
            'atributos' => 'array',
            'activo' => 'boolean',
            'en_tienda' => 'boolean',
            'destacado' => 'boolean',
        ];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class, 'empresa_id');
    }

    public function categoria(): BelongsTo
    {
        return $this->belongsTo(Categoria::class, 'categoria_id');
    }

    public function marca(): BelongsTo
    {
        return $this->belongsTo(Marca::class, 'marca_id');
    }

    /** El modelo del que es variante (null en un producto suelto). */
    public function grupo(): BelongsTo
    {
        return $this->belongsTo(ProductoGrupo::class, 'grupo_id');
    }

    public function unidadBase(): BelongsTo
    {
        return $this->belongsTo(UnidadMedida::class, 'unidad_base_codigo', 'codigo');
    }

    public function tipoAfectacion(): BelongsTo
    {
        return $this->belongsTo(TipoAfectacionIgv::class, 'tipo_afectacion_codigo', 'codigo');
    }

    public function presentaciones(): HasMany
    {
        return $this->hasMany(ProductoPresentacion::class, 'producto_id');
    }

    public function stock(): HasMany
    {
        return $this->hasMany(Stock::class, 'producto_id');
    }

    public function lotes(): HasMany
    {
        return $this->hasMany(Lote::class, 'producto_id');
    }

    /** Unidades con serie / IMEI (solo si el producto controla serie). */
    public function series(): HasMany
    {
        return $this->hasMany(ProductoSerie::class, 'producto_id');
    }

    public function capasCosto(): HasMany
    {
        return $this->hasMany(CapaCosto::class, 'producto_id');
    }

    public function movimientosInventario(): HasMany
    {
        return $this->hasMany(MovimientoInventario::class, 'producto_id');
    }
}
