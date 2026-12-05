<?php

namespace Tests\Feature;

use App\Models\AperturaCaja;
use App\Models\CierreCajaMedio;
use App\Models\Cobro;
use App\Models\Comprobante;
use App\Models\CuentaPorCobrar;
use App\Models\MedioPago;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\TipoCambio;
use App\Services\CajaService;
use App\Services\SunatService;
use App\Support\NumeroALetras;
use Greenter\Model\Sale\Legend;
use Greenter\Xml\Builder\InvoiceBuilder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreaEscenarioPos;
use Tests\Concerns\PreparaDolares;
use Tests\TestCase;

/**
 * La venta en dólares es opcional: una empresa que no la activó (todas las que ya estaban) debe seguir
 * exactamente igual. Estos tests fijan ese comportamiento en soles.
 */
class RegresionSolesTest extends TestCase
{
    use CreaEscenarioPos;
    use PreparaDolares;

    private const MEDIOS_USD = ['deposito_usd', 'efectivo_usd', 'transferencia_usd'];

    private Producto $producto;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->crearEscenarioBase();
        $this->prepararFacturacion();

        // ninguna pantalla ni venta en soles debe consultar el tipo de cambio
        TipoCambio::query()->delete();
        Http::preventStrayRequests();
        Http::fake();

        $this->producto = $this->crearProducto(precio: 10.00);
        $this->darStock($this->producto, 50, 4.00);
        $this->abrirCaja(100);
    }

    private function vender(array $extra = [], float $cantidad = 2): void
    {
        $this->actingAs($this->admin)->post('/pos/ventas', [
            'tipo_comprobante_codigo' => '00',
            'cliente_id' => null,
            'es_credito' => false,
            'items' => [['presentacion_id' => $this->producto->presentaciones->first()->id, 'cantidad' => $cantidad]],
            'pagos' => [['medio_pago_codigo' => 'efectivo', 'monto' => round($cantidad * 10, 2), 'referencia' => null]],
            ...$extra,
        ])->assertSessionHasNoErrors()->assertSessionHas('success');
    }

    private function ultimo(string $tipo = '00'): Comprobante
    {
        return Comprobante::where('empresa_id', $this->empresa->id)->where('tipo_comprobante_codigo', $tipo)->orderByDesc('id')->firstOrFail();
    }

    public function test_venta_en_soles_guarda_pen_tc_1_y_columnas_nuevas_vacias(): void
    {
        $this->assertFalse((bool) $this->empresa->fresh()->moneda_usd_activo);

        // al contado, sin enviar "moneda" (como el POS de hoy)
        $this->vender();
        $contado = $this->ultimo();
        $this->assertSame('PEN', trim($contado->moneda));
        $this->assertEqualsWithDelta(1.0, (float) $contado->tipo_cambio, 0.00001);
        $this->assertEqualsWithDelta(20.00, (float) $contado->total, 0.001);
        $this->assertEqualsWithDelta(20.00, $contado->totalEnSoles(), 0.001);

        $pago = DB::table('pagos')->where('comprobante_id', $contado->id)->first();
        $this->assertEqualsWithDelta(20.00, (float) $pago->monto, 0.001);
        $this->assertSame('PEN', trim($pago->moneda));
        $this->assertNull($pago->monto_origen);
        $this->assertEqualsWithDelta(1.0, (float) $pago->tipo_cambio, 0.00001);
        $this->assertEqualsWithDelta(20.00, Pago::find($pago->id)->montoDocumento(), 0.001);

        // al crédito con abono, enviando "moneda" = PEN
        $cliente = $this->crearCliente(limiteCredito: 100);
        $this->vender([
            'moneda' => 'PEN', 'cliente_id' => $cliente->id, 'es_credito' => true, 'pagos' => [],
            'abono' => ['medio_pago_codigo' => 'efectivo', 'monto' => 5.00, 'referencia' => null],
        ]);

        $cuenta = DB::table('cuentas_por_cobrar')->where('cliente_id', $cliente->id)->first();
        $this->assertSame('PEN', trim($cuenta->moneda));
        $this->assertEqualsWithDelta(1.0, (float) $cuenta->tipo_cambio, 0.00001);
        $this->assertEqualsWithDelta(20.00, (float) $cuenta->monto_total, 0.001);
        $this->assertEqualsWithDelta(5.00, (float) $cuenta->monto_pagado, 0.001);

        $this->actingAs($this->admin)->post("/cuentas-por-cobrar/{$cuenta->id}/cobrar", ['monto' => 6, 'medio_pago_codigo' => 'yape', 'referencia' => '123'])
            ->assertSessionHas('success', 'Cobro registrado. Saldo restante: S/ 9.00.');

        foreach (DB::table('cobros')->where('cuenta_id', $cuenta->id)->get() as $cobro) {
            $this->assertSame('PEN', trim($cobro->moneda));
            $this->assertNull($cobro->monto_origen);
            $this->assertEqualsWithDelta(1.0, (float) $cobro->tipo_cambio, 0.00001);
        }
        $this->assertEqualsWithDelta(11.00, (float) Cobro::where('cuenta_id', $cuenta->id)->sum('monto'), 0.001);
        $this->assertEqualsWithDelta(11.00, (float) CuentaPorCobrar::find($cuenta->id)->monto_pagado, 0.001);

        // un ingreso manual tampoco lleva importe de origen
        $this->actingAs($this->admin)->post('/caja/movimientos', ['tipo' => 'ingreso', 'concepto' => 'Sencillo', 'monto' => 50])->assertSessionHas('success');
        $movimiento = DB::table('movimientos_caja')->where('empresa_id', $this->empresa->id)->first();
        $this->assertSame('PEN', trim($movimiento->moneda));
        $this->assertNull($movimiento->monto_origen);

        // el POS no ofrece nada de dólares, y nada de esto consultó el tipo de cambio
        $this->actingAs($this->admin)->get('/pos')->assertInertia(fn (Assert $p) => $p
            ->where('monedaUsd', false)->where('tipoCambio', null)->where('mediosPagoUsd', [])->etc());
        $this->actingAs($this->admin)->get('/cotizaciones/crear')->assertInertia(fn (Assert $p) => $p
            ->where('monedaUsd', false)->where('tipoCambio', null)->etc());
        $this->actingAs($this->admin)->get('/cuentas-por-cobrar')->assertInertia(fn (Assert $p) => $p
            ->where('monedaUsd', false)->where('tipoCambio', null)->where('mediosPagoUsd', [])
            ->where('resumen.por_cobrar', fn ($v) => abs($v - 9.00) < 0.001)
            ->where('resumen.por_cobrar_usd', fn ($v) => abs($v) < 0.001)
            ->etc());
        Http::assertNothingSent();
        $this->assertSame(0, TipoCambio::count());
    }

    public function test_xml_de_boleta_y_factura_en_soles_es_identico(): void
    {
        $sunat = app(SunatService::class);

        // boleta al contado
        $this->vender(['tipo_comprobante_codigo' => '03']);
        $boleta = $sunat->construirInvoice($this->ultimo('03')->fresh());
        $this->assertSame('0101', $boleta->getTipoOperacion());
        $this->assertSame('PEN', $boleta->getTipoMoneda());
        $this->assertSame('SON VEINTE CON 00/100 SOLES', $boleta->getLegends()[0]->getValue());

        $xmlBoleta = (new InvoiceBuilder)->build($boleta);
        $this->assertStringContainsString('<cbc:InvoiceTypeCode listID="0101"', $xmlBoleta);
        $this->assertStringContainsString('>PEN</cbc:DocumentCurrencyCode>', $xmlBoleta);
        $this->assertStringContainsString('SON VEINTE CON 00/100 SOLES', $xmlBoleta);
        $this->assertStringNotContainsString('USD', $xmlBoleta);
        $this->assertStringNotContainsString('DÓLARES', $xmlBoleta);

        // factura al crédito con abono: la cuota es el saldo, en soles
        $cliente = $this->clienteConRuc(limiteCredito: 500);
        $this->vender([
            'tipo_comprobante_codigo' => '01', 'cliente_id' => $cliente->id, 'es_credito' => true, 'pagos' => [],
            'abono' => ['medio_pago_codigo' => 'efectivo', 'monto' => 5.00, 'referencia' => null],
        ]);
        $factura = $sunat->construirInvoice($this->ultimo('01')->fresh());
        $this->assertSame('PEN', $factura->getTipoMoneda());
        $this->assertSame('PEN', $factura->getCuotas()[0]->getMoneda());
        $this->assertEqualsWithDelta(15.00, $factura->getCuotas()[0]->getMonto(), 0.001);

        $xmlFactura = (new InvoiceBuilder)->build($factura);
        $this->assertStringContainsString('<cbc:InvoiceTypeCode listID="0101"', $xmlFactura);
        $this->assertStringContainsString('<cbc:Amount currencyID="PEN">15.00</cbc:Amount>', $xmlFactura);
        $this->assertStringNotContainsString('USD', $xmlFactura);

        // idéntico al XML de antes del cambio, cuando la moneda, la cuota y la leyenda eran fijas en soles
        foreach ([[$boleta, $xmlBoleta], [$factura, $xmlFactura]] as [$documento, $xml]) {
            $comoAntes = clone $documento;
            $comoAntes->setTipoMoneda('PEN')
                ->setLegends([(new Legend)->setCode('1000')->setValue('SON '.NumeroALetras::enSoles((float) $documento->getMtoImpVenta()))]);
            if ($documento->getCuotas()) {
                $comoAntes->setCuotas(array_map(fn ($cuota) => (clone $cuota)->setMoneda('PEN'), $documento->getCuotas()));
            }

            $this->assertSame((new InvoiceBuilder)->build($comoAntes), $xml);
        }
    }

    public function test_medios_de_pago_en_dolares_no_aparecen_ni_se_aceptan_sin_flag(): void
    {
        $sinDolares = fn ($medios) => collect($medios)->pluck('codigo')->intersect(self::MEDIOS_USD)->isEmpty() && collect($medios)->isNotEmpty();
        $presentacion = $this->producto->presentaciones->first();

        // --- POS ---
        $this->actingAs($this->admin)->get('/pos')->assertInertia(fn (Assert $p) => $p
            ->where('mediosPago', $sinDolares)->where('mediosPagoUsd', [])->etc());

        $this->actingAs($this->admin)->post('/pos/ventas', [
            'tipo_comprobante_codigo' => '00', 'cliente_id' => null, 'es_credito' => false,
            'items' => [['presentacion_id' => $presentacion->id, 'cantidad' => 1]],
            'pagos' => [['medio_pago_codigo' => 'efectivo_usd', 'monto' => 10.00, 'referencia' => null]],
        ])->assertSessionHasErrors('pagos.0.medio_pago_codigo');

        // ni diciendo que la venta es en dólares
        $this->actingAs($this->admin)->post('/pos/ventas', [
            'tipo_comprobante_codigo' => '00', 'moneda' => 'USD', 'cliente_id' => null, 'es_credito' => false,
            'items' => [['presentacion_id' => $presentacion->id, 'cantidad' => 1, 'precio_unitario' => 10.00]],
            'pagos' => [['medio_pago_codigo' => 'efectivo_usd', 'monto' => 10.00, 'referencia' => null]],
        ])->assertSessionHas('error', fn ($m) => str_contains($m, 'no tiene activada la venta en dólares'));
        $this->assertSame(0, Comprobante::where('empresa_id', $this->empresa->id)->count());

        // ni cotizar en dólares
        $this->actingAs($this->admin)->post('/cotizaciones', [
            'cliente_id' => null, 'moneda' => 'USD', 'fecha_emision' => now()->toDateString(), 'valida_hasta' => now()->addDays(7)->toDateString(),
            'es_credito' => false, 'items' => [['presentacion_id' => $presentacion->id, 'cantidad' => 1, 'precio_unitario' => 3.00]],
        ])->assertSessionHas('error', fn ($m) => str_contains($m, 'no tiene activada la venta en dólares'));

        // --- cuentas por cobrar ---
        $cliente = $this->crearCliente(limiteCredito: 100);
        $this->vender(['cliente_id' => $cliente->id, 'es_credito' => true, 'pagos' => []]);
        $cuenta = CuentaPorCobrar::where('cliente_id', $cliente->id)->firstOrFail();

        $this->actingAs($this->admin)->get('/cuentas-por-cobrar')->assertInertia(fn (Assert $p) => $p
            ->where('mediosPago', $sinDolares)->where('mediosPagoUsd', [])->etc());
        $this->actingAs($this->admin)->post("/cuentas-por-cobrar/{$cuenta->id}/cobrar", ['monto' => 5, 'medio_pago_codigo' => 'efectivo_usd'])
            ->assertSessionHasErrors('medio_pago_codigo');
        $this->assertEqualsWithDelta(0.00, (float) $cuenta->fresh()->monto_pagado, 0.001);

        // --- caja: movimientos manuales ---
        $this->actingAs($this->admin)->get('/caja')->assertInertia(fn (Assert $p) => $p->where('mediosPago', $sinDolares)->etc());
        $this->actingAs($this->admin)->post('/caja/movimientos', ['tipo' => 'ingreso', 'concepto' => 'Sencillo', 'monto' => 50, 'medio_pago_codigo' => 'transferencia_usd', 'referencia' => 'X1'])
            ->assertSessionHasErrors('medio_pago_codigo');

        // --- comprobantes (medio de devolución de la nota de crédito) ---
        $this->actingAs($this->admin)->get('/comprobantes')->assertInertia(fn (Assert $p) => $p
            ->where('mediosPago', $sinDolares)->where('mediosPagoUsd', [])->etc());

        // --- compras ---
        $this->actingAs($this->admin)->post('/compras', [
            'proveedor_id' => null, 'tipo_comprobante_codigo' => '00', 'serie_numero' => 'N-1', 'fecha' => now()->toDateString(),
            'es_credito' => false, 'pagar_desde_caja' => true, 'medio_pago_codigo' => 'efectivo_usd',
            'items' => [['presentacion_id' => $presentacion->id, 'cantidad' => 1, 'costo_unitario' => 4.00]],
        ])->assertSessionHasErrors('medio_pago_codigo');

        // --- pedidos: adelanto ---
        $this->actingAs($this->admin)->post('/pedidos', [
            'cliente_id' => $cliente->id, 'fecha_entrega' => now()->addDays(2)->toDateString(), 'hora_entrega' => '09:30',
            'items' => [['presentacion_id' => $presentacion->id, 'cantidad' => 1]],
        ])->assertSessionHas('success');
        $pedido = Pedido::where('empresa_id', $this->empresa->id)->firstOrFail();

        $this->actingAs($this->admin)->post("/pedidos/{$pedido->id}/adelantos", ['monto' => 5, 'medio_pago_codigo' => 'efectivo_usd'])
            ->assertSessionHasErrors('medio_pago_codigo');
        $this->actingAs($this->admin)->post("/pedidos/{$pedido->id}/adelantos", ['monto' => 5, 'medio_pago_codigo' => 'efectivo'])
            ->assertSessionHasNoErrors();

        Http::assertNothingSent();
    }

    public function test_arqueo_y_cierre_en_soles_no_cambian_con_ventas_usd_en_otro_medio(): void
    {
        // venta en soles en efectivo: S/ 20
        $this->vender();

        $apertura = AperturaCaja::where('usuario_id', $this->admin->id)->whereNull('cerrada_en')->firstOrFail();
        $caja = app(CajaService::class);
        $antes = $caja->resumen($apertura);
        $efectivoAntes = collect($caja->resumenPorMedio($apertura))->firstWhere('codigo', 'efectivo');

        $this->assertEqualsWithDelta(120.00, $antes['esperado'], 0.001);
        $this->assertSame(['efectivo'], collect($caja->resumenPorMedio($apertura))->pluck('codigo')->all());

        // la empresa activa los dólares y vende US$ 10 en efectivo US$ (tipo de cambio 3.75)
        $this->activarDolares();
        TipoCambio::create(['fecha' => now()->toDateString(), 'compra' => 3.744, 'venta' => 3.75]);

        $this->actingAs($this->admin)->post('/pos/ventas', [
            'tipo_comprobante_codigo' => '00', 'moneda' => 'USD', 'cliente_id' => null, 'es_credito' => false,
            'items' => [['presentacion_id' => $this->producto->presentaciones->first()->id, 'cantidad' => 1, 'precio_unitario' => 10.00]],
            'pagos' => [['medio_pago_codigo' => 'efectivo_usd', 'monto' => 10.00, 'referencia' => null]],
        ])->assertSessionHas('success');

        // el arqueo en soles es el mismo de antes
        $this->assertSame($antes, $caja->resumen($apertura));
        $medios = collect($caja->resumenPorMedio($apertura))->keyBy('codigo');
        $this->assertEquals($efectivoAntes, $medios['efectivo']);
        $this->assertSame(['efectivo', 'efectivo_usd'], $medios->keys()->all());

        // cierre: el cajero declara su efectivo; lo que venga "declarado" para un medio en dólares se ignora
        $this->actingAs($this->admin)->post('/caja/cerrar', ['monto_cierre' => 120, 'declarados' => ['efectivo_usd' => 999]])
            ->assertSessionHasNoErrors();

        $apertura->refresh();
        $this->assertNotNull($apertura->cerrada_en);
        $this->assertEqualsWithDelta(120.00, (float) $apertura->monto_sistema, 0.001);
        $this->assertEqualsWithDelta(120.00, (float) $apertura->monto_cierre, 0.001);

        $cierres = CierreCajaMedio::where('apertura_id', $apertura->id)->get()->keyBy('medio_pago_codigo');
        $this->assertEqualsWithDelta(120.00, (float) $cierres['efectivo']->esperado, 0.001);
        $this->assertEqualsWithDelta(0.00, (float) $cierres['efectivo']->diferencia, 0.001);
        $this->assertEqualsWithDelta(37.50, (float) $cierres['efectivo_usd']->esperado, 0.001);
        $this->assertNull($cierres['efectivo_usd']->declarado);
        $this->assertEqualsWithDelta(0.00, (float) $cierres['efectivo_usd']->diferencia, 0.001);

        // el historial y el ticket de cierre siguen funcionando con la fila en dólares
        $this->actingAs($this->admin)->get('/caja/historial')->assertOk();
        Http::assertNothingSent();
    }

    public function test_dashboard_y_reportes_dan_los_mismos_totales_con_solo_soles(): void
    {
        // dos ventas de S/ 20 (costo S/ 8 cada una), una de ellas boleta, y una al crédito con S/ 5 a cuenta
        $this->vender();
        $this->vender(['tipo_comprobante_codigo' => '03']);
        $cliente = $this->crearCliente(limiteCredito: 100);
        $this->vender([
            'cliente_id' => $cliente->id, 'es_credito' => true, 'pagos' => [],
            'abono' => ['medio_pago_codigo' => 'efectivo', 'monto' => 5.00, 'referencia' => null],
        ]);

        $this->actingAs($this->admin)->get('/dashboard')->assertInertia(fn (Assert $p) => $p
            ->where('hoy.tickets', 3)
            ->where('hoy.total', fn ($v) => abs($v - 60.00) < 0.001)
            ->where('hoy.margen', fn ($v) => abs($v - 36.00) < 0.001)
            ->where('mes.total', fn ($v) => abs($v - 60.00) < 0.001)
            ->where('topProductos.0.total', fn ($v) => abs($v - 60.00) < 0.001)
            ->where('pendientes.por_cobrar', fn ($v) => abs($v - 15.00) < 0.001)
            ->etc());

        $this->actingAs($this->admin)->get('/reportes?tipo=ventas')->assertInertia(fn (Assert $p) => $p
            ->where('datos.columnas', ['Fecha', 'Comprobante', 'Tipo', 'Cliente', 'Condición', 'Vendedor', 'Total'])
            ->where('datos.resumen.0.valor', '3')
            ->where('datos.resumen.1.valor', 'S/ 60.00')
            ->where('datos.filas.0.6', '20.00')
            ->etc());

        $this->actingAs($this->admin)->get('/reportes?tipo=margen')->assertInertia(fn (Assert $p) => $p
            ->where('datos.resumen.0.valor', 'S/ 60.00')
            ->where('datos.resumen.1.valor', 'S/ 24.00')
            ->where('datos.resumen.2.valor', 'S/ 36.00')
            ->etc());

        $this->actingAs($this->admin)->get('/reportes?tipo=ventas_productos')->assertInertia(fn (Assert $p) => $p
            ->where('datos.filas.0.7', '10.00')
            ->where('datos.filas.0.8', '20.00')
            ->where('datos.resumen.2.valor', 'S/ 60.00')
            ->etc());

        // sin dólares, el registro de ventas y la cobranza conservan sus columnas de siempre
        $this->actingAs($this->admin)->get('/reportes?tipo=libro')->assertInertia(fn (Assert $p) => $p
            ->where('datos.columnas', [
                'Fecha', 'Tipo', 'Serie', 'Número', 'Tipo doc.', 'Nº doc.', 'Cliente',
                'Base gravada', 'Exonerado', 'Inafecto', 'IGV', 'Total', 'Estado', 'SUNAT',
                'Ref. tipo', 'Ref. número', 'Ref. fecha',
            ])
            ->where('datos.filas.0.11', '20.00')
            ->where('datos.resumen.4.valor', 'S/ 20.00')
            ->etc());

        $this->actingAs($this->admin)->get('/reportes?tipo=cobranza')->assertInertia(fn (Assert $p) => $p
            ->where('datos.columnas', ['Cliente', 'Documento', 'Teléfono', 'Comprobante', 'Fecha de venta', 'Días', 'Antigüedad', 'Total', 'Pagado', 'Saldo'])
            ->where('datos.filas.0.9', '15.00')
            ->where('datos.resumen.0.valor', 'S/ 15.00')
            ->etc());

        $this->actingAs($this->admin)->get('/clientes/'.$cliente->id)->assertInertia(fn (Assert $p) => $p
            ->where('resumen.total', fn ($v) => abs($v - 20.00) < 0.001)
            ->where('resumen.deuda', fn ($v) => abs($v - 15.00) < 0.001)
            ->etc());

        Http::assertNothingSent();
    }

    /**
     * Despliegue: el SQL 051 (columnas) se aplica antes que el código y el 052 (medios de pago en dólares) llega
     * con el deploy. Con el 051 aplicado y el 052 todavía no, nada falla: en soles todo igual y, si una empresa
     * activa los dólares, simplemente no hay con qué cobrar en dólares.
     */
    public function test_sin_los_medios_de_pago_en_dolares_todavia_creados_nada_falla(): void
    {
        try {
            // en un punto de guardado: si la base ya tiene operaciones con esos medios, no se pueden quitar
            DB::transaction(fn () => MedioPago::whereIn('codigo', self::MEDIOS_USD)->delete());
        } catch (QueryException) {
            $this->markTestSkipped('La base local ya tiene operaciones con medios de pago en dólares: se comprueba en una base limpia (CI).');
        }

        // --- con la opción apagada: todo como siempre ---
        $this->actingAs($this->admin)->get('/pos')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('monedaUsd', false)->where('mediosPagoUsd', [])->where('mediosPago', fn ($m) => collect($m)->isNotEmpty())->etc());
        $this->vender();
        $this->assertSame('PEN', trim($this->ultimo()->moneda));

        // --- una empresa activa los dólares antes de que existan los medios ---
        $this->activarDolares();
        TipoCambio::create(['fecha' => now()->toDateString(), 'compra' => 3.744, 'venta' => 3.75]);

        $this->actingAs($this->admin)->get('/pos')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('monedaUsd', true)->where('mediosPagoUsd', [])->etc());

        // no hay con qué cobrar en dólares: error de validación, no un 500
        $presentacion = $this->producto->presentaciones->first();
        $this->actingAs($this->admin)->post('/pos/ventas', [
            'tipo_comprobante_codigo' => '00', 'moneda' => 'USD', 'cliente_id' => null, 'es_credito' => false,
            'items' => [['presentacion_id' => $presentacion->id, 'cantidad' => 1, 'precio_unitario' => 10.00]],
            'pagos' => [['medio_pago_codigo' => 'efectivo_usd', 'monto' => 10.00, 'referencia' => null]],
        ])->assertSessionHasErrors('pagos.0.medio_pago_codigo');

        // y en soles sigue vendiendo, cobrando y cerrando caja
        $this->vender();
        foreach (['/caja', '/caja/movimientos', '/cuentas-por-cobrar', '/comprobantes', '/cotizaciones/crear', '/dashboard', '/reportes?tipo=ventas', '/reportes?tipo=caja'] as $ruta) {
            $this->actingAs($this->admin)->get($ruta)->assertOk();
        }
        $this->actingAs($this->admin)->post('/caja/cerrar', ['monto_cierre' => 140])->assertSessionHasNoErrors();
        $this->assertSame(2, Comprobante::where('empresa_id', $this->empresa->id)->count());

        Http::assertNothingSent();
    }
}
