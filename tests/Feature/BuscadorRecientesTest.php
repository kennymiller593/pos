<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\Proveedor;
use App\Models\Rubro;
use App\Support\DocumentoIdentidad;
use App\Support\Recientes;
use Tests\Concerns\CreaEscenarioPos;
use Tests\TestCase;

/** Los buscadores de clientes y proveedores muestran los recientes al hacer clic, sin escribir. */
class BuscadorRecientesTest extends TestCase
{
    use CreaEscenarioPos;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenarioBase();
        // las órdenes de compra son un módulo opcional: se enciende para probar también su buscador
        $this->empresa->update(['ordenes_compra_activo' => true]);
    }

    private function cliente(string $nombre, int $diasDeRegistrado = 0): Cliente
    {
        $c = Cliente::create([
            'empresa_id' => $this->empresa->id,
            'tipo_documento_codigo' => '1',
            'numero_documento' => (string) random_int(10000000, 99999999),
            'nombre' => $nombre,
        ]);
        Cliente::whereKey($c->id)->update(['creado_en' => now()->subDays($diasDeRegistrado)]);

        return $c;
    }

    public function test_sin_escribir_no_trae_nada_salvo_que_se_pidan_los_recientes(): void
    {
        $this->cliente('Ana Torres');

        // tal como antes: sin texto, lista vacía
        $this->actingAs($this->admin)->getJson('/pos/clientes')->assertOk()->assertExactJson([]);
        $this->actingAs($this->admin)->getJson('/pos/clientes?buscar=')->assertOk()->assertExactJson([]);

        $r = $this->actingAs($this->admin)->getJson('/pos/clientes?recientes=1')->assertOk();
        $this->assertContains('Ana Torres', array_column($r->json(), 'nombre'));
        // llegan con los mismos datos que una búsqueda (el POS los usa para el crédito)
        $this->assertArrayHasKey('deuda', $r->json()[0]);
        $this->assertArrayHasKey('limite_credito', $r->json()[0]);
    }

    public function test_primero_los_clientes_a_los_que_se_vendio_hace_poco_y_luego_los_recien_registrados(): void
    {
        $viejo = $this->cliente('Zoila Vieja', 300);
        $nuevo = $this->cliente('Beto Nuevo', 1);
        $comprador = $this->cliente('Carla Compradora', 200);

        $this->abrirCaja();
        $producto = $this->crearProducto();
        $this->darStock($producto, 10, 5);
        $this->venderContado($producto->presentaciones->first(), 1)->assertSessionHasNoErrors();
        // la venta de recién pasa a ser de Carla
        Comprobante::where('empresa_id', $this->empresa->id)->latest('creado_en')->firstOrFail()
            ->forceFill(['cliente_id' => $comprador->id])->save();

        $nombres = array_column($this->actingAs($this->admin)->getJson('/pos/clientes?recientes=1')->assertOk()->json(), 'nombre');

        $this->assertSame('Carla Compradora', $nombres[0]);
        $this->assertLessThan(array_search('Zoila Vieja', $nombres), array_search('Beto Nuevo', $nombres));

        // las demás pantallas usan el mismo buscador
        foreach (['/cotizaciones/clientes', '/pedidos/clientes', '/guias/clientes'] as $url) {
            $this->assertSame('Carla Compradora', $this->actingAs($this->admin)->getJson("{$url}?recientes=1")->assertOk()->json()[0]['nombre']);
        }

        // un cliente eliminado no aparece
        $comprador->delete();
        $this->assertNotContains('Carla Compradora', array_column($this->actingAs($this->admin)->getJson('/pos/clientes?recientes=1')->json(), 'nombre'));
    }

    public function test_los_recientes_tienen_tope_y_al_escribir_se_filtra_como_siempre(): void
    {
        for ($i = 1; $i <= Recientes::LIMITE + 5; $i++) {
            $this->cliente(sprintf('Cliente %02d', $i));
        }
        $this->cliente('Único Buscado');

        $this->assertCount(Recientes::LIMITE, $this->actingAs($this->admin)->getJson('/pos/clientes?recientes=1')->assertOk()->json());

        $r = $this->actingAs($this->admin)->getJson('/pos/clientes?buscar=Buscado')->assertOk()->json();
        $this->assertSame(['Único Buscado'], array_column($r, 'nombre'));
        // al escribir manda el texto, aunque llegue también "recientes"
        $r = $this->actingAs($this->admin)->getJson('/pos/clientes?buscar=Buscado&recientes=1')->assertOk()->json();
        $this->assertSame(['Único Buscado'], array_column($r, 'nombre'));
    }

    public function test_los_recientes_nunca_muestran_clientes_ni_proveedores_de_otra_empresa(): void
    {
        $otra = Empresa::create([
            'ruc' => DocumentoIdentidad::completarRuc('20'.random_int(10000000, 99999999)),
            'razon_social' => 'Otra Empresa SAC',
            'regimen_tributario' => 'RUS',
            'rubro_codigo' => Rubro::query()->value('codigo'),
            'activo' => true,
        ]);
        Cliente::create(['empresa_id' => $otra->id, 'tipo_documento_codigo' => '1', 'numero_documento' => '44556677', 'nombre' => 'Cliente Ajeno']);
        Proveedor::create(['empresa_id' => $otra->id, 'ruc' => '20999888777', 'razon_social' => 'Proveedor Ajeno']);
        $this->cliente('Cliente Propio');
        Proveedor::create(['empresa_id' => $this->empresa->id, 'ruc' => '20111222333', 'razon_social' => 'Proveedor Propio']);

        $clientes = array_column($this->actingAs($this->admin)->getJson('/pos/clientes?recientes=1')->json(), 'nombre');
        $this->assertContains('Cliente Propio', $clientes);
        $this->assertNotContains('Cliente Ajeno', $clientes);

        foreach (['/proveedores/buscar', '/ordenes-compra/proveedores'] as $url) {
            $proveedores = array_column($this->actingAs($this->admin)->getJson("{$url}?recientes=1")->assertOk()->json(), 'razon_social');
            $this->assertSame(['Proveedor Propio'], $proveedores);
        }
    }

    public function test_primero_los_proveedores_a_los_que_se_compro_hace_poco(): void
    {
        Proveedor::create(['empresa_id' => $this->empresa->id, 'ruc' => '20111111111', 'razon_social' => 'Alfa Distribuciones']);
        $ultimo = Proveedor::create(['empresa_id' => $this->empresa->id, 'ruc' => '20222222222', 'razon_social' => 'Zeta Lubricantes']);
        $producto = $this->crearProducto();

        // sin texto y sin pedir recientes: vacío, como antes
        $this->actingAs($this->admin)->getJson('/proveedores/buscar')->assertOk()->assertExactJson([]);
        // sin compras: por nombre
        $this->assertSame(
            ['Alfa Distribuciones', 'Zeta Lubricantes'],
            array_column($this->actingAs($this->admin)->getJson('/proveedores/buscar?recientes=1')->json(), 'razon_social'),
        );

        $this->actingAs($this->admin)->post('/compras', [
            'proveedor_id' => $ultimo->id,
            'tipo_comprobante_codigo' => null,
            'serie_numero' => null,
            'fecha' => now()->toDateString(),
            'es_credito' => true,
            'fecha_vencimiento' => null,
            'items' => [['presentacion_id' => $producto->presentaciones->first()->id, 'cantidad' => 1, 'costo_unitario' => 10]],
        ])->assertSessionHas('success');

        foreach (['/proveedores/buscar', '/ordenes-compra/proveedores'] as $url) {
            $this->assertSame(
                ['Zeta Lubricantes', 'Alfa Distribuciones'],
                array_column($this->actingAs($this->admin)->getJson("{$url}?recientes=1")->assertOk()->json(), 'razon_social'),
            );
        }
    }
}
