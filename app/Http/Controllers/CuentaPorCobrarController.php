<?php

namespace App\Http\Controllers;

use App\Exceptions\ErrorDeNegocio;
use App\Models\Auditoria;
use App\Models\Cobro;
use App\Models\CuentaPorCobrar;
use App\Models\MedioPago;
use App\Models\Sucursal;
use App\Models\UnidadMedida;
use App\Services\CajaService;
use App\Services\TipoCambioService;
use App\Support\Moneda;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class CuentaPorCobrarController extends Controller
{
    /** Cuántos medios de pago admite un cobro mixto. */
    public const MAX_MEDIOS = 5;

    /** Fecha de pago acordada de la deuda: la de su comprobante (null si al fiar no se indicó). */
    public const SQL_VENCIMIENTO = '(select c.fecha_vencimiento from comprobantes c where c.id = cuentas_por_cobrar.comprobante_id)';

    /** Deuda pendiente cuya fecha de pago acordada ya pasó; el "?" es la fecha de hoy (la del negocio, no la del servidor de BD). */
    public const SQL_VENCIDA = "cuentas_por_cobrar.estado <> 'pagado' and ".self::SQL_VENCIMIENTO.' < ?';

    public function __construct(
        private readonly CajaService $caja,
        private readonly TipoCambioService $tipoCambio,
    ) {}

    public function index(Request $request): Response
    {
        $empresaId = $request->user()->empresa_id;
        $filtros = $request->only(['buscar', 'estado']);

        // la sucursal elegida en el selector (null = todas las que puede ver): la deuda es de la venta
        $sucursalIds = $this->sucursalesConsulta($request);
        // detracciones (opción por empresa): la deuda de una factura con detracción nace por el neto; se trae lo
        // detraído para poder explicarlo en pantalla
        $conDetraccion = (bool) $request->user()->empresa->detraccion_activo;
        // retenciones del IGV (opción por empresa): lo mismo, con lo retenido y el comprobante de retención del cliente
        $conRetencion = (bool) $request->user()->empresa->retencion_activo;

        $cuentas = CuentaPorCobrar::query()
            ->where('empresa_id', $empresaId)
            ->when($sucursalIds, fn ($q) => $q->whereHas('comprobante', fn ($c) => $c->whereIn('sucursal_id', $sucursalIds)))
            ->with([
                'cliente:id,nombre,numero_documento,telefono',
                'comprobante:id,serie,correlativo,fecha_emision,fecha_vencimiento,sucursal_id,total,tipo_comprobante_codigo,moneda,tipo_cambio'
                    .($conDetraccion ? ',detraccion_codigo,detraccion_porcentaje,detraccion_monto,detraccion_monto_moneda' : '')
                    .($conRetencion ? ',retencion_porcentaje,retencion_monto,retencion_comprobante,retencion_fecha' : ''),
                'comprobante.sucursal:id,nombre',
                // lo que se compró, para verlo sin salir de la pantalla
                'comprobante.detalles:id,comprobante_id,descripcion,unidad_codigo,cantidad,precio_unitario,total',
            ])
            ->when($filtros['buscar'] ?? null, fn ($q, $buscar) => $q->whereHas('cliente', fn ($c) => $c
                ->where('nombre', 'ilike', "%{$buscar}%")
                ->orWhere('numero_documento', 'ilike', "{$buscar}%")))
            ->when(
                $filtros['estado'] ?? null,
                // "vencida" no es un estado guardado: son las pendientes con la fecha de pago acordada ya pasada
                fn ($q, $estado) => $estado === 'vencida' ? $q->whereRaw(self::SQL_VENCIDA, [now()->toDateString()]) : $q->where('estado', $estado),
                fn ($q) => $q->orderByRaw("CASE WHEN estado = 'pagado' THEN 1 ELSE 0 END"),
            )
            // entre las pendientes, primero la que vence antes; las que no tienen fecha, después y como siempre
            ->orderByRaw("CASE WHEN estado <> 'pagado' THEN ".self::SQL_VENCIMIENTO.' END ASC NULLS LAST')
            ->latest('id')
            ->paginate(10)
            ->withQueryString();

        // solo con la opción: en cada cuenta, si su factura lleva detracción y cuánto se detrajo (S/, y en la moneda de la deuda)
        if ($conDetraccion) {
            foreach ($cuentas as $cuenta) {
                $factura = $cuenta->comprobante;
                $lleva = (bool) $factura?->tieneDetraccion();

                $cuenta->setAttribute('con_detraccion', $lleva);
                $cuenta->setAttribute('detraccion_monto', $lleva ? (float) $factura->detraccion_monto : null);
                $cuenta->setAttribute('detraccion_monto_moneda', $lleva ? (float) $factura->detraccion_monto_moneda : null);
            }
        }

        // solo con la opción: en cada cuenta, si su factura lleva retención del IGV, cuánto se retuvo (en la moneda de
        // la deuda) y el comprobante de retención ya anotado
        if ($conRetencion) {
            foreach ($cuentas as $cuenta) {
                $factura = $cuenta->comprobante;
                $lleva = (bool) $factura?->tieneRetencion();

                $cuenta->setAttribute('con_retencion', $lleva);
                $cuenta->setAttribute('retencion_monto', $lleva ? (float) $factura->retencion_monto : null);
                $cuenta->setAttribute('retencion_comprobante', $lleva ? $factura->retencion_comprobante : null);
                $cuenta->setAttribute('retencion_fecha', $lleva ? $factura->retencion_fecha?->toDateString() : null);
            }
        }

        $resumen = [
            'por_cobrar' => (float) CuentaPorCobrar::query()
                ->where('empresa_id', $empresaId)
                ->when($sucursalIds, fn ($q) => $q->whereHas('comprobante', fn ($c) => $c->whereIn('sucursal_id', $sucursalIds)))
                ->where('estado', '!=', 'pagado')
                // en soles: las deudas en dólares se suman a su tipo de cambio
                ->selectRaw('COALESCE(SUM('.CuentaPorCobrar::SQL_SALDO_SOLES.'), 0) as saldo')
                ->value('saldo'),
            // lo que de ese total está pendiente en dólares (0 si no hay deudas en dólares)
            'por_cobrar_usd' => (float) CuentaPorCobrar::query()
                ->where('empresa_id', $empresaId)
                ->when($sucursalIds, fn ($q) => $q->whereHas('comprobante', fn ($c) => $c->whereIn('sucursal_id', $sucursalIds)))
                ->where('estado', '!=', 'pagado')
                ->where('moneda', Moneda::USD)
                ->selectRaw('COALESCE(SUM(monto_total - monto_pagado), 0) as saldo')
                ->value('saldo'),
            'cuentas_pendientes' => CuentaPorCobrar::query()
                ->where('empresa_id', $empresaId)
                ->when($sucursalIds, fn ($q) => $q->whereHas('comprobante', fn ($c) => $c->whereIn('sucursal_id', $sucursalIds)))
                ->where('estado', '!=', 'pagado')
                ->count(),
            // pendientes con la fecha de pago acordada ya pasada
            'vencidas' => CuentaPorCobrar::query()
                ->where('empresa_id', $empresaId)
                ->when($sucursalIds, fn ($q) => $q->whereHas('comprobante', fn ($c) => $c->whereIn('sucursal_id', $sucursalIds)))
                ->whereRaw(self::SQL_VENCIDA, [now()->toDateString()])
                ->count(),
        ];

        return Inertia::render('CuentasPorCobrar/Index', [
            'cuentas' => $cuentas,
            'filtros' => $filtros,
            'resumen' => $resumen,
            'mediosPago' => MedioPago::elegibles()->orderBy('nombre')->get(['codigo', 'nombre', 'requiere_referencia']),
            // deudas en dólares: se cobran con medios en dólares y al tipo de cambio de hoy (null = hay que escribirlo).
            // Solo se cargan si la página muestra alguna cuenta en dólares
            ...$this->propsDolares($request, $cuentas->getCollection()->contains(fn (CuentaPorCobrar $c) => $c->monedaCodigo() === Moneda::USD)),
            'cajaAbierta' => ($apertura = $this->caja->aperturaDe($request->user())) !== null,
            // cada sucursal cobra sus propias deudas: la pantalla apaga "Cobrar" en las de otra sucursal
            'cajaSucursalId' => $apertura?->caja?->sucursal_id,
            // nombre de cada unidad para el detalle de la venta (KGM -> Kilogramo)
            'unidades' => UnidadMedida::pluck('nombre', 'codigo'),
        ]);
    }

    /** @return array{monedaUsd: bool, tipoCambio: float|null, mediosPagoUsd: mixed} */
    private function propsDolares(Request $request, bool $hayCuentasEnDolares): array
    {
        return [
            'monedaUsd' => (bool) $request->user()->empresa->moneda_usd_activo,
            'tipoCambio' => $hayCuentasEnDolares ? $this->tipoCambio->delDia() : null,
            'mediosPagoUsd' => $hayCuentasEnDolares
                ? MedioPago::elegiblesEn(Moneda::USD)->orderBy('nombre')->get(['codigo', 'nombre', 'requiere_referencia'])
                : [],
        ];
    }

    /**
     * Corrige (o pone, o quita) la fecha de pago acordada de una deuda pendiente. La fecha vive en el comprobante:
     * cambia los avisos de vencimiento, el orden de la lista y lo que se imprima desde ahora. En una boleta o factura
     * ya enviada, SUNAT conserva la fecha con la que se emitió.
     */
    public function cambiarFechaPago(Request $request, CuentaPorCobrar $cuenta): RedirectResponse
    {
        $usuario = $request->user();

        abort_unless($cuenta->empresa_id === $usuario->empresa_id, 403);

        $comprobante = $cuenta->comprobante;
        if (! $comprobante) {
            return back()->with('error', 'Esta deuda no tiene una venta asociada.');
        }

        if ($cuenta->estado === 'pagado') {
            return back()->with('error', 'Esta cuenta ya está pagada: no hace falta cambiar su fecha de pago.');
        }

        $emision = $comprobante->fecha_emision->toDateString();

        $datos = $request->validate([
            // vacía = sin fecha acordada. Puede ser una fecha ya pasada (se corrige un error), pero no anterior a la venta
            'fecha_vencimiento' => ['nullable', 'date_format:Y-m-d', "after:{$emision}", 'before_or_equal:'.now()->addYears(5)->toDateString()],
        ], [
            'fecha_vencimiento.date_format' => 'La fecha de pago no es válida.',
            'fecha_vencimiento.after' => 'La fecha de pago debe ser posterior al día de la venta.',
            'fecha_vencimiento.before_or_equal' => 'La fecha de pago está demasiado lejos.',
        ]);

        $antes = $comprobante->fecha_vencimiento?->toDateString();
        $despues = $datos['fecha_vencimiento'] ?? null;

        if ($antes === $despues) {
            return back()->with('success', 'La fecha de pago ya era esa.');
        }

        DB::transaction(function () use ($usuario, $comprobante, $antes, $despues) {
            $comprobante->forceFill(['fecha_vencimiento' => $despues])->save();

            Auditoria::registrar($usuario, 'comprobante.fecha_pago', 'comprobante', $comprobante->id, [
                'comprobante' => "{$comprobante->serie}-{$comprobante->correlativo}",
                'antes' => $antes,
                'despues' => $despues,
            ]);
        });

        return back()->with('success', $despues
            ? 'Fecha de pago cambiada al '.Carbon::parse($despues)->format('d/m/Y').'.'
            : 'Se quitó la fecha de pago de esta deuda.');
    }

    public function cobrar(Request $request, CuentaPorCobrar $cuenta): RedirectResponse
    {
        $usuario = $request->user();

        abort_unless($cuenta->empresa_id === $usuario->empresa_id, 403);

        $apertura = $this->caja->aperturaDe($usuario);
        if (! $apertura) {
            return back()->with('error', 'Necesitas abrir caja para registrar cobros.');
        }

        if ($cuenta->estado === 'pagado') {
            return back()->with('error', 'Esta cuenta ya está pagada.');
        }

        // la venta ya se mandó a anular y SUNAT aún procesa la baja: al confirmarse, la deuda desaparece
        if ($cuenta->comprobante?->sunat?->estado === 'baja_pendiente') {
            return back()->with('error', 'Esta venta está en proceso de anulación en SUNAT: no se puede cobrar.');
        }

        // cada sucursal cobra sus propias deudas: el dinero entra en una caja de la sucursal que vendió
        $sucursalVenta = $cuenta->comprobante?->sucursal_id;
        if ($sucursalVenta && $apertura->caja?->sucursal_id !== $sucursalVenta) {
            $nombre = Sucursal::whereKey($sucursalVenta)->value('nombre') ?? 'otra sucursal';

            return back()->with('error', "Esta deuda es de la sucursal {$nombre}: se cobra desde una caja de esa sucursal.");
        }

        $saldo = round((float) $cuenta->monto_total - (float) $cuenta->monto_pagado, 2);

        // la deuda se cobra en su moneda: una cuenta en dólares, con medios en dólares (monto y saldo en dólares)
        $moneda = $cuenta->monedaCodigo();
        $enDolares = $moneda === Moneda::USD;
        $simbolo = Moneda::simbolo($moneda);

        // cobro mixto: llega "pagos" con una línea por medio (S/ 50 efectivo + S/ 30 Yape). Sin "pagos" es el cobro
        // de siempre, con un solo medio
        $mixto = is_array($request->input('pagos')) && $request->input('pagos') !== [];

        $datos = $request->validate([
            ...($mixto ? [
                'pagos' => ['array', 'max:'.self::MAX_MEDIOS],
                'pagos.*.monto' => ['required', 'numeric', 'gt:0'],
                'pagos.*.medio_pago_codigo' => ['required', 'distinct', MedioPago::reglaElegible($moneda)],
                'pagos.*.referencia' => ['nullable', 'string', 'max:100'],
            ] : [
                'monto' => ['required', 'numeric', 'gt:0', "max:{$saldo}"],
                'medio_pago_codigo' => ['required', MedioPago::reglaElegible($moneda)],
                'referencia' => ['nullable', 'string', 'max:100'],
            ]),
            // solo en cuentas en dólares y solo si hoy no hay tipo de cambio oficial
            'tipo_cambio_manual' => ['nullable', 'numeric', 'min:'.TipoCambioService::MINIMO, 'max:'.TipoCambioService::MAXIMO],            // el tipo de cambio con que la pantalla calculó los precios: si el del servidor ya es otro, se rechaza
            'tipo_cambio_visto' => ['nullable', 'numeric', 'gt:0'],
            // opcionales, solo sirven si la factura lleva retención del IGV: el comprobante de retención que entregó el cliente
            ...ComprobanteController::reglasComprobanteRetencion(obligatorio: false),
        ], [
            ...ComprobanteController::MENSAJES_COMPROBANTE_RETENCION,
            'monto.required' => 'Ingresa el monto del cobro.',
            'monto.gt' => 'El monto debe ser mayor a 0.',
            'monto.max' => "El monto no puede superar el saldo ({$simbolo} {$saldo}).",
            'tipo_cambio_manual.numeric' => 'Escribe el tipo de cambio (por ejemplo 3.75).',
            'tipo_cambio_manual.min' => 'El tipo de cambio escrito no parece correcto.',
            'tipo_cambio_manual.max' => 'El tipo de cambio escrito no parece correcto.',
            ...($enDolares ? [
                'medio_pago_codigo.exists' => 'Esta deuda es en dólares: se cobra con un medio de pago en dólares.',
                'pagos.*.medio_pago_codigo.exists' => 'Esta deuda es en dólares: se cobra con medios de pago en dólares.',
            ] : []),
            'pagos.max' => 'Un cobro admite hasta '.self::MAX_MEDIOS.' medios de pago.',
            'pagos.*.monto.required' => 'Ingresa el monto de cada medio de pago.',
            'pagos.*.monto.numeric' => 'Ingresa el monto de cada medio de pago.',
            'pagos.*.monto.gt' => 'El monto de cada medio de pago debe ser mayor a 0.',
            'pagos.*.medio_pago_codigo.required' => 'Elige el medio de pago de cada línea.',
            'pagos.*.medio_pago_codigo.distinct' => 'No repitas el mismo medio de pago: suma sus montos en una sola línea.',
        ]);

        // las líneas del cobro, una por medio (una sola en el cobro de siempre)
        $lineas = collect($mixto ? $datos['pagos'] : [$datos])->map(fn (array $l) => [
            'medio_pago_codigo' => $l['medio_pago_codigo'],
            'monto' => round((float) $l['monto'], 2),
            'referencia' => $l['referencia'] ?? null,
        ])->values();
        $totalCobro = round($lineas->sum('monto'), 2);

        if ($lineas->contains(fn ($l) => $l['monto'] <= 0)) {
            return back()->withErrors(['monto' => 'El monto de cada medio de pago debe ser mayor a 0.']);
        }
        if ($totalCobro > $saldo + 0.001) {
            return back()->withErrors(['monto' => "El monto no puede superar el saldo ({$simbolo} {$saldo})."]);
        }

        // a caja entra el equivalente en soles al tipo de cambio de HOY (no al de la venta). Una deuda en dólares
        // se sigue pudiendo cobrar aunque la empresa haya apagado después la venta en dólares
        // Se resuelve aquí, antes de abrir la transacción del cobro (puede consultar la API). Si la pantalla mostró
        // un tipo de cambio y el del servidor ya es otro, se rechaza: el equivalente en soles sería distinto al visto
        $tipoCambio = 1.0;
        if ($enDolares) {
            try {
                [$tipoCambio] = $this->tipoCambio->resolverSinEmpresa(
                    filled($datos['tipo_cambio_manual'] ?? null) ? (float) $datos['tipo_cambio_manual'] : null,
                    filled($datos['tipo_cambio_visto'] ?? null) ? (float) $datos['tipo_cambio_visto'] : null,
                );
            } catch (ErrorDeNegocio $e) {
                return back()->with('error', $e->getMessage());
            }
        }

        try {
            DB::transaction(function () use ($cuenta, $datos, $lineas, $totalCobro, $apertura, $usuario, $moneda, $enDolares, $simbolo, $tipoCambio) {
                // se relee con bloqueo: un doble clic o dos cajeros no pueden cobrar de mas
                $bloqueada = CuentaPorCobrar::lockForUpdate()->findOrFail($cuenta->id);
                $monto = $totalCobro;
                $saldo = round((float) $bloqueada->monto_total - (float) $bloqueada->monto_pagado, 2);

                if ($bloqueada->estado === 'pagado' || $monto > $saldo + 0.001) {
                    throw new ErrorDeNegocio("El saldo cambió mientras registrabas el cobro (ahora es {$simbolo} ".number_format($saldo, 2).'). Revisa y vuelve a intentarlo.');
                }

                // un cobro por medio: caja, reportes y la ficha del cliente los suman por medio de pago
                foreach ($lineas as $linea) {
                    Cobro::create([
                        'empresa_id' => $bloqueada->empresa_id,
                        'cuenta_id' => $bloqueada->id,
                        'apertura_id' => $apertura->id,
                        'usuario_id' => $usuario->id,
                        'medio_pago_codigo' => $linea['medio_pago_codigo'],
                        // en dólares: monto = equivalente en soles; monto_origen = los dólares cobrados (lo que baja la deuda)
                        ...($enDolares
                            ? ['monto' => Moneda::enSoles($linea['monto'], $tipoCambio), 'moneda' => $moneda, 'monto_origen' => $linea['monto'], 'tipo_cambio' => $tipoCambio]
                            : ['monto' => $linea['monto']]),
                        'referencia' => $linea['referencia'],
                    ]);
                }

                $nuevoPagado = round((float) $bloqueada->monto_pagado + $monto, 2);

                $bloqueada->update([
                    'monto_pagado' => $nuevoPagado,
                    'estado' => $nuevoPagado >= (float) $bloqueada->monto_total - 0.001 ? 'pagado' : 'parcial',
                ]);

                // factura con retención del IGV: si al cobrar anotaron el comprobante de retención del cliente, se
                // guarda en la factura (mismo dato que se registra desde Comprobantes). En cualquier otra cuenta se ignora
                $factura = $cuenta->comprobante;
                if (filled($datos['retencion_comprobante'] ?? null) && filled($datos['retencion_fecha'] ?? null) && $factura?->tieneRetencion()) {
                    ComprobanteController::anotarComprobanteRetencion($usuario, $factura, $datos['retencion_comprobante'], $datos['retencion_fecha']);
                }
            });
        } catch (ErrorDeNegocio $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', 'No se pudo registrar el cobro. Intenta de nuevo.');
        }

        $cuenta->refresh();

        return back()->with('success', $cuenta->estado === 'pagado'
            ? 'Cobro registrado. ¡Cuenta saldada!'
            : "Cobro registrado. Saldo restante: {$simbolo} ".number_format((float) $cuenta->monto_total - (float) $cuenta->monto_pagado, 2).'.');
    }
}
