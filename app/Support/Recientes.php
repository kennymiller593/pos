<?php

namespace App\Support;

use App\Models\Cliente;
use App\Models\Compra;
use App\Models\Comprobante;
use App\Models\Proveedor;
use Illuminate\Support\Collection;

/**
 * Lo que un buscador de clientes o de proveedores muestra apenas se hace clic, antes de escribir:
 * primero aquellos con los que se trabajó hace poco y, si faltan, se completa con el resto.
 * Ver la lista deja claro que ya están registrados y evita que se registren otra vez.
 */
class Recientes
{
    /** Cuántos se muestran al abrir el buscador y, como tope, al escribir. */
    public const LIMITE = 30;

    /** Solo se mira la actividad de estos días: la consulta queda acotada aunque el negocio tenga años de ventas. */
    private const DIAS = 180;

    /**
     * Ids de clientes: los últimos a los que se vendió y luego los registrados más recientemente.
     *
     * @return Collection<int, string>
     */
    public static function clientes(string $empresaId): Collection
    {
        $ids = Comprobante::query()
            ->where('empresa_id', $empresaId)
            ->whereNotNull('cliente_id')
            ->where('fecha_emision', '>=', now()->subDays(self::DIAS)->toDateString())
            ->groupBy('cliente_id')
            ->orderByRaw('MAX(creado_en) DESC')
            ->limit(self::LIMITE)
            ->pluck('cliente_id');

        // los que ya no existen (eliminados) no ocupan lugar
        $ids = Cliente::query()->where('empresa_id', $empresaId)->whereIn('id', $ids)->pluck('id')
            ->sortBy(fn ($id) => $ids->search($id))->values();

        if ($ids->count() < self::LIMITE) {
            $ids = $ids->concat(
                Cliente::query()
                    ->where('empresa_id', $empresaId)
                    ->whereNotIn('id', $ids)
                    ->orderByDesc('creado_en')
                    ->orderBy('nombre')
                    ->limit(self::LIMITE - $ids->count())
                    ->pluck('id')
            );
        }

        return $ids->values();
    }

    /**
     * Ids de proveedores: los últimos a los que se compró y luego el resto por nombre.
     *
     * @return Collection<int, string>
     */
    public static function proveedores(string $empresaId): Collection
    {
        $ids = Compra::query()
            ->where('empresa_id', $empresaId)
            ->whereNotNull('proveedor_id')
            ->where('fecha', '>=', now()->subDays(self::DIAS)->toDateString())
            ->groupBy('proveedor_id')
            ->orderByRaw('MAX(creado_en) DESC')
            ->limit(self::LIMITE)
            ->pluck('proveedor_id');

        $ids = Proveedor::query()->where('empresa_id', $empresaId)->whereIn('id', $ids)->pluck('id')
            ->sortBy(fn ($id) => $ids->search($id))->values();

        if ($ids->count() < self::LIMITE) {
            $ids = $ids->concat(
                Proveedor::query()
                    ->where('empresa_id', $empresaId)
                    ->whereNotIn('id', $ids)
                    ->orderBy('razon_social')
                    ->limit(self::LIMITE - $ids->count())
                    ->pluck('id')
            );
        }

        return $ids->values();
    }

    /**
     * Deja los modelos en el orden de los ids.
     *
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Collection<int, T>  $modelos
     * @param  Collection<int, string>  $ids
     * @return Collection<int, T>
     */
    public static function ordenar(Collection $modelos, Collection $ids): Collection
    {
        $posicion = $ids->flip();

        return $modelos->sortBy(fn ($m) => $posicion[$m->getKey()] ?? PHP_INT_MAX)->values();
    }
}
