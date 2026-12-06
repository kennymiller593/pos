<?php

namespace App\Models;

use App\Support\Moneda;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Orden de compra (OC, bienes) o de servicio (OS, trabajos) que el negocio emite a su proveedor.
 * No mueve stock, caja ni deuda: cuando llega la mercadería o la factura se convierte en una compra.
 */
class OrdenCompra extends Model
{
    use HasUuids;

    /** Precios sin IGV y se suma el 18 % (como suelen pedirse a un proveedor). */
    public const IGV_MAS = 'mas_igv';

    /** Precios con el IGV ya incluido. */
    public const IGV_INCLUIDO = 'incluido';

    /** Sin IGV (proveedor exonerado, del Nuevo RUS o del extranjero). */
    public const IGV_SIN = 'sin_igv';

    public const IGV_MODOS = [self::IGV_MAS, self::IGV_INCLUIDO, self::IGV_SIN];

    public const TIPOS = ['compra', 'servicio'];

    /** Tasa con que se calcula el IGV de la orden. */
    public const TASA_IGV = 0.18;

    protected $table = 'ordenes_compra';

    public const CREATED_AT = 'creado_en';

    public const UPDATED_AT = 'actualizado_en';

    protected $fillable = [
        'empresa_id',
        'sucursal_id',
        'usuario_id',
        'proveedor_id',
        'tipo',
        'anio',
        'numero',
        'fecha_emision',
        'fecha_entrega',
        'moneda',
        'tipo_cambio',
        'proveedor_ruc',
        'proveedor_razon_social',
        'proveedor_direccion',
        'atencion',
        'referencia_proveedor',
        'facturar_a',
        'enviar_a',
        'contacto_recepcion',
        'condicion_pago',
        'observaciones',
        'igv_modo',
        'subtotal',
        'igv',
        'total',
        'estado',
        'anulada_en',
        'anulada_por',
    ];

    protected function casts(): array
    {
        return [
            'anio' => 'integer',
            'numero' => 'integer',
            'fecha_emision' => 'date',
            'fecha_entrega' => 'date',
            'tipo_cambio' => 'decimal:4',
            'subtotal' => 'decimal:2',
            'igv' => 'decimal:2',
            'total' => 'decimal:2',
            'creado_en' => 'datetime',
            'actualizado_en' => 'datetime',
            'anulada_en' => 'datetime',
        ];
    }

    /** OC-2026-0001 u OS-2026-0001 */
    public function codigo(): string
    {
        return ($this->tipo === 'servicio' ? 'OS' : 'OC').'-'.$this->anio.'-'.str_pad((string) $this->numero, 4, '0', STR_PAD_LEFT);
    }

    /** "ORDEN DE COMPRA" u "ORDEN DE SERVICIO" */
    public function titulo(): string
    {
        return $this->tipo === 'servicio' ? 'Orden de servicio' : 'Orden de compra';
    }

    /** PEN o USD (la columna es CHAR(3): se normaliza). */
    public function monedaCodigo(): string
    {
        return Moneda::normalizar($this->moneda);
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class, 'empresa_id');
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'usuario_id');
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'proveedor_id');
    }

    public function detalles(): HasMany
    {
        return $this->hasMany(OrdenCompraDetalle::class, 'orden_id')->orderBy('orden');
    }

    /** La compra registrada (no anulada) que nació de esta orden. */
    public function compra(): HasOne
    {
        return $this->hasOne(Compra::class, 'orden_compra_id')->where('estado', 'registrada');
    }
}
