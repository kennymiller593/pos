<?php

namespace Tests\Feature;

use App\Models\Auditoria;
use App\Models\CapaCosto;
use App\Models\Compra;
use App\Models\CuentaPorPagar;
use App\Models\PagoProveedor;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\TipoAfectacionIgv;
use App\Services\CajaService;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use Tests\Concerns\CreaEscenarioPos;
use Tests\Concerns\LeeExcel;
use Tests\TestCase;

/**
 * Percepción en compras (dentro de "Datos para el contador en compras"): el proveedor cobra, aparte del total de
 * su comprobante, un porcentaje que se suma a lo que se le paga (deuda o caja). No cambia el total de la compra
 * ni entra al costo del inventario.
 */
class PercepcionCompraTest extends TestCase
{
    use CreaEscenarioPos;
    use LeeExcel;

    private Producto $gravado;

    private Producto $exonerado;

    private Proveedor $proveedor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenarioBase();
        $this->activar(true);

        $this->gravado = $this->crearProducto(precio: 20, atributos: ['nombre' => 'Abono foliar']);
        $this->exonerado = $this->crearProducto(precio: 8, atributos: [
            'nombre' => 'Semilla de maíz',
            'tipo_afectacion_codigo' => TipoAfectacionIgv::where('afecto', false)->orderBy('codigo')->value('codigo'),
        ]);
        $this->proveedor = Proveedor::create(['empresa_id' => $this->empresa->id, 'razon_social' => 'Agro Insumos SAC', 'ruc' => '20100000001']);
    }

    private function activar(bool $activo): void
    {
        $this->empresa->update(['compras_contable_activo' => $activo]);
        $this->admin->unsetRelation('empresa');
    }

    /** 10 abonos a S/ 11.80 (118 con IGV) + 2 semillas a S/ 10 (20 sin IGV) = S/ 138. Su 2 % de percepción: S/ 2.76. */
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

    private const PERCEPCION = ['percepcion_porcentaje' => 2, 'percepcion_monto' => 2.76];

    private function ultima(): Compra
    {
        return Compra::where('empresa_id', $this->empresa->id)->latest('id')->firstOrFail();
    }

    private function totalCompras(): int
    {
        return Compra::where('empresa_id', $this->empresa->id)->count();
    }

    /** Costos de las capas de un producto, en el orden en que entraron. */
    private function costosDe(Producto $producto): array
    {
        return CapaCosto::where('producto_id', $producto->id)->orderBy('id')->pluck('costo_unitario')->map(fn ($c) => (float) $c)->all();
    }

    private function efectivoEsperado($apertura): float
    {
        return (float) app(CajaService::class)->resumen($apertura->fresh())['esperado'];
    }

    public function test_percepcion_aumenta_la_deuda_pero_no_el_costo_fifo(): void
    {
        $this->comprar(['es_credito' => true, 'fecha_vencimiento' => now()->addDays(30)->toDateString(), ...self::PERCEPCION])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Compra registrada por S/ 138.00 más S/ 2.76 de percepción: S/ 140.76 a pagar al proveedor. Stock actualizado. La deuda quedó por el total a pagar.');

        $compra = $this->ultima();
        // el total de la compra sigue siendo el del comprobante, sin la percepción
        $this->assertSame('138.00', $compra->total);
        $this->assertSame('2.76', $compra->percepcion_monto);
        $this->assertSame('2.00', $compra->percepcion_porcentaje);
        $this->assertTrue($compra->tienePercepcion());
        $this->assertEqualsWithDelta(140.76, $compra->totalAPagar(), 0.001);

        // la deuda nace por lo que se le paga al proveedor
        $cuenta = CuentaPorPagar::where('compra_id', $compra->id)->firstOrFail();
        $this->assertEqualsWithDelta(140.76, (float) $cuenta->monto_total, 0.001);
        $this->assertEqualsWithDelta(0, (float) $cuenta->monto_pagado, 0.001);
        $this->assertSame(0, PagoProveedor::where('compra_id', $compra->id)->count());

        // el costo del inventario es el de siempre: la percepción no entra en las capas, las líneas ni el stock
        $this->assertSame([11.8], $this->costosDe($this->gravado));
        $this->assertSame([10.0], $this->costosDe($this->exonerado));
        $this->assertEqualsWithDelta(10, $this->stockDe($this->gravado), 0.001);
        $this->assertEqualsWithDelta(2, $this->stockDe($this->exonerado), 0.001);
        $lineas = $compra->detalles()->orderByDesc('total')->get();
        $this->assertSame(['118.00', '20.00'], $lineas->pluck('total')->all());
        $this->assertSame([11.8, 10.0], $lineas->pluck('costo_unitario')->map(fn ($c) => (float) $c)->all());
        $this->assertEqualsWithDelta(138.00, (float) $lineas->sum('total'), 0.001);
        $this->assertSame([11.8], DB::table('movimientos_inventario')->where('producto_id', $this->gravado->id)->where('tipo', 'compra')->pluck('costo_unitario')->map(fn ($c) => (float) $c)->all());

        // Cuentas por pagar anota cuánto de la deuda es percepción
        $this->actingAs($this->admin)->get('/cuentas-por-pagar')->assertInertia(fn (Assert $p) => $p
            ->has('cuentas.data', 1)
            ->where('cuentas.data.0.monto_total', '140.76')
            ->where('cuentas.data.0.percepcion', fn ($percepcion) => abs((float) $percepcion - 2.76) < 0.001));
    }

    public function test_percepcion_al_contado_sale_de_caja_con_el_total_a_pagar(): void
    {
        $apertura = $this->abrirCaja(500);

        $this->comprar(['pagar_desde_caja' => true, 'medio_pago_codigo' => 'efectivo', ...self::PERCEPCION])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Compra registrada por S/ 138.00 más S/ 2.76 de percepción: S/ 140.76 a pagar al proveedor. Stock actualizado. El total a pagar se restó de tu caja.');

        $compra = $this->ultima();
        $this->assertSame('138.00', $compra->total);

        $pago = PagoProveedor::where('compra_id', $compra->id)->firstOrFail();
        $this->assertEqualsWithDelta(140.76, (float) $pago->monto, 0.001);
        $this->assertSame($apertura->id, $pago->apertura_id);
        $this->assertSame(0, CuentaPorPagar::where('compra_id', $compra->id)->count());
        $this->assertEqualsWithDelta(500 - 140.76, $this->efectivoEsperado($apertura), 0.001);

        // la auditoría del pago guarda lo que salió y cuánto fue percepción
        $auditoria = Auditoria::where('accion', 'caja.pago_compra')->where('entidad_id', $compra->id)->firstOrFail();
        $this->assertEqualsWithDelta(140.76, (float) $auditoria->detalle['monto'], 0.001);
        $this->assertEqualsWithDelta(2.76, (float) $auditoria->detalle['percepcion'], 0.001);

        // el detalle del movimiento de caja separa el total del comprobante, la percepción y lo pagado
        $detalle = $this->actingAs($this->admin)->getJson("/caja/movimientos/detalle?tipo=compra&id={$compra->id}")->assertOk()->json();
        $this->assertEqualsWithDelta(138.00, $detalle['total'], 0.001);
        $this->assertSame('Percepción (2 %)', $detalle['percepcion']['etiqueta']);
        $this->assertEqualsWithDelta(2.76, $detalle['percepcion']['monto'], 0.001);
        $this->assertEqualsWithDelta(140.76, $detalle['percepcion']['total_a_pagar'], 0.001);
        $this->assertEqualsWithDelta(140.76, $detalle['pagos'][0]['monto'], 0.001);

        $this->assertSame([11.8], $this->costosDe($this->gravado));
    }

    public function test_contado_sin_pagar_desde_caja_solo_la_guarda(): void
    {
        $apertura = $this->abrirCaja(500);

        $this->comprar(self::PERCEPCION)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Compra registrada por S/ 138.00 más S/ 2.76 de percepción: S/ 140.76 a pagar al proveedor. Stock actualizado.');

        $compra = $this->ultima();
        $this->assertSame(['138.00', '2.76', '2.00'], [$compra->total, $compra->percepcion_monto, $compra->percepcion_porcentaje]);
        // ni deuda ni pago: la caja no se mueve
        $this->assertSame(0, CuentaPorPagar::where('compra_id', $compra->id)->count());
        $this->assertSame(0, PagoProveedor::where('compra_id', $compra->id)->count());
        $this->assertEqualsWithDelta(500, $this->efectivoEsperado($apertura), 0.001);
        $this->assertSame([11.8], $this->costosDe($this->gravado));

        // la lista de compras la trae para mostrarla junto al total
        $this->actingAs($this->admin)->get('/compras')->assertInertia(fn (Assert $p) => $p
            ->where('compras.data.0.total', '138.00')
            ->where('compras.data.0.percepcion_monto', '2.76')
            ->where('compras.data.0.percepcion_porcentaje', '2.00'));
    }

    public function test_anular_devuelve_a_caja_el_total_pagado_y_borra_la_deuda(): void
    {
        // pagada con la caja: al anular vuelve todo lo que salió (total + percepción)
        $apertura = $this->abrirCaja(500);
        $this->comprar(['pagar_desde_caja' => true, 'medio_pago_codigo' => 'efectivo', ...self::PERCEPCION])->assertSessionHas('success');
        $contado = $this->ultima();
        $this->assertEqualsWithDelta(359.24, $this->efectivoEsperado($apertura), 0.001);

        $this->actingAs($this->admin)->post("/compras/{$contado->id}/anular", ['motivo' => 'Se registró dos veces'])->assertSessionHas('success');
        $this->assertSame('anulada', $contado->fresh()->estado);
        $this->assertSame(0, PagoProveedor::where('compra_id', $contado->id)->count());
        $this->assertEqualsWithDelta(500, $this->efectivoEsperado($apertura), 0.001);
        $this->assertEqualsWithDelta(0, $this->stockDe($this->gravado), 0.001);
        $this->assertSame([], $this->costosDe($this->gravado));

        // al crédito: la deuda (con su percepción) desaparece
        $this->comprar(['es_credito' => true, ...self::PERCEPCION])->assertSessionHas('success');
        $credito = $this->ultima();
        $this->assertEqualsWithDelta(140.76, (float) CuentaPorPagar::where('compra_id', $credito->id)->value('monto_total'), 0.001);

        $this->actingAs($this->admin)->post("/compras/{$credito->id}/anular", ['motivo' => 'Proveedor equivocado'])->assertSessionHas('success');
        $this->assertSame('anulada', $credito->fresh()->estado);
        $this->assertSame(0, CuentaPorPagar::where('compra_id', $credito->id)->count());
        $this->assertEqualsWithDelta(0, $this->stockDe($this->gravado), 0.001);
        $this->assertEqualsWithDelta(500, $this->efectivoEsperado($apertura), 0.001);
    }

    public function test_pagar_la_deuda_completa_incluye_la_percepcion(): void
    {
        $this->comprar(['es_credito' => true, ...self::PERCEPCION])->assertSessionHas('success');
        $cuenta = CuentaPorPagar::where('compra_id', $this->ultima()->id)->firstOrFail();
        $apertura = $this->abrirCaja(500);

        // el saldo es el total a pagar: un céntimo más ya no pasa
        $this->actingAs($this->admin)->post("/cuentas-por-pagar/{$cuenta->id}/pagar", ['monto' => 140.77, 'medio_pago_codigo' => 'efectivo'])
            ->assertSessionHasErrors('monto');

        // pagar solo el total del comprobante deja pendiente la percepción
        $this->actingAs($this->admin)->post("/cuentas-por-pagar/{$cuenta->id}/pagar", ['monto' => 138, 'medio_pago_codigo' => 'efectivo'])
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Pago registrado. Saldo restante: S/ 2.76.');
        $this->assertSame('parcial', $cuenta->fresh()->estado);

        $this->actingAs($this->admin)->post("/cuentas-por-pagar/{$cuenta->id}/pagar", ['monto' => 2.76, 'medio_pago_codigo' => 'efectivo'])
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Pago registrado. ¡Deuda saldada!');

        $cuenta->refresh();
        $this->assertSame('pagado', $cuenta->estado);
        $this->assertEqualsWithDelta(140.76, (float) $cuenta->monto_pagado, 0.001);
        $this->assertEqualsWithDelta(140.76, (float) PagoProveedor::where('cuenta_id', $cuenta->id)->sum('monto'), 0.001);
        $this->assertEqualsWithDelta(500 - 140.76, $this->efectivoEsperado($apertura), 0.001);
    }

    public function test_percepcion_mayor_al_total_cero_o_negativa_se_rechaza(): void
    {
        // mayor que el total del comprobante (138)
        $this->comprar(['percepcion_monto' => 138.01])
            ->assertSessionHasErrors(['percepcion_monto' => 'La percepción (S/ 138.01) no puede ser mayor que el total del comprobante (S/ 138.00).']);
        $this->comprar(['es_credito' => true, 'percepcion_porcentaje' => 2, 'percepcion_monto' => 500])->assertSessionHasErrors('percepcion_monto');
        // cero, negativa o texto
        $this->comprar(['percepcion_monto' => 0])
            ->assertSessionHasErrors(['percepcion_monto' => 'La percepción debe ser mayor a 0. Si tu proveedor no te la cobró, deja la casilla vacía.']);
        $this->comprar(['percepcion_monto' => -2.76])->assertSessionHasErrors('percepcion_monto');
        $this->comprar(['percepcion_monto' => 'dos'])->assertSessionHasErrors('percepcion_monto');

        // nada se registró: ni compra, ni deuda, ni stock, ni capas
        $this->assertSame(0, $this->totalCompras());
        $this->assertSame(0, CuentaPorPagar::where('empresa_id', $this->empresa->id)->count());
        $this->assertSame(0, CapaCosto::where('empresa_id', $this->empresa->id)->count());
        $this->assertEqualsWithDelta(0, $this->stockDe($this->gravado), 0.001);

        // justo el total sí pasa (el tope es "no mayor que el total")
        $this->comprar(['percepcion_monto' => 138])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('138.00', $this->ultima()->percepcion_monto);
    }

    public function test_porcentaje_fuera_de_rango_se_rechaza(): void
    {
        foreach ([0, -2, 100.01, 'dos'] as $porcentaje) {
            $this->comprar(['percepcion_porcentaje' => $porcentaje, 'percepcion_monto' => 2.76])->assertSessionHasErrors('percepcion_porcentaje');
        }
        // un porcentaje sin monto no dice cuánto se cobró
        $this->comprar(['percepcion_porcentaje' => 2])->assertSessionHasErrors(['percepcion_monto' => 'Escribe el monto de la percepción.']);
        $this->assertSame(0, $this->totalCompras());

        // los extremos del rango valen, y el porcentaje es opcional: el monto solo también se guarda
        $this->comprar(['percepcion_porcentaje' => 0.01, 'percepcion_monto' => 0.01])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(['0.01', '0.01'], [$this->ultima()->percepcion_porcentaje, $this->ultima()->percepcion_monto]);
        $this->comprar(['percepcion_porcentaje' => 100, 'percepcion_monto' => 138])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('100.00', $this->ultima()->percepcion_porcentaje);
        $this->comprar(['percepcion_porcentaje' => 0.5, 'percepcion_monto' => 0.69])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('Percepción (0.5 %)', $this->ultima()->etiquetaPercepcion());

        $this->comprar(['percepcion_monto' => 2.8])->assertSessionHasNoErrors()->assertSessionHas('success');
        $compra = $this->ultima();
        $this->assertNull($compra->percepcion_porcentaje);
        $this->assertSame('2.80', $compra->percepcion_monto);
        $this->assertSame('Percepción', $compra->etiquetaPercepcion());
    }

    public function test_sin_flag_no_se_guarda_ni_cambia_nada(): void
    {
        $this->activar(false);
        $apertura = $this->abrirCaja(500);

        // al crédito: la deuda es el total del comprobante, aunque llegue la percepción
        $this->comprar(['es_credito' => true, ...self::PERCEPCION])->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Compra registrada por S/ 138.00. Stock actualizado.');
        $credito = $this->ultima();
        $this->assertEqualsWithDelta(138.00, (float) CuentaPorPagar::where('compra_id', $credito->id)->value('monto_total'), 0.001);

        // pagada con la caja: sale el total, con el mensaje de siempre
        $this->comprar(['pagar_desde_caja' => true, 'medio_pago_codigo' => 'efectivo', ...self::PERCEPCION])->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Compra registrada por S/ 138.00. Stock actualizado. El total se restó de tu caja.');
        $contado = $this->ultima();
        $this->assertEqualsWithDelta(138.00, (float) PagoProveedor::where('compra_id', $contado->id)->value('monto'), 0.001);
        $this->assertEqualsWithDelta(362.00, $this->efectivoEsperado($apertura), 0.001);
        $this->assertArrayNotHasKey('percepcion', Auditoria::where('accion', 'caja.pago_compra')->where('entidad_id', $contado->id)->firstOrFail()->detalle);

        // ni siquiera se valida: basura, ceros o importes imposibles no estorban
        $this->comprar(['percepcion_porcentaje' => 'x', 'percepcion_monto' => -5])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->comprar(['percepcion_porcentaje' => 500, 'percepcion_monto' => 99999])->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame(4, $this->totalCompras());
        foreach (DB::table('compras')->where('empresa_id', $this->empresa->id)->get() as $fila) {
            $this->assertNull($fila->percepcion_monto);
            $this->assertNull($fila->percepcion_porcentaje);
            $this->assertEqualsWithDelta(138.00, (float) $fila->total, 0.001);
        }
        $this->assertSame([11.8, 11.8, 11.8, 11.8], $this->costosDe($this->gravado));

        // pantallas y PDF sin nada nuevo
        $this->actingAs($this->admin)->get('/compras/crear')->assertInertia(fn (Assert $p) => $p->missing('contable'));
        $this->actingAs($this->admin)->get('/cuentas-por-pagar')->assertInertia(fn (Assert $p) => $p
            ->has('cuentas.data', 1)->missing('cuentas.data.0.percepcion'));
        $detalle = $this->actingAs($this->admin)->getJson("/caja/movimientos/detalle?tipo=compra&id={$contado->id}")->assertOk()->json();
        $this->assertArrayNotHasKey('percepcion', $detalle);
        $this->assertStringNotContainsString('Percepción', $this->htmlPdf($contado));
        $this->assertStringNotContainsString('TOTAL A PAGAR', $this->htmlPdf($contado));
    }

    public function test_con_flag_y_sin_percepcion_queda_igual(): void
    {
        $apertura = $this->abrirCaja(500);

        $this->comprar(['es_credito' => true])->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Compra registrada por S/ 138.00. Stock actualizado.');
        $credito = $this->ultima();
        $this->assertEqualsWithDelta(138.00, (float) CuentaPorPagar::where('compra_id', $credito->id)->value('monto_total'), 0.001);

        // la pantalla con la casilla vacía no envía nada; si llegaran vacíos, es lo mismo
        $this->comprar(['pagar_desde_caja' => true, 'medio_pago_codigo' => 'efectivo', 'percepcion_porcentaje' => '', 'percepcion_monto' => null])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Compra registrada por S/ 138.00. Stock actualizado. El total se restó de tu caja.');
        $contado = $this->ultima();
        $pago = PagoProveedor::where('compra_id', $contado->id)->firstOrFail();
        $this->assertEqualsWithDelta(138.00, (float) $pago->monto, 0.001);
        $this->assertEqualsWithDelta(362.00, $this->efectivoEsperado($apertura), 0.001);
        $auditoria = Auditoria::where('accion', 'caja.pago_compra')->where('entidad_id', $contado->id)->firstOrFail();
        $this->assertSame(['caja', 'documento', 'medio', 'monto'], collect($auditoria->detalle)->keys()->sort()->values()->all());
        $this->assertEqualsWithDelta(138.00, (float) $auditoria->detalle['monto'], 0.001);

        foreach ([$credito, $contado] as $compra) {
            $fila = DB::table('compras')->where('id', $compra->id)->first();
            $this->assertNull($fila->percepcion_monto);
            $this->assertNull($fila->percepcion_porcentaje);
            $this->assertEqualsWithDelta(138.00, (float) $fila->total, 0.001);
            $this->assertFalse($compra->tienePercepcion());
            $this->assertEqualsWithDelta(138.00, $compra->totalAPagar(), 0.001);
        }
        $this->assertSame([11.8, 11.8], $this->costosDe($this->gravado));

        // la pantalla no recibe nada más que la opción de siempre; la cuenta y el detalle de caja no hablan de percepción
        $this->actingAs($this->admin)->get('/compras/crear')->assertInertia(fn (Assert $p) => $p
            ->where('contable', fn ($contable) => collect($contable)->keys()->all() === ['igv']));
        $this->actingAs($this->admin)->get('/cuentas-por-pagar')->assertInertia(fn (Assert $p) => $p
            ->has('cuentas.data', 1)->missing('cuentas.data.0.percepcion'));
        $detalle = $this->actingAs($this->admin)->getJson("/caja/movimientos/detalle?tipo=compra&id={$contado->id}")->assertOk()->json();
        $this->assertArrayNotHasKey('percepcion', $detalle);
        $this->assertStringNotContainsString('Percepción', $this->htmlPdf($contado));
    }

    public function test_reportes_muestran_la_columna_solo_si_hay_percepcion(): void
    {
        $hoy = now()->format('d/m/Y');
        $this->comprar(['serie_numero' => 'F001-000010'])->assertSessionHas('success');

        // sin ninguna percepción en el rango: las columnas y tarjetas de siempre
        $this->actingAs($this->admin)->get('/reportes?tipo=compras')->assertInertia(fn (Assert $p) => $p
            ->where('datos.columnas', ['Fecha', 'Comprobante', 'Tipo', 'Proveedor', 'Condición', 'Total'])
            ->where('datos.numericas', [5])
            ->where('datos.filas.0', [$hoy, 'F001-000010', 'Factura', 'Agro Insumos SAC', 'Contado', '138.00'])
            ->has('datos.resumen', 2));
        $this->actingAs($this->admin)->get('/reportes?tipo=libro_compras')->assertInertia(fn (Assert $p) => $p
            ->where('datos.columnas', ['Fecha', 'Tipo', 'Serie', 'Número', 'RUC', 'Proveedor', 'Base gravada', 'IGV', 'No gravado', 'Total', 'Condición'])
            ->where('datos.numericas', [6, 7, 8, 9])
            ->where('datos.filas.0.9', '138.00')->where('datos.filas.0.10', 'Contado')
            ->where('datos.resumen', fn ($resumen) => ! collect($resumen)->pluck('etiqueta')->contains('Percepción')));

        // con una compra con percepción: columna nueva (en blanco donde no hay) y tarjeta con la suma
        $this->comprar(['serie_numero' => 'F001-000020', 'es_credito' => true, 'desglose_automatico' => true, ...self::PERCEPCION])->assertSessionHas('success');

        $this->actingAs($this->admin)->get('/reportes?tipo=compras')->assertInertia(fn (Assert $p) => $p
            ->where('datos.columnas', ['Fecha', 'Comprobante', 'Tipo', 'Proveedor', 'Condición', 'Total', 'Percepción S/'])
            ->where('datos.numericas', [5, 6])
            ->where('datos.filas.0', [$hoy, 'F001-000010', 'Factura', 'Agro Insumos SAC', 'Contado', '138.00', ''])
            ->where('datos.filas.1', [$hoy, 'F001-000020', 'Factura', 'Agro Insumos SAC', 'Crédito', '138.00', '2.76'])
            // el total comprado no incluye la percepción
            ->where('datos.resumen.1', ['etiqueta' => 'Total comprado', 'valor' => 'S/ 276.00'])
            ->where('datos.resumen.2', ['etiqueta' => 'Percepción', 'valor' => 'S/ 2.76']));

        $this->actingAs($this->admin)->get('/reportes?tipo=libro_compras')->assertInertia(fn (Assert $p) => $p
            ->where('datos.columnas', ['Fecha', 'Tipo', 'Serie', 'Número', 'RUC', 'Proveedor', 'Base gravada', 'IGV', 'No gravado', 'Total', 'Percepción S/', 'Condición'])
            ->where('datos.numericas', [6, 7, 8, 9, 10])
            ->where('datos.filas.0.9', '138.00')->where('datos.filas.0.10', '')->where('datos.filas.0.11', 'Contado')
            ->where('datos.filas.1.6', '100.00')->where('datos.filas.1.7', '18.00')->where('datos.filas.1.8', '20.00')
            ->where('datos.filas.1.9', '138.00')->where('datos.filas.1.10', '2.76')->where('datos.filas.1.11', 'Crédito')
            ->where('datos.resumen', fn ($resumen) => collect($resumen)->pluck('valor', 'etiqueta')->only(['Total', 'Percepción'])->all() === ['Total' => 'S/ 276.00', 'Percepción' => 'S/ 2.76']));

        // los otros reportes de compras no cambian
        $this->actingAs($this->admin)->get('/reportes?tipo=compras_productos')->assertInertia(fn (Assert $p) => $p
            ->where('datos.columnas', ['Fecha', 'Comprobante', 'Proveedor', 'Producto', 'Unidad', 'Cantidad', 'Costo unitario', 'Total']));
        $this->actingAs($this->admin)->get('/reportes?tipo=compras_proveedores')->assertInertia(fn (Assert $p) => $p
            ->where('datos.filas.0.2', '276.00'));

        // ---- Excel: la percepción va como número; la celda de la compra sin percepción queda vacía
        $celda = function ($hoja, string $columna, int $fila) {
            $c = $hoja->getCell($columna.$fila);

            return $c->getValue() === null ? [null, null] : [$c->getDataType(), $c->getValue()];
        };
        $filaDe = function ($hoja, string $columna, string $valor): int {
            foreach (range(5, $hoja->getHighestRow()) as $fila) {
                if ((string) $hoja->getCell($columna.$fila)->getValue() === $valor) {
                    return $fila;
                }
            }
            $this->fail("No está «{$valor}» en la columna {$columna}");
        };

        // Detalle de compras: Comprobante (B), Total (F), Percepción (G)
        $hoja = $this->abrirExcel($this->actingAs($this->admin)->get('/reportes/exportar?tipo=compras&formato=xlsx'))->getSheet(0);
        $this->assertSame(['Total', 'Percepción S/'], [$hoja->getCell('F4')->getValue(), $hoja->getCell('G4')->getValue()]);
        $con = $filaDe($hoja, 'B', 'F001-000020');
        $this->assertSame(DataType::TYPE_NUMERIC, $celda($hoja, 'G', $con)[0]);
        $this->assertEqualsWithDelta(2.76, $celda($hoja, 'G', $con)[1], 0.001);
        $this->assertEqualsWithDelta(138.0, $celda($hoja, 'F', $con)[1], 0.001);
        $this->assertSame([null, null], $celda($hoja, 'G', $filaDe($hoja, 'B', 'F001-000010')));

        // Registro de compras: Número (D), Total (J), Percepción (K), Condición (L)
        $hoja = $this->abrirExcel($this->actingAs($this->admin)->get('/reportes/exportar?tipo=libro_compras&formato=xlsx'))->getSheet(0);
        $this->assertSame(['Total', 'Percepción S/', 'Condición'], [$hoja->getCell('J4')->getValue(), $hoja->getCell('K4')->getValue(), $hoja->getCell('L4')->getValue()]);
        $con = $filaDe($hoja, 'D', '000020');
        $this->assertSame(DataType::TYPE_NUMERIC, $celda($hoja, 'K', $con)[0]);
        $this->assertEqualsWithDelta(2.76, $celda($hoja, 'K', $con)[1], 0.001);
        $this->assertEqualsWithDelta(138.0, $celda($hoja, 'J', $con)[1], 0.001);
        $this->assertSame([null, null], $celda($hoja, 'K', $filaDe($hoja, 'D', '000010')));

        // el PDF del reporte sale con la columna nueva
        $pdf = $this->actingAs($this->admin)->get('/reportes/exportar?tipo=libro_compras&formato=pdf');
        $pdf->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        // una compra anulada con percepción deja de contar: la columna vuelve a desaparecer
        $this->actingAs($this->admin)->post("/compras/{$this->ultima()->id}/anular", ['motivo' => 'Error'])->assertSessionHas('success');
        $this->actingAs($this->admin)->get('/reportes?tipo=compras')->assertInertia(fn (Assert $p) => $p
            ->where('datos.columnas', ['Fecha', 'Comprobante', 'Tipo', 'Proveedor', 'Condición', 'Total'])
            ->has('datos.resumen', 2));
    }

    private function htmlPdf(Compra $compra): string
    {
        return view('pdf.compra', [
            'compra' => $compra->fresh()->load(['proveedor', 'usuario', 'sucursal', 'detalles.producto', 'detalles.presentacion']),
            'empresa' => $this->empresa,
        ])->render();
    }

    public function test_pdf_de_la_compra_muestra_percepcion_y_total_a_pagar(): void
    {
        $this->comprar(self::PERCEPCION)->assertSessionHas('success');
        $con = $this->ultima();
        $this->comprar(['percepcion_monto' => 1.5])->assertSessionHas('success');
        $sinPorcentaje = $this->ultima();
        $this->comprar()->assertSessionHas('success');
        $sin = $this->ultima();

        $html = $this->htmlPdf($con);
        $this->assertStringContainsString('Percepción (2 %)', $html);
        $this->assertStringContainsString('S/ 2.76', $html);
        $this->assertStringContainsString('TOTAL A PAGAR', $html);
        $this->assertStringContainsString('S/ 140.76', $html);
        // el total del comprobante sigue ahí, y la percepción y el total a pagar van después
        $this->assertStringContainsString('S/ 138.00', $html);
        $this->assertLessThan(strpos($html, 'Percepción (2 %)'), strpos($html, '>TOTAL<'));
        $this->assertLessThan(strpos($html, 'TOTAL A PAGAR'), strpos($html, 'Percepción (2 %)'));

        // sin porcentaje guardado la fila dice solo "Percepción"
        $html = $this->htmlPdf($sinPorcentaje);
        $this->assertStringContainsString('>Percepción<', $html);
        $this->assertStringContainsString('S/ 139.50', $html);

        // sin percepción: el PDF de siempre, con el total como última fila
        $html = $this->htmlPdf($sin);
        $this->assertStringNotContainsString('Percepción', $html);
        $this->assertStringNotContainsString('TOTAL A PAGAR', $html);
        $this->assertStringNotContainsString('<tr', substr($html, strpos($html, '>TOTAL<')));

        $pdf = $this->actingAs($this->admin)->get("/compras/{$con->id}/pdf");
        $pdf->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_convive_con_el_desglose_de_igv(): void
    {
        // desglose calculado por el servidor: suma el total del comprobante, sin la percepción
        $this->comprar(['es_credito' => true, 'desglose_automatico' => true, ...self::PERCEPCION])->assertSessionHasNoErrors()->assertSessionHas('success');
        $compra = $this->ultima();
        $this->assertSame(['138.00', '100.00', '18.00', '20.00'], [$compra->total, $compra->total_gravado, $compra->total_igv, $compra->total_no_gravado]);
        $this->assertSame(['2.00', '2.76'], [$compra->percepcion_porcentaje, $compra->percepcion_monto]);
        $this->assertEqualsWithDelta(140.76, (float) CuentaPorPagar::where('compra_id', $compra->id)->value('monto_total'), 0.001);

        // desglose escrito a mano que cuadra con el total: se guarda junto a la percepción
        $this->comprar(['total_gravado' => 100, 'total_igv' => 18, 'total_no_gravado' => 20, ...self::PERCEPCION])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(['100.00', '18.00', '20.00', '2.76'], [$this->ultima()->total_gravado, $this->ultima()->total_igv, $this->ultima()->total_no_gravado, $this->ultima()->percepcion_monto]);

        // meter la percepción dentro del desglose (suma 140.76) no cuadra con el total del comprobante
        $antes = $this->totalCompras();
        $this->comprar(['total_gravado' => 100, 'total_igv' => 18, 'total_no_gravado' => 22.76, ...self::PERCEPCION])->assertSessionHasErrors('total_gravado');
        $this->assertSame($antes, $this->totalCompras());

        // el PDF trae las dos cosas: base e IGV encima del total, percepción y total a pagar debajo
        $html = $this->htmlPdf($compra);
        $this->assertLessThan(strpos($html, '>TOTAL<'), strpos($html, 'Base gravada'));
        $this->assertLessThan(strpos($html, 'Percepción (2 %)'), strpos($html, '>TOTAL<'));
        $this->assertStringContainsString('S/ 140.76', $html);
    }
}
