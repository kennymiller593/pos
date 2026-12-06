<?php

namespace App\Http\Controllers;

use App\Exceptions\ErrorDeNegocio;
use App\Models\AperturaCaja;
use App\Models\Auditoria;
use App\Models\Compra;
use App\Models\CompraDetalle;
use App\Models\CuentaPorPagar;
use App\Models\Lote;
use App\Models\MedioPago;
use App\Models\OrdenCompra;
use App\Models\PagoProveedor;
use App\Models\Producto;
use App\Models\ProductoPresentacion;
use App\Models\Proveedor;
use App\Models\Sucursal;
use App\Models\TipoAfectacionIgv;
use App\Models\TipoComprobante;
use App\Services\BusquedaProductos;
use App\Services\CajaService;
use App\Services\CompraService;
use App\Services\InventarioService;
use App\Services\OrdenCompraService;
use App\Services\SerieService;
use App\Services\TipoCambioService;
use App\Services\VarianteService;
use App\Support\Moneda;
use Barryvdh\Snappy\Facades\SnappyPdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CompraController extends Controller
{
    /** Tasa del IGV con la que la pantalla propone la base y el IGV de una compra (los costos se escriben con IGV). */
    private const IGV = 0.18;

    /** Datos para el contador que guarda una compra cuando la empresa tiene la opción encendida. */
    private const CAMPOS_DESGLOSE = ['total_gravado', 'total_igv', 'total_no_gravado'];

    public function __construct(
        private readonly InventarioService $inventario,
        private readonly CompraService $comprasService,
        private readonly BusquedaProductos $busqueda,
        private readonly CajaService $caja,
        private readonly SerieService $series,
    ) {}

    public function index(Request $request): Response
    {
        $empresaId = $request->user()->empresa_id;

        // filtros: rango de fechas de la compra (AAAA-MM-DD) y proveedor; un valor mal formado se ignora
        $filtros = [];
        foreach (['desde', 'hasta'] as $campo) {
            $valor = (string) $request->query($campo);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor) && strtotime($valor)) {
                $filtros[$campo] = $valor;
            }
        }
        if (Str::isUuid((string) $request->query('proveedor'))) {
            $filtros['proveedor'] = $request->query('proveedor');
        }
        $buscar = Str::limit(trim((string) $request->query('buscar')), 60, '');
        if ($buscar !== '') {
            $filtros['buscar'] = $buscar;
        }

        // buscar: un producto (como en la tienda: sin tildes, por palabras, código o código de barras), un lote o el N° del comprobante
        $productosBuscados = [];
        $patron = '%'.addcslashes(mb_strtolower($buscar), '%_\\').'%';
        if ($buscar !== '' && ($palabras = BusquedaProductos::palabras($buscar)) !== []) {
            $productosBuscados = $this->busqueda->aplicar(Producto::withTrashed()->where('productos.empresa_id', $empresaId), $palabras)
                ->limit(500)->toBase()->pluck('productos.id')->all();
        }

        $compras = Compra::query()
            ->where('empresa_id', $empresaId)
            // la sucursal elegida en el selector (null = todas las que puede ver)
            ->when($this->sucursalesConsulta($request), fn ($q, $ids) => $q->whereIn('sucursal_id', $ids))
            ->when($filtros['desde'] ?? null, fn ($q, $desde) => $q->whereDate('fecha', '>=', $desde))
            ->when($filtros['hasta'] ?? null, fn ($q, $hasta) => $q->whereDate('fecha', '<=', $hasta))
            ->when($filtros['proveedor'] ?? null, fn ($q, $proveedor) => $q->where('proveedor_id', $proveedor))
            ->when($buscar !== '', fn ($q) => $q->where(fn ($w) => $w
                ->whereHas('detalles', fn ($d) => $d->whereIn('producto_id', $productosBuscados))
                ->orWhereHas('detalles.lote', fn ($l) => $l->whereRaw('lower(numero_lote) LIKE ?', [$patron]))
                ->orWhereRaw('lower(serie_numero) LIKE ?', [$patron])))
            ->with([
                'proveedor' => fn ($q) => $q->withTrashed()->select('id', 'razon_social'),
                'sucursal:id,nombre',
                'usuario:id,nombre_completo',
                'anuladaPor:id,nombre_completo',
                'detalles:id,compra_id,producto_id,presentacion_id,lote_id,cantidad,costo_unitario,total',
                'detalles.producto' => fn ($q) => $q->withTrashed()->select('id', 'nombre'),
                'detalles.presentacion:id,nombre',
                'detalles.lote:id,numero_lote',
            ])
            ->latest('creado_en')
            ->paginate(10)
            ->withQueryString();

        // las líneas que coinciden con lo buscado se muestran en el listado sin abrir la compra
        if ($buscar !== '') {
            $loteBuscado = mb_strtolower($buscar);
            foreach ($compras as $compra) {
                foreach ($compra->detalles as $detalle) {
                    $detalle->setAttribute('coincide', in_array($detalle->producto_id, $productosBuscados, true)
                        || ($detalle->lote && str_contains(mb_strtolower($detalle->lote->numero_lote), $loteBuscado)));
                }
            }
        }

        // proveedores de la empresa para el filtro (los eliminados siguen si tienen compras, para poder filtrarlas)
        $proveedores = Proveedor::query()
            ->withTrashed()
            ->where('empresa_id', $empresaId)
            ->where(fn ($q) => $q->whereNull(Proveedor::DELETED_AT)->orWhereHas('compras'))
            ->orderBy('razon_social')
            ->get(['id', 'razon_social']);

        return Inertia::render('Compras/Index', [
            'compras' => $compras,
            'filtros' => $filtros,
            'proveedores' => $proveedores,
        ]);
    }

    public function pdf(Request $request, Compra $compra)
    {
        abort_unless($compra->empresa_id === $request->user()->empresa_id, 403);

        $compra->load([
            'proveedor' => fn ($q) => $q->withTrashed(),
            'usuario:id,nombre_completo',
            'sucursal:id,nombre',
            'detalles.producto' => fn ($q) => $q->withTrashed()->select('id', 'nombre'),
            'detalles.presentacion:id,nombre',
        ]);

        $nombre = 'compra-'.$compra->fecha->format('Y-m-d').'-'.substr($compra->id, -6).'.pdf';

        return SnappyPdf::loadView('pdf.compra', [
            'compra' => $compra,
            'empresa' => $request->user()->empresa,
        ])
            ->setOption('encoding', 'utf-8')
            ->setOption('page-size', 'A4')
            ->download($nombre);
    }

    public function crear(Request $request): Response|RedirectResponse
    {
        $empresaId = $request->user()->empresa_id;

        // convertir una orden de compra en compra (solo con la opción de la empresa): precarga proveedor y líneas.
        // Sin la opción, ?orden= ni se mira y la pantalla es la de siempre
        $orden = null;
        if ($request->user()->empresa->ordenes_compra_activo && $request->filled('orden')) {
            $orden = $request->user()->can('ordenes_compra.gestionar')
                ? app(OrdenCompraService::class)->paraConvertir($empresaId, (string) $request->query('orden'), $this->contextoSucursal($request)->permitidas)
                : null;

            if (! $orden) {
                return redirect()->route('ordenes-compra.index')->with('error', 'Esa orden ya se convirtió en compra, se anuló o no la puedes convertir.');
            }
        }
        // opción de la empresa: pedir base, IGV y no gravado de la compra (datos para el contador)
        $contable = (bool) $request->user()->empresa->compras_contable_activo;
        $afectacionesGravadas = $contable
            ? TipoAfectacionIgv::where('afecto', true)->pluck('codigo')->map(fn ($codigo) => trim((string) $codigo))->all()
            : [];

        $productos = Producto::query()
            ->where('empresa_id', $empresaId)
            ->where('activo', true)
            ->with(['presentaciones' => fn ($q) => $q->where('activo', true)->orderByDesc('es_default')->orderBy('nombre')])
            ->orderBy('nombre')
            ->get(['id', 'nombre', 'codigo_interno', 'controla_stock', 'controla_lote', 'controla_serie', 'permite_fraccion', 'imagen_url', 'grupo_id', 'atributos', 'variante_orden', ...($contable ? ['tipo_afectacion_codigo'] : [])])
            ->filter(fn ($p) => $p->presentaciones->isNotEmpty())
            ->values();

        // variantes (tallas y colores): los modelos de esos productos, para comprar con la matriz de cantidades
        $modelos = VarianteService::modelosDe($request->user()->empresa, $productos);

        // el último costo pagado por cada presentación (de la compra más reciente): sale de referencia al agregar el producto
        $ultimoCosto = CompraDetalle::query()
            ->join('compras', 'compras.id', '=', 'compra_detalles.compra_id')
            ->where('compras.empresa_id', $empresaId)
            ->where('compras.estado', 'registrada')
            ->whereNotNull('compra_detalles.presentacion_id')
            ->selectRaw('DISTINCT ON (compra_detalles.presentacion_id) compra_detalles.presentacion_id, compra_detalles.costo_unitario')
            ->orderBy('compra_detalles.presentacion_id')->orderByDesc('compras.fecha')->orderByDesc('compras.creado_en')
            ->toBase()->get()->pluck('costo_unitario', 'presentacion_id');

        // sin compras (stock inicial, ajuste de entrada, migración): el costo de la última capa de inventario,
        // por unidad base; se lleva a la presentación con su factor
        $costoCapa = DB::table('capas_costo')
            ->where('empresa_id', $empresaId)
            ->selectRaw('DISTINCT ON (producto_id) producto_id, costo_unitario')
            ->orderBy('producto_id')->orderByDesc('fecha_ingreso')->orderByDesc('id')
            ->get()->pluck('costo_unitario', 'producto_id');

        // lotes vigentes de cada producto ya registrados en cualquier sucursal (los más recientes primero):
        // la misma mercadería repartida entre tiendas trae el mismo lote, así no se escribe dos veces
        $lotesRecientes = Lote::query()
            ->join('sucursales', 'sucursales.id', '=', 'lotes.sucursal_id')
            ->where('lotes.empresa_id', $empresaId)
            ->whereIn('lotes.producto_id', $productos->where('controla_lote', true)->pluck('id'))
            ->where(fn ($q) => $q->whereNull('lotes.fecha_vencimiento')->orWhere('lotes.fecha_vencimiento', '>=', now()->toDateString()))
            ->orderByDesc('lotes.id') // uuid v7: el más nuevo primero
            ->get(['lotes.producto_id', 'lotes.numero_lote', 'lotes.fecha_vencimiento', 'sucursales.nombre as sucursal'])
            ->groupBy('producto_id')
            ->map(fn ($lotes) => $lotes
                ->unique(fn ($l) => mb_strtoupper(trim($l->numero_lote)).'|'.$l->fecha_vencimiento?->toDateString())
                ->take(3)
                ->map(fn ($l) => ['numero' => $l->numero_lote, 'vence' => $l->fecha_vencimiento?->toDateString(), 'sucursal' => $l->sucursal])
                ->values());

        return Inertia::render('Compras/Crear', [
            'productos' => $productos->map(fn ($p) => [
                'id' => $p->id,
                'nombre' => $p->nombre,
                'codigo_interno' => $p->codigo_interno,
                'controla_stock' => $p->controla_stock,
                'controla_lote' => $p->controla_lote,
                // cada unidad se registra con su serie / IMEI al comprar
                'controla_serie' => (bool) $p->controla_serie,
                'permite_fraccion' => $p->permite_fraccion,
                'imagen_url' => $p->imagen_url,
                'lotes_recientes' => $lotesRecientes[$p->id] ?? [],
                // solo en variantes de un modelo: grupo_id, grupo, atributos y variante_orden
                ...VarianteService::camposDeVariante($p, $modelos),
                // solo con los datos para el contador: si el producto lleva IGV, para proponer la base y el IGV de la compra
                ...($contable ? ['gravado' => in_array(trim((string) $p->tipo_afectacion_codigo), $afectacionesGravadas, true)] : []),
                'presentaciones' => $p->presentaciones->map(fn ($pres) => [
                    'id' => $pres->id,
                    'nombre' => $pres->nombre,
                    'factor_conversion' => (float) $pres->factor_conversion,
                    'es_default' => $pres->es_default,
                    'codigo_barras' => $pres->codigo_barras,
                    'ultimo_costo' => match (true) {
                        isset($ultimoCosto[$pres->id]) => (float) $ultimoCosto[$pres->id],
                        isset($costoCapa[$p->id]) => round((float) $costoCapa[$p->id] * (float) $pres->factor_conversion, 2),
                        default => null,
                    },
                ]),
            ]),
            'tiposComprobante' => TipoComprobante::whereIn('codigo', ['01', '03', '00'])->orderBy('codigo')->get(['codigo', 'nombre']),
            // la compra al contado puede descontarse de la caja abierta de quien la registra (como en el sistema anterior de los clientes)
            'caja' => ($apertura = $this->caja->aperturaDe($request->user()))
                ? ['abierta' => true, 'efectivo' => $this->caja->resumen($apertura)['esperado'], 'nombre' => $apertura->caja->nombre, 'sucursal_id' => $apertura->caja->sucursal_id, 'sucursal' => $apertura->caja->sucursal?->nombre]
                : ['abierta' => false, 'efectivo' => 0],
            'mediosPago' => MedioPago::elegibles()->orderBy('nombre')->get(['codigo', 'nombre', 'requiere_referencia']),
            // sucursal que recibe la mercadería: la del selector; viendo "todas", se elige en el formulario
            'sucursalDestino' => $this->contextoSucursal($request)->nombreDe($this->sucursalDeTrabajo($request)),
            'sucursales' => $this->sucursalDeTrabajo($request) ? [] : $this->contextoSucursal($request)->accesibles->map(fn ($s) => ['id' => $s->id, 'nombre' => $s->nombre])->values(),
            // solo si hay variantes: [{ id, nombre, atributos: [{ nombre, valores }] }]
            ...($modelos->isNotEmpty() ? ['modelos' => VarianteService::modelosParaPantalla($modelos)] : []),
            // solo con la opción encendida: el bloque "Datos para el contador" y la tasa con la que propone el IGV
            ...($contable ? ['contable' => ['igv' => self::IGV * 100]] : []),
            // solo al convertir una orden de compra: su proveedor y sus líneas con el costo propuesto en soles
            ...($orden ? ['orden' => $this->ordenParaCompra($orden)] : []),
        ]);
    }

    /**
     * La orden de compra tal como la precarga la pantalla de la compra. El costo propuesto de cada línea va en soles
     * y con IGV (precio × 1.18 si la orden era "más IGV"; × tipo de cambio si era en dólares). El tipo de cambio
     * propuesto es el de hoy (o, si no se pudo traer, el de la orden); la pantalla deja cambiarlo.
     */
    private function ordenParaCompra(OrdenCompra $orden): array
    {
        $moneda = $orden->monedaCodigo();
        $tipoCambio = $moneda === Moneda::USD
            ? (app(TipoCambioService::class)->delDia() ?? (float) $orden->tipo_cambio)
            : 1.0;

        return [
            'id' => $orden->id,
            'codigo' => $orden->codigo(),
            'titulo' => $orden->titulo(),
            'moneda' => $moneda,
            'igv_modo' => $orden->igv_modo,
            'factor_igv' => $orden->igv_modo === OrdenCompra::IGV_MAS ? 1 + OrdenCompra::TASA_IGV : 1,
            'tipo_cambio' => $tipoCambio,
            'tipo_cambio_orden' => (float) $orden->tipo_cambio,
            'total' => (float) $orden->total,
            'proveedor' => ['id' => $orden->proveedor_id, 'razon_social' => $orden->proveedor_razon_social, 'ruc' => $orden->proveedor_ruc],
            'lineas' => $orden->detalles->map(fn ($d) => [
                'id' => $d->id,
                'descripcion' => $d->descripcion,
                'codigo_proveedor' => $d->codigo_proveedor,
                'unidad' => $d->unidad,
                'cantidad' => (float) $d->cantidad,
                'precio_unitario' => (float) $d->precio_unitario,
                // solo si su producto y su presentación siguen activos; si no, la línea se enlaza a mano
                'presentacion_id' => $d->presentacion && $d->producto ? $d->presentacion_id : null,
                'costo_propuesto' => OrdenCompraService::costoPropuesto((float) $d->precio_unitario, $orden->igv_modo, $moneda, $tipoCambio),
            ])->values(),
        ];
    }

    public function store(Request $request): RedirectResponse
    {
        $usuario = $request->user();
        $empresaId = $usuario->empresa_id;
        // datos para el contador (base, IGV y no gravado): solo se validan y guardan con la opción de la empresa;
        // sin ella esos campos ni se miran, aunque lleguen
        $contable = (bool) $usuario->empresa->compras_contable_activo;
        // compra que nace de una orden de compra: solo con la opción de la empresa; sin ella (o sin orden_compra_id)
        // esos campos ni se miran y la compra se guarda como siempre
        $conOrdenes = (bool) $usuario->empresa->ordenes_compra_activo;

        $datos = $request->validate([
            ...($conOrdenes ? [
                'orden_compra_id' => ['nullable', 'uuid'],
                // tipo de cambio con que se pasó a soles una orden en dólares (solo de referencia)
                'tipo_cambio' => ['nullable', 'numeric', 'min:'.TipoCambioService::MINIMO, 'max:'.TipoCambioService::MAXIMO],
                // texto de la línea de la orden, que se conserva en la compra
                'items.*.descripcion' => ['nullable', 'string', 'max:250'],
            ] : []),
            ...($contable ? array_fill_keys(self::CAMPOS_DESGLOSE, ['nullable', 'numeric', 'min:0', 'max:9999999999.99']) : []),
            // la pantalla la envía cuando nadie corrigió las tres casillas: el desglose lo calcula el servidor
            ...($contable ? ['desglose_automatico' => ['sometimes', 'boolean']] : []),
            // percepción que cobró el proveedor (misma opción): el monto en soles y, de referencia, su porcentaje.
            // Que no pase del total del comprobante se comprueba más abajo, cuando ya se sumaron las líneas
            ...($contable ? [
                'percepcion_monto' => ['nullable', 'required_with:percepcion_porcentaje', 'numeric', 'min:0.01', 'max:9999999999.99'],
                'percepcion_porcentaje' => ['nullable', 'numeric', 'min:0.01', 'max:100'],
            ] : []),
            'proveedor_id' => [
                $request->boolean('es_credito') ? 'required' : 'nullable',
                'uuid', Rule::exists('proveedores', 'id')->where('empresa_id', $empresaId),
            ],
            'tipo_comprobante_codigo' => ['nullable', Rule::exists('tipos_comprobante', 'codigo')],
            'serie_numero' => ['nullable', 'string', 'max:20'],
            'fecha' => ['required', 'date'],
            'es_credito' => ['required', 'boolean'],
            'fecha_vencimiento' => ['nullable', 'date', 'after_or_equal:fecha'],
            // al contado: si se pagó con dinero de la caja abierta, con qué medio
            'pagar_desde_caja' => ['sometimes', 'boolean'],
            'medio_pago_codigo' => [Rule::requiredIf(fn () => ! $request->boolean('es_credito') && $request->boolean('pagar_desde_caja')), 'nullable', MedioPago::reglaElegible()],
            'referencia_pago' => ['nullable', 'string', 'max:100'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.presentacion_id' => ['required', 'uuid'],
            'items.*.cantidad' => ['required', 'numeric', 'gt:0'],
            'items.*.costo_unitario' => ['required', 'numeric', 'min:0'],
            'items.*.numero_lote' => ['nullable', 'string', 'max:50'],
            'items.*.fecha_vencimiento' => ['nullable', 'date'],
            // productos que controlan serie: una por unidad y, en paralelo, su segundo IMEI opcional
            'items.*.series' => ['nullable', 'array', 'max:1000'],
            'items.*.series.*' => ['required', 'string', 'max:'.SerieService::MAX_LARGO, SerieService::regla()],
            'items.*.series_alternas' => ['nullable', 'array', 'max:1000'],
            'items.*.series_alternas.*' => ['nullable', 'string', 'max:'.SerieService::MAX_LARGO, SerieService::regla(opcional: true)],
        ], [
            'proveedor_id.required' => 'La compra a crédito necesita un proveedor para registrar la deuda.',
            'fecha.required' => 'Indica la fecha de la compra.',
            'medio_pago_codigo.required' => 'Indica con qué se pagó la compra.',
            'fecha_vencimiento.after_or_equal' => 'El vencimiento no puede ser anterior a la fecha de compra.',
            'items.required' => 'Agrega al menos un producto.',
            'items.*.cantidad.gt' => 'La cantidad debe ser mayor a 0.',
            'items.*.costo_unitario.min' => 'El costo no puede ser negativo.',
            'items.*.series.*.required' => 'Hay una serie vacía.',
            'items.*.series.*.max' => 'Cada serie no debe pasar de '.SerieService::MAX_LARGO.' caracteres.',
            'items.*.series_alternas.*.max' => 'Cada serie no debe pasar de '.SerieService::MAX_LARGO.' caracteres.',
            'total_gravado.numeric' => 'La base gravada debe ser un número.',
            'total_gravado.min' => 'La base gravada no puede ser negativa.',
            'total_gravado.max' => 'La base gravada es demasiado grande.',
            'total_igv.numeric' => 'El IGV debe ser un número.',
            'total_igv.min' => 'El IGV no puede ser negativo.',
            'total_igv.max' => 'El IGV es demasiado grande.',
            'total_no_gravado.numeric' => 'Lo no gravado debe ser un número.',
            'total_no_gravado.min' => 'Lo no gravado no puede ser negativo.',
            'total_no_gravado.max' => 'Lo no gravado es demasiado grande.',
            'percepcion_monto.required_with' => 'Escribe el monto de la percepción.',
            'percepcion_monto.numeric' => 'La percepción debe ser un número.',
            'percepcion_monto.min' => 'La percepción debe ser mayor a 0. Si tu proveedor no te la cobró, deja la casilla vacía.',
            'percepcion_monto.max' => 'La percepción es demasiado grande.',
            'percepcion_porcentaje.numeric' => 'El porcentaje de la percepción debe ser un número.',
            'percepcion_porcentaje.min' => 'El porcentaje de la percepción debe ser mayor a 0.',
            'percepcion_porcentaje.max' => 'El porcentaje de la percepción no puede pasar de 100.',
            ...($conOrdenes ? [
                'items.*.presentacion_id.required' => 'Enlaza cada línea de la orden a un producto de tu catálogo o quítala.',
                'tipo_cambio.numeric' => 'Escribe el tipo de cambio (por ejemplo 3.75).',
                'tipo_cambio.min' => 'El tipo de cambio escrito no parece correcto.',
                'tipo_cambio.max' => 'El tipo de cambio escrito no parece correcto.',
            ] : []),
        ]);

        // compra que nace de una orden de compra: tiene que estar emitida y ser de la empresa; el proveedor es el
        // de la orden. La compra va siempre en soles: la moneda y el tipo de cambio de la orden son solo referencia
        $orden = null;
        $tipoCambioOrden = 1.0;
        if ($conOrdenes && filled($datos['orden_compra_id'] ?? null)) {
            if (! $usuario->can('ordenes_compra.gestionar')) {
                return back()->with('error', 'Tu rol no puede convertir órdenes de compra en compras.');
            }

            $sucursalesPermitidas = $this->contextoSucursal($request)->permitidas;
            $orden = OrdenCompra::where('empresa_id', $empresaId)
                ->when($sucursalesPermitidas, fn ($q, $ids) => $q->whereIn('sucursal_id', $ids))
                ->find($datos['orden_compra_id']);
            if (! $orden || $orden->estado !== 'emitida') {
                return back()->with('error', 'Esa orden ya se convirtió en compra o se anuló.');
            }
            if (filled($datos['proveedor_id'] ?? null) && $datos['proveedor_id'] !== $orden->proveedor_id) {
                return back()->with('error', "La compra debe ser del mismo proveedor de la orden {$orden->codigo()}.");
            }
            $datos['proveedor_id'] = $orden->proveedor_id;

            if ($orden->monedaCodigo() === Moneda::USD) {
                $tipoCambioOrden = filled($datos['tipo_cambio'] ?? null) ? round((float) $datos['tipo_cambio'], 4) : (float) $orden->tipo_cambio;
            }
        }

        // la sucursal que recibe: la elegida en el formulario (viendo "todas") o la del selector
        $sucursalId = $this->sucursalElegida($request, 'sucursal_id');

        if (! $sucursalId) {
            return back()->with('error', 'Elige la sucursal que recibe la compra.');
        }

        // compra al contado pagada con dinero de la caja: sale del turno abierto de quien la registra.
        // Si el efectivo no alcanza no se bloquea (el cajero ya lo pagó): la pantalla avisa y el cierre lo muestra.
        $pagarDesdeCaja = ! $datos['es_credito'] && $request->boolean('pagar_desde_caja');
        $apertura = $pagarDesdeCaja ? $this->caja->aperturaDe($usuario) : null;

        if ($pagarDesdeCaja && ! $apertura) {
            return back()->with('error', 'Para pagar la compra con dinero de la caja primero abre caja, o desactiva "Pagar esta compra con dinero de la caja".');
        }
        // el dinero sale de la caja de la sucursal que recibe la mercadería: así el cierre de cada sucursal cuadra con sus compras
        if ($pagarDesdeCaja && $apertura->caja?->sucursal_id !== $sucursalId) {
            return back()->with('error', 'Tu caja abierta es de otra sucursal. Registra la compra en esa sucursal o desactiva "Pagar esta compra con dinero de la caja".');
        }

        // el mismo comprobante del proveedor no se registra dos veces
        if (filled($datos['proveedor_id'] ?? null) && filled($datos['serie_numero'] ?? null)) {
            $repetida = Compra::query()
                ->where('empresa_id', $empresaId)
                ->where('proveedor_id', $datos['proveedor_id'])
                ->where('serie_numero', trim($datos['serie_numero']))
                ->where('estado', 'registrada')
                ->exists();

            if ($repetida) {
                return back()->with('error', "Ya registraste el comprobante {$datos['serie_numero']} de este proveedor. Si fue un error, anula la compra anterior.");
            }
        }

        $presentaciones = ProductoPresentacion::query()
            ->where('empresa_id', $empresaId)
            ->whereIn('id', collect($datos['items'])->pluck('presentacion_id'))
            ->with('producto:id,empresa_id,nombre,controla_stock,controla_lote,controla_serie,permite_fraccion'.($contable ? ',tipo_afectacion_codigo' : ''))
            ->get()
            ->keyBy('id');

        // preparar lineas
        $lineas = [];
        $total = 0.0;

        foreach ($datos['items'] as $item) {
            $presentacion = $presentaciones->get($item['presentacion_id']);
            if (! $presentacion) {
                return back()->with('error', 'Uno de los productos elegidos ya no existe.');
            }

            $producto = $presentacion->producto;
            $cantidad = (float) $item['cantidad'];

            if (! $producto->permite_fraccion && fmod($cantidad, 1) != 0) {
                return back()->with('error', "\"{$producto->nombre}\" no permite cantidades fraccionadas.");
            }

            if ($producto->controla_lote && blank($item['numero_lote'] ?? null)) {
                return back()->with('error', "\"{$producto->nombre}\" controla lotes: indica el número de lote.");
            }

            $costo = (float) $item['costo_unitario'];
            $factor = (float) $presentacion->factor_conversion;
            $totalLinea = round($cantidad * $costo, 2);
            $total += $totalLinea;

            // controla serie / IMEI: una serie por cada unidad que entra
            $series = [];
            if ($producto->controla_serie && $producto->controla_stock) {
                $series = SerieService::unir($item['series'] ?? [], $item['series_alternas'] ?? []);
                $unidades = round($cantidad * $factor, 3);

                if (fmod($unidades, 1) != 0 || count($series) !== (int) $unidades) {
                    return back()->with('error', sprintf('"%s" controla serie / IMEI: registra %d %s (hay %d).', $producto->nombre, (int) ceil($unidades), (int) ceil($unidades) === 1 ? 'serie' : 'series, una por unidad', count($series)));
                }
            }

            $lineas[] = [
                'presentacion' => $presentacion,
                'producto' => $producto,
                'cantidad' => $cantidad,
                'costo' => $costo,
                'total' => $totalLinea,
                'cantidad_base' => round($cantidad * $factor, 3),
                'costo_base' => $factor > 0 ? round($costo / $factor, 6) : $costo,
                'numero_lote' => $item['numero_lote'] ?? null,
                'fecha_vencimiento' => $item['fecha_vencimiento'] ?? null,
                'series' => $series,
                // solo al convertir una orden: el texto de su línea
                'descripcion' => $orden && filled($item['descripcion'] ?? null) ? Str::limit(trim($item['descripcion']), 250, '') : null,
            ];
        }

        // datos para el contador: lo que no se escribió vale 0 y las tres partes deben sumar el total de la compra.
        // Es solo un dato del comprobante: no cambia el total, el costo del inventario ni la deuda.
        // Sin la opción (o sin ninguno de los tres campos) queda vacío y la compra se guarda como siempre
        $desglose = [];
        if ($contable && collect(self::CAMPOS_DESGLOSE)->contains(fn ($campo) => filled($datos[$campo] ?? null))) {
            foreach (self::CAMPOS_DESGLOSE as $campo) {
                $desglose[$campo] = round((float) ($datos[$campo] ?? 0), 2);
            }

            if (round(abs(array_sum($desglose) - round($total, 2)), 2) > 0.02) {
                throw ValidationException::withMessages([
                    'total_gravado' => 'La base gravada, el IGV y lo no gravado suman S/ '.number_format(array_sum($desglose), 2).' y la compra es de S/ '.number_format($total, 2).'. Corrígelos para que sumen el total.',
                ]);
            }
        } elseif ($contable && ($datos['desglose_automatico'] ?? false)) {
            // nadie tocó las casillas: se calcula aquí, con el total y los redondeos del servidor (los de la pantalla
            // pueden diferir en un céntimo por línea), así que siempre suma el total exacto
            $desglose = $this->desgloseDeLineas($lineas, round($total, 2));
        }

        // percepción: el proveedor la cobra aparte del total del comprobante. Se suma a lo que se le paga (la deuda
        // o el pago desde caja), nunca al total de la compra ni al costo del inventario.
        // Sin la opción (o sin monto) vale 0 y la compra se guarda como siempre, aunque lleguen los campos
        $percepcion = $contable && filled($datos['percepcion_monto'] ?? null) ? round((float) $datos['percepcion_monto'], 2) : 0.0;
        if ($percepcion > round($total, 2)) {
            throw ValidationException::withMessages([
                'percepcion_monto' => 'La percepción (S/ '.number_format($percepcion, 2).') no puede ser mayor que el total del comprobante (S/ '.number_format($total, 2).').',
            ]);
        }
        $datosPercepcion = $percepcion > 0
            ? [
                'percepcion_monto' => $percepcion,
                'percepcion_porcentaje' => filled($datos['percepcion_porcentaje'] ?? null) ? round((float) $datos['percepcion_porcentaje'], 2) : null,
            ]
            : [];
        // lo que se le paga al proveedor; sin percepción es el total de siempre
        $aPagar = round(round($total, 2) + $percepcion, 2);

        try {
            DB::transaction(function () use ($datos, $lineas, $total, $usuario, $empresaId, $sucursalId, $pagarDesdeCaja, $apertura, $desglose, $datosPercepcion, $percepcion, $aPagar, $orden, $tipoCambioOrden) {
                // la orden se bloquea: dos personas convirtiéndola a la vez no crean dos compras
                if ($orden) {
                    $bloqueada = OrdenCompra::lockForUpdate()->find($orden->id);
                    if (! $bloqueada || $bloqueada->estado !== 'emitida') {
                        throw new ErrorDeNegocio("La orden {$orden->codigo()} ya se convirtió en compra o se anuló.");
                    }
                }

                $compra = Compra::create([
                    'empresa_id' => $empresaId,
                    'sucursal_id' => $sucursalId,
                    'proveedor_id' => $datos['proveedor_id'] ?? null,
                    'usuario_id' => $usuario->id,
                    'tipo_comprobante_codigo' => $datos['tipo_comprobante_codigo'] ?? null,
                    'serie_numero' => $datos['serie_numero'] ?? null,
                    'fecha' => $datos['fecha'],
                    'total' => round($total, 2),
                    'es_credito' => $datos['es_credito'],
                    // total_gravado, total_igv y total_no_gravado, solo con los datos para el contador
                    ...$desglose,
                    // percepcion_monto y percepcion_porcentaje, solo si el proveedor la cobró (el total no la incluye)
                    ...$datosPercepcion,
                    // solo si nace de una orden: la orden y, de referencia, su moneda, tipo de cambio y el total en esa moneda
                    ...($orden ? [
                        'orden_compra_id' => $orden->id,
                        'moneda' => $orden->monedaCodigo(),
                        'tipo_cambio' => $tipoCambioOrden,
                        'total_origen' => $orden->monedaCodigo() === Moneda::USD ? round(round($total, 2) / $tipoCambioOrden, 2) : null,
                    ] : []),
                ]);

                if ($orden) {
                    app(OrdenCompraService::class)->marcarConvertida($orden);
                    Auditoria::registrar($usuario, 'orden_compra.convertida', 'orden_compra', $orden->id, [
                        'orden' => $orden->codigo(),
                        'compra' => $compra->id,
                        'total' => round($total, 2),
                    ]);
                }

                // la compra al credito genera la deuda con el proveedor
                if ($datos['es_credito']) {
                    CuentaPorPagar::create([
                        'empresa_id' => $empresaId,
                        'compra_id' => $compra->id,
                        'proveedor_id' => $datos['proveedor_id'],
                        // el total del comprobante más la percepción, si la hay: es lo que se le debe al proveedor
                        'monto_total' => $aPagar,
                        'fecha_vencimiento' => $datos['fecha_vencimiento'] ?? null,
                    ]);
                }

                // pagada al momento desde la caja: queda como pago a proveedor del turno, sin cuenta por pagar.
                // Se relee la apertura con bloqueo: si la cerraron mientras se registraba, el pago no puede colgar de un turno cerrado
                if ($pagarDesdeCaja) {
                    AperturaCaja::lockForUpdate()->whereNull('cerrada_en')->find($apertura->id)
                        ?? throw new ErrorDeNegocio('Tu caja se cerró mientras registrabas la compra. Ábrela de nuevo o desactiva "Pagar esta compra con dinero de la caja".');
                    PagoProveedor::create([
                        'empresa_id' => $empresaId,
                        'compra_id' => $compra->id,
                        'apertura_id' => $apertura->id,
                        'usuario_id' => $usuario->id,
                        'medio_pago_codigo' => $datos['medio_pago_codigo'],
                        'monto' => $aPagar,
                        'referencia' => filled($datos['referencia_pago'] ?? null) ? trim($datos['referencia_pago']) : null,
                    ]);
                    Auditoria::registrar($usuario, 'caja.pago_compra', 'compra', $compra->id, [
                        'caja' => $apertura->caja?->nombre,
                        'documento' => $compra->serie_numero,
                        'medio' => $datos['medio_pago_codigo'],
                        'monto' => $aPagar,
                        ...($percepcion > 0 ? ['percepcion' => $percepcion] : []),
                    ]);
                }

                foreach ($lineas as $linea) {
                    $loteId = null;
                    if ($linea['producto']->controla_lote && filled($linea['numero_lote'])) {
                        $loteId = $this->inventario->obtenerLote(
                            $linea['producto'],
                            $sucursalId,
                            $linea['numero_lote'],
                            $linea['fecha_vencimiento'],
                        )->id;
                    }

                    $detalle = $compra->detalles()->create([
                        'empresa_id' => $empresaId,
                        'producto_id' => $linea['producto']->id,
                        'presentacion_id' => $linea['presentacion']->id,
                        'lote_id' => $loteId,
                        'cantidad' => $linea['cantidad'],
                        'costo_unitario' => $linea['costo'],
                        'total' => $linea['total'],
                        // solo en compras que nacen de una orden
                        ...($orden ? ['descripcion' => $linea['descripcion']] : []),
                    ]);

                    if (! $linea['producto']->controla_stock) {
                        continue;
                    }

                    $this->inventario->ingresarCapa($linea['producto'], $sucursalId, $linea['cantidad_base'], $linea['costo_base'], $detalle->id, $loteId);
                    $this->inventario->incrementarStock($empresaId, $linea['producto']->id, $sucursalId, $linea['cantidad_base']);
                    $this->inventario->registrarMovimiento(
                        $empresaId,
                        $sucursalId,
                        $linea['producto']->id,
                        'compra',
                        $linea['cantidad_base'],
                        $linea['costo_base'],
                        $compra->id,
                        $usuario->id,
                        $loteId,
                    );

                    if ($linea['series'] !== []) {
                        $this->series->ingresar($linea['producto'], $sucursalId, $linea['series'], $linea['costo_base'], 'compra', $compra->id, $detalle->id, $usuario);
                    }
                }
            });
        } catch (ErrorDeNegocio $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', 'No se pudo registrar la compra. Intenta de nuevo.');
        }

        if ($percepcion > 0) {
            return redirect()->route('compras.index')
                ->with('success', 'Compra registrada por S/ '.number_format($total, 2).' más S/ '.number_format($percepcion, 2).' de percepción: S/ '.number_format($aPagar, 2).' a pagar al proveedor. Stock actualizado.'
                    .($pagarDesdeCaja ? ' El total a pagar se restó de tu caja.' : ($datos['es_credito'] ? ' La deuda quedó por el total a pagar.' : ''))
                    .($orden ? " La orden {$orden->codigo()} quedó convertida en esta compra." : ''));
        }

        return redirect()->route('compras.index')
            ->with('success', 'Compra registrada por S/ '.number_format($total, 2).'. Stock actualizado.'.($pagarDesdeCaja ? ' El total se restó de tu caja.' : '')
                .($orden ? " La orden {$orden->codigo()} quedó convertida en esta compra." : ''));
    }

    /**
     * Base gravada, IGV y no gravado que salen de las líneas de la compra (la misma regla con la que la pantalla
     * propone las casillas): el costo se escribe con IGV incluido, así que lo de productos con IGV se parte en
     * base + IGV y lo demás va a no gravado. Las tres partes suman el total exacto.
     *
     * @param  list<array{producto: Producto, total: float}>  $lineas
     * @return array{total_gravado: float, total_igv: float, total_no_gravado: float}
     */
    private function desgloseDeLineas(array $lineas, float $total): array
    {
        $gravadas = TipoAfectacionIgv::where('afecto', true)->pluck('codigo')->map(fn ($codigo) => trim((string) $codigo))->all();

        $conIgv = round(collect($lineas)
            ->filter(fn ($linea) => in_array(trim((string) $linea['producto']->tipo_afectacion_codigo), $gravadas, true))
            ->sum('total'), 2);
        $base = round($conIgv / (1 + self::IGV), 2);

        return [
            'total_gravado' => $base,
            'total_igv' => round($conIgv - $base, 2),
            'total_no_gravado' => round($total - $conIgv, 2),
        ];
    }

    public function anular(Request $request, Compra $compra): RedirectResponse
    {
        abort_unless($compra->empresa_id === $request->user()->empresa_id, 403);

        $datos = $request->validate([
            'motivo' => ['required', 'string', 'max:250'],
        ], [
            'motivo.required' => 'Indica el motivo de la anulación.',
        ]);

        try {
            $this->comprasService->anular($compra, $request->user(), $datos['motivo']);
        } catch (ErrorDeNegocio $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', 'No se pudo anular la compra. Intenta de nuevo.');
        }

        return back()->with('success', 'Compra anulada. Se retiró la mercadería del stock.');
    }
}
