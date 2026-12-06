<?php

namespace Tests\Feature;

use App\Models\AperturaCaja;
use App\Models\Auditoria;
use App\Models\Caja;
use App\Models\Cliente;
use App\Models\Cobro;
use App\Models\Comprobante;
use App\Models\ComprobanteSunat;
use App\Models\CuentaPorCobrar;
use App\Models\MovimientoCaja;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\ProductoGrupo;
use App\Models\Sucursal;
use App\Models\TipoAfectacionIgv;
use App\Models\UnidadMedida;
use App\Models\Usuario;
use App\Services\ComprobantePdfService;
use App\Services\DetraccionService;
use App\Services\Sunat\RespuestaSunat;
use App\Services\SunatService;
use App\Support\Detracciones;
use App\Support\Permisos;
use Greenter\Model\Sale\Note;
use Greenter\Xml\Builder\InvoiceBuilder;
use Greenter\Xml\Builder\NoteBuilder;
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
 * Detracciones (SPOT) en ventas, opción por empresa: la factura de un producto con código de detracción que supera
 * el mínimo lleva detracción; el cliente paga (o queda debiendo) el total menos lo detraído, que deposita aparte.
 */
class DetraccionTest extends TestCase
{
    use CreaEscenarioPos;
    use LeeExcel;
    use PreparaDolares;

    private const CUENTA = '00-741-123456';

    private Cliente $cliente;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->crearEscenarioBase();
        $this->prepararFacturacion();
        $this->activarDetraccion();

        // nada de esto consulta servicios externos (el test en dólares simula la API del tipo de cambio)
        Http::preventStrayRequests();

        $this->cliente = $this->clienteConRuc(limiteCredito: 20000);
        $this->abrirCaja(100);
    }

    private function activarDetraccion(bool $activo = true, ?string $cuenta = self::CUENTA): void
    {
        $this->empresa->update(['detraccion_activo' => $activo, 'detraccion_cuenta_bn' => $cuenta]);
        $this->admin->unsetRelation('empresa');
    }

    /** Producto con stock; con $codigo queda sujeto a detracción. */
    private function producto(float $precio, ?string $codigo = null, ?float $porcentaje = null): Producto
    {
        $producto = $this->crearProducto($precio, ['detraccion_codigo' => $codigo, 'detraccion_porcentaje' => $porcentaje]);
        $this->darStock($producto, 50, 1.00);

        return $producto;
    }

    /**
     * Factura al contado en efectivo. $items: productos (una unidad de cada uno) o [producto, cantidad].
     */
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
            'pagos' => [['medio_pago_codigo' => 'efectivo', 'monto' => $pago, 'referencia' => null]],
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

    private function assertDetraccion(Comprobante $c, ?string $codigo, float $porcentaje = 0, float $monto = 0, ?float $montoMoneda = null): void
    {
        if ($codigo === null) {
            foreach (['detraccion_codigo', 'detraccion_porcentaje', 'detraccion_monto', 'detraccion_monto_moneda', 'detraccion_cuenta', 'detraccion_medio_pago'] as $columna) {
                $this->assertNull($c->{$columna}, "{$columna} debe quedar vacío");
            }

            return;
        }

        $this->assertSame($codigo, $c->detraccion_codigo);
        $this->assertEqualsWithDelta($porcentaje, (float) $c->detraccion_porcentaje, 0.001);
        $this->assertEqualsWithDelta($monto, (float) $c->detraccion_monto, 0.001);
        $this->assertEqualsWithDelta($montoMoneda ?? $monto, (float) $c->detraccion_monto_moneda, 0.001);
        $this->assertSame(self::CUENTA, $c->detraccion_cuenta);
        $this->assertSame('001', $c->detraccion_medio_pago);
    }

    public function test_caso_de_aceptacion_alquiler_en_dolares(): void
    {
        // factura real de un cliente: alquiler por US$ 385.86, código 019 al 10 %, tipo de cambio 3.395
        $this->activarDolares();
        $this->apiTipoCambio(3.395);
        $alquiler = $this->producto(1310.00, '019', 10);

        $this->actingAs($this->admin)->post('/pos/ventas', [
            'tipo_comprobante_codigo' => '01',
            'moneda' => 'USD',
            'cliente_id' => $this->cliente->id,
            'es_credito' => true,
            'items' => [['presentacion_id' => $alquiler->presentaciones->first()->id, 'cantidad' => 1, 'precio_unitario' => 385.86]],
            'pagos' => [],
        ])->assertSessionHasNoErrors()
            // el aviso es corto: los importes van en la pantalla de venta exitosa
            ->assertSessionHas('success', fn ($m) => preg_match('/^Factura F\d+-\d{6} registrada\.$/', $m) === 1)
            ->assertSessionHas('venta', fn ($v) => $v['detraccion']['codigo'] === '019'
                && $v['detraccion']['nombre'] === '019 Arrendamiento de bienes muebles'
                && abs($v['detraccion']['porcentaje'] - 10) < 0.001
                && abs($v['detraccion']['monto'] - 131) < 0.001
                && abs($v['detraccion']['monto_moneda'] - 38.59) < 0.001
                && abs($v['a_cobrar'] - 347.27) < 0.001
                && abs($v['total'] - 385.86) < 0.001
                && abs($v['saldo'] - 347.27) < 0.001);

        $factura = $this->ultimo();
        $this->assertSame('USD', $factura->monedaCodigo());
        $this->assertEqualsWithDelta(385.86, (float) $factura->total, 0.001);
        $this->assertDetraccion($factura, '019', 10, 131.00, 38.59);
        $this->assertEqualsWithDelta(347.27, $factura->totalACobrar(), 0.001);
        $this->assertSame('por_depositar', $factura->detraccionEstado());

        // la deuda nace por el neto, en dólares
        $cuenta = CuentaPorCobrar::where('comprobante_id', $factura->id)->firstOrFail();
        $this->assertSame('USD', $cuenta->monedaCodigo());
        $this->assertEqualsWithDelta(347.27, (float) $cuenta->monto_total, 0.001);
        $this->assertEqualsWithDelta(0.00, (float) $cuenta->monto_pagado, 0.001);

        // XML: tipo de operación 1001, leyenda 2006, datos del depósito, importe detraído en soles y cuota por el neto en dólares
        $invoice = app(SunatService::class)->construirInvoice($factura->fresh());
        $this->assertSame('1001', $invoice->getTipoOperacion());
        $this->assertSame('019', $invoice->getDetraccion()->getCodBienDetraccion());
        $this->assertEqualsWithDelta(131.00, $invoice->getDetraccion()->getMount(), 0.001);
        $this->assertEqualsWithDelta(347.27, $invoice->getCuotas()[0]->getMonto(), 0.001);
        $this->assertSame('USD', $invoice->getCuotas()[0]->getMoneda());

        $xml = $this->xml($factura);
        $this->assertStringContainsString('<cbc:InvoiceTypeCode listID="1001"', $xml);
        $this->assertStringContainsString('<cbc:Note languageLocaleID="2006"><![CDATA[Operación sujeta a detracción]]></cbc:Note>', $xml);
        $this->assertStringContainsString('<cbc:PaymentMeansCode>001</cbc:PaymentMeansCode>', $xml);
        $this->assertStringContainsString('<cbc:ID>'.self::CUENTA.'</cbc:ID>', $xml);
        $this->assertStringContainsString('<cbc:PaymentMeansID>019</cbc:PaymentMeansID>', $xml);
        $this->assertStringContainsString('<cbc:PaymentPercent>10</cbc:PaymentPercent>', $xml);
        $this->assertStringContainsString('<cbc:Amount currencyID="PEN">131.00</cbc:Amount>', $xml);
        $this->assertStringContainsString('<cbc:Amount currencyID="USD">347.27</cbc:Amount>', $xml);
        $this->assertStringContainsString('>USD</cbc:DocumentCurrencyCode>', $xml);

        // lo mismo es lo que salió hacia SUNAT
        $this->assertSame('1001', $this->enviador->ultimoInvoice->getTipoOperacion());

        // las pantallas que explican la deuda traen lo detraído
        $this->actingAs($this->admin)->get('/cuentas-por-cobrar')->assertInertia(fn (Assert $p) => $p
            ->where('cuentas.data.0.con_detraccion', true)
            ->where('cuentas.data.0.detraccion_monto', fn ($v) => abs($v - 131) < 0.001)
            ->where('cuentas.data.0.detraccion_monto_moneda', fn ($v) => abs($v - 38.59) < 0.001)
            ->etc());
        $this->actingAs($this->admin)->get('/clientes/'.$this->cliente->id)->assertInertia(fn (Assert $p) => $p
            ->where('deudas.0.con_detraccion', true)
            ->where('deudas.0.detraccion_monto', fn ($v) => abs($v - 131) < 0.001)
            ->where('deudas.0.total', fn ($v) => abs($v - 347.27) < 0.001)
            ->etc());

        // el Registro de ventas cuenta la venta por su total (en soles) y añade la columna de lo detraído
        $this->actingAs($this->admin)->get('/reportes?tipo=libro')->assertInertia(fn (Assert $p) => $p
            ->where('datos.columnas', fn ($c) => collect($c)->last() === 'Detracción S/')
            ->where('datos.filas.0', fn ($f) => collect($f)->last() === '131.00' && $f[11] === '1309.99')
            ->etc());
    }

    public function test_factura_en_soles_al_contado_cobra_el_neto(): void
    {
        $servicio = $this->producto(3250.00, '022', 12);

        // pagar el total se rechaza: el cliente paga el neto (3250 − 390)
        $this->facturar([$servicio], 3250.00)
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'lleva detracción') && str_contains($m, 'S/ 2,860.00') && str_contains($m, 'S/ 390.00'));
        $this->assertSame(0, $this->ventas());

        $this->facturar([$servicio], 2860.00)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($m) => preg_match('/^Factura F\d+-\d{6} registrada\.$/', $m) === 1)
            ->assertSessionHas('venta', fn ($v) => abs($v['total'] - 3250) < 0.001 && abs($v['a_cobrar'] - 2860) < 0.001 && abs($v['detraccion']['monto'] - 390) < 0.001);

        $factura = $this->ultimo();
        $this->assertEqualsWithDelta(3250.00, (float) $factura->total, 0.001);
        $this->assertDetraccion($factura, '022', 12, 390.00);

        // a caja entra solo el neto
        $this->assertEqualsWithDelta(2860.00, (float) Pago::where('comprobante_id', $factura->id)->sum('monto'), 0.001);

        // sin ajuste manual no hay constancia de ajuste
        $this->assertNull($this->auditoria('venta.detraccion_ajustada'));

        $xml = $this->xml($factura);
        $this->assertStringContainsString('<cbc:InvoiceTypeCode listID="1001"', $xml);
        $this->assertStringContainsString('<cbc:PaymentPercent>12</cbc:PaymentPercent>', $xml);
        $this->assertStringContainsString('<cbc:Amount currencyID="PEN">390.00</cbc:Amount>', $xml);

        // el dashboard y los reportes siguen contando la venta por su total: la detracción no es un descuento
        $this->actingAs($this->admin)->get('/dashboard')->assertInertia(fn (Assert $p) => $p
            ->where('hoy.total', fn ($v) => abs($v - 3250.00) < 0.001)->etc());
        $this->actingAs($this->admin)->get('/reportes?tipo=ventas')->assertInertia(fn (Assert $p) => $p
            ->where('datos.resumen.1.valor', 'S/ 3,250.00')->etc());

        // la lista de comprobantes trae el estado de la detracción y el neto
        $this->actingAs($this->admin)->get('/comprobantes')->assertInertia(fn (Assert $p) => $p
            ->where('comprobantes.data.0.detraccion_estado', 'por_depositar')
            ->where('comprobantes.data.0.detraccion_nombre', '022 Otros servicios empresariales')
            ->where('comprobantes.data.0.a_cobrar', fn ($v) => abs($v - 2860) < 0.001)
            ->etc());
    }

    public function test_no_aplica_hasta_700_soles(): void
    {
        // S/ 700.00 exactos: no supera el mínimo, se cobra el total
        $justo = $this->producto(700.00, '019', 10);
        $this->facturar([$justo], 700.00)->assertSessionHasNoErrors()->assertSessionHas('success')
            ->assertSessionHas('venta', fn ($v) => ! array_key_exists('detraccion', $v) && ! array_key_exists('a_cobrar', $v));
        $this->assertDetraccion($this->ultimo(), null);
        $this->assertStringContainsString('listID="0101"', $this->xml($this->ultimo()));

        // S/ 700.01: aplica (10 % = 70.001 → S/ 70)
        $pasa = $this->producto(700.01, '019', 10);
        $this->facturar([$pasa], 700.01)->assertSessionHas('error', fn ($m) => str_contains($m, 'lleva detracción'));
        $this->facturar([$pasa], 630.01)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertDetraccion($this->ultimo(), '019', 10, 70.00);
        $this->assertSame(2, $this->ventas());
    }

    public function test_no_aplica_en_boleta_ni_nota_de_venta(): void
    {
        $servicio = $this->producto(1000.00, '019', 10);
        $persona = $this->crearCliente();

        $this->facturar([$servicio], 1000.00, ['tipo_comprobante_codigo' => '03', 'cliente_id' => $persona->id])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertDetraccion($this->ultimo('03'), null);
        $this->assertStringContainsString('listID="0101"', $this->xml($this->ultimo('03')));

        $this->facturar([$servicio], 1000.00, ['tipo_comprobante_codigo' => '00', 'cliente_id' => null])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertDetraccion($this->ultimo('00'), null);

        // ni forzándola a mano
        foreach (['03' => $persona->id, '00' => null] as $tipo => $clienteId) {
            $this->facturar([$servicio], 900.00, [
                'tipo_comprobante_codigo' => (string) $tipo, 'cliente_id' => $clienteId,
                'detraccion' => ['aplicar' => true, 'codigo' => '019', 'porcentaje' => 10],
            ])->assertSessionHas('error', fn ($m) => str_contains($m, 'solo aplica a facturas'));
        }
        $this->assertSame(2, $this->ventas());
    }

    public function test_factura_mixta_detrae_sobre_el_total(): void
    {
        $arena = $this->producto(1000.00, '009', 10);
        $cemento = $this->producto(500.00);

        // 10 % sobre el total de la factura (1500), no solo sobre la línea con código
        $this->facturar([$arena, $cemento], 1350.00)->assertSessionHasNoErrors()->assertSessionHas('success');

        $factura = $this->ultimo();
        $this->assertEqualsWithDelta(1500.00, (float) $factura->total, 0.001);
        $this->assertDetraccion($factura, '009', 10, 150.00);

        // varias líneas con el mismo código y distinto porcentaje: se usa el mayor
        $piedra = $this->producto(1000.00, '009', 12);
        $this->facturar([$arena, $piedra], 1760.00)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertDetraccion($this->ultimo(), '009', 12, 240.00);
    }

    public function test_dos_codigos_en_una_factura_se_rechaza(): void
    {
        $alquiler = $this->producto(1000.00, '019', 10);
        $servicio = $this->producto(1000.00, '022', 12);

        $this->facturar([$alquiler, $servicio], 2000.00)
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'dos tipos de detracción (019 y 022)') && str_contains($m, 'sepáralos en dos facturas'));

        $this->assertSame(0, $this->ventas());
    }

    public function test_dos_codigos_en_una_factura_que_no_llega_al_minimo_se_cobra_normal(): void
    {
        $alquiler = $this->producto(60.00, '019', 10);
        $servicio = $this->producto(40.00, '022', 12);

        // S/ 100 con dos tipos: ninguno supera su mínimo, así que no hay detracción ni nada que elegir
        $this->facturar([$alquiler, $servicio], 100.00)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'registrada por S/ 100.00'))
            ->assertSessionHas('venta', fn ($v) => ! array_key_exists('detraccion', $v) && ! array_key_exists('a_cobrar', $v));
        $this->assertDetraccion($this->ultimo(), null);
        $this->assertStringContainsString('listID="0101"', $this->xml($this->ultimo()));

        // tampoco le exige permiso al vendedor, ni aunque el POS envíe "sin detracción": no es un ajuste
        $vendedor = $this->usuarioConCaja('vendedor');
        $this->facturar([$alquiler, $servicio], 100.00, [], $vendedor)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->facturar([$alquiler, $servicio], 100.00, ['detraccion' => ['aplicar' => false]], $vendedor)
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame(3, $this->ventas());
        $this->assertNull($this->auditoria('venta.detraccion_ajustada'));

        // en el límite: S/ 700.00 exactos con dos tipos tampoco; por encima sí hay que elegir
        $justoA = $this->producto(300.00, '019', 10);
        $justoB = $this->producto(400.00, '022', 12);
        $this->facturar([$justoA, $justoB], 700.00)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertDetraccion($this->ultimo(), null);

        $pasa = $this->producto(400.01, '022', 12);
        $this->facturar([$justoA, $pasa], 700.01)
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'dos tipos de detracción (019 y 022)'));
        $this->assertSame(4, $this->ventas());
    }

    public function test_porcentaje_que_deja_el_neto_en_cero_o_negativo_se_rechaza(): void
    {
        // S/ 700.60 al 100 %: la detracción se redondea a S/ 701, más que el total
        $justo = $this->producto(700.60);
        $forzar = fn (float $porcentaje) => ['detraccion' => ['aplicar' => true, 'codigo' => '037', 'porcentaje' => $porcentaje]];

        $this->facturar([$justo], 0, ['es_credito' => true, 'pagos' => [], ...$forzar(100)])
            ->assertSessionHas('error', 'Con ese porcentaje la detracción iguala o supera el total de la factura.');
        $this->facturar([$justo], 0.01, $forzar(100))
            ->assertSessionHas('error', 'Con ese porcentaje la detracción iguala o supera el total de la factura.');

        // exactamente igual al total (S/ 1000 al 100 %): tampoco, el negocio no cobraría nada
        $redondo = $this->producto(1000.00);
        $this->facturar([$redondo], 0, ['es_credito' => true, 'pagos' => [], ...$forzar(100)])
            ->assertSessionHas('error', 'Con ese porcentaje la detracción iguala o supera el total de la factura.');

        $this->assertSame(0, $this->ventas());
        $this->assertSame(0, CuentaPorCobrar::where('empresa_id', $this->empresa->id)->count());

        // un porcentaje alto que deja algo por cobrar sí pasa (99 % de 1000 → detracción 990, neto 10)
        $this->facturar([$redondo], 10.00, $forzar(99))->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertDetraccion($this->ultimo(), '037', 99, 990.00);
    }

    /** Pedido de una unidad de $producto para el cliente con RUC, con un adelanto en efectivo. */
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

    public function test_pedido_con_adelanto_mayor_que_el_neto_explica_por_que_no_se_entrega(): void
    {
        // pedido de S/ 1000 pagado completo por adelantado; como factura al 10 % el cliente solo debía pagar 900
        $alquiler = $this->producto(1000.00, '019', 10);
        $pedido = $this->pedidoConAdelanto($alquiler, 1000.00);
        $entrega = ['pedido_id' => $pedido->id, 'pagos' => []];
        $esperado = 'El adelanto de este pedido (S/ 1,000.00) es mayor que lo que el cliente te paga con la detracción (S/ 900.00). '
            .'Para entregarlo, emite una boleta o quita la detracción de esta factura.';

        $this->facturar([$alquiler], 0, $entrega)->assertSessionHas('error', $esperado);
        // tampoco "cuadrando" con un pago: el mensaje sigue siendo el del adelanto, no el de los pagos
        $this->facturar([$alquiler], 100.00, ['pedido_id' => $pedido->id])->assertSessionHas('error', $esperado);
        $this->assertSame(0, $this->ventas());
        $this->assertSame('pendiente', $pedido->fresh()->estado);

        // las dos salidas que da el mensaje: quitar la detracción de la factura…
        $this->facturar([$alquiler], 0, [...$entrega, 'detraccion' => ['aplicar' => false]])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertDetraccion($this->ultimo(), null);
        $this->assertSame('entregado', $pedido->fresh()->estado);

        // …o emitir una boleta (no lleva detracción)
        $otro = $this->pedidoConAdelanto($alquiler, 1000.00);
        $this->facturar([$alquiler], 0, ['pedido_id' => $otro->id, 'pagos' => [], 'tipo_comprobante_codigo' => '03'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('entregado', $otro->fresh()->estado);
    }

    public function test_pedido_con_adelanto_menor_que_el_neto_cobra_el_resto(): void
    {
        // S/ 1000 al 10 %: neto 900; con S/ 300 de adelanto hoy entran 600
        $alquiler = $this->producto(1000.00, '019', 10);
        $pedido = $this->pedidoConAdelanto($alquiler, 300.00);

        // cobrar el saldo sin contar la detracción (700) no cuadra: se explica el neto
        $this->facturar([$alquiler], 700.00, ['pedido_id' => $pedido->id])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'lleva detracción') && str_contains($m, 'S/ 900.00') && str_contains($m, 'S/ 100.00'));

        $this->facturar([$alquiler], 600.00, ['pedido_id' => $pedido->id])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($m) => str_contains($m, "Pedido {$pedido->codigo()} entregado"));

        $factura = $this->ultimo();
        $this->assertDetraccion($factura, '019', 10, 100.00);
        $this->assertEqualsWithDelta(900.00, (float) Pago::where('comprobante_id', $factura->id)->sum('monto'), 0.001);
    }

    public function test_errores_de_pago_que_no_son_de_la_detraccion_conservan_su_mensaje(): void
    {
        // adelanto mayor que el TOTAL de la venta (el pedido se entrega con menos de lo pedido): no es por la detracción
        $caro = $this->producto(2000.00, '019', 10);
        $barato = $this->producto(1000.00, '019', 10);
        $pedido = $this->pedidoConAdelanto($caro, 2000.00);

        $this->facturar([$barato], 0, ['pedido_id' => $pedido->id, 'pagos' => []])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'El adelanto del pedido (S/ 2,000.00) supera el total de la venta')
                && ! str_contains($m, 'lleva detracción') && ! str_contains($m, 'emite una boleta'));
        $this->assertSame(0, $this->ventas());
    }

    public function test_ajuste_manual_quitar(): void
    {
        $servicio = $this->producto(1000.00, '019', 10);

        $this->facturar([$servicio], 1000.00, ['detraccion' => ['aplicar' => false]])
            ->assertSessionHasNoErrors()->assertSessionHas('success')
            ->assertSessionHas('venta', fn ($v) => ! array_key_exists('detraccion', $v));

        $factura = $this->ultimo();
        $this->assertDetraccion($factura, null);
        $this->assertEqualsWithDelta(1000.00, (float) Pago::where('comprobante_id', $factura->id)->sum('monto'), 0.001);
        $this->assertStringContainsString('listID="0101"', $this->xml($factura));

        $constancia = $this->auditoria('venta.detraccion_ajustada');
        $this->assertNotNull($constancia);
        $this->assertSame($factura->id, $constancia->entidad_id);
        $this->assertSame('019', $constancia->detalle['antes']['codigo']);
        $this->assertNull($constancia->detalle['despues']);
    }

    public function test_ajuste_manual_cambiar_codigo_y_porcentaje(): void
    {
        // ningún producto tiene código: el cajero la agrega al cobrar
        $consultoria = $this->producto(1000.00);

        $this->facturar([$consultoria], 880.00, ['detraccion' => ['aplicar' => true, 'codigo' => '037', 'porcentaje' => 12]])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertDetraccion($this->ultimo(), '037', 12, 120.00);

        $constancia = $this->auditoria('venta.detraccion_ajustada');
        $this->assertNull($constancia->detalle['antes']);
        $this->assertSame('037', $constancia->detalle['despues']['codigo']);
        $this->assertEqualsWithDelta(120.00, $constancia->detalle['despues']['monto'], 0.001);

        // producto con 019 al 10 %: se cambia a 022 con un porcentaje propio (los montos los calcula el servidor)
        $alquiler = $this->producto(2000.00, '019', 10);
        $this->facturar([$alquiler], 1830.00, ['detraccion' => ['aplicar' => true, 'codigo' => '022', 'porcentaje' => 8.5, 'monto' => 1]])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertDetraccion($this->ultimo(), '022', 8.5, 170.00);
        $this->assertSame('019', $this->auditoria('venta.detraccion_ajustada')->detalle['antes']['codigo']);

        // lo que no se acepta: código fuera del catálogo o no disponible, porcentaje fuera de rango, total que no supera el mínimo
        $this->facturar([$alquiler], 1800.00, ['detraccion' => ['aplicar' => true, 'codigo' => '027', 'porcentaje' => 4]])
            ->assertSessionHasErrors('detraccion.codigo');
        $this->facturar([$alquiler], 1800.00, ['detraccion' => ['aplicar' => true, 'codigo' => '019', 'porcentaje' => 0]])
            ->assertSessionHasErrors('detraccion.porcentaje');
        $this->facturar([$alquiler], 1800.00, ['detraccion' => ['aplicar' => true, 'codigo' => '019']])
            ->assertSessionHasErrors('detraccion.porcentaje');

        $barato = $this->producto(500.00);
        $this->facturar([$barato], 450.00, ['detraccion' => ['aplicar' => true, 'codigo' => '019', 'porcentaje' => 10]])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'más de S/ 700.00'));

        $this->assertSame(2, $this->ventas());
    }

    public function test_ajuste_manual_sin_permiso_se_rechaza(): void
    {
        $this->assertTrue(Permisos::tiene('admin', 'pos.detraccion'));
        $this->assertTrue(Permisos::tiene('cajero', 'pos.detraccion'));
        $this->assertFalse(Permisos::tiene('vendedor', 'pos.detraccion'));

        $vendedor = $this->usuarioConCaja('vendedor');
        $servicio = $this->producto(1000.00, '019', 10);
        $normal = $this->producto(1000.00);

        // quitarla, cambiarla o agregarla: no puede
        $this->facturar([$servicio], 1000.00, ['detraccion' => ['aplicar' => false]], $vendedor)
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'Tu rol no puede cambiar ni quitar la detracción'));
        $this->facturar([$servicio], 880.00, ['detraccion' => ['aplicar' => true, 'codigo' => '022', 'porcentaje' => 12]], $vendedor)
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'Tu rol no puede'));
        $this->facturar([$normal], 900.00, ['detraccion' => ['aplicar' => true, 'codigo' => '019', 'porcentaje' => 10]], $vendedor)
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'Tu rol no puede'));
        $this->assertSame(0, $this->ventas());

        // la automática sí la vende (cobra el neto), y repetir lo que ya sale solo no es un ajuste
        $this->facturar([$servicio], 900.00, [], $vendedor)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->facturar([$servicio], 900.00, ['detraccion' => ['aplicar' => true, 'codigo' => '019', 'porcentaje' => 10]], $vendedor)
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertDetraccion($this->ultimo(), '019', 10, 100.00);
        $this->assertNull($this->auditoria('venta.detraccion_ajustada'));

        // el POS le dice a cada uno si puede ajustar
        $this->actingAs($vendedor)->get('/pos')->assertInertia(fn (Assert $p) => $p->where('detraccion.puedeAjustar', false)->etc());
        $this->actingAs($this->admin)->get('/pos')->assertInertia(fn (Assert $p) => $p->where('detraccion.puedeAjustar', true)->etc());
    }

    public function test_ajuste_manual_resuelve_dos_codigos(): void
    {
        $alquiler = $this->producto(1000.00, '019', 10);
        $servicio = $this->producto(1000.00, '022', 12);

        $this->facturar([$alquiler, $servicio], 1760.00, ['detraccion' => ['aplicar' => true, 'codigo' => '022', 'porcentaje' => 12]])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertDetraccion($this->ultimo(), '022', 12, 240.00);
        $this->assertNotNull($this->auditoria('venta.detraccion_ajustada'));

        // también se puede resolver quitándola
        $this->facturar([$alquiler, $servicio], 2000.00, ['detraccion' => ['aplicar' => false]])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertDetraccion($this->ultimo(), null);
    }

    public function test_sin_cuenta_del_banco_de_la_nacion_no_se_emite(): void
    {
        $this->activarDetraccion(true, null);
        $servicio = $this->producto(1000.00, '019', 10);

        $this->facturar([$servicio], 900.00)
            ->assertSessionHas('error', 'Configura tu cuenta de detracciones del Banco de la Nación en Configuración → Empresa.');
        $this->assertSame(0, $this->ventas());

        // una venta que no lleva detracción no la necesita
        $this->facturar([$this->producto(100.00)], 100.00)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->actingAs($this->admin)->get('/pos')->assertInertia(fn (Assert $p) => $p
            ->where('detraccion.activo', true)->where('detraccion.cuenta', null)->etc());
    }

    public function test_credito_con_abono_inicial_deja_cuenta_por_el_neto_menos_abono(): void
    {
        $servicio = $this->producto(3250.00, '022', 12);
        // línea de crédito de S/ 2100: alcanza para el saldo neto (2000) y no alcanzaría si se midiera sobre el total (2390)
        $this->cliente->update(['limite_credito' => 2100]);
        $credito = ['es_credito' => true, 'pagos' => []];

        // un abono que cubre el neto ya no es una venta al crédito
        $this->facturar([$servicio], 0, [...$credito, 'abono' => ['medio_pago_codigo' => 'efectivo', 'monto' => 2860.00, 'referencia' => null]])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'El abono cubre el total'));

        $this->facturar([$servicio], 0, [...$credito, 'abono' => ['medio_pago_codigo' => 'efectivo', 'monto' => 860.00, 'referencia' => null]])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('venta', fn ($v) => abs($v['saldo'] - 2000) < 0.001 && abs($v['abono'] - 860) < 0.001 && abs($v['a_cobrar'] - 2860) < 0.001);

        $factura = $this->ultimo();
        $this->assertDetraccion($factura, '022', 12, 390.00);

        $cuenta = CuentaPorCobrar::where('comprobante_id', $factura->id)->firstOrFail();
        $this->assertEqualsWithDelta(2860.00, (float) $cuenta->monto_total, 0.001);
        $this->assertEqualsWithDelta(860.00, (float) $cuenta->monto_pagado, 0.001);
        $this->assertSame('parcial', $cuenta->estado);
        $this->assertEqualsWithDelta(860.00, (float) Cobro::where('cuenta_id', $cuenta->id)->sum('monto'), 0.001);

        // la cuota del XML es lo que queda fiado: neto menos abono
        $this->assertStringContainsString('<cbc:Amount currencyID="PEN">2000.00</cbc:Amount>', $this->xml($factura));

        // y se termina de cobrar por ese saldo, no por el total
        $this->actingAs($this->admin)->post("/cuentas-por-cobrar/{$cuenta->id}/cobrar", ['monto' => 2000.01, 'medio_pago_codigo' => 'efectivo'])
            ->assertSessionHasErrors('monto');
        $this->actingAs($this->admin)->post("/cuentas-por-cobrar/{$cuenta->id}/cobrar", ['monto' => 2000, 'medio_pago_codigo' => 'efectivo'])
            ->assertSessionHas('success', 'Cobro registrado. ¡Cuenta saldada!');
    }

    public function test_nota_de_credito_total_no_devuelve_la_detraccion(): void
    {
        $servicio = $this->producto(3250.00, '022', 12);
        $this->facturar([$servicio], 2860.00)->assertSessionHas('success');
        $factura = $this->ultimo();
        $this->assertSame('aceptado', ComprobanteSunat::find($factura->id)->estado);

        $this->actingAs($this->admin)->post("/comprobantes/{$factura->id}/nota-credito", ['motivo' => '06'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        // la nota es por el total del comprobante, pero de caja solo sale lo que el negocio cobró
        $nota = $this->ultimo('07');
        $this->assertEqualsWithDelta(3250.00, (float) $nota->total, 0.001);
        $this->assertDetraccion($nota, null);

        $egreso = MovimientoCaja::where('empresa_id', $this->empresa->id)->where('tipo', 'egreso')->firstOrFail();
        $this->assertEqualsWithDelta(2860.00, (float) $egreso->monto, 0.001);

        $constancia = $this->auditoria('nota_credito.emitida');
        $this->assertEqualsWithDelta(2860.00, $constancia->detalle['devuelto'], 0.001);
        $this->assertEqualsWithDelta(390.00, $constancia->detalle['detraccion_no_devuelta'], 0.001);

        // el XML de la nota no lleva detracción
        $this->assertInstanceOf(Note::class, $this->enviador->ultimoInvoice);
        $xmlNota = (new NoteBuilder)->build($this->enviador->ultimoInvoice);
        $this->assertStringNotContainsString('Detraccion', $xmlNota);
        $this->assertStringNotContainsString('2006', $xmlNota);
    }

    public function test_nota_de_credito_parcial_devuelve_en_proporcion(): void
    {
        // 4 unidades de S/ 1000 al 10 %: total 4000, detracción 400, deuda 3600
        $bien = $this->producto(1000.00, '009', 10);
        $this->facturar([[$bien, 4]], 0, ['es_credito' => true, 'pagos' => []])->assertSessionHasNoErrors()->assertSessionHas('success');

        $factura = $this->ultimo();
        $cuenta = CuentaPorCobrar::where('comprobante_id', $factura->id)->firstOrFail();
        $this->assertEqualsWithDelta(3600.00, (float) $cuenta->monto_total, 0.001);
        $detalleId = $factura->detalles()->value('id');

        // se devuelve 1 unidad (S/ 1000): la deuda baja 900, la proporción que el negocio iba a cobrar
        $this->actingAs($this->admin)->post("/comprobantes/{$factura->id}/nota-credito", [
            'motivo' => '07', 'items' => [['detalle_id' => $detalleId, 'cantidad' => 1]],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertEqualsWithDelta(1000.00, (float) $this->ultimo('07')->total, 0.001);
        $this->assertEqualsWithDelta(2700.00, (float) $cuenta->fresh()->monto_total, 0.001);
        $this->assertSame(0, MovimientoCaja::where('empresa_id', $this->empresa->id)->where('tipo', 'egreso')->count());

        // el resto: la deuda queda en cero, sin que salga dinero de caja
        $this->actingAs($this->admin)->post("/comprobantes/{$factura->id}/nota-credito", [
            'motivo' => '07', 'items' => [['detalle_id' => $detalleId, 'cantidad' => 3]],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertEqualsWithDelta(0.00, (float) $cuenta->fresh()->monto_total, 0.001);
        $this->assertSame('pagado', $cuenta->fresh()->estado);
        $this->assertSame(0, MovimientoCaja::where('empresa_id', $this->empresa->id)->where('tipo', 'egreso')->count());
    }

    public function test_convertir_nota_de_venta_a_factura_con_detraccion_se_bloquea(): void
    {
        $servicio = $this->producto(1000.00, '019', 10);
        $persona = $this->crearCliente();

        // nota de venta: se cobró completa
        $this->facturar([$servicio], 1000.00, ['tipo_comprobante_codigo' => '00', 'cliente_id' => null])->assertSessionHas('success');
        $nota = $this->ultimo('00');

        $this->actingAs($this->admin)->post("/comprobantes/{$nota->id}/convertir", ['tipo' => '01', 'cliente_id' => $this->cliente->id])
            ->assertSessionHas('error', 'Esta venta quedaría con detracción y ya está registrada por su total. Anúlala y emite la factura desde el POS.');
        $this->assertSame('00', $nota->fresh()->tipo_comprobante_codigo);

        // a boleta sí: la boleta no lleva detracción
        $this->actingAs($this->admin)->post("/comprobantes/{$nota->id}/convertir", ['tipo' => '03', 'cliente_id' => $persona->id])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('03', $nota->fresh()->tipo_comprobante_codigo);

        // una nota de venta que como factura no llevaría detracción se convierte como siempre
        $this->facturar([$this->producto(1000.00)], 1000.00, ['tipo_comprobante_codigo' => '00', 'cliente_id' => null])->assertSessionHas('success');
        $otra = $this->ultimo('00');
        $this->actingAs($this->admin)->post("/comprobantes/{$otra->id}/convertir", ['tipo' => '01', 'cliente_id' => $this->cliente->id])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertDetraccion($otra->fresh(), null);
    }

    public function test_registrar_constancia_respeta_permiso_empresa_y_sucursal(): void
    {
        $servicio = $this->producto(1000.00, '019', 10);
        $this->facturar([$servicio], 900.00)->assertSessionHas('success');
        $factura = $this->ultimo();
        $ruta = "/comprobantes/{$factura->id}/detraccion";
        $datos = ['constancia' => '123456789', 'fecha_pago' => now()->toDateString()];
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

        $this->assertNull($factura->fresh()->detraccion_constancia);

        // datos incompletos o una fecha futura
        $this->actingAs($this->admin)->post($ruta, ['constancia' => '', 'fecha_pago' => now()->toDateString()])->assertSessionHasErrors('constancia');
        $this->actingAs($this->admin)->post($ruta, ['constancia' => str_repeat('9', 31), 'fecha_pago' => now()->toDateString()])->assertSessionHasErrors('constancia');
        $this->actingAs($this->admin)->post($ruta, ['constancia' => '123', 'fecha_pago' => now()->addDay()->toDateString()])->assertSessionHasErrors('fecha_pago');

        // un cajero de la sucursal la registra
        $cajero = $this->crearUsuario('cajero', 'caj'.random_int(10000, 99999).'@test.local');
        $this->actingAs($cajero)->post($ruta, $datos)->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'registrada'));

        $factura->refresh();
        $this->assertSame('123456789', $factura->detraccion_constancia);
        $this->assertSame(now()->toDateString(), $factura->detraccion_fecha_pago->toDateString());
        $this->assertSame('depositada', $factura->detraccionEstado());
        $this->assertNull($this->auditoria('comprobante.detraccion_constancia')->detalle['antes']);

        // se puede corregir, y no mueve caja
        $ayer = now()->subDay()->toDateString();
        $this->actingAs($this->admin)->post($ruta, ['constancia' => '987654321', 'fecha_pago' => $ayer])
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'corregida'));
        $this->assertSame('987654321', $factura->fresh()->detraccion_constancia);
        $this->assertSame('123456789', $this->auditoria('comprobante.detraccion_constancia')->detalle['antes']['constancia']);
        $this->assertEqualsWithDelta($pagosAntes, (float) Pago::where('comprobante_id', $factura->id)->sum('monto'), 0.001);
        $this->assertSame(0, MovimientoCaja::where('empresa_id', $this->empresa->id)->count());

        $this->actingAs($this->admin)->get('/comprobantes')->assertInertia(fn (Assert $p) => $p
            ->where('comprobantes.data.0.detraccion_estado', 'depositada')
            ->where('comprobantes.data.0.detraccion_constancia', '987654321')
            ->etc());

        // un comprobante sin detracción no admite constancia
        $this->facturar([$this->producto(100.00)], 100.00)->assertSessionHas('success');
        $this->actingAs($this->admin)->post("/comprobantes/{$this->ultimo()->id}/detraccion", $datos)
            ->assertSessionHas('error', 'Este comprobante no lleva detracción.');
    }

    public function test_anular_factura_con_detraccion(): void
    {
        $servicio = $this->producto(3250.00, '022', 12);
        $this->enviador->respuestaBaja = new RespuestaSunat(aceptado: false, codigo: '98', mensaje: 'En proceso', ticket: 'T-1', enProceso: true);
        $this->enviador->respuestaTicket = new RespuestaSunat(aceptado: true, codigo: '0', mensaje: 'Baja aceptada', ticket: 'T-1');

        // al contado, con la constancia ya registrada
        $this->facturar([$servicio], 2860.00)->assertSessionHas('success');
        $contado = $this->ultimo();
        $this->actingAs($this->admin)->post("/comprobantes/{$contado->id}/detraccion", ['constancia' => '555', 'fecha_pago' => now()->toDateString()])
            ->assertSessionHas('success');
        $stockAntes = $this->stockDe($servicio);

        $this->actingAs($this->admin)->post("/comprobantes/{$contado->id}/anular", ['motivo' => 'error de digitación'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $contado->refresh();
        $this->assertSame('anulado', $contado->estado);
        $this->assertSame(0, Pago::where('comprobante_id', $contado->id)->count());
        $this->assertSame($stockAntes + 1, $this->stockDe($servicio));
        // los datos de la detracción quedan como constancia de lo emitido
        $this->assertSame('022', $contado->detraccion_codigo);
        $this->assertSame('555', $contado->detraccion_constancia);

        // al crédito con abono: se van la deuda y el abono
        $this->facturar([$servicio], 0, ['es_credito' => true, 'pagos' => [], 'abono' => ['medio_pago_codigo' => 'efectivo', 'monto' => 860.00, 'referencia' => null]])
            ->assertSessionHas('success');
        $credito = $this->ultimo();
        $cuentaId = CuentaPorCobrar::where('comprobante_id', $credito->id)->value('id');

        $this->actingAs($this->admin)->post("/comprobantes/{$credito->id}/anular", ['motivo' => 'error de digitación'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame('anulado', $credito->fresh()->estado);
        $this->assertNull(CuentaPorCobrar::find($cuentaId));
        $this->assertSame(0, Cobro::where('cuenta_id', $cuentaId)->count());

        // una factura anulada ya no admite constancia
        $this->actingAs($this->admin)->post("/comprobantes/{$credito->id}/detraccion", ['constancia' => '777', 'fecha_pago' => now()->toDateString()])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'anulado'));
    }

    private function payloadProducto(array $extra = []): array
    {
        $unidad = UnidadMedida::query()->value('codigo');

        return [
            'codigo_interno' => 'DET-'.random_int(100000, 999999),
            'nombre' => 'Alquiler de laptop',
            'categoria_id' => null,
            'marca_id' => null,
            'unidad_base_codigo' => $unidad,
            'tipo_afectacion_codigo' => TipoAfectacionIgv::where('afecto', true)->value('codigo'),
            'permite_fraccion' => false,
            'controla_lote' => false,
            'controla_stock' => false,
            'stock_minimo' => 0,
            'activo' => true,
            'presentaciones' => [[
                'id' => null, 'nombre' => 'Unidad', 'unidad_codigo' => $unidad, 'factor_conversion' => 1, 'precio_venta' => 1500,
                'precio_mayorista' => null, 'cantidad_mayorista' => null, 'codigo_barras' => null, 'es_default' => true,
            ]],
            ...$extra,
        ];
    }

    public function test_producto_guarda_codigo_y_porcentaje_solo_con_la_opcion(): void
    {
        // con código y sin porcentaje: se guarda el sugerido del catálogo
        $this->actingAs($this->admin)->post('/productos', $this->payloadProducto(['detraccion_codigo' => '019', 'detraccion_porcentaje' => null]))
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $producto = Producto::where('empresa_id', $this->empresa->id)->where('nombre', 'Alquiler de laptop')->firstOrFail();
        $this->assertSame('019', $producto->detraccion_codigo);
        $this->assertEqualsWithDelta(10.00, (float) $producto->detraccion_porcentaje, 0.001);

        $editar = function (array $extra) use ($producto) {
            $payload = $this->payloadProducto(['codigo_interno' => $producto->codigo_interno, ...$extra]);
            $payload['presentaciones'][0]['id'] = $producto->presentaciones()->value('id');

            return $this->actingAs($this->admin)->put("/productos/{$producto->id}", $payload);
        };

        // porcentaje propio
        $editar(['detraccion_codigo' => '022', 'detraccion_porcentaje' => 8.5])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('022', $producto->fresh()->detraccion_codigo);
        $this->assertEqualsWithDelta(8.50, (float) $producto->fresh()->detraccion_porcentaje, 0.001);

        // códigos fuera de esta entrega y porcentajes fuera de rango no se aceptan
        $editar(['detraccion_codigo' => '027', 'detraccion_porcentaje' => 4])->assertSessionHasErrors('detraccion_codigo');
        $editar(['detraccion_codigo' => '019', 'detraccion_porcentaje' => 0])->assertSessionHasErrors('detraccion_porcentaje');
        $editar(['detraccion_codigo' => '019', 'detraccion_porcentaje' => 100.01])->assertSessionHasErrors('detraccion_porcentaje');
        $this->assertSame('022', $producto->fresh()->detraccion_codigo);

        // un formulario que no manda el campo no toca lo guardado
        $editar(['nombre' => 'Alquiler de laptop'])->assertSessionHas('success');
        $this->assertSame('022', $producto->fresh()->detraccion_codigo);

        // la pantalla recibe el catálogo y los campos del producto; el POS, lo que usará la venta
        $this->actingAs($this->admin)->get('/productos')->assertInertia(fn (Assert $p) => $p
            ->where('catalogos.detracciones', fn ($d) => count($d) === 24 && collect($d)->firstWhere('codigo', '019')['nombre'] === 'Arrendamiento de bienes muebles')
            ->where('productos.data', fn ($lista) => collect($lista)->firstWhere('id', $producto->id)['detraccion_codigo'] === '022')
            ->etc());
        $this->actingAs($this->admin)->get('/pos')->assertInertia(fn (Assert $p) => $p
            ->where('detraccion.activo', true)
            ->where('detraccion.cuenta', self::CUENTA)
            ->where('detraccion.catalogo', fn ($c) => count($c) === 24 && collect($c)->pluck('codigo')->intersect(['001', '003', '004', '016', '017', '026', '027', '028'])->isEmpty())
            ->where('productos', fn ($lista) => ($fila = collect($lista)->firstWhere('id', $producto->id))['detraccion_codigo'] === '022' && abs($fila['detraccion_porcentaje'] - 8.5) < 0.001)
            ->etc());

        // "Sin detracción": se quitan código y porcentaje
        $editar(['detraccion_codigo' => null, 'detraccion_porcentaje' => 8.5])->assertSessionHas('success');
        $this->assertNull($producto->fresh()->detraccion_codigo);
        $this->assertNull($producto->fresh()->detraccion_porcentaje);

        // --- sin la opción: lo que llegue se ignora y lo guardado se conserva ---
        $producto->fresh()->update(['detraccion_codigo' => '019', 'detraccion_porcentaje' => 10]);
        $this->activarDetraccion(false);

        $editar(['detraccion_codigo' => '022', 'detraccion_porcentaje' => 12])->assertSessionHasNoErrors()->assertSessionHas('success');
        $editar(['detraccion_codigo' => 'XYZ', 'detraccion_porcentaje' => 500])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('019', $producto->fresh()->detraccion_codigo);

        $this->actingAs($this->admin)->post('/productos', $this->payloadProducto(['nombre' => 'Sin opción', 'detraccion_codigo' => '019', 'detraccion_porcentaje' => 10]))
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertNull(Producto::where('empresa_id', $this->empresa->id)->where('nombre', 'Sin opción')->firstOrFail()->detraccion_codigo);

        $this->actingAs($this->admin)->get('/productos')->assertInertia(fn (Assert $p) => $p
            ->missing('catalogos.detracciones')
            ->where('productos.data', fn ($lista) => collect($lista)->every(fn ($fila) => ! array_key_exists('detraccion_codigo', $fila) && ! array_key_exists('detraccion_porcentaje', $fila)))
            ->etc());
    }

    public function test_modelo_con_variantes_lleva_la_detraccion_a_todas_sus_variantes(): void
    {
        $this->empresa->update(['variantes_activo' => true]);
        $this->admin->unsetRelation('empresa');

        $datos = fn (array $extra = []) => [
            'nombre' => 'Andamio',
            'categoria_id' => null,
            'marca_id' => null,
            'unidad_base_codigo' => 'NIU',
            'tipo_afectacion_codigo' => TipoAfectacionIgv::where('afecto', true)->value('codigo'),
            'precio_base' => 900,
            'costo' => null,
            'atributos' => [['nombre' => 'Tamaño', 'valores' => ['Chico', 'Grande']]],
            'variantes' => [],
            ...$extra,
        ];

        $this->actingAs($this->admin)->post('/productos/modelos', $datos(['detraccion_codigo' => '019', 'detraccion_porcentaje' => null]))
            ->assertSessionHasNoErrors()->assertRedirect();
        $grupo = ProductoGrupo::where('empresa_id', $this->empresa->id)->firstOrFail();

        $codigos = fn () => $grupo->variantes()->get()->map(fn (Producto $p) => [$p->detraccion_codigo, $p->detraccion_porcentaje !== null ? (float) $p->detraccion_porcentaje : null])->all();
        $this->assertSame([['019', 10.0], ['019', 10.0]], $codigos());

        $this->actingAs($this->admin)->get("/productos/modelos/{$grupo->id}/editar")->assertInertia(fn (Assert $p) => $p
            ->where('modelo.detraccion_codigo', '019')
            ->where('modelo.detraccion_porcentaje', fn ($v) => abs($v - 10) < 0.001)
            ->has('catalogos.detracciones', 24)
            ->etc());

        // una pantalla que no manda el campo no lo toca, y la variante nueva nace como las demás
        $this->actingAs($this->admin)->put("/productos/modelos/{$grupo->id}", $datos(['atributos' => [['nombre' => 'Tamaño', 'valores' => ['Chico', 'Grande', 'Extra']]]]))
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame([['019', 10.0], ['019', 10.0], ['019', 10.0]], $codigos());

        // cambiarla o quitarla vale para todas
        $this->actingAs($this->admin)->put("/productos/modelos/{$grupo->id}", $datos(['atributos' => [['nombre' => 'Tamaño', 'valores' => ['Chico', 'Grande', 'Extra']]], 'detraccion_codigo' => '022', 'detraccion_porcentaje' => 8]))
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame([['022', 8.0], ['022', 8.0], ['022', 8.0]], $codigos());

        $this->actingAs($this->admin)->put("/productos/modelos/{$grupo->id}", $datos(['atributos' => [['nombre' => 'Tamaño', 'valores' => ['Chico', 'Grande', 'Extra']]], 'detraccion_codigo' => '027']))
            ->assertSessionHasErrors('detraccion_codigo');

        // sin la opción lo que llegue se ignora
        $this->activarDetraccion(false);
        $this->actingAs($this->admin)->put("/productos/modelos/{$grupo->id}", $datos(['atributos' => [['nombre' => 'Tamaño', 'valores' => ['Chico', 'Grande', 'Extra']]], 'detraccion_codigo' => null]))
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame([['022', 8.0], ['022', 8.0], ['022', 8.0]], $codigos());
        $this->actingAs($this->admin)->get("/productos/modelos/{$grupo->id}/editar")->assertInertia(fn (Assert $p) => $p
            ->missing('modelo.detraccion_codigo')->missing('catalogos.detracciones')->etc());
    }

    public function test_documentos_y_excel_reciben_los_datos_de_la_detraccion(): void
    {
        $servicio = $this->producto(3250.00, '022', 12);
        $this->facturar([$servicio], 2860.00)->assertSessionHas('success');
        $factura = $this->ultimo();
        $this->facturar([$this->producto(100.00)], 100.00)->assertSessionHas('success');
        $sinDetraccion = $this->ultimo();

        // el ticket (misma variable que recibe el A4) trae el bloque de la detracción y el neto a pagar
        $esperado = [
            'leyenda' => 'Operación sujeta al Sistema de Pago de Obligaciones Tributarias con el Gobierno Central',
            'codigo' => '022',
            'nombre' => '022 Otros servicios empresariales',
            'porcentaje' => 12.0,
            'monto' => 390.0,
            'monto_moneda' => 390.0,
            'cuenta' => self::CUENTA,
            'medio_pago' => '001 Depósito en cuenta',
            'neto' => 2860.0,
            'constancia' => null,
            'fecha_pago' => null,
        ];
        $this->actingAs($this->admin)->get("/comprobantes/{$factura->id}/ticket?formato=html")->assertOk()->assertViewHas('detraccion', $esperado);
        $this->assertSame($esperado, app(ComprobantePdfService::class)->detraccion($factura->fresh()));

        $this->actingAs($this->admin)->get("/comprobantes/{$sinDetraccion->id}/ticket?formato=html")->assertOk()->assertViewHas('detraccion', null);
        $this->assertNull(app(ComprobantePdfService::class)->detraccion($sinDetraccion->fresh()));

        // Excel de comprobantes: cinco columnas más, vacías en el que no lleva detracción
        $filas = $this->filasDe($this->abrirExcel($this->actingAs($this->admin)->get('/comprobantes/exportar')));
        $cabecera = collect($filas)->first(fn ($f) => in_array('Número', $f, true));
        $this->assertSame(['Detracción', 'Detracción %', 'Detracción S/', 'Constancia', 'Fecha de depósito'], array_slice(array_values(array_filter($cabecera, fn ($c) => $c !== null)), -5));

        $col = array_search('Detracción', $cabecera, true);
        $filaDe = fn (Comprobante $c) => collect($filas)->first(fn ($f) => $f[0] === "{$c->serie}-".str_pad((string) $c->correlativo, 6, '0', STR_PAD_LEFT));
        $this->assertSame('022 Otros servicios empresariales', $filaDe($factura)[$col]);
        $this->assertEqualsWithDelta(12, $filaDe($factura)[$col + 1], 0.001);
        $this->assertEqualsWithDelta(390, $filaDe($factura)[$col + 2], 0.001);
        $this->assertNull($filaDe($sinDetraccion)[$col]);
        $this->assertNull($filaDe($sinDetraccion)[$col + 2]);

        // sin la opción, el Excel no trae esas columnas
        $this->activarDetraccion(false);
        $filas = $this->filasDe($this->abrirExcel($this->actingAs($this->admin)->get('/comprobantes/exportar')));
        $this->assertNotContains('Detracción', collect($filas)->first(fn ($f) => in_array('Número', $f, true)));
    }

    public function test_empresa_sin_flag_ignora_el_codigo_del_producto(): void
    {
        $servicio = $this->producto(1000.00, '019', 10);
        $this->activarDetraccion(false);

        // se vende y se cobra el total, como siempre
        $this->facturar([$servicio], 900.00)->assertSessionHas('error', fn ($m) => str_contains($m, 'no coinciden con el total'));
        $this->facturar([$servicio], 1000.00)->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($m) => ! str_contains($m, 'Detracción'));
        $this->assertDetraccion($this->ultimo(), null);
        $this->assertStringContainsString('listID="0101"', $this->xml($this->ultimo()));

        // y no acepta que se la fuercen
        $this->facturar([$servicio], 900.00, ['detraccion' => ['aplicar' => true, 'codigo' => '019', 'porcentaje' => 10]])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'no tiene activadas las detracciones'));
        // "sin detracción" es justo lo que hace: se acepta sin más
        $this->facturar([$servicio], 1000.00, ['detraccion' => ['aplicar' => false]])->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame(2, $this->ventas());
        $this->assertNull($this->auditoria('venta.detraccion_ajustada'));
    }

    public function test_empresa_no_puede_activar_sin_cuenta(): void
    {
        $this->activarDetraccion(false, null);
        $datos = [
            'razon_social' => $this->empresa->razon_social,
            'regimen_tributario' => 'MYPE',
            'rubro_codigo' => $this->empresa->rubro_codigo,
        ];

        $this->actingAs($this->admin)->put('/empresa', [...$datos, 'detraccion_activo' => true, 'detraccion_cuenta_bn' => ''])
            ->assertSessionHasErrors('detraccion_cuenta_bn');
        $this->actingAs($this->admin)->put('/empresa', [...$datos, 'detraccion_activo' => true])
            ->assertSessionHasErrors('detraccion_cuenta_bn');
        foreach (['1234567', 'ABC-12345678', '00 741 123456', str_repeat('1', 21)] as $mala) {
            $this->actingAs($this->admin)->put('/empresa', [...$datos, 'detraccion_activo' => true, 'detraccion_cuenta_bn' => $mala])
                ->assertSessionHasErrors('detraccion_cuenta_bn');
        }
        $this->assertFalse((bool) $this->empresa->fresh()->detraccion_activo);

        $this->actingAs($this->admin)->put('/empresa', [...$datos, 'detraccion_activo' => true, 'detraccion_cuenta_bn' => self::CUENTA])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertTrue((bool) $this->empresa->fresh()->detraccion_activo);
        $this->assertSame(self::CUENTA, $this->empresa->fresh()->detraccion_cuenta_bn);

        $this->admin->unsetRelation('empresa');
        $this->actingAs($this->admin)->get('/empresa')->assertInertia(fn (Assert $p) => $p
            ->where('empresa.detraccion_activo', true)
            ->where('empresa.detraccion_cuenta_bn', self::CUENTA)
            ->where('auth.user.empresa.detraccion_activo', true)
            ->etc());

        // con la opción encendida no se puede dejar la cuenta vacía
        $this->actingAs($this->admin)->put('/empresa', [...$datos, 'detraccion_activo' => true, 'detraccion_cuenta_bn' => ''])
            ->assertSessionHasErrors('detraccion_cuenta_bn');

        // una pantalla que aún no conoce la opción (no manda los campos) no la apaga ni borra la cuenta
        $this->actingAs($this->admin)->put('/empresa', $datos)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertTrue((bool) $this->empresa->fresh()->detraccion_activo);
        $this->assertSame(self::CUENTA, $this->empresa->fresh()->detraccion_cuenta_bn);

        // apagarla sí se puede, con o sin cuenta
        $this->actingAs($this->admin)->put('/empresa', [...$datos, 'detraccion_activo' => false, 'detraccion_cuenta_bn' => ''])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertFalse((bool) $this->empresa->fresh()->detraccion_activo);
    }

    public function test_idempotencia_con_ajuste(): void
    {
        $servicio = $this->producto(1000.00, '019', 10);
        $clave = (string) Str::uuid();
        $quitar = ['clave' => $clave, 'detraccion' => ['aplicar' => false]];

        $this->facturar([$servicio], 1000.00, $quitar)->assertSessionHas('success', fn ($m) => str_contains($m, 'registrada por'));
        $this->assertSame(1, $this->ventas());

        // el mismo envío repetido (doble clic, recarga) no registra otra venta
        $this->facturar([$servicio], 1000.00, $quitar)->assertSessionHas('success', fn ($m) => str_contains($m, 'ya estaba registrada'));
        $this->assertSame(1, $this->ventas());

        // con la misma clave pero otro ajuste ya es otra venta: no devuelve la anterior
        $this->facturar([$servicio], 900.00, ['clave' => $clave])->assertSessionHas('success', fn ($m) => str_contains($m, 'registrada.'));
        $this->assertSame(2, $this->ventas());
        $this->assertDetraccion($this->ultimo(), '019', 10, 100.00);
    }

    public function test_catalogo_y_calculo(): void
    {
        $this->assertCount(24, Detracciones::disponibles());
        $this->assertTrue(Detracciones::valido('019'));
        $this->assertFalse(Detracciones::valido('027'));
        $this->assertFalse(Detracciones::valido(null));
        $this->assertSame('Arrendamiento de bienes muebles', Detracciones::nombre('019'));
        $this->assertSame('019 Arrendamiento de bienes muebles', Detracciones::etiqueta('019'));
        $this->assertSame(10.0, Detracciones::sugerido('019'));
        $this->assertSame(1.5, Detracciones::sugerido('035'));
        $this->assertSame(700.0, Detracciones::minimo('019'));

        $servicio = app(DetraccionService::class);

        // en dólares: el monto del SPOT va en soles sin decimales y lo descontado del cobro, en dólares al céntimo
        $this->assertSame(
            ['codigo' => '019', 'porcentaje' => 10.0, 'monto' => 131.0, 'monto_moneda' => 38.59],
            $servicio->importes('019', 10.0, 385.86, 3.395, 'USD'),
        );
        // en soles lo descontado es el mismo entero: cobrado + detraído = total
        $this->assertSame(
            ['codigo' => '022', 'porcentaje' => 12.0, 'monto' => 390.0, 'monto_moneda' => 390.0],
            $servicio->importes('022', 12.0, 3250.00, 1, 'PEN'),
        );
        // medio sol exacto sube (1005 × 10 % = 100.5 → 101)
        $this->assertSame(101.0, $servicio->importes('019', 10.0, 1005.00, 1, 'PEN')['monto']);
        $this->assertSame(15.0, $servicio->importes('035', 1.5, 1000.00, 1, 'PEN')['monto']);

        // calcular(): null cuando no aplica
        $lineas = [['producto' => $this->producto(1000.00, '019', 10)]];
        $this->assertNull($servicio->calcular($this->empresa, '03', $lineas, 1000.00, 1, 'PEN', null, $this->admin));
        $this->assertNull($servicio->calcular($this->empresa, '01', $lineas, 700.00, 1, 'PEN', null, $this->admin));
        $this->assertSame(
            ['codigo' => '019', 'porcentaje' => 10.0, 'monto' => 100.0, 'monto_moneda' => 100.0, 'cuenta' => self::CUENTA, 'medio_pago' => '001', 'ajustada' => false],
            $servicio->calcular($this->empresa, '01', $lineas, 1000.00, 1, 'PEN', null, $this->admin),
        );
    }
}
