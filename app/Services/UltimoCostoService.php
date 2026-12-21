<?php

namespace App\Services;

use App\Models\CompraDetalle;
use App\Models\ProductoPresentacion;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * El último costo conocido de cada presentación, como referencia al comprar y al poner el precio de venta:
 * el de su compra más reciente o, sin compras (stock inicial, ajuste, migración), el de la última capa de
 * inventario del producto llevado a la presentación con su factor. Si después de la última compra hubo una
 * entrada a mano con costo (ajuste de stock o "Corregir stock y costo"), manda esa: es el costo más reciente.
 */
class UltimoCostoService
{
    /** @var Collection<string, mixed> presentacion_id => costo de su última compra */
    private Collection $porCompra;

    /** @var Collection<string, mixed> producto_id => costo por unidad base de su última capa */
    private Collection $porCapa;

    /** @var Collection<string, object{costo_unitario: mixed, creado_en: mixed}> producto_id => su última entrada por ajuste */
    private Collection $porAjuste;

    /** @var Collection<string, mixed> presentacion_id => cuándo se registró su última compra */
    private Collection $compraEn;

    /** Carga los costos de toda la empresa o solo los de algunos productos. */
    public function cargar(string $empresaId, ?array $productoIds = null): static
    {
        $this->porCompra = CompraDetalle::query()
            ->join('compras', 'compras.id', '=', 'compra_detalles.compra_id')
            ->where('compras.empresa_id', $empresaId)
            ->where('compras.estado', 'registrada')
            ->whereNotNull('compra_detalles.presentacion_id')
            ->when($productoIds !== null, fn ($q) => $q->whereIn('compra_detalles.producto_id', $productoIds))
            ->selectRaw('DISTINCT ON (compra_detalles.presentacion_id) compra_detalles.presentacion_id, compra_detalles.costo_unitario, compras.creado_en')
            ->orderBy('compra_detalles.presentacion_id')->orderByDesc('compras.fecha')->orderByDesc('compras.creado_en')
            ->toBase()->get();
        $this->compraEn = $this->porCompra->pluck('creado_en', 'presentacion_id');
        $this->porCompra = $this->porCompra->pluck('costo_unitario', 'presentacion_id');

        $this->porAjuste = DB::table('movimientos_inventario')
            ->where('empresa_id', $empresaId)
            ->where('tipo', 'ajuste')
            ->whereNotNull('costo_unitario')
            ->when($productoIds !== null, fn ($q) => $q->whereIn('producto_id', $productoIds))
            ->selectRaw('DISTINCT ON (producto_id) producto_id, costo_unitario, creado_en')
            ->orderBy('producto_id')->orderByDesc('creado_en')
            ->get()->keyBy('producto_id');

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
        $ajuste = $this->porAjuste[$presentacion->producto_id] ?? null;
        $compraEn = $this->compraEn[$presentacion->id] ?? null;
        if ($ajuste && $compraEn && strtotime((string) $ajuste->creado_en) > strtotime((string) $compraEn)) {
            return round((float) $ajuste->costo_unitario * (float) $presentacion->factor_conversion, $decimales);
        }

        return match (true) {
            isset($this->porCompra[$presentacion->id]) => (float) $this->porCompra[$presentacion->id],
            isset($this->porCapa[$presentacion->producto_id]) => round((float) $this->porCapa[$presentacion->producto_id] * (float) $presentacion->factor_conversion, $decimales),
            default => null,
        };
    }
}
