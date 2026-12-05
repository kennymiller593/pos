<?php

namespace App\Services;

use App\Exceptions\ErrorDeNegocio;
use App\Models\Empresa;
use App\Models\TipoCambio;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Tipo de cambio del dólar publicado por SUNAT (se usa el de VENTA).
 *
 * La tabla tipos_cambio es de la plataforma (una fila por fecha, la comparten todas las empresas): solo guarda
 * el valor oficial que devuelve la API. Un tipo de cambio escrito a mano por un negocio nunca se guarda ahí:
 * queda solo en su comprobante.
 */
class TipoCambioService
{
    /** Fuera de este rango no es un tipo de cambio sol/dólar creíble: se descarta la respuesta o lo escrito. */
    public const MINIMO = 1.0;

    public const MAXIMO = 20.0;

    /** Si la API no responde, cuánto se espera antes de volver a intentarlo (mientras, se pide el tipo de cambio a mano). */
    public const MINUTOS_SIN_REINTENTO = 2;

    /**
     * Si la API responde con el valor de OTRA fecha (por ejemplo el último publicado), se usa pero no se guarda
     * en la tabla como si fuera el de la fecha pedida: queda en caché este tiempo y luego se vuelve a consultar.
     */
    public const MINUTOS_PROVISIONAL = 60;

    /** Si la API no responde, se usa el último tipo de cambio guardado solo si es de estos últimos días (fin de semana largo). */
    public const DIAS_DE_RESPALDO = 4;

    /** Diferencia a partir de la cual el tipo de cambio que vio la pantalla ya no es el del servidor. */
    public const TOLERANCIA_VISTO = 0.0005;

    public function __construct(private readonly ConsultaApiService $api) {}

    /**
     * Tipo de cambio oficial (venta) de la fecha, o null si no se pudo obtener.
     * Lee la tabla; si no está, lo pide a la API una sola vez (bajo lock) y lo guarda.
     */
    public function delDia(?string $fecha = null): ?float
    {
        $fecha = $fecha ?: now()->toDateString();

        if ($guardado = $this->guardado($fecha)) {
            return $guardado;
        }

        // la API respondió con el valor de otra fecha: vale por un rato, sin guardarse en la tabla
        if (($provisional = $this->provisional($fecha)) !== null) {
            return $provisional;
        }

        // la API acaba de fallar: no se insiste en cada carga de pantalla (cada intento puede tardar varios segundos)
        if (Cache::has("tipo-cambio:sin-respuesta:{$fecha}")) {
            return $this->respaldo($fecha);
        }

        try {
            return Cache::lock("tipo-cambio:{$fecha}", 20)->block(8, function () use ($fecha) {
                // otra petición pudo obtenerlo mientras se esperaba el lock
                $valor = $this->guardado($fecha) ?? $this->provisional($fecha) ?? $this->consultar($fecha);

                if ($valor === null) {
                    Cache::put("tipo-cambio:sin-respuesta:{$fecha}", true, now()->addMinutes(self::MINUTOS_SIN_REINTENTO));
                }

                return $valor ?? $this->respaldo($fecha);
            });
        } catch (LockTimeoutException) {
            return $this->guardado($fecha) ?? $this->provisional($fecha) ?? $this->respaldo($fecha);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Tipo de cambio con que se registra una operación en dólares hoy: el oficial si lo hay;
     * si no, el que escribió el usuario. El manual solo vale cuando no hay oficial.
     *
     * @throws ErrorDeNegocio
     */
    public function resolver(Empresa $empresa, ?float $manual = null, ?float $visto = null): float
    {
        return $this->resolverConOrigen($empresa, $manual, $visto)[0];
    }

    /**
     * Como resolver(), diciendo además si se usó el valor escrito a mano (para dejar constancia en auditoría).
     *
     * $visto: el tipo de cambio con que la pantalla calculó los precios (el oficial que mostraba o el escrito a
     * mano). Si el servidor tiene uno oficial distinto, la operación se rechaza: el documento nunca queda con un
     * tipo de cambio que el usuario no vio. Sin $visto no se compara.
     *
     * Hace la consulta a la API si hace falta: llámalo ANTES de abrir la transacción de la operación.
     *
     * @return array{0: float, 1: bool} [tipo de cambio, ¿es el manual?]
     *
     * @throws ErrorDeNegocio
     */
    public function resolverConOrigen(Empresa $empresa, ?float $manual = null, ?float $visto = null): array
    {
        if (! $empresa->moneda_usd_activo) {
            throw new ErrorDeNegocio('Tu empresa no tiene activada la venta en dólares.');
        }

        return $this->resolverSinEmpresa($manual, $visto);
    }

    /**
     * Lo mismo sin exigir que la empresa tenga activa la venta en dólares: una deuda en dólares se sigue
     * cobrando aunque la función se haya apagado después.
     *
     * @return array{0: float, 1: bool} [tipo de cambio, ¿es el manual?]
     *
     * @throws ErrorDeNegocio
     */
    public function resolverSinEmpresa(?float $manual = null, ?float $visto = null): array
    {
        $oficial = $this->delDia();

        if ($oficial !== null) {
            $this->exigirElVisto($oficial, $visto);

            return [$oficial, false];
        }

        if ($manual === null || $manual <= 0) {
            throw new ErrorDeNegocio('No se pudo obtener el tipo de cambio de hoy. Escríbelo a mano para registrar la operación en dólares.');
        }

        if ($manual < self::MINIMO || $manual > self::MAXIMO) {
            throw new ErrorDeNegocio('El tipo de cambio escrito no parece correcto. Revisa el valor (por ejemplo 3.75).');
        }

        return [round($manual, 4), true];
    }

    /**
     * El tipo de cambio que mostró la pantalla debe ser el que el servidor va a usar.
     *
     * @throws ErrorDeNegocio
     */
    public function exigirElVisto(float $oficial, ?float $visto): void
    {
        if ($visto !== null && $visto > 0 && abs($oficial - $visto) > self::TOLERANCIA_VISTO) {
            throw new ErrorDeNegocio('El tipo de cambio de hoy cambió (ahora S/ '.number_format($oficial, 3).'). Actualiza la página y revisa los precios.');
        }
    }

    /** Valor que la API devolvió con otra fecha y que por eso no se guardó en la tabla (ver MINUTOS_PROVISIONAL). */
    private function provisional(string $fecha): ?float
    {
        $valor = Cache::get("tipo-cambio:provisional:{$fecha}");

        return is_numeric($valor) && (float) $valor > 0 ? (float) $valor : null;
    }

    /**
     * Sin respuesta de la API: el último tipo de cambio guardado antes de la fecha, si es reciente
     * (DIAS_DE_RESPALDO). Más antiguo ya no es creíble: null, y la pantalla lo pide a mano.
     */
    private function respaldo(string $fecha): ?float
    {
        $venta = TipoCambio::query()
            ->whereDate('fecha', '<', $fecha)
            ->whereDate('fecha', '>=', Carbon::parse($fecha)->subDays(self::DIAS_DE_RESPALDO)->toDateString())
            ->orderByDesc('fecha')
            ->value('venta');

        return $venta !== null && (float) $venta >= self::MINIMO && (float) $venta <= self::MAXIMO ? (float) $venta : null;
    }

    private function guardado(string $fecha): ?float
    {
        $venta = TipoCambio::query()->whereDate('fecha', $fecha)->value('venta');

        return $venta !== null && (float) $venta > 0 ? (float) $venta : null;
    }

    private function consultar(string $fecha): ?float
    {
        if (! $this->api->configurado()) {
            return null;
        }

        $respuesta = $this->api->pedir('tipo-cambio/sunat', ['date' => $fecha]);

        if (! $respuesta || ! $respuesta->successful()) {
            return null;
        }

        $venta = round((float) $respuesta->json('sell_price'), 4);
        $compra = round((float) $respuesta->json('buy_price'), 4);

        if ($venta < self::MINIMO || $venta > self::MAXIMO) {
            return null;
        }

        // la tabla guarda el valor oficial DE ESA FECHA. Si la API responde con otra fecha (o sin fecha), el valor
        // se usa pero no se guarda como si fuera el de la fecha pedida: queda en caché y luego se vuelve a preguntar
        $fechaRespuesta = substr(trim((string) $respuesta->json('date')), 0, 10);

        if ($fechaRespuesta !== $fecha) {
            Cache::put("tipo-cambio:provisional:{$fecha}", $venta, now()->addMinutes(self::MINUTOS_PROVISIONAL));

            return $venta;
        }

        TipoCambio::query()->toBase()->insertOrIgnore([
            'fecha' => $fecha,
            'compra' => $compra > 0 ? $compra : $venta,
            'venta' => $venta,
        ]);

        return $venta;
    }
}
