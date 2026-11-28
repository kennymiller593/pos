<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Models\Producto;
use App\Models\ProductoPresentacion;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * API de solo lectura para VentaBot (bot de ventas por WhatsApp): importa el catálogo de la empresa del
 * token y lo mantiene sincronizado. Expone únicamente lo que el cliente final puede ver: nada de costos,
 * proveedores, stock ni precios por sucursal. El contrato lo consume otro proyecto: no cambiar nombres
 * ni formas de los campos sin coordinarlo.
 */
class VentabotController extends Controller
{
    /** Todo el sistema vende en soles: los comprobantes se emiten con moneda fija (VentaService). No hay moneda por empresa. */
    public const MONEDA = 'PEN';

    public const POR_PAGINA = 100;

    public const POR_PAGINA_MAXIMO = 200;

    public function ping(Request $request): JsonResponse
    {
        $empresa = $this->empresa($request);

        return response()->json(['ok' => true, 'empresa' => $empresa->nombre_comercial ?: $empresa->razon_social]);
    }

    public function productos(Request $request): JsonResponse
    {
        $empresa = $this->empresa($request);

        $pagina = $this->entero($request, 'pagina', 1, 1, null);
        if ($pagina instanceof JsonResponse) {
            return $pagina;
        }

        $porPagina = $this->entero($request, 'por_pagina', self::POR_PAGINA, 1, self::POR_PAGINA_MAXIMO);
        if ($porPagina instanceof JsonResponse) {
            return $porPagina;
        }

        $desde = $this->fecha($request, 'modificado_desde');
        if ($desde instanceof JsonResponse) {
            return $desde;
        }

        // los eliminados (borrado lógico) no salen; un cambio de presentación ya movió productos.actualizado_en (SQL 047)
        $consulta = Producto::query()
            ->where('empresa_id', $empresa->id)
            // la fecha viaja a la BD con su desfase escrito: sin él se leería en la zona de la sesión de Postgres
            ->when($desde, fn ($q) => $q->where('actualizado_en', '>=', $desde->utc()->format('Y-m-d H:i:s.uP')));

        $total = (clone $consulta)->count();

        $productos = $consulta
            ->with([
                'categoria:id,nombre',
                'marca:id,nombre',
                'grupo:id,nombre',
                'presentaciones' => fn ($q) => $q->where('activo', true)->orderByDesc('es_default')->orderBy('nombre')->orderBy('id'),
            ])
            ->orderBy('id')
            ->forPage($pagina, $porPagina)
            ->get();

        return response()->json([
            'ok' => true,
            'moneda' => self::MONEDA,
            'productos' => $productos->map(fn (Producto $p) => $this->producto($p))->all(),
            'paginacion' => [
                'pagina' => $pagina,
                'por_pagina' => $porPagina,
                'total' => $total,
                'hay_mas' => $pagina * $porPagina < $total,
            ],
            // los precios salen siempre con decimales (35.0, no 35): quien consume los lee como número decimal
        ], 200, [], JSON_PRESERVE_ZERO_FRACTION);
    }

    /** Lista blanca de campos: lo que no está aquí no sale, aunque el modelo gane columnas. */
    private function producto(Producto $p): array
    {
        $porDefecto = $p->presentaciones->firstWhere('es_default', true);
        $atributos = is_array($p->atributos) && ! array_is_list($p->atributos) ? $p->atributos : [];

        return [
            'id' => (string) $p->id,
            'codigo' => filled($p->codigo_interno) ? $p->codigo_interno : null,
            'nombre' => $p->nombre,
            'descripcion' => filled($p->descripcion) ? $p->descripcion : null,
            'categoria' => $p->categoria?->nombre,
            'marca' => $p->marca?->nombre,
            'imagen_url' => $this->urlAbsoluta($p->imagen_url),
            'activo' => (bool) $p->activo,
            'precio' => $porDefecto ? (float) $porDefecto->precio_venta : null,
            'presentaciones' => $p->presentaciones->map(fn (ProductoPresentacion $pr) => [
                'nombre' => $pr->nombre,
                'unidad' => $pr->unidad_codigo,
                'precio' => (float) $pr->precio_venta,
                'precio_mayorista' => $pr->precio_mayorista !== null ? (float) $pr->precio_mayorista : null,
                'cantidad_mayorista' => $pr->cantidad_mayorista !== null ? (float) $pr->cantidad_mayorista : null,
                'es_default' => (bool) $pr->es_default,
            ])->all(),
            // objeto etiqueta → valor; vacío sale como {} y no como []
            'atributos' => $atributos === [] ? (object) [] : array_map(fn ($v) => is_scalar($v) ? (string) $v : null, $atributos),
            'grupo' => $p->grupo?->nombre,
            'actualizado_en' => $p->actualizado_en?->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    /**
     * Las fotos se guardan como "/storage/productos/x.webp" (disco local) o ya completas (bucket en la nube).
     * WhatsApp las descarga desde fuera: siempre sale la dirección completa, con el dominio del sistema.
     */
    private function urlAbsoluta(?string $ruta): ?string
    {
        if (blank($ruta)) {
            return null;
        }

        if (Str::startsWith($ruta, ['http://', 'https://'])) {
            return $ruta;
        }

        return rtrim((string) config('app.url'), '/').'/'.ltrim($ruta, '/');
    }

    private function empresa(Request $request): Empresa
    {
        return $request->attributes->get('empresa_api');
    }

    /** Entero dentro de un rango, o la respuesta 422 que dice qué parámetro está mal. */
    private function entero(Request $request, string $nombre, int $porDefecto, int $minimo, ?int $maximo): int|JsonResponse
    {
        $valor = $request->query($nombre);

        if ($valor === null || $valor === '') {
            return $porDefecto;
        }

        if (! is_string($valor) || ! ctype_digit($valor) || strlen($valor) > 9) {
            return $this->error("El parámetro {$nombre} debe ser un número entero.");
        }

        $entero = (int) $valor;

        if ($entero < $minimo) {
            return $this->error("El parámetro {$nombre} debe ser {$minimo} o más.");
        }

        if ($maximo !== null && $entero > $maximo) {
            return $this->error("El parámetro {$nombre} no puede pasar de {$maximo}.");
        }

        return $entero;
    }

    /** Fecha ISO 8601 ("2026-11-28T15:30:00Z", con desfase "-05:00" o solo "2026-11-28"); sin zona se toma como UTC. */
    private function fecha(Request $request, string $nombre): CarbonImmutable|JsonResponse|null
    {
        $valor = $request->query($nombre);

        if ($valor === null || $valor === '') {
            return null;
        }

        $mal = "El parámetro {$nombre} debe ser una fecha ISO 8601, por ejemplo 2026-11-28T15:30:00Z.";

        if (! is_string($valor)) {
            return $this->error($mal);
        }

        // un "+" sin codificar en la URL llega como espacio: "…T15:30:00 00:00" vuelve a ser "…+00:00"
        $valor = preg_replace('/ (\d{2}:?\d{2})$/', '+$1', trim($valor));

        if (! preg_match('/^\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:?\d{2})?)?$/i', $valor)) {
            return $this->error($mal);
        }

        // "2026-02-31" pasa el formato pero no existe: Carbon la correría al 3 de marzo
        if (! checkdate((int) substr($valor, 5, 2), (int) substr($valor, 8, 2), (int) substr($valor, 0, 4))) {
            return $this->error($mal);
        }

        try {
            return CarbonImmutable::parse($valor, 'UTC');
        } catch (\Throwable) {
            return $this->error($mal);
        }
    }

    private function error(string $mensaje): JsonResponse
    {
        return response()->json(['ok' => false, 'mensaje' => $mensaje], 422);
    }
}
