<?php

namespace App\Http\Controllers;

use App\Models\Comprobante;
use App\Models\ComprobanteDetalle;
use App\Models\MovimientoInventario;
use App\Models\Producto;
use App\Models\UnidadMedida;
use App\Services\ReportesNegocioService;
use App\Support\ExportadorExcel;
use Barryvdh\Snappy\Facades\SnappyPdf;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ReporteController extends Controller
{
    private const ENTRADAS = ['compra', 'devolucion', 'ajuste', 'transferencia_entrada', 'mezcla_entrada'];

    private const TIPOS_KARDEX = [
        'compra' => 'Compra',
        'venta' => 'Venta',
        'ajuste' => 'Ajuste (entrada)',
        'merma' => 'Merma / salida',
        'devolucion' => 'Devolución (anulación)',
        'transferencia_entrada' => 'Transferencia entrada',
        'transferencia_salida' => 'Transferencia salida',
        'mezcla_entrada' => 'Obtenido de mezcla',
        'mezcla_salida' => 'Usado en mezcla',
        'mezcla_anulada' => 'Mezcla anulada',
    ];

    /**
     * Los reportes disponibles, agrupados como se muestran en pantalla.
     * sin_fechas = foto de hoy (no usa el rango) · producto = pide elegir un producto · agrupar = por día, semana o mes.
     */
    public const CATALOGO = [
        ['grupo' => 'Ventas', 'reportes' => [
            ['valor' => 'ventas', 'label' => 'Detalle de ventas', 'descripcion' => 'Cada comprobante emitido, con su cliente, condición y vendedor.'],
            ['valor' => 'ventas_productos', 'label' => 'Ventas con sus productos', 'descripcion' => 'Cada venta con los productos que llevó: cantidad, unidad y precio. Para revisarlas o emitir sus boletas de corrido.'],
            ['valor' => 'productos', 'label' => 'Por producto', 'descripcion' => 'Qué productos se venden más y cuánto pesa cada uno en tu venta.'],
            ['valor' => 'categorias', 'label' => 'Por categoría', 'descripcion' => 'Venta, costo y utilidad de cada categoría de productos.'],
            ['valor' => 'vendedores', 'label' => 'Por vendedor', 'descripcion' => 'Cuánto vendió cada persona, su ticket promedio y la utilidad que dejó.'],
            ['valor' => 'canales', 'label' => 'Por canal', 'descripcion' => 'Cuánto se vendió en tienda y cuánto online.', 'solo_canal' => true],
            ['valor' => 'horas', 'label' => 'Por hora', 'descripcion' => 'A qué horas del día vendes más, para organizar a tu personal.'],
            ['valor' => 'dias', 'label' => 'Por día de la semana', 'descripcion' => 'Qué días de la semana son los más fuertes.'],
        ]],
        ['grupo' => 'Ganancias', 'reportes' => [
            ['valor' => 'utilidad', 'label' => 'Utilidad por período', 'descripcion' => 'Cuánto vendiste, cuánto te costó y cuánto ganaste por día, semana o mes.', 'agrupar' => true],
            ['valor' => 'margen', 'label' => 'Margen por producto', 'descripcion' => 'Qué productos te dejan más ganancia.'],
        ]],
        ['grupo' => 'Clientes', 'reportes' => [
            ['valor' => 'clientes', 'label' => 'Los que más compran', 'descripcion' => 'Tus mejores clientes: cuántas veces compraron, cuánto y cuándo fue la última vez.'],
            ['valor' => 'cobranza', 'label' => 'Cuentas por cobrar', 'descripcion' => 'Quién te debe hoy y cuánto tiempo lleva cada deuda.', 'sin_fechas' => true],
        ]],
        ['grupo' => 'Caja', 'reportes' => [
            ['valor' => 'caja', 'label' => 'Por medio de pago', 'descripcion' => 'Cuánto entró y salió en efectivo, Yape, tarjeta y los demás medios.'],
        ]],
        ['grupo' => 'Inventario', 'reportes' => [
            ['valor' => 'kardex', 'label' => 'Kardex', 'descripcion' => 'Entradas, salidas y saldo de un producto, movimiento por movimiento.', 'producto' => true],
        ]],
        ['grupo' => 'Contabilidad', 'reportes' => [
            ['valor' => 'libro', 'label' => 'Registro de ventas', 'descripcion' => 'Boletas, facturas y notas de crédito con el detalle que pide tu contador.'],
        ]],
    ];

    public function __construct(private readonly ReportesNegocioService $negocio) {}

    public function index(Request $request): Response
    {
        [$tipo, $desde, $hasta, $productoId, $agrupar] = $this->filtros($request);
        $datos = $this->construir($request, $tipo, $desde, $hasta, $productoId, $agrupar);

        return Inertia::render('Reportes/Index', [
            // agrupar: lo que se aplicó de verdad (si no se eligió, sale del largo del rango)
            'filtros' => ['tipo' => $tipo, 'desde' => $desde, 'hasta' => $hasta, 'producto_id' => $productoId, 'agrupar' => $datos['agrupar'] ?? null, 'sucursal_id' => $this->sucursalKardex($request)],
            'catalogo' => $this->catalogo($request),
            // el kardex es de una sola sucursal: viendo "todas" se elige aquí
            'sucursalesKardex' => $this->sucursalDeTrabajo($request) ? [] : $this->contextoSucursal($request)->accesibles->map(fn ($s) => ['id' => $s->id, 'nombre' => $s->nombre])->values(),
            'datos' => $datos,
            // nombre de cada unidad (NIU -> Unidad) para la ventana de productos de una venta
            'unidades' => UnidadMedida::pluck('nombre', 'codigo')->mapWithKeys(fn ($nombre, $codigo) => [trim($codigo) => $nombre]),
            'productos' => Producto::query()
                ->where('empresa_id', $request->user()->empresa_id)
                ->where('controla_stock', true)
                ->orderBy('nombre')
                ->get(['id', 'nombre', 'codigo_interno']),
        ]);
    }

    public function exportar(Request $request)
    {
        [$tipo, $desde, $hasta, $productoId, $agrupar] = $this->filtros($request);
        $formato = $request->query('formato') === 'pdf' ? 'pdf' : 'xlsx';

        $datos = $this->construir($request, $tipo, $desde, $hasta, $productoId, $agrupar);
        // los reportes que son una foto de hoy traen su propio periodo ("Al 03/10/2026")
        $porFechas = ! isset($datos['periodo']);
        $nombre = $porFechas ? "reporte-{$tipo}-{$desde}-a-{$hasta}" : "reporte-{$tipo}-".now()->toDateString();
        $subtitulo = ($datos['periodo'] ?? "Del {$desde} al {$hasta}").($datos['contexto'] ?? null ? " · {$datos['contexto']}" : '');

        if ($formato === 'xlsx') {
            return (new ExportadorExcel)
                ->hoja($datos['titulo'], $datos['titulo'], $subtitulo, $datos['columnas'], $datos['filas'], $datos['resumen'])
                ->descargar($nombre);
        }

        return SnappyPdf::loadView('pdf.reporte', [
            'empresa' => $request->user()->empresa,
            'titulo' => $datos['titulo'],
            'subtitulo' => $subtitulo,
            'columnas' => $datos['columnas'],
            'filas' => $datos['filas'],
            'resumen' => $datos['resumen'],
        ])
            ->setOption('encoding', 'utf-8')
            ->setOption('page-size', 'A4')
            ->setOption('orientation', count($datos['columnas']) > 6 ? 'Landscape' : 'Portrait')
            ->download("{$nombre}.pdf");
    }

    // ---------------------------------------------------------------

    /** El reporte por canal solo se ofrece a quien usa la opción (o la usó: su historial sigue a mano). */
    private function catalogo(Request $request): array
    {
        if ($request->user()->empresa->usaCanalVenta()) {
            return self::CATALOGO;
        }

        return array_map(function ($grupo) {
            $grupo['reportes'] = array_values(array_filter($grupo['reportes'], fn ($r) => empty($r['solo_canal'])));

            return $grupo;
        }, self::CATALOGO);
    }

    private function filtros(Request $request): array
    {
        // fechas invalidas o rangos de mas de un ano no llegan a la consulta
        $request->validate([
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date', 'after_or_equal:desde', function ($atributo, $valor, $falla) use ($request) {
                $desde = $request->query('desde');
                if ($desde && $valor && Carbon::parse($desde)->diffInDays(Carbon::parse($valor)) > 366) {
                    $falla('El rango no puede superar un año.');
                }
            }],
            'producto_id' => ['nullable', 'uuid'],
        ], [
            'desde.date' => 'La fecha inicial no es válida.',
            'hasta.date' => 'La fecha final no es válida.',
            'hasta.after_or_equal' => 'La fecha final debe ser igual o posterior a la inicial.',
        ]);

        $tipos = collect($this->catalogo($request))->flatMap(fn ($grupo) => array_column($grupo['reportes'], 'valor'));
        $tipo = $tipos->contains($request->query('tipo')) ? $request->query('tipo') : 'ventas';

        $desde = $request->query('desde') ?: now()->startOfMonth()->toDateString();
        $hasta = $request->query('hasta') ?: now()->toDateString();

        $agrupar = in_array($request->query('agrupar'), ['dia', 'semana', 'mes'], true) ? $request->query('agrupar') : null;

        return [$tipo, $desde, $hasta, $request->query('producto_id'), $agrupar];
    }

    private function construir(Request $request, string $tipo, string $desde, string $hasta, ?string $productoId, ?string $agrupar = null): array
    {
        $empresaId = $request->user()->empresa_id;
        $sucursalIds = $this->sucursalesConsulta($request); // null = toda la empresa

        return match ($tipo) {
            'libro' => $this->reporteLibroVentas($request, $desde, $hasta),
            'margen' => $this->reporteMargen($request, $desde, $hasta),
            'kardex' => $this->reporteKardex($request, $desde, $hasta, $productoId),
            'productos' => $this->negocio->porProducto($empresaId, $sucursalIds, $desde, $hasta),
            'categorias' => $this->negocio->porCategoria($empresaId, $sucursalIds, $desde, $hasta),
            'vendedores' => $this->negocio->porVendedor($empresaId, $sucursalIds, $desde, $hasta),
            'canales' => $this->negocio->porCanal($empresaId, $sucursalIds, $desde, $hasta),
            'horas' => $this->negocio->porHora($empresaId, $sucursalIds, $desde, $hasta),
            'dias' => $this->negocio->porDiaSemana($empresaId, $sucursalIds, $desde, $hasta),
            'utilidad' => $this->negocio->utilidadPorPeriodo($empresaId, $sucursalIds, $desde, $hasta, $agrupar),
            'clientes' => $this->negocio->clientesQueMasCompran($empresaId, $sucursalIds, $desde, $hasta),
            'cobranza' => $this->negocio->cobranzaPorAntiguedad($empresaId, $sucursalIds),
            'caja' => $this->negocio->cajaPorMedioDePago($empresaId, $sucursalIds, $desde, $hasta),
            'ventas_productos' => $this->reporteVentasConProductos($request, $desde, $hasta),
            default => $this->reporteVentas($request, $desde, $hasta),
        };
    }

    /**
     * Registro de ventas con el detalle que pide el contador (y el PLE 14.1):
     * solo comprobantes electrónicos, anulados con importe cero, notas de
     * crédito en negativo y con el documento que modifican.
     */
    private function reporteLibroVentas(Request $request, string $desde, string $hasta): array
    {
        $comprobantes = Comprobante::query()
            ->where('empresa_id', $request->user()->empresa_id)
            ->when($this->sucursalesConsulta($request), fn ($q, $ids) => $q->whereIn('sucursal_id', $ids))
            ->whereIn('tipo_comprobante_codigo', ['01', '03', '07'])
            ->whereBetween('fecha_emision', [$desde, $hasta])
            ->with([
                'sunat:comprobante_id,estado',
                'comprobanteRef:id,tipo_comprobante_codigo,serie,correlativo,fecha_emision',
            ])
            ->orderBy('fecha_emision')
            ->orderBy('tipo_comprobante_codigo')
            ->orderBy('serie')
            ->orderBy('correlativo')
            ->get();

        $estadosSunat = [
            'aceptado' => 'Aceptado', 'observado' => 'Aceptado con obs.', 'rechazado' => 'Rechazado',
            'pendiente' => 'Pendiente', 'baja_pendiente' => 'Baja en proceso', 'baja' => 'Dado de baja',
        ];

        $monto = function (Comprobante $c, string $campo): float {
            if ($c->estado === 'anulado') {
                return 0.0;
            }

            return ($c->tipo_comprobante_codigo === '07' ? -1 : 1) * (float) $c->{$campo};
        };

        $filas = $comprobantes->map(fn (Comprobante $c) => [
            $c->fecha_emision->format('d/m/Y'),
            $c->tipo_comprobante_codigo,
            $c->serie,
            str_pad($c->correlativo, 8, '0', STR_PAD_LEFT),
            trim((string) $c->cliente_tipo_doc) ?: '0',
            $c->cliente_numero_doc ?: '-',
            $c->estado === 'anulado' ? 'ANULADO' : ($c->cliente_nombre ?: 'CLIENTES VARIOS'),
            number_format($monto($c, 'total_gravado'), 2, '.', ''),
            number_format($monto($c, 'total_exonerado'), 2, '.', ''),
            number_format($monto($c, 'total_inafecto'), 2, '.', ''),
            number_format($monto($c, 'total_igv'), 2, '.', ''),
            number_format($monto($c, 'total'), 2, '.', ''),
            $c->estado === 'anulado' ? 'Anulado' : 'Emitido',
            $estadosSunat[$c->sunat?->estado ?? 'pendiente'] ?? '-',
            $c->comprobanteRef?->tipo_comprobante_codigo ?? '',
            $c->comprobanteRef ? "{$c->comprobanteRef->serie}-".str_pad($c->comprobanteRef->correlativo, 8, '0', STR_PAD_LEFT) : '',
            $c->comprobanteRef?->fecha_emision?->format('d/m/Y') ?? '',
        ])->values();

        $suma = fn (string $campo) => $comprobantes->sum(fn ($c) => $monto($c, $campo));

        return [
            'titulo' => 'Registro de ventas',
            'columnas' => [
                'Fecha', 'Tipo', 'Serie', 'Número', 'Tipo doc.', 'Nº doc.', 'Cliente',
                'Base gravada', 'Exonerado', 'Inafecto', 'IGV', 'Total', 'Estado', 'SUNAT',
                'Ref. tipo', 'Ref. número', 'Ref. fecha',
            ],
            'filas' => $filas,
            'resumen' => [
                ['etiqueta' => 'Comprobantes', 'valor' => (string) $comprobantes->count()],
                ['etiqueta' => 'Base gravada', 'valor' => 'S/ '.number_format($suma('total_gravado'), 2)],
                ['etiqueta' => 'Exonerado + inafecto', 'valor' => 'S/ '.number_format($suma('total_exonerado') + $suma('total_inafecto'), 2)],
                ['etiqueta' => 'IGV', 'valor' => 'S/ '.number_format($suma('total_igv'), 2)],
                ['etiqueta' => 'Total', 'valor' => 'S/ '.number_format($suma('total'), 2)],
            ],
        ];
    }

    private function reporteVentas(Request $request, string $desde, string $hasta): array
    {
        $comprobantes = Comprobante::query()
            ->where('empresa_id', $request->user()->empresa_id)
            ->when($this->sucursalesConsulta($request), fn ($q, $ids) => $q->whereIn('sucursal_id', $ids))
            ->where('estado', 'emitido')
            ->whereBetween('fecha_emision', [$desde, $hasta])
            ->with('usuario:id,nombre_completo')
            ->orderBy('fecha_emision')
            ->orderBy('correlativo')
            ->get();

        $tipos = ['00' => 'Nota de venta', '01' => 'Factura', '03' => 'Boleta', '07' => 'Nota de crédito'];

        // las notas de credito aparecen con importe negativo y restan del total
        $signo = fn ($c) => $c->tipo_comprobante_codigo === '07' ? -1 : 1;

        return [
            'titulo' => 'Ventas por rango de fechas',
            'columnas' => ['Fecha', 'Comprobante', 'Tipo', 'Cliente', 'Condición', 'Vendedor', 'Total'],
            'filas' => $comprobantes->map(fn ($c) => [
                $c->fecha_emision->format('d/m/Y'),
                "{$c->serie}-".str_pad($c->correlativo, 6, '0', STR_PAD_LEFT),
                $tipos[$c->tipo_comprobante_codigo] ?? $c->tipo_comprobante_codigo,
                $c->cliente_nombre ?? 'Público general',
                $c->es_credito ? 'Crédito' : 'Contado',
                $c->usuario?->nombre_completo ?? '—',
                number_format($signo($c) * (float) $c->total, 2),
            ])->values(),
            // el comprobante de cada fila: la pantalla pone un ojito que muestra sus productos (no va a la exportación)
            'ver' => $comprobantes->pluck('id')->values(),
            'resumen' => [
                ['etiqueta' => 'Comprobantes', 'valor' => (string) $comprobantes->where('tipo_comprobante_codigo', '!=', '07')->count()],
                ['etiqueta' => 'Total vendido', 'valor' => 'S/ '.number_format($comprobantes->sum(fn ($c) => $signo($c) * (float) $c->total), 2)],
                ['etiqueta' => 'IGV', 'valor' => 'S/ '.number_format($comprobantes->sum(fn ($c) => $signo($c) * (float) $c->total_igv), 2)],
                ['etiqueta' => 'Descuentos', 'valor' => 'S/ '.number_format($comprobantes->sum(fn ($c) => $signo($c) * (float) $c->total_descuentos), 2)],
            ],
        ];
    }

    /**
     * Cada venta con los productos que llevó, una fila por producto y en el orden de las ventas. Sirve para
     * revisarlas o para emitir sus boletas en otro sistema sin abrir venta por venta.
     */
    private function reporteVentasConProductos(Request $request, string $desde, string $hasta): array
    {
        $comprobantes = Comprobante::query()
            ->where('empresa_id', $request->user()->empresa_id)
            ->when($this->sucursalesConsulta($request), fn ($q, $ids) => $q->whereIn('sucursal_id', $ids))
            ->where('estado', 'emitido')
            ->whereBetween('fecha_emision', [$desde, $hasta])
            ->with(['detalles' => fn ($q) => $q->orderBy('id')->select('id', 'comprobante_id', 'descripcion', 'unidad_codigo', 'cantidad', 'precio_unitario', 'total')])
            ->orderBy('fecha_emision')
            ->orderBy('serie')
            ->orderBy('correlativo')
            ->get(['id', 'tipo_comprobante_codigo', 'serie', 'correlativo', 'fecha_emision', 'cliente_nombre', 'total']);

        $tipos = ['00' => 'Nota de venta', '01' => 'Factura', '03' => 'Boleta', '07' => 'Nota de crédito'];
        $unidades = UnidadMedida::pluck('nombre', 'codigo')->mapWithKeys(fn ($nombre, $codigo) => [trim($codigo) => $nombre]);
        $cantidad = fn ($n) => rtrim(rtrim(number_format((float) $n, 3, '.', ','), '0'), '.');

        $filas = collect();
        $ver = collect();
        foreach ($comprobantes as $c) {
            // las notas de crédito restan: lo devuelto sale en negativo
            $signo = $c->tipo_comprobante_codigo === '07' ? -1 : 1;
            foreach ($c->detalles as $d) {
                $filas->push([
                    $c->fecha_emision->format('d/m/Y'),
                    "{$c->serie}-".str_pad($c->correlativo, 6, '0', STR_PAD_LEFT),
                    $tipos[$c->tipo_comprobante_codigo] ?? $c->tipo_comprobante_codigo,
                    $c->cliente_nombre ?? 'Público general',
                    $d->descripcion,
                    $unidades[trim((string) $d->unidad_codigo)] ?? trim((string) $d->unidad_codigo),
                    $cantidad($signo * (float) $d->cantidad),
                    number_format((float) $d->precio_unitario, 2),
                    number_format($signo * (float) $d->total, 2),
                ]);
                $ver->push($c->id);
            }
        }

        $ventas = $comprobantes->where('tipo_comprobante_codigo', '!=', '07');

        return [
            'titulo' => 'Ventas con sus productos',
            'columnas' => ['Fecha', 'Comprobante', 'Tipo', 'Cliente', 'Producto', 'Unidad', 'Cantidad', 'P. unitario', 'Total'],
            'numericas' => [6, 7, 8],
            'filas' => $filas->values(),
            'ver' => $ver->values(),
            'resumen' => [
                ['etiqueta' => 'Ventas', 'valor' => (string) $ventas->count()],
                ['etiqueta' => 'Productos vendidos', 'valor' => (string) $filas->count()],
                ['etiqueta' => 'Total vendido', 'valor' => 'S/ '.number_format($comprobantes->sum(fn ($c) => ($c->tipo_comprobante_codigo === '07' ? -1 : 1) * (float) $c->total), 2)],
            ],
        ];
    }

    /** Los productos de una venta, para el ojito de los reportes de ventas. */
    public function venta(Request $request, Comprobante $comprobante): JsonResponse
    {
        abort_unless($comprobante->empresa_id === $request->user()->empresa_id, 404);
        // quien solo ve algunas sucursales no abre ventas de otra
        $sucursales = $this->sucursalesConsulta($request);
        abort_if($sucursales !== null && ! in_array($comprobante->sucursal_id, $sucursales, true), 404);

        $comprobante->load(['detalles' => fn ($q) => $q->orderBy('id')->select('id', 'comprobante_id', 'descripcion', 'unidad_codigo', 'cantidad', 'precio_unitario', 'total')]);
        $tipos = ['00' => 'Nota de venta', '01' => 'Factura', '03' => 'Boleta', '07' => 'Nota de crédito'];

        return response()->json([
            'numero' => "{$comprobante->serie}-".str_pad($comprobante->correlativo, 6, '0', STR_PAD_LEFT),
            'tipo' => $tipos[$comprobante->tipo_comprobante_codigo] ?? $comprobante->tipo_comprobante_codigo,
            'fecha' => $comprobante->fecha_emision->format('d/m/Y'),
            'cliente' => $comprobante->cliente_nombre ?? 'Público general',
            'total' => (float) $comprobante->total,
            'detalles' => $comprobante->detalles->map(fn ($d) => [
                'id' => $d->id,
                'descripcion' => $d->descripcion,
                'unidad_codigo' => trim((string) $d->unidad_codigo),
                'cantidad' => (float) $d->cantidad,
                'precio_unitario' => (float) $d->precio_unitario,
                'total' => (float) $d->total,
            ])->values(),
        ]);
    }

    private function reporteMargen(Request $request, string $desde, string $hasta): array
    {
        // los detalles de una nota de credito revierten la venta y el costo de lo devuelto
        $signo = "(CASE WHEN comprobantes.tipo_comprobante_codigo = '07' THEN -1 ELSE 1 END)";

        $filas = ComprobanteDetalle::query()
            ->join('comprobantes', 'comprobantes.id', '=', 'comprobante_detalles.comprobante_id')
            ->join('productos', 'productos.id', '=', 'comprobante_detalles.producto_id')
            ->where('comprobantes.empresa_id', $request->user()->empresa_id)
            ->when($this->sucursalesConsulta($request), fn ($q, $ids) => $q->whereIn('comprobantes.sucursal_id', $ids))
            ->where('comprobantes.estado', 'emitido')
            ->whereBetween('comprobantes.fecha_emision', [$desde, $hasta])
            ->groupBy('productos.id', 'productos.nombre')
            ->selectRaw("
                productos.nombre,
                SUM({$signo} * comprobante_detalles.cantidad) as cantidad,
                SUM({$signo} * comprobante_detalles.total) as venta,
                SUM({$signo} * comprobante_detalles.costo_unitario * comprobante_detalles.cantidad) as costo
            ")
            ->orderByRaw("SUM({$signo} * (comprobante_detalles.total - comprobante_detalles.costo_unitario * comprobante_detalles.cantidad)) desc")
            ->get();

        $ventaTotal = (float) $filas->sum('venta');
        $costoTotal = (float) $filas->sum('costo');

        return [
            'titulo' => 'Margen por producto',
            'columnas' => ['Producto', 'Cant. vendida', 'Venta', 'Costo (FIFO)', 'Margen', 'Margen %'],
            'filas' => $filas->map(function ($fila) {
                $margen = (float) $fila->venta - (float) $fila->costo;

                return [
                    $fila->nombre,
                    rtrim(rtrim(number_format((float) $fila->cantidad, 3), '0'), '.'),
                    number_format((float) $fila->venta, 2),
                    number_format((float) $fila->costo, 2),
                    number_format($margen, 2),
                    ((float) $fila->venta > 0 ? number_format($margen / (float) $fila->venta * 100, 1) : '0.0').'%',
                ];
            })->values(),
            'resumen' => [
                ['etiqueta' => 'Venta total', 'valor' => 'S/ '.number_format($ventaTotal, 2)],
                ['etiqueta' => 'Costo total', 'valor' => 'S/ '.number_format($costoTotal, 2)],
                ['etiqueta' => 'Margen', 'valor' => 'S/ '.number_format($ventaTotal - $costoTotal, 2)],
                ['etiqueta' => 'Margen %', 'valor' => ($ventaTotal > 0 ? number_format(($ventaTotal - $costoTotal) / $ventaTotal * 100, 1) : '0.0').'%'],
            ],
        ];
    }

    /** Sucursal del kardex: ?sucursal_id= (viendo "todas"), si no la del selector, si no la predeterminada. */
    private function sucursalKardex(Request $request): ?string
    {
        return $this->sucursalElegida($request, 'sucursal_id');
    }

    private function reporteKardex(Request $request, string $desde, string $hasta, ?string $productoId): array
    {
        $usuario = $request->user();
        $sucursalId = $this->sucursalKardex($request);

        $producto = $productoId
            ? Producto::where('empresa_id', $usuario->empresa_id)->find($productoId)
            : null;

        if (! $producto) {
            return [
                'titulo' => 'Kardex de producto',
                'contexto' => null,
                'columnas' => ['Fecha', 'Tipo', 'Entrada', 'Salida', 'Costo unit.', 'Saldo', 'Usuario'],
                'filas' => collect(),
                'resumen' => [],
            ];
        }

        $base = MovimientoInventario::query()
            ->where('producto_id', $producto->id)
            ->where('sucursal_id', $sucursalId);

        // saldo antes del rango: entradas - salidas
        $previos = (clone $base)->whereDate('creado_en', '<', $desde)->get(['tipo', 'cantidad']);
        $saldo = $previos->reduce(
            fn ($acumulado, $m) => $acumulado + (in_array($m->tipo, self::ENTRADAS, true) ? 1 : -1) * (float) $m->cantidad,
            0.0,
        );
        $saldoInicial = $saldo;

        $movimientos = (clone $base)
            ->whereDate('creado_en', '>=', $desde)
            ->whereDate('creado_en', '<=', $hasta)
            ->with('usuario:id,nombre_completo')
            ->orderBy('creado_en')
            ->get();

        $entradas = 0.0;
        $salidas = 0.0;

        $filas = $movimientos->map(function ($m) use (&$saldo, &$entradas, &$salidas) {
            $esEntrada = in_array($m->tipo, self::ENTRADAS, true);
            $cantidad = (float) $m->cantidad;
            $saldo += $esEntrada ? $cantidad : -$cantidad;
            $esEntrada ? $entradas += $cantidad : $salidas += $cantidad;

            $numero = fn ($v) => rtrim(rtrim(number_format($v, 3), '0'), '.');

            return [
                $m->creado_en->format('d/m/Y H:i'),
                // el motivo que escribió quien ajustó el stock, si lo dejó
                (self::TIPOS_KARDEX[$m->tipo] ?? $m->tipo).($m->observacion ? " · {$m->observacion}" : ''),
                $esEntrada ? $numero($cantidad) : '',
                $esEntrada ? '' : $numero($cantidad),
                $m->costo_unitario !== null ? number_format((float) $m->costo_unitario, 2) : '',
                $numero($saldo),
                $m->usuario?->nombre_completo ?? '—',
            ];
        })->values();

        $numero = fn ($v) => rtrim(rtrim(number_format($v, 3), '0'), '.');

        return [
            'titulo' => 'Kardex de producto',
            'contexto' => $producto->nombre,
            'columnas' => ['Fecha', 'Tipo', 'Entrada', 'Salida', 'Costo unit.', 'Saldo', 'Usuario'],
            'filas' => $filas,
            'resumen' => [
                ['etiqueta' => 'Saldo inicial', 'valor' => $numero($saldoInicial)],
                ['etiqueta' => 'Entradas', 'valor' => $numero($entradas)],
                ['etiqueta' => 'Salidas', 'valor' => $numero($salidas)],
                ['etiqueta' => 'Saldo final', 'valor' => $numero($saldo)],
            ],
        ];
    }
}
