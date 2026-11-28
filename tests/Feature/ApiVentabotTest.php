<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Empresa;
use App\Models\Marca;
use App\Models\Producto;
use App\Models\ProductoGrupo;
use App\Models\Rubro;
use App\Models\TipoAfectacionIgv;
use App\Models\TokenApi;
use App\Models\UnidadMedida;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreaEscenarioPos;
use Tests\TestCase;

/**
 * API de solo lectura para VentaBot (/api/ventabot): token por empresa, catálogo paginado y sincronización
 * incremental. El contrato lo consume otro proyecto: estos tests fijan su forma.
 */
class ApiVentabotTest extends TestCase
{
    use CreaEscenarioPos;
    use DatabaseTransactions;

    private const CAMPOS_PRODUCTO = ['id', 'codigo', 'nombre', 'descripcion', 'categoria', 'marca', 'imagen_url', 'activo', 'precio', 'presentaciones', 'atributos', 'grupo', 'actualizado_en'];

    private const CAMPOS_PRESENTACION = ['nombre', 'unidad', 'precio', 'precio_mayorista', 'cantidad_mayorista', 'es_default'];

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenarioBase();
        $this->token = TokenApi::generar($this->empresa, $this->admin);
    }

    private function api(string $ruta, ?string $token = null, array $cabeceras = []): TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.($token ?? $this->token)] + $cabeceras)->get('/api/ventabot'.$ruta);
    }

    /** Otra empresa con un producto propio, para comprobar que no se cruzan. */
    private function otraEmpresa(): array
    {
        $sufijo = (string) random_int(10000000, 99999999);
        $otra = Empresa::create([
            'ruc' => "20{$sufijo}3",
            'razon_social' => "Otra Empresa {$sufijo}",
            'regimen_tributario' => 'MYPE',
            'rubro_codigo' => Rubro::query()->value('codigo'),
            'activo' => true,
        ]);

        $producto = Producto::create([
            'empresa_id' => $otra->id,
            'codigo_interno' => 'AJENO-'.random_int(1000, 9999),
            'nombre' => 'Producto de la otra empresa',
            'unidad_base_codigo' => UnidadMedida::query()->value('codigo'),
            'tipo_afectacion_codigo' => TipoAfectacionIgv::where('afecto', true)->value('codigo'),
            'permite_fraccion' => false,
            'controla_lote' => false,
            'controla_stock' => true,
            'stock_minimo' => 0,
            'activo' => true,
        ]);
        $producto->presentaciones()->create(['empresa_id' => $otra->id, 'nombre' => 'Unidad', 'unidad_codigo' => $producto->unidad_base_codigo, 'factor_conversion' => 1, 'precio_venta' => 99, 'es_default' => true, 'activo' => true]);

        return [$otra, $producto];
    }

    /**
     * Deja la fecha de modificación de unos productos en el pasado. El disparador de la BD pone now() en
     * cualquier UPDATE, así que se apaga solo para esta sentencia (dentro de la transacción del test).
     */
    private function envejecer(array $ids, string $fecha = '2026-01-01 00:00:00+00'): void
    {
        DB::statement('ALTER TABLE productos DISABLE TRIGGER trg_productos_upd');
        DB::table('productos')->whereIn('id', $ids)->update(['actualizado_en' => $fecha]);
        DB::statement('ALTER TABLE productos ENABLE TRIGGER trg_productos_upd');
    }

    // ---------------------------------------------------------------- autenticación

    public function test_ping_responde_con_el_nombre_de_la_empresa(): void
    {
        $this->empresa->update(['nombre_comercial' => 'Agro Ejemplo']);

        $this->api('/ping')->assertOk()->assertExactJson(['ok' => true, 'empresa' => 'Agro Ejemplo']);

        // sin nombre comercial sale la razón social
        $this->empresa->update(['nombre_comercial' => null]);
        $this->api('/ping')->assertOk()->assertJsonPath('empresa', $this->empresa->razon_social);
    }

    public function test_sin_token_o_con_token_malo_responde_401_en_json_aunque_no_pidan_json(): void
    {
        $esperado = ['ok' => false, 'mensaje' => 'Token inválido o revocado.'];

        // sin cabecera Accept ni Authorization: igual JSON, nunca una redirección al login
        $this->get('/api/ventabot/ping')->assertStatus(401)->assertExactJson($esperado)->assertHeader('Content-Type', 'application/json');
        $this->get('/api/ventabot/productos')->assertStatus(401)->assertExactJson($esperado);

        $this->api('/ping', 'ipos_'.str_repeat('x', 40))->assertStatus(401)->assertExactJson($esperado);
        $this->api('/ping', 'cualquier-cosa')->assertStatus(401)->assertExactJson($esperado);
        // el hash guardado no sirve como token
        $this->api('/ping', TokenApi::hash($this->token))->assertStatus(401);
    }

    public function test_un_token_revocado_o_reemplazado_deja_de_funcionar(): void
    {
        $this->api('/ping')->assertOk();

        $nuevo = TokenApi::generar($this->empresa, $this->admin);
        $this->api('/ping')->assertStatus(401);
        $this->api('/ping', $nuevo)->assertOk();

        TokenApi::vigenteDe($this->empresa->id)->update(['revocado_en' => now()]);
        $this->api('/ping', $nuevo)->assertStatus(401)->assertExactJson(['ok' => false, 'mensaje' => 'Token inválido o revocado.']);
    }

    public function test_una_empresa_desactivada_no_entra_con_su_token(): void
    {
        $this->empresa->update(['activo' => false]);

        $this->api('/productos')->assertStatus(401)->assertJsonPath('ok', false);
    }

    public function test_el_token_se_guarda_como_hash_y_anota_su_ultimo_uso(): void
    {
        $registro = TokenApi::vigenteDe($this->empresa->id);

        $this->assertStringStartsWith(TokenApi::PREFIJO, $this->token);
        $this->assertSame(hash('sha256', $this->token), $registro->token_hash);
        $this->assertSame(substr($this->token, -4), $registro->final);
        $this->assertSame(0, DB::table('tokens_api')->where('token_hash', $this->token)->count());
        $this->assertNull($registro->ultimo_uso_en);

        $this->api('/ping')->assertOk();
        $this->assertNotNull($registro->refresh()->ultimo_uso_en);
    }

    // ---------------------------------------------------------------- aislamiento entre empresas

    public function test_un_token_jamas_lee_productos_de_otra_empresa(): void
    {
        $propio = $this->crearProducto(12);
        [$otra, $ajeno] = $this->otraEmpresa();

        // ni pidiéndolo por parámetro: la empresa sale solo del token
        foreach (['', '?empresa_id='.$otra->id, '?empresa='.$otra->id.'&por_pagina=200'] as $query) {
            $r = $this->api('/productos'.$query)->assertOk();
            $ids = collect($r->json('productos'))->pluck('id');

            $this->assertTrue($ids->contains($propio->id));
            $this->assertFalse($ids->contains($ajeno->id));
            $this->assertSame(1, $r->json('paginacion.total'));
            $this->assertStringNotContainsString('Producto de la otra empresa', $r->getContent());
        }

        // y el token de la otra empresa ve lo suyo, no lo de esta
        $tokenOtra = TokenApi::generar($otra, null);
        $r = $this->api('/productos', $tokenOtra)->assertOk();
        $this->assertSame([$ajeno->id], collect($r->json('productos'))->pluck('id')->all());
        $this->api('/ping', $tokenOtra)->assertJsonPath('empresa', $otra->razon_social);

        // generar el token de una no toca el de la otra
        $this->api('/ping')->assertOk();
    }

    // ---------------------------------------------------------------- forma de la respuesta

    public function test_productos_devuelve_el_contrato_completo(): void
    {
        $categoria = Categoria::create(['empresa_id' => $this->empresa->id, 'nombre' => 'Ropa']);
        $marca = Marca::create(['empresa_id' => $this->empresa->id, 'nombre' => 'Andes']);
        $grupo = ProductoGrupo::create(['empresa_id' => $this->empresa->id, 'nombre' => 'Polo básico', 'atributos' => [['nombre' => 'Color', 'valores' => ['Rojo']], ['nombre' => 'Talla', 'valores' => ['M']]], 'omitidas' => [], 'activo' => true]);

        $polo = $this->crearProducto(35, [
            'codigo_interno' => 'POL-001',
            'nombre' => 'Polo básico Rojo M',
            'descripcion' => 'Algodón pima',
            'categoria_id' => $categoria->id,
            'marca_id' => $marca->id,
            'grupo_id' => $grupo->id,
            'atributos' => ['Color' => 'Rojo', 'Talla' => 'M'],
            'imagen_url' => '/storage/productos/polo.webp',
        ]);
        $polo->presentaciones->first()->update(['precio_mayorista' => 30, 'cantidad_mayorista' => 12]);
        $this->agregarPresentacion($polo, 'Docena', 12, 360);
        // una presentación desactivada no sale
        $this->agregarPresentacion($polo, 'Caja vieja', 24, 700)->update(['activo' => false]);

        $r = $this->api('/productos')->assertOk()->assertHeader('Content-Type', 'application/json');

        $this->assertSame(['ok', 'moneda', 'productos', 'paginacion'], array_keys($r->json()));
        $r->assertJsonPath('ok', true)->assertJsonPath('moneda', 'PEN')
            ->assertJsonPath('paginacion', ['pagina' => 1, 'por_pagina' => 100, 'total' => 1, 'hay_mas' => false]);

        $p = $r->json('productos.0');
        $this->assertSame(self::CAMPOS_PRODUCTO, array_keys($p));
        $this->assertSame($polo->id, $p['id']);
        $this->assertSame('POL-001', $p['codigo']);
        $this->assertSame('Polo básico Rojo M', $p['nombre']);
        $this->assertSame('Algodón pima', $p['descripcion']);
        $this->assertSame('Ropa', $p['categoria']);
        $this->assertSame('Andes', $p['marca']);
        $this->assertSame('Polo básico', $p['grupo']);
        $this->assertTrue($p['activo']);
        $this->assertEquals(35.0, $p['precio']);
        $this->assertSame(['Color' => 'Rojo', 'Talla' => 'M'], $p['atributos']);
        // la foto sale completa y con el dominio del sistema: WhatsApp la descarga desde fuera
        $this->assertSame(rtrim(config('app.url'), '/').'/storage/productos/polo.webp', $p['imagen_url']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $p['actualizado_en']);

        // solo las presentaciones activas, la de por defecto primero
        $this->assertCount(2, $p['presentaciones']);
        $this->assertSame(self::CAMPOS_PRESENTACION, array_keys($p['presentaciones'][0]));
        $this->assertEquals(['nombre' => 'Unidad', 'unidad' => $polo->unidad_base_codigo, 'precio' => 35.0, 'precio_mayorista' => 30.0, 'cantidad_mayorista' => 12.0, 'es_default' => true], $p['presentaciones'][0]);
        $this->assertEquals(['nombre' => 'Docena', 'unidad' => $polo->unidad_base_codigo, 'precio' => 360.0, 'precio_mayorista' => null, 'cantidad_mayorista' => null, 'es_default' => false], $p['presentaciones'][1]);
    }

    public function test_los_campos_vacios_salen_null_y_los_atributos_como_objeto(): void
    {
        $simple = $this->crearProducto(10);
        // sin presentación por defecto no hay precio
        $simple->presentaciones()->update(['es_default' => false]);

        $r = $this->api('/productos')->assertOk();
        $p = $r->json('productos.0');

        foreach (['descripcion', 'categoria', 'marca', 'imagen_url', 'grupo', 'precio'] as $campo) {
            $this->assertNull($p[$campo], $campo);
        }
        // {} y no []: VentaBot espera un objeto
        $this->assertStringContainsString('"atributos":{}', $r->getContent());
    }

    public function test_una_foto_que_ya_es_direccion_completa_no_se_toca(): void
    {
        $this->crearProducto(10, ['imagen_url' => 'https://img.ejemplo.pe/productos/a.webp']);

        $this->api('/productos')->assertJsonPath('productos.0.imagen_url', 'https://img.ejemplo.pe/productos/a.webp');
    }

    public function test_salen_los_inactivos_con_su_campo_y_no_los_eliminados(): void
    {
        $activo = $this->crearProducto(10);
        $inactivo = $this->crearProducto(10, ['activo' => false]);
        $eliminado = $this->crearProducto(10);
        $eliminado->delete();

        $r = $this->api('/productos')->assertOk();
        $porId = collect($r->json('productos'))->keyBy('id');

        $this->assertSame(2, $r->json('paginacion.total'));
        $this->assertTrue($porId[$activo->id]['activo']);
        $this->assertFalse($porId[$inactivo->id]['activo']);
        $this->assertFalse($porId->has($eliminado->id));
    }

    public function test_no_se_filtra_ningun_campo_interno(): void
    {
        $producto = $this->crearProducto(25, ['stock_minimo' => 7]);
        $this->darStock($producto, 40, 13.37);
        $producto->presentaciones->first()->update(['codigo_barras' => '7750000000017']);

        $r = $this->api('/productos')->assertOk();
        $cuerpo = $r->getContent();

        $this->assertSame(self::CAMPOS_PRODUCTO, array_keys($r->json('productos.0')));
        $this->assertSame(self::CAMPOS_PRESENTACION, array_keys($r->json('productos.0.presentaciones.0')));

        foreach (['costo', 'stock', 'proveedor', 'capa', 'lote', 'empresa_id', 'categoria_id', 'marca_id', 'grupo_id', 'factor_conversion', 'codigo_barras', 'tipo_afectacion', 'slug', 'eliminado_en', 'sucursal', '13.37', '7750000000017', $this->empresa->id, $this->empresa->ruc] as $prohibido) {
            $this->assertStringNotContainsStringIgnoringCase((string) $prohibido, $cuerpo, "No debe salir: {$prohibido}");
        }
    }

    // ---------------------------------------------------------------- paginación

    public function test_la_paginacion_recorre_todo_en_orden_estable_sin_repetir(): void
    {
        $ids = collect(range(1, 5))->map(fn () => $this->crearProducto(10)->id)->sort()->values();

        $vistos = collect();
        foreach ([1, 2, 3] as $pagina) {
            $r = $this->api("/productos?pagina={$pagina}&por_pagina=2")->assertOk();
            $r->assertJsonPath('paginacion', ['pagina' => $pagina, 'por_pagina' => 2, 'total' => 5, 'hay_mas' => $pagina < 3]);
            $vistos = $vistos->merge(collect($r->json('productos'))->pluck('id'));
        }

        // ordenado por id, cada producto una sola vez
        $this->assertSame($ids->all(), $vistos->all());

        // una página más allá del final sale vacía, no da error
        $this->api('/productos?pagina=4&por_pagina=2')->assertOk()->assertJsonPath('productos', [])->assertJsonPath('paginacion.hay_mas', false);

        // el máximo permitido se acepta
        $this->api('/productos?por_pagina=200')->assertOk()->assertJsonPath('paginacion.por_pagina', 200);
    }

    public function test_los_parametros_malos_responden_422_diciendo_cual(): void
    {
        $casos = [
            'pagina=0' => 'pagina',
            'pagina=abc' => 'pagina',
            'pagina=-1' => 'pagina',
            'por_pagina=201' => 'por_pagina',
            'por_pagina=0' => 'por_pagina',
            'por_pagina=1.5' => 'por_pagina',
            'modificado_desde=ayer' => 'modificado_desde',
            'modificado_desde=28/11/2026' => 'modificado_desde',
            // tiene forma de fecha pero no existe
            'modificado_desde=2026-02-31' => 'modificado_desde',
            'modificado_desde=2026-13-01T10:00:00Z' => 'modificado_desde',
            'modificado_desde[]=2026-11-28' => 'modificado_desde',
        ];

        foreach ($casos as $query => $parametro) {
            $r = $this->api('/productos?'.$query)->assertStatus(422);
            $this->assertSame(['ok', 'mensaje'], array_keys($r->json()), $query);
            $this->assertFalse($r->json('ok'));
            $this->assertStringContainsString("parámetro {$parametro} ", $r->json('mensaje'), $query);
        }
    }

    // ---------------------------------------------------------------- sincronización incremental

    public function test_modificado_desde_trae_solo_lo_que_cambio(): void
    {
        $quieto = $this->crearProducto(10);
        $editado = $this->crearProducto(10);
        $conPrecioNuevo = $this->crearProducto(10);
        $conPresentacionNueva = $this->crearProducto(10);
        $conPresentacionBorrada = $this->crearProducto(10);
        $extra = $this->agregarPresentacion($conPresentacionBorrada, 'Caja', 12, 100);

        $todos = [$quieto->id, $editado->id, $conPrecioNuevo->id, $conPresentacionNueva->id, $conPresentacionBorrada->id];
        $this->envejecer($todos);

        // nada cambió desde entonces
        $this->api('/productos?modificado_desde=2026-06-01T00:00:00Z')->assertOk()->assertJsonPath('paginacion.total', 0)->assertJsonPath('productos', []);

        // cambia el producto, o solo una de sus presentaciones (precio, alta o baja)
        $editado->update(['nombre' => 'Nombre nuevo']);
        $conPrecioNuevo->presentaciones->first()->update(['precio_venta' => 11.5]);
        $this->agregarPresentacion($conPresentacionNueva, 'Docena', 12, 110);
        $extra->delete();

        $r = $this->api('/productos?modificado_desde=2026-06-01T00:00:00Z')->assertOk();
        $ids = collect($r->json('productos'))->pluck('id');

        $this->assertSame(4, $r->json('paginacion.total'));
        $this->assertEqualsCanonicalizing([$editado->id, $conPrecioNuevo->id, $conPresentacionNueva->id, $conPresentacionBorrada->id], $ids->all());
        $this->assertFalse($ids->contains($quieto->id));
        $this->assertEquals(11.5, collect($r->json('productos'))->firstWhere('id', $conPrecioNuevo->id)['precio']);

        // sin el parámetro salen todos; con una fecha futura, ninguno
        $this->api('/productos')->assertJsonPath('paginacion.total', 5);
        $this->api('/productos?modificado_desde='.now()->addDay()->utc()->format('Y-m-d\TH:i:s\Z'))->assertJsonPath('paginacion.total', 0);
    }

    public function test_renombrar_la_categoria_la_marca_o_el_grupo_cuenta_como_cambio_de_sus_productos(): void
    {
        $categoria = Categoria::create(['empresa_id' => $this->empresa->id, 'nombre' => 'Abonos']);
        $marca = Marca::create(['empresa_id' => $this->empresa->id, 'nombre' => 'Andes']);
        $grupo = ProductoGrupo::create(['empresa_id' => $this->empresa->id, 'nombre' => 'Polo', 'atributos' => [], 'omitidas' => [], 'activo' => true]);

        $deCategoria = $this->crearProducto(10, ['categoria_id' => $categoria->id]);
        $deMarca = $this->crearProducto(10, ['marca_id' => $marca->id]);
        $deGrupo = $this->crearProducto(10, ['grupo_id' => $grupo->id]);
        $suelto = $this->crearProducto(10);
        $this->envejecer([$deCategoria->id, $deMarca->id, $deGrupo->id, $suelto->id]);

        $desde = '/productos?modificado_desde=2026-06-01T00:00:00Z';
        $ids = fn () => collect($this->api($desde)->assertOk()->json('productos'))->pluck('id')->all();

        // guardar sin cambiar el nombre no mueve nada
        $categoria->update(['orden' => 5]);
        $this->assertSame([], $ids());

        $categoria->update(['nombre' => 'Fertilizantes']);
        $this->assertSame([$deCategoria->id], $ids());
        $this->api($desde)->assertJsonPath('productos.0.categoria', 'Fertilizantes');

        $marca->update(['nombre' => 'Andes Perú']);
        $grupo->update(['nombre' => 'Polo básico']);
        $this->assertEqualsCanonicalizing([$deCategoria->id, $deMarca->id, $deGrupo->id], $ids());
    }

    public function test_modificado_desde_acepta_las_formas_iso_8601(): void
    {
        $viejo = $this->crearProducto(10);
        $this->envejecer([$viejo->id], '2026-03-10 12:00:00+00');

        $formas = [
            // [valor, ¿lo incluye?]
            ['2026-03-10T12:00:00Z', true],              // el mismo instante entra (>=)
            ['2026-03-10T12:00:01Z', false],
            ['2026-03-10T07:00:00-05:00', true],         // 12:00 UTC en hora de Lima
            ['2026-03-10T07:00:01-05:00', false],
            ['2026-03-10', true],                        // solo fecha: desde las 00:00 UTC
            ['2026-03-11', false],
            ['2026-03-10T12:00:00.000Z', true],
        ];

        foreach ($formas as [$valor, $incluye]) {
            $this->api('/productos?modificado_desde='.urlencode($valor))->assertOk()->assertJsonPath('paginacion.total', $incluye ? 1 : 0);
        }

        // un "+" sin codificar llega como espacio: se entiende igual
        $this->api('/productos?modificado_desde=2026-03-10T14:00:00+02:00')->assertOk()->assertJsonPath('paginacion.total', 1);
    }

    // ---------------------------------------------------------------- consultas y límites

    public function test_no_hace_una_consulta_por_producto(): void
    {
        $categoria = Categoria::create(['empresa_id' => $this->empresa->id, 'nombre' => 'Abonos']);
        foreach (range(1, 12) as $i) {
            $this->crearProducto(10, ['categoria_id' => $categoria->id]);
        }

        $this->api('/ping')->assertOk(); // deja anotado el último uso: no cuenta abajo

        DB::enableQueryLog();
        $this->api('/productos')->assertOk()->assertJsonPath('paginacion.total', 12);
        $consultas = count(DB::getQueryLog());
        DB::disableQueryLog();

        // token + conteo + productos + categoría + marca + grupo + presentaciones: fijo, con 12 o con 200 productos
        $this->assertLessThanOrEqual(8, $consultas, "Se hicieron {$consultas} consultas para 12 productos");
    }

    public function test_el_limite_es_de_60_consultas_por_minuto_por_token(): void
    {
        foreach (range(1, 60) as $i) {
            $this->api('/ping')->assertOk();
        }

        $r = $this->api('/ping')->assertStatus(429)->assertHeader('Retry-After');
        $this->assertSame(['ok', 'mensaje'], array_keys($r->json()));
        $this->assertFalse($r->json('ok'));

        // el límite es por token: otra empresa sigue consultando
        [$otra] = $this->otraEmpresa();
        $this->api('/ping', TokenApi::generar($otra, null))->assertOk();
    }

    public function test_probar_tokens_inventados_tambien_tiene_tope(): void
    {
        // Cada token falso tendría su propio cupo de 60: lo frena el tope por IP. Se comprueba la definición
        // del límite (600 consultas reales en un test engordan el proceso de toda la suite).
        $limites = fn (?string $token) => collect(RateLimiter::limiter('ventabot')(
            Request::create('/api/ventabot/ping', 'GET', server: array_filter(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_AUTHORIZATION' => $token ? "Bearer {$token}" : null])),
        ));

        [$a, $b, $sin] = [$limites('ipos_falso_a'), $limites('ipos_falso_b'), $limites(null)];

        $this->assertSame([60, 600], $a->pluck('maxAttempts')->all());
        // el cupo de 60 es de cada token; el de 600 es el mismo para toda la IP, mande el token que mande
        $this->assertNotSame($a[0]->key, $b[0]->key);
        $this->assertSame($a[1]->key, $b[1]->key);
        $this->assertSame($a[1]->key, $sin[1]->key);
        $this->assertStringContainsString('203.0.113.9', $a[1]->key);
        // el token no queda escrito en la clave del límite
        $this->assertStringNotContainsString('ipos_falso_a', $a[0]->key);

        // y al agotarse el de la IP, responde con la forma de la API
        $r = ($a[1]->responseCallback)(Request::create('/api/ventabot/ping'), ['Retry-After' => 30]);
        $this->assertSame(429, $r->getStatusCode());
        $this->assertSame(['ok', 'mensaje'], array_keys($r->getData(true)));
    }

    public function test_una_direccion_o_un_metodo_que_no_existen_responden_con_la_forma_de_la_api(): void
    {
        $this->api('/clientes')->assertStatus(404)->assertJsonStructure(['ok', 'mensaje'])->assertJsonPath('ok', false);

        $this->withHeaders(['Authorization' => 'Bearer '.$this->token])->post('/api/ventabot/productos')
            ->assertStatus(405)->assertJsonPath('ok', false);
    }

    // ---------------------------------------------------------------- pantalla de configuración

    public function test_el_admin_genera_el_token_y_solo_lo_ve_una_vez(): void
    {
        TokenApi::where('empresa_id', $this->empresa->id)->delete();

        $this->actingAs($this->admin)->get('/empresa/api')->assertInertia(fn (AssertableInertia $p) => $p
            ->component('Empresa/ApiVentabot')
            ->where('token', null)
            ->where('url_base', rtrim(config('app.url'), '/').'/api/ventabot'));

        // "Generar" lo devuelve en claro en esa única respuesta, que el navegador no debe guardar
        $r = $this->actingAs($this->admin)->postJson('/empresa/api/token')->assertOk()->assertJsonStructure(['token', 'mensaje', 'resumen' => ['final', 'creado_en', 'creado_por', 'ultimo_uso_en']]);
        $this->assertSame(['final', 'creado_en', 'creado_por', 'ultimo_uso_en'], array_keys($r->json('resumen')));
        $claro = $r->json('token');

        $this->assertMatchesRegularExpression('/^ipos_[A-Za-z0-9]{40}$/', $claro);
        $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
        $this->api('/ping', $claro)->assertOk();

        // ni la sesión ni la pantalla lo guardan: después solo se ven los 4 últimos caracteres
        $this->assertStringNotContainsString($claro, serialize(session()->all()));
        $pantalla = $this->actingAs($this->admin)->get('/empresa/api')->assertInertia(fn (AssertableInertia $p) => $p
            ->where('token.final', substr($claro, -4))
            ->where('token.creado_por', $this->admin->nombre_completo)
            ->missing('token.token_hash')
            ->missing('token_nuevo'));
        $this->assertStringNotContainsString($claro, $pantalla->getContent());
        $this->assertStringNotContainsString(TokenApi::hash($claro), $pantalla->getContent());

        // en la base solo está el hash
        $this->assertSame(0, DB::table('tokens_api')->where('empresa_id', $this->empresa->id)->whereRaw('token_hash = ?', [$claro])->count());
        $this->assertDatabaseHas('auditoria', ['empresa_id' => $this->empresa->id, 'accion' => 'empresa.token_api']);
        $this->assertStringNotContainsString($claro, (string) DB::table('auditoria')->where('empresa_id', $this->empresa->id)->where('accion', 'empresa.token_api')->value('detalle'));
    }

    public function test_reemplazar_y_revocar_desde_la_pantalla(): void
    {
        $anterior = $this->token;

        $nuevo = $this->actingAs($this->admin)->postJson('/empresa/api/token')->assertOk()->json('token');

        $this->assertNotSame($anterior, $nuevo);
        $this->api('/ping', $anterior)->assertStatus(401);
        $this->api('/ping', $nuevo)->assertOk();
        // un solo token vigente; el anterior queda como historial
        $this->assertSame(1, TokenApi::where('empresa_id', $this->empresa->id)->whereNull('revocado_en')->count());
        $this->assertSame(2, TokenApi::where('empresa_id', $this->empresa->id)->count());

        $this->actingAs($this->admin)->delete('/empresa/api/token')->assertRedirect('/empresa/api')->assertSessionHas('success');
        $this->api('/ping', $nuevo)->assertStatus(401);
        $this->actingAs($this->admin)->get('/empresa/api')->assertInertia(fn (AssertableInertia $p) => $p->where('token', null));

        // revocar sin token vigente avisa, no revienta
        $this->actingAs($this->admin)->delete('/empresa/api/token')->assertSessionHas('error');
    }

    public function test_solo_quien_gestiona_la_empresa_entra_a_la_pantalla(): void
    {
        $vendedor = $this->crearUsuario('vendedor', 'vendedor'.random_int(1000, 9999).'@test.local');

        $this->actingAs($vendedor)->get('/empresa/api')->assertForbidden();
        $this->actingAs($vendedor)->postJson('/empresa/api/token')->assertForbidden();
        $this->actingAs($vendedor)->delete('/empresa/api/token')->assertForbidden();

        // y el token de siempre sigue vivo
        $this->api('/ping')->assertOk();
    }
}
