<?php

namespace Tests\Feature;

use App\Models\Auditoria;
use App\Models\Comprobante;
use App\Models\CuentaPorCobrar;
use App\Models\Pago;
use App\Models\Producto;
use App\Services\SunatService;
use Greenter\Model\Sale\Legend;
use Greenter\Xml\Builder\InvoiceBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreaEscenarioPos;
use Tests\Concerns\PreparaDolares;
use Tests\TestCase;

/**
 * Las detracciones son opcionales: una empresa que no las activó (todas las que ya estaban) debe seguir exactamente
 * igual, aunque sus productos tengan código de detracción. Estos tests fijan ese comportamiento.
 */
class RegresionSinDetraccionTest extends TestCase
{
    use CreaEscenarioPos;
    use PreparaDolares;

    private const COLUMNAS = [
        'detraccion_codigo', 'detraccion_porcentaje', 'detraccion_monto', 'detraccion_monto_moneda',
        'detraccion_cuenta', 'detraccion_medio_pago', 'detraccion_constancia', 'detraccion_fecha_pago',
    ];

    private Producto $producto;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->crearEscenarioBase();
        $this->prepararFacturacion();

        Http::preventStrayRequests();
        Http::fake();

        // S/ 1000: una factura de este producto superaría el mínimo de la detracción
        $this->producto = $this->crearProducto(precio: 1000.00);
        $this->darStock($this->producto, 50, 400.00);
        $this->abrirCaja(100);
    }

    private function vender(array $extra = [], float $cantidad = 1)
    {
        return $this->actingAs($this->admin)->post('/pos/ventas', [
            'tipo_comprobante_codigo' => '00',
            'cliente_id' => null,
            'es_credito' => false,
            'items' => [['presentacion_id' => $this->producto->presentaciones->first()->id, 'cantidad' => $cantidad]],
            'pagos' => [['medio_pago_codigo' => 'efectivo', 'monto' => round($cantidad * 1000, 2), 'referencia' => null]],
            ...$extra,
        ]);
    }

    private function ultimo(string $tipo = '00'): Comprobante
    {
        return Comprobante::where('empresa_id', $this->empresa->id)->where('tipo_comprobante_codigo', $tipo)->orderByDesc('id')->firstOrFail();
    }

    private function assertSinDetraccion(Comprobante $comprobante): void
    {
        $fila = DB::table('comprobantes')->where('id', $comprobante->id)->first();
        foreach (self::COLUMNAS as $columna) {
            $this->assertNull($fila->{$columna}, "{$columna} debe quedar vacío");
        }

        $this->assertFalse($comprobante->tieneDetraccion());
        $this->assertNull($comprobante->detraccionEstado());
        $this->assertEqualsWithDelta((float) $comprobante->total, $comprobante->totalACobrar(), 0.0001);
    }

    public function test_xml_de_factura_sin_detraccion_es_identico(): void
    {
        $this->assertFalse((bool) $this->empresa->fresh()->detraccion_activo);
        // el producto tiene código de detracción, pero la empresa no usa la opción
        $this->producto->update(['detraccion_codigo' => '019', 'detraccion_porcentaje' => 10]);

        $sunat = app(SunatService::class);
        $cliente = $this->clienteConRuc(limiteCredito: 5000);

        // factura al contado
        $this->vender(['tipo_comprobante_codigo' => '01', 'cliente_id' => $cliente->id])->assertSessionHasNoErrors()->assertSessionHas('success');
        $contado = $sunat->construirInvoice($this->ultimo('01')->fresh());

        // factura al crédito con abono: la cuota es el saldo sobre el TOTAL
        $this->vender([
            'tipo_comprobante_codigo' => '01', 'cliente_id' => $cliente->id, 'es_credito' => true, 'pagos' => [],
            'abono' => ['medio_pago_codigo' => 'efectivo', 'monto' => 250.00, 'referencia' => null],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');
        $credito = $sunat->construirInvoice($this->ultimo('01')->fresh());
        $this->assertEqualsWithDelta(750.00, $credito->getCuotas()[0]->getMonto(), 0.001);

        // boleta
        $persona = $this->crearCliente();
        $this->vender(['tipo_comprobante_codigo' => '03', 'cliente_id' => $persona->id])->assertSessionHasNoErrors()->assertSessionHas('success');
        $boleta = $sunat->construirInvoice($this->ultimo('03')->fresh());

        foreach ([$contado, $credito, $boleta] as $documento) {
            $this->assertSame('0101', $documento->getTipoOperacion());
            $this->assertNull($documento->getDetraccion());
            $this->assertCount(1, $documento->getLegends());
            $this->assertSame('1000', $documento->getLegends()[0]->getCode());

            $xml = (new InvoiceBuilder)->build($documento);
            $this->assertStringContainsString('<cbc:InvoiceTypeCode listID="0101"', $xml);
            $this->assertStringNotContainsString('Detraccion', $xml);
            $this->assertStringNotContainsString('<cac:PaymentMeans>', $xml);
            $this->assertStringNotContainsString('<cbc:PaymentPercent>', $xml);
            $this->assertStringNotContainsString('languageLocaleID="2006"', $xml);
            $this->assertStringNotContainsString('1001', $xml);

            // idéntico al XML de antes del cambio: operación 0101, sin detracción y con la única leyenda del importe en letras
            $comoAntes = clone $documento;
            $comoAntes->setTipoOperacion('0101')
                ->setDetraccion(null)
                ->setLegends([(new Legend)->setCode('1000')->setValue($documento->getLegends()[0]->getValue())]);

            $this->assertSame((new InvoiceBuilder)->build($comoAntes), $xml);
        }

        // lo que salió hacia SUNAT tampoco la lleva
        $this->assertSame('0101', $this->enviador->ultimoInvoice->getTipoOperacion());
        Http::assertNothingSent();
    }

    public function test_venta_normal_deja_columnas_de_detraccion_vacias(): void
    {
        $cliente = $this->clienteConRuc(limiteCredito: 5000);

        // nota de venta, boleta y factura, al contado y al crédito: como el POS de hoy (sin enviar "detraccion")
        $this->vender()->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Venta NV01-000001 registrada por S/ 1,000.00.')
            ->assertSessionHas('venta', fn ($v) => ! array_key_exists('detraccion', $v) && ! array_key_exists('a_cobrar', $v) && abs($v['total'] - 1000) < 0.001);
        $this->assertSinDetraccion($this->ultimo());

        $this->vender(['tipo_comprobante_codigo' => '03', 'cliente_id' => $this->crearCliente()->id])->assertSessionHas('success');
        $this->assertSinDetraccion($this->ultimo('03'));

        $this->vender(['tipo_comprobante_codigo' => '01', 'cliente_id' => $cliente->id])
            ->assertSessionHas('success', 'Venta F001-000001 registrada por S/ 1,000.00.');
        $this->assertSinDetraccion($this->ultimo('01'));
        $this->assertEqualsWithDelta(1000.00, (float) Pago::where('comprobante_id', $this->ultimo('01')->id)->sum('monto'), 0.001);

        $this->vender([
            'tipo_comprobante_codigo' => '01', 'cliente_id' => $cliente->id, 'es_credito' => true, 'pagos' => [],
            'abono' => ['medio_pago_codigo' => 'efectivo', 'monto' => 250.00, 'referencia' => null],
        ])->assertSessionHas('venta', fn ($v) => abs($v['saldo'] - 750) < 0.001 && ! array_key_exists('detraccion', $v));
        $credito = $this->ultimo('01');
        $this->assertSinDetraccion($credito);
        $cuenta = CuentaPorCobrar::where('comprobante_id', $credito->id)->firstOrFail();
        $this->assertEqualsWithDelta(1000.00, (float) $cuenta->monto_total, 0.001);
        $this->assertEqualsWithDelta(250.00, (float) $cuenta->monto_pagado, 0.001);

        $this->assertFalse(Auditoria::where('empresa_id', $this->empresa->id)->where('accion', 'like', '%detraccion%')->exists());

        // las pantallas no ofrecen nada de detracción
        $this->actingAs($this->admin)->get('/pos')->assertInertia(fn (Assert $p) => $p
            ->where('detraccion', ['activo' => false])
            ->where('productos', fn ($lista) => collect($lista)->every(fn ($fila) => ! array_key_exists('detraccion_codigo', $fila) && ! array_key_exists('detraccion_porcentaje', $fila)))
            ->where('auth.user.empresa.detraccion_activo', false)
            ->etc());
        $this->actingAs($this->admin)->get('/comprobantes')->assertInertia(fn (Assert $p) => $p
            ->where('comprobantes.data', fn ($lista) => collect($lista)->every(fn ($fila) => ! array_key_exists('detraccion_estado', $fila) && ! array_key_exists('a_cobrar', $fila) && $fila['detraccion_codigo'] === null))
            ->etc());
        $this->actingAs($this->admin)->get('/cuentas-por-cobrar')->assertInertia(fn (Assert $p) => $p
            ->where('cuentas.data', fn ($lista) => collect($lista)->every(fn ($fila) => ! array_key_exists('con_detraccion', $fila)))
            ->where('resumen.por_cobrar', fn ($v) => abs($v - 750.00) < 0.001)
            ->etc());
        $this->actingAs($this->admin)->get('/clientes/'.$cliente->id)->assertInertia(fn (Assert $p) => $p
            ->where('deudas.0', fn ($d) => ! $d->has('con_detraccion') && abs($d['total'] - 1000) < 0.001 && abs($d['saldo'] - 750) < 0.001)
            ->etc());
        $this->actingAs($this->admin)->get('/empresa')->assertInertia(fn (Assert $p) => $p
            ->where('empresa.detraccion_activo', false)->where('empresa.detraccion_cuenta_bn', null)->etc());

        // el Registro de ventas conserva sus columnas de siempre
        $this->actingAs($this->admin)->get('/reportes?tipo=libro')->assertInertia(fn (Assert $p) => $p
            ->where('datos.columnas', [
                'Fecha', 'Tipo', 'Serie', 'Número', 'Tipo doc.', 'Nº doc.', 'Cliente',
                'Base gravada', 'Exonerado', 'Inafecto', 'IGV', 'Total', 'Estado', 'SUNAT',
                'Ref. tipo', 'Ref. número', 'Ref. fecha',
            ])
            ->etc());

        // y la exportación de comprobantes y los documentos siguen saliendo
        $this->actingAs($this->admin)->get('/comprobantes/exportar')->assertOk();
        Http::assertNothingSent();
    }

    public function test_producto_con_codigo_en_empresa_sin_flag_vende_y_cobra_el_total(): void
    {
        $this->producto->update(['detraccion_codigo' => '022', 'detraccion_porcentaje' => 12]);
        $cliente = $this->clienteConRuc(limiteCredito: 5000);

        // pagar "el neto" se rechaza con el mensaje de siempre; el total se cobra completo
        $this->vender(['tipo_comprobante_codigo' => '01', 'cliente_id' => $cliente->id, 'pagos' => [['medio_pago_codigo' => 'efectivo', 'monto' => 2640.00, 'referencia' => null]]], 3)
            ->assertSessionHas('error', 'Los pagos (S/ 2640) no coinciden con el total (S/ 3000).');

        $this->vender(['tipo_comprobante_codigo' => '01', 'cliente_id' => $cliente->id], 3)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Venta F001-000001 registrada por S/ 3,000.00.');

        $factura = $this->ultimo('01');
        $this->assertSinDetraccion($factura);
        $this->assertEqualsWithDelta(3000.00, (float) Pago::where('comprobante_id', $factura->id)->sum('monto'), 0.001);

        // al crédito: la deuda es por el total
        $this->vender(['tipo_comprobante_codigo' => '01', 'cliente_id' => $cliente->id, 'es_credito' => true, 'pagos' => []], 3)
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertEqualsWithDelta(3000.00, (float) CuentaPorCobrar::where('comprobante_id', $this->ultimo('01')->id)->value('monto_total'), 0.001);
        $this->assertSinDetraccion($this->ultimo('01'));

        // la nota de crédito devuelve todo lo cobrado
        $this->actingAs($this->admin)->post("/comprobantes/{$factura->id}/nota-credito", ['motivo' => '06'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertEqualsWithDelta(3000.00, (float) DB::table('movimientos_caja')->where('empresa_id', $this->empresa->id)->where('tipo', 'egreso')->value('monto'), 0.001);

        // una nota de venta se convierte en factura como siempre
        $this->vender()->assertSessionHas('success');
        $nota = $this->ultimo('00');
        $this->actingAs($this->admin)->post("/comprobantes/{$nota->id}/convertir", ['tipo' => '01', 'cliente_id' => $cliente->id])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('01', $nota->fresh()->tipo_comprobante_codigo);
        $this->assertSinDetraccion($nota->fresh());

        // el producto no enseña su código en ninguna pantalla
        $this->actingAs($this->admin)->get('/productos')->assertInertia(fn (Assert $p) => $p
            ->missing('catalogos.detracciones')
            ->where('productos.data', fn ($lista) => collect($lista)->every(fn ($fila) => ! array_key_exists('detraccion_codigo', $fila)))
            ->etc());
        $this->actingAs($this->admin)->get('/pos')->assertInertia(fn (Assert $p) => $p
            ->where('detraccion', ['activo' => false])
            ->where('productos', fn ($lista) => collect($lista)->every(fn ($fila) => ! array_key_exists('detraccion_codigo', $fila)))
            ->etc());

        Http::assertNothingSent();
    }
}
