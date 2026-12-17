<?php

namespace App\Services;

use App\Models\CuentaConsulta;
use GuzzleHttp\Psr7\Response as RespuestaPsr;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Llama a la API de consultas de DNI y RUC (Decolecta o APIsPERU) eligiendo la cuenta.
 *
 * Las cuentas las registra la plataforma (superadmin → Consultas DNI / RUC). Se intenta primero con la que
 * está marcada "en uso" y, si responde que no puede atender (cuota agotada o token inválido: 401, 403 o 429),
 * se pausa unos minutos y se sigue con las demás, que hacen de respaldo. Así una cuota agotada no deja sin
 * búsqueda por DNI/RUC a todos los negocios. Sin cuentas registradas se usa el token del .env, como antes.
 *
 * Quien consulta pide siempre con las rutas y los campos de Decolecta: lo que responde APIsPERU se traduce aquí.
 * El tipo de cambio solo lo da Decolecta: para esa ruta las cuentas de APIsPERU no cuentan.
 */
class ConsultaApiService
{
    /** Respuestas con que la API dice "esta cuenta no puede": se prueba con la siguiente. */
    private const CUENTA_NO_PUEDE = [401, 402, 403, 429];

    public const SEGUNDOS = 10;

    /** Rutas de Decolecta que APIsPERU también atiende, con la suya. */
    private const RUTAS_APISPERU = ['sunat/ruc' => 'ruc', 'reniec/dni' => 'dni'];

    /**
     * La respuesta de la API (también un 404/422 "no existe"), o null si ninguna cuenta pudo atender
     * o no hubo conexión.
     *
     * @param  ?CuentaConsulta  $solo  para probar una cuenta concreta, aunque esté en pausa
     */
    public function pedir(string $ruta, array $consulta, ?CuentaConsulta $solo = null): ?Response
    {
        // proveedores sin conexión o caídos: con otra cuenta del mismo pasaría lo mismo, con otro proveedor no
        $caidos = [];

        foreach ($solo ? [$solo] : $this->cuentas($ruta) as $cuenta) {
            $proveedor = $cuenta instanceof CuentaConsulta ? $cuenta->proveedor : CuentaConsulta::DECOLECTA;
            if (in_array($proveedor, $caidos, true)) {
                continue;
            }

            try {
                $respuesta = $proveedor === CuentaConsulta::APISPERU
                    ? $this->pedirApisPeru($cuenta->token, $ruta, $consulta)
                    : Http::withToken($cuenta instanceof CuentaConsulta ? $cuenta->token : $cuenta)
                        ->acceptJson()
                        ->timeout(self::SEGUNDOS)
                        ->get(rtrim((string) config('services.decolecta.url'), '/').'/'.ltrim($ruta, '/'), $consulta);
            } catch (ConnectionException) {
                // sin conexión con la API: no es culpa de la cuenta
                $caidos[] = $proveedor;

                continue;
            } catch (Throwable $e) {
                report($e);
                $caidos[] = $proveedor;

                continue;
            }

            if (in_array($respuesta->status(), self::CUENTA_NO_PUEDE, true)) {
                $this->anotarFallo($cuenta, $respuesta);

                continue;
            }

            if ($respuesta->serverError()) {
                // la API está caída: tampoco es de la cuenta
                $detalle = $respuesta->json('message');
                $this->anotarError($cuenta, "La API respondió con error {$respuesta->status()}.".(is_string($detalle) && $detalle !== '' ? ' '.Str::limit($detalle, 160) : ''), pausar: false);
                $caidos[] = $proveedor;

                continue;
            }

            $this->anotarExito($cuenta);

            return $respuesta;
        }

        return null;
    }

    /**
     * Consulta en APIsPERU y devuelve la respuesta con los campos y códigos de Decolecta, que es lo que leen todos.
     * APIsPERU responde 200 también cuando no encuentra el documento ({"success": false, "message": "..."}): eso se
     * convierte en 404; si el mensaje habla de la cuenta (límite, plan, token), en 429; y si no se reconoce, en 502,
     * para que responda otro proveedor y el motivo quede a la vista en el superadmin.
     */
    private function pedirApisPeru(string $token, string $ruta, array $consulta): Response
    {
        $recurso = self::RUTAS_APISPERU[trim($ruta, '/')];
        // el token va en la cabecera y no en la dirección, para que no quede escrito en ningún registro
        $respuesta = Http::withToken($token)
            ->acceptJson()
            ->timeout(self::SEGUNDOS)
            ->get(rtrim((string) config('services.apisperu.url'), '/')."/{$recurso}/".rawurlencode((string) ($consulta['numero'] ?? '')));

        if (! $respuesta->successful()) {
            return $respuesta;
        }

        $d = $respuesta->json();
        $mensaje = is_array($d) && is_string($d['message'] ?? null) ? $d['message'] : '';

        if ($recurso === 'dni' && filled($d['nombres'] ?? null)) {
            $apellidos = trim(($d['apellidoPaterno'] ?? '').' '.($d['apellidoMaterno'] ?? ''));

            return $this->respuesta(200, [
                'document_number' => $d['dni'] ?? $consulta['numero'],
                'first_name' => $d['nombres'],
                'first_last_name' => $d['apellidoPaterno'] ?? '',
                'second_last_name' => $d['apellidoMaterno'] ?? '',
                'full_name' => trim("{$apellidos} {$d['nombres']}"),
            ]);
        }

        if ($recurso === 'ruc' && filled($d['razonSocial'] ?? null)) {
            return $this->respuesta(200, [
                'numero_documento' => $d['ruc'] ?? $consulta['numero'],
                'razon_social' => $d['razonSocial'],
                ...array_intersect_key($d, array_flip(['direccion', 'distrito', 'provincia', 'departamento', 'ubigeo', 'estado', 'condicion'])),
            ]);
        }

        return match (true) {
            (bool) preg_match('/l[ií]mite|cuota|exced|agotad|suscripci|\bplan\b|token/iu', $mensaje) => $this->respuesta(429, ['message' => $mensaje]),
            (bool) preg_match('/no se encontr|no encontrad|no existe|sin resultados|inv[aá]lid|no v[aá]lid/iu', $mensaje) => $this->respuesta(404, ['message' => $mensaje]),
            default => $this->respuesta(502, ['message' => $mensaje]),
        };
    }

    private function respuesta(int $estado, array $datos): Response
    {
        return new Response(new RespuestaPsr($estado, ['Content-Type' => 'application/json'], json_encode($datos)));
    }

    /** ¿Hay con qué consultar? (alguna cuenta registrada o el token del .env) */
    public function configurado(): bool
    {
        return CuentaConsulta::query()->exists() || filled(config('services.decolecta.token'));
    }

    /**
     * En qué orden se intenta: la marcada "en uso", luego las demás por su orden; las que están en pausa van
     * al final (si todas lo están, igual se intenta: puede que ya les hayan renovado la cuota).
     * Sin cuentas registradas (o ninguna que atienda esa ruta), el token del .env.
     *
     * @return list<CuentaConsulta|string>
     */
    public function cuentas(string $ruta = 'sunat/ruc'): array
    {
        $cuentas = CuentaConsulta::query()->orderByDesc('en_uso')->orderBy('orden')->orderBy('creado_en')->get()
            ->reject(fn (CuentaConsulta $c) => $c->proveedor === CuentaConsulta::APISPERU && ! isset(self::RUTAS_APISPERU[trim($ruta, '/')]));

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
