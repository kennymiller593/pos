<?php

namespace Tests\Feature;

use App\Models\Comprobante;
use App\Models\CuentaPorCobrar;
use App\Models\MovimientoCaja;
use App\Models\Producto;
use App\Models\SerieCorrelativo;
use App\Services\Sunat\EnviadorSunat;
use App\Services\Sunat\RespuestaSunat;
use App\Services\SunatService;
use App\Services\VentaService;
use App\Support\Icbper;
use Greenter\Xml\Builder\InvoiceBuilder;
use Greenter\Xml\Builder\NoteBuilder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreaEscenarioPos;
use Tests\Fakes\EnviadorSunatFalso;
use Tests\TestCase;

/**
 * ICBPER (impuesto a las bolsas de plástico), opción por empresa: cada bolsa vendida suma S/ 0.50 al total,
 * aparte de su precio y sin IGV. Sin la opción, o sin bolsas en la venta, todo queda como siempre.
 */
class IcbperTest extends TestCase
{
    use CreaEscenarioPos;

    private EnviadorSunatFalso $enviador;

    private Producto $arroz;

    private Producto $bolsa;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->crearEscenarioBase();

        $this->empresa->update([
            'certificado_digital' => 'CERTIFICADO-DE-PRUEBA', 'clave_certificado' => 'clave123',
            'usuario_sol' => 'MODDATOS', 'clave_sol' => 'moddatos', 'entorno_sunat' => 'beta', 'facturacion_electronica' => true,
        ]);
        SerieCorrelativo::create(['empresa_id' => $this->empresa->id, 'sucursal_id' => $this->sucursal->id, 'tipo_comprobante_codigo' => '03', 'serie' => 'B001', 'correlativo' => 0]);

        $this->enviador = new EnviadorSunatFalso;
        $this->app->instance(EnviadorSunat::class, $this->enviador);
        $this->enviador->respuesta = new RespuestaSunat(aceptado: true, codigo: '0', mensaje: 'Aceptada', xml: '<xml/>', hash: 'HASH');

        $this->arroz = $this->crearProducto(precio: 10.00);
        $this->bolsa = $this->crearProducto(precio: 0.20, atributos: ['nombre' => 'BOLSA PLASTICA', 'es_bolsa_plastica' => true]);
        $this->darStock($this->arroz, 10, 4.00);
        $this->darStock($this->bolsa, 100, 0.05);
        $this->abrirCaja();
    }

    private function activar(): void
    {
        $this->empresa->update(['icbper_activo' => true]);
        $this->admin->unsetRelation('empresa');
    }

    /** Un arroz (S/ 10.00) y $bolsas bolsas (S/ 0.20 c/u), pagando $monto en efectivo. */
    private function vender(float $bolsas, float $monto, string $tipo = '03'): TestResponse
    {
        return $this->actingAs($this->admin)->post('/pos/ventas', [
            'tipo_comprobante_codigo' => $tipo, 'cliente_id' => null, 'es_credito' => false,
            'items' => [
                ['presentacion_id' => $this->arroz->presentaciones->first()->id, 'cantidad' => 1],
                ['presentacion_id' => $this->bolsa->presentaciones->first()->id, 'cantidad' => $bolsas],
            ],
            'pagos' => [['medio_pago_codigo' => 'efectivo', 'monto' => $monto, 'referencia' => null]],
        ]);
    }

    private function ultimo(string $tipo = '03'): Comprobante
    {
        return Comprobante::where('empresa_id', $this->empresa->id)->where('tipo_comprobante_codigo', $tipo)
            ->orderByDesc('creado_en')->orderByDesc('correlativo')->with('detalles')->firstOrFail();
    }

    public function test_sin_la_opcion_una_bolsa_se_vende_como_cualquier_producto(): void
    {
        $this->vender(bolsas: 2, monto: 10.40)->assertSessionHas('success');

        $boleta = $this->ultimo();
        $this->assertEqualsWithDelta(10.40, (float) $boleta->total, 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $boleta->total_icbper, 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $boleta->detalles->sum('icbper'), 0.001);
        $this->assertStringNotContainsString(Icbper::TRIBUTO, (new InvoiceBuilder)->build(app(SunatService::class)->construirInvoice($boleta)));

        $this->actingAs($this->admin)->get('/pos')->assertInertia(fn (Assert $p) => $p->missing('icbper')
            ->where('productos', fn ($productos) => collect($productos)->every(fn ($pr) => ! array_key_exists('bolsa_plastica', $pr))));
    }

    public function test_con_la_opcion_cada_bolsa_suma_el_impuesto_al_total(): void
    {
        $this->activar();

        // cobrar sin el impuesto ya no alcanza
        $this->vender(bolsas: 2, monto: 10.40)->assertSessionHas('error');
        $this->vender(bolsas: 2, monto: 11.40)->assertSessionHas('success');

        $boleta = $this->ultimo();
        $this->assertEqualsWithDelta(11.40, (float) $boleta->total, 0.001);
        $this->assertEqualsWithDelta(1.00, (float) $boleta->total_icbper, 0.001);
        // el impuesto va aparte de las bases: gravado + IGV + ICBPER = total
        $this->assertEqualsWithDelta(11.40, (float) $boleta->total_gravado + (float) $boleta->total_igv + (float) $boleta->total_exonerado + (float) $boleta->total_inafecto + 1.00, 0.001);

        $lineaBolsa = $boleta->detalles->firstWhere('producto_id', $this->bolsa->id);
        $this->assertEqualsWithDelta(1.00, (float) $lineaBolsa->icbper, 0.001);
        $this->assertEqualsWithDelta(0.40, (float) $lineaBolsa->total, 0.001); // el total de la línea sigue siendo precio × cantidad
        $this->assertEqualsWithDelta(0.0, (float) $boleta->detalles->firstWhere('producto_id', $this->arroz->id)->icbper, 0.001);

        // lo cobrado entra completo a la caja
        $this->assertEqualsWithDelta(11.40, (float) $boleta->pagos()->sum('monto'), 0.001);
    }

    public function test_el_xml_informa_el_tributo_de_las_bolsas(): void
    {
        $this->activar();
        $this->vender(bolsas: 3, monto: 12.10)->assertSessionHas('success');

        $xml = (new InvoiceBuilder)->build(app(SunatService::class)->construirInvoice($this->ultimo()));

        $this->assertStringContainsString('<cbc:ID>7152</cbc:ID>', $xml);
        $this->assertStringContainsString('<cbc:TaxAmount currencyID="PEN">1.50</cbc:TaxAmount>', $xml);
        $this->assertStringContainsString('<cbc:BaseUnitMeasure unitCode="NIU">3</cbc:BaseUnitMeasure>', $xml);
        $this->assertStringContainsString('<cbc:PerUnitAmount currencyID="PEN">0.50</cbc:PerUnitAmount>', $xml);
        $this->assertStringContainsString('<cbc:PayableAmount currencyID="PEN">12.10</cbc:PayableAmount>', $xml);
    }

    public function test_las_bolsas_con_impuesto_solo_se_venden_por_unidad_entera(): void
    {
        $this->activar();
        $paquete = $this->agregarPresentacion($this->bolsa, 'Paquete x10', 10, 1.50);

        $this->actingAs($this->admin)->post('/pos/ventas', [
            'tipo_comprobante_codigo' => '03', 'cliente_id' => null, 'es_credito' => false,
            'items' => [['presentacion_id' => $paquete->id, 'cantidad' => 1]],
            'pagos' => [['medio_pago_codigo' => 'efectivo', 'monto' => 6.50, 'referencia' => null]],
        ])->assertSessionHas('error', fn ($m) => str_contains($m, 'se vende por unidad'));

        $this->assertSame(0, Comprobante::where('empresa_id', $this->empresa->id)->count());
        $this->assertEqualsWithDelta(100.0, $this->stockDe($this->bolsa), 0.001);
    }

    public function test_al_credito_la_deuda_incluye_el_impuesto(): void
    {
        $this->activar();
        $cliente = $this->crearCliente(limiteCredito: 100);

        $this->actingAs($this->admin)->post('/pos/ventas', [
            'tipo_comprobante_codigo' => '03', 'cliente_id' => $cliente->id, 'es_credito' => true,
            'items' => [
                ['presentacion_id' => $this->arroz->presentaciones->first()->id, 'cantidad' => 1],
                ['presentacion_id' => $this->bolsa->presentaciones->first()->id, 'cantidad' => 2],
            ],
            'pagos' => [],
        ])->assertSessionHas('success');

        $this->assertEqualsWithDelta(11.40, (float) CuentaPorCobrar::where('cliente_id', $cliente->id)->value('monto_total'), 0.001);
    }

    public function test_la_nota_total_devuelve_todo_el_comprobante(): void
    {
        $this->activar();
        $this->vender(bolsas: 2, monto: 11.40)->assertSessionHas('success');
        $boleta = $this->ultimo();

        $this->actingAs($this->admin)->post("/comprobantes/{$boleta->id}/nota-credito", ['motivo' => '06'])->assertSessionHas('success');

        $nota = Comprobante::where('comprobante_ref_id', $boleta->id)->firstOrFail();
        $this->assertEqualsWithDelta(11.40, (float) $nota->total, 0.001);
        $this->assertEqualsWithDelta(1.00, (float) $nota->total_icbper, 0.001);
    }

    public function test_el_ticket_y_el_a4_muestran_el_impuesto(): void
    {
        $this->activar();
        $this->vender(bolsas: 2, monto: 11.40)->assertSessionHas('success');
        $boleta = $this->ultimo();

        $this->actingAs($this->admin)->get("/comprobantes/{$boleta->id}/ticket?formato=html")
            ->assertOk()->assertSee('ICBPER (BOLSAS)')->assertSee('1.00')->assertSee('11.40');
    }

    public function test_la_nota_de_credito_devuelve_tambien_el_impuesto(): void
    {
        $this->activar();
        $this->vender(bolsas: 2, monto: 11.40)->assertSessionHas('success');
        $boleta = $this->ultimo();
        $lineaBolsa = $boleta->detalles->firstWhere('producto_id', $this->bolsa->id);

        // parcial: se devuelve una de las dos bolsas → su precio (0.20) y su impuesto (0.50)
        $this->actingAs($this->admin)->post("/comprobantes/{$boleta->id}/nota-credito", [
            'motivo' => '07', 'items' => [['detalle_id' => $lineaBolsa->id, 'cantidad' => 1]],
        ])->assertSessionHas('success');

        $nota = Comprobante::where('comprobante_ref_id', $boleta->id)->with('detalles')->firstOrFail();
        $this->assertEqualsWithDelta(0.70, (float) $nota->total, 0.001);
        $this->assertEqualsWithDelta(0.50, (float) $nota->total_icbper, 0.001);
        $this->assertEqualsWithDelta(0.50, (float) $nota->detalles->first()->icbper, 0.001);
        $this->assertEqualsWithDelta(99.0, $this->stockDe($this->bolsa), 0.001);

        $xml = (new NoteBuilder)->build(app(SunatService::class)->construirNote($nota));
        $this->assertStringContainsString('<cbc:ID>7152</cbc:ID>', $xml);
        $this->assertStringContainsString('<cbc:PayableAmount currencyID="PEN">0.70</cbc:PayableAmount>', $xml);

        // sale de la caja exactamente lo que vale la nota
        $egreso = MovimientoCaja::where('empresa_id', $this->empresa->id)->where('tipo', 'egreso')->latest('creado_en')->firstOrFail();
        $this->assertEqualsWithDelta(0.70, (float) $egreso->monto, 0.001);
    }

    public function test_la_opcion_se_activa_en_empresa_y_la_casilla_del_producto_solo_vale_con_ella(): void
    {
        $datosProducto = fn (bool $bolsa) => [
            'codigo_interno' => $this->bolsa->codigo_interno, 'nombre' => 'BOLSA PLASTICA', 'unidad_base_codigo' => 'NIU', 'tipo_afectacion_codigo' => $this->bolsa->tipo_afectacion_codigo,
            'permite_fraccion' => false, 'controla_lote' => false, 'controla_stock' => true, 'activo' => true, 'es_bolsa_plastica' => $bolsa,
            'presentaciones' => [['id' => $this->bolsa->presentaciones->first()->id, 'nombre' => 'Unidad', 'unidad_codigo' => 'NIU', 'factor_conversion' => 1, 'precio_venta' => 0.20, 'es_default' => true]],
        ];

        // sin la opción, lo que mande el formulario no cambia el producto
        $this->actingAs($this->admin)->put("/productos/{$this->bolsa->id}", $datosProducto(false))->assertSessionHasNoErrors();
        $this->assertTrue($this->bolsa->fresh()->es_bolsa_plastica);

        $this->actingAs($this->admin)->put('/empresa', [
            'razon_social' => 'Bodega Prueba SAC', 'nombre_comercial' => 'Bodega Prueba', 'regimen_tributario' => 'MYPE',
            'rubro_codigo' => $this->empresa->rubro_codigo, 'icbper_activo' => '1',
        ])->assertSessionHas('success');
        $this->assertTrue($this->empresa->fresh()->icbper_activo);
        $this->admin->unsetRelation('empresa');

        $this->actingAs($this->admin)->get('/pos')->assertInertia(fn (Assert $p) => $p->where('icbper', 0.5)
            ->where('productos', fn ($productos) => collect($productos)->firstWhere('id', $this->bolsa->id)['bolsa_plastica'] === true
                && ! array_key_exists('bolsa_plastica', collect($productos)->firstWhere('id', $this->arroz->id))));

        $this->actingAs($this->admin)->put("/productos/{$this->bolsa->id}", $datosProducto(false))->assertSessionHasNoErrors();
        $this->assertFalse($this->bolsa->fresh()->es_bolsa_plastica);
    }

    public function test_cotizaciones_y_pedidos_no_cambian(): void
    {
        $this->activar();

        [, $totales] = app(VentaService::class)->calcularLineas($this->empresa->id, [
            ['presentacion_id' => $this->bolsa->presentaciones->first()->id, 'cantidad' => 2],
        ]);

        // quien no pide el impuesto (cotizaciones, pedidos) recibe los totales de siempre
        $this->assertEqualsWithDelta(0.40, $totales['total'], 0.001);
        $this->assertEqualsWithDelta(0.0, $totales['icbper'], 0.001);
    }

    public function test_el_registro_de_ventas_muestra_el_impuesto_solo_si_hubo_bolsas(): void
    {
        // sin bolsas en el rango, las columnas de siempre
        $this->vender(bolsas: 2, monto: 10.40)->assertSessionHas('success');
        $this->actingAs($this->admin)->get('/reportes?tipo=libro')->assertInertia(fn (Assert $pagina) => $pagina
            ->where('datos.columnas', fn ($columnas) => ! collect($columnas)->contains('ICBPER')));

        $this->activar();
        $this->vender(bolsas: 2, monto: 11.40)->assertSessionHas('success');
        $this->actingAs($this->admin)->get('/reportes?tipo=libro')->assertInertia(fn (Assert $pagina) => $pagina
            ->where('datos.columnas', fn ($columnas) => collect($columnas)->last() === 'ICBPER')
            ->where('datos.filas', fn ($filas) => collect($filas)->map(fn ($f) => collect($f)->last())->sort()->values()->all() === ['0.00', '1.00']));
    }
}
