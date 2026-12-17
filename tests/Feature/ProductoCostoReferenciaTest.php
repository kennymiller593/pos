<?php

namespace Tests\Feature;

use App\Models\Producto;
use Tests\Concerns\CreaEscenarioPos;
use Tests\TestCase;

/**
 * Al editar un producto se ve el último costo de cada presentación, para poner el precio según el % que se quiere
 * ganar. Solo viaja a quien puede ver costos (stock.costos).
 */
class ProductoCostoReferenciaTest extends TestCase
{
    use CreaEscenarioPos;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenarioBase();
    }

    private function presentacionesEnLista(Producto $producto, $usuario): array
    {
        $lista = $this->actingAs($usuario)->get('/productos?buscar='.urlencode($producto->codigo_interno))->assertOk()
            ->viewData('page')['props']['productos']['data'];

        // el paginador serializa los modelos: se comprueba lo que de verdad recibe el navegador
        $fila = collect(json_decode(json_encode($lista), true))->firstWhere('id', $producto->id);

        return collect($fila['presentaciones'])->keyBy('nombre')->all();
    }

    public function test_la_lista_lleva_el_ultimo_costo_de_cada_presentacion(): void
    {
        $producto = $this->crearProducto(precio: 12.5);
        $this->agregarPresentacion($producto, 'Caja x12', 12, 140);
        $this->darStock($producto, 10, 8, diasAtras: 5);
        $this->darStock($producto, 10, 10);
        $sinCosto = $this->crearProducto(precio: 5);

        $presentaciones = $this->presentacionesEnLista($producto, $this->admin);
        $principal = collect($presentaciones)->firstWhere('es_default', true);
        $this->assertEqualsWithDelta(10, $principal['ultimo_costo'], 0.0001);
        $this->assertEqualsWithDelta(120, $presentaciones['Caja x12']['ultimo_costo'], 0.0001);

        $this->assertNull(collect($this->presentacionesEnLista($sinCosto, $this->admin))->first()['ultimo_costo']);
    }

    public function test_sin_permiso_de_costos_no_viaja_el_costo(): void
    {
        $producto = $this->crearProducto(precio: 12.5);
        $this->darStock($producto, 10, 10);

        // el vendedor ve productos, pero no costos
        $usuario = $this->crearUsuario('vendedor', 'sincostos'.random_int(10000, 99999).'@test.local');
        $this->assertFalse($usuario->can('stock.costos'));

        foreach ($this->presentacionesEnLista($producto, $usuario) as $presentacion) {
            $this->assertArrayNotHasKey('ultimo_costo', $presentacion);
        }
    }
}
