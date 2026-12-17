<?php

namespace App\Services;

use App\Models\CompraDetalle;
use App\Models\ProductoPresentacion;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * El último costo conocido de cada presentación, como referencia al comprar y al poner el precio de venta:
 * el de su compra más reciente o, sin compras (stock inicial, ajuste, migración), el de la última capa de
 * inventario del producto llevado a la presentación con su factor.
 */
class UltimoCostoService
{
    /** @var Collection<string, mixed> presentacion_id => costo de su última compra */
    private Collection $porCompra;

    /** @var Collection<string, mixed> producto_id => costo por unidad base de su última capa */
    private Collection $porCapa;

    /** Carga los costos de toda la empresa o solo los de algunos productos. */
    public function cargar(string $empresaId, ?array $productoIds = null): static
    {
        $this->porCompra = CompraDetalle::query()
            ->join('compras', 'compras.id', '=', 'compra_detalles.compra_id')
            ->where('compras.empresa_id', $empresaId)
            ->where('compras.estado', 'registrada')
            ->whereNotNull('compra_detalles.presentacion_id')
            ->when($productoIds !== null, fn ($q) => $q->whereIn('compra_detalles.producto_id', $productoIds))
            ->selectRaw('DISTINCT ON (compra_detalles.presentacion_id) compra_detalles.presentacion_id, compra_detalles.costo_unitario')
            ->orderBy('compra_detalles.presentacion_id')->orderByDesc('compras.fecha')->orderByDesc('compras.creado_en')
            ->toBase()->get()->pluck('costo_unitario', 'presentacion_id');

        $this->porCapa = DB::table('capas_costo')
            ->where('empresa_id', $empresaId)
            ->when($productoIds !== null, fn ($q) => $q->whereIn('producto_id', $productoIds))
            ->selectRaw('DISTINCT ON (producto_id) producto_id, costo_unitario')
            ->orderBy('producto_id')->orderByDesc('fecha_ingreso')->orderByDesc('id')
            ->get()->pluck('costo_unitario', 'producto_id');

        return $this;
    }

    /** Costo de la presentación en soles; null si nunca entró con costo. */
    public function de(ProductoPresentacion $presentacion, int $decimales = 2): ?float
    {
        return match (true) {
            isset($this->porCompra[$presentacion->id]) => (float) $this->porCompra[$presentacion->id],
            isset($this->porCapa[$presentacion->producto_id]) => round((float) $this->porCapa[$presentacion->producto_id] * (float) $presentacion->factor_conversion, $decimales),
            default => null,
        };
    }
}
