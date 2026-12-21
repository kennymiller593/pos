<?php

namespace App\Http\Controllers;

use App\Exceptions\ErrorDeNegocio;
use App\Models\Auditoria;
use App\Models\CapaCosto;
use App\Models\Producto;
use App\Models\Stock;
use App\Services\InventarioService;
use App\Services\UltimoCostoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * "Corregir stock y costo" desde Productos: para quien registró mal la cantidad o el costo de un producto.
 * En un solo paso deja el stock de una sucursal en la cantidad real y con el costo correcto: retira lo que
 * había (salida por corrección) y vuelve a ingresar lo real (entrada con su costo). Es el mismo ajuste de
 * Stock, en el kardex y en Auditoría; las ventas ya hechas conservan su costo.
 * No aplica a servicios ni a productos con lote, serie / IMEI o variantes: esos se corrigen desde Stock.
 */
class CorreccionStockController extends Controller
{
    public function __construct(private readonly InventarioService $inventario) {}

    /** Stock de cada sucursal a la que puede entrar y el costo actual por unidad base, para abrir la ventana. */
    public function mostrar(Request $request, Producto $producto): JsonResponse
    {
        $this->comprobar($request, $producto);

        $contexto = $this->contextoSucursal($request);
        $stocks = Stock::query()
            ->where('producto_id', $producto->id)
            ->whereIn('sucursal_id', $contexto->accesibles->pluck('id'))
            ->pluck('cantidad', 'sucursal_id');

        $presentacion = $producto->presentaciones()->orderByDesc('es_default')->orderBy('nombre')->first();
        $costo = $presentacion
            ? app(UltimoCostoService::class)->cargar($producto->empresa_id, [$producto->id])->de($presentacion, 6)
            : null;
        $factor = (float) ($presentacion?->factor_conversion ?: 1);

        return response()->json([
            'sucursales' => $contexto->accesibles->map(fn ($s) => [
                'id' => $s->id,
                'nombre' => $s->nombre,
                'stock' => round((float) ($stocks[$s->id] ?? 0), 3),
            ])->values(),
            'sucursal_id' => $this->sucursalElegida($request, 'sucursal_id'),
            'costo' => $costo === null ? null : round($costo / $factor, 4),
            'unidad' => $producto->unidadBase?->nombre ?? 'Unidad',
            'permite_fraccion' => (bool) $producto->permite_fraccion,
        ]);
    }

    public function guardar(Request $request, Producto $producto): JsonResponse
    {
        $usuario = $request->user();
        $this->comprobar($request, $producto);

        $datos = $request->validate([
            'sucursal_id' => ['required', 'uuid'],
            'stock_real' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'costo_unitario' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'motivo' => ['nullable', 'string', 'max:250'],
        ], [
            'stock_real.required' => 'Indica el stock real.',
            'stock_real.min' => 'El stock real no puede ser negativo.',
            'costo_unitario.required' => 'Indica el costo por unidad.',
            'costo_unitario.min' => 'El costo no puede ser negativo.',
            'motivo.max' => 'El motivo no debe pasar de 250 caracteres.',
        ]);

        if (! $this->contextoSucursal($request)->esAccesible($datos['sucursal_id'])) {
            abort(403);
        }

        $real = round((float) $datos['stock_real'], 3);
        $costo = round((float) $datos['costo_unitario'], 6);
        if (! $producto->permite_fraccion && fmod($real, 1) != 0) {
            return response()->json(['message' => 'Este producto no permite cantidades fraccionadas.'], 422);
        }
        $motivo = trim((string) ($datos['motivo'] ?? '')) ?: 'Corrección de stock y costo';
        $sucursalId = $datos['sucursal_id'];

        try {
            $antes = DB::transaction(function () use ($producto, $usuario, $sucursalId, $real, $costo, $motivo) {
                // la fila de stock bloqueada: ninguna venta se cuela mientras se corrige
                $stock = Stock::firstOrCreate(
                    ['producto_id' => $producto->id, 'sucursal_id' => $sucursalId],
                    ['empresa_id' => $producto->empresa_id, 'cantidad' => 0],
                );
                $stock = Stock::query()->whereKey($stock->getKey())->lockForUpdate()->first();
                $actual = round((float) $stock->cantidad, 3);

                // 1. retira lo que había: se vacían sus capas de costo (aunque no cuadren con el stock)
                $capas = CapaCosto::query()
                    ->where('producto_id', $producto->id)
                    ->where('sucursal_id', $sucursalId)
                    ->where('cantidad_restante', '>', 0)
                    ->lockForUpdate()
                    ->get();
                $enCapas = 0.0;
                $costoCapas = 0.0;
                foreach ($capas as $capa) {
                    $enCapas += (float) $capa->cantidad_restante;
                    $costoCapas += (float) $capa->cantidad_restante * (float) $capa->costo_unitario;
                    $capa->update(['cantidad_restante' => 0]);
                }
                if ($actual > 0) {
                    $this->inventario->registrarMovimiento(
                        $producto->empresa_id, $sucursalId, $producto->id, 'merma', $actual,
                        $enCapas > 0 ? $costoCapas / $enCapas : 0, usuarioId: $usuario->id, observacion: $motivo,
                    );
                }

                // 2. ingresa lo real con su costo (si el stock estaba en negativo, la entrada cubre también ese faltante)
                $entrada = round($real - min($actual, 0), 3);
                if ($real > 0) {
                    $this->inventario->ingresarCapa($producto, $sucursalId, $real, $costo);
                }
                if ($entrada > 0) {
                    $this->inventario->registrarMovimiento(
                        $producto->empresa_id, $sucursalId, $producto->id, 'ajuste', $entrada, $costo, usuarioId: $usuario->id, observacion: $motivo,
                    );
                }
                $stock->update(['cantidad' => $real]);

                return $actual;
            });
        } catch (ErrorDeNegocio $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'No se pudo corregir el stock. Intenta de nuevo.'], 500);
        }

        Auditoria::registrar($usuario, 'stock.corregido', 'producto', $producto->id, [
            'producto' => $producto->nombre,
            'stock_antes' => $antes,
            'stock_ahora' => $real,
            'costo_unitario' => $costo,
            'motivo' => $motivo,
        ]);

        return response()->json(['stock' => $real, 'costo' => $costo, 'antes' => $antes]);
    }

    private function comprobar(Request $request, Producto $producto): void
    {
        abort_unless($producto->empresa_id === $request->user()->empresa_id, 403);

        if (! $producto->controla_stock || $producto->controla_lote || $producto->controla_serie || $producto->grupo_id) {
            abort(422, 'Este producto se corrige desde Stock.');
        }
    }
}
