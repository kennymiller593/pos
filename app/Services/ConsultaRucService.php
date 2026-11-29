<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * Consulta de RUC en SUNAT vía Decolecta. Cachea los aciertos 24 h (y los
 * "no existe" 1 h) para no gastar el plan. La cuenta con que se consulta la
 * elige ConsultaApiService (las administra la plataforma).
 */
class ConsultaRucService
{
    public const NO_EXISTE = 'no_existe';

    public const SIN_SERVICIO = 'sin_servicio';

    public function __construct(private readonly ConsultaApiService $api) {}

    /**
     * @return array{ruc: string, razon_social: ?string, direccion: ?string, distrito: ?string, provincia: ?string, departamento: ?string, ubigeo: ?string, estado: ?string, condicion: ?string}|string
     */
    public function consultar(string $numero): array|string
    {
        if (! $this->api->configurado()) {
            return self::SIN_SERVICIO;
        }

        $claveCache = "consulta.ruc.{$numero}";
        $datos = Cache::get($claveCache);

        if ($datos === self::NO_EXISTE) {
            return self::NO_EXISTE;
        }

        if ($datos === null) {
            $respuesta = $this->api->pedir('sunat/ruc', ['numero' => $numero]);

            if ($respuesta === null) {
                return self::SIN_SERVICIO;
            }

            // Decolecta responde 422 cuando el RUC no existe en SUNAT
            if ($respuesta->notFound() || $respuesta->unprocessableEntity()) {
                Cache::put($claveCache, self::NO_EXISTE, now()->addHour());

                return self::NO_EXISTE;
            }

            $datos = $respuesta->json();
            if (! $respuesta->successful() || ! is_array($datos)) {
                return self::SIN_SERVICIO;
            }

            Cache::put($claveCache, $datos, now()->addDay());
        }

        // SUNAT devuelve "-" en varios campos (tipico en RUC 10 de personas naturales)
        $limpiar = fn (?string $valor): ?string => in_array($valor = trim((string) $valor), ['', '-'], true) ? null : $valor;
        $ubigeo = $limpiar($datos['ubigeo'] ?? null);

        return [
            'ruc' => $datos['numero_documento'] ?? $numero,
            'razon_social' => $limpiar($datos['razon_social'] ?? null),
            'direccion' => $limpiar($datos['direccion'] ?? null),
            'distrito' => $limpiar($datos['distrito'] ?? null),
            'provincia' => $limpiar($datos['provincia'] ?? null),
            'departamento' => $limpiar($datos['departamento'] ?? null),
            'ubigeo' => preg_match('/^\d{6}$/', (string) $ubigeo) ? $ubigeo : null,
            'estado' => $datos['estado'] ?? null,
            'condicion' => $datos['condicion'] ?? null,
        ];
    }
}
