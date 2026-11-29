<?php

namespace App\Services;

use App\Exceptions\ErrorDeNegocio;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\Plan;
use App\Models\PlataformaAjuste;
use App\Models\Sucursal;
use App\Models\Suscripcion;
use App\Models\Usuario;
use Carbon\CarbonInterface;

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
    public function activar(Empresa $empresa, Plan $plan, int $meses = 1, ?string $nota = null): Suscripcion
    {
        $vigente = $this->vigente($empresa);

        if ($vigente && ! $vigente->es_prueba && $vigente->plan_id === $plan->id && $vigente->fecha_fin->isFuture()) {
            $vigente->update([
                'fecha_fin' => $vigente->fecha_fin->copy()->addMonthsNoOverflow($meses)->toDateString(),
                'nota' => trim(implode(' | ', array_filter([$vigente->nota, $nota]))) ?: null,
            ]);

            return $vigente->fresh('plan');
        }

        // la prueba (u otro plan) deja de regir en cuanto entra el nuevo
        Suscripcion::query()
            ->where('empresa_id', $empresa->id)
            ->where('estado', 'activa')
            ->update(['estado' => 'vencida']);

        return Suscripcion::create([
            'empresa_id' => $empresa->id,
            'plan_id' => $plan->id,
            'fecha_inicio' => now()->toDateString(),
            'fecha_fin' => now()->addMonthsNoOverflow($meses)->toDateString(),
            'estado' => 'activa',
            'es_prueba' => false,
            'nota' => $nota,
        ]);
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
                Comprobante::where('empresa_id', $empresa->id)
                    ->where('fecha_emision', '>=', now()->startOfMonth()->toDateString())
                    ->count(),
                'comprobantes este mes',
            ],
        };

        if ($maximo !== null && $actual >= $maximo) {
            throw new ErrorDeNegocio("Tu plan {$plan->nombre} permite hasta {$maximo} {$mensaje} y ya llegaste al límite. Cambia de plan en Suscripción.");
        }
    }
}
