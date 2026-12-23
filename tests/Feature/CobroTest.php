<?php

namespace Tests\Feature;

use App\Models\AperturaCaja;
use App\Models\CuentaPorCobrar;
use App\Services\CajaService;
use Tests\Concerns\CreaEscenarioPos;
use Tests\TestCase;

class CobroTest extends TestCase
{
    use CreaEscenarioPos;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenarioBase();
    }

    private function crearDeudaDe60(): CuentaPorCobrar
    {
        $producto = $this->crearProducto(precio: 30.00);
        $this->darStock($producto, 10, 20.00);
        $this->abrirCaja(100);
        $cliente = $this->crearCliente(limiteCredito: 100);

        $this->actingAs($this->admin)->post('/pos/ventas', [
            'tipo_comprobante_codigo' => '00',
            'cliente_id' => $cliente->id,
            'es_credito' => true,
            'items' => [['presentacion_id' => $producto->presentaciones->first()->id, 'cantidad' => 2]],
            'pagos' => [],
        ]);

        return CuentaPorCobrar::where('cliente_id', $cliente->id)->firstOrFail();
    }

    public function test_cobro_parcial_y_luego_total(): void
    {
        $cuenta = $this->crearDeudaDe60();

        // cobro parcial de 20 en efectivo
        $this->actingAs($this->admin)
            ->post("/cuentas-por-cobrar/{$cuenta->id}/cobrar", ['monto' => 20, 'medio_pago_codigo' => 'efectivo'])
            ->assertSessionHas('success');

        $cuenta->refresh();
        $this->assertSame('parcial', $cuenta->estado);
        $this->assertEqualsWithDelta(20, (float) $cuenta->monto_pagado, 0.001);

        // cobro del saldo
        $this->actingAs($this->admin)
            ->post("/cuentas-por-cobrar/{$cuenta->id}/cobrar", ['monto' => 40, 'medio_pago_codigo' => 'yape', 'referencia' => 'YP-1'])
            ->assertSessionHas('success');

        $cuenta->refresh();
        $this->assertSame('pagado', $cuenta->estado);
        $this->assertSame(2, $cuenta->cobros()->count());

        // no se puede cobrar una cuenta pagada
        $this->actingAs($this->admin)
            ->post("/cuentas-por-cobrar/{$cuenta->id}/cobrar", ['monto' => 10, 'medio_pago_codigo' => 'efectivo'])
            ->assertSessionHas('error');
    }

    public function test_el_cobro_no_puede_exceder_el_saldo(): void
    {
        $cuenta = $this->crearDeudaDe60();

        $respuesta = $this->actingAs($this->admin)
            ->from('/cuentas-por-cobrar')
            ->post("/cuentas-por-cobrar/{$cuenta->id}/cobrar", ['monto' => 99, 'medio_pago_codigo' => 'efectivo']);

        $respuesta->assertSessionHasErrors('monto');
        $this->assertEqualsWithDelta(0, (float) $cuenta->fresh()->monto_pagado, 0.001);
    }

    public function test_cobrar_requiere_caja_abierta(): void
    {
        $cuenta = $this->crearDeudaDe60();

        // cerrar el turno antes de intentar cobrar
        $this->actingAs($this->admin)->post('/caja/cerrar', ['monto_cierre' => 100]);

        $respuesta = $this->actingAs($this->admin)
            ->post("/cuentas-por-cobrar/{$cuenta->id}/cobrar", ['monto' => 20, 'medio_pago_codigo' => 'efectivo']);

        $respuesta->assertSessionHas('error');
        $this->assertSame(0, $cuenta->cobros()->count());
    }

    public function test_cobro_mixto_con_varios_medios_en_una_sola_operacion(): void
    {
        $cuenta = $this->crearDeudaDe60();
        $apertura = AperturaCaja::where('usuario_id', $this->admin->id)->whereNull('cerrada_en')->firstOrFail();
        $caja = app(CajaService::class);
        $efectivoAntes = $caja->resumen($apertura)['esperado'];

        // S/ 35 en efectivo + S/ 15 por Yape: cobro parcial de 50
        $this->actingAs($this->admin)->post("/cuentas-por-cobrar/{$cuenta->id}/cobrar", [
            'pagos' => [
                ['medio_pago_codigo' => 'efectivo', 'monto' => 35],
                ['medio_pago_codigo' => 'yape', 'monto' => 15, 'referencia' => 'YP-77'],
            ],
        ])->assertSessionHas('success');

        $cuenta->refresh();
        $this->assertSame('parcial', $cuenta->estado);
        $this->assertEqualsWithDelta(50, (float) $cuenta->monto_pagado, 0.001);
        $this->assertSame(
            ['efectivo' => '35.00', 'yape' => '15.00'],
            $cuenta->cobros()->orderBy('medio_pago_codigo')->pluck('monto', 'medio_pago_codigo')->all(),
        );
        $this->assertSame('YP-77', $cuenta->cobros()->where('medio_pago_codigo', 'yape')->value('referencia'));
        // a la caja solo entra en efectivo la parte en efectivo; el Yape queda en su medio
        $this->assertEqualsWithDelta($efectivoAntes + 35, $caja->resumen($apertura)['esperado'], 0.001);
        $porMedio = collect($caja->resumenPorMedio($apertura))->keyBy('codigo');
        $this->assertEqualsWithDelta(15, $porMedio['yape']['cobros'], 0.001);

        // la suma no puede pasar del saldo (quedan 10): no se guarda ninguna línea
        $this->actingAs($this->admin)->post("/cuentas-por-cobrar/{$cuenta->id}/cobrar", [
            'pagos' => [['medio_pago_codigo' => 'efectivo', 'monto' => 6], ['medio_pago_codigo' => 'yape', 'monto' => 6]],
        ])->assertSessionHasErrors('monto');
        $this->assertSame(2, $cuenta->cobros()->count());

        // no se repite el medio ni se aceptan montos en cero o medios que no existen
        foreach ([
            [['medio_pago_codigo' => 'efectivo', 'monto' => 5], ['medio_pago_codigo' => 'efectivo', 'monto' => 5]],
            [['medio_pago_codigo' => 'efectivo', 'monto' => 5], ['medio_pago_codigo' => 'yape', 'monto' => 0]],
            [['medio_pago_codigo' => 'efectivo', 'monto' => 5], ['medio_pago_codigo' => 'inventado', 'monto' => 5]],
        ] as $pagos) {
            $this->actingAs($this->admin)->post("/cuentas-por-cobrar/{$cuenta->id}/cobrar", ['pagos' => $pagos])->assertSessionHasErrors();
        }
        $this->assertSame(2, $cuenta->cobros()->count());

        // el saldo exacto entre dos medios salda la cuenta
        $this->actingAs($this->admin)->post("/cuentas-por-cobrar/{$cuenta->id}/cobrar", [
            'pagos' => [['medio_pago_codigo' => 'efectivo', 'monto' => 4.5], ['medio_pago_codigo' => 'yape', 'monto' => 5.5]],
        ])->assertSessionHas('success');
        $this->assertSame('pagado', $cuenta->fresh()->estado);
        $this->assertSame(4, $cuenta->cobros()->count());
    }
}
