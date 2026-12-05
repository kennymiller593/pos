<?php

namespace Tests\Concerns;

use App\Models\Cliente;
use App\Models\SerieCorrelativo;
use App\Models\TipoCambio;
use App\Services\Sunat\EnviadorSunat;
use App\Services\Sunat\RespuestaSunat;
use App\Support\DocumentoIdentidad;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\Fakes\EnviadorSunatFalso;

/**
 * Lo que comparten los tests de venta en dólares: facturación electrónica con el enviador de SUNAT doblado
 * y la API del tipo de cambio simulada (nunca se consulta la real).
 */
trait PreparaDolares
{
    protected EnviadorSunatFalso $enviador;

    /** Tipo de cambio (venta) que responde la API simulada; null = la API falla. */
    protected ?float $tipoCambioApi = null;

    /** Fecha que trae la respuesta simulada en "date"; null = la fecha de hoy (la pedida). */
    protected ?string $fechaApi = null;

    /** Veces que se llamó a la API simulada. */
    protected int $consultasApi = 0;

    /** Se ejecuta en cada llamada a la API simulada (por ejemplo, para anotar si había una transacción abierta). */
    protected ?\Closure $alConsultarApi = null;

    private bool $apiSimulada = false;

    protected function prepararFacturacion(): void
    {
        $this->empresa->update([
            'certificado_digital' => 'CERTIFICADO-DE-PRUEBA',
            'clave_certificado' => 'clave123',
            'usuario_sol' => 'MODDATOS',
            'clave_sol' => 'moddatos',
            'entorno_sunat' => 'beta',
            'facturacion_electronica' => true,
        ]);

        foreach (['03' => 'B001', '01' => 'F001'] as $tipo => $serie) {
            SerieCorrelativo::create([
                'empresa_id' => $this->empresa->id,
                'sucursal_id' => $this->sucursal->id,
                'tipo_comprobante_codigo' => $tipo,
                'serie' => $serie,
                'correlativo' => 0,
            ]);
        }

        $this->enviador = new EnviadorSunatFalso;
        $this->enviador->respuesta = new RespuestaSunat(aceptado: true, codigo: '0', mensaje: 'Aceptada', xml: '<xml/>', hash: 'HASH');
        $this->app->instance(EnviadorSunat::class, $this->enviador);

        $this->admin->unsetRelation('empresa');
    }

    protected function activarDolares(bool $activo = true): void
    {
        $this->empresa->update(['moneda_usd_activo' => $activo]);
        $this->admin->unsetRelation('empresa');
    }

    /**
     * La API responde el tipo de cambio dado (venta), o falla si es null. La tabla arranca sin ninguno
     * (dentro de la transacción del test), para que se consulte.
     */
    protected function apiTipoCambio(?float $venta): void
    {
        Config::set('services.decolecta.url', 'https://api.decolecta.test/v1');
        Config::set('services.decolecta.token', 'token-de-prueba');
        Cache::flush();
        TipoCambio::query()->delete();
        $this->tipoCambioApi = $venta;

        // se registra una sola vez: la respuesta sale del valor vigente (un segundo Http::fake no reemplaza al primero)
        if ($this->apiSimulada) {
            return;
        }
        $this->apiSimulada = true;

        Http::preventStrayRequests();
        Http::fake(['api.decolecta.test/*' => function () {
            $this->consultasApi++;
            if ($this->alConsultarApi) {
                ($this->alConsultarApi)();
            }

            return $this->tipoCambioApi === null
                ? Http::response(['message' => 'error'], 500)
                : Http::response([
                    'buy_price' => number_format($this->tipoCambioApi - 0.006, 3, '.', ''),
                    'sell_price' => number_format($this->tipoCambioApi, 3, '.', ''),
                    'base_currency' => 'USD',
                    'quote_currency' => 'PEN',
                    'date' => $this->fechaApi ?? now()->toDateString(),
                ]);
        }]);
    }

    protected function clienteConRuc(float $limiteCredito = 0): Cliente
    {
        return Cliente::create([
            'empresa_id' => $this->empresa->id,
            'tipo_documento_codigo' => '6',
            'numero_documento' => DocumentoIdentidad::completarRuc('20'.random_int(10000000, 99999999)),
            'nombre' => 'Servicios Test '.random_int(1000, 9999).' SAC',
            'direccion' => 'Av. Prueba 123',
            'limite_credito' => $limiteCredito,
        ]);
    }
}
