<?php

namespace App\Services;

use App\Exceptions\ErrorDeNegocio;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\Plan;
use App\Models\PlataformaAjuste;
use App\Models\Sucursal;
use App\Models\Suscripcion;
use App\Models\SuscripcionPago;
use App\Models\Usuario;
use App\Support\NumeroALetras;
use Barryvdh\Snappy\Facades\SnappyPdf;
use Barryvdh\Snappy\PdfWrapper;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Estado y límites de la suscripción de cada empresa. Sin pasarela de pago
 * todavía: la prueba se crea al registrarse y los planes se activan o
 * renuevan con `php artisan suscripcion:activar` (o desde la BD).
 */
class SuscripcionService
{
    public const DIAS_PRUEBA = 14;

    /** Ajuste de la plataforma con las horas de gracia (Superadmin → Planes). */
    public const AJUSTE_GRACIA = 'suscripcion_gracia_horas';

    /** Horas de gracia si el ajuste todavía no existe. */
    public const HORAS_GRACIA = 1;

    /** Tope del ajuste: un mes. */
    public const HORAS_GRACIA_MAXIMO = 720;

    /**
     * Horas que una empresa sigue operando después de que termina el último día de su plan.
     * El plan cubre su fecha de fin completa (hasta las 23:59); la gracia empieza a las 00:00 del día siguiente.
     */
    public static function horasGracia(): int
    {
        return max(0, min(self::HORAS_GRACIA_MAXIMO, (int) PlataformaAjuste::valor(self::AJUSTE_GRACIA, self::HORAS_GRACIA)));
    }

    /**
     * La última fecha de fin que todavía da acceso ahora: un plan que terminó el día D sirve hasta las 00:00 del
     * día D+1 más las horas de gracia, o sea mientras D >= la fecha de (ahora - horas de gracia).
     */
    public static function fechaFinMinimaVigente(): string
    {
        return now()->subHours(self::horasGracia())->toDateString();
    }

    /** Hasta cuándo da acceso una suscripción: el final de su último día más la gracia. */
    public static function accesoHasta(Suscripcion $suscripcion): CarbonInterface
    {
        return $suscripcion->fecha_fin->copy()->addDay()->startOfDay()->addHours(self::horasGracia());
    }

    /** Suscripción que hoy da acceso (activa y dentro de fecha + gracia), o null. */
    public function vigente(Empresa $empresa): ?Suscripcion
    {
        return Suscripcion::query()
            ->where('empresa_id', $empresa->id)
            ->where('estado', 'activa')
            ->where('fecha_fin', '>=', self::fechaFinMinimaVigente())
            ->with('plan')
            ->orderByDesc('fecha_fin')
            ->first();
    }

    /** Última suscripción registrada aunque haya vencido (para mostrar el estado). */
    public function ultima(Empresa $empresa): ?Suscripcion
    {
        return Suscripcion::query()
            ->where('empresa_id', $empresa->id)
            ->with('plan')
            ->orderByDesc('fecha_fin')
            ->first();
    }

    /** Crea la prueba gratuita de una empresa recién registrada. */
    public function iniciarPrueba(Empresa $empresa): Suscripcion
    {
        $plan = Plan::where('codigo', 'prueba')->firstOrFail();

        return Suscripcion::create([
            'empresa_id' => $empresa->id,
            'plan_id' => $plan->id,
            'fecha_inicio' => now()->toDateString(),
            'fecha_fin' => now()->addDays(self::DIAS_PRUEBA)->toDateString(),
            'estado' => 'activa',
            'es_prueba' => true,
        ]);
    }

    /**
     * Activa (o renueva) un plan por N meses. La BD solo admite una suscripción
     * activa por empresa: renovar el mismo plan extiende la vigente desde su
     * fecha de fin; cambiar de plan (o salir de la prueba) cierra la anterior
     * y abre una nueva desde hoy.
     */
    public function activar(Empresa $empresa, Plan $plan, int $meses = 1, ?string $nota = null, ?array $pago = null): Suscripcion
    {
        return DB::transaction(function () use ($empresa, $plan, $meses, $nota, $pago) {
            $vigente = $this->vigente($empresa);

            if ($vigente && ! $vigente->es_prueba && $vigente->plan_id === $plan->id && $vigente->fecha_fin->isFuture()) {
                $desde = $vigente->fecha_fin->toDateString();
                $vigente->update([
                    'fecha_fin' => $vigente->fecha_fin->copy()->addMonthsNoOverflow($meses)->toDateString(),
                    'nota' => trim(implode(' | ', array_filter([$vigente->nota, $nota]))) ?: null,
                ]);
                $suscripcion = $vigente->fresh('plan');
            } else {
                // la prueba (u otro plan) deja de regir en cuanto entra el nuevo
                Suscripcion::query()
                    ->where('empresa_id', $empresa->id)
                    ->where('estado', 'activa')
                    ->update(['estado' => 'vencida']);

                $desde = now()->toDateString();
                $suscripcion = Suscripcion::create([
                    'empresa_id' => $empresa->id,
                    'plan_id' => $plan->id,
                    'fecha_inicio' => $desde,
                    'fecha_fin' => now()->addMonthsNoOverflow($meses)->toDateString(),
                    'estado' => 'activa',
                    'es_prueba' => false,
                    'nota' => $nota,
                ]);
            }

            // el pago queda registrado con el periodo que cubre: de él sale el recibo en PDF
            if ($pago !== null) {
                SuscripcionPago::create([
                    'empresa_id' => $empresa->id,
                    'suscripcion_id' => $suscripcion->id,
                    'plan_id' => $plan->id,
                    'meses' => $meses,
                    'monto' => round((float) ($pago['monto'] ?? ((float) $plan->precio_mensual * $meses)), 2),
                    'fecha_pago' => $pago['fecha_pago'] ?? now()->toDateString(),
                    'medio' => $pago['medio'] ?? null,
                    'nota' => $nota,
                    'periodo_desde' => $desde,
                    'periodo_hasta' => $suscripcion->fecha_fin->toDateString(),
                    'usuario_id' => $pago['usuario_id'] ?? null,
                    'origen' => 'registro',
                ]);
            }

            return $suscripcion;
        });
    }

    /**
     * Cambia la fecha de vencimiento de la suscripción vigente (o de la última, si ya venció), p. ej. para que el
     * cliente pague siempre el mismo día del mes. El último pago que terminaba en la fecha anterior pasa a cubrir
     * hasta la nueva, así su recibo dice el periodo real.
     */
    public function cambiarVencimiento(Empresa $empresa, string $fecha): array
    {
        return DB::transaction(function () use ($empresa, $fecha) {
            $suscripcion = $this->vigente($empresa) ?? $this->ultima($empresa);

            if (! $suscripcion) {
                throw new ErrorDeNegocio('La empresa no tiene ninguna suscripción.');
            }

            $nueva = Carbon::parse($fecha)->startOfDay();

            if ($nueva->lte($suscripcion->fecha_inicio)) {
                throw new ErrorDeNegocio('La fecha de vencimiento debe ser posterior al inicio de la suscripción ('.$suscripcion->fecha_inicio->format('d/m/Y').').');
            }

            $anterior = $suscripcion->fecha_fin->toDateString();

            // si vuelve a quedar vigente, se reactiva; solo puede haber una activa por empresa
            if ($suscripcion->estado !== 'activa' && $nueva->gte(now()->startOfDay())) {
                Suscripcion::query()->where('empresa_id', $empresa->id)->where('estado', 'activa')
                    ->whereKeyNot($suscripcion->id)->update(['estado' => 'vencida']);
            }

            $suscripcion->update([
                'fecha_fin' => $nueva->toDateString(),
                'estado' => $nueva->gte(now()->startOfDay()) ? 'activa' : $suscripcion->estado,
            ]);

            SuscripcionPago::query()
                ->where('suscripcion_id', $suscripcion->id)
                ->whereDate('periodo_hasta', $anterior)
                ->whereDate('periodo_desde', '<', $nueva->toDateString())
                ->update(['periodo_hasta' => $nueva->toDateString(), 'actualizado_en' => now()]);

            return ['suscripcion' => $suscripcion->fresh('plan'), 'anterior' => $anterior];
        });
    }

    /** Recibo en PDF de un pago (lo bajan el superadmin y la propia empresa). */
    public function reciboPdf(SuscripcionPago $pago): PdfWrapper
    {
        $pago->loadMissing(['plan:id,nombre', 'empresa']);

        $emisor = PlataformaAjuste::valor('recibo_emisor');
        $emisor = (is_array($emisor) ? $emisor : []) + ['marca' => config('app.name', 'InkaPos')];

        return SnappyPdf::loadView('pdf.recibo-suscripcion', [
            'pago' => $pago,
            'empresa' => $pago->empresa,
            'emisor' => $emisor,
            'letras' => NumeroALetras::enMoneda((float) $pago->monto, 'PEN'),
        ])
            ->setOption('page-size', 'A4')
            ->setOption('margin-top', '14')
            ->setOption('margin-bottom', '14')
            ->setOption('margin-left', '16')
            ->setOption('margin-right', '16')
            ->setOption('encoding', 'utf-8');
    }

    /** Pagos de la empresa para las listas, del más reciente al más antiguo. */
    public function pagosDe(Empresa $empresa): array
    {
        return SuscripcionPago::query()
            ->where('empresa_id', $empresa->id)
            ->with('plan:id,nombre')
            ->orderByDesc('fecha_pago')->orderByDesc('numero')
            ->get()
            ->map(fn (SuscripcionPago $p) => [
                'id' => $p->id,
                'numero' => $p->codigo(),
                'plan' => $p->plan?->nombre,
                'meses' => $p->meses,
                'monto' => (float) $p->monto,
                'fecha_pago' => $p->fecha_pago->toDateString(),
                'medio' => $p->medio,
                'nota' => $p->nota,
                'periodo_desde' => $p->periodo_desde->toDateString(),
                'periodo_hasta' => $p->periodo_hasta->toDateString(),
                'historial' => $p->origen === 'historial',
            ])->all();
    }

    /** Resumen para el frontend (banner y pantalla de suscripción). */
    public function resumen(Empresa $empresa): array
    {
        $suscripcion = $this->vigente($empresa) ?? $this->ultima($empresa);

        if (! $suscripcion) {
            return ['estado' => 'sin_plan', 'plan' => null, 'fecha_fin' => null, 'dias_restantes' => 0, 'es_prueba' => false, 'vigente' => false, 'gracia_hasta' => null, 'gracia_horas' => self::horasGracia()];
        }

        $diasRestantes = (int) now()->startOfDay()->diffInDays($suscripcion->fecha_fin->startOfDay(), false);
        $hasta = self::accesoHasta($suscripcion);
        $vigente = $suscripcion->estado === 'activa' && now()->lt($hasta);

        return [
            'estado' => $vigente ? ($diasRestantes < 0 ? 'en_gracia' : 'activa') : 'vencida',
            // hasta cuándo se puede seguir operando (fin del plan + gracia), para el aviso de "renueva antes de..."
            'gracia_hasta' => $hasta->toDateTimeString(),
            'gracia_horas' => self::horasGracia(),
            'plan' => $suscripcion->plan?->nombre,
            'plan_codigo' => $suscripcion->plan?->codigo,
            'fecha_fin' => $suscripcion->fecha_fin->toDateString(),
            'dias_restantes' => $diasRestantes,
            'es_prueba' => (bool) $suscripcion->es_prueba,
            'vigente' => $vigente,
        ];
    }

    /**
     * Todos los comprobantes del mes (con notas de venta): los anulados no son uso. Es la actividad que ve
     * el superadmin; el cupo del plan lo mide comprobantesParaLimite().
     */
    public function comprobantesDelMes(Empresa $empresa): int
    {
        return Comprobante::where('empresa_id', $empresa->id)
            ->where('estado', '!=', 'anulado')
            ->where('fecha_emision', '>=', now()->startOfMonth()->toDateString())
            ->count();
    }

    /**
     * Comprobantes del mes que gastan el cupo del plan: los electrónicos (boletas, facturas, notas de crédito).
     * Las notas de venta son ilimitadas en todos los planes y los anulados no son uso.
     */
    public function comprobantesParaLimite(Empresa $empresa): int
    {
        return Comprobante::where('empresa_id', $empresa->id)
            ->where('estado', '!=', 'anulado')
            ->where('tipo_comprobante_codigo', '!=', '00')
            ->where('fecha_emision', '>=', now()->startOfMonth()->toDateString())
            ->count();
    }

    /**
     * Comprueba un límite del plan antes de crear un usuario, una sucursal o un comprobante.
     *
     * @param  'usuarios'|'sucursales'|'comprobantes'  $recurso
     *
     * @throws ErrorDeNegocio
     */
    public function verificarLimite(Empresa $empresa, string $recurso): void
    {
        $plan = $this->vigente($empresa)?->plan;

        if (! $plan) {
            throw new ErrorDeNegocio('Tu suscripción no está vigente. Renueva tu plan para seguir operando.');
        }

        [$maximo, $actual, $mensaje] = match ($recurso) {
            'usuarios' => [
                $plan->max_usuarios,
                Usuario::where('empresa_id', $empresa->id)->where('activo', true)->where('es_superadmin', false)->count(),
                'usuarios activos',
            ],
            'sucursales' => [
                $plan->max_sucursales,
                Sucursal::where('empresa_id', $empresa->id)->where('activo', true)->count(),
                'sucursales activas',
            ],
            'comprobantes' => [
                $plan->max_comprobantes_mes,
                $this->comprobantesParaLimite($empresa),
                'comprobantes electrónicos este mes',
            ],
        };

        if ($maximo !== null && $actual >= $maximo) {
            throw new ErrorDeNegocio("Tu plan {$plan->nombre} permite hasta {$maximo} {$mensaje} y ya llegaste al límite. Cambia de plan en Suscripción.");
        }
    }
}
