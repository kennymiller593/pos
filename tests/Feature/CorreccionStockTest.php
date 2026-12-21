<?php

namespace Tests\Feature;

use App\Models\Auditoria;
use App\Models\CapaCosto;
use App\Models\MovimientoInventario;
use App\Models\Proveedor;
use App\Models\Stock;
use App\Services\UltimoCostoService;
use Tests\Concerns\CreaEscenarioPos;
use Tests\TestCase;

class CorreccionStockTest extends TestCase
{
    use CreaEscenarioPos;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenarioBase();
    }

    private function corregir($producto, float $stock, float $costo, $usuario = null)
    {
        return $this->actingAs($usuario ?? $this->admin)->postJson("/productos/{$producto->id}/correccion-stock", [
            'sucursal_id' => $this->sucursal->id,
            'stock_real' => $stock,
            'costo_unitario' => $costo,
            'motivo' => 'Registré mal',
        ]);
    }

    public function test_muestra_el_stock_y_el_costo_actual(): void
    {
        $producto = $this->crearProducto();
        $this->darStock($producto, 12, 18.5);

        $datos = $this->actingAs($this->admin)->getJson("/productos/{$producto->id}/correccion-stock")->assertOk()->json();

        $this->assertSame($this->sucursal->id, $datos['sucursales'][0]['id']);
        $this->assertEqualsWithDelta(12, $datos['sucursales'][0]['stock'], 0.001);
        $this->assertEqualsWithDelta(18.5, $datos['costo'], 0.001);
    }

    public function test_deja_el_stock_real_con_el_costo_nuevo(): void
    {
        $producto = $this->crearProducto();
        $this->darStock($producto, 12, 18.5);

        $this->corregir($producto, 10, 21)->assertOk()->assertJson(['stock' => 10, 'antes' => 12]);

        $this->assertEqualsWithDelta(10, $this->stockDe($producto), 0.001);
        // solo queda viva la capa nueva, con el costo correcto
        $vivas = CapaCosto::where('producto_id', $producto->id)->where('cantidad_restante', '>', 0)->get();
        $this->assertCount(1, $vivas);
        $this->assertEqualsWithDelta(10, (float) $vivas[0]->cantidad_restante, 0.001);
        $this->assertEqualsWithDelta(21, (float) $vivas[0]->costo_unitario, 0.001);
        // en el kardex: sale lo que había y entra lo real, con el motivo
        $merma = MovimientoInventario::where('producto_id', $producto->id)->where('tipo', 'merma')->firstOrFail();
        $this->assertEqualsWithDelta(12, (float) $merma->cantidad, 0.001);
        $this->assertSame('Registré mal', $merma->observacion);
        $entrada = MovimientoInventario::where('producto_id', $producto->id)->where('tipo', 'ajuste')->latest('creado_en')->firstOrFail();
        $this->assertEqualsWithDelta(10, (float) $entrada->cantidad, 0.001);
        $this->assertSame(1, Auditoria::where('accion', 'stock.corregido')->where('entidad_id', $producto->id)->count());
    }

    public function test_corrige_aunque_las_capas_no_cuadren_y_a_cero(): void
    {
        $producto = $this->crearProducto();
        $this->darStock($producto, 5, 3);
        // stock sin capa (migración antigua): el sistema dice 8 pero las capas suman 5
        Stock::where('producto_id', $producto->id)->update(['cantidad' => 8]);

        $this->corregir($producto, 0, 3)->assertOk();

        $this->assertEqualsWithDelta(0, $this->stockDe($producto), 0.001);
        $this->assertSame(0, CapaCosto::where('producto_id', $producto->id)->where('cantidad_restante', '>', 0)->count());
    }

    public function test_el_ultimo_costo_pasa_a_ser_el_corregido_aunque_haya_compras(): void
    {
        $producto = $this->crearProducto();
        $proveedor = Proveedor::create(['empresa_id' => $this->empresa->id, 'ruc' => '20'.random_int(100000000, 999999999), 'razon_social' => 'Prov']);
        $this->actingAs($this->admin)->post('/compras', [
            'proveedor_id' => $proveedor->id, 'tipo_comprobante_codigo' => '01', 'serie_numero' => 'F001-000123',
            'fecha' => now()->toDateString(), 'es_credito' => false,
            'items' => [['presentacion_id' => $producto->presentaciones->first()->id, 'cantidad' => 10, 'costo_unitario' => 60]],
        ])->assertSessionHas('success');
        $pres = $producto->presentaciones()->first();
        $this->assertEqualsWithDelta(60, app(UltimoCostoService::class)->cargar($this->empresa->id, [$producto->id])->de($pres), 0.001);

        $this->travel(1)->seconds();
        $this->corregir($producto, 10, 6)->assertOk();

        $this->assertEqualsWithDelta(6, app(UltimoCostoService::class)->cargar($this->empresa->id, [$producto->id])->de($pres), 0.001);
    }

    public function test_no_aplica_a_lotes_ni_servicios_ni_sin_permiso(): void
    {
        $conLote = $this->crearProducto(atributos: ['controla_lote' => true]);
        $this->corregir($conLote, 5, 1)->assertStatus(422);

        $servicio = $this->crearProducto(atributos: ['controla_stock' => false]);
        $this->corregir($servicio, 5, 1)->assertStatus(422);

        $producto = $this->crearProducto();
        $vendedor = $this->crearUsuario('vendedor', 'vend'.random_int(1000, 99999).'@test.local');
        $this->corregir($producto, 5, 1, $vendedor)->assertForbidden();
        $this->actingAs($vendedor)->getJson("/productos/{$producto->id}/correccion-stock")->assertForbidden();
    }

    public function test_valida_los_datos(): void
    {
        $producto = $this->crearProducto();
        $this->corregir($producto, -1, 1)->assertJsonValidationErrors('stock_real');
        $this->corregir($producto, 2.5, 1)->assertStatus(422)->assertJson(['message' => 'Este producto no permite cantidades fraccionadas.']);
    }
}
