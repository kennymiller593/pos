<?php

namespace App\Http\Controllers;

use App\Exceptions\ErrorDeNegocio;
use App\Models\Compra;
use App\Models\CuentaPorPagar;
use App\Models\MedioPago;
use App\Models\PagoProveedor;
use App\Services\CajaService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class CuentaPorPagarController extends Controller
{
    public function __construct(private readonly CajaService $caja) {}

    public function index(Request $request): Response
    {
        $empresaId = $request->user()->empresa_id;
        $filtros = $request->only(['buscar', 'estado']);

        // la sucursal elegida en el selector (null = todas las que puede ver): la deuda es de la compra
        $sucursalIds = $this->sucursalesConsulta($request);

        $cuentas = CuentaPorPagar::query()
            ->where('empresa_id', $empresaId)
            ->when($sucursalIds, fn ($q) => $q->whereHas('compra', fn ($c) => $c->whereIn('sucursal_id', $sucursalIds)))
            ->with([
                'proveedor:id,razon_social,ruc,telefono',
                'compra:id,serie_numero,fecha,sucursal_id',
                'compra.sucursal:id,nombre',
            ])
            ->when($filtros['buscar'] ?? null, fn ($q, $buscar) => $q->whereHas('proveedor', fn ($p) => $p
                ->where('razon_social', 'ilike', "%{$buscar}%")
                ->orWhere('ruc', 'ilike', "{$buscar}%")))
            ->when(
                $filtros['estado'] ?? null,
                fn ($q, $estado) => $q->where('estado', $estado),
                fn ($q) => $q->orderByRaw("CASE WHEN estado = 'pagado' THEN 1 ELSE 0 END"),
            )
            ->orderByRaw('fecha_vencimiento asc nulls last')
            ->latest('id')
            ->paginate(10)
            ->withQueryString();

        // deudas que nacieron con percepción (total del comprobante + percepción): la pantalla lo anota bajo el total.
        // Las demás cuentas viajan igual que siempre, sin ese dato
        // (se filtra aquí y no en el SQL: esta pantalla la abren todas las empresas a diario y no debe depender
        // de que la columna de percepción ya exista en la base)
        $idsCompras = $cuentas->getCollection()->pluck('compra_id')->filter();
        $percepciones = $idsCompras->isEmpty() ? collect() : Compra::query()
            ->where('empresa_id', $empresaId)
            ->whereIn('id', $idsCompras)
            ->get()
            ->filter(fn (Compra $compra) => $compra->tienePercepcion())
            ->pluck('percepcion_monto', 'id');
        foreach ($cuentas as $cuenta) {
            if (isset($percepciones[$cuenta->compra_id])) {
                $cuenta->setAttribute('percepcion', (float) $percepciones[$cuenta->compra_id]);
            }
        }

        $resumen = [
            'por_pagar' => (float) CuentaPorPagar::query()
                ->where('empresa_id', $empresaId)
                ->where('estado', '!=', 'pagado')
                ->selectRaw('COALESCE(SUM(monto_total - monto_pagado), 0) as saldo')
                ->value('saldo'),
            'cuentas_pendientes' => CuentaPorPagar::query()
                ->where('empresa_id', $empresaId)
                ->where('estado', '!=', 'pagado')
                ->count(),
            'vencidas' => CuentaPorPagar::query()
                ->where('empresa_id', $empresaId)
                ->where('estado', '!=', 'pagado')
                ->whereNotNull('fecha_vencimiento')
                ->where('fecha_vencimiento', '<', now()->toDateString())
                ->count(),
        ];

        return Inertia::render('CuentasPorPagar/Index', [
            'cuentas' => $cuentas,
            'filtros' => $filtros,
            'resumen' => $resumen,
            'mediosPago' => MedioPago::elegibles()->orderBy('nombre')->get(['codigo', 'nombre', 'requiere_referencia']),
            'cajaAbierta' => $this->caja->aperturaDe($request->user()) !== null,
        ]);
    }

    public function pagar(Request $request, CuentaPorPagar $cuenta): RedirectResponse
    {
        $usuario = $request->user();

        abort_unless($cuenta->empresa_id === $usuario->empresa_id, 403);

        if ($cuenta->estado === 'pagado') {
            return back()->with('error', 'Esta deuda ya está saldada.');
        }

        $saldo = round((float) $cuenta->monto_total - (float) $cuenta->monto_pagado, 2);

        // pago mixto: llega "pagos" con una línea por medio (S/ 500 efectivo + S/ 300 transferencia). Sin "pagos" es el
        // pago de siempre, con un solo medio
        $mixto = is_array($request->input('pagos')) && $request->input('pagos') !== [];

        $datos = $request->validate([
            ...($mixto ? [
                'pagos' => ['array', 'max:'.CuentaPorCobrarController::MAX_MEDIOS],
                'pagos.*.monto' => ['required', 'numeric', 'gt:0'],
                'pagos.*.medio_pago_codigo' => ['required', 'distinct', MedioPago::reglaElegible()],
                'pagos.*.referencia' => ['nullable', 'string', 'max:100'],
            ] : [
                'monto' => ['required', 'numeric', 'gt:0', "max:{$saldo}"],
                'medio_pago_codigo' => ['required', MedioPago::reglaElegible()],
                'referencia' => ['nullable', 'string', 'max:100'],
            ]),
            // efectivo que no sale del cajón (el dueño paga de su bolsillo): apagado, el pago no toca la caja
            'desde_caja' => ['sometimes', 'boolean'],
        ], [
            'monto.required' => 'Ingresa el monto del pago.',
            'monto.gt' => 'El monto debe ser mayor a 0.',
            'monto.max' => "El monto no puede superar el saldo (S/ {$saldo}).",
            'pagos.max' => 'Un pago admite hasta '.CuentaPorCobrarController::MAX_MEDIOS.' medios de pago.',
            'pagos.*.monto.required' => 'Ingresa el monto de cada medio de pago.',
            'pagos.*.monto.numeric' => 'Ingresa el monto de cada medio de pago.',
            'pagos.*.monto.gt' => 'El monto de cada medio de pago debe ser mayor a 0.',
            'pagos.*.medio_pago_codigo.required' => 'Elige el medio de pago de cada línea.',
            'pagos.*.medio_pago_codigo.distinct' => 'No repitas el mismo medio de pago: suma sus montos en una sola línea.',
        ]);

        // las líneas del pago, una por medio (una sola en el pago de siempre)
        $lineas = collect($mixto ? $datos['pagos'] : [$datos])->map(fn (array $l) => [
            'medio_pago_codigo' => $l['medio_pago_codigo'],
            'monto' => round((float) $l['monto'], 2),
            'referencia' => $l['referencia'] ?? null,
        ])->values();
        $totalPago = round($lineas->sum('monto'), 2);

        if ($lineas->contains(fn ($l) => $l['monto'] <= 0)) {
            return back()->withErrors(['monto' => 'El monto de cada medio de pago debe ser mayor a 0.']);
        }
        if ($totalPago > $saldo + 0.001) {
            return back()->withErrors(['monto' => "El monto no puede superar el saldo (S/ {$saldo})."]);
        }

        // si el pago sale del cajon, necesita caja abierta y efectivo suficiente (solo cuenta la parte en efectivo).
        // Con "desde_caja" apagado el efectivo es de fuera de la caja: baja la deuda y la caja queda igual.
        $apertura = null;
        $efectivo = (float) ($lineas->firstWhere('medio_pago_codigo', 'efectivo')['monto'] ?? 0);
        if ($efectivo > 0 && $request->boolean('desde_caja', true)) {
            $apertura = $this->caja->aperturaDe($usuario);

            if (! $apertura) {
                return back()->with('error', 'Para pagar con efectivo de la caja necesitas abrir caja. Si pagas con dinero de fuera de la caja, apaga "Pagar con dinero de la caja".');
            }

            $disponible = $this->caja->resumen($apertura)['esperado'];
            if ($efectivo > $disponible) {
                return back()->with('error', 'No hay suficiente efectivo en caja (disponible: S/ '.number_format($disponible, 2).'). Si pagas con dinero de fuera de la caja, apaga "Pagar con dinero de la caja".');
            }
        }

        try {
            DB::transaction(function () use ($cuenta, $lineas, $totalPago, $apertura, $usuario) {
                // se relee con bloqueo: un doble clic no puede pagar la deuda dos veces
                $bloqueada = CuentaPorPagar::lockForUpdate()->findOrFail($cuenta->id);
                $monto = $totalPago;
                $saldo = round((float) $bloqueada->monto_total - (float) $bloqueada->monto_pagado, 2);

                if ($bloqueada->estado === 'pagado' || $monto > $saldo + 0.001) {
                    throw new ErrorDeNegocio('El saldo cambió mientras registrabas el pago (ahora es S/ '.number_format($saldo, 2).'). Revisa y vuelve a intentarlo.');
                }

                // un pago por medio; solo el efectivo que sale del cajón queda en la caja (como siempre)
                foreach ($lineas as $linea) {
                    PagoProveedor::create([
                        'empresa_id' => $bloqueada->empresa_id,
                        'cuenta_id' => $bloqueada->id,
                        'apertura_id' => $linea['medio_pago_codigo'] === 'efectivo' ? $apertura?->id : null,
                        'usuario_id' => $usuario->id,
                        'medio_pago_codigo' => $linea['medio_pago_codigo'],
                        'monto' => $linea['monto'],
                        'referencia' => $linea['referencia'],
                    ]);
                }

                $nuevoPagado = round((float) $bloqueada->monto_pagado + $monto, 2);

                $bloqueada->update([
                    'monto_pagado' => $nuevoPagado,
                    'estado' => $nuevoPagado >= (float) $bloqueada->monto_total - 0.001 ? 'pagado' : 'parcial',
                ]);
            });
        } catch (ErrorDeNegocio $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', 'No se pudo registrar el pago. Intenta de nuevo.');
        }

        $cuenta->refresh();

        return back()->with('success', $cuenta->estado === 'pagado'
            ? 'Pago registrado. ¡Deuda saldada!'
            : 'Pago registrado. Saldo restante: S/ '.number_format((float) $cuenta->monto_total - (float) $cuenta->monto_pagado, 2).'.');
    }
}
