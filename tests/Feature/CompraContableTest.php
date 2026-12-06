<?php

namespace Tests\Feature;

use App\Models\CapaCosto;
use App\Models\Compra;
use App\Models\CuentaPorPagar;
use App\Models\PagoProveedor;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\TipoAfectacionIgv;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreaEscenarioPos;
use Tests\TestCase;

/**
 * "Datos para el contador" en compras (opción de la empresa): la compra guarda la base gravada, el IGV y lo no
 * gravado que figuran en el comprobante del proveedor. Es solo un dato: no toca el total, el costo ni la deuda.
 */
class CompraContableTest extends TestCase
{
    use CreaEscenarioPos;

    private Producto $gravado;

    private Producto $exonerado;

    private Proveedor $proveedor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenarioBase();
        $this->empresa->update(['compras_contable_activo' => true]);

        $this->gravado = $this->crearProducto(precio: 20, atributos: ['nombre' => 'Abono foliar']);
        $this->exonerado = $this->crearProducto(precio: 8, atributos: [
            'nombre' => 'Semilla de maíz',
            'tipo_afectacion_codigo' => TipoAfectacionIgv::where('afecto', false)->orderBy('codigo')->value('codigo'),
        ]);
        $this->proveedor = Proveedor::create(['empresa_id' => $this->empresa->id, 'razon_social' => 'Agro Insumos SAC', 'ruc' => '20100000001']);
    }

    /** 10 abonos a S/ 11.80 (118 con IGV) + 2 semillas a S/ 10 (20 sin IGV) = S/ 138. */
    private function comprar(array $extra = [])
    {
        return $this->actingAs($this->admin)->post('/compras', [
            'proveedor_id' => $this->proveedor->id,
            'tipo_comprobante_codigo' => '01',
            'serie_numero' => 'F001-'.random_int(100000, 999999),
            'fecha' => now()->toDateString(),
            'es_credito' => false,
            'items' => [
                ['presentacion_id' => $this->gravado->presentaciones->first()->id, 'cantidad' => 10, 'costo_unitario' => 11.80],
                ['presentacion_id' => $this->exonerado->presentaciones->first()->id, 'cantidad' => 2, 'costo_unitario' => 10],
            ],
            ...$extra,
        ]);
    }

    private function ultima(): Compra
    {
        return Compra::where('empresa_id', $this->empresa->id)->latest('id')->firstOrFail();
    }

    public function test_con_flag_guarda_el_desglose(): void
    {
        $this->comprar(['total_gravado' => 100, 'total_igv' => 18, 'total_no_gravado' => 20])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $compra = $this->ultima();
        $this->assertSame('138.00', $compra->total);
        $this->assertSame('100.00', $compra->total_gravado);
        $this->assertSame('18.00', $compra->total_igv);
        $this->assertSame('20.00', $compra->total_no_gravado);
        $this->assertTrue($compra->tieneDesglose());

        // lo que no se escribe vale 0; una diferencia de hasta 2 céntimos con el total se acepta (redondeo de la factura)
        $this->comprar(['total_gravado' => 116.95, 'total_igv' => 21.04])->assertSessionHasNoErrors()->assertSessionHas('success');
        $compra = $this->ultima();
        $this->assertSame('116.95', $compra->total_gravado);
        $this->assertSame('21.04', $compra->total_igv);
        $this->assertSame('0.00', $compra->total_no_gravado);
        $this->assertSame('138.00', $compra->total);

        // sin ninguno de los tres campos la compra entra sin desglose
        $this->comprar()->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertFalse($this->ultima()->tieneDesglose());
    }

    public function test_la_pantalla_recibe_la_opcion_y_que_productos_llevan_igv(): void
    {
        $this->actingAs($this->admin)->get('/compras/crear')->assertInertia(fn (Assert $p) => $p
            ->where('contable.igv', fn ($igv) => (float) $igv === 18.0)
            ->where('productos', fn ($productos) => collect($productos)->pluck('gravado', 'nombre')->all() === ['Abono foliar' => true, 'Semilla de maíz' => false]));
    }

    public function test_desglose_que_no_cuadra_se_rechaza(): void
    {
        // suma 130 y la compra es de 138
        $this->comprar(['total_gravado' => 100, 'total_igv' => 18, 'total_no_gravado' => 12])->assertSessionHasErrors('total_gravado');
        // 3 céntimos de diferencia ya no pasan
        $this->comprar(['total_gravado' => 100, 'total_igv' => 18, 'total_no_gravado' => 20.03])->assertSessionHasErrors('total_gravado');
        // negativos y textos
        $this->comprar(['total_gravado' => 158, 'total_igv' => -20, 'total_no_gravado' => 0])->assertSessionHasErrors('total_igv');
        $this->comprar(['total_gravado' => 'cien', 'total_igv' => 18, 'total_no_gravado' => 20])->assertSessionHasErrors('total_gravado');

        // nada se registró: ni compra, ni stock, ni capas
        $this->assertSame(0, Compra::where('empresa_id', $this->empresa->id)->count());
        $this->assertSame(0, CapaCosto::where('empresa_id', $this->empresa->id)->count());
        $this->assertEqualsWithDelta(0, $this->stockDe($this->gravado), 0.001);
    }

    public function test_desglose_automatico_lo_calcula_el_servidor_y_cuadra_exacto(): void
    {
        // la compra de siempre: 118 con IGV (100 + 18) y 20 sin IGV
        $this->comprar(['desglose_automatico' => true])->assertSessionHasNoErrors()->assertSessionHas('success');
        $compra = $this->ultima();
        $this->assertSame(['138.00', '100.00', '18.00', '20.00'], [$compra->total, $compra->total_gravado, $compra->total_igv, $compra->total_no_gravado]);

        // líneas que caen en medio céntimo (0.5 × 4.27 = 2.135) y costos de 3 decimales: el redondeo de la pantalla
        // puede dar un céntimo distinto por línea; el servidor usa su propio total y siempre suma exacto
        $fraccionados = collect(['Urea a granel', 'Sulfato a granel', 'Cal a granel'])
            ->map(fn ($nombre) => $this->crearProducto(precio: 9, atributos: ['nombre' => $nombre, 'permite_fraccion' => true]));
        $this->exonerado->update(['permite_fraccion' => true]);

        $this->comprar([
            'desglose_automatico' => true,
            'items' => [
                ...$fraccionados->map(fn (Producto $p) => ['presentacion_id' => $p->presentaciones->first()->id, 'cantidad' => 0.5, 'costo_unitario' => 4.27])->all(),
                ['presentacion_id' => $this->gravado->presentaciones->first()->id, 'cantidad' => 3, 'costo_unitario' => 7.125],
                ['presentacion_id' => $this->exonerado->presentaciones->first()->id, 'cantidad' => 1.5, 'costo_unitario' => 3.33],
            ],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $compra = $this->ultima();
        $centimos = fn ($importe) => (int) round((float) $importe * 100);
        $lineas = $compra->detalles()->get(['producto_id', 'total']);
        $conIgv = $lineas->where('producto_id', '!=', $this->exonerado->id)->sum(fn ($d) => $centimos($d->total));
        $sinIgv = $lineas->where('producto_id', $this->exonerado->id)->sum(fn ($d) => $centimos($d->total));

        $this->assertSame($centimos($compra->total), $conIgv + $sinIgv);
        // base + IGV + no gravado = total, al céntimo
        $this->assertSame($centimos($compra->total), $centimos($compra->total_gravado) + $centimos($compra->total_igv) + $centimos($compra->total_no_gravado));
        $this->assertSame($sinIgv, $centimos($compra->total_no_gravado));
        $this->assertSame($conIgv, $centimos($compra->total_gravado) + $centimos($compra->total_igv));
        $this->assertSame((int) round($conIgv / 1.18), $centimos($compra->total_gravado));

        // sin la marca y sin importes la compra sigue entrando sin desglose
        $this->comprar(['desglose_automatico' => false])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertFalse($this->ultima()->tieneDesglose());

        $this->comprar(['desglose_automatico' => 'quizá'])->assertSessionHasErrors('desglose_automatico');
    }

    public function test_lo_escrito_a_mano_manda_sobre_la_marca_automatica(): void
    {
        // importes a mano que cuadran: se guardan tal cual aunque llegue la marca
        $this->comprar(['desglose_automatico' => true, 'total_gravado' => 0, 'total_igv' => 0, 'total_no_gravado' => 138])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(['0.00', '0.00', '138.00'], [$this->ultima()->total_gravado, $this->ultima()->total_igv, $this->ultima()->total_no_gravado]);

        // importes a mano que no cuadran: se rechazan, la marca no los tapa
        $antes = Compra::where('empresa_id', $this->empresa->id)->count();
        $this->comprar(['desglose_automatico' => true, 'total_gravado' => 100, 'total_igv' => 18, 'total_no_gravado' => 12])
            ->assertSessionHasErrors(['total_gravado' => 'La base gravada, el IGV y lo no gravado suman S/ 130.00 y la compra es de S/ 138.00. Corrígelos para que sumen el total.']);
        $this->assertSame($antes, Compra::where('empresa_id', $this->empresa->id)->count());
    }

    public function test_sin_flag_ignora_el_desglose_enviado(): void
    {
        $this->empresa->update(['compras_contable_activo' => false]);

        // la marca de "calcúlalo tú" tampoco hace nada sin la opción
        $this->comprar(['desglose_automatico' => true])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertFalse($this->ultima()->tieneDesglose());

        // ni siquiera se valida: un desglose que no cuadra o con basura no estorba
        $this->comprar(['total_gravado' => 100, 'total_igv' => 18, 'total_no_gravado' => 20])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->comprar(['total_gravado' => 'cien', 'total_igv' => -5, 'total_no_gravado' => 999])->assertSessionHasNoErrors()->assertSessionHas('success');

        foreach (Compra::where('empresa_id', $this->empresa->id)->get() as $compra) {
            $this->assertNull($compra->total_gravado);
            $this->assertNull($compra->total_igv);
            $this->assertNull($compra->total_no_gravado);
            $this->assertSame('138.00', $compra->total);
        }

        $this->actingAs($this->admin)->get('/compras/crear')->assertInertia(fn (Assert $p) => $p->missing('contable')->missing('productos.0.gravado'));
    }

    public function test_el_desglose_no_cambia_el_costo_de_la_capa_ni_la_deuda(): void
    {
        // a crédito, con un desglose distinto del que saldría de las líneas (toda la compra como no gravada)
        $this->comprar(['es_credito' => true, 'total_gravado' => 0, 'total_igv' => 0, 'total_no_gravado' => 138])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $credito = $this->ultima();

        $this->assertSame('138.00', $credito->total);
        $this->assertEqualsWithDelta(138.00, (float) CuentaPorPagar::where('compra_id', $credito->id)->value('monto_total'), 0.001);
        // el costo de la capa es el costo escrito (con IGV), no la base
        $this->assertEqualsWithDelta(11.80, (float) CapaCosto::where('producto_id', $this->gravado->id)->value('costo_unitario'), 0.000001);
        $this->assertEqualsWithDelta(10.00, (float) CapaCosto::where('producto_id', $this->exonerado->id)->value('costo_unitario'), 0.000001);
        $this->assertEqualsWithDelta(10, $this->stockDe($this->gravado), 0.001);

        // al contado y pagada con la caja: sale el total, no la base
        $this->abrirCaja();
        $this->comprar(['pagar_desde_caja' => true, 'medio_pago_codigo' => 'efectivo', 'total_gravado' => 100, 'total_igv' => 18, 'total_no_gravado' => 20])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $contado = $this->ultima();
        $this->assertEqualsWithDelta(138.00, (float) PagoProveedor::where('compra_id', $contado->id)->value('monto'), 0.001);
        $this->assertSame(0, CuentaPorPagar::where('compra_id', $contado->id)->count());
        $this->assertSame([11.8, 11.8], CapaCosto::where('producto_id', $this->gravado->id)->pluck('costo_unitario')->map(fn ($c) => (float) $c)->all());
    }

    public function test_el_pdf_muestra_base_e_igv_solo_si_existen(): void
    {
        $this->comprar(['total_gravado' => 100, 'total_igv' => 18, 'total_no_gravado' => 20])->assertSessionHas('success');
        $con = $this->ultima();
        $this->comprar()->assertSessionHas('success');
        $sin = $this->ultima();

        $html = fn (Compra $c) => view('pdf.compra', ['compra' => $c->load(['proveedor', 'usuario', 'sucursal', 'detalles.producto', 'detalles.presentacion']), 'empresa' => $this->empresa])->render();

        $this->assertStringContainsString('Base gravada', $html($con));
        $this->assertStringContainsString('S/ 100.00', $html($con));
        $this->assertStringContainsString('S/ 18.00', $html($con));
        $this->assertStringContainsString('No gravado', $html($con));
        // como en una factura: base, IGV y no gravado encima del total, que es la última fila
        $posicion = fn (string $texto) => strpos($html($con), $texto);
        $this->assertLessThan($posicion('IGV</td>'), $posicion('Base gravada'));
        $this->assertLessThan($posicion('No gravado'), $posicion('IGV</td>'));
        $this->assertLessThan($posicion('>TOTAL<'), $posicion('No gravado'));
        $this->assertStringNotContainsString('<tr', substr($html($con), $posicion('>TOTAL<')));
        // sin desglose la fila del total es la de siempre
        $this->assertStringContainsString('<tr class="total-fila">', $html($sin));
        $this->assertStringNotContainsString('Base gravada', $html($sin));
        $this->assertStringNotContainsString('<tr class="desglose-fila">', $html($sin));

        $pdf = $this->actingAs($this->admin)->get("/compras/{$con->id}/pdf");
        $pdf->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_el_interruptor_se_guarda_en_la_empresa(): void
    {
        $this->empresa->update(['compras_contable_activo' => false]);
        $datos = ['razon_social' => $this->empresa->razon_social, 'regimen_tributario' => 'MYPE', 'rubro_codigo' => $this->empresa->rubro_codigo];

        $this->actingAs($this->admin)->get('/empresa')->assertInertia(fn (Assert $p) => $p->where('empresa.compras_contable_activo', false)->etc());

        $this->actingAs($this->admin)->put('/empresa', [...$datos, 'compras_contable_activo' => true])->assertSessionHasNoErrors();
        $this->assertTrue((bool) $this->empresa->fresh()->compras_contable_activo);

        // un formulario que no conoce la opción no la apaga
        $this->actingAs($this->admin)->put('/empresa', $datos)->assertSessionHasNoErrors();
        $this->assertTrue((bool) $this->empresa->fresh()->compras_contable_activo);

        $this->actingAs($this->admin)->put('/empresa', [...$datos, 'compras_contable_activo' => false])->assertSessionHasNoErrors();
        $this->assertFalse((bool) $this->empresa->fresh()->compras_contable_activo);
    }
}
