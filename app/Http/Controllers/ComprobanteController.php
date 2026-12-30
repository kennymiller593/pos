<?php

namespace App\Http\Controllers;

use App\Exceptions\ErrorDeNegocio;
use App\Jobs\EnviarComprobantePorCorreo;
use App\Jobs\EnviarComprobanteSunat;
use App\Models\Auditoria;
use App\Models\Cliente;
use App\Models\Comprobante;
use App\Models\ComprobanteSunat;
use App\Models\MedioPago;
use App\Models\MovimientoPuntos;
use App\Models\UnidadMedida;
use App\Models\Usuario;
use App\Services\ComprobantePdfService;
use App\Services\NotaCreditoService;
use App\Services\SerieService;
use App\Services\SunatService;
use App\Services\VentaService;
use App\Support\Detracciones;
use App\Support\ExportadorExcel;
use App\Support\Moneda;
use Barryvdh\Snappy\Facades\SnappyPdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ComprobanteController extends Controller
{
    public function __construct(
        private readonly VentaService $ventas,
        private readonly ComprobantePdfService $pdf,
    ) {}

    public function index(Request $request): Response
    {
        [$consulta, $filtros, $orden, $dir] = $this->consulta($request);

        $comprobantes = $consulta
            ->with([
                'usuario:id,nombre_completo',
                'sucursal:id,nombre',
                'cliente:id,email',
                'detalles:id,comprobante_id,descripcion,unidad_codigo,cantidad,precio_unitario,total,icbper',
                // monto va en soles; en ventas en dólares monto_origen trae lo pagado en dólares
                'pagos:id,comprobante_id,medio_pago_codigo,monto,referencia,moneda,monto_origen,tipo_cambio',
                'pagos.medioPago:codigo,nombre',
                'sunat:comprobante_id,estado,mensaje_sunat,intentos,enviado_en,xml_url,cdr_url,ticket',
                'notas' => fn ($q) => $q
                    ->select('id', 'comprobante_ref_id', 'serie', 'correlativo', 'motivo_nota', 'total', 'estado', 'tipo_comprobante_codigo', 'creado_en')
                    ->where('estado', 'emitido')
                    ->orderBy('creado_en')
                    ->with('sunat:comprobante_id,estado,mensaje_sunat'),
            ])
            ->paginate(15)
            ->withQueryString();

        // equipos con serie / IMEI que siguen vendidos en cada línea: la nota de crédito por ítem elige cuál vuelve
        $vendidas = app(SerieService::class)->vendidasPorDetalle($comprobantes->getCollection()->flatMap(fn ($c) => $c->detalles->pluck('id'))->all());
        foreach ($comprobantes as $comprobante) {
            foreach ($comprobante->detalles as $detalle) {
                $detalle->setAttribute('series_vendidas', ($vendidas->get($detalle->id) ?? collect())
                    ->map(fn ($s) => ['id' => $s->id, 'numero_serie' => $s->numero_serie, 'serie_alterna' => $s->serie_alterna])->values());
            }

            // solo en facturas con detracción: su estado (por_depositar | depositada), el nombre del bien o servicio
            // y lo que el cliente paga al negocio (total menos lo detraído)
            if ($comprobante->tieneDetraccion()) {
                $comprobante->setAttribute('detraccion_estado', $comprobante->detraccionEstado());
                $comprobante->setAttribute('detraccion_nombre', Detracciones::etiqueta($comprobante->detraccion_codigo));
                $comprobante->setAttribute('a_cobrar', $comprobante->totalACobrar());
            }

            // solo en facturas con retención del IGV: su estado (sin_comprobante | con_comprobante), la base
            // y lo que el cliente paga al negocio (total menos lo retenido)
            if ($comprobante->tieneRetencion()) {
                $comprobante->setAttribute('retencion_estado', $comprobante->retencionEstado());
                $comprobante->setAttribute('retencion_base', $comprobante->retencionBase());
                $comprobante->setAttribute('a_cobrar', $comprobante->totalACobrar());
            }
        }

        return Inertia::render('Comprobantes/Index', [
            'comprobantes' => $comprobantes,
            'filtros' => $filtros,
            'usaCanalVenta' => $request->user()->empresa->usaCanalVenta(),
            'orden' => ['columna' => $orden, 'dir' => $dir],
            'mediosPago' => MedioPago::elegibles()->orderBy('nombre')->get(['codigo', 'nombre', 'requiere_referencia']),
            // devolver por nota de crédito un comprobante en dólares: sale por un medio en dólares
            // (solo se cargan si la página lista alguno en dólares)
            'mediosPagoUsd' => $comprobantes->getCollection()->contains(fn (Comprobante $c) => $c->esDolares())
                ? MedioPago::elegiblesEn(Moneda::USD)->orderBy('nombre')->get(['codigo', 'nombre', 'requiere_referencia'])
                : [],
            // nombre de cada unidad para el detalle (KGM -> Kilogramo)
            'unidades' => UnidadMedida::pluck('nombre', 'codigo'),
        ]);
    }

    /** La lista con sus filtros y orden (la comparten la pantalla y la exportacion). */
    private function consulta(Request $request): array
    {
        $filtros = $request->only(['buscar', 'tipo', 'estado', 'sunat', 'condicion', 'canal']);
        // rango de fechas de emision (AAAA-MM-DD); una fecha mal escrita se ignora
        foreach (['desde', 'hasta'] as $campo) {
            $valor = (string) $request->query($campo);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor) && strtotime($valor)) {
                $filtros[$campo] = $valor;
            }
        }

        // orden por columna (?orden=total&dir=asc); por defecto, lo mas reciente primero
        $orden = in_array($request->query('orden'), array_keys(self::ORDENES), true) ? $request->query('orden') : 'fecha';
        $dir = $request->query('dir') === 'asc' ? 'asc' : 'desc';
        // n.º de orden de compra del cliente (opción por empresa): solo entonces el buscador también mira esa
        // columna; sin la opción la consulta es la de siempre
        $conOrdenCliente = (bool) $request->user()->empresa->orden_cliente_activo;

        $consulta = Comprobante::query()
            ->where('empresa_id', $request->user()->empresa_id)
            // la sucursal elegida en el selector (null = todas las que puede ver)
            ->when($this->sucursalesConsulta($request), fn ($q, $ids) => $q->whereIn('sucursal_id', $ids))
            // las notas de credito no se listan sueltas: viajan dentro de su comprobante original
            ->where('tipo_comprobante_codigo', '!=', '07')
            ->when($filtros['buscar'] ?? null, function ($q, $buscar) use ($conOrdenCliente) {
                $buscar = trim($buscar);
                $q->where(function ($w) use ($buscar, $conOrdenCliente) {
                    // numero completo "NV01-000007" o "B001-7": serie exacta y correlativo
                    if (preg_match('/^([A-Za-z0-9]+)\s*-\s*0*(\d+)$/', $buscar, $partes)) {
                        // (un correlativo de más de 9 cifras no existe y no cabe en la columna INTEGER: no se compara)
                        if (strlen($partes[2]) <= 9) {
                            $w->where(fn ($c) => $c->where('serie', 'ilike', $partes[1])->where('correlativo', (int) $partes[2]));
                        } else {
                            $w->whereRaw('false');
                        }
                        // un n.º de orden del cliente también puede tener esa forma ("OC-2025", "OC-5100000889")
                        if ($conOrdenCliente) {
                            $w->orWhere('orden_compra_cliente', 'ilike', "{$buscar}%");
                        }

                        return;
                    }
                    $w->where('serie', 'ilike', "%{$buscar}%")
                        ->orWhere('cliente_nombre', 'ilike', "%{$buscar}%")
                        ->orWhere('cliente_numero_doc', 'ilike', "{$buscar}%");
                    if ($conOrdenCliente) {
                        $w->orWhere('orden_compra_cliente', 'ilike', "{$buscar}%");
                    }
                    // (un número que no cabe en el correlativo, como un RUC o un n.º de orden, no se compara con él:
                    // la columna es INTEGER y la consulta fallaría)
                    if (is_numeric($buscar) && abs((float) $buscar) <= 2147483647) {
                        $w->orWhere('correlativo', (int) $buscar);
                    }
                });
            })
            ->when($filtros['desde'] ?? null, fn ($q, $desde) => $q->where('fecha_emision', '>=', $desde))
            ->when($filtros['hasta'] ?? null, fn ($q, $hasta) => $q->where('fecha_emision', '<=', $hasta))
            ->when($filtros['tipo'] ?? null, fn ($q, $tipo) => $q->where('tipo_comprobante_codigo', $tipo))
            ->when(in_array($filtros['canal'] ?? null, ['tienda', 'online'], true), fn ($q) => $q->where('canal_venta', $filtros['canal']))
            ->when($filtros['estado'] ?? null, fn ($q, $estado) => $q->where('estado', $estado))
            // contado o crédito
            ->when(in_array($filtros['condicion'] ?? null, ['contado', 'credito'], true), fn ($q) => $q->where('es_credito', $filtros['condicion'] === 'credito'))
            // "pendiente" agrupa lo que SUNAT aun no acepto: sin envio, pendiente o rechazado
            ->when($filtros['sunat'] ?? null, fn ($q, $sunat) => $sunat === 'pendiente'
                ? $q->whereIn('tipo_comprobante_codigo', ['01', '03'])
                    ->where(fn ($w) => $w->whereDoesntHave('sunat')->orWhereHas('sunat', fn ($s) => $s->whereIn('estado', ['pendiente', 'rechazado'])))
                : $q->whereHas('sunat', fn ($s) => $s->where('estado', $sunat)))
            ->tap(fn ($q) => $this->ordenar($q, $orden, $dir));

        return [$consulta, $filtros, $orden, $dir];
    }

    /** Excel con los comprobantes tal como se ven en la lista (mismos filtros y orden), sin paginar. */
    public function exportar(Request $request)
    {
        [$consulta, $filtros] = $this->consulta($request);

        $tipos = ['00' => 'Nota de venta', '01' => 'Factura', '03' => 'Boleta'];
        $sunat = ['aceptado' => 'Aceptado', 'observado' => 'Observado', 'rechazado' => 'Rechazado', 'pendiente' => 'Pendiente', 'baja_pendiente' => 'Baja en proceso', 'baja' => 'Dado de baja'];
        $total = 0.0;
        $cantidad = 0;
        // con la venta en dólares activa, dos columnas más al final: moneda y tipo de cambio de cada comprobante
        $conMoneda = (bool) $request->user()->empresa->moneda_usd_activo;
        // con las detracciones activas, cinco columnas más al final (vacías en los comprobantes que no la llevan)
        $conDetraccion = (bool) $request->user()->empresa->detraccion_activo;
        // con las retenciones activas, tres columnas más al final (vacías en los comprobantes que no la llevan)
        $conRetencion = (bool) $request->user()->empresa->retencion_activo;
        // con el impuesto a las bolsas activo, una columna más al final: el ICBPER, que va dentro del total
        $conIcbper = (bool) $request->user()->empresa->icbper_activo;

        $filas = $consulta
            ->with(['usuario:id,nombre_completo', 'sunat:comprobante_id,estado'])
            ->lazy(500)
            ->map(function (Comprobante $c) use ($tipos, $sunat, $conMoneda, $conDetraccion, $conRetencion, $conIcbper, &$total, &$cantidad) {
                if ($c->estado === 'emitido') {
                    // el total emitido se suma en soles (lo emitido en dólares, a su tipo de cambio)
                    $total += $c->totalEnSoles();
                    $cantidad++;
                }

                return [
                    "{$c->serie}-".str_pad((string) $c->correlativo, 6, '0', STR_PAD_LEFT),
                    $tipos[$c->tipo_comprobante_codigo] ?? $c->tipo_comprobante_codigo,
                    $c->fecha_emision->format('d/m/Y'),
                    substr((string) $c->hora_emision, 0, 5),
                    $c->cliente_nombre ?? 'Público general',
                    $c->cliente_numero_doc,
                    (float) $c->total_gravado,
                    (float) $c->total_exonerado,
                    (float) $c->total_inafecto,
                    (float) $c->total_igv,
                    (float) $c->total_descuentos,
                    (float) $c->total,
                    $c->es_credito ? 'Crédito' : 'Contado',
                    $c->estado === 'emitido' ? 'Emitido' : 'Anulado',
                    in_array($c->tipo_comprobante_codigo, ['01', '03'], true) ? ($sunat[$c->sunat?->estado ?? 'pendiente'] ?? 'Pendiente') : 'No aplica',
                    $c->usuario?->nombre_completo,
                    ['tienda' => 'Tienda', 'online' => 'Online'][$c->canal_venta] ?? '',
                    ...($conMoneda ? [$c->monedaCodigo(), (float) $c->tipo_cambio] : []),
                    ...($conDetraccion ? ($c->tieneDetraccion() ? [
                        Detracciones::etiqueta($c->detraccion_codigo),
                        (float) $c->detraccion_porcentaje,
                        (float) $c->detraccion_monto,
                        $c->detraccion_constancia,
                        $c->detraccion_fecha_pago?->format('d/m/Y'),
                    ] : [null, null, null, null, null]) : []),
                    // lo retenido va en la moneda del comprobante
                    ...($conRetencion ? ($c->tieneRetencion() ? [
                        (float) $c->retencion_monto,
                        $c->retencion_comprobante,
                        $c->retencion_fecha?->format('d/m/Y'),
                    ] : [null, null, null]) : []),
                    ...($conIcbper ? [(float) $c->total_icbper] : []),
                ];
            });

        // lazy(): las filas se generan al escribir, y el resumen recien queda completo al final
        $filas = $filas->all();

        $periodo = ($filtros['desde'] ?? null) || ($filtros['hasta'] ?? null)
            ? 'Del '.($filtros['desde'] ?? 'inicio').' al '.($filtros['hasta'] ?? 'hoy')
            : 'Todos los comprobantes';

        return (new ExportadorExcel)
            ->hoja(
                'Comprobantes',
                'Comprobantes',
                $periodo.' · '.now()->format('d/m/Y H:i'),
                ['Número', 'Tipo', 'Fecha', 'Hora', 'Cliente', 'Documento', 'Gravado', 'Exonerado', 'Inafecto', 'IGV', 'Descuentos', 'Total', 'Condición', 'Estado', 'SUNAT', 'Vendedor', 'Canal', ...($conMoneda ? ['Moneda', 'T.C.'] : []), ...($conDetraccion ? ['Detracción', 'Detracción %', 'Detracción S/', 'Constancia', 'Fecha de depósito'] : []), ...($conRetencion ? ['Retención', 'Comprobante de retención', 'Fecha de retención'] : []), ...($conIcbper ? ['ICBPER'] : [])],
                $filas,
                [
                    ['etiqueta' => 'Comprobantes emitidos', 'valor' => $cantidad],
                    ['etiqueta' => 'Total emitido', 'valor' => 'S/ '.number_format($total, 2)],
                ],
            )
            ->descargar('comprobantes-'.now()->format('Ymd-Hi'));
    }

    /** Columnas por las que se puede ordenar la lista. */
    private const ORDENES = [
        'numero' => null, 'tipo' => 'tipo_comprobante_codigo', 'fecha' => null, 'cliente' => 'cliente_nombre',
        'total' => 'total', 'condicion' => 'es_credito', 'estado' => 'estado', 'sunat' => null, 'vendedor' => null,
    ];

    private function ordenar($query, string $orden, string $dir): void
    {
        match ($orden) {
            'numero' => $query->orderBy('serie', $dir)->orderBy('correlativo', $dir),
            'fecha' => $query->orderBy('fecha_emision', $dir)->orderBy('hora_emision', $dir),
            'sunat' => $query->orderBy(ComprobanteSunat::select('estado')->whereColumn('comprobante_id', 'comprobantes.id'), $dir),
            'vendedor' => $query->orderBy(Usuario::select('nombre_completo')->whereColumn('id', 'comprobantes.usuario_id'), $dir),
            // "Publico general" (sin cliente) va al final al ordenar por nombre
            'cliente' => $query->orderByRaw("cliente_nombre IS NULL, cliente_nombre {$dir}"),
            default => $query->orderBy(self::ORDENES[$orden], $dir),
        };

        $query->orderByDesc('creado_en'); // desempate estable
    }

    /** Ticket imprimible en formato térmico de 80mm. */
    public function ticket(Request $request, Comprobante $comprobante)
    {
        abort_unless($comprobante->empresa_id === $request->user()->empresa_id, 403);

        $comprobante->load([
            'detalles:id,comprobante_id,descripcion,cantidad,precio_unitario,total',
            'detalles.series',
            'pagos.medioPago:codigo,nombre',
            'usuario:id,nombre_completo',
            'sucursal:id,nombre,direccion',
            'caja:id,ancho_ticket',
            'comprobanteRef:id,serie,correlativo,tipo_comprobante_codigo',
            'cuentaPorCobrar.cobros.medioPago:codigo,nombre',
        ]);

        $numero = "{$comprobante->serie}-".str_pad($comprobante->correlativo, 6, '0', STR_PAD_LEFT);
        $empresa = $request->user()->empresa;
        $logo = $empresa->logoParaTicket();
        $ancho = (int) ($comprobante->caja?->ancho_ticket ?? 80);
        $qr = $this->pdf->qr($comprobante, $empresa);
        $puntos = $this->puntosDelTicket($comprobante);
        // venta fiada con abono en el momento: el ticket muestra lo pagado a cuenta y el saldo
        $abono = $comprobante->cuentaPorCobrar?->abonoInicial();
        // factura sujeta a detracción: datos del bloque de detracción y el neto a pagar (null si no lleva)
        $detraccion = $this->pdf->detraccion($comprobante);
        // factura con retención del IGV: datos de su bloque y el neto a pagar (null si no lleva)
        $retencion = $this->pdf->retencion($comprobante);

        // impresion directa: la misma vista como HTML que se imprime solo desde el
        // navegador (con Chrome en --kiosk-printing sale a la termica sin dialogo)
        if ($request->query('formato') === 'html') {
            return view('pdf.ticket', [
                'comprobante' => $comprobante,
                'empresa' => $empresa,
                'numero' => $numero,
                'logo' => $logo,
                'ancho' => $ancho,
                'qr' => $qr,
                'hash' => $comprobante->hash_cpe,
                'puntos' => $puntos,
                'abono' => $abono,
                'detraccion' => $detraccion,
                'retencion' => $retencion,
                'moneda' => $comprobante->monedaCodigo(),
                'simbolo' => Moneda::simbolo($comprobante->moneda),
                'imprimirDirecto' => true,
            ]);
        }

        // alto del papel segun el contenido, calibrado contra renders reales
        // (la termica corta al final; 58mm ocupa mas lineas por fila)
        $alto = (int) ceil(
            ($ancho === 58 ? 45 : 52)
            + $comprobante->detalles->count() * ($ancho === 58 ? 6.5 : 5)
            + $this->altoExtraPorSeries($comprobante, $ancho)
            + $comprobante->pagos->count() * 3.5
            + ($comprobante->cliente_nombre ? 7 : 0)
            + 3.5 // linea de condicion (contado / credito)
            + ($comprobante->es_credito ? 14 : 0)
            + ($comprobante->es_credito && $comprobante->fecha_vencimiento ? 4 : 0) // línea "Pagar hasta el…"
            + ($abono ? 7 : 0) // filas "a cuenta" y "saldo" dentro del recuadro de credito
            + ($comprobante->estado === 'anulado' ? 10 : 0)
            + ($comprobante->comprobanteRef ? 4 : 0)
            + ($logo ? $empresa->altoLogoTicket($ancho) + 2 : 0) // alto máximo del logo en el ticket + su margen
            + ($qr ? 30 : 0)
            + ($puntos ? 6 + ($puntos['ganados'] > 0 ? 3.5 : 0) + ($puntos['canjeados'] > 0 ? 3.5 : 0) : 0)
            + ($comprobante->esDolares() ? 8 : 0) // en dólares: líneas "Tipo de moneda" y "Tipo de cambio"
            // bloque "Información de la detracción" y "Monto neto a pagar". Sin detracción no suma nada
            + ($detraccion ? $this->altoExtraPorDetraccion($comprobante, $detraccion, $ancho, (bool) $abono) : 0)
            // bloque "Información de la retención" y "Monto neto a pagar". Sin retención no suma nada
            + ($retencion ? $this->altoExtraPorRetencion($comprobante, $ancho, (bool) $abono) : 0)
            // línea "Orden de compra: …" (n.º de orden del cliente). Sin el dato no suma nada
            + $this->altoExtraPorOrdenCliente($comprobante, $ancho)
        );
        // siempre mas alto que ancho: una pagina mas ancha que alta Chrome la imprime como
        // horizontal y el driver de la termica la encoge al rollo (salia a un tercio del papel)
        $alto = max($alto, $ancho + 5);

        return SnappyPdf::loadView('pdf.ticket', [
            'comprobante' => $comprobante,
            'empresa' => $empresa,
            'numero' => $numero,
            'logo' => $logo,
            'ancho' => $ancho,
            'qr' => $qr,
            'hash' => $comprobante->hash_cpe,
            'puntos' => $puntos,
            'abono' => $abono,
            'detraccion' => $detraccion,
            'retencion' => $retencion,
            // moneda del comprobante para la plantilla: código y símbolo (S/ o US$)
            'moneda' => $comprobante->monedaCodigo(),
            'simbolo' => Moneda::simbolo($comprobante->moneda),
        ])
            ->setOptions($empresa->papelTicketPdf($ancho))
            ->setOption('page-height', "{$alto}mm")
            ->setOption('encoding', 'utf-8')
            ->inline("ticket-{$numero}.pdf");
    }

    /**
     * Alto extra (mm) del ticket por la línea "Orden de compra: …" (n.º de orden de compra del cliente): un renglón,
     * o dos cuando el texto no cabe en el ancho del papel. Sin el dato no suma nada.
     */
    private function altoExtraPorOrdenCliente(Comprobante $comprobante, int $ancho): float
    {
        if (blank($comprobante->orden_compra_cliente)) {
            return 0;
        }

        // caracteres que entran en un renglón de texto normal (calibrado contra renders reales)
        $porRenglon = $ancho === 58 ? 30 : 42;
        $largo = mb_strlen('Orden de compra: '.$comprobante->orden_compra_cliente);

        return 3.5 * max(1, (int) ceil($largo / $porRenglon));
    }

    /**
     * Alto extra (mm) del ticket de una factura con detracción: el bloque "Información de la detracción" con el
     * "Monto neto a pagar" y lo que crece el recuadro de crédito. Si se queda corto, wkhtmltopdf saca una segunda
     * página y la térmica corta el ticket a la mitad.
     */
    private function altoExtraPorDetraccion(Comprobante $comprobante, array $detraccion, int $ancho, bool $conAbono): float
    {
        $angosto = $ancho === 58;

        // el bloque mide ~23 mm en 80 y ~25 mm en 58 (calibrado contra renders reales, con su holgura)
        $extra = $angosto ? 28 : 25;

        // "Bien o servicio: 010 Residuos, subproductos…": un nombre largo del catálogo ocupa un renglón más
        if (mb_strlen((string) ($detraccion['nombre'] ?? '')) > 36) {
            $extra += 3.5;
        }

        // en dólares y 58 mm la fila "Detracción 10 % (se deposita en soles)" se parte en dos renglones
        if ($angosto && $comprobante->esDolares()) {
            $extra += 3.5;
        }

        if ($comprobante->es_credito) {
            // "SALDO POR PAGAR (sin la detracción)": fila nueva del recuadro de crédito cuando no hubo abono (dos
            // renglones en 58 mm); con abono la fila ya existía y en 58 mm solo crece un renglón
            $extra += $conAbono ? ($angosto ? 3.5 : 0) : ($angosto ? 7 : 3.5);
        }

        return $extra;
    }

    /**
     * Alto extra (mm) del ticket de una factura con retención del IGV: el bloque "Información de la retención" con
     * el "Monto neto a pagar" y lo que crece el recuadro de crédito. Si se queda corto, wkhtmltopdf saca una
     * segunda página y la térmica corta el ticket a la mitad.
     */
    private function altoExtraPorRetencion(Comprobante $comprobante, int $ancho, bool $conAbono): float
    {
        $angosto = $ancho === 58;

        // título, leyenda, base, retención y neto: el bloque mide ~15.5 mm en 80 y ~16 mm en 58 (calibrado contra
        // renders reales, con su holgura)
        $extra = $angosto ? 18 : 17;

        if ($comprobante->es_credito && ! $angosto) {
            // "SALDO POR PAGAR (sin la retención)": fila nueva del recuadro de crédito cuando no hubo abono; con
            // abono la fila ya existía
            $extra += $conAbono ? 0 : 3.5;
        }

        if ($comprobante->es_credito && $angosto) {
            // en 58 mm el bloque es más bajo (~12 mm) y la fila "SALDO POR PAGAR (sin la retención)" cabe en lo
            // que ya reserva el recuadro de crédito: sumando lo mismo que al contado sobraban ~31 mm en blanco.
            // Calibrado contra renders reales para dejar ~20 mm, como el resto de tickets
            $extra -= $conAbono ? 8 : 4.5;

            // la fila se parte en dos renglones cuando el importe pasa de 10 caracteres ("S/ 1,970.00"); se mide
            // con el neto, que nunca es más corto que el saldo
            if (mb_strlen(Moneda::simbolo($comprobante->moneda).' '.number_format($comprobante->totalACobrar(), 2)) > 10) {
                $extra += 3.5;
            }
        }

        return $extra;
    }

    /**
     * Alto extra (mm) del ticket por las líneas que llevan series / IMEI: la descripción con "S/N: ..." ocupa
     * su propio renglón bajo la línea (a todo el ancho) y, sin sumar su alto, wkhtmltopdf saca una segunda página
     * (la térmica corta el ticket a la mitad). Una línea sin series no suma nada: su alto es el de siempre.
     */
    private function altoExtraPorSeries(Comprobante $comprobante, int $ancho): float
    {
        // caracteres por renglón del texto de series (88 % del ancho útil, letra de ancho fijo) y alto de cada renglón
        [$porRenglon, $altoRenglon] = $ancho === 58 ? [26, 3.6] : [36, 4.0];
        $extra = 0.0;

        foreach ($comprobante->detalles as $detalle) {
            $piezas = $detalle->piezasSeries();
            if ($piezas === []) {
                continue;
            }

            // cada serie va entera en un renglón (solo se parte la que no cabe en el ancho): se simula ese acomodo
            $renglones = 1;
            $usado = 5; // "S/N: "
            foreach ($piezas as $pieza) {
                $largo = mb_strlen($pieza) + 1;
                if ($largo > $porRenglon) {
                    $renglones += ($usado > 0 ? 1 : 0) + (int) ceil($largo / $porRenglon) - 1;
                    $usado = $largo % $porRenglon;
                } elseif ($usado + $largo > $porRenglon) {
                    $renglones++;
                    $usado = $largo;
                } else {
                    $usado += $largo;
                }
            }
            $extra += $renglones * $altoRenglon + 1;
        }

        return $extra;
    }

    /**
     * Puntos que movió la venta y saldo del cliente, para el pie del ticket.
     * null si la venta no dio ni usó puntos, o si se anuló.
     */
    private function puntosDelTicket(Comprobante $comprobante): ?array
    {
        if ($comprobante->estado !== 'emitido' || ! $comprobante->cliente_id) {
            return null;
        }

        $movimientos = MovimientoPuntos::where('comprobante_id', $comprobante->id)->get(['tipo', 'puntos']);
        $ganados = (int) $movimientos->whereIn('tipo', ['ganado', 'devolucion'])->sum('puntos');
        $canjeados = -(int) $movimientos->where('tipo', 'canje')->sum('puntos');

        if ($ganados <= 0 && $canjeados <= 0) {
            return null;
        }

        return [
            'ganados' => max(0, $ganados),
            'canjeados' => $canjeados,
            'saldo' => (int) Cliente::withTrashed()->whereKey($comprobante->cliente_id)->value('puntos'),
        ];
    }

    /** Versión A4 del comprobante, para enviar por correo o imprimir en papel normal. */
    public function a4(Request $request, Comprobante $comprobante)
    {
        abort_unless($comprobante->empresa_id === $request->user()->empresa_id, 403);

        $numero = "{$comprobante->serie}-".str_pad($comprobante->correlativo, 6, '0', STR_PAD_LEFT);

        return $this->pdf->a4($comprobante)->inline("{$numero}.pdf");
    }

    /** Versión A5 (media hoja): la plantilla A4 reducida. */
    public function a5(Request $request, Comprobante $comprobante)
    {
        abort_unless($comprobante->empresa_id === $request->user()->empresa_id, 403);

        $numero = "{$comprobante->serie}-".str_pad($comprobante->correlativo, 6, '0', STR_PAD_LEFT);

        return $this->pdf->a4($comprobante, 'A5')->inline("{$numero}-A5.pdf");
    }

    /** Estado SUNAT del comprobante, para el modal de venta exitosa (se consulta cada pocos segundos). */
    public function estadoSunat(Request $request, Comprobante $comprobante): JsonResponse
    {
        abort_unless($comprobante->empresa_id === $request->user()->empresa_id, 403);

        $registro = $comprobante->sunat;

        return response()->json([
            'electronico' => in_array($comprobante->tipo_comprobante_codigo, ['01', '03', '07'], true),
            'estado' => $registro?->estado, // null = aun no se envia
            'mensaje' => $registro?->mensaje_sunat,
        ]);
    }

    /**
     * PDF A4 accesible sin sesion mediante un enlace firmado (se comparte por WhatsApp).
     * La firma cubre el id y la fecha de vencimiento: no se puede adivinar ni alterar.
     */
    public function publico(Comprobante $comprobante)
    {
        $numero = "{$comprobante->serie}-".str_pad($comprobante->correlativo, 6, '0', STR_PAD_LEFT);

        return $this->pdf->a4($comprobante)->inline("{$numero}.pdf");
    }

    /** Enlace firmado de 90 dias al PDF del comprobante. */
    public static function enlacePublico(Comprobante $comprobante): string
    {
        return URL::temporarySignedRoute('comprobantes.publico', now()->addDays(90), ['comprobante' => $comprobante->id]);
    }

    /** Manda el comprobante (PDF y XML) al correo indicado; opcionalmente lo guarda en la ficha del cliente. */
    public function correo(Request $request, Comprobante $comprobante): RedirectResponse
    {
        abort_unless($comprobante->empresa_id === $request->user()->empresa_id, 403);

        $datos = $request->validate([
            'email' => ['required', 'email', 'max:150'],
            'guardar_en_cliente' => ['nullable', 'boolean'],
        ], [
            'email.required' => 'Ingresa el correo del cliente.',
            'email.email' => 'El correo no es válido.',
        ]);

        if ($request->boolean('guardar_en_cliente') && $comprobante->cliente && blank($comprobante->cliente->email)) {
            $comprobante->cliente->update(['email' => $datos['email']]);
        }

        // el PDF y el SMTP tardan: se hace despues de responder
        EnviarComprobantePorCorreo::dispatchAfterResponse($comprobante->id, $datos['email']);

        $numero = "{$comprobante->serie}-".str_pad($comprobante->correlativo, 6, '0', STR_PAD_LEFT);

        return back()->with('success', "El comprobante {$numero} se está enviando a {$datos['email']}.");
    }

    /** Descarga el XML firmado que se envió a SUNAT. */
    public function xml(Request $request, Comprobante $comprobante)
    {
        return $this->descargarArchivoSunat($request, $comprobante, 'xml_url');
    }

    /** Descarga el CDR (constancia de recepción) que devolvió SUNAT. */
    public function cdr(Request $request, Comprobante $comprobante)
    {
        return $this->descargarArchivoSunat($request, $comprobante, 'cdr_url');
    }

    private function descargarArchivoSunat(Request $request, Comprobante $comprobante, string $campo)
    {
        abort_unless($comprobante->empresa_id === $request->user()->empresa_id, 403);

        $ruta = $comprobante->sunat?->{$campo};

        abort_unless($ruta && Storage::exists($ruta), 404);

        return Storage::download($ruta, basename($ruta));
    }

    /**
     * Envía (o reenvía) a SUNAT un comprobante pendiente o rechazado, incluidas
     * las notas de crédito. Sobre una baja en proceso, vuelve a consultarla.
     */
    public function enviarSunat(Request $request, Comprobante $comprobante, SunatService $sunat): RedirectResponse
    {
        abort_unless($comprobante->empresa_id === $request->user()->empresa_id, 403);

        if (! in_array($comprobante->tipo_comprobante_codigo, ['01', '03', '07'], true)) {
            return back()->with('error', 'Este tipo de comprobante no se envía a SUNAT.');
        }

        $numero = "{$comprobante->serie}-".str_pad($comprobante->correlativo, 6, '0', STR_PAD_LEFT);

        // con una baja en camino lo unico que procede es consultarla; si SUNAT la
        // confirmo, aqui mismo se completa la anulacion interna
        if ($comprobante->sunat?->estado === 'baja_pendiente') {
            $registro = $this->ventas->confirmarBajaPendiente($comprobante);

            return match ($registro->estado) {
                'baja' => back()->with('success', "SUNAT confirmó la baja de {$numero}. Comprobante anulado y stock repuesto."),
                'baja_pendiente' => back()->with('error', "La baja de {$numero} aún no se confirma: {$registro->mensaje_sunat}"),
                default => back()->with('error', "{$registro->mensaje_sunat} El comprobante sigue vigente."),
            };
        }

        if ($comprobante->estado !== 'emitido') {
            return back()->with('error', 'No se puede enviar a SUNAT un comprobante anulado.');
        }

        // un comprobante electronico ya emitido debe llegar a SUNAT aunque la
        // empresa haya desactivado la facturacion despues: la obligacion sigue
        return $this->respuestaDeEnvio($comprobante, $sunat->emitir($comprobante));
    }

    /** Corrige los datos del cliente desde su ficha y reenvía un comprobante rechazado con el mismo número. */
    public function reemitir(Request $request, Comprobante $comprobante): RedirectResponse
    {
        abort_unless($comprobante->empresa_id === $request->user()->empresa_id, 403);

        try {
            $registro = $this->ventas->reemitir($comprobante);
        } catch (ErrorDeNegocio $e) {
            return back()->with('error', $e->getMessage());
        }

        return $this->respuestaDeEnvio($comprobante, $registro);
    }

    /** Convierte una nota de venta en boleta o factura y la envía a SUNAT. */
    public function convertir(Request $request, Comprobante $comprobante): RedirectResponse
    {
        $usuario = $request->user();

        abort_unless($comprobante->empresa_id === $usuario->empresa_id, 403);

        $datos = $request->validate([
            'tipo' => ['required', 'in:01,03'],
            'cliente_id' => ['nullable', 'uuid'],
        ], [
            'tipo.in' => 'Elige boleta o factura.',
        ]);

        try {
            $this->ventas->convertir($comprobante, $usuario, $datos['tipo'], $datos['cliente_id'] ?? null);
        } catch (ErrorDeNegocio $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', 'No se pudo convertir la nota de venta. Intenta de nuevo.');
        }

        EnviarComprobanteSunat::dispatchAfterResponse($comprobante->id);

        $numero = "{$comprobante->serie}-".str_pad($comprobante->correlativo, 6, '0', STR_PAD_LEFT);
        $nombre = $datos['tipo'] === '01' ? 'Factura' : 'Boleta';

        return back()
            ->with('ticket', route('comprobantes.ticket', $comprobante))
            ->with('success', "{$nombre} {$numero} emitida a partir de la nota de venta. Se envía a SUNAT.");
    }

    private function respuestaDeEnvio(Comprobante $comprobante, ComprobanteSunat $registro): RedirectResponse
    {
        $numero = "{$comprobante->serie}-".str_pad($comprobante->correlativo, 6, '0', STR_PAD_LEFT);

        return match ($registro->estado) {
            'aceptado' => back()->with('success', "SUNAT aceptó el comprobante {$numero}."),
            'observado' => back()->with('success', "SUNAT aceptó {$numero} con observaciones: {$registro->mensaje_sunat}"),
            'rechazado' => back()->with('error', "SUNAT rechazó {$numero}: {$registro->mensaje_sunat}"),
            default => back()->with('error', "No se pudo enviar {$numero} a SUNAT: {$registro->mensaje_sunat}"),
        };
    }

    /** Emite una nota de crédito (total o por ítems) sobre una boleta/factura aceptada. */
    public function notaCredito(Request $request, Comprobante $comprobante, NotaCreditoService $notas): RedirectResponse
    {
        $usuario = $request->user();

        abort_unless($comprobante->empresa_id === $usuario->empresa_id, 403);

        $esParcial = $request->input('motivo') === '07';

        $datos = $request->validate([
            'motivo' => ['required', Rule::in(array_keys(NotaCreditoService::MOTIVOS))],
            'items' => [$esParcial ? 'required' : 'nullable', 'array'],
            // cada línea una sola vez: repetida acreditaría de más
            'items.*.detalle_id' => ['required', 'uuid', 'distinct'],
            'items.*.cantidad' => ['required', 'numeric', 'gt:0'],
            // equipos con serie / IMEI: el id de cada unidad que vuelve
            'items.*.series' => ['nullable', 'array', 'max:500'],
            'items.*.series.*' => ['required', 'uuid'],
            // la devolución sale por un medio de la moneda del comprobante
            'medio_pago_codigo' => ['nullable', MedioPago::reglaElegible($comprobante->monedaCodigo())],
            'referencia' => ['nullable', 'string', 'max:100'],
        ], [
            'items.required' => 'Elige los productos a devolver.',
            'items.*.detalle_id.distinct' => 'Un mismo producto del comprobante está dos veces en la nota: déjalo una sola vez.',
            'medio_pago_codigo.exists' => 'Elige un medio de devolución válido.',
        ]);

        try {
            $nota = $notas->emitir($comprobante, $usuario, $datos);
        } catch (ErrorDeNegocio $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', 'No se pudo emitir la nota de crédito. Intenta de nuevo.');
        }

        EnviarComprobanteSunat::dispatchAfterResponse($nota->id);

        $numero = "{$nota->serie}-".str_pad($nota->correlativo, 6, '0', STR_PAD_LEFT);
        $total = Moneda::formato($nota->total, $nota->moneda);

        return back()
            ->with('ticket', route('comprobantes.ticket', $nota))
            ->with('success', "Nota de crédito {$numero} emitida por {$total}.");
    }

    /**
     * Registra (o corrige) la constancia del depósito de la detracción de una factura: número y fecha del depósito
     * que hizo el cliente en el Banco de la Nación. Es solo un dato de control: no mueve caja ni la deuda.
     */
    public function registrarConstancia(Request $request, Comprobante $comprobante): RedirectResponse
    {
        $usuario = $request->user();

        abort_unless($comprobante->empresa_id === $usuario->empresa_id, 403);
        // como la lista: solo comprobantes de las sucursales a las que puede entrar (null = todas las de la empresa)
        $permitidas = $this->contextoSucursal($request)->permitidas;
        abort_unless($permitidas === null || in_array($comprobante->sucursal_id, $permitidas, true), 403);

        if (! $comprobante->tieneDetraccion()) {
            return back()->with('error', 'Este comprobante no lleva detracción.');
        }

        if ($comprobante->estado !== 'emitido') {
            return back()->with('error', 'Este comprobante está anulado: no se registra la constancia de su detracción.');
        }

        $datos = $request->validate([
            'constancia' => ['required', 'string', 'max:30'],
            'fecha_pago' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
        ], [
            'constancia.required' => 'Escribe el número de la constancia de depósito.',
            'constancia.max' => 'El número de constancia no debe pasar de 30 caracteres.',
            'fecha_pago.required' => 'Indica la fecha del depósito.',
            'fecha_pago.date_format' => 'La fecha del depósito no es válida.',
            'fecha_pago.before_or_equal' => 'La fecha del depósito no puede ser posterior a hoy.',
        ]);

        $antes = filled($comprobante->detraccion_constancia)
            ? ['constancia' => $comprobante->detraccion_constancia, 'fecha_pago' => $comprobante->detraccion_fecha_pago?->toDateString()]
            : null;

        $comprobante->forceFill([
            'detraccion_constancia' => trim($datos['constancia']),
            'detraccion_fecha_pago' => $datos['fecha_pago'],
        ])->save();

        $numero = "{$comprobante->serie}-".str_pad($comprobante->correlativo, 6, '0', STR_PAD_LEFT);

        Auditoria::registrar($usuario, 'comprobante.detraccion_constancia', 'comprobante', $comprobante->id, [
            'comprobante' => "{$comprobante->serie}-{$comprobante->correlativo}",
            'detraccion' => (float) $comprobante->detraccion_monto,
            'antes' => $antes,
            'despues' => ['constancia' => trim($datos['constancia']), 'fecha_pago' => $datos['fecha_pago']],
        ]);

        return back()->with('success', $antes
            ? "Constancia de la detracción de {$numero} corregida."
            : "Constancia de la detracción de {$numero} registrada.");
    }

    /**
     * Registra (o corrige) el comprobante de retención que el cliente entregó al pagar una factura con retención
     * del IGV: su número y su fecha. Es solo un dato de control: no mueve caja ni la deuda.
     */
    public function registrarRetencion(Request $request, Comprobante $comprobante): RedirectResponse
    {
        $usuario = $request->user();

        abort_unless($comprobante->empresa_id === $usuario->empresa_id, 403);
        // como la lista: solo comprobantes de las sucursales a las que puede entrar (null = todas las de la empresa)
        $permitidas = $this->contextoSucursal($request)->permitidas;
        abort_unless($permitidas === null || in_array($comprobante->sucursal_id, $permitidas, true), 403);

        if (! $comprobante->tieneRetencion()) {
            return back()->with('error', 'Este comprobante no lleva retención.');
        }

        if ($comprobante->estado !== 'emitido') {
            return back()->with('error', 'Este comprobante está anulado: no se registra su comprobante de retención.');
        }

        $datos = $request->validate(self::reglasComprobanteRetencion(obligatorio: true), self::MENSAJES_COMPROBANTE_RETENCION);

        $antes = self::anotarComprobanteRetencion($usuario, $comprobante, $datos['comprobante'], $datos['fecha']);
        $numero = "{$comprobante->serie}-".str_pad($comprobante->correlativo, 6, '0', STR_PAD_LEFT);

        return back()->with('success', $antes
            ? "Comprobante de retención de {$numero} corregido."
            : "Comprobante de retención de {$numero} registrado.");
    }

    /** Mensajes de validación del comprobante de retención (los comparte el cobro de cuentas por cobrar). */
    public const MENSAJES_COMPROBANTE_RETENCION = [
        'comprobante.required' => 'Escribe el número del comprobante de retención.',
        'comprobante.max' => 'El número del comprobante de retención no debe pasar de 20 caracteres.',
        'fecha.required' => 'Indica la fecha del comprobante de retención.',
        'fecha.date_format' => 'La fecha del comprobante de retención no es válida.',
        'fecha.before_or_equal' => 'La fecha del comprobante de retención no puede ser posterior a hoy.',
        'retencion_comprobante.max' => 'El número del comprobante de retención no debe pasar de 20 caracteres.',
        'retencion_comprobante.required_with' => 'Escribe el número del comprobante de retención.',
        'retencion_fecha.required_with' => 'Indica la fecha del comprobante de retención.',
        'retencion_fecha.date_format' => 'La fecha del comprobante de retención no es válida.',
        'retencion_fecha.before_or_equal' => 'La fecha del comprobante de retención no puede ser posterior a hoy.',
    ];

    /**
     * Reglas del número y la fecha del comprobante de retención. Obligatorios en su propia pantalla ("comprobante"
     * y "fecha"); opcionales al cobrar una cuenta ("retencion_comprobante" y "retencion_fecha": van los dos o ninguno).
     *
     * @return array<string, list<string>>
     */
    public static function reglasComprobanteRetencion(bool $obligatorio): array
    {
        return $obligatorio
            ? [
                'comprobante' => ['required', 'string', 'max:20'],
                'fecha' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            ]
            : [
                'retencion_comprobante' => ['nullable', 'required_with:retencion_fecha', 'string', 'max:20'],
                'retencion_fecha' => ['nullable', 'required_with:retencion_comprobante', 'date_format:Y-m-d', 'before_or_equal:today'],
            ];
    }

    /**
     * Guarda el comprobante de retención en la factura y deja constancia. Devuelve lo que había antes (null si era
     * la primera vez).
     *
     * @return array{comprobante: string, fecha: ?string}|null
     */
    public static function anotarComprobanteRetencion(Usuario $usuario, Comprobante $comprobante, string $numeroRetencion, string $fecha): ?array
    {
        $antes = filled($comprobante->retencion_comprobante)
            ? ['comprobante' => $comprobante->retencion_comprobante, 'fecha' => $comprobante->retencion_fecha?->toDateString()]
            : null;

        $comprobante->forceFill([
            'retencion_comprobante' => trim($numeroRetencion),
            'retencion_fecha' => $fecha,
        ])->save();

        Auditoria::registrar($usuario, 'comprobante.retencion_comprobante', 'comprobante', $comprobante->id, [
            'comprobante' => "{$comprobante->serie}-{$comprobante->correlativo}",
            'retencion' => (float) $comprobante->retencion_monto,
            'antes' => $antes,
            'despues' => ['comprobante' => trim($numeroRetencion), 'fecha' => $fecha],
        ]);

        return $antes;
    }

    public function anular(Request $request, Comprobante $comprobante): RedirectResponse
    {
        $usuario = $request->user();

        abort_unless($comprobante->empresa_id === $usuario->empresa_id, 403);

        $datos = $request->validate([
            'motivo' => ['required', 'string', 'max:250'],
        ], [
            'motivo.required' => 'Indica el motivo de la anulación.',
        ]);

        try {
            $resultado = $this->ventas->anular($comprobante, $usuario, $datos['motivo']);
        } catch (ErrorDeNegocio $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', 'No se pudo anular el comprobante. Intenta de nuevo.');
        }

        $numero = "{$comprobante->serie}-".str_pad($comprobante->correlativo, 6, '0', STR_PAD_LEFT);

        if ($resultado === 'baja_pendiente') {
            return back()->with('success', "SUNAT recibió la baja de {$numero} y la está procesando. El comprobante se anulará solo cuando la confirme (o con el botón \"Consultar baja\").");
        }

        return back()->with('success', "Comprobante {$numero} anulado. Stock repuesto.");
    }
}
