<?php

namespace App\Http\Controllers;

use App\Exceptions\ErrorDeNegocio;
use App\Http\Requests\ProductoRequest;
use App\Models\Auditoria;
use App\Models\Categoria;
use App\Models\Empresa;
use App\Models\Marca;
use App\Models\Producto;
use App\Models\ProductoGrupo;
use App\Models\ProductoPresentacion;
use App\Models\TipoAfectacionIgv;
use App\Models\UnidadMedida;
use App\Services\ImagenProductoService;
use App\Services\InventarioService;
use App\Services\UltimoCostoService;
use App\Support\Detracciones;
use App\Support\ExportadorExcel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class ProductoController extends Controller
{
    public function __construct(private readonly InventarioService $inventario) {}

    public function index(Request $request): Response
    {
        $empresaId = $request->user()->empresa_id;
        [$consulta, $filtros, $orden, $dir] = $this->consulta($request);

        $productos = $consulta->paginate(10)->withQueryString();

        // detracción: el código y el porcentaje de cada producto solo viajan si la empresa tiene la opción
        $conDetraccion = (bool) $request->user()->empresa->detraccion_activo;
        if (! $conDetraccion) {
            $productos->getCollection()->each->makeHidden(['detraccion_codigo', 'detraccion_porcentaje']);
        }

        // último costo de cada presentación, para ver la ganancia al editar (solo quien puede ver costos)
        if ($request->user()->can('stock.costos') && $productos->isNotEmpty()) {
            $costos = app(UltimoCostoService::class)->cargar($empresaId, $productos->getCollection()->modelKeys());
            $productos->getCollection()->each(fn ($p) => $p->presentaciones
                ->each(fn ($pres) => $pres->setAttribute('ultimo_costo', $costos->de($pres, 4))));
        }

        return Inertia::render('Productos/Index', [
            'productos' => $productos,
            'filtros' => $filtros,
            'orden' => ['columna' => $orden, 'dir' => $dir],
            'catalogos' => [
                'categorias' => Categoria::where('empresa_id', $empresaId)->orderBy('nombre')->get(['id', 'nombre']),
                'marcas' => Marca::where('empresa_id', $empresaId)->orderBy('nombre')->get(['id', 'nombre']),
                'unidades' => UnidadMedida::where('activo', true)->orderBy('descripcion_sunat')->get(['codigo', 'nombre', 'descripcion_sunat', 'permite_decimales']),
                // vista previa del codigo que tomara el proximo producto (se confirma al guardar)
                'siguienteCodigo' => Producto::siguienteCodigo($empresaId),
                'tiposAfectacion' => TipoAfectacionIgv::orderBy('codigo')->get(['codigo', 'nombre']),
                // modelos con variantes, para filtrar la lista (solo con el módulo encendido)
                'modelos' => $request->user()->empresa->variantes_activo
                    ? ProductoGrupo::where('empresa_id', $empresaId)->orderBy('nombre')->get(['id', 'nombre'])
                    : [],
                // tipos de detracción para el formulario (solo con la opción): [{ codigo, nombre, porcentaje, minimo }]
                ...($conDetraccion ? ['detracciones' => Detracciones::disponibles()] : []),
            ],
        ]);
    }

    /** La lista con sus filtros y orden (la comparten la pantalla y la exportacion). */
    private function consulta(Request $request): array
    {
        $filtros = $request->only(['buscar', 'categoria_id', 'estado']);

        // variantes de un modelo (módulo opcional): solo con un id bien formado, y salen en el orden de sus tallas
        $grupoId = $request->query('grupo_id');
        if (is_string($grupoId) && Str::isUuid($grupoId)) {
            $filtros['grupo_id'] = $grupoId;
        }

        // orden por columna (?orden=precio&dir=desc); por defecto, por nombre
        $orden = in_array($request->query('orden'), self::ORDENES, true) ? $request->query('orden') : 'producto';
        $dir = $request->query('dir') === 'desc' ? 'desc' : 'asc';

        $consulta = Producto::query()
            ->where('empresa_id', $request->user()->empresa_id)
            ->with([
                'categoria:id,nombre',
                'marca:id,nombre',
                'unidadBase:codigo,nombre',
                'grupo:id,nombre',
                'presentaciones' => fn ($q) => $q->orderByDesc('es_default')->orderBy('nombre'),
            ])
            // stock de la sucursal elegida en el selector (null = todas las que puede ver)
            ->withSum(['stock as stock_total' => fn ($q) => $q->when($this->sucursalesConsulta($request), fn ($w, $ids) => $w->whereIn('sucursal_id', $ids))], 'cantidad')
            ->when($filtros['buscar'] ?? null, fn ($q, $buscar) => $q->where(fn ($w) => $w
                ->where('nombre', 'ilike', "%{$buscar}%")
                ->orWhere('codigo_interno', 'ilike', "%{$buscar}%")))
            ->when($filtros['categoria_id'] ?? null, fn ($q, $categoria) => $q->where('categoria_id', $categoria))
            ->when($filtros['estado'] ?? null, fn ($q, $estado) => $q->where('activo', $estado === 'activo'))
            ->when($filtros['grupo_id'] ?? null, fn ($q, $grupo) => $q->where('grupo_id', $grupo)
                ->when($orden === 'producto', fn ($w) => $w->orderBy('variante_orden', $dir)))
            ->tap(fn ($q) => $this->ordenar($q, $orden, $dir));

        return [$consulta, $filtros, $orden, $dir];
    }

    /** Excel con los productos tal como se ven en la lista (mismos filtros y orden) y una hoja con todas las presentaciones. */
    public function exportar(Request $request)
    {
        [$consulta] = $this->consulta($request);
        $productos = $consulta->get();
        $principal = fn ($p) => $p->presentaciones->firstWhere('es_default', true) ?? $p->presentaciones->first();

        return (new ExportadorExcel)
            ->hoja(
                'Productos',
                'Productos',
                $productos->count().' productos · '.now()->format('d/m/Y H:i'),
                ['Código', 'Producto', 'Marca', 'Categoría', 'Unidad base', 'Presentación principal', 'Precio venta', 'Precio mayorista', 'Código de barras', 'Stock', 'Stock mínimo', 'Controla stock', 'Estado'],
                $productos->map(fn ($p) => [
                    $p->codigo_interno,
                    $p->nombre,
                    $p->marca?->nombre,
                    $p->categoria?->nombre,
                    $p->unidadBase?->nombre ?? $p->unidad_base_codigo,
                    $principal($p)?->nombre,
                    $principal($p) ? (float) $principal($p)->precio_venta : null,
                    $principal($p)?->precio_mayorista !== null ? (float) $principal($p)->precio_mayorista : null,
                    $principal($p)?->codigo_barras,
                    $p->controla_stock ? (float) ($p->stock_total ?? 0) : null,
                    (float) $p->stock_minimo,
                    (bool) $p->controla_stock,
                    $p->activo ? 'Activo' : 'Inactivo',
                ]),
            )
            ->hoja(
                'Presentaciones',
                'Presentaciones',
                'Todas las presentaciones de los productos exportados',
                ['Código', 'Producto', 'Presentación', 'Unidad', 'Equivalencia', 'Precio venta', 'Precio mayorista', 'Mayorista desde', 'Código de barras', 'Principal'],
                $productos->flatMap(fn ($p) => $p->presentaciones->map(fn ($pres) => [
                    $p->codigo_interno,
                    $p->nombre,
                    $pres->nombre,
                    trim((string) $pres->unidad_codigo),
                    (float) $pres->factor_conversion,
                    (float) $pres->precio_venta,
                    $pres->precio_mayorista !== null ? (float) $pres->precio_mayorista : null,
                    $pres->cantidad_mayorista !== null ? (float) $pres->cantidad_mayorista : null,
                    $pres->codigo_barras,
                    (bool) $pres->es_default,
                ])),
            )
            ->descargar('productos-'.now()->format('Ymd-Hi'));
    }

    /** Columnas por las que se puede ordenar la lista. */
    private const ORDENES = ['codigo', 'producto', 'categoria', 'unidad', 'precio', 'stock', 'estado'];

    private function ordenar($query, string $orden, string $dir): void
    {
        match ($orden) {
            'codigo' => $query->orderBy('codigo_interno', $dir),
            // sin categoria al final
            'categoria' => $query->orderByRaw('categoria_id IS NULL')
                ->orderBy(Categoria::select('nombre')->whereColumn('id', 'productos.categoria_id'), $dir),
            'unidad' => $query->orderBy(UnidadMedida::select('nombre')->whereColumn('codigo', 'productos.unidad_base_codigo'), $dir),
            // el precio que se muestra: el de la presentacion principal
            'precio' => $query->orderBy(
                ProductoPresentacion::select('precio_venta')->whereColumn('producto_id', 'productos.id')->orderByDesc('es_default')->orderBy('nombre')->limit(1),
                $dir,
            ),
            // los que no controlan stock (muestran "—") al final
            'stock' => $query->orderByRaw('controla_stock IS FALSE')->orderBy('stock_total', $dir),
            'estado' => $query->orderBy('activo', $dir === 'asc' ? 'desc' : 'asc'), // "Activo" primero en ascendente
            default => $query->orderBy('nombre', $dir),
        };

        $query->orderBy('nombre'); // desempate estable
    }

    public function store(ProductoRequest $request): RedirectResponse
    {
        $empresaId = $request->user()->empresa_id;

        // el codigo se calcula bajo lock: dos altas simultaneas no pueden tomar el mismo numero
        [$producto, $stockInicial] = Cache::lock("producto-codigo:{$empresaId}", 10)->block(5, function () use ($request, $empresaId) {
            // producto y stock inicial en una sola transaccion: si algo falla no queda nada a medias
            return DB::transaction(function () use ($request, $empresaId) {
                $producto = new Producto(['empresa_id' => $empresaId]);
                $producto->codigo_interno = Producto::siguienteCodigo($empresaId);
                $this->guardar($request, $producto);

                return [$producto, $this->cargarStockInicial($request, $producto)];
            });
        });

        $mensaje = "Producto {$producto->codigo_interno} creado.";
        if ($stockInicial > 0) {
            $mensaje = "Producto {$producto->codigo_interno} creado con stock inicial de {$this->numero($stockInicial)}.";
        }

        return back()->with('success', $mensaje);
    }

    /**
     * El stock con el que arranca un producto nuevo se escribe por presentacion ("2 cajas a S/ 30") y entra
     * como ajuste con una capa FIFO por presentacion, en unidades base, igual que en la importacion.
     * Devuelve el total que entro en unidades base (0 si no aplica).
     */
    private function cargarStockInicial(ProductoRequest $request, Producto $producto): float
    {
        $usuario = $request->user();
        $conStock = collect($request->validated('presentaciones'))->filter(fn ($p) => (float) ($p['stock_inicial'] ?? 0) > 0);

        // el formulario oculta los campos en estos casos; aqui solo se asegura
        if ($conStock->isEmpty() || ! $producto->controla_stock || ! $usuario->can('stock.ajustar')) {
            return 0;
        }

        $sucursalId = $this->sucursalElegida($request, 'sucursal_id');
        if (! $sucursalId) {
            return 0;
        }

        $total = 0.0;
        foreach ($conStock as $p) {
            $factor = (float) $p['factor_conversion'] ?: 1;
            $cantidad = round((float) $p['stock_inicial'] * $factor, 3);
            $costo = round((float) ($p['precio_compra'] ?? 0) / $factor, 6);

            $this->inventario->ingresarCapa($producto, $sucursalId, $cantidad, $costo);
            $this->inventario->incrementarStock($producto->empresa_id, $producto->id, $sucursalId, $cantidad);
            $this->inventario->registrarMovimiento(
                $producto->empresa_id, $sucursalId, $producto->id, 'ajuste', $cantidad, $costo, usuarioId: $usuario->id,
                observacion: 'Stock inicial al crear el producto: '.$this->numero((float) $p['stock_inicial']).' '.$p['nombre'],
            );
            $total += $cantidad;
        }

        return $total;
    }

    /** 24.000 → "24", 2.500 → "2.5" */
    private function numero(float $n): string
    {
        return rtrim(rtrim(number_format($n, 3, '.', ''), '0'), '.');
    }

    public function update(ProductoRequest $request, Producto $producto): RedirectResponse
    {
        abort_unless($producto->empresa_id === $request->user()->empresa_id, 403);

        try {
            $this->guardar($request, $producto);
        } catch (ErrorDeNegocio $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Producto actualizado.');
    }

    public function destroy(Request $request, Producto $producto): RedirectResponse
    {
        abort_unless($producto->empresa_id === $request->user()->empresa_id, 403);

        $producto->delete();

        return back()->with('success', 'Producto eliminado.');
    }

    private function guardar(ProductoRequest $request, Producto $producto): void
    {
        $datos = $request->safe()->except(['presentaciones', 'imagen', 'imagen_eliminar', 'sucursal_id', 'detraccion_codigo', 'detraccion_porcentaje']);
        // detracción: solo con la opción de la empresa y si el formulario la manda; si no, no se toca
        if (($detraccion = $request->detraccion()) !== null) {
            $datos = [...$datos, ...$detraccion];
        }

        // al crear, el codigo lo asigna store() (P0001...): se ignora lo que envie el formulario
        if (! $producto->exists || blank($datos['codigo_interno'] ?? null)) {
            unset($datos['codigo_interno']);
        }
        $datos['stock_minimo'] = $datos['stock_minimo'] ?? 0;
        // serie / IMEI: sin el módulo activo el campo no se toca (el producto conserva lo que tenía)
        $datos['controla_serie'] = $request->controlaSerie();
        // bolsa de plástico (ICBPER): solo con la opción de la empresa y si el formulario la manda; si no, no se toca
        if ($request->user()->empresa->icbper_activo && $request->has('es_bolsa_plastica')) {
            $datos['es_bolsa_plastica'] = $request->boolean('es_bolsa_plastica');
        } else {
            unset($datos['es_bolsa_plastica']);
        }

        // el Nuevo RUS no discrimina IGV: lo gravado se guarda como exonerado
        if ($request->user()->empresa->esRus() && ($datos['tipo_afectacion_codigo'] ?? null) === '10') {
            $datos['tipo_afectacion_codigo'] = Empresa::AFECTACION_RUS;
        }

        if ($request->hasFile('imagen')) {
            $nueva = app(ImagenProductoService::class)->guardar($request->file('imagen'), $producto->empresa_id);
            $this->eliminarImagenLocal($producto->imagen_url);
            $datos['imagen_url'] = $nueva;
        } elseif ($request->boolean('imagen_eliminar')) {
            $this->eliminarImagenLocal($producto->imagen_url);
            $datos['imagen_url'] = null;
        }
        $presentaciones = collect($request->validated('presentaciones'));

        // garantiza exactamente una presentacion por defecto
        if ($presentaciones->where('es_default', true)->count() !== 1) {
            $presentaciones = $presentaciones->values()->map(
                fn ($p, $i) => [...$p, 'es_default' => $i === 0]
            );
        }

        $preciosAntes = $producto->exists
            ? $producto->presentaciones()->pluck('precio_venta', 'id')
            : collect();

        // un almacenero mantiene el catalogo, pero los precios de lista los fija quien tiene el permiso
        if ($producto->exists && ! $request->user()->can('productos.precios')) {
            $mayoristasAntes = $producto->presentaciones()->pluck('precio_mayorista', 'id');
            $cambiaPrecios = $presentaciones->contains(fn ($p) => ($p['id'] ?? null)
                && $preciosAntes->has($p['id'])
                && (abs((float) $preciosAntes[$p['id']] - (float) $p['precio_venta']) >= 0.005
                    || abs((float) ($mayoristasAntes[$p['id']] ?? 0) - (float) ($p['precio_mayorista'] ?? 0)) >= 0.005));

            if ($cambiaPrecios) {
                throw new ErrorDeNegocio('Tu rol no puede cambiar precios de venta. Pide a un administrador que lo haga.');
            }
        }

        DB::transaction(function () use ($producto, $datos, $presentaciones) {
            $producto->fill($datos)->save();

            $idsEnviados = $presentaciones->pluck('id')->filter();
            $producto->presentaciones()->whereNotIn('id', $idsEnviados)->delete();

            foreach ($presentaciones as $datosPresentacion) {
                $producto->presentaciones()->updateOrCreate(
                    ['id' => $datosPresentacion['id'] ?? null],
                    [
                        // el stock inicial no es dato de la presentacion: lo carga cargarStockInicial()
                        ...collect($datosPresentacion)->except(['id', 'stock_inicial', 'precio_compra']),
                        'empresa_id' => $producto->empresa_id,
                        'activo' => true,
                    ]
                );
            }
        });

        // constancia de cambios de precio sobre presentaciones ya existentes
        $cambios = $presentaciones
            ->filter(fn ($p) => ($p['id'] ?? null)
                && $preciosAntes->has($p['id'])
                && abs((float) $preciosAntes[$p['id']] - (float) $p['precio_venta']) >= 0.005)
            ->map(fn ($p) => [
                'presentacion' => $p['nombre'],
                'de' => (float) $preciosAntes[$p['id']],
                'a' => (float) $p['precio_venta'],
            ])
            ->values();

        if ($cambios->isNotEmpty()) {
            Auditoria::registrar($request->user(), 'producto.precio_actualizado', 'producto', $producto->id, [
                'producto' => $producto->nombre,
                'cambios' => $cambios->all(),
            ]);
        }
    }

    /** Borra el archivo de imagen solo si fue subido a nuestro almacenamiento. */
    private function eliminarImagenLocal(?string $url): void
    {
        app(ImagenProductoService::class)->eliminar($url);
    }
}
