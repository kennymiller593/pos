<?php

namespace Tests\Feature;

use App\Models\CuentaConsulta;
use App\Models\Usuario;
use App\Services\ConsultaApiService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as Pedido;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CreaEscenarioPos;
use Tests\TestCase;

/**
 * Cuentas de la API de consultas de DNI y RUC que administra la plataforma (superadmin → Consultas DNI / RUC):
 * cuál se usa, cuáles respaldan cuando se agota la cuota, y el token del .env cuando no hay ninguna.
 */
class ConsultaCuentasTest extends TestCase
{
    use CreaEscenarioPos;
    use DatabaseTransactions;

    private const API = 'https://api.decolecta.test/v1';

    private const SIN_CUOTA = '<html><head><title>403 Forbidden</title></head><body><center><h1>403 Forbidden</h1></center></body></html>';

    /** Tokens a los que la API simulada responde "sin cuota" o "inválido" (null: aún no se simuló). */
    private ?array $agotados = null;

    private array $invalidos = [];

    /** El superadmin es otro usuario: el del negocio sigue consultando DNI y RUC como siempre. */
    private ?Usuario $plataforma = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenarioBase();
        Config::set('services.decolecta.url', self::API);
        Config::set('services.decolecta.token', null);
        Cache::flush();
        Http::preventStrayRequests();
    }

    private function cuenta(string $nombre, string $token, bool $enUso = false, int $orden = 0): CuentaConsulta
    {
        return CuentaConsulta::create(['nombre' => $nombre, 'token' => $token, 'final' => substr($token, -4), 'en_uso' => $enUso, 'orden' => $orden]);
    }

    /** La API responde según el token: los "agotados" dan el 403 en HTML que devuelve Decolecta sin cuota. */
    private function api(array $agotados = [], array $invalidos = []): void
    {
        $primeraVez = $this->agotados === null;
        $this->agotados = $agotados;
        $this->invalidos = $invalidos;
        if (! $primeraVez) {
            return; // Http::fake apila: la simulación ya registrada lee las listas nuevas
        }

        Http::fake(function (Pedido $pedido) {
            $token = str_replace('Bearer ', '', $pedido->header('Authorization')[0] ?? '');

            return match (true) {
                in_array($token, $this->agotados, true) => Http::response(self::SIN_CUOTA, 403, ['Content-Type' => 'text/html']),
                in_array($token, $this->invalidos, true) => Http::response(['message' => 'Unauthenticated.'], 401),
                str_contains($pedido->url(), '/reniec/dni') => Http::response(['document_number' => '46027897', 'first_name' => 'ROXANA', 'first_last_name' => 'QUISPE', 'second_last_name' => 'RAMOS', 'full_name' => 'QUISPE RAMOS ROXANA']),
                default => Http::response(['numero_documento' => '20131312955', 'razon_social' => 'SUPERINTENDENCIA NACIONAL DE ADUANAS', 'direccion' => 'AV. GARCILASO DE LA VEGA 1472', 'ubigeo' => '150101', 'estado' => 'ACTIVO', 'condicion' => 'HABIDO']),
            };
        });
    }

    private function tokenUsado(): string
    {
        return str_replace('Bearer ', '', Http::recorded()->last()[0]->header('Authorization')[0]);
    }

    private function superadmin(): static
    {
        if (! $this->plataforma) {
            $this->plataforma = $this->crearUsuario('admin', 'plataforma'.random_int(1000, 999999).'@test.local');
            $this->plataforma->forceFill(['es_superadmin' => true])->save();
        }

        return $this->actingAs($this->plataforma);
    }

    // ---------------------------------------------------------------- qué cuenta atiende

    public function test_las_consultas_salen_por_la_cuenta_marcada_en_uso(): void
    {
        $this->cuenta('Cuenta 1', 'token-de-la-cuenta-uno', orden: 1);
        $dos = $this->cuenta('Cuenta 2', 'token-de-la-cuenta-dos', enUso: true, orden: 2);
        $this->api();

        $this->actingAs($this->admin)->getJson('/consultas/dni/46027897')->assertOk()->assertJsonPath('nombre_completo', 'QUISPE RAMOS ROXANA');
        $this->assertSame('token-de-la-cuenta-dos', $this->tokenUsado());

        $this->actingAs($this->admin)->getJson('/consultas/ruc/20131312955')->assertOk()->assertJsonPath('razon_social', 'SUPERINTENDENCIA NACIONAL DE ADUANAS');
        $this->assertSame('token-de-la-cuenta-dos', $this->tokenUsado());

        // quedan contadas en esa cuenta, y nada en la otra
        $this->assertSame(2, $dos->refresh()->consultasDeEsteMes());
        $this->assertNotNull($dos->ultimo_ok_en);
        $this->assertSame(0, CuentaConsulta::where('nombre', 'Cuenta 1')->sole()->consultasDeEsteMes());

        // lo ya consultado no vuelve a gastar cuota
        $this->actingAs($this->admin)->getJson('/consultas/dni/46027897')->assertOk();
        Http::assertSentCount(2);
    }

    public function test_si_la_cuenta_en_uso_se_queda_sin_cuota_responde_la_de_respaldo(): void
    {
        $uno = $this->cuenta('Cuenta 1', 'token-agotado-uno', enUso: true, orden: 1);
        $dos = $this->cuenta('Cuenta 2', 'token-bueno-dos', orden: 2);
        $this->api(agotados: ['token-agotado-uno']);

        // el negocio no nota nada: la consulta responde igual
        $this->actingAs($this->admin)->getJson('/consultas/dni/46027897')->assertOk()->assertJsonPath('dni', '46027897');
        $this->assertSame('token-bueno-dos', $this->tokenUsado());

        // la agotada queda en pausa con su motivo, sin perder la marca de "en uso"
        $uno->refresh();
        $this->assertTrue($uno->enPausa());
        $this->assertTrue($uno->en_uso);
        $this->assertStringContainsString('403', $uno->ultimo_error);
        $this->assertStringNotContainsString('<html', $uno->ultimo_error);
        $this->assertSame(1, $dos->refresh()->consultasDeEsteMes());

        // mientras dura la pausa no se le vuelve a preguntar: va directo a la de respaldo
        $this->actingAs($this->admin)->getJson('/consultas/ruc/20131312955')->assertOk();
        Http::assertSentCount(3);
        $this->assertSame('token-bueno-dos', $this->tokenUsado());

        // pasada la pausa se vuelve a intentar con la que está en uso (puede que ya tenga cuota)
        $this->travel(CuentaConsulta::MINUTOS_DE_PAUSA + 1)->minutes();
        $this->api();
        $this->actingAs($this->admin)->getJson('/consultas/dni/10203040')->assertOk();
        $this->assertSame('token-agotado-uno', $this->tokenUsado());
        $this->assertFalse($uno->refresh()->enPausa());
    }

    public function test_si_todas_estan_agotadas_o_son_invalidas_se_avisa_sin_reventar(): void
    {
        $this->cuenta('Cuenta 1', 'token-agotado-uno', enUso: true, orden: 1);
        $this->cuenta('Cuenta 2', 'token-invalido-dos', orden: 2);
        $this->api(agotados: ['token-agotado-uno'], invalidos: ['token-invalido-dos']);

        $this->actingAs($this->admin)->getJson('/consultas/dni/46027897')->assertStatus(503)->assertJsonStructure(['message']);
        $this->actingAs($this->admin)->getJson('/consultas/ruc/20131312955')->assertStatus(503)->assertJsonStructure(['message']);

        $this->assertStringContainsString('401', CuentaConsulta::where('nombre', 'Cuenta 2')->sole()->ultimo_error);
        // un fallo no se guarda en caché: cuando haya cuota, el mismo número se podrá consultar
        $this->assertNull(Cache::get('consulta.dni.46027897'));
        $this->assertNull(Cache::get('consulta.ruc.20131312955'));
    }

    public function test_un_documento_que_no_existe_no_cuenta_como_fallo_de_la_cuenta(): void
    {
        $uno = $this->cuenta('Cuenta 1', 'token-de-la-cuenta-uno', enUso: true);
        $this->cuenta('Cuenta 2', 'token-de-la-cuenta-dos', orden: 2);
        Http::fake(['*' => Http::response(['message' => 'dni no valido'], 422)]);

        $this->actingAs($this->admin)->getJson('/consultas/dni/00000000')->assertStatus(404);
        $this->actingAs($this->admin)->getJson('/consultas/ruc/20000000001')->assertStatus(404);

        // respondió la cuenta en uso y no se probó con la otra
        Http::assertSentCount(2);
        $this->assertFalse($uno->refresh()->enPausa());
        $this->assertSame(2, $uno->consultasDeEsteMes());
    }

    public function test_si_no_hay_conexion_con_la_api_no_se_culpa_a_la_cuenta(): void
    {
        $uno = $this->cuenta('Cuenta 1', 'token-de-la-cuenta-uno', enUso: true);
        $this->cuenta('Cuenta 2', 'token-de-la-cuenta-dos', orden: 2);
        $intentos = 0;
        Http::fake(function () use (&$intentos) {
            $intentos++;
            throw new ConnectionException('sin red');
        });

        $this->actingAs($this->admin)->getJson('/consultas/dni/46027897')->assertStatus(503);

        // un solo intento: con la otra cuenta pasaría lo mismo
        $this->assertSame(1, $intentos);
        $this->assertFalse($uno->refresh()->enPausa());
        $this->assertNull($uno->ultimo_error);
    }

    public function test_sin_cuentas_registradas_se_sigue_usando_el_token_del_servidor(): void
    {
        Config::set('services.decolecta.token', 'token-del-archivo-env');
        $this->api();

        $this->actingAs($this->admin)->getJson('/consultas/dni/46027897')->assertOk();
        $this->assertSame('token-del-archivo-env', $this->tokenUsado());

        // y con cuentas registradas, el del servidor ya no se usa aunque exista
        Cache::flush();
        $this->cuenta('Cuenta 1', 'token-de-la-cuenta-uno', enUso: true);
        $this->actingAs($this->admin)->getJson('/consultas/dni/46027897')->assertOk();
        $this->assertSame('token-de-la-cuenta-uno', $this->tokenUsado());
    }

    public function test_sin_ninguna_cuenta_ni_token_la_consulta_avisa_que_no_esta_disponible(): void
    {
        Http::fake();

        $this->actingAs($this->admin)->getJson('/consultas/ruc/20131312955')->assertStatus(503);
        $this->actingAs($this->admin)->getJson('/consultas/dni/46027897')->assertStatus(503);
        Http::assertNothingSent();
    }

    // ---------------------------------------------------------------- pantalla del superadmin

    public function test_solo_la_plataforma_administra_las_cuentas(): void
    {
        $cuenta = $this->cuenta('Cuenta 1', 'token-de-la-cuenta-uno', enUso: true);

        // el administrador de un negocio no entra
        $this->actingAs($this->admin)->get('/admin/consultas')->assertForbidden();
        $this->actingAs($this->admin)->post('/admin/consultas', ['nombre' => 'X', 'token' => 'token-cualquiera-largo'])->assertForbidden();
        $this->actingAs($this->admin)->post("/admin/consultas/{$cuenta->id}/usar")->assertForbidden();
        $this->actingAs($this->admin)->delete("/admin/consultas/{$cuenta->id}")->assertForbidden();
        $this->assertSame(1, CuentaConsulta::count());
    }

    public function test_el_superadmin_agrega_cuentas_y_el_token_queda_cifrado(): void
    {
        Config::set('services.decolecta.token', 'token-del-archivo-env');

        $this->superadmin()->get('/admin/consultas')->assertInertia(fn (AssertableInertia $p) => $p
            ->component('Admin/Consultas')->has('cuentas', 0)->where('token_servidor', '-env'));

        // la primera queda en uso; la segunda, de respaldo
        $this->superadmin()->post('/admin/consultas', ['nombre' => ' Cuenta 1 ', 'token' => ' sk_cuenta_uno_ABCD1111 '])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->superadmin()->post('/admin/consultas', ['nombre' => 'Cuenta 2', 'token' => 'sk_cuenta_dos_ABCD2222'])->assertSessionHasNoErrors();

        $uno = CuentaConsulta::where('nombre', 'Cuenta 1')->sole();
        $dos = CuentaConsulta::where('nombre', 'Cuenta 2')->sole();
        $this->assertSame([true, false], [$uno->en_uso, $dos->en_uso]);
        $this->assertSame(['sk_cuenta_uno_ABCD1111', '1111'], [$uno->token, $uno->final]);

        // en la base no está el token en claro
        $guardado = DB::table('consulta_cuentas')->where('id', $uno->id)->value('token');
        $this->assertNotSame('sk_cuenta_uno_ABCD1111', $guardado);
        $this->assertStringNotContainsString('cuenta_uno', $guardado);

        // ni viaja a la pantalla: solo sus 4 últimos caracteres
        $r = $this->superadmin()->get('/admin/consultas')->assertInertia(fn (AssertableInertia $p) => $p
            ->has('cuentas', 2)
            ->where('cuentas.0.nombre', 'Cuenta 1')->where('cuentas.0.en_uso', true)->where('cuentas.0.final', '1111')
            ->where('cuentas.1.en_uso', false)
            ->missing('cuentas.0.token'));
        $this->assertStringNotContainsString('sk_cuenta_uno', $r->getContent());

        $this->assertDatabaseHas('auditoria', ['accion' => 'plataforma.consulta_cuenta']);
        $this->assertSame(0, DB::table('auditoria')->where('accion', 'plataforma.consulta_cuenta')->where('detalle', 'like', '%sk_cuenta%')->count());

        // validaciones
        $this->superadmin()->post('/admin/consultas', ['nombre' => '', 'token' => 'corto'])->assertSessionHasErrors(['nombre', 'token']);
    }

    public function test_el_superadmin_elige_cual_usar_y_las_consultas_cambian_de_cuenta(): void
    {
        $uno = $this->cuenta('Cuenta 1', 'token-de-la-cuenta-uno', enUso: true, orden: 1);
        $dos = $this->cuenta('Cuenta 2', 'token-de-la-cuenta-dos', orden: 2);
        $dos->update(['pausada_hasta' => now()->addMinutes(20), 'ultimo_error' => 'Cuota agotada']);
        $this->api();

        $this->superadmin()->post("/admin/consultas/{$dos->id}/usar")->assertSessionHas('success');

        // una sola en uso, y elegirla le quita la pausa
        $this->assertSame([false, true], [$uno->refresh()->en_uso, $dos->refresh()->en_uso]);
        $this->assertFalse($dos->enPausa());
        $this->assertSame(1, CuentaConsulta::where('en_uso', true)->count());

        $this->actingAs($this->admin)->getJson('/consultas/dni/46027897')->assertOk();
        $this->assertSame('token-de-la-cuenta-dos', $this->tokenUsado());
    }

    public function test_probar_una_cuenta_dice_si_responde_o_por_que_no(): void
    {
        $buena = $this->cuenta('Cuenta buena', 'token-bueno-uno', enUso: true);
        $agotada = $this->cuenta('Cuenta agotada', 'token-agotado-dos', orden: 2);
        $this->api(agotados: ['token-agotado-dos']);

        $r = $this->superadmin()->post("/admin/consultas/{$buena->id}/probar")->assertSessionHas('success');
        $this->assertStringContainsString('SUPERINTENDENCIA NACIONAL DE ADUANAS', $r->getSession()->get('success'));

        // se prueba ESA cuenta (no cae en la de respaldo) y se explica el motivo
        $r = $this->superadmin()->post("/admin/consultas/{$agotada->id}/probar")->assertSessionHas('error');
        $this->assertSame('token-agotado-dos', $this->tokenUsado());
        $this->assertStringContainsString('Cuota agotada', $r->getSession()->get('error'));
        $this->assertTrue($agotada->refresh()->enPausa());

        // una cuenta en pausa también se puede probar (para saber si ya le renovaron la cuota)
        $this->api();
        $this->superadmin()->post("/admin/consultas/{$agotada->id}/probar")->assertSessionHas('success');
        $this->assertFalse($agotada->refresh()->enPausa());
    }

    public function test_editar_cambia_el_token_y_eliminar_la_cuenta_en_uso_pasa_a_la_siguiente(): void
    {
        $uno = $this->cuenta('Cuenta 1', 'token-de-la-cuenta-uno', enUso: true, orden: 1);
        $uno->update(['pausada_hasta' => now()->addMinutes(20), 'ultimo_error' => 'Cuota agotada', 'ultimo_error_en' => now()]);
        $dos = $this->cuenta('Cuenta 2', 'token-de-la-cuenta-dos', orden: 2);

        // solo el nombre: el token se conserva
        $this->superadmin()->put("/admin/consultas/{$uno->id}", ['nombre' => 'Principal', 'token' => ''])->assertSessionHasNoErrors();
        $this->assertSame(['Principal', 'token-de-la-cuenta-uno'], [$uno->refresh()->nombre, $uno->token]);
        $this->assertTrue($uno->enPausa());

        // token nuevo: empieza limpio, sin la pausa de la cuota anterior
        $this->superadmin()->put("/admin/consultas/{$uno->id}", ['nombre' => 'Principal', 'token' => 'token-renovado-XYZ9'])->assertSessionHasNoErrors();
        $this->assertSame(['token-renovado-XYZ9', 'XYZ9'], [$uno->refresh()->token, $uno->final]);
        $this->assertFalse($uno->enPausa());
        $this->assertNull($uno->ultimo_error);

        // al eliminar la que estaba en uso, la siguiente toma su lugar
        $this->superadmin()->delete("/admin/consultas/{$uno->id}")->assertSessionHas('success');
        $this->assertNull(CuentaConsulta::find($uno->id));
        $this->assertTrue($dos->refresh()->en_uso);
    }

    // ---------------------------------------------------------------- cuentas de APIsPERU

    private function cuentaApisPeru(bool $enUso = true, int $orden = 1): CuentaConsulta
    {
        Config::set('services.apisperu.url', 'https://dniruc.apisperu.test/api/v1');

        return CuentaConsulta::create(['proveedor' => 'apisperu', 'nombre' => 'APIsPERU', 'token' => 'token-de-apisperu', 'final' => 'peru', 'en_uso' => $enUso, 'orden' => $orden]);
    }

    public function test_una_cuenta_de_apisperu_responde_con_los_mismos_datos_que_decolecta(): void
    {
        $cuenta = $this->cuentaApisPeru();
        Http::fake([
            '*/dni/46027897' => Http::response(['dni' => '46027897', 'nombres' => 'ROXANA', 'apellidoPaterno' => 'QUISPE', 'apellidoMaterno' => 'RAMOS', 'codVerifica' => '3']),
            '*/ruc/20131312955' => Http::response(['ruc' => '20131312955', 'razonSocial' => 'SUPERINTENDENCIA NACIONAL DE ADUANAS', 'nombreComercial' => null, 'telefonos' => [], 'estado' => 'ACTIVO', 'condicion' => 'HABIDO', 'direccion' => 'AV. GARCILASO DE LA VEGA 1472', 'departamento' => 'LIMA', 'provincia' => 'LIMA', 'distrito' => 'LIMA', 'ubigeo' => '150101', 'capital' => '']),
        ]);

        $this->actingAs($this->admin)->getJson('/consultas/dni/46027897')->assertOk()
            ->assertExactJson(['dni' => '46027897', 'nombre_completo' => 'QUISPE RAMOS ROXANA', 'nombres' => 'ROXANA', 'apellidos' => 'QUISPE RAMOS']);
        $this->actingAs($this->admin)->getJson('/consultas/ruc/20131312955')->assertOk()
            ->assertExactJson(['ruc' => '20131312955', 'razon_social' => 'SUPERINTENDENCIA NACIONAL DE ADUANAS', 'direccion' => 'AV. GARCILASO DE LA VEGA 1472', 'distrito' => 'LIMA', 'provincia' => 'LIMA', 'departamento' => 'LIMA', 'ubigeo' => '150101', 'estado' => 'ACTIVO', 'condicion' => 'HABIDO']);

        // el token va en la cabecera, nunca en la dirección
        $this->assertSame('token-de-apisperu', $this->tokenUsado());
        Http::assertNotSent(fn (Pedido $p) => str_contains($p->url(), 'token'));
        $this->assertSame(2, $cuenta->refresh()->consultasDeEsteMes());

        $this->superadmin()->post("/admin/consultas/{$cuenta->id}/probar")->assertSessionHas('success');
    }

    public function test_apisperu_dice_con_un_200_que_no_existe_o_que_se_acabo_el_limite(): void
    {
        $cuenta = $this->cuentaApisPeru();
        $this->cuenta('Decolecta', 'token-bueno-dos', orden: 2);
        Http::fake([
            '*/dni/00000000' => Http::response(['success' => false, 'message' => 'No se encontraron resultados.']),
            '*/dni/46027897' => Http::response(['success' => false, 'message' => 'Superó el límite de consultas de su plan.']),
            '*/dni/10203040' => Http::response(['success' => false, 'message' => 'Algo raro pasó']),
            'https://api.decolecta.test/*' => Http::response(['document_number' => '1', 'first_name' => 'ROXANA', 'first_last_name' => 'QUISPE', 'second_last_name' => 'RAMOS', 'full_name' => 'QUISPE RAMOS ROXANA']),
        ]);

        // no existe: es una respuesta válida, la cuenta sigue bien y no se gasta la de respaldo
        $this->actingAs($this->admin)->getJson('/consultas/dni/00000000')->assertStatus(404);
        Http::assertSentCount(1);
        $this->assertFalse($cuenta->refresh()->enPausa());

        // un mensaje que no se reconoce: responde el respaldo, el motivo queda a la vista y no se pausa
        $this->actingAs($this->admin)->getJson('/consultas/dni/10203040')->assertOk();
        $this->assertStringContainsString('Algo raro pasó', $cuenta->refresh()->ultimo_error);
        $this->assertFalse($cuenta->enPausa());

        // sin límite: se pausa y responde Decolecta
        $this->actingAs($this->admin)->getJson('/consultas/dni/46027897')->assertOk()->assertJsonPath('nombre_completo', 'QUISPE RAMOS ROXANA');
        $this->assertTrue($cuenta->refresh()->enPausa());
        $this->assertStringContainsString('límite', $cuenta->ultimo_error);
    }

    public function test_si_un_proveedor_esta_caido_responde_el_otro(): void
    {
        $this->cuentaApisPeru();
        $this->cuenta('Decolecta', 'token-bueno-dos', orden: 2);
        Http::fake(function (Pedido $p) {
            if (str_contains($p->url(), 'apisperu')) {
                throw new ConnectionException('sin red');
            }

            return Http::response(['document_number' => '46027897', 'first_name' => 'ROXANA', 'first_last_name' => 'QUISPE', 'second_last_name' => 'RAMOS', 'full_name' => 'QUISPE RAMOS ROXANA']);
        });

        $this->actingAs($this->admin)->getJson('/consultas/dni/46027897')->assertOk();
    }

    public function test_el_tipo_de_cambio_no_se_pide_a_apisperu(): void
    {
        $this->cuentaApisPeru();
        $api = app(ConsultaApiService::class);
        $this->assertSame([], $api->cuentas('tipo-cambio/sunat'));

        // sin cuentas de Decolecta queda el token del servidor; con alguna, se usa esa
        Config::set('services.decolecta.token', 'token-del-archivo-env');
        $this->assertSame(['token-del-archivo-env'], $api->cuentas('tipo-cambio/sunat'));
        $this->cuenta('Decolecta', 'token-bueno-dos', orden: 2);
        $this->assertSame(['Decolecta'], array_map(fn ($c) => $c->nombre, $api->cuentas('tipo-cambio/sunat')));
        $this->assertCount(2, $api->cuentas());
    }

    public function test_el_superadmin_elige_el_proveedor_al_agregar_la_cuenta(): void
    {
        $this->superadmin()->post('/admin/consultas', ['proveedor' => 'apisperu', 'nombre' => 'Nueva', 'token' => 'token-de-apisperu-1'])->assertSessionHasNoErrors();
        $cuenta = CuentaConsulta::sole();
        $this->assertSame('apisperu', $cuenta->proveedor);

        $this->superadmin()->get('/admin/consultas')->assertInertia(fn (AssertableInertia $p) => $p->where('cuentas.0.proveedor', 'apisperu')->has('proveedores', 2));
        $this->superadmin()->post('/admin/consultas', ['proveedor' => 'otro', 'nombre' => 'X', 'token' => 'token-cualquiera-largo'])->assertSessionHasErrors('proveedor');

        // al editar no cambia de proveedor, aunque se mande
        $this->superadmin()->put("/admin/consultas/{$cuenta->id}", ['proveedor' => 'decolecta', 'nombre' => 'Nueva 2'])->assertSessionHasNoErrors();
        $this->assertSame(['apisperu', 'Nueva 2'], [$cuenta->refresh()->proveedor, $cuenta->nombre]);
    }
}
