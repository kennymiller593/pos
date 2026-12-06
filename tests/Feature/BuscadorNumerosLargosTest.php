<?php

namespace Tests\Feature;

use App\Models\Comprobante;
use App\Support\OrdenCliente;
use Tests\Concerns\CreaEscenarioPos;
use Tests\TestCase;

/**
 * Los buscadores de las listas comparan el número del documento con columnas INTEGER (correlativo, número). Buscar un
 * RUC, un DNI largo o un n.º de orden ("OC-5100000889") hacía fallar la consulta ("fuera de rango para el tipo integer")
 * y la pantalla daba error. Un número que no cabe ya no se compara con esas columnas; el resto de la búsqueda sigue igual.
 */
class BuscadorNumerosLargosTest extends TestCase
{
    use CreaEscenarioPos;

    private const LARGOS = ['20123456789', '5100000889', 'F001-99999999999', 'OC-5100000889', '123456789012345678901234'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenarioBase();
    }

    public function test_comprobantes_no_falla_con_numeros_largos_y_sigue_encontrando_por_correlativo(): void
    {
        $producto = $this->crearProducto(precio: 10);
        $this->darStock($producto, 10, 5);
        $this->abrirCaja();
        $this->venderContado($producto->presentaciones->first(), 1)->assertSessionHas('success');
        $venta = Comprobante::where('empresa_id', $this->empresa->id)->latest('id')->firstOrFail();

        foreach (self::LARGOS as $texto) {
            $this->actingAs($this->admin)->get('/comprobantes?buscar='.urlencode($texto))->assertOk();
        }

        // lo de siempre sigue funcionando: "serie-correlativo" y el correlativo solo
        $numero = "{$venta->serie}-".str_pad((string) $venta->correlativo, 6, '0', STR_PAD_LEFT);
        foreach ([$numero, (string) $venta->correlativo] as $texto) {
            $ids = collect($this->actingAs($this->admin)->get('/comprobantes?buscar='.urlencode($texto))
                ->assertOk()->viewData('page')['props']['comprobantes']['data'])->pluck('id');
            $this->assertContains($venta->id, $ids, "buscar «{$texto}» debe encontrar la venta");
        }
    }

    public function test_comprobantes_encuentra_un_numero_de_orden_largo_del_cliente(): void
    {
        $this->empresa->update(['orden_cliente_activo' => true]);
        $producto = $this->crearProducto(precio: 10);
        $this->darStock($producto, 10, 5);
        $this->abrirCaja();
        $this->venderContado($producto->presentaciones->first(), 1)->assertSessionHas('success');
        $venta = Comprobante::where('empresa_id', $this->empresa->id)->latest('id')->firstOrFail();
        $venta->update(['orden_compra_cliente' => OrdenCliente::normalizar('OC-5100000889')]);

        $ids = collect($this->actingAs($this->admin)->get('/comprobantes?buscar='.urlencode('OC-5100000889'))
            ->assertOk()->viewData('page')['props']['comprobantes']['data'])->pluck('id');

        $this->assertSame([$venta->id], $ids->all());
    }

    public function test_cotizaciones_pedidos_y_guias_no_fallan_con_numeros_largos(): void
    {
        foreach (['/cotizaciones', '/pedidos', '/guias'] as $ruta) {
            foreach (self::LARGOS as $texto) {
                $this->actingAs($this->admin)->get($ruta.'?buscar='.urlencode($texto))->assertOk();
            }
        }
    }
}
