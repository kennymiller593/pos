<?php

namespace Tests\Feature;

use App\Models\CapaCosto;
use App\Models\Compra;
use App\Models\CuentaPorPagar;
use App\Models\MovimientoInventario;
use App\Models\PagoProveedor;
use App\Models\Producto;
use App\Models\Proveedor;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreaEscenarioPos;
use Tests\TestCase;

/**
 * Los "Datos para el contador" en compras son opcionales: una empresa que no los activó (todas las que ya estaban)
 * debe registrar sus compras exactamente igual que antes. Estos tests fijan ese comportamiento.
 */
class RegresionComprasTest extends TestCase
{
    use CreaEscenarioPos;

    private const COLUMNAS = ['total_gravado', 'total_igv', 'total_no_gravado'];

    private Producto $producto;

    private Proveedor $proveedor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenarioBase();

        $this->producto = $this->crearProducto(precio: 13.00, atributos: ['nombre' => 'Abono foliar']);
        $this->proveedor = Proveedor::create(['empresa_id' => $this->empresa->id, 'razon_social' => 'Agro Insumos SAC', 'ruc' => '20100000001']);
    }

    /** 2 cajas x12 a S/ 96 (costo base 8.00) + 5 unidades a S/ 8.50 = S/ 234.50, como la pantalla de hoy (sin campos nuevos). */
    private function comprar(array $extra = [])
    {
        $caja12 = $this->producto->presentaciones()->where('nombre', 'Caja x12')->first()
            ?? $this->agregarPresentacion($this->producto, 'Caja x12', 12, 145.00);

        return $this->actingAs($this->admin)->post('/compras', [
            'proveedor_id' => $this->proveedor->id,
            'tipo_comprobante_codigo' => '01',
            'serie_numero' => 'F001-'.random_int(100000, 999999),
            'fecha' => now()->toDateString(),
            'es_credito' => false,
            'items' => [
                ['presentacion_id' => $caja12->id, 'cantidad' => 2, 'costo_unitario' => 96.00],
                ['presentacion_id' => $this->producto->presentaciones->first()->id, 'cantidad' => 5, 'costo_unitario' => 8.50],
            ],
            ...$extra,
        ]);
    }

    private function ultima(): Compra
    {
        return Compra::where('empresa_id', $this->empresa->id)->latest('id')->firstOrFail();
    }

    private function assertSinDesglose(Compra $compra): void
    {
        $fila = DB::table('compras')->where('id', $compra->id)->first();
        foreach (self::COLUMNAS as $columna) {
            $this->assertNull($fila->{$columna}, "{$columna} debe quedar vacío");
        }
        $this->assertEqualsWithDelta(234.50, (float) $fila->total, 0.001);
        $this->assertSame('registrada', $fila->estado);
    }

    public function test_la_opcion_nace_apagada(): void
    {
        $this->assertFalse((bool) $this->empresa->fresh()->compras_contable_activo);
        $this->assertFalse((bool) DB::table('empresas')->where('id', $this->empresa->id)->value('compras_contable_activo'));
    }

    public function test_compra_al_contado_queda_igual(): void
    {
        $this->comprar()->assertRedirect(route('compras.index'))
            ->assertSessionHas('success', 'Compra registrada por S/ 234.50. Stock actualizado.');

        $compra = $this->ultima();
        $this->assertSinDesglose($compra);
        $this->assertSame(2, $compra->detalles()->count());

        // inventario de siempre: stock en unidad base y capas FIFO con el costo escrito llevado a la unidad base
        $this->assertEqualsWithDelta(29, $this->stockDe($this->producto), 0.001);
        $this->assertSame([8.0, 8.5], CapaCosto::where('producto_id', $this->producto->id)->orderBy('costo_unitario')->pluck('costo_unitario')->map(fn ($c) => (float) $c)->all());
        $this->assertSame(2, MovimientoInventario::where('producto_id', $this->producto->id)->where('tipo', 'compra')->count());

        // al contado y sin caja: ni deuda ni pago
        $this->assertSame(0, CuentaPorPagar::where('compra_id', $compra->id)->count());
        $this->assertSame(0, PagoProveedor::where('compra_id', $compra->id)->count());
    }

    public function test_compra_a_credito_deja_la_deuda_por_el_total(): void
    {
        $this->comprar(['es_credito' => true, 'fecha_vencimiento' => now()->addDays(30)->toDateString()])->assertSessionHas('success');

        $compra = $this->ultima();
        $this->assertSinDesglose($compra);

        $cuenta = CuentaPorPagar::where('compra_id', $compra->id)->firstOrFail();
        $this->assertEqualsWithDelta(234.50, (float) $cuenta->monto_total, 0.001);
        $this->assertSame($this->proveedor->id, $cuenta->proveedor_id);
        $this->assertSame(0, PagoProveedor::where('compra_id', $compra->id)->count());
    }

    public function test_compra_pagada_con_la_caja_resta_el_total(): void
    {
        $apertura = $this->abrirCaja(500);
        $this->comprar(['pagar_desde_caja' => true, 'medio_pago_codigo' => 'efectivo'])
            ->assertSessionHas('success', 'Compra registrada por S/ 234.50. Stock actualizado. El total se restó de tu caja.');

        $compra = $this->ultima();
        $this->assertSinDesglose($compra);

        $pago = PagoProveedor::where('compra_id', $compra->id)->firstOrFail();
        $this->assertEqualsWithDelta(234.50, (float) $pago->monto, 0.001);
        $this->assertSame($apertura->id, $pago->apertura_id);
        $this->assertSame(0, CuentaPorPagar::where('compra_id', $compra->id)->count());
    }

    public function test_el_desglose_enviado_sin_la_opcion_no_se_guarda_ni_se_valida(): void
    {
        $this->comprar(['total_gravado' => 198.73, 'total_igv' => 35.77, 'total_no_gravado' => 0])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSinDesglose($this->ultima());

        $this->comprar(['total_gravado' => 'x', 'total_igv' => -1, 'total_no_gravado' => 5])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSinDesglose($this->ultima());
    }

    public function test_la_pantalla_de_registrar_compra_no_recibe_nada_nuevo(): void
    {
        $this->agregarPresentacion($this->producto, 'Caja x12', 12, 145.00);

        // lo propio de cada pantalla = sus props menos las compartidas (las de cualquier página, p. ej. el listado)
        $props = fn (string $url) => array_keys($this->actingAs($this->admin)->get($url)->viewData('page')['props']);
        $propias = array_values(array_diff($props('/compras/crear'), $props('/compras')));
        sort($propias);
        $this->assertSame(['caja', 'mediosPago', 'productos', 'sucursalDestino', 'sucursales', 'tiposComprobante'], $propias);

        $this->actingAs($this->admin)->get('/compras/crear')->assertInertia(fn (Assert $p) => $p
            ->component('Compras/Crear')
            ->missing('contable')
            ->where('productos.0', fn ($producto) => collect($producto)->keys()->sort()->values()->all() === [
                'codigo_interno', 'controla_lote', 'controla_serie', 'controla_stock', 'id', 'imagen_url', 'lotes_recientes', 'nombre', 'permite_fraccion', 'presentaciones',
            ])
            ->where('productos.0.presentaciones.0', fn ($presentacion) => collect($presentacion)->keys()->sort()->values()->all() === [
                'codigo_barras', 'es_default', 'factor_conversion', 'id', 'nombre', 'ultimo_costo',
            ]));
    }

    public function test_el_pdf_de_la_compra_no_trae_filas_nuevas(): void
    {
        $this->comprar()->assertSessionHas('success');
        $compra = $this->ultima()->load(['proveedor', 'usuario', 'sucursal', 'detalles.producto', 'detalles.presentacion']);

        $html = view('pdf.compra', ['compra' => $compra, 'empresa' => $this->empresa])->render();

        $this->assertStringContainsString('S/ 234.50', $html);
        $this->assertStringNotContainsString('Base gravada', $html);
        $this->assertStringNotContainsString('IGV', $html);
        $this->assertStringNotContainsString('No gravado', $html);
        $this->assertStringNotContainsString('<tr class="desglose-fila">', $html);
        // después del total no hay más filas
        $this->assertSame(1, substr_count($html, '<tr class="total-fila">'));
        $this->assertStringNotContainsString('<tr', substr($html, strpos($html, '<tr class="total-fila">') + 10));

        $pdf = $this->actingAs($this->admin)->get("/compras/{$compra->id}/pdf");
        $pdf->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_los_reportes_de_compras_funcionan_sin_la_opcion(): void
    {
        $this->comprar(['serie_numero' => 'F001-000123'])->assertSessionHas('success');

        // el Registro de compras sale igual, con la base y el IGV en blanco y su aviso
        $this->actingAs($this->admin)->get('/reportes?tipo=libro_compras')->assertInertia(fn (Assert $p) => $p
            ->has('datos.filas', 1)
            ->where('datos.filas.0.2', 'F001')->where('datos.filas.0.3', '000123')
            ->where('datos.filas.0.6', '')->where('datos.filas.0.7', '')->where('datos.filas.0.8', '')
            ->where('datos.filas.0.9', '234.50')
            // ninguna trae desglose: las tarjetas no dicen "S/ 0.00", y el aviso cuenta dónde se activa
            ->where('datos.resumen.1', ['etiqueta' => 'Base gravada', 'valor' => '—'])
            ->where('datos.resumen.2', ['etiqueta' => 'IGV', 'valor' => '—'])
            ->where('datos.resumen.3', ['etiqueta' => 'No gravado', 'valor' => '—'])
            ->where('datos.resumen.4', ['etiqueta' => 'Total', 'valor' => 'S/ 234.50'])
            ->where('datos.resumen.5', ['etiqueta' => 'Sin base ni IGV', 'valor' => '1 compra'])
            ->where('datos.nota', '1 compra sale con la base y el IGV en blanco porque se registró sin los datos para el contador. Para esa, tu contador toma los importes de la factura. Las sumas de arriba solo cuentan las compras que sí los tienen. Para que las próximas salgan completas, activa «Datos para el contador en compras» en Configuración → Empresa.'));
    }

    public function test_la_marca_de_desglose_automatico_sin_la_opcion_no_hace_nada(): void
    {
        // la pantalla sin la opción no la envía; si llegara (incluso con basura), ni se valida ni calcula nada
        $this->comprar(['desglose_automatico' => true])->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Compra registrada por S/ 234.50. Stock actualizado.');
        $this->assertSinDesglose($this->ultima());

        $this->comprar(['desglose_automatico' => 'quizá'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSinDesglose($this->ultima());
    }

    private function assertSinPercepcion(Compra $compra): void
    {
        $fila = DB::table('compras')->where('id', $compra->id)->first();
        $this->assertNull($fila->percepcion_monto, 'percepcion_monto debe quedar vacío');
        $this->assertNull($fila->percepcion_porcentaje, 'percepcion_porcentaje debe quedar vacío');
        $this->assertEqualsWithDelta(234.50, (float) $fila->total, 0.001);
    }

    public function test_la_percepcion_enviada_sin_la_opcion_no_se_guarda_ni_cambia_la_deuda_ni_la_caja(): void
    {
        $apertura = $this->abrirCaja(500);
        $percepcion = ['percepcion_porcentaje' => 2, 'percepcion_monto' => 4.69];

        $this->comprar(['es_credito' => true, ...$percepcion])->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Compra registrada por S/ 234.50. Stock actualizado.');
        $credito = $this->ultima();
        $this->assertSinDesglose($credito);
        $this->assertSinPercepcion($credito);
        $this->assertEqualsWithDelta(234.50, (float) CuentaPorPagar::where('compra_id', $credito->id)->value('monto_total'), 0.001);

        $this->comprar(['pagar_desde_caja' => true, 'medio_pago_codigo' => 'efectivo', ...$percepcion])->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Compra registrada por S/ 234.50. Stock actualizado. El total se restó de tu caja.');
        $contado = $this->ultima();
        $this->assertSinPercepcion($contado);
        $pago = PagoProveedor::where('compra_id', $contado->id)->firstOrFail();
        $this->assertEqualsWithDelta(234.50, (float) $pago->monto, 0.001);
        $this->assertSame($apertura->id, $pago->apertura_id);

        // basura en esos campos tampoco se valida
        $this->comprar(['percepcion_porcentaje' => 'x', 'percepcion_monto' => -1])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSinPercepcion($this->ultima());

        // el costo del inventario es el de siempre en las tres compras
        $this->assertSame([8.0, 8.5], CapaCosto::where('producto_id', $this->producto->id)->pluck('costo_unitario')->map(fn ($c) => (float) $c)->unique()->sort()->values()->all());
    }

    public function test_con_la_opcion_encendida_y_sin_percepcion_todo_queda_igual(): void
    {
        $this->empresa->update(['compras_contable_activo' => true]);
        $this->admin->unsetRelation('empresa');
        $apertura = $this->abrirCaja(500);

        // al contado y sin caja
        $this->comprar()->assertRedirect(route('compras.index'))
            ->assertSessionHas('success', 'Compra registrada por S/ 234.50. Stock actualizado.');
        $compra = $this->ultima();
        $this->assertSinDesglose($compra);
        $this->assertSinPercepcion($compra);
        $this->assertSame(0, CuentaPorPagar::where('compra_id', $compra->id)->count());
        $this->assertSame(0, PagoProveedor::where('compra_id', $compra->id)->count());
        $this->assertEqualsWithDelta(29, $this->stockDe($this->producto), 0.001);
        $this->assertSame([8.0, 8.5], CapaCosto::where('producto_id', $this->producto->id)->orderBy('costo_unitario')->pluck('costo_unitario')->map(fn ($c) => (float) $c)->all());

        // al crédito: la deuda por el total
        $this->comprar(['es_credito' => true, 'fecha_vencimiento' => now()->addDays(30)->toDateString()])
            ->assertSessionHas('success', 'Compra registrada por S/ 234.50. Stock actualizado.');
        $credito = $this->ultima();
        $this->assertSinPercepcion($credito);
        $this->assertEqualsWithDelta(234.50, (float) CuentaPorPagar::where('compra_id', $credito->id)->value('monto_total'), 0.001);

        // pagada con la caja: sale el total
        $this->comprar(['pagar_desde_caja' => true, 'medio_pago_codigo' => 'efectivo'])
            ->assertSessionHas('success', 'Compra registrada por S/ 234.50. Stock actualizado. El total se restó de tu caja.');
        $contado = $this->ultima();
        $this->assertSinPercepcion($contado);
        $pago = PagoProveedor::where('compra_id', $contado->id)->firstOrFail();
        $this->assertEqualsWithDelta(234.50, (float) $pago->monto, 0.001);
        $this->assertSame($apertura->id, $pago->apertura_id);

        // el PDF no trae filas de percepción y los reportes no añaden su columna
        $html = view('pdf.compra', ['compra' => $contado->load(['proveedor', 'usuario', 'sucursal', 'detalles.producto', 'detalles.presentacion']), 'empresa' => $this->empresa])->render();
        $this->assertStringNotContainsString('Percepción', $html);
        $this->assertStringNotContainsString('TOTAL A PAGAR', $html);
        $this->assertSame(1, substr_count($html, '<tr class="total-fila">'));

        $this->actingAs($this->admin)->get('/reportes?tipo=compras')->assertInertia(fn (Assert $p) => $p
            ->where('datos.columnas', ['Fecha', 'Comprobante', 'Tipo', 'Proveedor', 'Condición', 'Total'])
            ->has('datos.resumen', 2));
        $this->actingAs($this->admin)->get('/reportes?tipo=libro_compras')->assertInertia(fn (Assert $p) => $p
            ->where('datos.columnas', ['Fecha', 'Tipo', 'Serie', 'Número', 'RUC', 'Proveedor', 'Base gravada', 'IGV', 'No gravado', 'Total', 'Condición']));
        $this->actingAs($this->admin)->get('/cuentas-por-pagar')->assertInertia(fn (Assert $p) => $p
            ->has('cuentas.data', 1)->missing('cuentas.data.0.percepcion'));
    }
}
