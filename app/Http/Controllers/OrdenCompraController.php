<?php

namespace App\Http\Controllers;

use App\Exceptions\ErrorDeNegocio;
use App\Http\Requests\OrdenCompraRequest;
use App\Jobs\EnviarOrdenCompraPorCorreo;
use App\Models\CompraDetalle;
use App\Models\OrdenCompra;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Services\OrdenCompraService;
use App\Services\TipoCambioService;
use App\Support\Moneda;
use App\Support\Recientes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Órdenes de compra y de servicio a proveedores (opción de la empresa; las rutas pasan por
 * el middleware ordenes_compra.activas). No mueven stock, caja ni deuda.
 */
class OrdenCompraController extends Controller
{
    public function __construct(private readonly OrdenCompraService $ordenes) {}

    public function index(Request $request): Response
    {
        $filtros = $request->validate([
            'buscar' => ['nullable', 'string', 'max:100'],
            'estado' => ['nullable', Rule::in(['emitida', 'convertida', 'anulada'])],
            'tipo' => ['nullable', Rule::in(OrdenCompra::TIPOS)],
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date'],
        ]);

        $buscar = trim((string) ($filtros['buscar'] ?? ''));
        $patron = '%'.addcslashes($buscar, '%_\\').'%';
        // el código completo (OC-2026-0003, os 2026 3, OC-3) busca esa orden exacta: tipo, año (si viene) y número
        $codigo = preg_match('/^(OC|OS)[\s-]*(?:(\d{4})[\s-]+)?(\d{1,6})$/i', $buscar, $partes) ? $partes : null;

        $ordenes = OrdenCompra::query()
            ->where('empresa_id', $request->user()->empresa_id)
            // la sucursal elegida en el selector (null = todas las que puede ver)
            ->when($this->sucursalesConsulta($request), fn ($q, $ids) => $q->whereIn('sucursal_id', $ids))
            ->with([
                'sucursal:id,nombre',
                'usuario:id,nombre_completo',
                'proveedor' => fn ($q) => $q->withTrashed()->select('id', 'email', 'telefono'),
                'detalles:id,orden_id,orden,producto_id,descripcion,codigo_proveedor,unidad,cantidad,precio_unitario,total',
                'compra:id,orden_compra_id,serie_numero,fecha,total',
            ])
            // por proveedor (razón social o RUC) o por número (OC-2026-0003, 0003 o 3)
            ->when($codigo, fn ($q) => $q
                ->where('tipo', strtoupper($codigo[1]) === 'OS' ? 'servicio' : 'compra')
                ->when($codigo[2] !== '', fn ($q) => $q->where('anio', (int) $codigo[2]))
                ->where('numero', (int) $codigo[3]))
            ->when($buscar !== '' && ! $codigo, fn ($q) => $q->where(fn ($q) => $q
                ->where('proveedor_razon_social', 'ilike', $patron)
                ->orWhere('proveedor_ruc', 'ilike', addcslashes($buscar, '%_\\').'%')
                ->when(preg_match('/(?<!\d)(\d{1,9})$/', $buscar, $m), fn ($q) => $q->orWhere('numero', (int) $m[1]))))
            ->when($filtros['estado'] ?? null, fn ($q, $estado) => $q->where('estado', $estado))
            ->when($filtros['tipo'] ?? null, fn ($q, $tipo) => $q->where('tipo', $tipo))
            ->when($filtros['desde'] ?? null, fn ($q, $desde) => $q->where('fecha_emision', '>=', $desde))
            ->when($filtros['hasta'] ?? null, fn ($q, $hasta) => $q->where('fecha_emision', '<=', $hasta))
            ->orderByDesc('fecha_emision')
            ->orderByDesc('creado_en')
            ->paginate(10)
            ->withQueryString()
            ->through(fn (OrdenCompra $o) => [
                'id' => $o->id,
                'codigo' => $o->codigo(),
                'tipo' => $o->tipo,
                'fecha_emision' => $o->fecha_emision->toDateString(),
                'fecha_entrega' => $o->fecha_entrega?->toDateString(),
                'estado' => $o->estado,
                'proveedor_razon_social' => $o->proveedor_razon_social,
                'proveedor_ruc' => $o->proveedor_ruc,
                'proveedor_email' => $o->proveedor?->email,
                'proveedor_telefono' => $o->proveedor?->telefono,
                'atencion' => $o->atencion,
                'referencia_proveedor' => $o->referencia_proveedor,
                'condicion_pago' => $o->condicion_pago,
                'observaciones' => $o->observaciones,
                'moneda' => $o->monedaCodigo(),
                'tipo_cambio' => (float) $o->tipo_cambio,
                'igv_modo' => $o->igv_modo,
                'subtotal' => (float) $o->subtotal,
                'igv' => (float) $o->igv,
                'total' => (float) $o->total,
                'usuario' => $o->usuario?->nombre_completo,
                'sucursal' => $o->sucursal?->nombre,
                'compra' => $o->compra ? [
                    'documento' => $o->compra->serie_numero,
                    'fecha' => $o->compra->fecha?->toDateString(),
                ] : null,
                'enlace_publico' => $o->estado === 'anulada' ? null : self::enlacePublico($o),
                'detalles' => $o->detalles->map(fn ($d) => [
                    'id' => $d->id,
                    'descripcion' => $d->descripcion,
                    'codigo_proveedor' => $d->codigo_proveedor,
                    'unidad' => $d->unidad,
                    'con_producto' => $d->producto_id !== null,
                    'cantidad' => (float) $d->cantidad,
                    'precio_unitario' => (float) $d->precio_unitario,
                    'total' => (float) $d->total,
                ]),
            ]);

        $empresa = $request->user()->empresa;

        return Inertia::render('OrdenesCompra/Index', [
            'ordenes' => $ordenes,
            'filtros' => [
                'buscar' => $buscar,
                'estado' => $filtros['estado'] ?? '',
                'tipo' => $filtros['tipo'] ?? '',
                'desde' => $filtros['desde'] ?? '',
                'hasta' => $filtros['hasta'] ?? '',
            ],
            'empresaNombre' => $empresa->nombre_comercial ?: $empresa->razon_social,
        ]);
    }

    public function crear(Request $request): Response
    {
        return $this->formulario($request, null);
    }

    public function editar(Request $request, OrdenCompra $orden): Response|RedirectResponse
    {
        $this->autorizar($request, $orden);

        if ($orden->estado !== 'emitida') {
            return redirect()->route('ordenes-compra.index')->with('error', $orden->estado === 'convertida'
                ? "La orden {$orden->codigo()} ya se convirtió en compra: no se puede editar."
                : "La orden {$orden->codigo()} está anulada: no se puede editar.");
        }

        return $this->formulario($request, $orden->load(['detalles', 'proveedor' => fn ($q) => $q->withTrashed()]));
    }

    public function store(OrdenCompraRequest $request): RedirectResponse
    {
        return $this->guardar($request, null);
    }

    public function update(OrdenCompraRequest $request, OrdenCompra $orden): RedirectResponse
    {
        $this->autorizar($request, $orden);

        return $this->guardar($request, $orden);
    }

    public function anular(Request $request, OrdenCompra $orden): RedirectResponse
    {
        $this->autorizar($request, $orden);

        try {
            $this->ordenes->anular($orden, $request->user());
        } catch (ErrorDeNegocio $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Orden {$orden->codigo()} anulada.");
    }

    public function pdf(Request $request, OrdenCompra $orden)
    {
        $this->autorizar($request, $orden);

        return $this->ordenes->pdf($orden)->inline("{$orden->codigo()}.pdf");
    }

    /** PDF para el proveedor (enlace firmado que se envía por WhatsApp). */
    public function publico(OrdenCompra $orden)
    {
        return $this->ordenes->pdf($orden)->inline("{$orden->codigo()}.pdf");
    }

    /** Enlace firmado de 30 días al PDF de la orden. */
    public static function enlacePublico(OrdenCompra $orden): string
    {
        return URL::temporarySignedRoute('ordenes-compra.publico', now()->addDays(30), ['orden' => $orden->id]);
    }

    /** Manda la orden en PDF al correo indicado; opcionalmente lo guarda en la ficha del proveedor. */
    public function correo(Request $request, OrdenCompra $orden): RedirectResponse
    {
        $this->autorizar($request, $orden);

        if ($orden->estado === 'anulada') {
            return back()->with('error', "La orden {$orden->codigo()} está anulada: no se envía.");
        }

        $datos = $request->validate([
            'email' => ['required', 'email', 'max:150'],
            'guardar_en_proveedor' => ['nullable', 'boolean'],
        ], [
            'email.required' => 'Escribe el correo del proveedor.',
            'email.email' => 'El correo no es válido.',
            'email.max' => 'El correo no debe pasar de 150 caracteres.',
        ]);

        $proveedor = Proveedor::withTrashed()->where('empresa_id', $orden->empresa_id)->find($orden->proveedor_id);
        if ($request->boolean('guardar_en_proveedor') && $proveedor && ! $proveedor->trashed() && blank($proveedor->email)) {
            $proveedor->update(['email' => $datos['email']]);
        }

        // el PDF y el SMTP tardan: se hace después de responder
        EnviarOrdenCompraPorCorreo::dispatchAfterResponse($orden->id, $datos['email']);

        return back()->with('success', "La orden {$orden->codigo()} se está enviando a {$datos['email']}.");
    }

    /** Proveedores para el buscador del formulario, con lo que la orden les copia. */
    public function proveedores(Request $request): JsonResponse
    {
        $buscar = trim((string) $request->query('buscar'));

        if ($buscar === '') {
            // al hacer clic en el buscador, sin escribir: los proveedores recientes
            if (! $request->boolean('recientes')) {
                return response()->json([]);
            }

            $ids = Recientes::proveedores($request->user()->empresa_id);

            return response()->json(Recientes::ordenar(
                Proveedor::query()->where('empresa_id', $request->user()->empresa_id)->whereIn('id', $ids)
                    ->get(['id', 'razon_social', 'ruc', 'contacto', 'telefono', 'direccion', 'email']),
                $ids,
            )->map(fn (Proveedor $p) => self::proveedorParaPantalla($p)));
        }

        $patron = '%'.addcslashes($buscar, '%_\\').'%';

        return response()->json(
            Proveedor::query()
                ->where('empresa_id', $request->user()->empresa_id)
                ->where(fn ($q) => $q
                    ->where('razon_social', 'ilike', $patron)
                    ->orWhere('ruc', 'ilike', addcslashes($buscar, '%_\\').'%'))
                ->orderBy('razon_social')
                ->limit(Recientes::LIMITE)
                ->get(['id', 'razon_social', 'ruc', 'contacto', 'telefono', 'direccion', 'email'])
                ->map(fn (Proveedor $p) => self::proveedorParaPantalla($p))
        );
    }

    private function guardar(OrdenCompraRequest $request, ?OrdenCompra $orden): RedirectResponse
    {
        $usuario = $request->user();
        $datos = $request->validated();
        // validated() arma las líneas campo por campo: si a la primera le falta un campo opcional (una línea libre
        // no lleva presentacion_id), puede quedar después de la segunda. Se devuelve el orden en que se escribieron
        ksort($datos['items']);
        $datos['items'] = array_values($datos['items']);

        $sucursalId = $orden?->sucursal_id ?? $this->sucursalDeTrabajo($request) ?? $this->sucursalPorDefecto($request);
        if (! $sucursalId) {
            return back()->with('error', 'No tienes una sucursal asignada.');
        }

        try {
            $guardada = $this->ordenes->guardar($usuario, $sucursalId, $datos, $orden);
        } catch (ErrorDeNegocio $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', 'No se pudo guardar la orden. Intenta de nuevo.');
        }

        $total = Moneda::formato($guardada->total, $guardada->moneda);

        return redirect()->route('ordenes-compra.index')
            ->with('success', $orden
                ? "Orden {$guardada->codigo()} actualizada ({$total})."
                : "Orden {$guardada->codigo()} emitida por {$total}. Ya puedes enviarla a tu proveedor.");
    }

    /** Formulario de crear o editar: catálogo, proveedor, condiciones y lo que se propone por defecto. */
    private function formulario(Request $request, ?OrdenCompra $orden): Response
    {
        $usuario = $request->user();
        $empresa = $usuario->empresa;
        $empresaId = $empresa->id;
        $verCostos = $usuario->can('stock.costos');

        $productos = Producto::query()
            ->where('empresa_id', $empresaId)
            ->where('activo', true)
            ->with(['presentaciones' => fn ($q) => $q->where('activo', true)->orderByDesc('es_default')->orderBy('nombre')])
            ->orderBy('nombre')
            ->get(['id', 'nombre', 'codigo_interno', 'permite_fraccion', 'controla_stock', 'imagen_url', 'unidad_base_codigo'])
            ->filter(fn ($p) => $p->presentaciones->isNotEmpty())
            ->values();

        // último costo pagado por presentación (con IGV, en soles): de referencia para el precio de la orden
        $ultimoCosto = $verCostos
            ? CompraDetalle::query()
                ->join('compras', 'compras.id', '=', 'compra_detalles.compra_id')
                ->where('compras.empresa_id', $empresaId)
                ->where('compras.estado', 'registrada')
                ->whereNotNull('compra_detalles.presentacion_id')
                ->selectRaw('DISTINCT ON (compra_detalles.presentacion_id) compra_detalles.presentacion_id, compra_detalles.costo_unitario')
                ->orderBy('compra_detalles.presentacion_id')->orderByDesc('compras.fecha')->orderByDesc('compras.creado_en')
                ->toBase()->get()->pluck('costo_unitario', 'presentacion_id')
            : collect();

        // lo que se propone en "Facturar a" y "Enviar a": los datos de la empresa y de la sucursal que emite
        $sucursalId = $orden?->sucursal_id ?? $this->sucursalDeTrabajo($request) ?? $this->sucursalPorDefecto($request);
        $sucursal = $sucursalId ? $empresa->sucursales()->find($sucursalId, ['id', 'nombre', 'direccion', 'telefono']) : null;
        $facturarA = collect([$empresa->razon_social, 'RUC '.$empresa->ruc, $sucursal?->direccion])->filter()->implode(' · ');
        $enviarA = collect([$sucursal?->direccion, filled($sucursal?->telefono) ? 'Tel. '.$sucursal->telefono : null])->filter()->implode(' · ');

        $tipo = in_array($request->query('tipo'), OrdenCompra::TIPOS, true) ? $request->query('tipo') : 'compra';

        return Inertia::render('OrdenesCompra/Formulario', [
            'productos' => $productos->map(fn ($p) => [
                'id' => $p->id,
                'nombre' => $p->nombre,
                'codigo_interno' => $p->codigo_interno,
                'permite_fraccion' => $p->permite_fraccion,
                'controla_stock' => $p->controla_stock,
                'imagen_url' => $p->imagen_url,
                'presentaciones' => $p->presentaciones->map(fn ($pres) => [
                    'id' => $pres->id,
                    'nombre' => $pres->nombre,
                    'es_default' => $pres->es_default,
                    'codigo_barras' => $pres->codigo_barras,
                    'unidad' => OrdenCompraService::unidadVisible(trim((string) $pres->unidad_codigo) ?: $p->unidad_base_codigo),
                    'ultimo_costo' => isset($ultimoCosto[$pres->id]) ? (float) $ultimoCosto[$pres->id] : null,
                ]),
            ]),
            // tipo de cambio de hoy (null = no se pudo obtener; se escribe a mano). En la orden es solo referencial
            'tipoCambio' => app(TipoCambioService::class)->delDia(),
            'tasaIgv' => OrdenCompra::TASA_IGV * 100,
            'propuestas' => ['facturar_a' => $facturarA, 'enviar_a' => $enviarA],
            'orden' => $orden ? ['id' => $orden->id, 'codigo' => $orden->codigo(), 'tipo' => $orden->tipo] : null,
            'inicial' => $orden ? [
                'tipo' => $orden->tipo,
                'proveedor' => $orden->proveedor ? self::proveedorParaPantalla($orden->proveedor) : null,
                'fecha_emision' => $orden->fecha_emision->toDateString(),
                'fecha_entrega' => $orden->fecha_entrega?->toDateString(),
                'moneda' => $orden->monedaCodigo(),
                'tipo_cambio' => (float) $orden->tipo_cambio,
                'igv_modo' => $orden->igv_modo,
                'atencion' => $orden->atencion,
                'referencia_proveedor' => $orden->referencia_proveedor,
                'facturar_a' => $orden->facturar_a,
                'enviar_a' => $orden->enviar_a,
                'contacto_recepcion' => $orden->contacto_recepcion,
                'condicion_pago' => $orden->condicion_pago,
                'observaciones' => $orden->observaciones,
                'items' => $orden->detalles->map(fn ($d) => [
                    'presentacion_id' => $d->presentacion_id,
                    'descripcion' => $d->descripcion,
                    'codigo_proveedor' => $d->codigo_proveedor,
                    'unidad' => $d->unidad,
                    'cantidad' => (float) $d->cantidad,
                    'precio_unitario' => (float) $d->precio_unitario,
                ]),
            ] : ['tipo' => $tipo],
        ]);
    }

    private static function proveedorParaPantalla(Proveedor $p): array
    {
        return [
            'id' => $p->id,
            'razon_social' => $p->razon_social,
            'ruc' => filled($p->ruc) ? trim((string) $p->ruc) : null,
            'contacto' => $p->contacto,
            'telefono' => $p->telefono,
            'direccion' => $p->direccion,
            'email' => $p->email,
        ];
    }

    /** De la empresa y de una sucursal que el usuario puede ver. */
    private function autorizar(Request $request, OrdenCompra $orden): void
    {
        abort_unless($orden->empresa_id === $request->user()->empresa_id, 403);

        // null = puede ver todas las sucursales de la empresa
        $permitidas = $this->contextoSucursal($request)->permitidas;
        abort_unless($permitidas === null || in_array($orden->sucursal_id, $permitidas, true), 403);
    }
}
