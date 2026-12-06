<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Compra extends Model
{
    use HasUuids;

    protected $table = 'compras';

    public const CREATED_AT = 'creado_en';

    public const UPDATED_AT = null;

    protected $fillable = [
        'empresa_id',
        'sucursal_id',
        'proveedor_id',
        'usuario_id',
        'tipo_comprobante_codigo',
        'serie_numero',
        'fecha',
        'total',
        // datos para el contador (opción de la empresa): lo que figura en el comprobante del proveedor; NULL = sin desglose
        'total_gravado',
        'total_igv',
        'total_no_gravado',
        // percepción del IGV que cobró el proveedor (misma opción): en soles y aparte del total; NULL = sin percepción
        'percepcion_porcentaje',
        'percepcion_monto',
        'es_credito',
        'estado',
        'anulada_en',
        'anulada_por',
        'motivo_anulacion',
        // solo en compras que nacen de una orden de compra (opción de la empresa); las demás no los escriben.
        // La compra va siempre en soles: moneda, tipo_cambio y total_origen son solo de referencia
        'orden_compra_id',
        'moneda',
        'tipo_cambio',
        'total_origen',
    ];

    /**
     * Columnas de las órdenes de compra: no viajan a las pantallas (el listado de compras y las cuentas por pagar
     * se ven igual que siempre); quien las necesita las lee del modelo.
     */
    protected $hidden = [
        'orden_compra_id',
        'moneda',
        'tipo_cambio',
        'total_origen',
    ];

    protected function casts(): array
    {
        return [
            'fecha' => 'date',
            'total' => 'decimal:2',
            'total_gravado' => 'decimal:2',
            'total_igv' => 'decimal:2',
            'total_no_gravado' => 'decimal:2',
            'percepcion_porcentaje' => 'decimal:2',
            'percepcion_monto' => 'decimal:2',
            'es_credito' => 'boolean',
            'creado_en' => 'datetime',
            'anulada_en' => 'datetime',
        ];
    }

    /** Si la compra guardó su base, IGV y no gravado (los "Datos para el contador"). */
    public function tieneDesglose(): bool
    {
        return $this->total_gravado !== null || $this->total_igv !== null || $this->total_no_gravado !== null;
    }

    /** Si el proveedor cobró percepción en esta compra. */
    public function tienePercepcion(): bool
    {
        return (float) $this->percepcion_monto > 0;
    }

    /** Lo que se paga al proveedor: el total del comprobante más la percepción (si la hay). */
    public function totalAPagar(): float
    {
        return round((float) $this->total + (float) $this->percepcion_monto, 2);
    }

    /** "Percepción (2 %)" o solo "Percepción" si no se guardó el porcentaje. */
    public function etiquetaPercepcion(): string
    {
        return $this->percepcion_porcentaje !== null
            ? 'Percepción ('.rtrim(rtrim(number_format((float) $this->percepcion_porcentaje, 2), '0'), '.').' %)'
            : 'Percepción';
    }

    public function cuentaPorPagar(): HasOne
    {
        return $this->hasOne(CuentaPorPagar::class, 'compra_id');
    }

    /** Pago hecho desde la caja al registrar la compra al contado (a lo sumo uno). */
    public function pagoCaja(): HasOne
    {
        return $this->hasOne(PagoProveedor::class, 'compra_id');
    }

    public function anuladaPor(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'anulada_por');
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class, 'empresa_id');
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'proveedor_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'usuario_id');
    }

    public function tipoComprobante(): BelongsTo
    {
        return $this->belongsTo(TipoComprobante::class, 'tipo_comprobante_codigo', 'codigo');
    }

    public function detalles(): HasMany
    {
        return $this->hasMany(CompraDetalle::class, 'compra_id');
    }

    /** Orden de compra o de servicio de la que nació (solo con la opción de la empresa). */
    public function ordenCompra(): BelongsTo
    {
        return $this->belongsTo(OrdenCompra::class, 'orden_compra_id');
    }
}
