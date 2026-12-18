<?php

namespace Tests\Feature;

use App\Models\Auditoria;
use App\Models\Empresa;
use App\Models\Rol;
use App\Models\Rubro;
use App\Models\Sucursal;
use App\Models\Usuario;
use App\Services\EmpresasVinculadasService;
use App\Services\ImpersonacionService;
use App\Services\SuscripcionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Concerns\CreaEscenarioPos;
use Tests\TestCase;

/** Selector "Empresa activa": una persona con cuenta en dos empresas pasa de una a otra sin cerrar sesión. */
class MisEmpresasTest extends TestCase
{
    use CreaEscenarioPos;

    private Empresa $otraEmpresa;

    private Usuario $otraCuenta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenarioBase();
        [$this->otraEmpresa, $this->otraCuenta] = $this->otraEmpresaConCuenta();
        // el dueño de cada cuenta ya tiene su contraseña propia, salvo en las pruebas que dicen lo contrario
        $this->admin->forceFill(['password_propia_en' => now()])->save();
        foreach ([$this->admin, $this->otraCuenta] as $u) {
            RateLimiter::clear("vincular-empresa:{$u->id}");
            RateLimiter::clear('vincular-destino:'.sha1($u->email));
            RateLimiter::clear("password-propia:{$u->id}");
        }
    }

    /** @return array{Empresa, Usuario} */
    private function otraEmpresaConCuenta(string $rol = 'admin', string $clave = 'otraclave456'): array
    {
        $sufijo = (string) random_int(10000000, 99999999);
        $empresa = Empresa::create(['ruc' => "20{$sufijo}8", 'razon_social' => "Otra Empresa {$sufijo}", 'regimen_tributario' => 'MYPE', 'rubro_codigo' => Rubro::query()->value('codigo'), 'activo' => true]);
        $sucursal = Sucursal::create(['empresa_id' => $empresa->id, 'codigo_sunat' => '0000', 'nombre' => 'Central', 'activo' => true]);
        app(SuscripcionService::class)->iniciarPrueba($empresa);
        $cuenta = Usuario::create([
            'empresa_id' => $empresa->id, 'sucursal_id' => $sucursal->id, 'rol_id' => Rol::where('codigo', $rol)->value('id'),
            'email' => "otra{$sufijo}@test.local", 'password_hash' => $clave, 'nombre_completo' => 'Dueño Otra', 'activo' => true, 'email_verificado_en' => now(), 'password_propia_en' => now(),
        ]);

        return [$empresa, $cuenta];
    }

    private function vincular(?Usuario $como = null, ?Usuario $con = null, string $clave = 'otraclave456')
    {
        return $this->actingAs($como ?? $this->admin)->post('/mis-empresas', ['email' => ($con ?? $this->otraCuenta)->email, 'password' => $clave]);
    }

    private function grupo(Usuario $u): ?string
    {
        return DB::table('usuario_vinculos')->where('usuario_id', $u->id)->value('grupo_id');
    }

    public function test_sin_empresas_vinculadas_el_menu_no_trae_selector(): void
    {
        $this->actingAs($this->admin)->get('/mis-empresas')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Cuenta/MisEmpresas')->where('vinculadas', [])->where('auth.user.empresas_vinculadas', [])->where('soloLectura', false));
    }

    public function test_vincula_con_el_correo_y_la_clave_de_la_otra_cuenta_y_queda_en_las_dos(): void
    {
        $this->vincular()->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertNotNull($this->grupo($this->admin));
        $this->assertSame($this->grupo($this->admin), $this->grupo($this->otraCuenta));
        $this->actingAs($this->admin)->get('/dashboard')
            ->assertInertia(fn ($p) => $p->where('auth.user.empresas_vinculadas.0.usuario_id', $this->otraCuenta->id)->where('auth.user.empresas_vinculadas.0.empresa', $this->otraEmpresa->razon_social));
        // desde la otra empresa también se ve esta
        $this->actingAs($this->otraCuenta)->get('/mis-empresas')->assertInertia(fn ($p) => $p->where('vinculadas.0.usuario_id', $this->admin->id));
        $this->assertTrue(Auditoria::where('empresa_id', $this->empresa->id)->where('accion', 'cuenta.empresa_vinculada')->exists());
        $this->assertTrue(Auditoria::where('empresa_id', $this->otraEmpresa->id)->where('accion', 'cuenta.empresa_vinculada')->exists());
    }

    public function test_con_la_clave_equivocada_no_vincula_y_no_dice_si_el_correo_existe(): void
    {
        $mala = $this->vincular(clave: 'no-es-la-clave');
        $mala->assertSessionHasErrors('email');
        $mensaje = session('errors')->first('email');

        $this->actingAs($this->admin)->post('/mis-empresas', ['email' => 'nadie-'.uniqid().'@test.local', 'password' => 'otraclave456'])->assertSessionHasErrors('email');
        $this->assertSame($mensaje, session('errors')->first('email'));
        $this->assertNull($this->grupo($this->admin));
    }

    public function test_tener_el_mismo_correo_no_vincula_nada(): void
    {
        // el administrador de otra empresa crea un usuario con el correo de alguien de esta: no gana acceso a esta
        $intruso = Usuario::create(['empresa_id' => $this->otraEmpresa->id, 'rol_id' => Rol::where('codigo', 'admin')->value('id'), 'email' => $this->admin->email, 'password_hash' => 'clave-del-intruso', 'nombre_completo' => 'Intruso', 'activo' => true, 'email_verificado_en' => now()]);

        $this->actingAs($intruso)->get('/dashboard')->assertInertia(fn ($p) => $p->where('auth.user.empresas_vinculadas', []));
        $this->actingAs($intruso)->post("/mis-empresas/{$this->admin->id}/entrar")->assertSessionHas('error');
        $this->assertSame($intruso->id, auth()->id());
        // y para vincular necesita la contraseña de la cuenta de esta empresa, que no tiene
        $this->actingAs($intruso)->post('/mis-empresas', ['email' => $this->admin->email, 'password' => 'clave-del-intruso'])->assertSessionHasErrors('email');
        $this->assertNull($this->grupo($this->admin));
    }

    public function test_demasiados_intentos_fallidos_bloquean_un_rato(): void
    {
        for ($i = 0; $i < EmpresasVinculadasService::MAX_INTENTOS; $i++) {
            $this->vincular(clave: "mala{$i}")->assertSessionHasErrors('email');
        }

        // ni con la clave correcta
        $this->vincular()->assertSessionHasErrors('email');
        $this->assertStringContainsString('Demasiados intentos', session('errors')->first('email'));
        $this->assertNull($this->grupo($this->admin));
    }

    public function test_no_vincula_una_cuenta_de_la_misma_empresa_ni_una_inactiva_ni_la_plataforma(): void
    {
        $cajero = $this->crearUsuario('cajero', 'cajero'.uniqid().'@test.local');
        $this->actingAs($this->admin)->post('/mis-empresas', ['email' => $cajero->email, 'password' => 'secreto123'])->assertSessionHasErrors('email');

        $this->otraCuenta->update(['activo' => false]);
        $this->vincular()->assertSessionHasErrors('email');

        $this->otraCuenta->update(['activo' => true]);
        $this->otraCuenta->forceFill(['es_superadmin' => true])->save();
        $this->vincular()->assertSessionHasErrors('email');

        $this->assertNull($this->grupo($this->admin));
    }

    public function test_cambia_de_empresa_sin_contrasena_y_carga_todo_lo_de_la_otra(): void
    {
        $this->vincular();
        session(['sucursal_activa_id' => $this->sucursal->id]);

        $this->actingAs($this->admin)->withHeader('X-Inertia', 'true')->post("/mis-empresas/{$this->otraCuenta->id}/entrar")
            ->assertStatus(409)->assertHeader('X-Inertia-Location', route('inicio'));

        $this->assertSame($this->otraCuenta->id, auth()->id());
        $this->assertNull(session('sucursal_activa_id'));
        $this->flushHeaders()->get('/dashboard')->assertOk()->assertInertia(fn ($p) => $p->where('auth.user.empresa.id', $this->otraEmpresa->id)->where('auth.user.empresas_vinculadas.0.usuario_id', $this->admin->id));
        $this->assertTrue(Auditoria::where('empresa_id', $this->empresa->id)->where('accion', 'cuenta.cambio_empresa')->exists());
        $this->assertTrue(Auditoria::where('empresa_id', $this->otraEmpresa->id)->where('accion', 'cuenta.ingreso_desde_empresa')->exists());
    }

    public function test_en_la_otra_empresa_valen_los_permisos_de_esa_cuenta(): void
    {
        [, $cajeroAlla] = $this->otraEmpresaConCuenta('cajero');
        $this->vincular(con: $cajeroAlla)->assertSessionHas('success');

        $this->actingAs($this->admin)->post("/mis-empresas/{$cajeroAlla->id}/entrar");
        $this->assertSame($cajeroAlla->id, auth()->id());
        // aquí es administrador, allá cajero: no entra a Usuarios
        $this->get('/usuarios')->assertForbidden();
    }

    public function test_no_se_entra_a_una_cuenta_que_no_esta_vinculada(): void
    {
        $this->actingAs($this->admin)->post("/mis-empresas/{$this->otraCuenta->id}/entrar")->assertSessionHas('error');
        $this->assertSame($this->admin->id, auth()->id());

        // ni a otro usuario de la misma empresa
        $cajero = $this->crearUsuario('cajero', 'cajero'.uniqid().'@test.local');
        $this->actingAs($this->admin)->post("/mis-empresas/{$cajero->id}/entrar")->assertSessionHas('error');
        $this->assertSame($this->admin->id, auth()->id());
    }

    public function test_usuario_o_empresa_desactivados_no_se_pueden_abrir_y_la_lista_dice_por_que(): void
    {
        $this->vincular();
        $this->otraCuenta->update(['activo' => false]);

        $this->actingAs($this->admin)->get('/mis-empresas')->assertInertia(fn ($p) => $p->where('vinculadas.0.disponible', false)->where('auth.user.empresas_vinculadas', []));
        $this->actingAs($this->admin)->post("/mis-empresas/{$this->otraCuenta->id}/entrar")->assertSessionHas('error');
        $this->assertSame($this->admin->id, auth()->id());

        $this->otraCuenta->update(['activo' => true]);
        $this->otraEmpresa->update(['activo' => false]);
        $this->actingAs($this->admin)->post("/mis-empresas/{$this->otraCuenta->id}/entrar")->assertSessionHas('error');
        $this->assertSame($this->admin->id, auth()->id());
    }

    public function test_quitar_una_empresa_corta_el_acceso_en_los_dos_sentidos(): void
    {
        $this->vincular();

        $this->actingAs($this->admin)->delete("/mis-empresas/{$this->otraCuenta->id}")->assertSessionHas('success');

        $this->assertNull($this->grupo($this->admin));
        $this->assertNull($this->grupo($this->otraCuenta));
        $this->actingAs($this->otraCuenta)->post("/mis-empresas/{$this->admin->id}/entrar")->assertSessionHas('error');
        $this->assertSame($this->otraCuenta->id, auth()->id());
    }

    public function test_tres_empresas_quedan_en_un_solo_grupo_y_quitar_una_deja_las_otras_dos(): void
    {
        [, $tercera] = $this->otraEmpresaConCuenta(clave: 'tercera789');
        $this->vincular();
        $this->vincular(como: $this->otraCuenta, con: $tercera, clave: 'tercera789')->assertSessionHas('success');

        $this->actingAs($this->admin)->get('/dashboard')->assertInertia(fn ($p) => $p->has('auth.user.empresas_vinculadas', 2));

        $this->actingAs($this->admin)->delete("/mis-empresas/{$tercera->id}")->assertSessionHas('success');
        $this->assertNull($this->grupo($tercera));
        $this->assertSame($this->grupo($this->admin), $this->grupo($this->otraCuenta));
    }

    public function test_no_admite_dos_cuentas_de_la_misma_empresa_en_la_lista(): void
    {
        $this->vincular();
        $segunda = Usuario::create(['empresa_id' => $this->otraEmpresa->id, 'rol_id' => Rol::where('codigo', 'cajero')->value('id'), 'email' => 'segunda'.uniqid().'@test.local', 'password_hash' => 'segunda789', 'nombre_completo' => 'Segunda', 'activo' => true, 'email_verificado_en' => now(), 'password_propia_en' => now()]);

        $this->vincular(con: $segunda, clave: 'segunda789')->assertSessionHasErrors('email');
        $this->assertNull($this->grupo($segunda));
    }

    public function test_si_el_administrador_le_cambia_la_clave_o_el_correo_a_un_usuario_se_pierde_su_vinculo(): void
    {
        $cajero = $this->crearUsuario('cajero', 'cajero'.uniqid().'@test.local');
        $cajero->forceFill(['password_propia_en' => now()])->save();
        $this->vincular(como: $cajero)->assertSessionHas('success');
        $datos = ['nombre_completo' => $cajero->nombre_completo, 'email' => $cajero->email, 'rol_id' => $cajero->rol_id, 'sucursal_ids' => [], 'activo' => true];

        // cambiarle el nombre no toca nada
        $this->actingAs($this->admin)->put("/usuarios/{$cajero->id}", [...$datos, 'nombre_completo' => 'Otro Nombre'])->assertSessionHasNoErrors();
        $this->assertNotNull($this->grupo($cajero));

        // el administrador le pone una contraseña: ya no puede usarla para saltar a la otra empresa
        $this->actingAs($this->admin)->put("/usuarios/{$cajero->id}", [...$datos, 'password' => 'NuevaClave2026', 'password_confirmation' => 'NuevaClave2026'])->assertSessionHasNoErrors();
        $this->assertNull($this->grupo($cajero));
        $this->assertNull($this->grupo($this->otraCuenta));
        $this->actingAs($cajero->fresh())->post("/mis-empresas/{$this->otraCuenta->id}/entrar")->assertSessionHas('error');

        // con la contraseña que le puso el administrador ya no vincula: primero crea la suya
        $this->assertNull($cajero->fresh()->password_propia_en);
        $this->vincular(como: $cajero->fresh())->assertSessionHasErrors('email');
        $this->actingAs($cajero->fresh())->post('/mis-empresas/password', ['password_actual' => 'NuevaClave2026', 'password' => 'SoloMia2026x', 'password_confirmation' => 'SoloMia2026x'])->assertSessionHasNoErrors();

        // lo mismo si le cambia el correo
        $this->vincular(como: $cajero->fresh())->assertSessionHas('success');
        $this->actingAs($this->admin)->put("/usuarios/{$cajero->id}", [...$datos, 'email' => 'nuevo'.uniqid().'@test.local'])->assertSessionHasNoErrors();
        $this->assertNull($this->grupo($cajero));
    }

    public function test_la_clave_que_puso_el_administrador_al_crear_al_usuario_no_abre_la_otra_empresa(): void
    {
        // el administrador crea al cajero y conoce su clave inicial
        $email = 'nuevo'.uniqid().'@test.local';
        $this->actingAs($this->admin)->post('/usuarios', ['nombre_completo' => 'Cajero Nuevo', 'email' => $email, 'rol_id' => Rol::where('codigo', 'cajero')->value('id'), 'sucursal_ids' => [], 'password' => 'ClaveInicial2026', 'password_confirmation' => 'ClaveInicial2026', 'activo' => true])->assertSessionHasNoErrors();
        $cajero = Usuario::where('email', $email)->firstOrFail();
        $this->assertNull($cajero->password_propia_en);

        // con esa clave no se vincula nada, ni desde su cuenta ni hacia ella
        $this->vincular(como: $cajero)->assertSessionHasErrors('email');
        $this->actingAs($this->otraCuenta)->post('/mis-empresas', ['email' => $email, 'password' => 'ClaveInicial2026'])->assertSessionHasErrors('email');
        $this->assertNull($this->grupo($cajero));
        $this->assertNull($this->grupo($this->otraCuenta));
        $this->actingAs($cajero)->get('/mis-empresas')->assertInertia(fn ($p) => $p->where('actual.password_propia', false));

        // el cajero crea la suya (hace falta la actual, y que sea distinta) y recién entonces vincula
        $this->actingAs($cajero)->post('/mis-empresas/password', ['password_actual' => 'no-es', 'password' => 'SoloMia2026x', 'password_confirmation' => 'SoloMia2026x'])->assertSessionHasErrors('password_actual');
        $this->actingAs($cajero)->post('/mis-empresas/password', ['password_actual' => 'ClaveInicial2026', 'password' => 'ClaveInicial2026', 'password_confirmation' => 'ClaveInicial2026'])->assertSessionHasErrors('password_actual');
        $this->actingAs($cajero)->post('/mis-empresas/password', ['password_actual' => 'ClaveInicial2026', 'password' => 'SoloMia2026x', 'password_confirmation' => 'SoloMia2026x'])->assertSessionHasNoErrors();
        $cajero->refresh();
        $this->assertNotNull($cajero->password_propia_en);
        $this->assertTrue(Hash::check('SoloMia2026x', $cajero->password_hash));

        $this->vincular(como: $cajero)->assertSessionHas('success');
        // la clave inicial que conoce el administrador ya no entra
        $this->assertFalse(Hash::check('ClaveInicial2026', $cajero->password_hash));
    }

    public function test_recuperar_la_clave_por_correo_suelta_los_vinculos(): void
    {
        $this->vincular();
        $token = 'token-de-prueba-'.uniqid();
        DB::table('recuperaciones_password')->updateOrInsert(['email' => $this->otraCuenta->email], ['token' => Hash::make($token), 'creado_en' => now()]);
        auth()->logout();

        $this->post('/restablecer-password', ['token' => $token, 'email' => $this->otraCuenta->email, 'password' => 'Recuperada2026', 'password_confirmation' => 'Recuperada2026'])->assertRedirect('/login');

        // quien controla ese buzón entra a esa cuenta, pero no pasa a la otra empresa
        $this->assertNull($this->grupo($this->otraCuenta));
        $this->assertNull($this->grupo($this->admin));
        $this->actingAs($this->otraCuenta->fresh())->post("/mis-empresas/{$this->admin->id}/entrar")->assertSessionHas('error');
        $this->assertSame($this->otraCuenta->id, auth()->id());
    }

    public function test_vincular_y_quitar_una_cuenta_propia_no_devuelve_los_intentos(): void
    {
        [, $propia] = $this->otraEmpresaConCuenta(clave: 'propia789');
        [, $victima] = $this->otraEmpresaConCuenta();

        for ($i = 0; $i < EmpresasVinculadasService::MAX_INTENTOS - 1; $i++) {
            $this->vincular(con: $victima, clave: "mala{$i}")->assertSessionHasErrors('email');
        }
        $this->vincular(con: $propia, clave: 'propia789')->assertSessionHas('success');
        $this->actingAs($this->admin)->delete("/mis-empresas/{$propia->id}")->assertSessionHas('success');

        $this->vincular(con: $victima, clave: 'mala-final')->assertSessionHasErrors('email');
        $this->vincular(con: $victima)->assertSessionHasErrors('email');
        $this->assertStringContainsString('Demasiados intentos', session('errors')->first('email'));
    }

    public function test_la_cuenta_atacada_se_protege_aunque_prueben_desde_varias_cuentas(): void
    {
        [, $otroAtacante] = $this->otraEmpresaConCuenta(clave: 'atacante789');
        for ($i = 0; $i < EmpresasVinculadasService::MAX_INTENTOS; $i++) {
            $this->vincular(clave: "mala{$i}")->assertSessionHasErrors('email');
        }

        // desde otra cuenta, contra el mismo correo: sigue bloqueado aunque la clave sea la buena
        $this->vincular(como: $otroAtacante)->assertSessionHasErrors('email');
        $this->assertStringContainsString('Demasiados intentos', session('errors')->first('email'));
    }

    public function test_cambiar_la_propia_clave_no_rompe_el_vinculo(): void
    {
        $this->vincular();
        $datos = ['nombre_completo' => $this->admin->nombre_completo, 'email' => $this->admin->email, 'rol_id' => $this->admin->rol_id, 'sucursal_ids' => [], 'activo' => true];

        $this->actingAs($this->admin)->put("/usuarios/{$this->admin->id}", [...$datos, 'password' => 'MiClaveNueva2026', 'password_confirmation' => 'MiClaveNueva2026'])->assertSessionHasNoErrors();

        $this->assertNotNull($this->grupo($this->admin));
    }

    public function test_el_soporte_dentro_de_la_cuenta_no_ve_ni_usa_las_empresas_del_cliente(): void
    {
        $this->vincular();
        $soporte = [ImpersonacionService::SESION => ['superadmin_id' => $this->admin->id, 'superadmin' => 'Soporte', 'usuario_id' => $this->admin->id, 'usuario' => 'x', 'empresa_id' => $this->empresa->id, 'empresa' => 'x', 'expira' => now()->addHour()->toIso8601String()]];

        $this->actingAs($this->admin)->withSession($soporte)->get('/mis-empresas')->assertInertia(fn ($p) => $p->where('soloLectura', true)->where('vinculadas', [])->where('auth.user.empresas_vinculadas', []));
        $this->actingAs($this->admin)->withSession($soporte)->post("/mis-empresas/{$this->otraCuenta->id}/entrar")->assertSessionHas('error');
        $this->assertSame($this->admin->id, auth()->id());
        $this->actingAs($this->admin)->withSession($soporte)->post('/mis-empresas', ['email' => $this->otraCuenta->email, 'password' => 'otraclave456'])->assertForbidden();
        $this->actingAs($this->admin)->withSession($soporte)->delete("/mis-empresas/{$this->otraCuenta->id}")->assertForbidden();
    }

    public function test_con_la_suscripcion_vencida_todavia_se_puede_pasar_a_la_otra_empresa(): void
    {
        $this->vincular();
        DB::table('suscripciones')->where('empresa_id', $this->empresa->id)->update(['fecha_inicio' => now()->subDays(80)->toDateString(), 'fecha_fin' => now()->subDays(40)->toDateString()]);

        $this->actingAs($this->admin)->get('/productos')->assertRedirect(route('suscripcion.index'));
        $this->actingAs($this->admin)->get('/mis-empresas')->assertOk();
        $this->actingAs($this->admin)->post("/mis-empresas/{$this->otraCuenta->id}/entrar");
        $this->assertSame($this->otraCuenta->id, auth()->id());
    }

    public function test_sin_sesion_no_hay_nada(): void
    {
        $this->get('/mis-empresas')->assertRedirect('/login');
        $this->post("/mis-empresas/{$this->otraCuenta->id}/entrar")->assertRedirect('/login');
    }
}
