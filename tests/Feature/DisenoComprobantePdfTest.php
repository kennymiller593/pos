<?php

namespace Tests\Feature;

use App\Models\Comprobante;
use App\Models\Producto;
use App\Services\ComprobantePdfService;
use App\Support\DisenoComprobante;
use Barryvdh\Snappy\PdfWrapper;
use Inertia\Testing\AssertableInertia as Assert;
use ReflectionProperty;
use Tests\Concerns\CreaEscenarioPos;
use Tests\TestCase;

/**
 * Empresa → Comprobante PDF: cada empresa elige el diseño de sus boletas y facturas en A4 (plantilla, color,
 * frase, teléfono, correo, columna de código y texto al pie). Sin nada elegido, el PDF sale como siempre.
 */
class DisenoComprobantePdfTest extends TestCase
{
    use CreaEscenarioPos;

    private const DATOS = ['razon_social' => 'Agro Prueba SAC', 'nombre_comercial' => 'Agro Prueba', 'regimen_tributario' => 'MYPE'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenarioBase();
    }

    private function guardar(array $extra): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->admin)->put('/empresa', [...self::DATOS, 'rubro_codigo' => $this->empresa->rubro_codigo, ...$extra]);
    }

    /** El HTML que Snappy convertiría a PDF (no se llama a wkhtmltopdf). */
    private function html(PdfWrapper $pdf): string
    {
        return (string) (new ReflectionProperty(PdfWrapper::class, 'html'))->getValue($pdf);
    }

    public function test_la_pantalla_recibe_el_diseno_y_lo_guarda(): void
    {
        $this->actingAs($this->admin)->get('/empresa')->assertInertia(fn (Assert $p) => $p
            ->where('empresa.pdf_config', DisenoComprobante::PREDETERMINADO));

        $this->guardar(['pdf_config' => [
            'plantilla' => 'recuadros', 'color' => '#B91C1C', 'lema' => '  Venta de aceites y filtros  ', 'telefono' => '999 605 013',
            'correo' => 'ventas@prueba.pe', 'mostrar_codigo' => '1', 'pie' => "Gracias por su preferencia.\nGarantía de 7 días.",
            'tamano' => '115', 'reportes' => '1', 'margen_superior' => '8', 'margen_lateral' => '6', 'descripcion_mayusculas' => '1',
        ]])->assertSessionHas('success');

        // (jsonb no conserva el orden de las claves)
        $this->assertEquals([
            'plantilla' => 'recuadros', 'color' => '#b91c1c', 'lema' => 'Venta de aceites y filtros', 'telefono' => '999 605 013',
            'correo' => 'ventas@prueba.pe', 'mostrar_codigo' => true, 'pie' => "Gracias por su preferencia.\nGarantía de 7 días.",
            'tamano' => 115, 'reportes' => true, 'margen_superior' => 8, 'margen_lateral' => 6, 'descripcion_mayusculas' => true, 'borde' => 'fino',
        ], $this->empresa->fresh()->pdf_config);

        // guardar la empresa desde una pantalla que no envía el diseño no lo toca
        $this->guardar([])->assertSessionHas('success');
        $this->assertSame('recuadros', $this->empresa->fresh()->pdf_config['plantilla']);

        // todo en su valor predeterminado se guarda vacío: vuelve el diseño de siempre
        $this->guardar(['pdf_config' => ['plantilla' => 'clasica', 'color' => null, 'lema' => '', 'telefono' => null, 'correo' => null, 'mostrar_codigo' => '0', 'pie' => null]])
            ->assertSessionHas('success');
        $this->assertNull($this->empresa->fresh()->pdf_config);
    }

    public function test_no_guarda_un_diseno_con_datos_invalidos(): void
    {
        $this->guardar(['pdf_config' => ['plantilla' => 'otra', 'color' => 'rojo', 'correo' => 'sin-arroba', 'lema' => str_repeat('a', 161), 'pie' => str_repeat('b', 501)]])
            ->assertSessionHasErrors(['pdf_config.plantilla', 'pdf_config.color', 'pdf_config.correo', 'pdf_config.lema', 'pdf_config.pie']);
        $this->guardar(['pdf_config' => ['tamano' => 300, 'margen_superior' => 1, 'margen_lateral' => 60]])
            ->assertSessionHasErrors(['pdf_config.tamano', 'pdf_config.margen_superior', 'pdf_config.margen_lateral']);

        $this->assertNull($this->empresa->fresh()->pdf_config);
    }

    public function test_vista_previa_muestra_lo_elegido_sin_guardar_nada(): void
    {
        $consulta = http_build_query([
            'plantilla' => 'recuadros', 'color' => '#B91C1C', 'lema' => 'Venta de <b>aceites</b>', 'telefono' => '999 605 013',
            'correo' => 'ventas@prueba.pe', 'mostrar_codigo' => '1', 'pie' => 'Gracias por su preferencia.',
        ]);

        $this->actingAs($this->admin)->get("/empresa/comprobante-previa?{$consulta}")
            ->assertOk()
            ->assertSee('FACTURA ELECTRÓNICA')
            ->assertSee('CLIENTE DE EJEMPLO S.A.C.')
            // lo escrito por el usuario va escapado
            ->assertSee('Venta de &lt;b&gt;aceites&lt;/b&gt;', false)
            ->assertSee('Tel. 999 605 013 · ventas@prueba.pe')
            ->assertSee('Código')
            ->assertSee('P0001')
            ->assertSee('Gracias por su preferencia.')
            ->assertSee('border: 1.5px solid #b91c1c', false)
            ->assertSee('celda-emisor');

        // márgenes y mayúsculas en el ejemplo: 5 mm son 23.6 px de la hoja dibujada
        $this->actingAs($this->admin)->get('/empresa/comprobante-previa?margen_superior=5&margen_lateral=5&descripcion_mayusculas=1')
            ->assertOk()
            ->assertSee('padding: 23.6px 23.6px', false)
            ->assertSee('PRODUCTO DE EJEMPLO, PRESENTACIÓN GRANDE');

        // sin opciones: el diseño de siempre, sin columna de código ni pie
        $this->actingAs($this->admin)->get('/empresa/comprobante-previa')
            ->assertOk()
            ->assertSee('border: 2px solid '.DisenoComprobante::COLOR_BASE, false)
            ->assertSee('padding: 56.6px 66.1px', false)
            ->assertSee('Producto de ejemplo, presentación grande')
            ->assertDontSee('Código')
            ->assertDontSee('pie-texto">', false)
            ->assertDontSee('border-radius: 10px', false);

        // mientras se escribe, un campo a medias no rompe la vista previa: se omite
        $this->actingAs($this->admin)->get('/empresa/comprobante-previa?correo=ventas@&color=rojo&lema=Hola')
            ->assertOk()
            ->assertSee('Hola')
            ->assertDontSee('ventas@')
            ->assertDontSee('rojo');

        $this->assertNull($this->empresa->fresh()->pdf_config);
        $this->assertSame(0, Comprobante::where('empresa_id', $this->empresa->id)->count());

        // solo quien gestiona la empresa
        $cajero = $this->crearUsuario('cajero', 'caja'.random_int(1000, 9999).'@test.local');
        $this->actingAs($cajero)->get('/empresa/comprobante-previa')->assertForbidden();
    }

    public function test_el_pdf_de_una_venta_lleva_el_diseno_de_la_empresa(): void
    {
        $producto = $this->crearProducto(precio: 50.00);
        $this->darStock($producto, 20, 30.00);
        $this->abrirCaja(100);
        $this->actingAs($this->admin)->post('/pos/ventas', [
            'tipo_comprobante_codigo' => '00', 'cliente_id' => null, 'es_credito' => false,
            'items' => [['presentacion_id' => $producto->presentaciones->first()->id, 'cantidad' => 1, 'precio_unitario' => null]],
            'pagos' => [['medio_pago_codigo' => 'efectivo', 'monto' => 50.00, 'referencia' => null]],
        ])->assertSessionHas('success');
        $venta = Comprobante::where('empresa_id', $this->empresa->id)->orderByDesc('id')->firstOrFail();
        $codigo = Producto::findOrFail($producto->id)->codigo_interno;
        $this->assertNotEmpty($codigo);
        $pdf = app(ComprobantePdfService::class);

        // sin diseño elegido: como siempre (sin código, sin pie, color de siempre)
        $html = $this->html($pdf->a4($venta));
        $this->assertStringContainsString('border: 2px solid '.DisenoComprobante::COLOR_BASE, $html);
        $this->assertStringNotContainsString('>Código<', $html);
        $this->assertStringNotContainsString('pie-texto">', $html);

        $this->empresa->update(['pdf_config' => DisenoComprobante::paraGuardar([
            'plantilla' => 'recuadros', 'color' => '#0B3D91', 'lema' => 'Todo para tu motor', 'telefono' => '987 654 321',
            'mostrar_codigo' => true, 'pie' => 'Gracias por su compra.',
        ])]);
        $html = $this->html($pdf->a4(Comprobante::findOrFail($venta->id)));

        $this->assertStringContainsString('Todo para tu motor', $html);
        $this->assertStringContainsString('Tel. 987 654 321', $html);
        $this->assertStringContainsString('>Código<', $html);
        $this->assertStringContainsString($codigo, $html);
        $this->assertStringContainsString('Gracias por su compra.', $html);
        $this->assertStringContainsString('border: 1.5px solid #0b3d91', $html);
        // el PDF real no lleva los márgenes de la vista previa en pantalla
        $this->assertStringNotContainsString('body { padding:', $html);

        // en A5 sale la misma plantilla
        $this->assertStringContainsString('Todo para tu motor', $this->html($pdf->a4(Comprobante::findOrFail($venta->id), 'A5')));
    }

    public function test_tamano_de_letra_y_reportes_con_logo_y_color(): void
    {
        // tamaño de letra: cuánto se amplía la hoja entera
        $this->assertSame(1.25, DisenoComprobante::ampliacion(DisenoComprobante::normalizar(['tamano' => 125])));
        $this->assertSame(1.0, DisenoComprobante::ampliacion(DisenoComprobante::normalizar(null)));
        // fuera de rango se ajusta al límite; lo que no es un número, al de siempre
        $this->assertSame(150, DisenoComprobante::normalizar(['tamano' => 400])['tamano']);
        $this->assertSame(80, DisenoComprobante::normalizar(['tamano' => '10'])['tamano']);
        $this->assertSame(100, DisenoComprobante::normalizar(['tamano' => 'gigante'])['tamano']);
        // un diseño guardado antes de existir estas opciones sigue valiendo
        $this->assertSame([100, false], array_values(array_intersect_key(DisenoComprobante::normalizar(['plantilla' => 'recuadros']), ['tamano' => 1, 'reportes' => 1])));

        // reportes: sin la opción salen como siempre, con el verde de siempre y sin logo
        $datos = ['empresa' => $this->empresa, 'titulo' => 'Ventas', 'subtitulo' => 'Hoy', 'columnas' => ['A'], 'filas' => [['1']], 'resumen' => []];
        $html = view('pdf.reporte', $datos + ['diseno' => DisenoComprobante::normalizar(['color' => '#B91C1C']), 'logo' => null])->render();
        $this->assertStringContainsString('border-bottom: 2px solid #059669', $html);
        $this->assertStringNotContainsString('col-logo">', $html);

        $html = view('pdf.reporte', $datos + ['diseno' => DisenoComprobante::normalizar(['color' => '#B91C1C', 'reportes' => true]), 'logo' => 'data:image/png;base64,AAAA'])->render();
        $this->assertStringContainsString('background: #b91c1c; color: #ffffff', $html);
        $this->assertStringContainsString('col-logo"><img src="data:image/png;base64,AAAA"', $html);
    }

    public function test_texto_sobre_el_color_se_lee(): void
    {
        $this->assertSame('#ffffff', DisenoComprobante::textoSobre('#0b3d91'));
        $this->assertSame('#ffffff', DisenoComprobante::textoSobre('#b91c1c'));
        $this->assertSame(DisenoComprobante::COLOR_BASE, DisenoComprobante::textoSobre('#fde047'));
        $this->assertSame(DisenoComprobante::COLOR_BASE, DisenoComprobante::textoSobre('#ffffff'));
    }
}
