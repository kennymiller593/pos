<?php

namespace Tests\Feature;

use App\Models\CapaCosto;
use App\Models\Compra;
use App\Models\CuentaPorPagar;
use App\Models\MovimientoInventario;
use App\Models\OrdenCompra;
use App\Models\PagoProveedor;
use App\Models\Producto;
use App\Models\Proveedor;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreaEscenarioPos;
use Tests\TestCase;

/**
 * Las órdenes de compra son opcionales (SQL 058): una empresa que no las activó (todas las que ya estaban) debe
 * registrar compras, ver proveedores y guardar su empresa exactamente igual. Y con la opción encendida, una compra
 * de siempre (sin orden) también queda igual.
 */
class RegresionOrdenesCompraTest extends TestCase
{
    use CreaEscenarioPos;

    private Producto $producto;

    private Proveedor $proveedor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenarioBase();

        $this->producto = $this->crearProducto(precio: 13.00, atributos: ['nombre' => 'Abono foliar']);
        $this->proveedor = Proveedor::create(['empresa_id' => $this->empresa->id, 'razon_social' => 'Agro Insumos SAC', 'ruc' => '20100000001']);
    }

    private function activar(): void
    {
        $this->empresa->update(['ordenes_compra_activo' => true]);
        $this->admin->unsetRelation('empresa');
    }

    /** La misma compra que manda la pantalla de siempre: 2 cajas x12 a S/ 96 + 5 unidades a S/ 8.50 = S/ 234.50. */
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

    /** La fila de la compra queda como la de siempre: sin orden, en soles, tipo de cambio 1 y sin textos de orden. */
    private function assertCompraDeSiempre(Compra $compra): void
    {
        $fila = DB::table('compras')->where('id', $compra->id)->first();
        $this->assertNull($fila->orden_compra_id);
        $this->assertSame('PEN', trim($fila->moneda));
        $this->assertEqualsWithDelta(1, (float) $fila->tipo_cambio, 0.0001);
        $this->assertNull($fila->total_origen);
        $this->assertEqualsWithDelta(234.50, (float) $fila->total, 0.001);
        $this->assertSame('registrada', $fila->estado);
        $this->assertSame([null, null], DB::table('compra_detalles')->where('compra_id', $compra->id)->pluck('descripcion')->all());

        // inventario de siempre
        $this->assertEqualsWithDelta(29, $this->stockDe($this->producto), 0.001);
        $this->assertSame([8.0, 8.5], CapaCosto::where('producto_id', $this->producto->id)->orderBy('costo_unitario')->pluck('costo_unitario')->map(fn ($c) => (float) $c)->all());
        $this->assertSame(2, MovimientoInventario::where('producto_id', $this->producto->id)->where('tipo', 'compra')->count());
    }

    public function test_la_opcion_nace_apagada(): void
    {
        $this->assertFalse((bool) $this->empresa->fresh()->ordenes_compra_activo);
        $this->assertFalse((bool) DB::table('empresas')->where('id', $this->empresa->id)->value('ordenes_compra_activo'));
    }

    public function test_sin_la_opcion_la_compra_queda_igual_aunque_lleguen_campos_de_orden(): void
    {
        // una orden que quedó de cuando la opción estaba encendida
        $this->activar();
        $this->actingAs($this->admin)->post('/ordenes-compra', [
            'tipo' => 'compra', 'proveedor_id' => $this->proveedor->id, 'fecha_emision' => now()->toDateString(), 'moneda' => 'PEN', 'igv_modo' => 'mas_igv',
            'items' => [['descripcion' => 'Abono', 'cantidad' => 1, 'precio_unitario' => 1]],
        ])->assertSessionHas('success');
        $orden = OrdenCompra::where('empresa_id', $this->empresa->id)->firstOrFail();
        $this->empresa->update(['ordenes_compra_activo' => false]);
        $this->admin->unsetRelation('empresa');

        $this->comprar(['orden_compra_id' => $orden->id, 'tipo_cambio' => 3.8])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Compra registrada por S/ 234.50. Stock actualizado.');

        $this->assertCompraDeSiempre($this->ultima());
        $this->assertSame('emitida', $orden->fresh()->estado);
    }

    public function test_sin_la_opcion_credito_y_caja_quedan_igual(): void
    {
        $this->comprar(['es_credito' => true, 'fecha_vencimiento' => now()->addDays(30)->toDateString()])->assertSessionHas('success');
        $compra = $this->ultima();
        $this->assertCompraDeSiempre($compra);
        $this->assertEqualsWithDelta(234.50, (float) CuentaPorPagar::where('compra_id', $compra->id)->value('monto_total'), 0.001);

        $apertura = $this->abrirCaja(500);
        $this->comprar(['pagar_desde_caja' => true, 'medio_pago_codigo' => 'efectivo'])
            ->assertSessionHas('success', 'Compra registrada por S/ 234.50. Stock actualizado. El total se restó de tu caja.');
        $pago = PagoProveedor::where('compra_id', $this->ultima()->id)->firstOrFail();
        $this->assertEqualsWithDelta(234.50, (float) $pago->monto, 0.001);
        $this->assertSame($apertura->id, $pago->apertura_id);

        // anular una compra de siempre no toca ninguna orden
        $this->actingAs($this->admin)->post("/compras/{$compra->id}/anular", ['motivo' => 'Prueba'])->assertSessionHas('success');
        $this->assertSame('anulada', $compra->fresh()->estado);
    }

    public function test_con_la_opcion_una_compra_sin_orden_queda_igual(): void
    {
        $this->activar();

        $this->comprar()->assertSessionHasNoErrors()->assertSessionHas('success', 'Compra registrada por S/ 234.50. Stock actualizado.');
        $this->assertCompraDeSiempre($this->ultima());
    }

    public function test_las_pantallas_de_compras_proveedores_y_empresa_no_reciben_nada_nuevo(): void
    {
        $this->agregarPresentacion($this->producto, 'Caja x12', 12, 145.00);
        $this->comprar()->assertSessionHas('success');

        // registrar compra: mismas props (también con ?orden=, que sin la opción ni se mira)
        $props = fn (string $url) => array_keys($this->actingAs($this->admin)->get($url)->viewData('page')['props']);
        $propias = array_values(array_diff($props('/compras/crear?orden=01a0d680-c2b7-725b-97b3-dfd7aa67054f'), $props('/compras')));
        sort($propias);
        $this->assertSame(['caja', 'mediosPago', 'productos', 'sucursalDestino', 'sucursales', 'tiposComprobante'], $propias);

        // listado de compras: cada compra con sus columnas de siempre (las de la orden no viajan)
        $this->actingAs($this->admin)->get('/compras')->assertInertia(fn (Assert $p) => $p
            ->where('compras.data.0', fn ($compra) => collect(['orden_compra_id', 'moneda', 'tipo_cambio', 'total_origen'])->every(fn ($k) => ! array_key_exists($k, collect($compra)->all())))
            ->where('compras.data.0.detalles.0', fn ($d) => ! array_key_exists('descripcion', collect($d)->all())));

        // proveedores: sin dirección, sin correo y sin la marca de la pantalla
        $this->actingAs($this->admin)->get('/proveedores')->assertInertia(fn (Assert $p) => $p
            ->missing('conDireccion')
            ->where('proveedores.data.0', fn ($prov) => ! array_key_exists('direccion', collect($prov)->all()) && ! array_key_exists('email', collect($prov)->all())));

        // la empresa: solo el interruptor (apagado) y quién firma, vacío
        $this->actingAs($this->admin)->get('/empresa')->assertInertia(fn (Assert $p) => $p
            ->where('empresa.ordenes_compra_activo', false)
            ->where('empresa.orden_firma_nombre', null)
            ->where('empresa.orden_firma_url', null));

        // ni el menú ni las rutas
        $this->actingAs($this->admin)->get('/compras')->assertInertia(fn (Assert $p) => $p->missing('auth.user.empresa.ordenes_compra_activo'));
        $this->actingAs($this->admin)->get('/ordenes-compra')->assertForbidden();
    }

    public function test_guardar_la_empresa_sin_tocar_la_opcion_no_escribe_sus_columnas(): void
    {
        DB::enableQueryLog();
        $this->actingAs($this->admin)->post('/empresa', [
            '_method' => 'put',
            'razon_social' => $this->empresa->razon_social,
            'regimen_tributario' => 'MYPE',
            'rubro_codigo' => $this->empresa->rubro_codigo,
            // lo que manda la pantalla nueva sin tocar la opción
            'ordenes_compra_activo' => false,
            'orden_firma_nombre' => '',
            'orden_firma_cargo' => '',
            'orden_firma_eliminar' => false,
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $updates = collect(DB::getQueryLog())->pluck('query')->filter(fn ($q) => str_starts_with(strtolower($q), 'update "empresas"'));
        $this->assertTrue($updates->every(fn ($q) => ! str_contains($q, 'ordenes_compra_activo') && ! str_contains($q, 'orden_firma')));
        $this->assertFalse((bool) $this->empresa->fresh()->ordenes_compra_activo);

        // y la pantalla de antes (sin esos campos) tampoco los toca
        $this->actingAs($this->admin)->post('/empresa', [
            '_method' => 'put', 'razon_social' => $this->empresa->razon_social, 'regimen_tributario' => 'MYPE', 'rubro_codigo' => $this->empresa->rubro_codigo,
        ])->assertSessionHas('success');
        $this->assertFalse((bool) $this->empresa->fresh()->ordenes_compra_activo);

        // encenderla sí la escribe, con quién firma
        $this->actingAs($this->admin)->post('/empresa', [
            '_method' => 'put', 'razon_social' => $this->empresa->razon_social, 'regimen_tributario' => 'MYPE', 'rubro_codigo' => $this->empresa->rubro_codigo,
            'ordenes_compra_activo' => true, 'orden_firma_nombre' => ' Juan Pérez ', 'orden_firma_cargo' => 'Gerente',
        ])->assertSessionHas('success');
        $empresa = $this->empresa->fresh();
        $this->assertTrue($empresa->ordenes_compra_activo);
        $this->assertSame('Juan Pérez', $empresa->orden_firma_nombre);
        $this->assertSame('Gerente', $empresa->orden_firma_cargo);
    }

    public function test_las_rutas_nuevas_resuelven_igual_en_cache(): void
    {
        // como RutasEnCacheTest: las rutas reales con la configuración de producción, compiladas como en caché
        config([
            'app.url' => 'https://pos.inkanet.pro',
            'tienda.dominio' => 'inkanet.pro',
            'tienda.host_app' => 'pos.inkanet.pro',
            'tienda.origen' => 'tiendas.inkanet.pro',
            'tienda.dominios' => 'cloudflare',
        ]);
        $original = $this->app['router'];
        $router = new Router($this->app['events'], $this->app);
        $this->app->instance('router', $router);
        Route::clearResolvedInstance('router');

        try {
            $router->middleware('web')->group(base_path('routes/web.php'));
            $normales = $router->getRoutes();
            $normales->refreshNameLookups();
            $enCache = $normales->toCompiledRouteCollection($router, $this->app);
        } finally {
            $this->app->instance('router', $original);
            Route::clearResolvedInstance('router');
        }

        $uuid = '01a0d680-c2b7-725b-97b3-dfd7aa67054f';
        foreach ([
            ['GET', '/ordenes-compra', 'ordenes-compra.index'],
            ['GET', '/ordenes-compra/crear', 'ordenes-compra.crear'],
            ['GET', '/ordenes-compra/proveedores', 'ordenes-compra.proveedores'],
            ['GET', "/ordenes-compra/{$uuid}/pdf", 'ordenes-compra.pdf'],
            ['GET', "/ordenes-compra/{$uuid}/editar", 'ordenes-compra.editar'],
            ['PUT', "/ordenes-compra/{$uuid}", 'ordenes-compra.update'],
            ['POST', "/ordenes-compra/{$uuid}/anular", 'ordenes-compra.anular'],
            ['POST', "/ordenes-compra/{$uuid}/correo", 'ordenes-compra.correo'],
            ['GET', "/oc/{$uuid}", 'ordenes-compra.publico'],
        ] as [$metodo, $uri, $nombre]) {
            $this->assertSame($nombre, $enCache->match(Request::create('https://pos.inkanet.pro'.$uri, $metodo))->getName(), "{$metodo} {$uri}");
        }
    }
}
