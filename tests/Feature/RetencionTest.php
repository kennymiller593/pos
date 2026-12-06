<?php

namespace Tests\Feature;

use App\Models\AperturaCaja;
use App\Models\Auditoria;
use App\Models\Caja;
use App\Models\Cliente;
use App\Models\Cobro;
use App\Models\Comprobante;
use App\Models\CuentaPorCobrar;
use App\Models\MovimientoCaja;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\Sucursal;
use App\Models\TipoAfectacionIgv;
use App\Models\Usuario;
use App\Services\RetencionService;
use App\Services\SunatService;
use App\Support\DocumentoIdentidad;
use App\Support\Permisos;
use App\Support\Retenciones;
use Greenter\Xml\Builder\InvoiceBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreaEscenarioPos;
use Tests\Concerns\LeeExcel;
use Tests\Concerns\PreparaDolares;
use Tests\TestCase;

/**
 * Retenciones del IGV en ventas, opción por empresa: la factura de más de S/ 700 a un cliente que es agente de
 * retención lleva retención del 3 %; el cliente paga (o queda debiendo) el total menos lo retenido, que él paga
 * a SUNAT a nombre del negocio.
 */
class RetencionTest extends TestCase
{
    use CreaEscenarioPos;
    use LeeExcel;
    use PreparaDolares;

    /** El agente de retención. */
    private Cliente $cliente;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->crearEscenarioBase();
        $this->prepararFacturacion();
        $this->activarRetencion();

        // nada de esto consulta servicios externos (el test en dólares simula la API del tipo de cambio)
        Http::preventStrayRequests();

        $this->cliente = $this->clienteConRuc(limiteCredito: 20000);
        $this->cliente->update(['agente_retencion' => true]);
        $this->abrirCaja(100);
    }

    private function activarRetencion(bool $activo = true): void
    {
        $this->empresa->update(['retencion_activo' => $activo]);
        $this->admin->unsetRelation('empresa');
    }

    private function producto(float $precio, array $atributos = []): Producto
    {
        $producto = $this->crearProducto($precio, $atributos);
        $this->darStock($producto, 50, 1.00);

        return $producto;
    }

    /** Factura al contado en efectivo. $items: productos (una unidad de cada uno) o [producto, cantidad]. */
    private function facturar(array $items, float $pago, array $extra = [], ?Usuario $usuario = null): TestResponse
    {
        return $this->actingAs($usuario ?? $this->admin)->post('/pos/ventas', [
            'tipo_comprobante_codigo' => '01',
            'cliente_id' => $this->cliente->id,
            'es_credito' => false,
            'items' => array_map(function ($item) {
                [$producto, $cantidad] = is_array($item) ? $item : [$item, 1];

                return ['presentacion_id' => $producto->presentaciones->first()->id, 'cantidad' => $cantidad];
            }, $items),
            'pagos' => $pago > 0 ? [['medio_pago_codigo' => 'efectivo', 'monto' => $pago, 'referencia' => null]] : [],
            ...$extra,
        ]);
    }

    private function ultimo(string $tipo = '01'): Comprobante
    {
        return Comprobante::where('empresa_id', $this->empresa->id)->where('tipo_comprobante_codigo', $tipo)->orderByDesc('id')->firstOrFail();
    }

    private function ventas(): int
    {
        return Comprobante::where('empresa_id', $this->empresa->id)->count();
    }

    private function xml(Comprobante $comprobante): string
    {
        return (new InvoiceBuilder)->build(app(SunatService::class)->construirInvoice($comprobante->fresh()));
    }

    private function auditoria(string $accion): ?Auditoria
    {
        return Auditoria::where('empresa_id', $this->empresa->id)->where('accion', $accion)->orderByDesc('id')->first();
    }

    /** Un usuario de otro rol con su propia caja abierta. */
    private function usuarioConCaja(string $rol): Usuario
    {
        $usuario = $this->crearUsuario($rol, $rol.random_int(10000, 99999).'@test.local');
        $caja = Caja::create(['empresa_id' => $this->empresa->id, 'sucursal_id' => $this->sucursal->id, 'nombre' => 'Caja de '.$rol, 'activo' => true]);
        AperturaCaja::create(['empresa_id' => $this->empresa->id, 'caja_id' => $caja->id, 'usuario_id' => $usuario->id, 'monto_inicial' => 0]);

        return $usuario;
    }

    private function assertRetencion(Comprobante $c, ?float $monto): void
    {
        if ($monto === null) {
            foreach (['retencion_porcentaje', 'retencion_monto', 'retencion_comprobante', 'retencion_fecha'] as $columna) {
                $this->assertNull($c->{$columna}, "{$columna} debe quedar vacío");
            }
            $this->assertFalse($c->tieneRetencion());
            $this->assertEqualsWithDelta((float) $c->total, $c->totalACobrar(), 0.001);

            return;
        }

        $this->assertTrue($c->tieneRetencion());
        $this->assertEqualsWithDelta(3.00, (float) $c->retencion_porcentaje, 0.001);
        $this->assertEqualsWithDelta($monto, (float) $c->retencion_monto, 0.001);
        $this->assertEqualsWithDelta(round((float) $c->total - $monto, 2), $c->totalACobrar(), 0.001);
        $this->assertNull($c->detraccion_codigo);
    }

    public function test_factura_a_agente_al_credito_deja_cuenta_al_97(): void
    {
        // línea de crédito de S/ 980: alcanza para el neto (970) y no alcanzaría para el total (1000)
        $this->cliente->update(['limite_credito' => 980]);

        $this->facturar([$this->producto(1000.00)], 0, ['es_credito' => true])
            ->assertSessionHasNoErrors()
            // el aviso es corto: los importes van en la pantalla de venta exitosa
            ->assertSessionHas('success', fn ($m) => preg_match('/^Factura F\d+-\d{6} registrada\.$/', $m) === 1)
            ->assertSessionHas('venta', fn ($v) => abs($v['retencion']['porcentaje'] - 3) < 0.001
                && abs($v['retencion']['monto'] - 30) < 0.001
                && abs($v['a_cobrar'] - 970) < 0.001
                && abs($v['total'] - 1000) < 0.001
                && abs($v['saldo'] - 970) < 0.001
                && ! isset($v['detraccion']));

        $factura = $this->ultimo();
        $this->assertEqualsWithDelta(1000.00, (float) $factura->total, 0.001);
        $this->assertRetencion($factura, 30.00);
        $this->assertSame('sin_comprobante', $factura->retencionEstado());

        $cuenta = CuentaPorCobrar::where('comprobante_id', $factura->id)->firstOrFail();
        $this->assertEqualsWithDelta(970.00, (float) $cuenta->monto_total, 0.001);
        $this->assertEqualsWithDelta(0.00, (float) $cuenta->monto_pagado, 0.001);
        $this->assertSame('pendiente', $cuenta->estado);

        // se cobra por el neto, no por el total
        $this->actingAs($this->admin)->post("/cuentas-por-cobrar/{$cuenta->id}/cobrar", ['monto' => 970.01, 'medio_pago_codigo' => 'efectivo'])
            ->assertSessionHasErrors('monto');
        $this->actingAs($this->admin)->post("/cuentas-por-cobrar/{$cuenta->id}/cobrar", ['monto' => 970, 'medio_pago_codigo' => 'efectivo'])
            ->assertSessionHas('success', 'Cobro registrado. ¡Cuenta saldada!');
    }

    public function test_al_contado_se_cobra_el_neto(): void
    {
        $producto = $this->producto(1000.00);

        // pagar el total se rechaza y se explica el neto
        $this->facturar([$producto], 1000.00)->assertSessionHas('error', 'Esta factura lleva retención: el cliente te paga S/ 970.00 '
            .'(total S/ 1,000.00 menos la retención de S/ 30.00, que él paga a SUNAT a tu nombre). Los pagos registrados no coinciden con ese importe.');
        $this->assertSame(0, $this->ventas());

        $this->facturar([$producto], 970.00)->assertSessionHasNoErrors()
            ->assertSessionHas('venta', fn ($v) => abs($v['a_cobrar'] - 970) < 0.001 && $v['saldo'] === null);

        $factura = $this->ultimo();
        $this->assertRetencion($factura, 30.00);
        // a caja entra el neto; la venta cuenta por su total
        $this->assertEqualsWithDelta(970.00, (float) Pago::where('comprobante_id', $factura->id)->sum('monto'), 0.001);
        $this->assertEqualsWithDelta(1000.00, $factura->totalEnSoles(), 0.001);
        $this->assertNull(CuentaPorCobrar::where('comprobante_id', $factura->id)->first());
        $this->assertNull($this->auditoria('venta.retencion_no_aplicada'));
    }

    public function test_no_aplica_hasta_700(): void
    {
        // S/ 700.00 exactos: no supera el mínimo
        $this->facturar([$this->producto(700.00)], 700.00)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertRetencion($this->ultimo(), null);

        // S/ 700.01: sí (3 % = 21.0003 → 21.00)
        $this->facturar([$this->producto(700.01)], 679.01)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertRetencion($this->ultimo(), 21.00);
    }

    public function test_no_aplica_en_boleta_ni_nota_de_venta(): void
    {
        $producto = $this->producto(1000.00);

        foreach (['03', '00'] as $tipo) {
            $this->facturar([$producto], 1000.00, ['tipo_comprobante_codigo' => $tipo])->assertSessionHasNoErrors()
                ->assertSessionHas('venta', fn ($v) => ! isset($v['retencion']) && ! isset($v['a_cobrar']));
            $this->assertRetencion($this->ultimo($tipo), null);
        }
    }

    public function test_no_aplica_si_el_cliente_no_es_agente(): void
    {
        $this->cliente->update(['agente_retencion' => false]);

        $this->facturar([$this->producto(1000.00)], 1000.00)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertRetencion($this->ultimo(), null);

        // y no se puede forzar: "aplicar: true" es solo lo automático
        $this->facturar([$this->producto(1000.00)], 970.00, ['retencion' => ['aplicar' => true]])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'no coinciden con el total'));
        $this->assertSame(1, $this->ventas());
    }

    public function test_no_aplica_en_factura_sin_igv(): void
    {
        $exonerado = $this->producto(1000.00, ['tipo_afectacion_codigo' => TipoAfectacionIgv::where('afecto', false)->value('codigo')]);

        $this->facturar([$exonerado], 1000.00)->assertSessionHasNoErrors()->assertSessionHas('success');
        $factura = $this->ultimo();
        $this->assertEqualsWithDelta(0.00, (float) $factura->total_igv, 0.001);
        $this->assertRetencion($factura, null);
    }

    public function test_factura_mixta_retiene_solo_sobre_lo_gravado(): void
    {
        // S/ 1000 gravados + S/ 500 exonerados: total 1500, retención sobre 1000
        $gravado = $this->producto(1000.00);
        $exonerado = $this->producto(500.00, ['tipo_afectacion_codigo' => TipoAfectacionIgv::where('afecto', false)->value('codigo')]);

        $this->facturar([$gravado, $exonerado], 1470.00)->assertSessionHasNoErrors()->assertSessionHas('success');
        $factura = $this->ultimo();
        $this->assertEqualsWithDelta(1500.00, (float) $factura->total, 0.001);
        $this->assertRetencion($factura, 30.00);
        $this->assertEqualsWithDelta(1000.00, $factura->retencionBase(), 0.001);
    }

    public function test_con_detraccion_no_hay_retencion(): void
    {
        $this->empresa->update(['detraccion_activo' => true, 'detraccion_cuenta_bn' => '00-741-123456']);
        $this->admin->unsetRelation('empresa');
        $alquiler = $this->producto(1000.00, ['detraccion_codigo' => '019', 'detraccion_porcentaje' => 10]);

        // lleva detracción (10 %): el cliente paga 900 y NO hay retención encima
        $this->facturar([$alquiler], 900.00)->assertSessionHasNoErrors()
            ->assertSessionHas('venta', fn ($v) => isset($v['detraccion']) && ! isset($v['retencion']) && abs($v['a_cobrar'] - 900) < 0.001);
        $factura = $this->ultimo();
        $this->assertSame('019', $factura->detraccion_codigo);
        $this->assertNull($factura->retencion_monto);
        $this->assertFalse($factura->tieneRetencion());
        $this->assertEqualsWithDelta(900.00, $factura->totalACobrar(), 0.001);

        $xml = $this->xml($factura);
        $this->assertStringContainsString('<cbc:InvoiceTypeCode listID="1001"', $xml);
        $this->assertStringNotContainsString('<cbc:AllowanceChargeReasonCode>62<', $xml);

        // si el cajero quita la detracción, la factura queda con retención (se evalúa la detracción primero)
        $this->facturar([$alquiler], 970.00, ['detraccion' => ['aplicar' => false]])->assertSessionHasNoErrors()->assertSessionHas('success');
        $sinDetraccion = $this->ultimo();
        $this->assertNull($sinDetraccion->detraccion_codigo);
        $this->assertEqualsWithDelta(30.00, (float) $sinDetraccion->retencion_monto, 0.001);

        // y un producto sin código de detracción al mismo cliente lleva retención
        $this->facturar([$this->producto(1000.00)], 970.00)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertRetencion($this->ultimo(), 30.00);
    }

    public function test_en_dolares(): void
    {
        $this->activarDolares();
        $this->apiTipoCambio(3.500);
        $producto = $this->producto(1000.00);
        $venta = fn (float $precio) => [
            'moneda' => 'USD', 'es_credito' => true, 'pagos' => [],
            'items' => [['presentacion_id' => $producto->presentaciones->first()->id, 'cantidad' => 1, 'precio_unitario' => $precio]],
        ];

        // US$ 200.00 × 3.5 = S/ 700.00: no supera el mínimo (el umbral se mide en soles)
        $this->facturar([], 0, $venta(200.00))->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertRetencion($this->ultimo(), null);

        // US$ 385.86 × 3.5 = S/ 1350.51: retención de US$ 11.58 (3 % de 385.86 = 11.5758), en dólares
        $this->facturar([], 0, $venta(385.86))->assertSessionHasNoErrors()
            ->assertSessionHas('venta', fn ($v) => $v['moneda'] === 'USD' && abs($v['retencion']['monto'] - 11.58) < 0.001 && abs($v['saldo'] - 374.28) < 0.001);
        $factura = $this->ultimo();
        $this->assertSame('USD', $factura->monedaCodigo());
        $this->assertRetencion($factura, 11.58);

        $cuenta = CuentaPorCobrar::where('comprobante_id', $factura->id)->firstOrFail();
        $this->assertSame('USD', $cuenta->monedaCodigo());
        $this->assertEqualsWithDelta(374.28, (float) $cuenta->monto_total, 0.001);

        $xml = $this->xml($factura);
        $this->assertStringContainsString('<cbc:Amount currencyID="USD">11.58</cbc:Amount>', $xml);
        $this->assertStringContainsString('<cbc:BaseAmount currencyID="USD">385.86</cbc:BaseAmount>', $xml);
        $this->assertStringContainsString('<cbc:Amount currencyID="USD">374.28</cbc:Amount>', $xml);
        $this->assertStringContainsString('<cbc:PayableAmount currencyID="USD">385.86</cbc:PayableAmount>', $xml);

        // el Registro de ventas la muestra en soles, con el tipo de cambio del comprobante: 11.58 × 3.5 = 40.53
        // (y vacía en la factura que no la lleva)
        $this->actingAs($this->admin)->get('/reportes?tipo=libro')->assertInertia(fn (Assert $p) => $p
            ->where('datos.columnas', fn ($c) => collect($c)->last() === 'Retención S/')
            ->where('datos.filas', fn ($f) => collect($f)->map(fn ($fila) => collect($fila)->last())->sort()->values()->all() === ['', '40.53'])
            ->etc());
    }

    public function test_xml_lleva_la_retencion_sin_cambiar_el_total_y_cuota_neta(): void
    {
        $producto = $this->producto(1000.00);

        // al crédito con abono: la cuota es el neto menos el abono
        $this->facturar([$producto], 0, ['es_credito' => true, 'abono' => ['medio_pago_codigo' => 'efectivo', 'monto' => 170.00, 'referencia' => null]])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $credito = $this->ultimo();

        $invoice = app(SunatService::class)->construirInvoice($credito->fresh());
        $this->assertSame('0101', $invoice->getTipoOperacion());
        $this->assertNull($invoice->getDetraccion());
        $this->assertCount(1, $invoice->getLegends());
        $this->assertCount(1, $invoice->getDescuentos());
        $cargo = $invoice->getDescuentos()[0];
        $this->assertSame(Retenciones::CODIGO_CARGO, $cargo->getCodTipo());
        $this->assertEqualsWithDelta(0.03, $cargo->getFactor(), 0.00001);
        $this->assertEqualsWithDelta(30.00, $cargo->getMonto(), 0.001);
        $this->assertEqualsWithDelta(1000.00, $cargo->getMontoBase(), 0.001);
        $this->assertEqualsWithDelta(1000.00, $invoice->getMtoImpVenta(), 0.001);
        $this->assertEqualsWithDelta(800.00, $invoice->getCuotas()[0]->getMonto(), 0.001);

        $xml = $this->xml($credito);
        $this->assertStringContainsString('<cbc:ChargeIndicator>false</cbc:ChargeIndicator>', $xml);
        $this->assertStringContainsString('<cbc:AllowanceChargeReasonCode>62</cbc:AllowanceChargeReasonCode>', $xml);
        $this->assertStringContainsString('<cbc:MultiplierFactorNumeric>0.03</cbc:MultiplierFactorNumeric>', $xml);
        $this->assertStringContainsString('<cbc:Amount currencyID="PEN">30.00</cbc:Amount>', $xml);
        $this->assertStringContainsString('<cbc:BaseAmount currencyID="PEN">1000.00</cbc:BaseAmount>', $xml);
        // el total, los subtotales y el IGV son los de una factura sin retención
        $this->assertStringContainsString('<cbc:PayableAmount currencyID="PEN">1000.00</cbc:PayableAmount>', $xml);
        $this->assertStringContainsString('<cbc:TaxInclusiveAmount currencyID="PEN">1000.00</cbc:TaxInclusiveAmount>', $xml);
        $this->assertStringContainsString('<cbc:LineExtensionAmount currencyID="PEN">847.46</cbc:LineExtensionAmount>', $xml);
        $this->assertStringContainsString('<cbc:TaxAmount currencyID="PEN">152.54</cbc:TaxAmount>', $xml);
        $this->assertStringNotContainsString('AllowanceTotalAmount', $xml);
        // forma de pago y cuota: lo que queda fiado (970 − 170)
        $this->assertSame(2, substr_count($xml, '<cbc:Amount currencyID="PEN">800.00</cbc:Amount>'));

        // quitando el cargo, el XML es el de una factura normal con esa cuota
        $sinCargo = clone $invoice;
        $sinCargo->setDescuentos(null);
        $this->assertSame(
            preg_replace('#\s*<cac:AllowanceCharge>.*?</cac:AllowanceCharge>#s', '', $xml, 1),
            (new InvoiceBuilder)->build($sinCargo),
        );

        // al contado: mismo cargo, forma de pago contado, sin cuotas
        $this->facturar([$producto], 970.00)->assertSessionHasNoErrors()->assertSessionHas('success');
        $xmlContado = $this->xml($this->ultimo());
        $this->assertStringContainsString('<cbc:AllowanceChargeReasonCode>62</cbc:AllowanceChargeReasonCode>', $xmlContado);
        $this->assertStringContainsString('<cbc:PaymentMeansID>Contado</cbc:PaymentMeansID>', $xmlContado);
        $this->assertStringNotContainsString('Cuota001', $xmlContado);
        $this->assertStringContainsString('<cbc:PayableAmount currencyID="PEN">1000.00</cbc:PayableAmount>', $xmlContado);

        // lo que salió hacia SUNAT lleva el cargo
        $this->assertSame('62', $this->enviador->ultimoInvoice->getDescuentos()[0]->getCodTipo());
    }

    public function test_no_aplicar_con_permiso(): void
    {
        $producto = $this->producto(1000.00);
        $cajero = $this->usuarioConCaja('cajero');
        $this->assertTrue(Permisos::tiene('cajero', RetencionService::PERMISO_AJUSTE));

        $this->facturar([$producto], 1000.00, ['retencion' => ['aplicar' => false]], $cajero)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'registrada por S/ 1,000.00'))
            ->assertSessionHas('venta', fn ($v) => ! isset($v['retencion']) && ! isset($v['a_cobrar']));

        $factura = $this->ultimo();
        $this->assertRetencion($factura, null);
        $this->assertStringNotContainsString('AllowanceCharge', $this->xml($factura));

        $constancia = $this->auditoria('venta.retencion_no_aplicada');
        $this->assertNotNull($constancia);
        $this->assertSame($factura->id, $constancia->entidad_id);
        $this->assertEqualsWithDelta(30.00, $constancia->detalle['retencion'], 0.001);
        $this->assertEqualsWithDelta(1000.00, $constancia->detalle['total'], 0.001);

        // "aplicar: true" es lo que ya sale solo: no es un ajuste
        $this->facturar([$producto], 970.00, ['retencion' => ['aplicar' => true]])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertRetencion($this->ultimo(), 30.00);
        $this->assertSame(1, Auditoria::where('empresa_id', $this->empresa->id)->where('accion', 'venta.retencion_no_aplicada')->count());

        // pedir "no aplicar" donde no había retención tampoco es un ajuste (ni exige permiso)
        $vendedor = $this->usuarioConCaja('vendedor');
        $this->facturar([$this->producto(100.00)], 100.00, ['retencion' => ['aplicar' => false]], $vendedor)
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(1, Auditoria::where('empresa_id', $this->empresa->id)->where('accion', 'venta.retencion_no_aplicada')->count());

        // un ajuste mal formado se rechaza
        $this->facturar([$producto], 970.00, ['retencion' => ['aplicar' => 'quizas']])->assertSessionHasErrors('retencion.aplicar');
    }

    public function test_no_aplicar_sin_permiso_se_rechaza(): void
    {
        $producto = $this->producto(1000.00);
        $vendedor = $this->usuarioConCaja('vendedor');
        $this->assertFalse(Permisos::tiene('vendedor', RetencionService::PERMISO_AJUSTE));

        $this->facturar([$producto], 1000.00, ['retencion' => ['aplicar' => false]], $vendedor)
            ->assertSessionHas('error', 'Tu rol no puede quitar la retención de una venta. Pide a un administrador o cajero que lo haga.');
        $this->assertSame(0, $this->ventas());

        // sin ajuste, el vendedor vende con la retención que sale sola
        $this->facturar([$producto], 970.00, [], $vendedor)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertRetencion($this->ultimo(), 30.00);
    }

    public function test_credito_con_abono(): void
    {
        $producto = $this->producto(1000.00);
        $credito = ['es_credito' => true];

        // un abono que cubre el neto ya no es una venta al crédito
        $this->facturar([$producto], 0, [...$credito, 'abono' => ['medio_pago_codigo' => 'efectivo', 'monto' => 970.00, 'referencia' => null]])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'El abono cubre el total'));

        $this->facturar([$producto], 0, [...$credito, 'abono' => ['medio_pago_codigo' => 'efectivo', 'monto' => 170.00, 'referencia' => null]])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('venta', fn ($v) => abs($v['saldo'] - 800) < 0.001 && abs($v['abono'] - 170) < 0.001 && abs($v['a_cobrar'] - 970) < 0.001);

        $factura = $this->ultimo();
        $this->assertRetencion($factura, 30.00);

        $cuenta = CuentaPorCobrar::where('comprobante_id', $factura->id)->firstOrFail();
        $this->assertEqualsWithDelta(970.00, (float) $cuenta->monto_total, 0.001);
        $this->assertEqualsWithDelta(170.00, (float) $cuenta->monto_pagado, 0.001);
        $this->assertSame('parcial', $cuenta->estado);
        $this->assertEqualsWithDelta(170.00, (float) Cobro::where('cuenta_id', $cuenta->id)->sum('monto'), 0.001);
    }

    public function test_nota_de_credito_devuelve_en_proporcion(): void
    {
        // 4 unidades de S/ 1000: total 4000, retención 120, deuda 3880
        $producto = $this->producto(1000.00);
        $this->facturar([[$producto, 4]], 0, ['es_credito' => true])->assertSessionHasNoErrors()->assertSessionHas('success');

        $factura = $this->ultimo();
        $cuenta = CuentaPorCobrar::where('comprobante_id', $factura->id)->firstOrFail();
        $this->assertEqualsWithDelta(3880.00, (float) $cuenta->monto_total, 0.001);
        $detalleId = $factura->detalles()->value('id');

        // se devuelve 1 unidad (S/ 1000): la deuda baja 970, la proporción que el negocio iba a cobrar
        $this->actingAs($this->admin)->post("/comprobantes/{$factura->id}/nota-credito", [
            'motivo' => '07', 'items' => [['detalle_id' => $detalleId, 'cantidad' => 1]],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertEqualsWithDelta(1000.00, (float) $this->ultimo('07')->total, 0.001);
        $this->assertNull($this->ultimo('07')->retencion_monto);
        $this->assertEqualsWithDelta(2910.00, (float) $cuenta->fresh()->monto_total, 0.001);
        $this->assertEqualsWithDelta(30.00, $this->auditoria('nota_credito.emitida')->detalle['retencion_no_devuelta'], 0.001);

        // el resto: la deuda queda en cero, sin que salga dinero de caja
        $this->actingAs($this->admin)->post("/comprobantes/{$factura->id}/nota-credito", [
            'motivo' => '07', 'items' => [['detalle_id' => $detalleId, 'cantidad' => 3]],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertEqualsWithDelta(0.00, (float) $cuenta->fresh()->monto_total, 0.001);
        $this->assertSame('pagado', $cuenta->fresh()->estado);
        $this->assertSame(0, MovimientoCaja::where('empresa_id', $this->empresa->id)->where('tipo', 'egreso')->count());

        // al contado: la nota total devuelve lo que el negocio cobró (970), no el total
        $this->facturar([$producto], 970.00)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->actingAs($this->admin)->post("/comprobantes/{$this->ultimo()->id}/nota-credito", ['motivo' => '06'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $egreso = MovimientoCaja::where('empresa_id', $this->empresa->id)->where('tipo', 'egreso')->firstOrFail();
        $this->assertEqualsWithDelta(970.00, (float) $egreso->monto, 0.001);
    }

    /** Nota de crédito por ítem sobre $factura: una unidad (o $cantidad) de la línea de $producto. */
    private function devolver(Comprobante $factura, Producto $producto, float $cantidad = 1): Comprobante
    {
        $this->actingAs($this->admin)->post("/comprobantes/{$factura->id}/nota-credito", [
            'motivo' => '07',
            'items' => [['detalle_id' => $factura->detalles()->where('producto_id', $producto->id)->value('id'), 'cantidad' => $cantidad]],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        return $this->ultimo('07');
    }

    public function test_nota_de_credito_en_factura_mixta_devuelve_entero_lo_exonerado(): void
    {
        // S/ 1000 gravados + S/ 500 exonerados al crédito: total 1500, retención 30 (solo de lo gravado), deuda 1470
        $gravado = $this->producto(1000.00);
        $exonerado = $this->producto(500.00, ['tipo_afectacion_codigo' => TipoAfectacionIgv::where('afecto', false)->value('codigo')]);
        $this->facturar([$gravado, $exonerado], 0, ['es_credito' => true])->assertSessionHasNoErrors()->assertSessionHas('success');

        $factura = $this->ultimo();
        $this->assertRetencion($factura, 30.00);
        $cuenta = CuentaPorCobrar::where('comprobante_id', $factura->id)->firstOrFail();
        $this->assertEqualsWithDelta(1470.00, (float) $cuenta->monto_total, 0.001);

        // primero vuelve la línea exonerada: nunca llevó retención, así que la deuda baja los 500 completos
        $notaExonerada = $this->devolver($factura, $exonerado);
        $this->assertEqualsWithDelta(500.00, (float) $notaExonerada->total, 0.001);
        $this->assertEqualsWithDelta(970.00, (float) $cuenta->fresh()->monto_total, 0.001);
        $this->assertEqualsWithDelta(0.00, $this->auditoria('nota_credito.emitida')->detalle['retencion_no_devuelta'], 0.001);
        $this->assertEqualsWithDelta(500.00, $this->auditoria('nota_credito.emitida')->detalle['reduccion_deuda'], 0.001);

        // luego la gravada: mueve 970 (1000 menos su 3 %) y la deuda queda en cero
        $notaGravada = $this->devolver($factura, $gravado);
        $this->assertEqualsWithDelta(1000.00, (float) $notaGravada->total, 0.001);
        $this->assertEqualsWithDelta(0.00, (float) $cuenta->fresh()->monto_total, 0.001);
        $this->assertSame('pagado', $cuenta->fresh()->estado);
        $this->assertEqualsWithDelta(30.00, $this->auditoria('nota_credito.emitida')->detalle['retencion_no_devuelta'], 0.001);
        $this->assertEqualsWithDelta(970.00, $this->auditoria('nota_credito.emitida')->detalle['reduccion_deuda'], 0.001);
        $this->assertSame(0, MovimientoCaja::where('empresa_id', $this->empresa->id)->where('tipo', 'egreso')->count());

        // Registro de ventas: la factura suma su retención y la nota de lo gravado la resta; la de lo exonerado va en cero
        $this->actingAs($this->admin)->get('/reportes?tipo=libro')->assertInertia(fn (Assert $p) => $p
            ->where('datos.columnas', fn ($c) => collect($c)->last() === 'Retención S/')
            ->where('datos.filas', function ($filas) use ($factura, $notaExonerada, $notaGravada) {
                $retencion = collect($filas)->mapWithKeys(fn ($f) => [$f[2].'-'.(int) $f[3] => collect($f)->last()]);

                return $retencion["{$factura->serie}-{$factura->correlativo}"] === '30.00'
                    && $retencion["{$notaExonerada->serie}-{$notaExonerada->correlativo}"] === '0.00'
                    && $retencion["{$notaGravada->serie}-{$notaGravada->correlativo}"] === '-30.00'
                    && abs($retencion->sum(fn ($v) => (float) $v)) < 0.001;
            })
            ->etc());

        // la nota de crédito de una factura sin retención sigue con la columna vacía
        $this->cliente->update(['agente_retencion' => false]);
        $this->facturar([$gravado], 1000.00)->assertSessionHasNoErrors()->assertSessionHas('success');
        $sinRetencion = $this->ultimo();
        $notaSin = $this->devolver($sinRetencion, $gravado);
        $this->actingAs($this->admin)->get('/reportes?tipo=libro')->assertInertia(fn (Assert $p) => $p
            ->where('datos.filas', fn ($filas) => collect($filas)->first(fn ($f) => $f[2] === $notaSin->serie && (int) $f[3] === (int) $notaSin->correlativo)[count($filas[0]) - 1] === '')
            ->etc());
    }

    public function test_varias_notas_de_credito_suman_exactamente_el_neto(): void
    {
        // al contado: 3 unidades de S/ 350.15 gravadas + 1 exonerada de S/ 99.99. Total 1150.44; retención 3 % de
        // 1050.45 = 31.5135 → 31.51; el cliente pagó 1118.93
        $gravado = $this->producto(350.15);
        $exonerado = $this->producto(99.99, ['tipo_afectacion_codigo' => TipoAfectacionIgv::where('afecto', false)->value('codigo')]);
        $this->facturar([[$gravado, 3], $exonerado], 1118.93)->assertSessionHasNoErrors()->assertSessionHas('success');

        $factura = $this->ultimo();
        $this->assertRetencion($factura, 31.51);
        $egresos = fn () => MovimientoCaja::where('empresa_id', $this->empresa->id)->where('tipo', 'egreso')->orderBy('id')->pluck('monto')->map(fn ($m) => (float) $m)->all();

        // cada unidad gravada sola retendría 10.50 (3 × 10.50 = 31.50): la última nota absorbe el céntimo
        $this->devolver($factura, $gravado);
        $this->devolver($factura, $exonerado);
        $this->devolver($factura, $gravado);
        $this->devolver($factura, $gravado);

        $this->assertEqualsWithDelta(339.65, $egresos()[0], 0.001);
        $this->assertEqualsWithDelta(99.99, $egresos()[1], 0.001);
        $this->assertEqualsWithDelta(1118.93, array_sum($egresos()), 0.001);
        $this->assertCount(4, $egresos());
    }

    public function test_guardar_la_empresa_sin_cambiar_el_interruptor_no_toca_la_columna(): void
    {
        $empresa = ['razon_social' => $this->empresa->razon_social, 'regimen_tributario' => 'GENERAL', 'rubro_codigo' => $this->empresa->rubro_codigo];
        $escrituras = [];
        DB::listen(function ($consulta) use (&$escrituras) {
            if (preg_match('/^update "?empresas"?/i', $consulta->sql)) {
                $escrituras[] = $consulta->sql;
            }
        });

        // el interruptor llega con el valor que ya tiene (encendido): se guarda lo demás y esa columna no se escribe
        $this->actingAs($this->admin)->put('/empresa', [...$empresa, 'razon_social' => 'Otra razón social SAC', 'retencion_activo' => true])->assertSessionHasNoErrors();
        $this->assertSame('Otra razón social SAC', $this->empresa->fresh()->razon_social);
        $this->assertTrue($this->empresa->fresh()->retencion_activo);
        $this->assertNotEmpty($escrituras);
        $this->assertStringNotContainsString('retencion_activo', implode(' ', $escrituras));

        // lo mismo apagado
        $this->activarRetencion(false);
        $escrituras = [];
        $this->actingAs($this->admin)->put('/empresa', [...$empresa, 'retencion_activo' => false])->assertSessionHasNoErrors();
        $this->assertFalse($this->empresa->fresh()->retencion_activo);
        $this->assertStringNotContainsString('retencion_activo', implode(' ', $escrituras));

        // y cuando sí cambia, se escribe
        $this->actingAs($this->admin)->put('/empresa', [...$empresa, 'retencion_activo' => true])->assertSessionHasNoErrors();
        $this->assertTrue($this->empresa->fresh()->retencion_activo);
        $this->assertStringContainsString('retencion_activo', implode(' ', $escrituras));
    }

    public function test_convertir_nota_de_venta_se_bloquea(): void
    {
        $producto = $this->producto(1000.00);
        $persona = $this->crearCliente();
        $notaDeVenta = ['tipo_comprobante_codigo' => '00', 'cliente_id' => null];

        // nota de venta: se cobró completa
        $this->facturar([$producto], 1000.00, $notaDeVenta)->assertSessionHas('success');
        $nota = $this->ultimo('00');

        $this->actingAs($this->admin)->post("/comprobantes/{$nota->id}/convertir", ['tipo' => '01', 'cliente_id' => $this->cliente->id])
            ->assertSessionHas('error', 'Esta venta quedaría con retención y ya está registrada por su total. Anúlala y emite la factura desde el POS.');
        $this->assertSame('00', $nota->fresh()->tipo_comprobante_codigo);

        // a factura de un cliente que no es agente, sí
        $otroCliente = $this->clienteConRuc();
        $this->actingAs($this->admin)->post("/comprobantes/{$nota->id}/convertir", ['tipo' => '01', 'cliente_id' => $otroCliente->id])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('01', $nota->fresh()->tipo_comprobante_codigo);
        $this->assertRetencion($nota->fresh(), null);

        // a boleta también, y una nota de venta que no supera el mínimo se convierte en factura del agente
        $this->facturar([$producto], 1000.00, $notaDeVenta)->assertSessionHas('success');
        $otra = $this->ultimo('00');
        $this->actingAs($this->admin)->post("/comprobantes/{$otra->id}/convertir", ['tipo' => '03', 'cliente_id' => $persona->id])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->facturar([$this->producto(500.00)], 500.00, $notaDeVenta)->assertSessionHas('success');
        $chica = $this->ultimo('00');
        $this->actingAs($this->admin)->post("/comprobantes/{$chica->id}/convertir", ['tipo' => '01', 'cliente_id' => $this->cliente->id])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertRetencion($chica->fresh(), null);
    }

    public function test_registrar_comprobante_de_retencion(): void
    {
        $this->facturar([$this->producto(1000.00)], 970.00)->assertSessionHas('success');
        $factura = $this->ultimo();
        $ruta = "/comprobantes/{$factura->id}/retencion";
        $datos = ['comprobante' => 'R001-123', 'fecha' => now()->toDateString()];
        $pagosAntes = (float) Pago::where('comprobante_id', $factura->id)->sum('monto');

        // sin el permiso de cobrar a clientes
        $vendedor = $this->crearUsuario('vendedor', 'vend'.random_int(10000, 99999).'@test.local');
        $this->actingAs($vendedor)->post($ruta, $datos)->assertForbidden();

        // un cajero que solo entra a otra sucursal
        $otraSucursal = Sucursal::create(['empresa_id' => $this->empresa->id, 'codigo_sunat' => '0001', 'nombre' => 'Secundaria', 'activo' => true]);
        $cajeroDeOtra = $this->crearUsuario('cajero', 'caj'.random_int(10000, 99999).'@test.local');
        $cajeroDeOtra->update(['sucursal_id' => $otraSucursal->id]);
        $cajeroDeOtra->sucursales()->sync([$otraSucursal->id]);
        $this->actingAs($cajeroDeOtra)->post($ruta, $datos)->assertForbidden();

        // otra empresa
        $propia = [$this->empresa, $this->sucursal, $this->caja, $this->admin];
        $this->crearEscenarioBase();
        $ajeno = $this->admin;
        [$this->empresa, $this->sucursal, $this->caja, $this->admin] = $propia;
        $this->actingAs($ajeno)->post($ruta, $datos)->assertForbidden();

        $this->assertNull($factura->fresh()->retencion_comprobante);

        // datos incompletos, un número demasiado largo o una fecha futura
        $this->actingAs($this->admin)->post($ruta, ['comprobante' => '', 'fecha' => now()->toDateString()])->assertSessionHasErrors('comprobante');
        $this->actingAs($this->admin)->post($ruta, ['comprobante' => str_repeat('9', 21), 'fecha' => now()->toDateString()])->assertSessionHasErrors('comprobante');
        $this->actingAs($this->admin)->post($ruta, ['comprobante' => 'R001-1', 'fecha' => now()->addDay()->toDateString()])->assertSessionHasErrors('fecha');

        // un cajero de la sucursal lo registra
        $cajero = $this->crearUsuario('cajero', 'caj'.random_int(10000, 99999).'@test.local');
        $this->actingAs($cajero)->post($ruta, $datos)->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'registrado'));

        $factura->refresh();
        $this->assertSame('R001-123', $factura->retencion_comprobante);
        $this->assertSame(now()->toDateString(), $factura->retencion_fecha->toDateString());
        $this->assertSame('con_comprobante', $factura->retencionEstado());
        $this->assertNull($this->auditoria('comprobante.retencion_comprobante')->detalle['antes']);

        // se puede corregir, y no mueve caja
        $ayer = now()->subDay()->toDateString();
        $this->actingAs($this->admin)->post($ruta, ['comprobante' => 'R001-124', 'fecha' => $ayer])
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'corregido'));
        $this->assertSame('R001-124', $factura->fresh()->retencion_comprobante);
        $this->assertSame('R001-123', $this->auditoria('comprobante.retencion_comprobante')->detalle['antes']['comprobante']);
        $this->assertEqualsWithDelta($pagosAntes, (float) Pago::where('comprobante_id', $factura->id)->sum('monto'), 0.001);
        $this->assertSame(0, MovimientoCaja::where('empresa_id', $this->empresa->id)->count());

        $this->actingAs($this->admin)->get('/comprobantes')->assertInertia(fn (Assert $p) => $p
            ->where('comprobantes.data.0.retencion_estado', 'con_comprobante')
            ->where('comprobantes.data.0.retencion_comprobante', 'R001-124')
            ->where('comprobantes.data.0.a_cobrar', 970)
            ->etc());

        // el Excel de comprobantes trae sus tres columnas
        $filas = $this->filasDe($this->abrirExcel($this->actingAs($this->admin)->get('/comprobantes/exportar')));
        $cabecera = collect($filas)->first(fn ($f) => in_array('Número', $f, true));
        $this->assertSame(['Retención', 'Comprobante de retención', 'Fecha de retención'], array_slice(array_values(array_filter($cabecera, fn ($c) => $c !== null)), -3));
        $col = array_search('Retención', $cabecera, true);
        $fila = collect($filas)->first(fn ($f) => $f[0] === "{$factura->serie}-".str_pad((string) $factura->correlativo, 6, '0', STR_PAD_LEFT));
        $this->assertEqualsWithDelta(30, $fila[$col], 0.001);
        $this->assertSame('R001-124', $fila[$col + 1]);

        // sin la opción, el Excel no trae esas columnas
        $this->activarRetencion(false);
        $filas = $this->filasDe($this->abrirExcel($this->actingAs($this->admin)->get('/comprobantes/exportar')));
        $this->assertNotContains('Retención', collect($filas)->first(fn ($f) => in_array('Número', $f, true)));
        $this->activarRetencion();

        // un comprobante sin retención no lo admite
        $this->facturar([$this->producto(100.00)], 100.00)->assertSessionHas('success');
        $this->actingAs($this->admin)->post("/comprobantes/{$this->ultimo()->id}/retencion", $datos)
            ->assertSessionHas('error', 'Este comprobante no lleva retención.');
    }

    public function test_cobro_guarda_el_comprobante_de_retencion(): void
    {
        $producto = $this->producto(1000.00);
        $this->facturar([$producto], 0, ['es_credito' => true])->assertSessionHas('success');
        $factura = $this->ultimo();
        $cuenta = CuentaPorCobrar::where('comprobante_id', $factura->id)->firstOrFail();
        $ruta = "/cuentas-por-cobrar/{$cuenta->id}/cobrar";

        // la pantalla recibe lo retenido de la cuenta
        $this->actingAs($this->admin)->get('/cuentas-por-cobrar')->assertInertia(fn (Assert $p) => $p
            ->where('cuentas.data.0.con_retencion', true)
            ->where('cuentas.data.0.retencion_monto', 30)
            ->where('cuentas.data.0.retencion_comprobante', null)
            ->etc());

        // el número sin la fecha (o al revés) se rechaza, y una fecha futura también
        $this->actingAs($this->admin)->post($ruta, ['monto' => 500, 'medio_pago_codigo' => 'efectivo', 'retencion_comprobante' => 'R001-9'])
            ->assertSessionHasErrors('retencion_fecha');
        $this->actingAs($this->admin)->post($ruta, ['monto' => 500, 'medio_pago_codigo' => 'efectivo', 'retencion_comprobante' => 'R001-9', 'retencion_fecha' => now()->addDay()->toDateString()])
            ->assertSessionHasErrors('retencion_fecha');
        $this->assertEqualsWithDelta(0.00, (float) $cuenta->fresh()->monto_pagado, 0.001);

        // un cobro sin esos datos funciona como siempre
        $this->actingAs($this->admin)->post($ruta, ['monto' => 500, 'medio_pago_codigo' => 'efectivo'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertNull($factura->fresh()->retencion_comprobante);

        // con ellos, el cobro además deja anotado el comprobante de retención en la factura
        $this->actingAs($this->admin)->post($ruta, ['monto' => 470, 'medio_pago_codigo' => 'efectivo', 'retencion_comprobante' => ' R001-9 ', 'retencion_fecha' => now()->toDateString()])
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Cobro registrado. ¡Cuenta saldada!');
        $factura->refresh();
        $this->assertSame('R001-9', $factura->retencion_comprobante);
        $this->assertSame(now()->toDateString(), $factura->retencion_fecha->toDateString());
        $this->assertNotNull($this->auditoria('comprobante.retencion_comprobante'));

        // en una cuenta cuya factura no lleva retención, los datos se ignoran
        $this->cliente->update(['agente_retencion' => false]);
        $this->facturar([$producto], 0, ['es_credito' => true])->assertSessionHas('success');
        $sin = $this->ultimo();
        $otra = CuentaPorCobrar::where('comprobante_id', $sin->id)->firstOrFail();
        $this->actingAs($this->admin)->post("/cuentas-por-cobrar/{$otra->id}/cobrar", ['monto' => 100, 'medio_pago_codigo' => 'efectivo', 'retencion_comprobante' => 'R001-10', 'retencion_fecha' => now()->toDateString()])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertNull($sin->fresh()->retencion_comprobante);
    }

    public function test_cliente_guarda_agente_solo_con_la_opcion(): void
    {
        $ruc = fn () => DocumentoIdentidad::completarRuc('20'.random_int(10000000, 99999999));
        $datos = fn (array $extra = []) => ['tipo_documento_codigo' => '6', 'numero_documento' => $ruc(), 'nombre' => 'Agente '.Str::random(6).' SAC', 'limite_credito' => 0, ...$extra];

        // con la opción: se guarda al crear y al editar
        $this->actingAs($this->admin)->post('/clientes', $datos(['agente_retencion' => true]))->assertSessionHasNoErrors();
        $nuevo = Cliente::where('empresa_id', $this->empresa->id)->orderByDesc('id')->firstOrFail();
        $this->assertTrue($nuevo->agente_retencion);

        // una edición que no envía el campo no lo cambia
        $this->actingAs($this->admin)->put("/clientes/{$nuevo->id}", ['tipo_documento_codigo' => '6', 'numero_documento' => $nuevo->numero_documento, 'nombre' => 'Otro nombre SAC', 'limite_credito' => 0])
            ->assertSessionHasNoErrors();
        $this->assertTrue($nuevo->fresh()->agente_retencion);
        $this->actingAs($this->admin)->put("/clientes/{$nuevo->id}", ['tipo_documento_codigo' => '6', 'numero_documento' => $nuevo->numero_documento, 'nombre' => 'Otro nombre SAC', 'limite_credito' => 0, 'agente_retencion' => false])
            ->assertSessionHasNoErrors();
        $this->assertFalse($nuevo->fresh()->agente_retencion);

        // un cliente sin RUC nunca queda como agente
        $this->actingAs($this->admin)->post('/clientes', ['tipo_documento_codigo' => '1', 'numero_documento' => (string) random_int(10000000, 99999999), 'nombre' => 'Persona Natural', 'limite_credito' => 0, 'agente_retencion' => true])
            ->assertSessionHasNoErrors();
        $this->assertFalse(Cliente::where('empresa_id', $this->empresa->id)->where('nombre', 'Persona Natural')->firstOrFail()->agente_retencion);

        // alta rápida del POS
        $rapido = $this->actingAs($this->admin)->postJson('/pos/clientes', $datos(['agente_retencion' => true]))->assertCreated();
        $rapido->assertJsonPath('agente_retencion', true);
        $this->assertTrue(Cliente::findOrFail($rapido->json('id'))->agente_retencion);

        // el POS y las pantallas de clientes reciben la marca
        $this->actingAs($this->admin)->getJson('/pos/clientes?id='.$this->cliente->id)->assertJsonPath('0.agente_retencion', true);
        $this->actingAs($this->admin)->get("/clientes/{$this->cliente->id}")->assertInertia(fn (Assert $p) => $p->where('cliente.agente_retencion', true)->etc());
        $gravado = $this->producto(10.00);
        $exonerado = $this->producto(10.00, ['tipo_afectacion_codigo' => TipoAfectacionIgv::where('afecto', false)->value('codigo')]);
        $this->actingAs($this->admin)->get('/pos')->assertInertia(fn (Assert $p) => $p
            // cada producto dice si está gravado, para calcular en pantalla la base de la retención
            ->where('productos', fn ($lista) => collect($lista)->firstWhere('id', $gravado->id)['gravado'] === true
                && collect($lista)->firstWhere('id', $exonerado->id)['gravado'] === false)
            ->where('retencion.activo', true)
            ->where('retencion.porcentaje', 3)
            ->where('retencion.minimo', 700)
            ->where('retencion.puedeAjustar', true)
            ->etc());

        // sin la opción: ni se guarda ni se muestra
        $this->activarRetencion(false);
        $this->actingAs($this->admin)->post('/clientes', $datos(['nombre' => 'Sin opción SAC', 'agente_retencion' => true]))->assertSessionHasNoErrors();
        $this->assertFalse(Cliente::where('empresa_id', $this->empresa->id)->where('nombre', 'Sin opción SAC')->firstOrFail()->agente_retencion);

        $rapido = $this->actingAs($this->admin)->postJson('/pos/clientes', $datos(['agente_retencion' => true]))->assertCreated();
        $rapido->assertJsonMissingPath('agente_retencion');
        $this->assertFalse(Cliente::findOrFail($rapido->json('id'))->agente_retencion);

        // un cliente ya marcado conserva su marca aunque se edite desde una empresa sin la opción
        $this->actingAs($this->admin)->put("/clientes/{$this->cliente->id}", ['tipo_documento_codigo' => '6', 'numero_documento' => $this->cliente->numero_documento, 'nombre' => $this->cliente->nombre, 'limite_credito' => 20000, 'agente_retencion' => false])
            ->assertSessionHasNoErrors();
        $this->assertTrue($this->cliente->fresh()->agente_retencion);

        $this->actingAs($this->admin)->getJson('/pos/clientes?id='.$this->cliente->id)->assertJsonMissingPath('0.agente_retencion');
        $this->actingAs($this->admin)->get("/clientes/{$this->cliente->id}")->assertInertia(fn (Assert $p) => $p->missing('cliente.agente_retencion')->etc());
        $this->actingAs($this->admin)->get('/clientes')->assertInertia(fn (Assert $p) => $p->missing('clientes.data.0.agente_retencion')->etc());
        $this->actingAs($this->admin)->get('/pos')->assertInertia(fn (Assert $p) => $p->where('retencion', ['activo' => false])->etc());
    }

    public function test_empresa_sin_flag_ignora_al_cliente_agente(): void
    {
        $this->activarRetencion(false);
        $producto = $this->producto(1000.00);

        // el cliente sigue marcado, pero la empresa no usa la opción: se cobra el total
        $this->assertTrue($this->cliente->fresh()->agente_retencion);
        $this->facturar([$producto], 970.00)->assertSessionHas('error', fn ($m) => str_contains($m, 'no coinciden con el total'));
        $this->facturar([$producto], 1000.00)->assertSessionHasNoErrors()
            ->assertSessionHas('venta', fn ($v) => ! isset($v['retencion']) && ! isset($v['a_cobrar']));
        $this->assertRetencion($this->ultimo(), null);
        $this->assertStringNotContainsString('AllowanceCharge', $this->xml($this->ultimo()));

        // un ajuste enviado por una pantalla vieja se ignora, sin error ni constancia
        $this->facturar([$producto], 1000.00, ['retencion' => ['aplicar' => false]])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertNull($this->auditoria('venta.retencion_no_aplicada'));

        // el interruptor se guarda desde Empresa, y una pantalla que no lo envía no lo cambia
        $empresa = ['razon_social' => $this->empresa->razon_social, 'regimen_tributario' => 'GENERAL', 'rubro_codigo' => $this->empresa->rubro_codigo];
        $this->actingAs($this->admin)->put('/empresa', [...$empresa, 'retencion_activo' => true])->assertSessionHasNoErrors();
        $this->assertTrue($this->empresa->fresh()->retencion_activo);
        $this->actingAs($this->admin)->put('/empresa', $empresa)->assertSessionHasNoErrors();
        $this->assertTrue($this->empresa->fresh()->retencion_activo);
        $this->actingAs($this->admin)->put('/empresa', [...$empresa, 'retencion_activo' => false])->assertSessionHasNoErrors();
        $this->assertFalse($this->empresa->fresh()->retencion_activo);
    }

    /** Pedido de una unidad de $producto para el agente, con un adelanto en efectivo. */
    private function pedidoConAdelanto(Producto $producto, float $adelanto): Pedido
    {
        $this->actingAs($this->admin)->post('/pedidos', [
            'cliente_id' => $this->cliente->id,
            'fecha_entrega' => now()->addDay()->toDateString(),
            'items' => [['presentacion_id' => $producto->presentaciones->first()->id, 'cantidad' => 1]],
        ])->assertSessionHas('success');
        $pedido = Pedido::where('empresa_id', $this->empresa->id)->orderByDesc('numero')->firstOrFail();

        $this->actingAs($this->admin)->post("/pedidos/{$pedido->id}/adelantos", [
            'monto' => $adelanto, 'medio_pago_codigo' => 'efectivo', 'referencia' => null,
        ])->assertSessionHas('success');

        return $pedido->fresh();
    }

    public function test_pedido_con_adelanto_mayor_que_el_neto(): void
    {
        // pedido de S/ 1000 pagado completo por adelantado; como factura con retención el cliente solo debía pagar 970
        $producto = $this->producto(1000.00);
        $pedido = $this->pedidoConAdelanto($producto, 1000.00);
        $esperado = 'El adelanto de este pedido (S/ 1,000.00) es mayor que lo que el cliente te paga con la retención (S/ 970.00). '
            .'Para entregarlo, emite una boleta o no apliques la retención en esta factura.';

        $this->facturar([$producto], 0, ['pedido_id' => $pedido->id])->assertSessionHas('error', $esperado);
        $this->assertSame(0, $this->ventas());
        $this->assertSame('pendiente', $pedido->fresh()->estado);

        // la salida que da el mensaje: no aplicar la retención
        $this->facturar([$producto], 0, ['pedido_id' => $pedido->id, 'retencion' => ['aplicar' => false]])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertRetencion($this->ultimo(), null);
        $this->assertSame('entregado', $pedido->fresh()->estado);

        // con un adelanto menor que el neto se cobra el resto: 970 − 300 = 670
        $otro = $this->pedidoConAdelanto($producto, 300.00);
        $this->facturar([$producto], 700.00, ['pedido_id' => $otro->id])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'lleva retención') && str_contains($m, 'S/ 970.00') && str_contains($m, 'S/ 30.00'));
        $this->facturar([$producto], 670.00, ['pedido_id' => $otro->id])->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($m) => str_contains($m, "Pedido {$otro->codigo()} entregado"));
        $factura = $this->ultimo();
        $this->assertRetencion($factura, 30.00);
        $this->assertEqualsWithDelta(970.00, (float) Pago::where('comprobante_id', $factura->id)->sum('monto'), 0.001);
    }

    public function test_idempotencia(): void
    {
        $producto = $this->producto(1000.00);
        $clave = (string) Str::uuid();
        $quitar = ['clave' => $clave, 'retencion' => ['aplicar' => false]];

        $this->facturar([$producto], 1000.00, $quitar)->assertSessionHas('success', fn ($m) => str_contains($m, 'registrada por'));
        $this->assertSame(1, $this->ventas());

        // el mismo envío repetido (doble clic, recarga) no registra otra venta
        $this->facturar([$producto], 1000.00, $quitar)->assertSessionHas('success', fn ($m) => str_contains($m, 'ya estaba registrada'));
        $this->assertSame(1, $this->ventas());

        // con la misma clave pero sin el ajuste ya es otra venta: no devuelve la anterior
        $this->facturar([$producto], 970.00, ['clave' => $clave])->assertSessionHas('success', fn ($m) => str_contains($m, 'registrada.'));
        $this->assertSame(2, $this->ventas());
        $this->assertRetencion($this->ultimo(), 30.00);
    }

    public function test_calculo(): void
    {
        $servicio = app(RetencionService::class);

        $this->assertSame(3.0, Retenciones::PORCENTAJE);
        $this->assertSame(700.0, Retenciones::MINIMO);

        // con céntimos, y un medio céntimo exacto sube
        $this->assertSame(['porcentaje' => 3.0, 'base' => 1000.0, 'monto' => 30.0], $servicio->importes(847.46, 152.54));
        $this->assertEqualsWithDelta(11.58, $servicio->importes(327.00, 58.86)['monto'], 0.0001);
        $this->assertEqualsWithDelta(22.52, $servicio->importes(636.02, 114.48)['monto'], 0.0001); // 750.50 × 3 % = 22.515

        $empresa = $this->empresa->fresh();
        $this->assertTrue($servicio->quedariaSujeta($empresa, '01', $this->cliente, 152.54, 700.01));
        $this->assertFalse($servicio->quedariaSujeta($empresa, '01', $this->cliente, 152.54, 700.00));
        $this->assertFalse($servicio->quedariaSujeta($empresa, '03', $this->cliente, 152.54, 1000));
        $this->assertFalse($servicio->quedariaSujeta($empresa, '01', null, 152.54, 1000));
        $this->assertFalse($servicio->quedariaSujeta($empresa, '01', $this->cliente, 0, 1000));
    }
}
