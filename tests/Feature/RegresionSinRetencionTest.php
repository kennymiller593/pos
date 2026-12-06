<?php

namespace Tests\Feature;

use App\Models\Auditoria;
use App\Models\Cliente;
use App\Models\Comprobante;
use App\Models\CuentaPorCobrar;
use App\Models\Pago;
use App\Models\Producto;
use App\Services\SunatService;
use Greenter\Xml\Builder\InvoiceBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreaEscenarioPos;
use Tests\Concerns\PreparaDolares;
use Tests\TestCase;

/**
 * Las retenciones del IGV son opcionales: una empresa que no las activó (todas las que ya estaban) debe seguir
 * exactamente igual, aunque tenga clientes marcados como agentes de retención. Y encenderlas no cambia nada de las
 * facturas con detracción. Estos tests fijan ese comportamiento.
 */
class RegresionSinRetencionTest extends TestCase
{
    use CreaEscenarioPos;
    use PreparaDolares;

    private const COLUMNAS = ['retencion_porcentaje', 'retencion_monto', 'retencion_comprobante', 'retencion_fecha'];

    private Producto $producto;

    /** Cliente con RUC marcado como agente de retención (la empresa arranca SIN la opción). */
    private Cliente $agente;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->crearEscenarioBase();
        $this->prepararFacturacion();

        Http::preventStrayRequests();
        Http::fake();

        // S/ 1000: una factura de este producto a un agente superaría el mínimo de la retención
        $this->producto = $this->crearProducto(precio: 1000.00);
        $this->darStock($this->producto, 50, 400.00);
        $this->agente = $this->clienteConRuc(limiteCredito: 5000);
        $this->agente->update(['agente_retencion' => true]);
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

    private function assertSinRetencion(Comprobante $comprobante): void
    {
        $fila = DB::table('comprobantes')->where('id', $comprobante->id)->first();
        foreach (self::COLUMNAS as $columna) {
            $this->assertNull($fila->{$columna}, "{$columna} debe quedar vacío");
        }

        $this->assertFalse($comprobante->tieneRetencion());
        $this->assertNull($comprobante->retencionEstado());
        $this->assertEqualsWithDelta((float) $comprobante->total, $comprobante->totalACobrar(), 0.0001);
    }

    public function test_venta_normal_deja_columnas_de_retencion_vacias(): void
    {
        $this->assertFalse((bool) $this->empresa->fresh()->retencion_activo);

        // nota de venta, boleta y factura, al contado y al crédito: como el POS de hoy (sin enviar "retencion")
        $this->vender()->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Venta NV01-000001 registrada por S/ 1,000.00.')
            ->assertSessionHas('venta', fn ($v) => ! array_key_exists('retencion', $v) && ! array_key_exists('a_cobrar', $v) && abs($v['total'] - 1000) < 0.001);
        $this->assertSinRetencion($this->ultimo());

        $this->vender(['tipo_comprobante_codigo' => '03', 'cliente_id' => $this->crearCliente()->id])->assertSessionHas('success');
        $this->assertSinRetencion($this->ultimo('03'));

        $this->vender(['tipo_comprobante_codigo' => '01', 'cliente_id' => $this->agente->id])
            ->assertSessionHas('success', 'Venta F001-000001 registrada por S/ 1,000.00.');
        $this->assertSinRetencion($this->ultimo('01'));

        $this->vender([
            'tipo_comprobante_codigo' => '01', 'cliente_id' => $this->agente->id, 'es_credito' => true, 'pagos' => [],
            'abono' => ['medio_pago_codigo' => 'efectivo', 'monto' => 250.00, 'referencia' => null],
        ])->assertSessionHas('venta', fn ($v) => abs($v['saldo'] - 750) < 0.001 && ! array_key_exists('retencion', $v));
        $credito = $this->ultimo('01');
        $this->assertSinRetencion($credito);
        $cuenta = CuentaPorCobrar::where('comprobante_id', $credito->id)->firstOrFail();
        $this->assertEqualsWithDelta(1000.00, (float) $cuenta->monto_total, 0.001);
        $this->assertEqualsWithDelta(250.00, (float) $cuenta->monto_pagado, 0.001);

        $this->assertFalse(Auditoria::where('empresa_id', $this->empresa->id)->where('accion', 'like', '%retencion%')->exists());

        // las pantallas no ofrecen nada de retención
        $this->actingAs($this->admin)->get('/pos')->assertInertia(fn (Assert $p) => $p
            ->where('retencion', ['activo' => false])
            ->where('productos', fn ($lista) => collect($lista)->every(fn ($fila) => ! array_key_exists('gravado', $fila)))
            ->where('auth.user.empresa.retencion_activo', false)
            ->etc());
        $this->actingAs($this->admin)->getJson('/pos/clientes?id='.$this->agente->id)->assertOk()->assertJsonMissingPath('0.agente_retencion');
        $this->actingAs($this->admin)->get('/comprobantes')->assertInertia(fn (Assert $p) => $p
            ->where('comprobantes.data', fn ($lista) => collect($lista)->every(fn ($fila) => ! array_key_exists('retencion_estado', $fila) && ! array_key_exists('a_cobrar', $fila) && $fila['retencion_monto'] === null))
            ->etc());
        $this->actingAs($this->admin)->get('/cuentas-por-cobrar')->assertInertia(fn (Assert $p) => $p
            ->where('cuentas.data', fn ($lista) => collect($lista)->every(fn ($fila) => ! array_key_exists('con_retencion', $fila) && ! array_key_exists('retencion_monto', $fila)))
            ->where('resumen.por_cobrar', fn ($v) => abs($v - 750.00) < 0.001)
            ->etc());
        $this->actingAs($this->admin)->get('/clientes/'.$this->agente->id)->assertInertia(fn (Assert $p) => $p
            ->missing('cliente.agente_retencion')
            ->where('deudas.0', fn ($d) => ! $d->has('con_retencion') && abs($d['total'] - 1000) < 0.001 && abs($d['saldo'] - 750) < 0.001)
            ->etc());
        $this->actingAs($this->admin)->get('/clientes')->assertInertia(fn (Assert $p) => $p
            ->where('clientes.data', fn ($lista) => collect($lista)->every(fn ($fila) => ! array_key_exists('agente_retencion', $fila)))
            ->etc());
        $this->actingAs($this->admin)->get('/empresa')->assertInertia(fn (Assert $p) => $p->where('empresa.retencion_activo', false)->etc());

        // el Registro de ventas conserva sus columnas de siempre
        $this->actingAs($this->admin)->get('/reportes?tipo=libro')->assertInertia(fn (Assert $p) => $p
            ->where('datos.columnas', [
                'Fecha', 'Tipo', 'Serie', 'Número', 'Tipo doc.', 'Nº doc.', 'Cliente',
                'Base gravada', 'Exonerado', 'Inafecto', 'IGV', 'Total', 'Estado', 'SUNAT',
                'Ref. tipo', 'Ref. número', 'Ref. fecha',
            ])
            ->etc());

        $this->actingAs($this->admin)->get('/comprobantes/exportar')->assertOk();
        Http::assertNothingSent();
    }

    public function test_xml_sin_retencion_no_lleva_el_cargo_62(): void
    {
        $sunat = app(SunatService::class);

        // empresa sin la opción: factura al agente, al contado y al crédito con abono (la cuota es el saldo sobre el TOTAL)
        $this->vender(['tipo_comprobante_codigo' => '01', 'cliente_id' => $this->agente->id])->assertSessionHasNoErrors()->assertSessionHas('success');
        $contado = $sunat->construirInvoice($this->ultimo('01')->fresh());

        $this->vender([
            'tipo_comprobante_codigo' => '01', 'cliente_id' => $this->agente->id, 'es_credito' => true, 'pagos' => [],
            'abono' => ['medio_pago_codigo' => 'efectivo', 'monto' => 250.00, 'referencia' => null],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');
        $credito = $sunat->construirInvoice($this->ultimo('01')->fresh());
        $this->assertEqualsWithDelta(750.00, $credito->getCuotas()[0]->getMonto(), 0.001);

        // empresa CON la opción: boleta al agente y factura a un cliente que no es agente
        $this->empresa->update(['retencion_activo' => true]);
        $this->admin->unsetRelation('empresa');

        $this->vender(['tipo_comprobante_codigo' => '03', 'cliente_id' => $this->agente->id])->assertSessionHasNoErrors()->assertSessionHas('success');
        $boleta = $sunat->construirInvoice($this->ultimo('03')->fresh());

        $this->vender(['tipo_comprobante_codigo' => '01', 'cliente_id' => $this->clienteConRuc()->id])->assertSessionHasNoErrors()->assertSessionHas('success');
        $otro = $sunat->construirInvoice($this->ultimo('01')->fresh());

        foreach ([$contado, $credito, $boleta, $otro] as $documento) {
            $this->assertSame('0101', $documento->getTipoOperacion());
            $this->assertNull($documento->getDescuentos());
            $this->assertCount(1, $documento->getLegends());

            $xml = (new InvoiceBuilder)->build($documento);
            $this->assertStringNotContainsString('AllowanceCharge', $xml);
            $this->assertStringNotContainsString('>62<', $xml);
            $this->assertStringContainsString('<cbc:PayableAmount currencyID="PEN">1000.00</cbc:PayableAmount>', $xml);
        }

        // lo que salió hacia SUNAT tampoco lo lleva
        $this->assertNull($this->enviador->ultimoInvoice->getDescuentos());
        Http::assertNothingSent();
    }

    public function test_factura_con_detraccion_sigue_igual_con_la_opcion_de_retencion_encendida(): void
    {
        $this->empresa->update(['detraccion_activo' => true, 'detraccion_cuenta_bn' => '00-741-123456']);
        $this->admin->unsetRelation('empresa');
        $this->producto->update(['detraccion_codigo' => '019', 'detraccion_porcentaje' => 10]);
        $cliente = $this->clienteConRuc(limiteCredito: 5000);

        // la misma factura con detracción, antes y después de encender las retenciones (a un cliente que no es agente
        // y a uno que sí): mismos importes, misma deuda y mismo XML
        $emitir = function (Cliente $a) {
            $this->vender(['tipo_comprobante_codigo' => '01', 'cliente_id' => $a->id, 'es_credito' => true, 'pagos' => []])
                ->assertSessionHasNoErrors()
                ->assertSessionHas('venta', fn ($v) => abs($v['a_cobrar'] - 900) < 0.001 && abs($v['detraccion']['monto'] - 100) < 0.001 && ! array_key_exists('retencion', $v));

            return $this->ultimo('01');
        };
        // del XML se quita lo que cambia de una factura a otra: su número y los datos del cliente
        $xml = fn (Comprobante $c) => preg_replace(
            ['#<cbc:ID>F001-\d+</cbc:ID>#', '#<cac:AccountingCustomerParty>.*?</cac:AccountingCustomerParty>#s', '#<cbc:IssueTime>.*?</cbc:IssueTime>#'],
            '',
            (new InvoiceBuilder)->build(app(SunatService::class)->construirInvoice($c->fresh())),
        );

        $antes = $emitir($cliente);

        $this->empresa->update(['retencion_activo' => true]);
        $this->admin->unsetRelation('empresa');

        foreach ([$emitir($cliente), $emitir($this->agente)] as $despues) {
            $this->assertSame('019', $despues->detraccion_codigo);
            $this->assertEqualsWithDelta(100.00, (float) $despues->detraccion_monto, 0.001);
            $this->assertEqualsWithDelta(900.00, $despues->totalACobrar(), 0.001);
            $this->assertColumnasDeRetencionVacias($despues);
            $this->assertEqualsWithDelta(900.00, (float) CuentaPorCobrar::where('comprobante_id', $despues->id)->value('monto_total'), 0.001);
            $this->assertSame($xml($antes), $xml($despues));
            $this->assertStringNotContainsString('AllowanceCharge', $xml($despues));
        }

        // el POS sigue recibiendo la detracción como antes
        $this->actingAs($this->admin)->get('/pos')->assertInertia(fn (Assert $p) => $p
            ->where('detraccion.activo', true)
            ->where('detraccion.cuenta', '00-741-123456')
            ->where('retencion.activo', true)
            ->etc());
    }

    /** Sin retención, sin exigir que cobre el total (lleva detracción). */
    private function assertColumnasDeRetencionVacias(Comprobante $comprobante): void
    {
        $fila = DB::table('comprobantes')->where('id', $comprobante->id)->first();
        foreach (self::COLUMNAS as $columna) {
            $this->assertNull($fila->{$columna}, "{$columna} debe quedar vacío");
        }
        $this->assertFalse($comprobante->tieneRetencion());
    }

    public function test_cliente_agente_en_empresa_sin_flag_cobra_el_total(): void
    {
        // pagar "el neto" se rechaza con el mensaje de siempre; el total se cobra completo
        $this->vender(['tipo_comprobante_codigo' => '01', 'cliente_id' => $this->agente->id, 'pagos' => [['medio_pago_codigo' => 'efectivo', 'monto' => 2910.00, 'referencia' => null]]], 3)
            ->assertSessionHas('error', 'Los pagos (S/ 2910) no coinciden con el total (S/ 3000).');

        $this->vender(['tipo_comprobante_codigo' => '01', 'cliente_id' => $this->agente->id], 3)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Venta F001-000001 registrada por S/ 3,000.00.');

        $factura = $this->ultimo('01');
        $this->assertSinRetencion($factura);
        $this->assertEqualsWithDelta(3000.00, (float) Pago::where('comprobante_id', $factura->id)->sum('monto'), 0.001);

        // al crédito: la deuda es por el total
        $this->vender(['tipo_comprobante_codigo' => '01', 'cliente_id' => $this->agente->id, 'es_credito' => true, 'pagos' => []], 3)
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertEqualsWithDelta(3000.00, (float) CuentaPorCobrar::where('comprobante_id', $this->ultimo('01')->id)->value('monto_total'), 0.001);

        // la nota de crédito devuelve todo lo cobrado
        $this->actingAs($this->admin)->post("/comprobantes/{$factura->id}/nota-credito", ['motivo' => '06'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertEqualsWithDelta(3000.00, (float) DB::table('movimientos_caja')->where('empresa_id', $this->empresa->id)->where('tipo', 'egreso')->value('monto'), 0.001);

        // una nota de venta se convierte en factura del agente como siempre
        $this->vender()->assertSessionHas('success');
        $nota = $this->ultimo('00');
        $this->actingAs($this->admin)->post("/comprobantes/{$nota->id}/convertir", ['tipo' => '01', 'cliente_id' => $this->agente->id])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('01', $nota->fresh()->tipo_comprobante_codigo);
        $this->assertSinRetencion($nota->fresh());

        // el comprobante de retención no se puede registrar en una factura que no la lleva
        $this->actingAs($this->admin)->post("/comprobantes/{$factura->id}/retencion", ['comprobante' => 'R001-1', 'fecha' => now()->toDateString()])
            ->assertSessionHas('error', 'Este comprobante no lleva retención.');

        Http::assertNothingSent();
    }
}
