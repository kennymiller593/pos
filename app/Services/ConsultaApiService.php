<?php

namespace App\Services;

use App\Models\CuentaConsulta;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Llama a la API de consultas de DNI y RUC (Decolecta) eligiendo la cuenta.
 *
 * Las cuentas las registra la plataforma (superadmin → Consultas DNI / RUC). Se intenta primero con la que
 * está marcada "en uso" y, si responde que no puede atender (cuota agotada o token inválido: 401, 403 o 429),
 * se pausa unos minutos y se sigue con las demás, que hacen de respaldo. Así una cuota agotada no deja sin
 * búsqueda por DNI/RUC a todos los negocios. Sin cuentas registradas se usa el token del .env, como antes.
 */
class ConsultaApiService
{
    /** Respuestas con que la API dice "esta cuenta no puede": se prueba con la siguiente. */
    private const CUENTA_NO_PUEDE = [401, 402, 403, 429];

    public const SEGUNDOS = 10;

    /**
     * La respuesta de la API (también un 404/422 "no existe"), o null si ninguna cuenta pudo atender
     * o no hubo conexión.
     *
     * @param  ?CuentaConsulta  $solo  para probar una cuenta concreta, aunque esté en pausa
     */
    public function pedir(string $ruta, array $consulta, ?CuentaConsulta $solo = null): ?Response
    {
        foreach ($solo ? [$solo] : $this->cuentas() as $cuenta) {
            try {
                $respuesta = Http::withToken($cuenta instanceof CuentaConsulta ? $cuenta->token : $cuenta)
                    ->acceptJson()
                    ->timeout(self::SEGUNDOS)
                    ->get(rtrim((string) config('services.decolecta.url'), '/').'/'.ltrim($ruta, '/'), $consulta);
            } catch (ConnectionException) {
                // sin conexión con la API: no es culpa de la cuenta, y con otra pasaría lo mismo
                return null;
            } catch (Throwable $e) {
                report($e);

                return null;
            }

            if (in_array($respuesta->status(), self::CUENTA_NO_PUEDE, true)) {
                $this->anotarFallo($cuenta, $respuesta);

                continue;
            }

            if ($respuesta->serverError()) {
                // la API está caída: tampoco es de la cuenta
                $this->anotarError($cuenta, "La API respondió con error {$respuesta->status()}.", pausar: false);

                return null;
            }

            $this->anotarExito($cuenta);

            return $respuesta;
        }

        return null;
    }

    /** ¿Hay con qué consultar? (alguna cuenta registrada o el token del .env) */
    public function configurado(): bool
    {
        return CuentaConsulta::query()->exists() || filled(config('services.decolecta.token'));
    }

    /**
     * En qué orden se intenta: la marcada "en uso", luego las demás por su orden; las que están en pausa van
     * al final (si todas lo están, igual se intenta: puede que ya les hayan renovado la cuota).
     * Sin cuentas registradas, el token del .env.
     *
     * @return list<CuentaConsulta|string>
     */
    public function cuentas(): array
    {
        $cuentas = CuentaConsulta::query()->orderByDesc('en_uso')->orderBy('orden')->orderBy('creado_en')->get();

        if ($cuentas->isEmpty()) {
            return filled(config('services.decolecta.token')) ? [(string) config('services.decolecta.token')] : [];
        }

        return $cuentas->sortBy(fn (CuentaConsulta $c) => $c->enPausa() ? 1 : 0)->values()->all();
    }

    private function anotarExito(CuentaConsulta|string $cuenta): void
    {
        if (! $cuenta instanceof CuentaConsulta) {
            return;
        }

        // el contador se actualiza en la base (no leer-sumar-guardar): dos consultas a la vez no se pisan
        $mes = now()->format('Y-m');
        CuentaConsulta::whereKey($cuenta->id)->toBase()->update([
            'consultas_mes' => DB::raw('CASE WHEN mes = '.DB::getPdo()->quote($mes).' THEN consultas_mes + 1 ELSE 1 END'),
            'mes' => $mes,
            'ultimo_ok_en' => now(),
            'pausada_hasta' => null,
        ]);
    }

    private function anotarFallo(CuentaConsulta|string $cuenta, Response $respuesta): void
    {
        $motivo = match ($respuesta->status()) {
            401 => 'Token inválido o cuota agotada (la API respondió 401).',
            429 => 'Demasiadas consultas o cuota agotada (la API respondió 429).',
            default => "Cuota agotada o cuenta sin acceso (la API respondió {$respuesta->status()}).",
        };

        // si la API explica el motivo en JSON, se guarda (no el HTML de una página de error)
        $detalle = $respuesta->json('message') ?? $respuesta->json('error');
        if (is_string($detalle) && $detalle !== '') {
            $motivo .= ' '.Str::limit($detalle, 160);
        }

        $this->anotarError($cuenta, $motivo, pausar: true);
    }

    private function anotarError(CuentaConsulta|string $cuenta, string $motivo, bool $pausar): void
    {
        if (! $cuenta instanceof CuentaConsulta) {
            return;
        }

        CuentaConsulta::whereKey($cuenta->id)->toBase()->update(array_filter([
            'ultimo_error' => $motivo,
            'ultimo_error_en' => now(),
            'pausada_hasta' => $pausar ? now()->addMinutes(CuentaConsulta::MINUTOS_DE_PAUSA) : null,
        ], fn ($v) => $v !== null));
    }
}
