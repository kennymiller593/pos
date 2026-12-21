<?php

namespace Tests\Feature;

use App\Models\Auditoria;
use App\Models\Comprobante;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreaEscenarioPos;
use Tests\TestCase;

/**
 * Editar la descripción de una línea al vender (opción por empresa): "SERVICIO" sale como "SERVICIO DE ESCAPE"
 * en esa venta. El catálogo no cambia salvo con "Guardar también en el producto". Sin la opción, todo como siempre.
 */
class DescripcionVentaTest extends TestCase
{
    use CreaEscenarioPos;

    private $producto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenarioBase();
        $this->producto = $this->crearProducto(precio: 50.00, atributos: ['nombre' => 'SERVICIO', 'controla_stock' => false]);
        $this->abrirCaja(100);
    }

    private function item(array $extra = []): array
    {
        return ['presentacion_id' => $this->producto->presentaciones->first()->id, 'cantidad' => 1, 'precio_unitario' => null, ...$extra];
    }

    private function enviar(array $items, float $monto, $usuario = null): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($usuario ?? $this->admin)->post('/pos/ventas', [
            'tipo_comprobante_codigo' => '00', 'cliente_id' => null, 'es_credito' => false,
            'items' => $items,
            'pagos' => [['medio_pago_codigo' => 'efectivo', 'monto' => $monto, 'referencia' => null]],
        ]);
    }

    /** Otro usuario con su propia caja abierta. */
    private function conCaja(string $rol)
    {
        $usuario = $this->crearUsuario($rol, $rol.random_int(1000, 999999).'@test.local');
        $caja = \App\Models\Caja::create(['empresa_id' => $this->empresa->id, 'sucursal_id' => $this->sucursal->id, 'nombre' => "Caja {$rol}", 'activo' => true]);
        \App\Models\AperturaCaja::create(['empresa_id' => $this->empresa->id, 'caja_id' => $caja->id, 'usuario_id' => $usuario->id, 'monto_inicial' => 50]);

        return $usuario;
    }

    private function ultima(): Comprobante
    {
        return Comprobante::where('empresa_id', $this->empresa->id)->orderByDesc('creado_en')->orderByDesc('correlativo')->firstOrFail();
    }

    public function test_la_empresa_activa_la_opcion_y_el_pos_la_recibe(): void
    {
        $this->actingAs($this->admin)->get('/pos')->assertInertia(fn (Assert $p) => $p->missing('descripcionVenta'));

        $this->actingAs($this->admin)->put('/empresa', [
            'razon_social' => 'Agro Prueba SAC', 'nombre_comercial' => 'Agro Prueba', 'regimen_tributario' => 'MYPE',
            'rubro_codigo' => $this->empresa->rubro_codigo, 'descripcion_venta_activo' => '1',
        ])->assertSessionHas('success');
        $this->assertTrue($this->empresa->fresh()->descripcion_venta_activo);

        $this->actingAs($this->admin)->get('/empresa')->assertInertia(fn (Assert $p) => $p->where('empresa.descripcion_venta_activo', true));
        $this->actingAs($this->admin)->get('/pos')->assertInertia(fn (Assert $p) => $p->where('descripcionVenta', true));
    }

    public function test_sin_la_opcion_la_descripcion_enviada_se_ignora(): void
    {
        $this->enviar([$this->item(['descripcion' => 'OTRA COSA', 'guardar' => true])], 50)->assertSessionHas('success');

        $this->assertSame('SERVICIO', $this->ultima()->detalles()->value('descripcion'));
        $this->assertSame('SERVICIO', $this->producto->fresh()->nombre);
    }

    public function test_la_descripcion_escrita_sale_en_la_venta_y_el_producto_no_cambia(): void
    {
        $this->empresa->update(['descripcion_venta_activo' => true]);

        // dos líneas del mismo producto, cada una con su texto y su precio
        $this->enviar([
            $this->item(['descripcion' => "  Servicio   de escape \n", 'precio_unitario' => 35]),
            $this->item(['descripcion' => 'CAMBIO DE ACEITE', 'precio_unitario' => 20, 'cantidad' => 2]),
            $this->item(),
        ], 125)->assertSessionHas('success');

        $venta = $this->ultima();
        $this->assertEqualsCanonicalizing(['Servicio de escape', 'CAMBIO DE ACEITE', 'SERVICIO'], $venta->detalles()->pluck('descripcion')->all());
        $this->assertSame(125.0, (float) $venta->total);
        $this->assertSame(3, $venta->detalles()->where('producto_id', $this->producto->id)->count());

        // el catálogo queda igual
        $this->assertSame('SERVICIO', $this->producto->fresh()->nombre);
        $this->assertSame(50.0, (float) $this->producto->presentaciones()->value('precio_venta'));

        // y sale impreso
        $this->actingAs($this->admin)->get("/comprobantes/{$venta->id}/ticket?formato=html")->assertOk()
            ->assertSee('Servicio de escape')->assertSee('CAMBIO DE ACEITE');
    }

    public function test_guardar_tambien_en_el_producto_cambia_nombre_y_precio(): void
    {
        $this->empresa->update(['descripcion_venta_activo' => true]);
        $slug = $this->producto->fresh()->slug;

        $this->enviar([$this->item(['descripcion' => 'SERVICIO DE ESCAPE', 'precio_unitario' => 35, 'guardar' => true])], 35)->assertSessionHas('success');

        $producto = $this->producto->fresh();
        $this->assertSame('SERVICIO DE ESCAPE', $producto->nombre);
        $this->assertNotSame($slug, $producto->slug);
        $this->assertSame(35.0, (float) $producto->presentaciones()->value('precio_venta'));
        $this->assertSame('SERVICIO DE ESCAPE', $this->ultima()->detalles()->value('descripcion'));
        $this->assertTrue(Auditoria::where('empresa_id', $this->empresa->id)->where('accion', 'producto.nombre_actualizado')->exists());
        $this->assertTrue(Auditoria::where('empresa_id', $this->empresa->id)->where('accion', 'producto.precio_actualizado')->exists());

        // la siguiente venta, sin tocar nada, ya sale con el nombre y el precio nuevos
        $this->enviar([$this->item()], 35)->assertSessionHas('success');
        $this->assertSame('SERVICIO DE ESCAPE', $this->ultima()->detalles()->value('descripcion'));
        $this->assertSame(35.0, (float) $this->ultima()->total);
    }

    public function test_un_producto_con_presentacion_con_nombre_no_se_renombra_desde_la_venta(): void
    {
        $this->empresa->update(['descripcion_venta_activo' => true]);
        $caja = $this->agregarPresentacion($this->producto, 'Caja x12', 12, 500);

        $this->enviar([['presentacion_id' => $caja->id, 'cantidad' => 1, 'precio_unitario' => null, 'descripcion' => 'PAQUETE', 'guardar' => true]], 500)
            ->assertSessionHas('error');
        $this->assertSame('SERVICIO', $this->producto->fresh()->nombre);
        $this->assertSame(0, Comprobante::where('empresa_id', $this->empresa->id)->count());

        // sin guardar, la línea sí sale con lo escrito
        $this->enviar([['presentacion_id' => $caja->id, 'cantidad' => 1, 'precio_unitario' => null, 'descripcion' => 'PAQUETE']], 500)->assertSessionHas('success');
        $this->assertSame('PAQUETE', $this->ultima()->detalles()->value('descripcion'));
    }

    public function test_los_permisos_limitan_editar_y_guardar(): void
    {
        $this->empresa->update(['descripcion_venta_activo' => true]);

        // el vendedor no cambia precios: tampoco la descripción
        $vendedor = $this->conCaja('vendedor');
        $this->enviar([$this->item(['descripcion' => 'OTRA COSA'])], 50, $vendedor)->assertSessionHas('error', fn ($m) => str_contains($m, 'cambiar la descripción'));

        // el cajero cambia la descripción, pero no guarda en el producto
        $cajero = $this->conCaja('cajero');
        // (sin la marca, el cajero sí vende con la descripción cambiada)
        $this->enviar([$this->item(['descripcion' => 'OTRA COSA'])], 50, $cajero)->assertSessionHas('success');
        $this->assertSame('OTRA COSA', $this->ultima()->detalles()->value('descripcion'));
        $this->enviar([$this->item(['descripcion' => 'OTRA COSA', 'guardar' => true])], 50, $cajero)->assertSessionHas('error', fn ($m) => str_contains($m, 'editar productos'));
        $this->assertSame(1, Comprobante::where('empresa_id', $this->empresa->id)->count());
        $this->assertSame('SERVICIO', $this->producto->fresh()->nombre);

        // demasiado larga no pasa
        $this->enviar([$this->item(['descripcion' => str_repeat('A', 201)])], 50)->assertSessionHasErrors('items.0.descripcion');
    }
}
