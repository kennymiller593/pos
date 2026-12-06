<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Comprobante;
use App\Models\Cotizacion;
use App\Models\CuentaPorCobrar;
use App\Models\Producto;
use App\Services\ComprobantePdfService;
use App\Services\SunatService;
use App\Support\OrdenCliente;
use Greenter\Xml\Builder\InvoiceBuilder;
use Greenter\Xml\Builder\NoteBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreaEscenarioPos;
use Tests\Concerns\PreparaDolares;
use Tests\TestCase;

/**
 * N.º de orden de compra del cliente, opción por empresa: se escribe al cotizar y al vender, se guarda en el
 * comprobante, se imprime y, en factura y boleta, va al XML como cac:OrderReference/cbc:ID.
 */
class OrdenClienteTest extends TestCase
{
    use CreaEscenarioPos;
    use PreparaDolares;

    private const ORDEN = '5100000889';

    private const NODO = '<cac:OrderReference>';

    private Producto $producto;

    private Cliente $cliente;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->crearEscenarioBase();
        $this->prepararFacturacion();
        $this->activarOrden();

        // nada de esto consulta servicios externos (el test en dólares simula la API del tipo de cambio)
        Http::preventStrayRequests();

        $this->producto = $this->crearProducto(precio: 100.00);
        $this->darStock($this->producto, 500, 40.00);
        $this->cliente = $this->clienteConRuc(limiteCredito: 50000);
        $this->abrirCaja(100);
    }

    private function activarOrden(bool $activo = true): void
    {
        $this->empresa->update(['orden_cliente_activo' => $activo]);
        $this->admin->unsetRelation('empresa');
    }

    /** Venta de una unidad (S/ 100) al contado en efectivo; por defecto, factura al cliente con RUC. */
    private function vender(array $extra = []): TestResponse
    {
        return $this->actingAs($this->admin)->post('/pos/ventas', [
            'tipo_comprobante_codigo' => '01',
            'cliente_id' => $this->cliente->id,
            'es_credito' => false,
            'items' => [['presentacion_id' => $this->producto->presentaciones->first()->id, 'cantidad' => 1]],
            'pagos' => [['medio_pago_codigo' => 'efectivo', 'monto' => 100.00, 'referencia' => null]],
            ...$extra,
        ]);
    }

    private function cotizar(array $extra = []): TestResponse
    {
        return $this->actingAs($this->admin)->post('/cotizaciones', $this->datosCotizacion($extra));
    }

    private function datosCotizacion(array $extra = []): array
    {
        return [
            'cliente_id' => $this->cliente->id,
            'fecha_emision' => now()->toDateString(),
            'valida_hasta' => now()->addDays(7)->toDateString(),
            'tiempo_entrega' => null,
            'direccion_envio' => null,
            'es_credito' => false,
            'observaciones' => null,
            'items' => [['presentacion_id' => $this->producto->presentaciones->first()->id, 'cantidad' => 1]],
            ...$extra,
        ];
    }

    private function ultimaCotizacion(): Cotizacion
    {
        return Cotizacion::where('empresa_id', $this->empresa->id)->orderByDesc('numero')->firstOrFail();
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

    /** El nodo tal como lo emite Greenter, sin espacios entre etiquetas. */
    private function assertXmlLlevaLaOrden(string $xml, string $orden): void
    {
        $compacto = preg_replace('/>\s+</', '><', $xml);

        $this->assertSame(1, substr_count($xml, self::NODO));
        $this->assertStringContainsString("<cac:OrderReference><cbc:ID>{$orden}</cbc:ID></cac:OrderReference>", $compacto);
        // en su sitio del esquema UBL: después de la moneda del documento y antes de la firma
        $this->assertMatchesRegularExpression('#</cbc:DocumentCurrencyCode><cac:OrderReference>.*?</cac:OrderReference><cac:Signature>#s', $compacto);
    }

    private function datosA4(Comprobante $comprobante): array
    {
        $comprobante->load(['detalles', 'pagos.medioPago', 'sucursal', 'comprobanteRef', 'cuentaPorCobrar.cobros.medioPago', 'sunat']);

        return [
            'comprobante' => $comprobante,
            'empresa' => $this->empresa,
            'numero' => "{$comprobante->serie}-".str_pad((string) $comprobante->correlativo, 6, '0', STR_PAD_LEFT),
            'logo' => null,
            'qr' => null,
            'hash' => null,
            'letras' => '',
            'moneda' => $comprobante->monedaCodigo(),
            'simbolo' => 'S/',
            'motivoNota' => null,
            'abono' => $comprobante->cuentaPorCobrar?->abonoInicial(),
            'detraccion' => app(ComprobantePdfService::class)->detraccion($comprobante),
            'retencion' => app(ComprobantePdfService::class)->retencion($comprobante),
        ];
    }

    private function htmlCotizacion(Cotizacion $cotizacion): string
    {
        return view('pdf.cotizacion', [
            'cotizacion' => $cotizacion->load(['empresa', 'detalles', 'sucursal', 'usuario']),
            'empresa' => $cotizacion->empresa,
            'logo' => null,
            'letras' => 'CIEN CON 00/100 SOLES',
        ])->render();
    }

    public function test_la_cotizacion_guarda_y_lleva_al_pos_el_numero_de_orden(): void
    {
        // el formulario ofrece el campo
        $this->actingAs($this->admin)->get('/cotizaciones/crear')->assertInertia(fn (Assert $p) => $p->where('ordenCliente', true)->etc());

        $this->cotizar(['orden_compra_cliente' => self::ORDEN])->assertSessionHasNoErrors()->assertSessionHas('success');
        $cotizacion = $this->ultimaCotizacion();
        $this->assertSame(self::ORDEN, $cotizacion->orden_compra_cliente);

        // se ve en el detalle de la lista y al editar; al duplicar no se copia (es otra orden del cliente)
        $this->actingAs($this->admin)->get('/cotizaciones')->assertInertia(fn (Assert $p) => $p
            ->where('cotizaciones.data.0.orden_compra_cliente', self::ORDEN)->etc());
        $this->actingAs($this->admin)->get("/cotizaciones/{$cotizacion->id}/editar")->assertInertia(fn (Assert $p) => $p
            ->where('ordenCliente', true)->where('inicial.orden_compra_cliente', self::ORDEN)->etc());
        $this->actingAs($this->admin)->get("/cotizaciones/crear?duplicar={$cotizacion->id}")->assertInertia(fn (Assert $p) => $p
            ->where('ordenCliente', true)->missing('inicial.orden_compra_cliente')->etc());

        // el POS la recibe precargada
        $this->actingAs($this->admin)->get("/pos?cotizacion={$cotizacion->id}")->assertInertia(fn (Assert $p) => $p
            ->where('ordenCliente', true)
            ->where('cotizacion.codigo', $cotizacion->codigo())
            ->where('cotizacion.orden_compra_cliente', self::ORDEN)
            ->etc());

        // y la venta de esa cotización la guarda (el cajero pudo cambiarla: vale lo que llega con la venta)
        $this->vender(['cotizacion_id' => $cotizacion->id, 'orden_compra_cliente' => self::ORDEN])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(self::ORDEN, $this->ultimo()->orden_compra_cliente);
        $this->assertSame('convertida', $cotizacion->fresh()->estado);

        // al editar otra cotización se puede cambiar y también borrar
        $this->cotizar(['orden_compra_cliente' => 'OC-2025/001'])->assertSessionHas('success');
        $otra = $this->ultimaCotizacion();
        $this->assertSame('OC-2025/001', $otra->orden_compra_cliente);

        $this->actingAs($this->admin)->put("/cotizaciones/{$otra->id}", $this->datosCotizacion(['orden_compra_cliente' => 'OS 77']))
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('OS 77', $otra->fresh()->orden_compra_cliente);

        $this->actingAs($this->admin)->put("/cotizaciones/{$otra->id}", $this->datosCotizacion(['orden_compra_cliente' => null]))
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertNull($otra->fresh()->orden_compra_cliente);

        // una cotización sin número no añade la clave al POS
        $this->actingAs($this->admin)->get("/pos?cotizacion={$otra->id}")->assertInertia(fn (Assert $p) => $p
            ->where('cotizacion.codigo', $otra->codigo())->missing('cotizacion.orden_compra_cliente')->etc());
    }

    public function test_la_factura_lo_guarda_y_el_xml_trae_order_reference(): void
    {
        $this->vender(['orden_compra_cliente' => self::ORDEN])->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Venta F001-000001 registrada por S/ 100.00.');

        $factura = $this->ultimo();
        $this->assertSame(self::ORDEN, $factura->orden_compra_cliente);
        $this->assertSame(self::ORDEN, DB::table('comprobantes')->where('id', $factura->id)->value('orden_compra_cliente'));

        $invoice = app(SunatService::class)->construirInvoice($factura->fresh());
        $this->assertSame(self::ORDEN, $invoice->getCompra());
        $this->assertXmlLlevaLaOrden($this->xml($factura), self::ORDEN);

        // lo que salió hacia SUNAT también lo lleva
        $this->assertSame(self::ORDEN, $this->enviador->ultimoInvoice->getCompra());

        // se ve en Comprobantes y el buscador lo encuentra por ese número
        $this->vender()->assertSessionHas('success');
        $this->actingAs($this->admin)->get('/comprobantes?buscar='.self::ORDEN)->assertInertia(fn (Assert $p) => $p
            ->has('comprobantes.data', 1)
            ->where('comprobantes.data.0.id', $factura->id)
            ->where('comprobantes.data.0.orden_compra_cliente', self::ORDEN)
            ->etc());

        // un número con forma de "serie-correlativo" también se encuentra
        $this->vender(['orden_compra_cliente' => 'OC-2025'])->assertSessionHas('success');
        $this->actingAs($this->admin)->get('/comprobantes?buscar=OC-2025')->assertInertia(fn (Assert $p) => $p
            ->has('comprobantes.data', 1)->where('comprobantes.data.0.orden_compra_cliente', 'OC-2025')->etc());
        // y buscar por número de comprobante sigue funcionando
        $this->actingAs($this->admin)->get('/comprobantes?buscar=F001-1')->assertInertia(fn (Assert $p) => $p
            ->has('comprobantes.data', 1)->where('comprobantes.data.0.id', $factura->id)->etc());
    }

    public function test_la_boleta_tambien_lo_lleva_al_xml(): void
    {
        $this->vender(['tipo_comprobante_codigo' => '03', 'cliente_id' => null, 'orden_compra_cliente' => 'OS-2025/14'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $boleta = $this->ultimo('03');
        $this->assertSame('OS-2025/14', $boleta->orden_compra_cliente);
        $this->assertXmlLlevaLaOrden($this->xml($boleta), 'OS-2025/14');
        $this->assertSame('OS-2025/14', $this->enviador->ultimoInvoice->getCompra());
    }

    public function test_la_nota_de_venta_lo_guarda_y_lo_imprime(): void
    {
        $this->vender(['tipo_comprobante_codigo' => '00', 'orden_compra_cliente' => self::ORDEN])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $nota = $this->ultimo('00');
        $this->assertSame(self::ORDEN, $nota->orden_compra_cliente);
        // una nota de venta no va a SUNAT
        $this->assertSame(0, $this->enviador->llamadas);

        $this->actingAs($this->admin)->get("/comprobantes/{$nota->id}/ticket?formato=html")->assertOk()
            ->assertSeeInOrder(['Condición: CONTADO', 'Orden de compra: '.self::ORDEN], false);
        $this->assertStringContainsString(self::ORDEN, view('pdf.comprobante-a4', $this->datosA4($nota))->render());
    }

    public function test_sale_en_el_pdf_a4_en_el_ticket_y_en_el_pdf_de_la_cotizacion(): void
    {
        $this->vender(['orden_compra_cliente' => 'OC 2025.11_A/7'])->assertSessionHas('success');
        $factura = $this->ultimo();

        $a4 = view('pdf.comprobante-a4', $this->datosA4($factura))->render();
        $this->assertSame(1, substr_count($a4, 'Orden de compra'));
        $this->assertMatchesRegularExpression('#>Condición</td>.*>Orden de compra</td>\s*<td[^>]*><strong>OC 2025\.11_A/7</strong></td>#s', $a4);

        $ticket = $this->actingAs($this->admin)->get("/comprobantes/{$factura->id}/ticket?formato=html")->assertOk();
        $ticket->assertSeeInOrder(['Condición: CONTADO', 'Orden de compra: OC 2025.11_A/7', 'Cliente:'], false);
        $this->assertSame(1, substr_count($ticket->getContent(), 'Orden de compra'));

        $this->cotizar(['orden_compra_cliente' => 'OC 2025.11_A/7'])->assertSessionHas('success');
        $cotizacion = $this->htmlCotizacion($this->ultimaCotizacion());
        $this->assertSame(1, substr_count($cotizacion, 'Orden de compra'));
        $this->assertMatchesRegularExpression('#>Orden de compra</td>\s*<td[^>]*><strong>OC 2025\.11_A/7</strong></td>#s', $cotizacion);
    }

    public function test_formato_invalido_o_mas_de_20_se_rechaza(): void
    {
        $invalidos = [
            'empieza por guion' => '-123',
            'empieza por punto' => '.123',
            'empieza por barra' => '/123',
            'símbolo' => 'OC#123',
            'etiqueta' => 'OC<b>1',
            'ampersand' => 'OC&1',
            'comillas' => 'OC"1',
            'coma' => 'OC,1',
            'letra con tilde' => 'ÓRDEN 1',
            'eñe' => 'Nº 123',
            'salto de línea en medio' => "OC\n123",
            '21 caracteres' => str_repeat('1', 21),
            'un solo carácter' => '7',
            'no es texto' => ['5100000889'],
        ];

        foreach ($invalidos as $valor) {
            $this->vender(['orden_compra_cliente' => $valor])->assertSessionHasErrors(['orden_compra_cliente' => OrdenCliente::MENSAJE]);
            $this->cotizar(['orden_compra_cliente' => $valor])->assertSessionHasErrors(['orden_compra_cliente' => OrdenCliente::MENSAJE]);
        }

        $this->assertSame(0, $this->ventas());
        $this->assertSame(0, Cotizacion::where('empresa_id', $this->empresa->id)->count());
        $this->assertSame(0, $this->enviador->llamadas);

        // los que sí valen: dos caracteres, los seis símbolos permitidos y 20 caracteres justos
        // (uno solo no: "0" se guardaría pero no llegaría al XML, que lo toma como vacío)
        foreach (['A1', '07', 'OC 2025.11_A/7-b', str_repeat('9', 20)] as $valido) {
            $this->vender(['tipo_comprobante_codigo' => '00', 'orden_compra_cliente' => $valido])->assertSessionHasNoErrors()->assertSessionHas('success');
            $this->assertSame($valido, $this->ultimo('00')->orden_compra_cliente);

            $this->cotizar(['orden_compra_cliente' => $valido])->assertSessionHasNoErrors()->assertSessionHas('success');
            $this->assertSame($valido, $this->ultimaCotizacion()->orden_compra_cliente);
        }

        // el mismo filtro protege lo que va a SUNAT aunque el dato llegue por otro camino
        $this->assertNull(OrdenCliente::normalizar('OC<b>1'));
        $this->assertNull(OrdenCliente::normalizar(str_repeat('1', 21)));
        $this->assertNull(OrdenCliente::normalizar("OC\n1"));
        $this->assertNull(OrdenCliente::normalizar(null));
        $this->assertSame('OC-1', OrdenCliente::normalizar('  OC-1 '));
    }

    public function test_se_recorta_y_vacio_no_guarda_nada(): void
    {
        $this->vender(['orden_compra_cliente' => '   '.self::ORDEN.'  '])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(self::ORDEN, $this->ultimo()->orden_compra_cliente);
        $this->assertXmlLlevaLaOrden($this->xml($this->ultimo()), self::ORDEN);

        $this->cotizar(['orden_compra_cliente' => "\t OC-9 "])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('OC-9', $this->ultimaCotizacion()->orden_compra_cliente);

        // vacío, solo espacios o sin el campo: la venta y la cotización quedan como siempre
        foreach ([['orden_compra_cliente' => ''], ['orden_compra_cliente' => '    '], ['orden_compra_cliente' => null], []] as $extra) {
            $this->vender($extra)->assertSessionHasNoErrors()->assertSessionHas('success');
            $factura = $this->ultimo();
            $this->assertNull(DB::table('comprobantes')->where('id', $factura->id)->value('orden_compra_cliente'));
            $this->assertNull(app(SunatService::class)->construirInvoice($factura->fresh())->getCompra());
            $this->assertStringNotContainsString('OrderReference', $this->xml($factura));
            $this->assertNull($this->enviador->ultimoInvoice->getCompra());

            $this->cotizar($extra)->assertSessionHasNoErrors()->assertSessionHas('success');
            $this->assertNull(DB::table('cotizaciones')->where('id', $this->ultimaCotizacion()->id)->value('orden_compra_cliente'));
        }
    }

    public function test_nota_de_venta_convertida_a_factura_conserva_la_orden(): void
    {
        $this->vender(['tipo_comprobante_codigo' => '00', 'cliente_id' => null, 'orden_compra_cliente' => self::ORDEN])->assertSessionHas('success');
        $nota = $this->ultimo('00');

        $this->actingAs($this->admin)->post("/comprobantes/{$nota->id}/convertir", ['tipo' => '01', 'cliente_id' => $this->cliente->id])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $factura = $nota->fresh();
        $this->assertSame('01', $factura->tipo_comprobante_codigo);
        $this->assertSame(self::ORDEN, $factura->orden_compra_cliente);
        $this->assertXmlLlevaLaOrden($this->xml($factura), self::ORDEN);
        $this->assertSame(self::ORDEN, $this->enviador->ultimoInvoice->getCompra());

        // y convertida en boleta, igual
        $this->vender(['tipo_comprobante_codigo' => '00', 'cliente_id' => null, 'orden_compra_cliente' => 'OS-8'])->assertSessionHas('success');
        $otra = $this->ultimo('00');
        $this->actingAs($this->admin)->post("/comprobantes/{$otra->id}/convertir", ['tipo' => '03'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('03', $otra->fresh()->tipo_comprobante_codigo);
        $this->assertXmlLlevaLaOrden($this->xml($otra), 'OS-8');
    }

    public function test_la_nota_de_credito_no_lleva_la_orden(): void
    {
        $this->vender(['orden_compra_cliente' => self::ORDEN])->assertSessionHas('success');
        $factura = $this->ultimo();

        $this->actingAs($this->admin)->post("/comprobantes/{$factura->id}/nota-credito", ['motivo' => '06'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $nota = $this->ultimo('07');
        $this->assertNull(DB::table('comprobantes')->where('id', $nota->id)->value('orden_compra_cliente'));

        $xml = (new NoteBuilder)->build(app(SunatService::class)->construirNote($nota->fresh()));
        $this->assertStringNotContainsString('OrderReference', $xml);
        $this->assertStringNotContainsString(self::ORDEN, $xml);
        $this->assertStringNotContainsString('OrderReference', (new NoteBuilder)->build($this->enviador->ultimoInvoice));

        // tampoco se imprime en la nota de crédito; la factura la conserva
        $this->actingAs($this->admin)->get("/comprobantes/{$nota->id}/ticket?formato=html")->assertOk()->assertDontSee('Orden de compra');
        $this->assertStringNotContainsString('Orden de compra', view('pdf.comprobante-a4', $this->datosA4($nota))->render());
        $this->assertSame(self::ORDEN, $factura->fresh()->orden_compra_cliente);
    }

    public function test_sin_flag_se_ignora_en_cotizacion_y_en_venta(): void
    {
        $this->activarOrden(false);

        // aunque llegue (incluso mal escrito), no se valida ni se guarda
        foreach ([self::ORDEN, 'OC<b>#1', str_repeat('1', 40)] as $valor) {
            $this->vender(['orden_compra_cliente' => $valor])->assertSessionHasNoErrors()->assertSessionHas('success');
            $factura = $this->ultimo();
            $this->assertNull(DB::table('comprobantes')->where('id', $factura->id)->value('orden_compra_cliente'));
            $this->assertStringNotContainsString('OrderReference', $this->xml($factura));
            $this->assertNull($this->enviador->ultimoInvoice->getCompra());

            $this->cotizar(['orden_compra_cliente' => $valor])->assertSessionHasNoErrors()->assertSessionHas('success');
            $this->assertNull(DB::table('cotizaciones')->where('id', $this->ultimaCotizacion()->id)->value('orden_compra_cliente'));
        }

        // una cotización que ya tenía número (se apagó la opción después): editarla no lo borra, y el POS no lo recibe
        $cotizacion = $this->ultimaCotizacion();
        DB::table('cotizaciones')->where('id', $cotizacion->id)->update(['orden_compra_cliente' => self::ORDEN]);

        $this->actingAs($this->admin)->put("/cotizaciones/{$cotizacion->id}", $this->datosCotizacion(['orden_compra_cliente' => null]))
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(self::ORDEN, $cotizacion->fresh()->orden_compra_cliente);

        $this->actingAs($this->admin)->get("/pos?cotizacion={$cotizacion->id}")->assertInertia(fn (Assert $p) => $p
            ->missing('ordenCliente')->missing('cotizacion.orden_compra_cliente')->where('cotizacion.codigo', $cotizacion->codigo())->etc());

        // el servicio tampoco lo guarda si alguien lo llama con el dato en una empresa sin la opción
        $this->vender(['cotizacion_id' => $cotizacion->id, 'orden_compra_cliente' => self::ORDEN])->assertSessionHas('success');
        $this->assertNull($this->ultimo()->orden_compra_cliente);
    }

    public function test_convive_con_detraccion_con_retencion_y_con_dolares(): void
    {
        $this->empresa->update(['detraccion_activo' => true, 'detraccion_cuenta_bn' => '00-741-123456', 'retencion_activo' => true]);
        $this->activarDolares();
        $this->apiTipoCambio(3.500);

        // factura en dólares con detracción (019 al 10 %) y n.º de orden: US$ 300 × 3.5 = S/ 1050
        $alquiler = $this->crearProducto(1000.00, ['detraccion_codigo' => '019', 'detraccion_porcentaje' => 10]);
        $this->darStock($alquiler, 10, 1.00);
        $this->vender([
            'moneda' => 'USD', 'es_credito' => true, 'pagos' => [], 'orden_compra_cliente' => self::ORDEN,
            'items' => [['presentacion_id' => $alquiler->presentaciones->first()->id, 'cantidad' => 1, 'precio_unitario' => 300.00]],
        ])->assertSessionHasNoErrors()
            ->assertSessionHas('venta', fn ($v) => $v['moneda'] === 'USD' && abs($v['detraccion']['monto'] - 105) < 0.001 && abs($v['a_cobrar'] - 270) < 0.001);

        $conDetraccion = $this->ultimo();
        $this->assertSame(self::ORDEN, $conDetraccion->orden_compra_cliente);
        $this->assertSame('019', $conDetraccion->detraccion_codigo);
        $this->assertSame('USD', $conDetraccion->monedaCodigo());
        $this->assertEqualsWithDelta(270.00, (float) CuentaPorCobrar::where('comprobante_id', $conDetraccion->id)->value('monto_total'), 0.001);

        $xml = $this->xml($conDetraccion);
        $this->assertXmlLlevaLaOrden($xml, self::ORDEN);
        $this->assertStringContainsString('<cbc:InvoiceTypeCode listID="1001">01</cbc:InvoiceTypeCode>', $xml);
        $this->assertStringContainsString('<cbc:ID>00-741-123456</cbc:ID>', $xml);
        $this->assertStringContainsString('<cbc:PaymentMeansID>019</cbc:PaymentMeansID>', $xml);
        $this->assertStringContainsString('<cbc:Amount currencyID="PEN">105.00</cbc:Amount>', $xml);
        $this->assertStringContainsString('<cbc:DocumentCurrencyCode>USD</cbc:DocumentCurrencyCode>', $xml);
        $this->assertStringContainsString('<cbc:PayableAmount currencyID="USD">300.00</cbc:PayableAmount>', $xml);

        // factura en soles a un agente de retención, con n.º de orden: S/ 1000 → retención de S/ 30
        $this->cliente->update(['agente_retencion' => true]);
        $gravado = $this->crearProducto(1000.00);
        $this->darStock($gravado, 10, 1.00);
        $this->vender([
            'es_credito' => true, 'pagos' => [], 'orden_compra_cliente' => 'OC-2025/001',
            'items' => [['presentacion_id' => $gravado->presentaciones->first()->id, 'cantidad' => 1]],
        ])->assertSessionHasNoErrors()
            ->assertSessionHas('venta', fn ($v) => abs($v['retencion']['monto'] - 30) < 0.001 && abs($v['a_cobrar'] - 970) < 0.001);

        $conRetencion = $this->ultimo();
        $this->assertSame('OC-2025/001', $conRetencion->orden_compra_cliente);
        $this->assertEqualsWithDelta(30.00, (float) $conRetencion->retencion_monto, 0.001);

        $xml = $this->xml($conRetencion);
        $this->assertXmlLlevaLaOrden($xml, 'OC-2025/001');
        $this->assertStringContainsString('<cbc:AllowanceChargeReasonCode>62</cbc:AllowanceChargeReasonCode>', $xml);
        $this->assertStringContainsString('<cbc:Amount currencyID="PEN">30.00</cbc:Amount>', $xml);
        $this->assertStringContainsString('<cbc:PayableAmount currencyID="PEN">1000.00</cbc:PayableAmount>', $xml);

        // los impresos llevan el bloque de siempre y, además, la orden
        $ticket = $this->actingAs($this->admin)->get("/comprobantes/{$conRetencion->id}/ticket?formato=html")->assertOk();
        $ticket->assertSee('Orden de compra: OC-2025/001', false)->assertSee('INFORMACIÓN DE LA RETENCIÓN', false);
        $ticket = $this->actingAs($this->admin)->get("/comprobantes/{$conDetraccion->id}/ticket?formato=html")->assertOk();
        $ticket->assertSee('Orden de compra: '.self::ORDEN, false)->assertSee('INFORMACIÓN DE LA DETRACCIÓN', false);
    }

    public function test_idempotencia(): void
    {
        $clave = (string) Str::uuid();
        $envio = ['tipo_comprobante_codigo' => '00', 'clave' => $clave, 'orden_compra_cliente' => self::ORDEN];

        $this->vender($envio)->assertSessionHas('success', fn ($m) => str_contains($m, 'registrada por'));
        $this->assertSame(1, $this->ventas());

        // el mismo envío repetido (doble clic, recarga) no registra otra venta; con espacios alrededor es el mismo
        $this->vender($envio)->assertSessionHas('success', fn ($m) => str_contains($m, 'ya estaba registrada'));
        $this->vender([...$envio, 'orden_compra_cliente' => ' '.self::ORDEN.' '])->assertSessionHas('success', fn ($m) => str_contains($m, 'ya estaba registrada'));
        $this->assertSame(1, $this->ventas());

        // con la misma clave y otro número de orden ya es otra venta
        $this->vender([...$envio, 'orden_compra_cliente' => '5100000890'])->assertSessionHas('success', fn ($m) => str_contains($m, 'registrada por'));
        $this->assertSame(2, $this->ventas());
        $this->assertSame('5100000890', $this->ultimo('00')->orden_compra_cliente);

        // y sin número, otra más
        $this->vender(['tipo_comprobante_codigo' => '00', 'clave' => $clave])->assertSessionHas('success', fn ($m) => str_contains($m, 'registrada por'));
        $this->assertSame(3, $this->ventas());
        $this->assertNull($this->ultimo('00')->orden_compra_cliente);
    }

    public function test_el_interruptor_se_guarda_desde_empresa(): void
    {
        $this->activarOrden(false);
        $datos = [
            'razon_social' => $this->empresa->razon_social,
            'regimen_tributario' => 'MYPE',
            'rubro_codigo' => $this->empresa->rubro_codigo,
        ];

        $this->actingAs($this->admin)->get('/empresa')->assertInertia(fn (Assert $p) => $p->where('empresa.orden_cliente_activo', false)->etc());

        // una pantalla que no envía la opción no la cambia
        $this->actingAs($this->admin)->put('/empresa', $datos)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertFalse((bool) $this->empresa->fresh()->orden_cliente_activo);

        $this->actingAs($this->admin)->put('/empresa', [...$datos, 'orden_cliente_activo' => true])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertTrue((bool) $this->empresa->fresh()->orden_cliente_activo);
        $this->actingAs($this->admin)->get('/empresa')->assertInertia(fn (Assert $p) => $p->where('empresa.orden_cliente_activo', true)->etc());

        $this->actingAs($this->admin)->put('/empresa', $datos)->assertSessionHasNoErrors();
        $this->assertTrue((bool) $this->empresa->fresh()->orden_cliente_activo);

        $this->actingAs($this->admin)->put('/empresa', [...$datos, 'orden_cliente_activo' => false])->assertSessionHasNoErrors();
        $this->assertFalse((bool) $this->empresa->fresh()->orden_cliente_activo);
    }
}
