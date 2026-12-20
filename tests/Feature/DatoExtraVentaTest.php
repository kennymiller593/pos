<?php

namespace Tests\Feature;

use App\Models\Comprobante;
use App\Services\ComprobantePdfService;
use App\Support\DatoExtra;
use App\Support\DisenoComprobante;
use Barryvdh\Snappy\PdfWrapper;
use Inertia\Testing\AssertableInertia as Assert;
use ReflectionProperty;
use Tests\Concerns\CreaEscenarioPos;
use Tests\TestCase;

/**
 * Dato adicional de la venta con el nombre que elige cada empresa ("Placa" en un lubricentro): se activa en
 * Empresa, se escribe al cobrar y sale impreso en el ticket y en el A4. Sin la opción, todo queda como siempre.
 */
class DatoExtraVentaTest extends TestCase
{
    use CreaEscenarioPos;

    private $producto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenarioBase();
        $this->producto = $this->crearProducto(precio: 50.00);
        $this->darStock($this->producto, 20, 30.00);
        $this->abrirCaja(100);
    }

    private function guardarEmpresa(array $extra): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->admin)->put('/empresa', [
            'razon_social' => 'Agro Prueba SAC', 'nombre_comercial' => 'Agro Prueba', 'regimen_tributario' => 'MYPE',
            'rubro_codigo' => $this->empresa->rubro_codigo, ...$extra,
        ]);
    }

    private function vender(array $extra = []): Comprobante
    {
        $this->actingAs($this->admin)->post('/pos/ventas', [
            'tipo_comprobante_codigo' => '00', 'cliente_id' => null, 'es_credito' => false,
            'items' => [['presentacion_id' => $this->producto->presentaciones->first()->id, 'cantidad' => 1, 'precio_unitario' => null]],
            'pagos' => [['medio_pago_codigo' => 'efectivo', 'monto' => 50.00, 'referencia' => null]],
            ...$extra,
        ])->assertSessionHas('success');

        return Comprobante::where('empresa_id', $this->empresa->id)->orderByDesc('creado_en')->orderByDesc('correlativo')->firstOrFail();
    }

    private function html(PdfWrapper $pdf): string
    {
        return (string) (new ReflectionProperty(PdfWrapper::class, 'html'))->getValue($pdf);
    }

    public function test_la_empresa_activa_el_dato_y_le_pone_nombre(): void
    {
        // encenderlo sin nombre no se guarda
        $this->guardarEmpresa(['dato_extra_activo' => '1', 'dato_extra_nombre' => '  '])->assertSessionHasErrors('dato_extra_nombre');
        $this->assertFalse((bool) $this->empresa->fresh()->dato_extra_activo);

        $this->guardarEmpresa(['dato_extra_activo' => '1', 'dato_extra_nombre' => ' Placa: '])->assertSessionHas('success');
        $empresa = $this->empresa->fresh();
        $this->assertTrue($empresa->dato_extra_activo);
        $this->assertSame('Placa', $empresa->dato_extra_nombre);

        $this->actingAs($this->admin)->get('/empresa')->assertInertia(fn (Assert $p) => $p
            ->where('empresa.dato_extra_activo', true)->where('empresa.dato_extra_nombre', 'Placa'));
        $this->actingAs($this->admin)->get('/pos')->assertInertia(fn (Assert $p) => $p->where('datoExtra', 'Placa'));

        // una pantalla que no envía la opción no la toca
        $this->guardarEmpresa([])->assertSessionHas('success');
        $this->assertTrue($this->empresa->fresh()->dato_extra_activo);

        // apagado, el POS no recibe nada
        $this->guardarEmpresa(['dato_extra_activo' => '0', 'dato_extra_nombre' => 'Placa'])->assertSessionHas('success');
        $this->actingAs($this->admin)->get('/pos')->assertInertia(fn (Assert $p) => $p->missing('datoExtra'));
    }

    public function test_la_venta_guarda_el_dato_y_sale_impreso(): void
    {
        $this->empresa->update(['dato_extra_activo' => true, 'dato_extra_nombre' => 'Placa']);

        $venta = $this->vender(['dato_extra' => "  Z6W-798 \n"]);
        $this->assertSame('Placa', $venta->dato_extra_nombre);
        $this->assertSame('Z6W-798', $venta->dato_extra_valor);

        $this->actingAs($this->admin)->get("/comprobantes/{$venta->id}/ticket?formato=html")->assertOk()->assertSee('Placa: Z6W-798');
        $html = $this->html(app(ComprobantePdfService::class)->a4($venta));
        $this->assertStringContainsString('<td class="etiqueta">Placa</td>', $html);
        $this->assertStringContainsString('<strong>Z6W-798</strong>', $html);

        // la empresa cambia el nombre: el comprobante viejo conserva el suyo
        $this->empresa->update(['dato_extra_nombre' => 'Vehículo']);
        $this->actingAs($this->admin)->get("/comprobantes/{$venta->id}/ticket?formato=html")->assertSee('Placa: Z6W-798');

        // sin escribirlo, la venta queda como siempre
        $sinDato = $this->vender();
        $this->assertNull($sinDato->dato_extra_valor);
        $this->assertNull($sinDato->dato_extra_nombre);
        $this->assertStringNotContainsString('Vehículo', $this->html(app(ComprobantePdfService::class)->a4($sinDato)));

        // más largo de lo permitido no pasa
        $this->actingAs($this->admin)->post('/pos/ventas', [
            'tipo_comprobante_codigo' => '00', 'cliente_id' => null, 'es_credito' => false, 'dato_extra' => str_repeat('A', 61),
            'items' => [['presentacion_id' => $this->producto->presentaciones->first()->id, 'cantidad' => 1, 'precio_unitario' => null]],
            'pagos' => [['medio_pago_codigo' => 'efectivo', 'monto' => 50.00, 'referencia' => null]],
        ])->assertSessionHasErrors('dato_extra');
    }

    public function test_sin_la_opcion_el_dato_se_ignora(): void
    {
        $venta = $this->vender(['dato_extra' => 'Z6W-798']);

        $this->assertNull($venta->dato_extra_valor);
        $this->actingAs($this->admin)->get("/comprobantes/{$venta->id}/ticket?formato=html")->assertOk()->assertDontSee('Z6W-798');
    }

    public function test_limpieza_del_texto_y_grosor_de_bordes(): void
    {
        $this->assertSame('ABC 123', DatoExtra::valor(" ABC \t 123\n"));
        $this->assertNull(DatoExtra::valor('   '));
        $this->assertSame(60, mb_strlen(DatoExtra::valor(str_repeat('ñ', 90))));

        // grosor de los bordes: fino es el de siempre (sin reglas nuevas); grueso suma 1 px
        $this->actingAs($this->admin)->get('/empresa/comprobante-previa')->assertOk()->assertDontSee('border-width', false);
        $this->actingAs($this->admin)->get('/empresa/comprobante-previa?plantilla=recuadros&borde=grueso')->assertOk()
            ->assertSee('.items th, .items td { border-width: 2px; }', false)
            ->assertSee('.caja-cliente, .letras, .detraccion { padding: 2.5px; }', false);
        $this->assertSame('fino', DisenoComprobante::normalizar(['borde' => 'enorme'])['borde']);
    }
}
