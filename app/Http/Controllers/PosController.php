<?php

namespace App\Http\Controllers;

use App\Exceptions\ErrorDeNegocio;
use App\Jobs\EnviarComprobanteSunat;
use App\Models\AperturaCaja;
use App\Models\Categoria;
use App\Models\Cliente;
use App\Models\Comprobante;
use App\Models\CuentaPorCobrar;
use App\Models\Empresa;
use App\Models\MedioPago;
use App\Models\MovimientoPuntos;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\ProductoSerie;
use App\Models\TipoAfectacionIgv;
use App\Models\TipoDocumentoIdentidad;
use App\Services\CajaService;
use App\Services\CobroQrService;
use App\Services\CotizacionService;
use App\Services\DetraccionService;
use App\Services\PedidoService;
use App\Services\PuntosService;
use App\Services\RetencionService;
use App\Services\SerieService;
use App\Services\TipoCambioService;
use App\Services\VarianteService;
use App\Services\VentaService;
use App\Support\ContextoSucursal;
use App\Support\DatoExtra;
use App\Support\DescripcionVenta;
use App\Support\Detracciones;
use App\Support\DocumentoIdentidad;
use App\Support\Icbper;
use App\Support\Moneda;
use App\Support\OrdenCliente;
use App\Support\Recientes;
use App\Support\Retenciones;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PosController extends Controller
{
    public function __construct(
        private readonly CajaService $caja,
        private readonly VentaService $ventas,
        private readonly CotizacionService $cotizaciones,
        private readonly PedidoService $pedidos,
        private readonly PuntosService $puntos,
        private readonly TipoCambioService $tipoCambio,
    ) {}

    public function index(Request $request): Response
    {
        $apertura = $this->caja->aperturaDe($request->user());

        if (! $apertura) {
            return Inertia::render('Pos/Index', ['apertura' => null]);
        }

        $sucursalId = $apertura->caja->sucursal_id;
        $empresaId = $request->user()->empresa_id;
        // detracciones (opción por empresa): solo entonces cada producto trae su código y porcentaje
        $conDetraccion = (bool) $request->user()->empresa->detraccion_activo;
        // retenciones del IGV (opción por empresa): solo entonces cada producto dice si está gravado con IGV,
        // para que la pantalla calcule la base de la retención como el servidor
        $conRetencion = (bool) $request->user()->empresa->retencion_activo;
        $afectacionesGravadas = $conRetencion ? TipoAfectacionIgv::where('afecto', true)->pluck('codigo')->map(fn ($c) => trim((string) $c))->all() : [];
        // ICBPER (opción por empresa): solo entonces se lee qué productos son bolsas de plástico
        $conIcbper = (bool) $request->user()->empresa->icbper_activo;

        $productos = Producto::query()
            ->where('empresa_id', $empresaId)
            ->where('activo', true)
            ->with(['presentaciones' => fn ($q) => $q->where('activo', true)->orderByDesc('es_default')->orderBy('nombre')])
            ->withSum(['stock as stock' => fn ($q) => $q->where('sucursal_id', $sucursalId)], 'cantidad')
            ->orderBy('nombre')
            ->get(['id', 'nombre', 'codigo_interno', 'categoria_id', 'controla_stock', 'controla_serie', 'permite_fraccion', 'imagen_url', 'grupo_id', 'atributos', 'variante_orden', ...($conDetraccion ? ['detraccion_codigo', 'detraccion_porcentaje'] : []), ...($conRetencion ? ['tipo_afectacion_codigo'] : []), ...($conIcbper ? ['es_bolsa_plastica'] : [])])
            ->filter(fn ($p) => $p->presentaciones->isNotEmpty())
            ->values();

        // variantes (tallas y colores): los modelos de esos productos, para agruparlos en una tarjeta con su rejilla
        $modelos = VarianteService::modelosDe($request->user()->empresa, $productos);

        // productos con serie / IMEI: lo vendible son las unidades con serie disponibles en esta sucursal (una unidad
        // en stock sin número no se puede vender). Una sola consulta agrupada, y solo si hay productos con serie
        $conSerie = $productos->where('controla_serie', true)->pluck('id');
        $vendibles = $conSerie->isEmpty() ? collect() : ProductoSerie::query()
            ->whereIn('producto_id', $conSerie)
            ->where('sucursal_id', $sucursalId)
            ->where('estado', 'disponible')
            ->selectRaw('producto_id, count(*) as total')
            ->groupBy('producto_id')
            ->toBase()->pluck('total', 'producto_id');

        return Inertia::render('Pos/Index', [
            'apertura' => ['id' => $apertura->id, 'caja' => $apertura->caja->nombre],
            'facturacionElectronica' => (bool) $request->user()->empresa->facturacion_electronica,
            'productos' => $productos->map(fn ($p) => [
                'id' => $p->id,
                'nombre' => $p->nombre,
                'codigo_interno' => $p->codigo_interno,
                'categoria_id' => $p->categoria_id,
                'controla_stock' => $p->controla_stock,
                // se vende eligiendo la unidad (serie / IMEI); las unidades se piden aparte a /pos/series
                'controla_serie' => (bool) $p->controla_serie,
                'permite_fraccion' => $p->permite_fraccion,
                'imagen_url' => $p->imagen_url,
                'stock' => $p->controla_serie ? (float) min((float) ($p->stock ?? 0), (int) ($vendibles[$p->id] ?? 0)) : (float) ($p->stock ?? 0),
                // solo en variantes de un modelo: grupo_id, grupo, atributos y variante_orden
                ...VarianteService::camposDeVariante($p, $modelos),
                // solo con la opción de detracciones: null si el producto no está sujeto (o su código ya no se ofrece)
                ...($conDetraccion ? $this->detraccionDeProducto($p) : []),
                // solo con la opción de retenciones: si el producto está gravado con IGV (entra en la base de la retención)
                ...($conRetencion ? ['gravado' => in_array(trim((string) $p->tipo_afectacion_codigo), $afectacionesGravadas, true)] : []),
                // solo con la opción ICBPER y solo en las bolsas de plástico: cada una suma el impuesto al total
                ...($conIcbper && $p->es_bolsa_plastica ? ['bolsa_plastica' => true] : []),
                'presentaciones' => $p->presentaciones->map(fn ($pres) => [
                    'id' => $pres->id,
                    'nombre' => $pres->nombre,
                    'precio_venta' => (float) $pres->precio_venta,
                    'precio_mayorista' => $pres->precio_mayorista !== null ? (float) $pres->precio_mayorista : null,
                    'cantidad_mayorista' => $pres->cantidad_mayorista !== null ? (float) $pres->cantidad_mayorista : null,
                    'factor_conversion' => (float) $pres->factor_conversion,
                    'codigo_barras' => $pres->codigo_barras,
                    'es_default' => $pres->es_default,
                ]),
            ]),
            'categorias' => Categoria::where('empresa_id', $empresaId)->orderBy('nombre')->get(['id', 'nombre']),
            'mediosPago' => MedioPago::elegibles()->orderBy('nombre')->get(['codigo', 'nombre', 'requiere_referencia']),
            // vender en dólares (solo si la empresa lo activó): el selector de moneda, el tipo de cambio de hoy
            // (null = no se pudo obtener: la pantalla lo pide a mano) y los medios de pago en dólares
            ...$this->propsDolares($request->user()->empresa),
            // detracciones en facturas: { activo: false } o { activo, cuenta, catalogo, puedeAjustar }
            'detraccion' => $this->propDetraccion($request),
            // retenciones del IGV en facturas a agentes de retención: { activo: false } o { activo, porcentaje, minimo, puedeAjustar }
            'retencion' => $this->propRetencion($request),
            // solo con la opción: el cobro muestra el campo "N.º de orden de compra del cliente"
            ...($request->user()->empresa->orden_cliente_activo ? ['ordenCliente' => true] : []),
            // solo con la opción: el cobro muestra el dato adicional con el nombre que eligió la empresa ("Placa")
            ...(($datoExtra = DatoExtra::nombreDe($request->user()->empresa)) !== null ? ['datoExtra' => $datoExtra] : []),
            // solo con la opción: cada línea del carrito tiene un lápiz para cambiar su descripción en esa venta
            ...($request->user()->empresa->descripcion_venta_activo ? ['descripcionVenta' => true] : []),
            // solo con la opción: soles de ICBPER por cada bolsa de plástico vendida
            ...($conIcbper ? ['icbper' => Icbper::MONTO] : []),
            // QR de Yape/Plin para mostrar al cliente: el de la sucursal de la caja o, si no tiene, el de la empresa
            'cobrosQr' => app(CobroQrService::class)->de($request->user()->empresa, $apertura->caja->sucursal),
            'tiposDocumento' => TipoDocumentoIdentidad::orderBy('codigo')->get(['codigo', 'nombre']),
            'cotizacion' => $request->filled('pedido') ? null : $this->cotizacionParaCarrito($request),
            // /pos?pedido={id}: el pedido que se entrega (productos, precios fijados, cliente y adelanto)
            'pedido' => $this->pedidoParaCarrito($request, $apertura),
            // reglas del programa de puntos, o null si la empresa no lo usa
            'puntos' => $this->puntos->reglas($request->user()->empresa),
            // solo si hay variantes a la venta: [{ id, nombre, atributos: [{ nombre, valores }] }]
            ...($modelos->isNotEmpty() ? ['modelos' => VarianteService::modelosParaPantalla($modelos)] : []),
        ]);
    }

    /**
     * Props del POS para vender en dólares. Con la función apagada no se consulta el tipo de cambio
     * ni se ofrecen los medios en dólares.
     *
     * @return array{monedaUsd: bool, tipoCambio: float|null, mediosPagoUsd: mixed}
     */
    private function propsDolares(Empresa $empresa): array
    {
        $activo = (bool) $empresa->moneda_usd_activo;

        return [
            'monedaUsd' => $activo,
            'tipoCambio' => $activo ? $this->tipoCambio->delDia() : null,
            'mediosPagoUsd' => $activo
                ? MedioPago::elegiblesEn(Moneda::USD)->orderBy('nombre')->get(['codigo', 'nombre', 'requiere_referencia'])
                : [],
        ];
    }

    /**
     * Prop "detraccion" del POS. Con la opción apagada solo dice que no está activa; encendida trae la cuenta del
     * Banco de la Nación (null = falta configurarla: la venta con detracción se rechazará), el catálogo para el
     * ajuste al cobrar y si este usuario puede cambiarla o quitarla.
     *
     * @return array{activo: bool, cuenta?: ?string, catalogo?: list<array<string, mixed>>, puedeAjustar?: bool}
     */
    private function propDetraccion(Request $request): array
    {
        $empresa = $request->user()->empresa;

        if (! $empresa->detraccion_activo) {
            return ['activo' => false];
        }

        return [
            'activo' => true,
            'cuenta' => filled($empresa->detraccion_cuenta_bn) ? (string) $empresa->detraccion_cuenta_bn : null,
            'catalogo' => Detracciones::disponibles(),
            'puedeAjustar' => $request->user()->can(DetraccionService::PERMISO_AJUSTE),
        ];
    }

    /**
     * Prop "retencion" del POS. Con la opción apagada solo dice que no está activa; encendida trae el porcentaje,
     * el mínimo (en soles) que la factura debe superar y si este usuario puede no aplicarla.
     *
     * @return array{activo: bool, porcentaje?: float, minimo?: float, puedeAjustar?: bool}
     */
    private function propRetencion(Request $request): array
    {
        if (! $request->user()->empresa->retencion_activo) {
            return ['activo' => false];
        }

        return [
            'activo' => true,
            'porcentaje' => Retenciones::PORCENTAJE,
            'minimo' => Retenciones::MINIMO,
            'puedeAjustar' => $request->user()->can(RetencionService::PERMISO_AJUSTE),
        ];
    }

    /**
     * Código y porcentaje de detracción del producto, como los usará la venta: un código que ya no se ofrece
     * cuenta como "sin detracción" y sin porcentaje propio va el sugerido del catálogo.
     *
     * @return array{detraccion_codigo: ?string, detraccion_porcentaje: ?float}
     */
    private function detraccionDeProducto(Producto $producto): array
    {
        $codigo = trim((string) $producto->detraccion_codigo);

        if (! Detracciones::valido($codigo)) {
            return ['detraccion_codigo' => null, 'detraccion_porcentaje' => null];
        }

        $porcentaje = (float) $producto->detraccion_porcentaje;

        return [
            'detraccion_codigo' => $codigo,
            'detraccion_porcentaje' => $porcentaje > 0 ? $porcentaje : Detracciones::sugerido($codigo),
        ];
    }

    /**
     * /pos?pedido={id}: el pedido abierto se carga en el carrito para entregarlo. Se respetan los precios
     * fijados al pedir y el adelanto ya recibido se descuenta de lo que hay que cobrar.
     */
    private function pedidoParaCarrito(Request $request, AperturaCaja $apertura): ?array
    {
        if (! $request->filled('pedido')) {
            return null;
        }

        $pedido = $this->pedidos->paraVender($request->user()->empresa_id, $request->query('pedido'));
        $permitidas = ContextoSucursal::de($request)->permitidas;

        if (! $pedido || ($permitidas !== null && ! in_array($pedido->sucursal_id, $permitidas, true))) {
            $request->session()->flash('error', 'Ese pedido ya no está abierto o no es de tu sucursal.');

            return null;
        }

        // el pedido se cobra desde una caja de su sede: no se carga un carrito que luego no se podrá cobrar
        if ($apertura->caja->sucursal_id !== $pedido->sucursal_id) {
            $nombre = $pedido->sucursal?->nombre ?? 'otra sucursal';
            $request->session()->flash('error', "El pedido {$pedido->codigo()} es de la sucursal {$nombre}: para entregarlo abre una caja de esa sucursal.");

            return null;
        }

        $cliente = $pedido->cliente;

        return [
            'id' => $pedido->id,
            'codigo' => $pedido->codigo(),
            'estado' => $pedido->estado,
            'fecha_entrega' => $pedido->fecha_entrega->toDateString(),
            'hora_entrega' => $pedido->horaEntrega(),
            'total' => (float) $pedido->total,
            'adelanto' => $pedido->totalAdelantos(),
            'saldo' => $pedido->saldo(),
            'sucursal_id' => $pedido->sucursal_id,
            'cliente' => $cliente && ! $cliente->trashed() ? [
                'id' => $cliente->id,
                'nombre' => $cliente->nombre,
                'tipo_documento_codigo' => $cliente->tipo_documento_codigo,
                'numero_documento' => $cliente->numero_documento,
                'direccion' => $cliente->direccion,
                'email' => $cliente->email,
                'telefono' => $cliente->telefono,
                'limite_credito' => (float) $cliente->limite_credito,
                'deuda' => (float) CuentaPorCobrar::where('cliente_id', $cliente->id)->where('estado', '!=', 'pagado')->sum(DB::raw(CuentaPorCobrar::SQL_SALDO_SOLES)),
                ...$this->agenteRetencionDe($request, $cliente),
            ] : null,
            'items' => $pedido->detalles->map(fn ($d) => [
                'presentacion_id' => $d->presentacion_id,
                'descripcion' => $d->descripcion,
                'cantidad' => (float) $d->cantidad,
                'precio_unitario' => (float) $d->precio_unitario,
                'descuento' => (float) $d->descuento,
            ]),
        ];
    }

    /**
     * /pos?cotizacion={id}: la cotización aceptada por el cliente se carga en el carrito.
     * Mientras siga vigente se respetan sus precios; vencida, entran los precios de lista de hoy.
     */
    private function cotizacionParaCarrito(Request $request): ?array
    {
        $cotizacion = $this->cotizaciones->paraVender($request->user()->empresa_id, $request->query('cotizacion'));

        if (! $cotizacion) {
            return null;
        }

        $cliente = $cotizacion->cliente;

        return [
            'id' => $cotizacion->id,
            'codigo' => $cotizacion->codigo(),
            'vigente' => ! $cotizacion->estaVencida(),
            // moneda de la cotización (sus precios van en esa moneda); el tipo de cambio es solo el referencial
            // del día en que se cotizó: la venta toma el de hoy
            'moneda' => $cotizacion->monedaCodigo(),
            'tipo_cambio' => (float) $cotizacion->tipo_cambio,
            // solo con la opción y si la cotización lo trae: el n.º de orden de compra del cliente llega
            // precargado al cobro (y se puede cambiar)
            ...($request->user()->empresa->orden_cliente_activo && filled($cotizacion->orden_compra_cliente)
                ? ['orden_compra_cliente' => $cotizacion->orden_compra_cliente]
                : []),
            'cliente' => $cliente ? [
                'id' => $cliente->id,
                'nombre' => $cliente->nombre,
                'tipo_documento_codigo' => $cliente->tipo_documento_codigo,
                'numero_documento' => $cliente->numero_documento,
                'direccion' => $cliente->direccion,
                'email' => $cliente->email,
                'limite_credito' => (float) $cliente->limite_credito,
                'deuda' => (float) CuentaPorCobrar::where('cliente_id', $cliente->id)->where('estado', '!=', 'pagado')->sum(DB::raw(CuentaPorCobrar::SQL_SALDO_SOLES)),
                ...$this->agenteRetencionDe($request, $cliente),
            ] : null,
            'items' => $cotizacion->detalles->map(fn ($d) => [
                'presentacion_id' => $d->presentacion_id,
                'descripcion' => $d->descripcion,
                'cantidad' => (float) $d->cantidad,
                'precio_unitario' => (float) $d->precio_unitario,
                'descuento' => (float) $d->descuento,
            ]),
        ];
    }

    /**
     * Solo con la opción de retenciones: si el cliente es agente de retención, para los datos de cliente del POS.
     * Sin la opción no añade nada.
     *
     * @return array{agente_retencion?: bool}
     */
    private function agenteRetencionDe(Request $request, Cliente $cliente): array
    {
        return $request->user()->empresa->retencion_activo
            ? ['agente_retencion' => (bool) $cliente->agente_retencion]
            : [];
    }

    public function clientes(Request $request): JsonResponse
    {
        $buscar = trim((string) $request->query('buscar'));
        // con id el POS refresca el cliente que tenía guardado (su límite y deuda pueden haber cambiado)
        $id = trim((string) $request->query('id'));

        // sin texto, el buscador pide los recientes al hacer clic: así se ve que el cliente ya está registrado
        $recientes = $buscar === '' && $id === '' && $request->boolean('recientes')
            ? Recientes::clientes($request->user()->empresa_id)
            : null;

        if ($buscar === '' && $id === '' && $recientes === null) {
            return response()->json([]);
        }

        $clientes = Cliente::query()
            ->where('empresa_id', $request->user()->empresa_id)
            ->addSelect([
                'id', 'nombre', 'tipo_documento_codigo', 'numero_documento', 'direccion', 'email', 'telefono', 'limite_credito', 'puntos',
                // solo con la opción de retenciones: si el cliente es agente de retención
                ...($request->user()->empresa->retencion_activo ? ['agente_retencion'] : []),
                'deuda' => CuentaPorCobrar::query()
                    // en soles: el límite de crédito es en soles y la deuda puede incluir ventas en dólares
                    ->selectRaw('COALESCE(SUM('.CuentaPorCobrar::SQL_SALDO_SOLES.'), 0)')
                    ->whereColumn('cliente_id', 'clientes.id')
                    ->where('estado', '!=', 'pagado'),
            ])
            ->when($recientes !== null, fn ($q) => $q->whereIn('id', $recientes))
            ->when($recientes === null && $id !== '', fn ($q) => $q->whereKey($id))
            ->when($recientes === null && $id === '', fn ($q) => $q->where(fn ($w) => $w
                ->where('nombre', 'ilike', "%{$buscar}%")
                ->orWhere('numero_documento', 'ilike', "{$buscar}%")))
            ->orderBy('nombre')
            ->limit(Recientes::LIMITE)
            ->get();

        return response()->json($recientes !== null ? Recientes::ordenar($clientes, $recientes) : $clientes);
    }

    /**
     * Unidades con serie / IMEI para el POS, siempre de la sucursal de la caja abierta:
     *  - ?producto_id=...[&buscar=...]: las disponibles de ese producto, para elegir en el modal.
     *  - ?numero=...: la unidad de una serie escaneada o escrita (serie exacta o segundo IMEI), con su producto.
     */
    public function series(Request $request, SerieService $series): JsonResponse
    {
        // parámetros de texto simples: un ?numero[]=x responde 422 en vez de romper
        $request->validate([
            'numero' => ['nullable', 'string', 'max:'.SerieService::MAX_LARGO],
            'producto_id' => ['nullable', 'uuid'],
            'buscar' => ['nullable', 'string', 'max:'.SerieService::MAX_LARGO],
        ]);

        $usuario = $request->user();
        $apertura = $this->caja->aperturaDe($usuario);

        if (! $apertura) {
            return response()->json(['series' => [], 'encontradas' => [], 'aviso' => 'Necesitas abrir caja antes de vender.']);
        }

        $sucursalId = $apertura->caja->sucursal_id;
        $forma = fn (ProductoSerie $s) => ['id' => $s->id, 'producto_id' => $s->producto_id, 'numero_serie' => $s->numero_serie, 'serie_alterna' => $s->serie_alterna];

        $numero = trim((string) $request->query('numero'));
        if ($numero !== '') {
            $halladas = $series->buscar($usuario->empresa_id, mb_substr($numero, 0, SerieService::MAX_LARGO));
            $vendibles = $halladas->filter(fn (ProductoSerie $s) => $s->estado === 'disponible' && $s->sucursal_id === $sucursalId)->values();

            $aviso = null;
            if ($vendibles->isEmpty() && ($otra = $halladas->first())) {
                $aviso = match (true) {
                    $otra->estado === 'vendida' => "La serie {$otra->numero_serie} ya está vendida.",
                    $otra->estado === 'baja' => "La serie {$otra->numero_serie} está dada de baja.",
                    $otra->estado === 'en_transito' => "La serie {$otra->numero_serie} está en tránsito entre sucursales.",
                    default => "La serie {$otra->numero_serie} está en otra sucursal (".($otra->sucursal?->nombre ?? 'otra').').',
                };
            }

            // el nombre del producto de cada una: si la misma serie existe en dos productos, el POS deja elegir
            $nombres = Producto::withTrashed()->whereIn('id', $vendibles->pluck('producto_id'))->pluck('nombre', 'id');

            return response()->json([
                'encontradas' => $vendibles->map(fn (ProductoSerie $s) => [...$forma($s), 'producto' => $nombres[$s->producto_id] ?? null]),
                'aviso' => $aviso,
                'existe' => $halladas->isNotEmpty(),
            ]);
        }

        $productoId = (string) $request->query('producto_id');
        $producto = Str::isUuid($productoId)
            ? Producto::where('empresa_id', $usuario->empresa_id)->find($productoId)
            : null;

        if (! $producto) {
            return response()->json(['series' => []]);
        }

        return response()->json([
            'series' => ($lista = $series->disponibles($producto->id, $sucursalId, (string) $request->query('buscar')))->map($forma),
            'series_truncadas' => $lista->count() >= SerieService::LIMITE_LISTA,
        ]);
    }

    /** Creación rápida de cliente desde el POS (responde JSON). */
    public function crearCliente(Request $request): JsonResponse
    {
        $empresaId = $request->user()->empresa_id;

        $datos = $request->validate([
            'tipo_documento_codigo' => ['required', Rule::exists('tipos_documento_identidad', 'codigo')],
            'numero_documento' => [
                'nullable', 'string', 'max:15',
                DocumentoIdentidad::regla($request->input('tipo_documento_codigo')),
                Rule::unique('clientes', 'numero_documento')
                    ->where('empresa_id', $empresaId)
                    ->where('tipo_documento_codigo', $request->input('tipo_documento_codigo'))
                    ->whereNull('eliminado_en'),
            ],
            'nombre' => ['required', 'string', 'max:200'],
            'telefono' => ['nullable', 'string', 'max:20'],
            'limite_credito' => ['nullable', 'numeric', 'min:0'],
            'agente_retencion' => ['nullable', 'boolean'],
        ], [
            'nombre.required' => 'Ingresa el nombre.',
            'numero_documento.unique' => 'Ya tienes un cliente con este documento.',
        ]);

        // agente de retención: solo se guarda en empresas con la opción y en clientes con RUC
        $conRetencion = (bool) $request->user()->empresa->retencion_activo;
        $esAgente = $conRetencion && $datos['tipo_documento_codigo'] === DocumentoIdentidad::RUC && $request->boolean('agente_retencion');
        unset($datos['agente_retencion']);

        $cliente = Cliente::create([
            ...$datos,
            'limite_credito' => $datos['limite_credito'] ?? 0,
            'empresa_id' => $empresaId,
            ...($esAgente ? ['agente_retencion' => true] : []),
        ]);

        return response()->json([
            'id' => $cliente->id,
            'nombre' => $cliente->nombre,
            'tipo_documento_codigo' => $cliente->tipo_documento_codigo,
            'numero_documento' => $cliente->numero_documento,
            'direccion' => $cliente->direccion,
            'limite_credito' => (float) $cliente->limite_credito,
            'deuda' => 0,
            'puntos' => 0,
            ...($conRetencion ? ['agente_retencion' => $esAgente] : []),
        ], 201);
    }

    /** Lo que la venta movio en puntos, para avisarle al cliente: null si no movio nada. */
    private function puntosDeLaVenta(Comprobante $comprobante): ?array
    {
        $movimientos = MovimientoPuntos::where('comprobante_id', $comprobante->id)->get(['tipo', 'puntos', 'cliente_id']);

        if ($movimientos->isEmpty()) {
            return null;
        }

        return [
            'ganados' => (int) $movimientos->where('tipo', 'ganado')->sum('puntos'),
            'canjeados' => -(int) $movimientos->where('tipo', 'canje')->sum('puntos'),
            'saldo' => (int) Cliente::whereKey($movimientos->first()->cliente_id)->value('puntos'),
        ];
    }

    public function vender(Request $request): RedirectResponse
    {
        $apertura = $this->caja->aperturaDe($request->user());

        if (! $apertura) {
            return back()->with('error', 'Necesitas abrir caja antes de vender.');
        }

        $esCredito = $request->boolean('es_credito');

        // sin facturacion electronica activa solo se emiten notas de venta internas
        // y el Nuevo RUS no emite facturas
        $empresa = $request->user()->empresa;
        $tiposPermitidos = ! $empresa->facturacion_electronica ? 'in:00' : ($empresa->esRus() ? 'in:00,03' : 'in:00,03,01');

        // entrega de un pedido: los pagos pueden ir vacíos (el adelanto puede cubrir todo); el servicio
        // comprueba que pagos + adelanto cuadren con el total
        $entregaPedido = $request->filled('pedido_id');

        // moneda de la venta: los medios de pago aceptados dependen de ella (los de dólares solo en ventas en dólares)
        $moneda = $request->input('moneda') === Moneda::USD ? Moneda::USD : Moneda::PEN;

        if ($moneda === Moneda::USD) {
            if (! $empresa->moneda_usd_activo) {
                return back()->with('error', 'Tu empresa no tiene activada la venta en dólares. Actívala en Empresa o registra la venta en soles.');
            }
            if ($entregaPedido) {
                return back()->with('error', 'Un pedido con adelanto se entrega en soles: no se puede cobrar en dólares.');
            }
        }

        // ajuste manual de la detracción: forzarla exige código y porcentaje
        $fuerzaDetraccion = is_array($request->input('detraccion')) && $request->boolean('detraccion.aplicar');

        $datos = $request->validate([
            'tipo_comprobante_codigo' => ['required', $tiposPermitidos],
            'moneda' => ['nullable', Rule::in(Moneda::TODAS)],
            // solo se usa si hoy no hay tipo de cambio oficial
            'tipo_cambio_manual' => ['nullable', 'numeric', 'min:'.TipoCambioService::MINIMO, 'max:'.TipoCambioService::MAXIMO],            // el tipo de cambio con que la pantalla calculó los precios: si el del servidor ya es otro, se rechaza
            'tipo_cambio_visto' => ['nullable', 'numeric', 'gt:0'],
            'cliente_id' => [$esCredito ? 'required' : 'nullable', 'uuid'],
            'cotizacion_id' => ['nullable', 'uuid'],
            'pedido_id' => ['nullable', 'uuid'],
            'puntos_canjeados' => ['nullable', 'integer', 'min:0'],
            'es_credito' => ['required', 'boolean'],
            // fecha de pago acordada de una venta al crédito (opcional): sin ella todo queda como siempre.
            // Posterior a hoy: SUNAT rechaza (3267) una cuota que no venza después de la fecha de emisión
            'fecha_vencimiento' => ['nullable', 'date_format:Y-m-d', 'after:today', 'before_or_equal:'.now()->addYears(5)->toDateString()],
            'items' => ['required', 'array', 'min:1'],
            'items.*.presentacion_id' => ['required', 'uuid'],
            'items.*.cantidad' => ['required', 'numeric', 'gt:0'],
            'items.*.descuento' => ['nullable', 'numeric', 'min:0'],
            'items.*.precio_unitario' => ['nullable', 'numeric', 'gt:0'],
            // productos que controlan serie / IMEI: el id de cada unidad que se entrega
            'items.*.series' => ['nullable', 'array', 'max:'.SerieService::MAX_POR_LINEA_VENTA],
            'items.*.series.*' => ['required', 'uuid'],
            'pagos' => [$esCredito || $entregaPedido ? 'nullable' : 'required', 'array'],
            'pagos.*.medio_pago_codigo' => ['required', MedioPago::reglaElegible($moneda)],
            'pagos.*.monto' => ['required', 'numeric', 'gt:0'],
            'pagos.*.referencia' => ['nullable', 'string', 'max:100'],
            // "paga ahora, a cuenta": abono que el cliente deja al fiar (solo con es_credito)
            'abono' => ['nullable', 'array'],
            'abono.medio_pago_codigo' => ['required_with:abono', MedioPago::reglaElegible($moneda)],
            'abono.monto' => ['required_with:abono', 'numeric', 'gt:0'],
            'abono.referencia' => ['nullable', 'string', 'max:100'],
            'clave' => ['nullable', 'uuid'],
            'canal_venta' => ['nullable', Rule::in(['tienda', 'online'])],
            // ajuste del cajero a la detracción de una factura (ausente = se aplica sola): quitarla o forzar código y %.
            // Los importes nunca vienen del navegador: los calcula el servidor
            'detraccion' => ['nullable', 'array'],
            'detraccion.aplicar' => ['required_with:detraccion', 'boolean'],
            'detraccion.codigo' => [$fuerzaDetraccion ? 'required' : 'nullable', 'string', Rule::in(Detracciones::codigos())],
            'detraccion.porcentaje' => [$fuerzaDetraccion ? 'required' : 'nullable', 'numeric', 'min:0.01', 'max:100'],
            // ajuste del cajero a la retención del IGV (ausente = se aplica sola): lo único que puede pedir es no aplicarla
            'retencion' => ['nullable', 'array'],
            'retencion.aplicar' => ['required_with:retencion', 'boolean'],
            // n.º de orden de compra del cliente: solo se valida (y se guarda) en empresas con la opción
            ...($empresa->orden_cliente_activo ? ['orden_compra_cliente' => OrdenCliente::reglas()] : []),
            // dato adicional de la venta ("Placa"…): igual, solo en empresas con la opción
            ...(DatoExtra::nombreDe($empresa) !== null ? ['dato_extra' => ['nullable', 'string', 'max:'.DatoExtra::MAXIMO_VALOR]] : []),
            // descripción escrita al vender y "guardar también en el producto": igual, solo en empresas con la opción
            ...($empresa->descripcion_venta_activo ? [
                'items.*.descripcion' => ['nullable', 'string', 'max:'.DescripcionVenta::MAXIMO],
                'items.*.guardar' => ['nullable', 'boolean'],
            ] : []),
        ], [
            'items.*.descripcion.max' => 'La descripción no debe pasar de '.DescripcionVenta::MAXIMO.' caracteres.',
            'dato_extra.max' => 'Ese dato no debe pasar de '.DatoExtra::MAXIMO_VALOR.' caracteres.',
            ...OrdenCliente::mensajes(),
            'retencion.aplicar.required_with' => 'Indica si la venta lleva retención.',
            'retencion.aplicar.boolean' => 'Indica si la venta lleva retención.',
            'detraccion.aplicar.required_with' => 'Indica si la venta lleva detracción.',
            'detraccion.aplicar.boolean' => 'Indica si la venta lleva detracción.',
            'detraccion.codigo.required' => 'Elige el tipo de detracción.',
            'detraccion.codigo.in' => 'Elige el tipo de detracción de la lista.',
            'detraccion.porcentaje.required' => 'Indica el porcentaje de detracción.',
            'detraccion.porcentaje.numeric' => 'El porcentaje de detracción debe ser un número.',
            'detraccion.porcentaje.min' => 'El porcentaje de detracción debe estar entre 0.01 y 100.',
            'detraccion.porcentaje.max' => 'El porcentaje de detracción debe estar entre 0.01 y 100.',
            'items.required' => 'El carrito está vacío.',
            'items.*.series.max' => 'Máximo '.SerieService::MAX_POR_LINEA_VENTA.' equipos con serie por línea; agrega otra línea o haz otra venta.',
            'pagos.required' => 'Indica cómo se pagó la venta.',
            'cliente_id.required' => 'La venta al crédito necesita un cliente.',
            'fecha_vencimiento.date_format' => 'La fecha de pago acordada no es válida.',
            'fecha_vencimiento.after' => 'La fecha de pago acordada debe ser posterior a hoy.',
            'fecha_vencimiento.before_or_equal' => 'La fecha de pago acordada está demasiado lejos.',
            'abono.monto.required_with' => 'El monto a cuenta debe ser mayor a 0.',
            'abono.monto.numeric' => 'El monto a cuenta debe ser mayor a 0.',
            'abono.monto.gt' => 'El monto a cuenta debe ser mayor a 0.',
            'abono.medio_pago_codigo.required_with' => 'Elige un medio de pago válido para el abono.',
            'abono.medio_pago_codigo.exists' => 'Elige un medio de pago válido para el abono.',
            'moneda.in' => 'La moneda debe ser soles o dólares.',
            'tipo_cambio_manual.numeric' => 'Escribe el tipo de cambio (por ejemplo 3.75).',
            'tipo_cambio_manual.min' => 'El tipo de cambio escrito no parece correcto.',
            'tipo_cambio_manual.max' => 'El tipo de cambio escrito no parece correcto.',
            ...($moneda === Moneda::USD ? [
                'pagos.*.medio_pago_codigo.exists' => 'Una venta en dólares se paga con un medio de pago en dólares.',
                'abono.medio_pago_codigo.exists' => 'En una venta en dólares el abono se deja con un medio de pago en dólares.',
            ] : []),
        ]);

        $datos['moneda'] = $moneda;

        // el ajuste de la detracción queda en su forma mínima (o fuera, si no vino): así entra en la firma
        $ajusteDetraccion = null;
        if (is_array($datos['detraccion'] ?? null) && array_key_exists('aplicar', $datos['detraccion'])) {
            $ajusteDetraccion = filter_var($datos['detraccion']['aplicar'], FILTER_VALIDATE_BOOLEAN)
                ? ['aplicar' => true, 'codigo' => (string) $datos['detraccion']['codigo'], 'porcentaje' => round((float) $datos['detraccion']['porcentaje'], 2)]
                : ['aplicar' => false];
        }
        unset($datos['detraccion']);
        if ($ajusteDetraccion !== null) {
            $datos['detraccion'] = $ajusteDetraccion;
        }

        // lo mismo el ajuste de la retención: solo queda cuando pide NO aplicarla ("aplicar: true" es lo automático)
        $quitaRetencion = is_array($datos['retencion'] ?? null) && array_key_exists('aplicar', $datos['retencion'])
            && ! filter_var($datos['retencion']['aplicar'], FILTER_VALIDATE_BOOLEAN);
        unset($datos['retencion']);
        if ($quitaRetencion) {
            $datos['retencion'] = ['aplicar' => false];
        }

        // n.º de orden de compra del cliente: solo queda en la venta si la empresa tiene la opción y vino escrito
        // (sin la opción se ignora aunque el navegador lo envíe)
        $ordenCliente = $empresa->orden_cliente_activo ? OrdenCliente::normalizar($datos['orden_compra_cliente'] ?? null) : null;
        unset($datos['orden_compra_cliente']);
        if ($ordenCliente !== null) {
            $datos['orden_compra_cliente'] = $ordenCliente;
        }

        // dato adicional de la venta: igual, solo queda si la empresa tiene la opción y vino escrito
        $datoExtra = DatoExtra::nombreDe($empresa) !== null ? DatoExtra::valor($datos['dato_extra'] ?? null) : null;
        unset($datos['dato_extra']);
        if ($datoExtra !== null) {
            $datos['dato_extra'] = $datoExtra;
        }

        // descripción escrita al vender: cada línea queda en su forma mínima (sin la opción el validador ya no las trae)
        if ($empresa->descripcion_venta_activo) {
            $datos['items'] = array_map(function (array $item) {
                $descripcion = DescripcionVenta::limpiar($item['descripcion'] ?? null);
                $guardar = filter_var($item['guardar'] ?? false, FILTER_VALIDATE_BOOLEAN);
                unset($item['descripcion'], $item['guardar']);

                return $item + ($descripcion !== null ? ['descripcion' => $descripcion] : []) + ($guardar ? ['guardar' => true] : []);
            }, $datos['items']);

            $items = collect($datos['items']);
            if ($items->contains(fn ($i) => isset($i['descripcion'])) && ! $request->user()->can('pos.precio_manual')) {
                return back()->with('error', 'Tu rol no puede cambiar la descripción de un producto en la venta. Pide a un administrador o cajero que lo haga.');
            }
            if ($items->contains(fn ($i) => isset($i['guardar'])) && ! $request->user()->can('productos.gestionar')) {
                return back()->with('error', 'Tu rol no puede editar productos: quita la marca "Guardar también en el producto".');
            }
        }

        // la misma venta enviada dos veces (doble clic, recarga, respuesta que no llegó) se registra una sola vez:
        // el POS manda una clave por carrito y con ella se devuelve la venta ya hecha en vez de repetirla
        $claveCache = filled($datos['clave'] ?? null) ? "pos.venta.{$request->user()->id}.{$datos['clave']}" : null;
        $firma = md5(json_encode([$datos['tipo_comprobante_codigo'], $datos['cliente_id'] ?? null, $esCredito, $datos['items'], $datos['pagos'] ?? [], $datos['abono'] ?? null, $datos['pedido_id'] ?? null,
            // la moneda solo entra en la firma cuando es dólares: en soles la firma es la de siempre
            ...($moneda === Moneda::USD ? [$moneda] : []),
            // lo mismo el ajuste de la detracción: solo entra si vino
            ...($ajusteDetraccion !== null ? [['detraccion' => $ajusteDetraccion]] : []),
            // y el de la retención, solo si pidió no aplicarla
            ...($quitaRetencion ? [['retencion' => ['aplicar' => false]]] : []),
            // y el n.º de orden de compra del cliente, solo si vino
            ...($ordenCliente !== null ? [['orden_compra_cliente' => $ordenCliente]] : []),
            // y el dato adicional, solo si vino
            ...($datoExtra !== null ? [['dato_extra' => $datoExtra]] : [])]));
        if ($claveCache && ($previa = Cache::get($claveCache)) && $previa['firma'] === $firma) {
            $registrada = Comprobante::whereKey($previa['id'])->where('empresa_id', $empresa->id)->first();
            if ($registrada) {
                return $this->respuestaVenta($registrada, $esCredito, yaRegistrada: true);
            }
        }

        $pedido = $entregaPedido ? $this->pedidos->paraVender($empresa->id, $datos['pedido_id']) : null;
        if ($entregaPedido && ! $pedido) {
            return back()->with('error', 'Este pedido ya fue entregado o anulado (quizá por otro usuario). Revisa la lista de pedidos antes de volver a cobrar.');
        }

        // venta de una cotizacion vigente o entrega de un pedido: sus precios se respetan aunque el rol no pueda cambiar precios
        $cotizacion = $pedido ? null : $this->cotizaciones->paraVender($empresa->id, $datos['cotizacion_id'] ?? null);
        // la venta de una cotización va en la moneda de la cotización: un precio cotizado en dólares no vale como
        // precio en soles (ni al revés), y la cotización no puede quedar "convertida" por una venta en otra moneda
        if ($cotizacion && $cotizacion->monedaCodigo() !== $moneda) {
            return back()->with('error', "La cotización {$cotizacion->codigo()} está en ".mb_strtolower(Moneda::nombre($cotizacion->moneda))
                .' y esta venta va en '.mb_strtolower(Moneda::nombre($moneda)).'. Véndela en la moneda de la cotización o desvincúlala de la venta.');
        }
        $cotizados = $this->cotizaciones->preciosVigentes($cotizacion) + $this->pedidos->preciosFijados($pedido);

        if ($pedido) {
            try {
                $this->pedidos->validarEntrega($pedido, $apertura, $esCredito);
            } catch (ErrorDeNegocio $e) {
                return back()->with('error', $e->getMessage());
            }
            // el adelanto lo pone el servidor desde el pedido, nunca el navegador; y la venta va al cliente del pedido
            $datos['adelanto'] = ['monto' => $pedido->totalAdelantos(), 'referencia' => $pedido->codigo()];
            if ($pedido->cliente && ! $pedido->cliente->trashed()) {
                $datos['cliente_id'] = $pedido->cliente_id;
            }
        }

        $conPrecioManual = collect($datos['items'])->contains(fn ($i) => filled($i['precio_unitario'] ?? null)
            && abs((float) $i['precio_unitario'] - ($cotizados[$i['presentacion_id']] ?? -1)) >= 0.005);
        if ($conPrecioManual && ! $request->user()->can('pos.precio_manual')) {
            return back()->with('error', $moneda === Moneda::USD
                // en dólares todos los precios se escriben a mano (la lista está en soles)
                ? 'Tu rol no puede fijar precios, y en dólares cada precio se escribe a mano. Vende desde una cotización vigente en dólares o pide a un administrador o cajero que lo haga.'
                : 'Tu rol no puede cambiar el precio de lista. Pide a un administrador o cajero que lo haga.');
        }

        // el tipo de cambio se resuelve ANTES de abrir la transacción: puede consultar la API y esperar un lock
        // (no con la venta a medias), y si se guarda en tipos_cambio no se pierde aunque la venta falle después
        if ($moneda === Moneda::USD) {
            try {
                $datos['tipo_cambio_resuelto'] = $this->tipoCambio->resolverConOrigen(
                    $empresa,
                    filled($datos['tipo_cambio_manual'] ?? null) ? (float) $datos['tipo_cambio_manual'] : null,
                    filled($datos['tipo_cambio_visto'] ?? null) ? (float) $datos['tipo_cambio_visto'] : null,
                );
            } catch (ErrorDeNegocio $e) {
                return back()->with('error', $e->getMessage());
            }
        }

        try {
            // la venta y el "entregado" del pedido van juntos y con el pedido bloqueado: dos cajas con el mismo
            // pedido cargado no lo entregan dos veces (la segunda ve que ya no está abierto)
            $comprobante = DB::transaction(function () use ($request, $apertura, $datos, $pedido) {
                if ($pedido && ! Pedido::whereKey($pedido->id)->abiertos()->lockForUpdate()->exists()) {
                    throw new ErrorDeNegocio('Este pedido ya fue entregado o anulado por otro usuario: no se registró la venta.');
                }

                $comprobante = $this->ventas->registrar($request->user(), $apertura, $datos);

                if ($pedido) {
                    $this->pedidos->marcarEntregado($pedido, $comprobante);
                }

                return $comprobante;
            });
        } catch (ErrorDeNegocio $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', 'No se pudo registrar la venta. Intenta de nuevo.');
        }

        if ($claveCache) {
            Cache::put($claveCache, ['id' => $comprobante->id, 'firma' => $firma], now()->addHours(2));
        }

        if ($cotizacion) {
            $this->cotizaciones->marcarConvertida($cotizacion, $comprobante);
        }

        // el envio a SUNAT corre despues de responder para no demorar la caja
        if (in_array($comprobante->tipo_comprobante_codigo, ['01', '03'], true)) {
            EnviarComprobanteSunat::dispatchAfterResponse($comprobante->id);
        }

        return $this->respuestaVenta($comprobante, $esCredito, pedido: $pedido);
    }

    /** Vuelve al POS con el aviso y los datos de la venta para el modal de venta exitosa. */
    private function respuestaVenta(Comprobante $comprobante, bool $esCredito, bool $yaRegistrada = false, ?Pedido $pedido = null): RedirectResponse
    {
        $numero = "{$comprobante->serie}-".str_pad($comprobante->correlativo, 6, '0', STR_PAD_LEFT);
        $total = number_format((float) $comprobante->total, 2);
        // S/ o US$ según la moneda del comprobante
        $s = Moneda::simbolo($comprobante->moneda);

        $comprobante->loadMissing(['cliente:id,email,telefono', 'empresa:id,razon_social,nombre_comercial,facturacion_electronica']);

        // venta fiada: lo que el cliente dejo a cuenta en el momento y lo que le queda por pagar
        $abono = null;
        $saldo = null;
        if ($esCredito) {
            $comprobante->loadMissing('cuentaPorCobrar.cobros.medioPago');
            $abono = $comprobante->cuentaPorCobrar?->abonoInicial();
            // montoDocumento: en dólares, lo dejado a cuenta en dólares (monto es su equivalente en soles)
            // (totalACobrar: con detracción lo fiado es el neto; sin ella es el total, como siempre)
            $saldo = round($comprobante->totalACobrar() - (float) ($abono?->montoDocumento() ?? 0), 2);
        }

        $mensaje = match (true) {
            $yaRegistrada => "La venta {$numero} por {$s} {$total} ya estaba registrada; no se repitió.",
            $pedido !== null => "Pedido {$pedido->codigo()} entregado con {$numero} por S/ {$total}: adelanto S/ ".number_format($pedido->totalAdelantos(), 2).', cobrado ahora S/ '.number_format(max(0, $comprobante->totalACobrar() - $pedido->totalAdelantos()), 2).'.',
            $esCredito && $abono => "Venta {$numero} al crédito por {$s} {$total} registrada a \"{$comprobante->cliente_nombre}\": a cuenta {$s} ".number_format($abono->montoDocumento(), 2).", saldo {$s} ".number_format($saldo, 2).'.',
            $esCredito => "Venta {$numero} al crédito por {$s} {$total} registrada a \"{$comprobante->cliente_nombre}\".",
            default => "Venta {$numero} registrada por {$s} {$total}.",
        };

        // factura con detracción: el aviso dice cuánto deposita el cliente en el banco y cuánto paga al negocio
        $detraccion = $comprobante->tieneDetraccion() ? [
            'codigo' => trim((string) $comprobante->detraccion_codigo),
            'nombre' => Detracciones::etiqueta($comprobante->detraccion_codigo),
            'porcentaje' => (float) $comprobante->detraccion_porcentaje,
            // monto: en soles y sin decimales (lo que se deposita); monto_moneda: lo descontado del cobro, en la moneda de la venta
            'monto' => (float) $comprobante->detraccion_monto,
            'monto_moneda' => (float) $comprobante->detraccion_monto_moneda,
            'cuenta' => $comprobante->detraccion_cuenta,
        ] : null;

        // con detracción el aviso queda corto: los importes (lo que paga el cliente y lo que deposita) van en la
        // pantalla de venta exitosa, cada uno en su línea
        if ($detraccion && ! $yaRegistrada) {
            $mensaje = $pedido !== null
                ? "Pedido {$pedido->codigo()} entregado con la factura {$numero}."
                : "Factura {$numero} registrada.";
        }

        // factura con retención del IGV: igual, el aviso queda corto y los importes van en la venta exitosa
        $retencion = $comprobante->tieneRetencion() ? [
            'porcentaje' => (float) $comprobante->retencion_porcentaje,
            // en la moneda de la venta
            'monto' => (float) $comprobante->retencion_monto,
        ] : null;

        if ($retencion && ! $yaRegistrada) {
            $mensaje = $pedido !== null
                ? "Pedido {$pedido->codigo()} entregado con la factura {$numero}."
                : "Factura {$numero} registrada.";
        }

        return back()
            ->with('ticket', route('comprobantes.ticket', $comprobante))
            // datos para el modal de venta exitosa: vistas previas, estado SUNAT y envio al cliente
            ->with('venta', [
                'id' => $comprobante->id,
                'numero' => $numero,
                'tipo' => ['00' => 'Nota de venta', '01' => 'Factura', '03' => 'Boleta'][$comprobante->tipo_comprobante_codigo] ?? 'Comprobante',
                'electronico' => in_array($comprobante->tipo_comprobante_codigo, ['01', '03'], true),
                'envio_automatico' => (bool) $comprobante->empresa->facturacion_electronica,
                'total' => (float) $comprobante->total,
                // total, abono y saldo van en la moneda del comprobante
                'moneda' => $comprobante->monedaCodigo(),
                'tipo_cambio' => (float) $comprobante->tipo_cambio,
                'empresa' => $comprobante->empresa->nombre_comercial ?: $comprobante->empresa->razon_social,
                'cliente_email' => $comprobante->cliente?->email,
                'cliente_telefono' => $comprobante->cliente?->telefono,
                'enlace_publico' => ComprobanteController::enlacePublico($comprobante),
                'puntos' => $this->puntosDeLaVenta($comprobante),
                // venta fiada: abono dejado a cuenta (0 si no hubo) y saldo pendiente (null si fue al contado)
                'abono' => (float) ($abono?->montoDocumento() ?? 0),
                'abono_medio' => $abono?->medioPago?->nombre,
                'saldo' => $saldo,
                // entrega de un pedido: lo que ya estaba adelantado (el POS limpia el pedido cargado)
                'pedido' => $pedido ? ['id' => $pedido->id, 'codigo' => $pedido->codigo(), 'adelanto' => $pedido->totalAdelantos()] : null,
                // solo en facturas con detracción: sus datos y lo que el cliente paga al negocio (total menos lo detraído)
                ...($detraccion ? ['detraccion' => $detraccion, 'a_cobrar' => $comprobante->totalACobrar()] : []),
                // solo en facturas con retención del IGV: lo retenido y lo que el cliente paga al negocio
                ...($retencion ? ['retencion' => $retencion, 'a_cobrar' => $comprobante->totalACobrar()] : []),
            ])
            ->with('success', $mensaje);
    }
}
