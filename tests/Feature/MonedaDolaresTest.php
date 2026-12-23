<?php

namespace Tests\Feature;

use App\Models\AperturaCaja;
use App\Models\Auditoria;
use App\Models\Cobro;
use App\Models\Comprobante;
use App\Models\Cotizacion;
use App\Models\CuentaPorCobrar;
use App\Models\MovimientoCaja;
use App\Models\Pago;
use App\Models\Producto;
use App\Models\TipoCambio;
use App\Models\Usuario;
use App\Services\CajaService;
use App\Services\SunatService;
use Greenter\Model\Sale\Invoice;
use Greenter\Xml\Builder\InvoiceBuilder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreaEscenarioPos;
use Tests\Concerns\PreparaDolares;
use Tests\TestCase;

/**
 * Vender en dólares (opción por empresa): el comprobante, la cotización y la deuda van en dólares;
 * la caja y los reportes, siempre en soles con el tipo de cambio.
 */
class MonedaDolaresTest extends TestCase
{
    use CreaEscenarioPos;
    use PreparaDolares;

    private const TC = 3.75;

    private Producto $producto;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->crearEscenarioBase();
        $this->prepararFacturacion();
        $this->activarDolares();
        $this->apiTipoCambio(self::TC);

        // precio de lista en soles: S/ 375 = US$ 100 al tipo de cambio de la prueba
        $this->producto = $this->crearProducto(precio: 375.00);
        $this->darStock($this->producto, 50, 150.00);
        $this->abrirCaja(100);
    }

    /** Venta en dólares: cada línea lleva su precio en dólares y se paga con un medio en dólares. */
    private function venderUsd(array $extra = [], float $precio = 100.00, float $cantidad = 1, ?Usuario $usuario = null): TestResponse
    {
        $total = round($precio * $cantidad, 2);

        return $this->actingAs($usuario ?? $this->admin)->post('/pos/ventas', [
            'tipo_comprobante_codigo' => '00',
            'moneda' => 'USD',
            'cliente_id' => null,
            'es_credito' => false,
            'items' => [['presentacion_id' => $this->producto->presentaciones->first()->id, 'cantidad' => $cantidad, 'precio_unitario' => $precio]],
            'pagos' => [['medio_pago_codigo' => 'efectivo_usd', 'monto' => $total, 'referencia' => null]],
            ...$extra,
        ]);
    }

    private function ultimoComprobante(string $tipo = '00'): Comprobante
    {
        return Comprobante::where('empresa_id', $this->empresa->id)
            ->where('tipo_comprobante_codigo', $tipo)
            ->orderByDesc('id') // UUID v7: el último creado
            ->firstOrFail();
    }

    private function ventas(): int
    {
        return Comprobante::where('empresa_id', $this->empresa->id)->count();
    }

    public function test_factura_en_dolares_guarda_moneda_y_tipo_de_cambio(): void
    {
        $cliente = $this->clienteConRuc();

        $this->venderUsd([
            'tipo_comprobante_codigo' => '01',
            'cliente_id' => $cliente->id,
            'pagos' => [['medio_pago_codigo' => 'transferencia_usd', 'monto' => 100.00, 'referencia' => 'OP-778899']],
        ])->assertSessionHas('success', fn ($m) => str_contains($m, 'US$ 100.00'))
            ->assertSessionHas('venta', fn ($v) => $v['moneda'] === 'USD' && abs($v['tipo_cambio'] - self::TC) < 0.0001 && abs($v['total'] - 100) < 0.001);

        $factura = $this->ultimoComprobante('01');
        $this->assertSame('USD', $factura->monedaCodigo());
        $this->assertEqualsWithDelta(self::TC, (float) $factura->tipo_cambio, 0.0001);
        $this->assertEqualsWithDelta(100.00, (float) $factura->total, 0.001);
        $this->assertEqualsWithDelta(84.75, (float) $factura->total_gravado, 0.001);
        $this->assertEqualsWithDelta(15.25, (float) $factura->total_igv, 0.001);
        $this->assertEqualsWithDelta(375.00, $factura->totalEnSoles(), 0.001);

        // el pago: a caja en soles, con lo recibido en dólares y el tipo de cambio aparte
        $pago = Pago::where('comprobante_id', $factura->id)->firstOrFail();
        $this->assertSame('transferencia_usd', $pago->medio_pago_codigo);
        $this->assertEqualsWithDelta(375.00, (float) $pago->monto, 0.001);
        $this->assertEqualsWithDelta(100.00, (float) $pago->monto_origen, 0.001);
        $this->assertSame('USD', trim($pago->moneda));
        $this->assertEqualsWithDelta(self::TC, (float) $pago->tipo_cambio, 0.0001);
        $this->assertEqualsWithDelta(100.00, $pago->montoDocumento(), 0.001);

        // el precio cobrado coincide con lista ÷ tipo de cambio: no es un precio modificado
        $this->assertFalse(Auditoria::where('empresa_id', $this->empresa->id)->where('accion', 'venta.precio_modificado')->exists());

        // el XML enviado a SUNAT va en dólares
        $this->assertInstanceOf(Invoice::class, $this->enviador->ultimoInvoice);
        $this->assertSame('USD', $this->enviador->ultimoInvoice->getTipoMoneda());

        // el tipo de cambio oficial quedó guardado y no se vuelve a pedir a la API
        $this->assertEqualsWithDelta(self::TC, (float) TipoCambio::whereDate('fecha', now()->toDateString())->value('venta'), 0.0001);
        $this->venderUsd()->assertSessionHas('success');
        Http::assertSentCount(1);
    }

    public function test_empresa_sin_flag_no_puede_vender_en_dolares(): void
    {
        $this->activarDolares(false);

        $this->venderUsd()->assertSessionHas('error', fn ($m) => str_contains($m, 'no tiene activada la venta en dólares'));

        $this->assertSame(0, $this->ventas());

        // tampoco se le ofrece en el POS, ni se consulta el tipo de cambio
        $this->actingAs($this->admin)->get('/pos')->assertInertia(fn (Assert $p) => $p
            ->where('monedaUsd', false)
            ->where('tipoCambio', null)
            ->where('mediosPagoUsd', [])
            ->etc());
        Http::assertNothingSent();
    }

    public function test_venta_en_dolares_exige_precio_en_cada_linea(): void
    {
        $otro = $this->crearProducto(precio: 50.00);
        $this->darStock($otro, 10, 20.00);

        // una línea sin precio se vendería a su precio en soles como si fueran dólares
        $this->venderUsd([
            'items' => [
                ['presentacion_id' => $this->producto->presentaciones->first()->id, 'cantidad' => 1, 'precio_unitario' => 100.00],
                ['presentacion_id' => $otro->presentaciones->first()->id, 'cantidad' => 1],
            ],
            'pagos' => [['medio_pago_codigo' => 'efectivo_usd', 'monto' => 150.00, 'referencia' => null]],
        ])->assertSessionHas('error', fn ($m) => str_contains($m, 'precio en dólares') && str_contains($m, $otro->nombre));

        $this->assertSame(0, $this->ventas());
        $this->assertSame(50.0, $this->stockDe($this->producto));
    }

    public function test_venta_en_dolares_rechaza_medios_en_soles(): void
    {
        $this->venderUsd(['pagos' => [['medio_pago_codigo' => 'efectivo', 'monto' => 100.00, 'referencia' => null]]])
            ->assertSessionHasErrors('pagos.0.medio_pago_codigo');

        // y al revés: una venta en soles no acepta un medio en dólares
        $this->actingAs($this->admin)->post('/pos/ventas', [
            'tipo_comprobante_codigo' => '00',
            'cliente_id' => null,
            'es_credito' => false,
            'items' => [['presentacion_id' => $this->producto->presentaciones->first()->id, 'cantidad' => 1]],
            'pagos' => [['medio_pago_codigo' => 'efectivo_usd', 'monto' => 375.00, 'referencia' => null]],
        ])->assertSessionHasErrors('pagos.0.medio_pago_codigo');

        // el abono de una venta fiada en dólares también va con medio en dólares
        $cliente = $this->crearCliente(limiteCredito: 5000);
        $this->venderUsd([
            'cliente_id' => $cliente->id, 'es_credito' => true, 'pagos' => [],
            'abono' => ['medio_pago_codigo' => 'yape', 'monto' => 20.00, 'referencia' => '123'],
        ])->assertSessionHasErrors('abono.medio_pago_codigo');

        $this->assertSame(0, $this->ventas());
    }

    public function test_el_pago_en_dolares_entra_a_caja_en_soles_y_no_altera_el_efectivo(): void
    {
        $this->venderUsd()->assertSessionHas('success');

        $apertura = AperturaCaja::where('usuario_id', $this->admin->id)->whereNull('cerrada_en')->firstOrFail();
        $caja = app(CajaService::class);

        // el efectivo esperado en soles sigue siendo el monto inicial
        $resumen = $caja->resumen($apertura);
        $this->assertEqualsWithDelta(100.00, $resumen['esperado'], 0.001);
        $this->assertEqualsWithDelta(0.00, $resumen['ventas_efectivo'], 0.001);

        $medios = collect($caja->resumenPorMedio($apertura))->keyBy('codigo');
        $this->assertEqualsWithDelta(100.00, $medios['efectivo']['esperado'], 0.001);
        $this->assertSame('PEN', $medios['efectivo']['moneda']);
        $this->assertNull($medios['efectivo']['origen']);

        // los dólares van en su propia fila: equivalente en soles y lo recibido en dólares
        $this->assertSame('USD', $medios['efectivo_usd']['moneda']);
        $this->assertEqualsWithDelta(375.00, $medios['efectivo_usd']['ventas'], 0.001);
        $this->assertEqualsWithDelta(375.00, $medios['efectivo_usd']['esperado'], 0.001);
        $this->assertEqualsWithDelta(100.00, $medios['efectivo_usd']['origen'], 0.001);

        // la pantalla de caja recibe esa fila y la lista de movimientos trae lo recibido en dólares
        $this->actingAs($this->admin)->get('/caja')->assertInertia(fn (Assert $p) => $p
            ->where('apertura.medios', fn ($filas) => collect($filas)->firstWhere('codigo', 'efectivo_usd')['origen'] == 100
                && collect($filas)->firstWhere('codigo', 'efectivo')['esperado'] == 100)
            ->etc());

        $this->actingAs($this->admin)->get('/caja/movimientos')->assertInertia(fn (Assert $p) => $p
            ->where('entradas.0.monto', fn ($v) => abs($v - 375.00) < 0.001)
            ->where('entradas.0.monto_origen', fn ($v) => abs($v - 100.00) < 0.001)
            ->where('entradas.0.moneda', 'USD')
            ->where('resumen.entro', fn ($v) => abs($v - 375.00) < 0.001)
            ->etc());
    }

    public function test_cobro_en_dolares_reduce_el_saldo_en_dolares(): void
    {
        // el límite de crédito es en soles: US$ 100 = S/ 375 no entra en una línea de S/ 300
        $ajustado = $this->crearCliente(limiteCredito: 300);
        $this->venderUsd(['cliente_id' => $ajustado->id, 'es_credito' => true, 'pagos' => []])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'excede el crédito'));

        $cliente = $this->crearCliente(limiteCredito: 1000);
        $this->venderUsd(['cliente_id' => $cliente->id, 'es_credito' => true, 'pagos' => []])->assertSessionHas('success');

        $cuenta = CuentaPorCobrar::where('cliente_id', $cliente->id)->firstOrFail();
        $this->assertSame('USD', $cuenta->monedaCodigo());
        $this->assertEqualsWithDelta(100.00, (float) $cuenta->monto_total, 0.001);
        $this->assertEqualsWithDelta(self::TC, (float) $cuenta->tipo_cambio, 0.0001);

        // la deuda se muestra en dólares y cuenta en soles para el total y la línea de crédito
        $this->actingAs($this->admin)->get('/cuentas-por-cobrar')->assertInertia(fn (Assert $p) => $p
            ->where('resumen.por_cobrar', fn ($v) => abs($v - 375.00) < 0.001)
            ->where('resumen.por_cobrar_usd', fn ($v) => abs($v - 100.00) < 0.001)
            ->where('cuentas.data.0.moneda', 'USD')
            ->where('tipoCambio', fn ($v) => abs($v - self::TC) < 0.0001)
            ->has('mediosPagoUsd', 3)
            ->etc());
        $deuda = $this->actingAs($this->admin)->getJson('/pos/clientes?id='.$cliente->id)->json('0.deuda');
        $this->assertEqualsWithDelta(375.00, (float) $deuda, 0.001);

        // una deuda en dólares no se cobra con un medio en soles
        $this->actingAs($this->admin)->post("/cuentas-por-cobrar/{$cuenta->id}/cobrar", ['monto' => 40, 'medio_pago_codigo' => 'efectivo'])
            ->assertSessionHasErrors('medio_pago_codigo');

        // el día del cobro el dólar está a otro precio: a caja entra el equivalente de ese día
        TipoCambio::query()->update(['venta' => 3.80]);

        $this->actingAs($this->admin)->post("/cuentas-por-cobrar/{$cuenta->id}/cobrar", ['monto' => 40, 'medio_pago_codigo' => 'efectivo_usd'])
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'US$ 60.00'));

        $cuenta->refresh();
        $this->assertEqualsWithDelta(40.00, (float) $cuenta->monto_pagado, 0.001);
        $this->assertSame('parcial', $cuenta->estado);

        $cobro = Cobro::where('cuenta_id', $cuenta->id)->firstOrFail();
        $this->assertEqualsWithDelta(152.00, (float) $cobro->monto, 0.001);
        $this->assertEqualsWithDelta(40.00, (float) $cobro->monto_origen, 0.001);
        $this->assertEqualsWithDelta(3.80, (float) $cobro->tipo_cambio, 0.0001);
        $this->assertSame('USD', trim($cobro->moneda));

        // no se puede cobrar más que el saldo en dólares, y al completarlo la cuenta queda pagada
        $this->actingAs($this->admin)->post("/cuentas-por-cobrar/{$cuenta->id}/cobrar", ['monto' => 60.01, 'medio_pago_codigo' => 'efectivo_usd'])
            ->assertSessionHasErrors('monto');
        $this->actingAs($this->admin)->post("/cuentas-por-cobrar/{$cuenta->id}/cobrar", ['monto' => 60, 'medio_pago_codigo' => 'efectivo_usd'])
            ->assertSessionHas('success');
        $this->assertSame('pagado', $cuenta->fresh()->estado);
    }

    public function test_cobro_mixto_de_una_deuda_en_dolares(): void
    {
        $cliente = $this->crearCliente(limiteCredito: 1000);
        $this->venderUsd(['cliente_id' => $cliente->id, 'es_credito' => true, 'pagos' => []])->assertSessionHas('success');
        $cuenta = CuentaPorCobrar::where('cliente_id', $cliente->id)->firstOrFail();

        // no se mezcla un medio en soles en una deuda en dólares
        $this->actingAs($this->admin)->post("/cuentas-por-cobrar/{$cuenta->id}/cobrar", [
            'pagos' => [['medio_pago_codigo' => 'efectivo_usd', 'monto' => 20], ['medio_pago_codigo' => 'yape', 'monto' => 20]],
        ])->assertSessionHasErrors();
        $this->assertSame(0, Cobro::where('cuenta_id', $cuenta->id)->count());

        // US$ 25.50 en efectivo + US$ 14.50 por transferencia, todo al tipo de cambio del día
        $this->actingAs($this->admin)->post("/cuentas-por-cobrar/{$cuenta->id}/cobrar", [
            'pagos' => [
                ['medio_pago_codigo' => 'efectivo_usd', 'monto' => 25.50],
                ['medio_pago_codigo' => 'transferencia_usd', 'monto' => 14.50, 'referencia' => 'TR-1'],
            ],
        ])->assertSessionHas('success', fn ($m) => str_contains($m, 'US$ 60.00'));

        $cuenta->refresh();
        $this->assertEqualsWithDelta(40.00, (float) $cuenta->monto_pagado, 0.001);
        $cobros = Cobro::where('cuenta_id', $cuenta->id)->get()->keyBy('medio_pago_codigo');
        $this->assertCount(2, $cobros);
        $this->assertEqualsWithDelta(25.50, (float) $cobros['efectivo_usd']->monto_origen, 0.001);
        $this->assertEqualsWithDelta(round(25.50 * self::TC, 2), (float) $cobros['efectivo_usd']->monto, 0.001);
        $this->assertEqualsWithDelta(14.50, (float) $cobros['transferencia_usd']->monto_origen, 0.001);
        $this->assertEqualsWithDelta(round(14.50 * self::TC, 2), (float) $cobros['transferencia_usd']->monto, 0.001);
        $this->assertEqualsWithDelta(self::TC, (float) $cobros['transferencia_usd']->tipo_cambio, 0.0001);
    }

    public function test_xml_en_dolares_lleva_cuota_y_leyenda_en_usd(): void
    {
        $cliente = $this->clienteConRuc(limiteCredito: 5000);

        // factura al crédito con US$ 30 a cuenta: la cuota es el saldo en dólares
        $this->venderUsd([
            'tipo_comprobante_codigo' => '01',
            'cliente_id' => $cliente->id,
            'es_credito' => true,
            'pagos' => [],
            'abono' => ['medio_pago_codigo' => 'efectivo_usd', 'monto' => 30.00, 'referencia' => null],
        ], precio: 118.00)->assertSessionHas('success', fn ($m) => str_contains($m, 'a cuenta US$ 30.00') && str_contains($m, 'saldo US$ 88.00'));

        $factura = $this->ultimoComprobante('01');
        $abono = Cobro::where('cuenta_id', $factura->cuentaPorCobrar->id)->firstOrFail();
        $this->assertEqualsWithDelta(112.50, (float) $abono->monto, 0.001); // 30 × 3.75, en soles
        $this->assertEqualsWithDelta(30.00, (float) $abono->monto_origen, 0.001);

        $invoice = app(SunatService::class)->construirInvoice($factura->fresh());
        $this->assertSame('USD', $invoice->getTipoMoneda());
        $this->assertSame('USD', $invoice->getCuotas()[0]->getMoneda());
        $this->assertEqualsWithDelta(88.00, $invoice->getCuotas()[0]->getMonto(), 0.001);
        $this->assertSame('SON CIENTO DIECIOCHO CON 00/100 DÓLARES AMERICANOS', $invoice->getLegends()[0]->getValue());

        $xml = (new InvoiceBuilder)->build($invoice);
        $this->assertStringContainsString('>USD</cbc:DocumentCurrencyCode>', $xml);
        $this->assertStringContainsString('<cbc:Amount currencyID="USD">88.00</cbc:Amount>', $xml);
        $this->assertStringContainsString('DÓLARES AMERICANOS', $xml);
        $this->assertStringNotContainsString('currencyID="PEN"', $xml);
    }

    public function test_nota_de_credito_hereda_moneda(): void
    {
        $this->venderUsd(['tipo_comprobante_codigo' => '03'])->assertSessionHas('success');
        $boleta = $this->ultimoComprobante('03');

        // la devolución de un comprobante en dólares no sale por un medio en soles
        $this->actingAs($this->admin)->post("/comprobantes/{$boleta->id}/nota-credito", ['motivo' => '06', 'medio_pago_codigo' => 'efectivo'])
            ->assertSessionHasErrors('medio_pago_codigo');

        // otro día el dólar cambió: la nota igual revierte la venta con el tipo de cambio original
        TipoCambio::query()->update(['venta' => 3.90]);

        $this->actingAs($this->admin)->post("/comprobantes/{$boleta->id}/nota-credito", ['motivo' => '06'])
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'US$ 100.00'));

        $nota = Comprobante::where('comprobante_ref_id', $boleta->id)->firstOrFail();
        $this->assertSame('USD', $nota->monedaCodigo());
        $this->assertEqualsWithDelta(self::TC, (float) $nota->tipo_cambio, 0.0001);
        $this->assertEqualsWithDelta(100.00, (float) $nota->total, 0.001);

        // el dinero sale por el medio en dólares de la venta: en soles para la caja, con lo devuelto en dólares
        $egreso = MovimientoCaja::where('empresa_id', $this->empresa->id)->where('tipo', 'egreso')->firstOrFail();
        $this->assertSame('efectivo_usd', $egreso->medio_pago_codigo);
        $this->assertEqualsWithDelta(375.00, (float) $egreso->monto, 0.001);
        $this->assertEqualsWithDelta(100.00, (float) $egreso->monto_origen, 0.001);
        $this->assertSame('USD', trim($egreso->moneda));

        // la caja en dólares queda en cero y el efectivo en soles no se tocó
        $apertura = AperturaCaja::where('usuario_id', $this->admin->id)->whereNull('cerrada_en')->firstOrFail();
        $medios = collect(app(CajaService::class)->resumenPorMedio($apertura))->keyBy('codigo');
        $this->assertEqualsWithDelta(0.00, $medios['efectivo_usd']['origen'], 0.001);
        $this->assertEqualsWithDelta(0.00, $medios['efectivo_usd']['esperado'], 0.001);
        $this->assertEqualsWithDelta(100.00, $medios['efectivo']['esperado'], 0.001);

        // y la nota va a SUNAT en dólares
        $this->assertSame('USD', $this->enviador->ultimoInvoice->getTipoMoneda());
        $this->assertStringContainsString('DÓLARES AMERICANOS', $this->enviador->ultimoInvoice->getLegends()[0]->getValue());

        // la venta neta del día queda en cero también en soles
        $this->actingAs($this->admin)->get('/dashboard')->assertInertia(fn (Assert $p) => $p
            ->where('hoy.total', fn ($v) => abs($v) < 0.001)->etc());
    }

    public function test_dashboard_y_reportes_convierten_a_soles(): void
    {
        // una venta en dólares (US$ 100 = S/ 375, costo S/ 150) y una en soles (S/ 375)
        $this->venderUsd()->assertSessionHas('success');
        $this->venderContado($this->producto->presentaciones->first(), 1)->assertSessionHas('success');

        $this->actingAs($this->admin)->get('/dashboard')->assertInertia(fn (Assert $p) => $p
            ->where('hoy.tickets', 2)
            ->where('hoy.total', fn ($v) => abs($v - 750.00) < 0.001)
            ->where('hoy.margen', fn ($v) => abs($v - 450.00) < 0.001)
            ->where('topProductos.0.total', fn ($v) => abs($v - 750.00) < 0.001)
            ->etc());

        $this->actingAs($this->admin)->get('/reportes?tipo=ventas')->assertInertia(fn (Assert $p) => $p
            ->where('datos.resumen.1.valor', 'S/ 750.00')
            ->where('datos.filas', fn ($filas) => collect($filas)->every(fn ($f) => $f[6] === '375.00'))
            ->etc());

        $this->actingAs($this->admin)->get('/reportes?tipo=margen')->assertInertia(fn (Assert $p) => $p
            ->where('datos.resumen.0.valor', 'S/ 750.00')
            ->where('datos.resumen.1.valor', 'S/ 300.00')
            ->where('datos.resumen.2.valor', 'S/ 450.00')
            ->etc());

        // el ojito muestra la venta en su moneda
        $enDolares = Comprobante::where('empresa_id', $this->empresa->id)->where('moneda', 'USD')->firstOrFail();
        $this->actingAs($this->admin)->getJson("/reportes/venta/{$enDolares->id}")
            ->assertJsonPath('moneda', 'USD')
            ->assertJsonPath('total', 100);
    }

    public function test_sin_tipo_de_cambio_oficial_se_exige_el_manual(): void
    {
        $this->apiTipoCambio(null);

        // el POS avisa que no hay tipo de cambio: la pantalla lo pedirá a mano
        $this->actingAs($this->admin)->get('/pos')->assertInertia(fn (Assert $p) => $p
            ->where('monedaUsd', true)
            ->where('tipoCambio', null)
            ->has('mediosPagoUsd', 3)
            ->etc());

        $this->venderUsd()->assertSessionHas('error', fn ($m) => str_contains($m, 'tipo de cambio'));
        $this->venderUsd(['tipo_cambio_manual' => 350])->assertSessionHasErrors('tipo_cambio_manual');
        $this->assertSame(0, $this->ventas());

        $this->venderUsd(['tipo_cambio_manual' => 3.9])->assertSessionHas('success');

        $venta = $this->ultimoComprobante();
        $this->assertEqualsWithDelta(3.9, (float) $venta->tipo_cambio, 0.0001);
        $this->assertEqualsWithDelta(390.00, (float) Pago::where('comprobante_id', $venta->id)->value('monto'), 0.001);

        // el valor manual queda en el comprobante y en auditoría, nunca en la tabla que comparten todas las empresas
        $this->assertSame(0, TipoCambio::count());
        $this->assertTrue(Auditoria::where('empresa_id', $this->empresa->id)->where('accion', 'venta.tipo_cambio_manual')->where('entidad_id', $venta->id)->exists());
    }

    public function test_con_tipo_de_cambio_oficial_el_manual_se_ignora(): void
    {
        $this->venderUsd(['tipo_cambio_manual' => 4.2])->assertSessionHas('success');

        $this->assertEqualsWithDelta(self::TC, (float) $this->ultimoComprobante()->tipo_cambio, 0.0001);
        $this->assertFalse(Auditoria::where('empresa_id', $this->empresa->id)->where('accion', 'venta.tipo_cambio_manual')->exists());
    }

    public function test_cotizacion_en_dolares_se_carga_en_el_pos(): void
    {
        $presentacion = $this->producto->presentaciones->first();
        $cotizar = fn (array $item) => $this->actingAs($this->admin)->post('/cotizaciones', [
            'cliente_id' => null,
            'moneda' => 'USD',
            'fecha_emision' => now()->toDateString(),
            'valida_hasta' => now()->addDays(7)->toDateString(),
            'es_credito' => false,
            'items' => [['presentacion_id' => $presentacion->id, 'cantidad' => 2, ...$item]],
        ]);

        // en dólares el precio se escribe: sin él no se guarda
        $cotizar([])->assertSessionHas('error', fn ($m) => str_contains($m, 'precio en dólares'));

        $cotizar(['precio_unitario' => 95.00])->assertSessionHas('success', fn ($m) => str_contains($m, 'US$ 190.00'));

        $cotizacion = Cotizacion::where('empresa_id', $this->empresa->id)->firstOrFail();
        $this->assertSame('USD', $cotizacion->monedaCodigo());
        $this->assertEqualsWithDelta(self::TC, (float) $cotizacion->tipo_cambio, 0.0001);
        $this->assertEqualsWithDelta(190.00, (float) $cotizacion->total, 0.001);

        $this->actingAs($this->admin)->get('/cotizaciones')->assertInertia(fn (Assert $p) => $p
            ->where('cotizaciones.data.0.moneda', 'USD')->etc());
        $this->actingAs($this->admin)->get('/cotizaciones/crear')->assertInertia(fn (Assert $p) => $p
            ->where('monedaUsd', true)->where('tipoCambio', fn ($v) => abs($v - self::TC) < 0.0001)->etc());

        // el POS la carga con su moneda; el tipo de cambio de la venta es el de hoy
        $this->actingAs($this->admin)->get('/pos?cotizacion='.$cotizacion->id)->assertInertia(fn (Assert $p) => $p
            ->where('cotizacion.moneda', 'USD')
            ->where('cotizacion.items.0.precio_unitario', fn ($v) => abs($v - 95.00) < 0.001)
            ->where('monedaUsd', true)
            ->where('tipoCambio', fn ($v) => abs($v - self::TC) < 0.0001)
            ->where('mediosPagoUsd', fn ($m) => collect($m)->pluck('codigo')->sort()->values()->all() === ['deposito_usd', 'efectivo_usd', 'transferencia_usd'])
            ->where('mediosPago', fn ($m) => collect($m)->pluck('codigo')->intersect(['deposito_usd', 'efectivo_usd', 'transferencia_usd'])->isEmpty())
            ->etc());

        $this->venderUsd(['cotizacion_id' => $cotizacion->id], precio: 95.00, cantidad: 2)->assertSessionHas('success');
        $this->assertSame('convertida', $cotizacion->fresh()->estado);
        $this->assertSame('USD', $this->ultimoComprobante()->monedaCodigo());
    }

    public function test_vendedor_sin_precio_manual_no_vende_en_dolares(): void
    {
        $vendedor = $this->crearUsuario('vendedor', 'vendedor'.random_int(1000, 999999).'@test.local');
        $this->assertFalse($vendedor->can('pos.precio_manual'));

        // el vendedor trabaja en su propia caja
        AperturaCaja::where('usuario_id', $this->admin->id)->update(['cerrada_en' => now()]);
        AperturaCaja::create(['empresa_id' => $this->empresa->id, 'caja_id' => $this->caja->id, 'usuario_id' => $vendedor->id, 'monto_inicial' => 0]);

        // en dólares todos los precios son manuales: sin el permiso no puede
        $this->venderUsd(usuario: $vendedor)->assertSessionHas('error', fn ($m) => str_contains($m, 'Tu rol no puede fijar precios'));
        $this->assertSame(0, $this->ventas());

        // tampoco cotizar en dólares
        $presentacion = $this->producto->presentaciones->first();
        $cotizar = fn (Usuario $usuario, string $moneda, float $precio) => $this->actingAs($usuario)->post('/cotizaciones', [
            'cliente_id' => null, 'moneda' => $moneda,
            'fecha_emision' => now()->toDateString(), 'valida_hasta' => now()->addDays(7)->toDateString(), 'es_credito' => false,
            'items' => [['presentacion_id' => $presentacion->id, 'cantidad' => 1, 'precio_unitario' => $precio]],
        ]);
        $ultima = fn () => Cotizacion::where('empresa_id', $this->empresa->id)->orderByDesc('numero')->firstOrFail();

        $cotizar($vendedor, 'USD', 90.00)->assertSessionHas('error', fn ($m) => str_contains($m, 'Tu rol no puede fijar precios'));

        // una cotización vigente EN SOLES no autoriza ese mismo número como precio en dólares: la venta en otra
        // moneda se rechaza y la cotización sigue pendiente
        $cotizar($this->admin, 'PEN', 90.00)->assertSessionHas('success');
        $this->venderUsd(['cotizacion_id' => $ultima()->id], precio: 90.00, usuario: $vendedor)
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'está en soles'));
        $this->assertSame(0, $this->ventas());
        $this->assertSame('pendiente', $ultima()->estado);

        // con una cotización vigente en dólares sí: sus precios se respetan
        $cotizar($this->admin, 'USD', 90.00)->assertSessionHas('success');
        $this->venderUsd(['cotizacion_id' => $ultima()->id], precio: 90.00, usuario: $vendedor)->assertSessionHas('success');

        $venta = $this->ultimoComprobante();
        $this->assertSame('USD', $venta->monedaCodigo());
        $this->assertEqualsWithDelta(90.00, (float) $venta->total, 0.001);

        // y una cotización vigente en dólares no autoriza ese número como precio en soles (US$ 80 no son S/ 80)
        $cotizar($this->admin, 'USD', 80.00)->assertSessionHas('success');
        $this->actingAs($vendedor)->post('/pos/ventas', [
            'tipo_comprobante_codigo' => '00', 'cliente_id' => null, 'es_credito' => false, 'cotizacion_id' => $ultima()->id,
            'items' => [['presentacion_id' => $presentacion->id, 'cantidad' => 1, 'precio_unitario' => 80.00]],
            'pagos' => [['medio_pago_codigo' => 'efectivo', 'monto' => 80.00, 'referencia' => null]],
        ])->assertSessionHas('error', fn ($m) => str_contains($m, 'está en dólares americanos'));
        $this->assertSame(1, $this->ventas());
        $this->assertSame('pendiente', $ultima()->estado);
    }

    public function test_en_dolares_no_se_canjean_puntos_ni_se_entregan_pedidos_y_la_boleta_mide_los_700_soles(): void
    {
        $cliente = $this->crearCliente();

        $this->venderUsd(['cliente_id' => $cliente->id, 'puntos_canjeados' => 10])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'puntos'));
        $this->venderUsd(['pedido_id' => '0195f0a0-0000-7000-8000-000000000001'])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'pedido'));

        // US$ 200 = S/ 750: la boleta ya debe identificar al cliente aunque "200" sea menos que 700
        $this->venderUsd(['tipo_comprobante_codigo' => '03'], precio: 200.00)
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'identificar al cliente'));
        $this->assertSame(0, $this->ventas());

        // US$ 186 = S/ 697.50: todavía no
        $this->venderUsd(['tipo_comprobante_codigo' => '03'], precio: 186.00)->assertSessionHas('success');
    }
}
