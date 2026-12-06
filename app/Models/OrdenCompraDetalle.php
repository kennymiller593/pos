<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Línea de una orden de compra o de servicio: un producto del catálogo o texto libre. */
class OrdenCompraDetalle extends Model
{
    use HasUuids;

    protected $table = 'orden_compra_detalles';

    public $timestamps = false;

    protected $fillable = [
        'empresa_id',
        'orden_id',
        'orden',
        'producto_id',
        'presentacion_id',
        'descripcion',
        'codigo_proveedor',
        'unidad',
        'cantidad',
        'precio_unitario',
        'total',
    ];

    protected function casts(): array
    {
        return [
            'orden' => 'integer',
            'cantidad' => 'decimal:3',
            'precio_unitario' => 'decimal:6',
            'total' => 'decimal:2',
        ];
    }

    public function ordenCompra(): BelongsTo
    {
        return $this->belongsTo(OrdenCompra::class, 'orden_id');
    }

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class, 'producto_id');
    }

    public function presentacion(): BelongsTo
    {
        return $this->belongsTo(ProductoPresentacion::class, 'presentacion_id');
    }
}
