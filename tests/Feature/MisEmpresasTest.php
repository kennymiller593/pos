<?php

namespace Tests\Feature;

use App\Mail\InvitacionEmpresa;
use App\Models\Auditoria;
use App\Models\Empresa;
use App\Models\Rol;
use App\Models\Rubro;
use App\Models\Sucursal;
use App\Models\Usuario;
use App\Services\EmpresasVinculadasService;
use App\Services\ImpersonacionService;
use App\Services\SuscripcionService;
use App\Support\DocumentoIdentidad;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Concerns\CreaEscenarioPos;
use Tests\TestCase;

/** Acceso a otra empresa por invitación y selector "Empresa activa" para pasar de una a otra sin cerrar sesión. */
class MisEmpresasTest extends TestCase
{
    use CreaEscenarioPos;

    private Empresa $otraEmpresa;

    /** Administrador de la otra empresa: el que invita. */
    private Usuario $otraCuenta;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->crearEscenarioBase();
        [$this->otraEmpresa, $this->otraCuenta] = $this->otraEmpresaConCuenta();
        RateLimiter::clear("invitar-empresa:{$this->otraCuenta->id}");
        RateLimiter::clear("invitar-empresa:{$this->admin->id}");
    }

    /** @return array{Empresa, Usuario} */
    private function otraEmpresaConCuenta(string $clave = 'otraclave456'): array
    {
        $sufijo = (string) random_int(10000000, 99999999);
        $empresa = Empresa::create(['ruc' => "20{$sufijo}8", 'razon_social' => "Otra Empresa {$sufijo}", 'regimen_tributario' => 'MYPE', 'rubro_codigo' => Rubro::query()->value('codigo'), 'activo' => true]);
        $sucursal = Sucursal::create(['empresa_id' => $empresa->id, 'codigo_sunat' => '0000', 'nombre' => 'Central', 'activo' => true]);
        app(SuscripcionService::class)->iniciarPrueba($empresa);
        $cuenta = Usuario::create([
            'empresa_id' => $empresa->id, 'sucursal_id' => $sucursal->id, 'rol_id' => $this->rol('admin'),
            'email' => "otra{$sufijo}@test.local", 'password_hash' => $clave, 'nombre_completo' => 'Dueño Otra', 'activo' => true, 'email_verificado_en' => now(),
        ]);

        return [$empresa, $cuenta];
    }

    private function rol(string $codigo): int
    {
        return (int) Rol::where('codigo', $codigo)->value('id');
    }

    /** El administrador de la otra empresa invita a alguien de esta por su correo. */
    private function invitar(?Usuario $a = null, string $rol = 'admin', ?Usuario $desde = null)
    {
        return $this->actingAs($desde ?? $this->otraCuenta)->post('/usuarios-invitaciones', ['email' => ($a ?? $this->admin)->email, 'rol_id' => $this->rol($rol)]);
    }

    private function invitacion(?Usuario $de = null): ?string
    {
        return DB::table('invitaciones_empresa')->where('email', ($de ?? $this->admin)->email)->value('id');
    }

    /** Invita y acepta: devuelve el usuario invitado que queda en la otra empresa. */
    private function darAcceso(?Usuario $a = null, string $rol = 'admin'): Usuario
    {
        $a ??= $this->admin;
        $this->invitar($a, $rol)->assertSessionHasNoErrors();
        $this->actingAs($a)->post('/mis-empresas/invitaciones/'.$this->invitacion($a).'/aceptar')->assertSessionHas('success');

        return Usuario::where('empresa_id', $this->otraEmpresa->id)->where('email', $a->email)->firstOrFail();
    }

    private function grupo(Usuario $u): ?string
    {
        return DB::table('usuario_vinculos')->where('usuario_id', $u->id)->value('grupo_id');
    }

    public function test_sin_invitaciones_ni_accesos_el_menu_no_trae_selector(): void
    {
        $this->actingAs($this->admin)->get('/mis-empresas')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Cuenta/MisEmpresas')->where('vinculadas', [])->where('invitaciones', [])->where('auth.user.empresas_vinculadas', [])->where('auth.user.invitaciones_empresa', 0)->where('soloLectura', false));
    }

    public function test_el_administrador_invita_por_correo_y_al_invitado_le_aparece_en_su_panel(): void
    {
        $this->invitar()->assertSessionHasNoErrors()->assertSessionHas('success');

        // todavía no tiene acceso: falta que acepte
        $this->assertFalse(Usuario::where('empresa_id', $this->otraEmpresa->id)->where('email', $this->admin->email)->exists());
        $this->actingAs($this->otraCuenta)->get('/usuarios')->assertInertia(fn ($p) => $p->where('invitaciones.0.email', $this->admin->email)->where('invitaciones.0.rol', 'Administrador'));
        $this->actingAs($this->admin)->get('/mis-empresas')->assertInertia(fn ($p) => $p->where('invitaciones.0.empresa', $this->otraEmpresa->razon_social)->where('auth.user.invitaciones_empresa', 1)->where('auth.user.empresas_vinculadas', []));
        // a otro usuario de esta empresa no le aparece nada
        $cajero = $this->crearUsuario('cajero', 'cajero'.uniqid().'@test.local');
        $this->actingAs($cajero)->get('/mis-empresas')->assertInertia(fn ($p) => $p->where('invitaciones', []));
    }

    public function test_al_aceptar_queda_con_acceso_a_la_otra_empresa_con_el_rol_que_le_dieron(): void
    {
        $invitado = $this->darAcceso(rol: 'cajero');

        $this->assertTrue($invitado->es_invitado);
        $this->assertTrue($invitado->activo);
        $this->assertSame($this->rol('cajero'), (int) $invitado->rol_id);
        $this->assertSame($this->admin->nombre_completo, $invitado->nombre_completo);
        $this->assertSame($this->grupo($this->admin), $this->grupo($invitado));
        $this->assertNull($this->invitacion());
        $this->actingAs($this->admin)->get('/dashboard')
            ->assertInertia(fn ($p) => $p->where('auth.user.empresas_vinculadas.0.usuario_id', $invitado->id)->where('auth.user.empresas_vinculadas.0.empresa', $this->otraEmpresa->razon_social)->where('auth.user.invitaciones_empresa', 0));
        // en la lista de Usuarios de la empresa que invitó sale como invitado y de dónde viene
        $this->actingAs($this->otraCuenta)->get('/usuarios')->assertInertia(fn ($p) => $p->where("origenes.{$invitado->id}", $this->empresa->nombre_comercial ?: $this->empresa->razon_social)->where('invitaciones', []));
        $this->assertTrue(Auditoria::where('empresa_id', $this->otraEmpresa->id)->where('accion', 'usuario.invitacion_aceptada')->exists());

        // allá es cajero: no entra a Usuarios
        $this->actingAs($this->admin)->post("/mis-empresas/{$invitado->id}/entrar");
        $this->assertSame($invitado->id, auth()->id());
        $this->get('/usuarios')->assertForbidden();
    }

    public function test_nadie_mas_puede_aceptar_una_invitacion_ajena(): void
    {
        $this->invitar();
        $id = $this->invitacion();
        $cajero = $this->crearUsuario('cajero', 'cajero'.uniqid().'@test.local');
        [, $tercero] = $this->otraEmpresaConCuenta();

        foreach ([$cajero, $tercero] as $ajeno) {
            $this->actingAs($ajeno)->post("/mis-empresas/invitaciones/{$id}/aceptar")->assertSessionHas('error');
            $this->actingAs($ajeno)->delete("/mis-empresas/invitaciones/{$id}");
        }

        $this->assertNotNull($this->invitacion());
        $this->assertFalse(Usuario::where('empresa_id', $this->otraEmpresa->id)->where('es_invitado', true)->exists());
    }

    public function test_el_invitado_puede_rechazar_y_el_administrador_cancelar(): void
    {
        $this->invitar();
        $this->actingAs($this->admin)->delete('/mis-empresas/invitaciones/'.$this->invitacion())->assertSessionHas('success');
        $this->assertNull($this->invitacion());

        $this->invitar();
        // el administrador de otra empresa no cancela invitaciones ajenas
        $this->actingAs($this->admin)->delete('/usuarios-invitaciones/'.$this->invitacion());
        $this->assertNotNull($this->invitacion());
        $this->actingAs($this->otraCuenta)->delete('/usuarios-invitaciones/'.$this->invitacion())->assertSessionHas('success');
        $this->assertNull($this->invitacion());
    }

    public function test_solo_invita_quien_gestiona_usuarios_y_no_a_quien_ya_es_de_la_empresa(): void
    {
        $cajeroAlla = Usuario::create(['empresa_id' => $this->otraEmpresa->id, 'rol_id' => $this->rol('cajero'), 'email' => 'cajalla'.uniqid().'@test.local', 'password_hash' => 'clave12345', 'nombre_completo' => 'Cajero Allá', 'activo' => true, 'email_verificado_en' => now()]);
        $this->invitar(desde: $cajeroAlla)->assertForbidden();

        $this->invitar($cajeroAlla)->assertSessionHasErrors('email');
        $this->invitar($this->otraCuenta)->assertSessionHasErrors('email');
        $this->assertSame(0, DB::table('invitaciones_empresa')->where('empresa_id', $this->otraEmpresa->id)->count());

        // volver a invitar al mismo correo no duplica: cambia el rol
        $this->invitar(rol: 'cajero');
        $this->invitar(rol: 'admin');
        $this->assertSame(1, DB::table('invitaciones_empresa')->where('empresa_id', $this->otraEmpresa->id)->count());
        $this->assertSame($this->rol('admin'), (int) DB::table('invitaciones_empresa')->where('id', $this->invitacion())->value('rol_id'));
    }

    public function test_la_plataforma_acepta_en_nombre_del_invitado(): void
    {
        $this->invitar();
        $super = $this->crearUsuario('admin', 'plataforma'.uniqid().'@test.local');
        $super->forceFill(['es_superadmin' => true])->save();

        // un administrador cualquiera no entra a esa pantalla
        $this->actingAs($this->admin)->get('/admin/invitaciones')->assertForbidden();
        $this->actingAs($this->admin)->post('/admin/invitaciones/'.$this->invitacion().'/aceptar')->assertForbidden();

        $this->actingAs($super)->get('/admin/invitaciones')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Admin/Invitaciones/Index')->where('invitaciones.0.email', $this->admin->email)->where('invitaciones.0.cuenta.nombre', $this->admin->nombre_completo));
        $this->actingAs($super)->post('/admin/invitaciones/'.$this->invitacion().'/aceptar')->assertSessionHas('success');

        $invitado = Usuario::where('empresa_id', $this->otraEmpresa->id)->where('email', $this->admin->email)->firstOrFail();
        $this->assertSame($this->grupo($this->admin), $this->grupo($invitado));
        $this->actingAs($this->admin)->get('/dashboard')->assertInertia(fn ($p) => $p->where('auth.user.empresas_vinculadas.0.usuario_id', $invitado->id));
    }

    public function test_la_plataforma_no_puede_aceptar_si_nadie_usa_ese_correo_y_puede_descartarla(): void
    {
        $correo = 'nadie'.uniqid().'@test.local';
        $this->actingAs($this->otraCuenta)->post('/usuarios-invitaciones', ['email' => $correo, 'rol_id' => $this->rol('admin')])->assertSessionHasNoErrors();
        $id = DB::table('invitaciones_empresa')->where('email', $correo)->value('id');
        $super = $this->crearUsuario('admin', 'plataforma'.uniqid().'@test.local');
        $super->forceFill(['es_superadmin' => true])->save();

        $this->actingAs($super)->get('/admin/invitaciones')->assertInertia(fn ($p) => $p->where('invitaciones.0.cuenta', null));
        $this->actingAs($super)->post("/admin/invitaciones/{$id}/aceptar")->assertSessionHas('error');
        $this->assertFalse(Usuario::where('email', $correo)->exists());

        $this->actingAs($super)->delete("/admin/invitaciones/{$id}")->assertSessionHas('success');
        $this->assertNull(DB::table('invitaciones_empresa')->where('id', $id)->value('id'));
    }

    public function test_el_usuario_invitado_no_entra_por_la_pantalla_de_ingreso_y_el_dueno_sigue_entrando_a_la_suya(): void
    {
        $invitado = $this->darAcceso();
        auth()->logout();

        // con el mismo correo hay dos usuarios: el ingreso siempre lleva a la cuenta principal
        $this->post('/login', ['email' => $this->admin->email, 'password' => 'secreto123'])->assertRedirect('/dashboard');
        $this->assertSame($this->admin->id, auth()->id());
        $this->assertNotSame($invitado->id, auth()->id());
    }

    public function test_al_invitado_no_se_le_cambia_correo_ni_clave_pero_si_rol_y_se_le_desactiva(): void
    {
        $invitado = $this->darAcceso();
        $datos = ['nombre_completo' => $invitado->nombre_completo, 'email' => $invitado->email, 'rol_id' => $invitado->rol_id, 'sucursal_ids' => [], 'activo' => true];

        $this->actingAs($this->otraCuenta)->put("/usuarios/{$invitado->id}", [...$datos, 'password' => 'NuevaClave2026', 'password_confirmation' => 'NuevaClave2026'])->assertSessionHas('error');
        $this->actingAs($this->otraCuenta)->put("/usuarios/{$invitado->id}", [...$datos, 'email' => 'otro'.uniqid().'@test.local'])->assertSessionHas('error');
        $this->assertSame($this->admin->email, $invitado->fresh()->email);

        $this->actingAs($this->otraCuenta)->put("/usuarios/{$invitado->id}", [...$datos, 'rol_id' => $this->rol('cajero')])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame($this->rol('cajero'), (int) $invitado->fresh()->rol_id);

        // desactivado por la empresa que lo invitó: ya no puede pasar
        $this->actingAs($this->otraCuenta)->put("/usuarios/{$invitado->id}", [...$datos, 'activo' => false])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->get('/dashboard')->assertInertia(fn ($p) => $p->where('auth.user.empresas_vinculadas', []));
        $this->actingAs($this->admin)->post("/mis-empresas/{$invitado->id}/entrar")->assertSessionHas('error');
        $this->assertSame($this->admin->id, auth()->id());

        // y el dueño de la cuenta principal se sigue pudiendo editar en su empresa aunque su correo esté repetido allá
        $mios = ['nombre_completo' => 'Nombre Nuevo', 'email' => $this->admin->email, 'rol_id' => $this->admin->rol_id, 'sucursal_ids' => [], 'activo' => true];
        $this->actingAs($this->admin)->put("/usuarios/{$this->admin->id}", $mios)->assertSessionHasNoErrors();
    }

    public function test_el_invitado_puede_salir_y_volver_con_una_invitacion_nueva(): void
    {
        $invitado = $this->darAcceso();

        // su cuenta principal no se quita
        $this->actingAs($invitado)->delete("/mis-empresas/{$this->admin->id}")->assertSessionHas('error');
        $this->assertNotNull($this->grupo($this->admin));

        $this->actingAs($this->admin)->delete("/mis-empresas/{$invitado->id}")->assertSessionHas('success');
        $this->assertNull($this->grupo($this->admin));
        $this->assertFalse($invitado->fresh()->activo);
        $this->actingAs($this->admin)->post("/mis-empresas/{$invitado->id}/entrar")->assertSessionHas('error');

        // lo vuelven a invitar: recupera el mismo usuario (con su historial)
        $otraVez = $this->darAcceso(rol: 'cajero');
        $this->assertSame($invitado->id, $otraVez->id);
        $this->assertTrue($otraVez->activo);
        $this->assertSame($this->grupo($this->admin), $this->grupo($otraVez));
    }

    public function test_una_persona_puede_tener_acceso_a_varias_empresas_y_pasar_entre_todas(): void
    {
        $primero = $this->darAcceso();
        [$tercera, $adminTercera] = $this->otraEmpresaConCuenta();
        $this->actingAs($adminTercera)->post('/usuarios-invitaciones', ['email' => $this->admin->email, 'rol_id' => $this->rol('admin')])->assertSessionHasNoErrors();
        // la acepta estando dentro de la otra empresa: vale igual
        $this->actingAs($primero)->post('/mis-empresas/invitaciones/'.$this->invitacion().'/aceptar')->assertSessionHas('success');

        $segundo = Usuario::where('empresa_id', $tercera->id)->where('email', $this->admin->email)->firstOrFail();
        $this->assertSame($this->grupo($this->admin), $this->grupo($segundo));
        $this->actingAs($this->admin)->get('/dashboard')->assertInertia(fn ($p) => $p->has('auth.user.empresas_vinculadas', 2));
        $this->actingAs($primero)->post("/mis-empresas/{$segundo->id}/entrar");
        $this->assertSame($segundo->id, auth()->id());
    }

    public function test_si_el_administrador_le_cambia_la_clave_o_el_correo_a_un_usuario_pierde_sus_accesos(): void
    {
        $cajero = $this->crearUsuario('cajero', 'cajero'.uniqid().'@test.local');
        $invitado = $this->darAcceso($cajero);
        $datos = ['nombre_completo' => $cajero->nombre_completo, 'email' => $cajero->email, 'rol_id' => $cajero->rol_id, 'sucursal_ids' => [], 'activo' => true];

        // cambiarle el nombre no toca nada
        $this->actingAs($this->admin)->put("/usuarios/{$cajero->id}", [...$datos, 'nombre_completo' => 'Otro Nombre'])->assertSessionHasNoErrors();
        $this->assertNotNull($this->grupo($cajero));

        // quien le pone la contraseña podría entrar como él: no llega a la otra empresa
        $this->actingAs($this->admin)->put("/usuarios/{$cajero->id}", [...$datos, 'password' => 'NuevaClave2026', 'password_confirmation' => 'NuevaClave2026'])->assertSessionHasNoErrors();
        $this->assertNull($this->grupo($cajero));
        $this->actingAs($cajero->fresh())->post("/mis-empresas/{$invitado->id}/entrar")->assertSessionHas('error');
        $this->assertSame($cajero->id, auth()->id());
    }

    public function test_cambiar_la_propia_clave_no_quita_los_accesos(): void
    {
        $this->darAcceso();
        $datos = ['nombre_completo' => $this->admin->nombre_completo, 'email' => $this->admin->email, 'rol_id' => $this->admin->rol_id, 'sucursal_ids' => [], 'activo' => true];

        $this->actingAs($this->admin)->put("/usuarios/{$this->admin->id}", [...$datos, 'password' => 'MiClaveNueva2026', 'password_confirmation' => 'MiClaveNueva2026'])->assertSessionHasNoErrors();

        $this->assertNotNull($this->grupo($this->admin));
    }

    public function test_cambia_de_empresa_sin_contrasena_y_carga_todo_lo_de_la_otra(): void
    {
        $invitado = $this->darAcceso();
        session(['sucursal_activa_id' => $this->sucursal->id]);

        $this->actingAs($this->admin)->withHeader('X-Inertia', 'true')->post("/mis-empresas/{$invitado->id}/entrar")
            ->assertStatus(409)->assertHeader('X-Inertia-Location', route('inicio'));

        $this->assertSame($invitado->id, auth()->id());
        $this->assertNull(session('sucursal_activa_id'));
        $this->flushHeaders()->get('/dashboard')->assertOk()->assertInertia(fn ($p) => $p->where('auth.user.empresa.id', $this->otraEmpresa->id)->where('auth.user.empresas_vinculadas.0.usuario_id', $this->admin->id));
        $this->assertTrue(Auditoria::where('empresa_id', $this->empresa->id)->where('accion', 'cuenta.cambio_empresa')->exists());
        $this->assertTrue(Auditoria::where('empresa_id', $this->otraEmpresa->id)->where('accion', 'cuenta.ingreso_desde_empresa')->exists());
    }

    public function test_no_se_entra_a_una_cuenta_a_la_que_no_se_tiene_acceso(): void
    {
        // con invitación pendiente todavía no
        $this->invitar();
        $this->actingAs($this->admin)->post("/mis-empresas/{$this->otraCuenta->id}/entrar")->assertSessionHas('error');
        $this->assertSame($this->admin->id, auth()->id());

        // ni a otro usuario de la misma empresa
        $cajero = $this->crearUsuario('cajero', 'cajero'.uniqid().'@test.local');
        $this->actingAs($this->admin)->post("/mis-empresas/{$cajero->id}/entrar")->assertSessionHas('error');
        $this->assertSame($this->admin->id, auth()->id());
    }

    public function test_empresa_desactivada_no_se_puede_abrir_ni_aceptar_su_invitacion(): void
    {
        $invitado = $this->darAcceso();
        [$tercera, $adminTercera] = $this->otraEmpresaConCuenta();
        $this->actingAs($adminTercera)->post('/usuarios-invitaciones', ['email' => $this->admin->email, 'rol_id' => $this->rol('admin')]);
        $id = $this->invitacion();

        $this->otraEmpresa->update(['activo' => false]);
        $tercera->update(['activo' => false]);

        $this->actingAs($this->admin)->get('/mis-empresas')->assertInertia(fn ($p) => $p->where('vinculadas.0.disponible', false)->where('invitaciones', [])->where('auth.user.empresas_vinculadas', []));
        $this->actingAs($this->admin)->post("/mis-empresas/{$invitado->id}/entrar")->assertSessionHas('error');
        $this->actingAs($this->admin)->post("/mis-empresas/invitaciones/{$id}/aceptar")->assertSessionHas('error');
        $this->assertSame($this->admin->id, auth()->id());
    }

    public function test_el_soporte_dentro_de_la_cuenta_no_ve_ni_usa_las_empresas_del_cliente(): void
    {
        $invitado = $this->darAcceso();
        [, $adminTercera] = $this->otraEmpresaConCuenta();
        $this->actingAs($adminTercera)->post('/usuarios-invitaciones', ['email' => $this->admin->email, 'rol_id' => $this->rol('admin')]);
        $id = $this->invitacion();
        $soporte = [ImpersonacionService::SESION => ['superadmin_id' => $this->admin->id, 'superadmin' => 'Soporte', 'usuario_id' => $this->admin->id, 'usuario' => 'x', 'empresa_id' => $this->empresa->id, 'empresa' => 'x', 'expira' => now()->addHour()->toIso8601String()]];

        $this->actingAs($this->admin)->withSession($soporte)->get('/mis-empresas')->assertInertia(fn ($p) => $p->where('soloLectura', true)->where('vinculadas', [])->where('invitaciones', [])->where('auth.user.empresas_vinculadas', [])->where('auth.user.invitaciones_empresa', 0));
        $this->actingAs($this->admin)->withSession($soporte)->post("/mis-empresas/{$invitado->id}/entrar")->assertSessionHas('error');
        $this->assertSame($this->admin->id, auth()->id());
        $this->actingAs($this->admin)->withSession($soporte)->post("/mis-empresas/invitaciones/{$id}/aceptar")->assertForbidden();
        $this->actingAs($this->admin)->withSession($soporte)->delete("/mis-empresas/{$invitado->id}")->assertForbidden();
        $this->actingAs($this->admin)->withSession($soporte)->post('/usuarios-invitaciones', ['email' => 'x'.uniqid().'@test.local', 'rol_id' => $this->rol('admin')])->assertForbidden();
    }

    public function test_con_la_suscripcion_vencida_todavia_se_puede_pasar_a_la_otra_empresa(): void
    {
        $invitado = $this->darAcceso();
        DB::table('suscripciones')->where('empresa_id', $this->empresa->id)->update(['fecha_inicio' => now()->subDays(80)->toDateString(), 'fecha_fin' => now()->subDays(40)->toDateString()]);

        $this->actingAs($this->admin)->get('/productos')->assertRedirect(route('suscripcion.index'));
        $this->actingAs($this->admin)->get('/mis-empresas')->assertOk();
        $this->actingAs($this->admin)->post("/mis-empresas/{$invitado->id}/entrar");
        $this->assertSame($invitado->id, auth()->id());
    }

    public function test_recuperar_la_clave_no_toca_al_usuario_invitado(): void
    {
        $invitado = $this->darAcceso();
        $hash = $invitado->password_hash;
        $token = 'token-de-prueba-'.uniqid();
        DB::table('recuperaciones_password')->updateOrInsert(['email' => $this->admin->email], ['token' => Hash::make($token), 'creado_en' => now()]);
        auth()->logout();

        $this->post('/restablecer-password', ['token' => $token, 'email' => $this->admin->email, 'password' => 'Recuperada2026', 'password_confirmation' => 'Recuperada2026'])->assertRedirect('/login');

        $this->assertSame($hash, $invitado->fresh()->password_hash);
        $this->assertNotNull($this->grupo($this->admin));
        $this->post('/login', ['email' => $this->admin->email, 'password' => 'Recuperada2026'])->assertRedirect('/dashboard');
        $this->assertSame($this->admin->id, auth()->id());
    }

    public function test_a_quien_ya_tiene_cuenta_le_llega_un_correo_que_lo_lleva_a_su_panel(): void
    {
        Mail::fake();
        $this->invitar()->assertSessionHas('success');

        Mail::assertSent(InvitacionEmpresa::class, fn (InvitacionEmpresa $m) => $m->hasTo($this->admin->email) && $m->tieneCuenta && $m->url === route('mis-empresas.index') && $m->empresa === $this->otraEmpresa->razon_social);
    }

    public function test_quien_no_tiene_cuenta_la_crea_desde_el_enlace_del_correo_y_queda_en_la_empresa_que_lo_invito(): void
    {
        Mail::fake();
        $correo = 'nuevo'.uniqid().'@test.local';
        $this->actingAs($this->otraCuenta)->post('/usuarios-invitaciones', ['email' => $correo, 'rol_id' => $this->rol('cajero')])->assertSessionHas('success');

        $url = null;
        Mail::assertSent(InvitacionEmpresa::class, function (InvitacionEmpresa $m) use ($correo, &$url) {
            $url = $m->url;

            return $m->hasTo($correo) && ! $m->tieneCuenta;
        });
        $this->assertStringContainsString('/invitacion/', $url);
        // en la base solo queda la huella del enlace
        $token = basename($url);
        $this->assertSame(hash('sha256', $token), DB::table('invitaciones_empresa')->where('email', $correo)->value('token_hash'));
        auth()->logout();

        $this->get($url)->assertOk()->assertInertia(fn ($p) => $p->component('Auth/Invitacion')->where('invitacion.email', $correo)->where('invitacion.empresa', $this->otraEmpresa->razon_social)->where('invitacion.rol', 'Cajero'));
        $this->post($url, ['nombre_completo' => 'Persona Nueva', 'password' => 'corta', 'password_confirmation' => 'corta'])->assertSessionHasErrors('password');
        $this->post($url, ['nombre_completo' => 'Persona Nueva', 'password' => 'MiClave2026x', 'password_confirmation' => 'MiClave2026x'])->assertRedirect('/dashboard');

        $nuevo = Usuario::where('email', $correo)->firstOrFail();
        $this->assertSame($nuevo->id, auth()->id());
        $this->assertSame($this->otraEmpresa->id, $nuevo->empresa_id);
        $this->assertSame($this->rol('cajero'), (int) $nuevo->rol_id);
        $this->assertFalse($nuevo->es_invitado);
        $this->assertNotNull($nuevo->email_verificado_en);
        $this->assertNull(DB::table('invitaciones_empresa')->where('email', $correo)->value('id'));

        // es una cuenta normal: entra por la pantalla de ingreso, y el enlace ya no sirve
        auth()->logout();
        $this->post('/login', ['email' => $correo, 'password' => 'MiClave2026x'])->assertRedirect('/dashboard');
        auth()->logout();
        $this->get($url)->assertRedirect('/login');
        $this->post($url, ['nombre_completo' => 'Otra Vez', 'password' => 'MiClave2026x', 'password_confirmation' => 'MiClave2026x'])->assertSessionHas('error');
        $this->assertSame(1, Usuario::where('email', $correo)->count());
    }

    public function test_el_enlace_vencido_cancelado_o_inventado_no_crea_nada(): void
    {
        Mail::fake();
        $correo = 'nuevo'.uniqid().'@test.local';
        $this->actingAs($this->otraCuenta)->post('/usuarios-invitaciones', ['email' => $correo, 'rol_id' => $this->rol('admin')]);
        $url = null;
        Mail::assertSent(InvitacionEmpresa::class, function (InvitacionEmpresa $m) use (&$url) {
            $url = $m->url;

            return true;
        });
        auth()->logout();
        $datos = ['nombre_completo' => 'Persona Nueva', 'password' => 'MiClave2026x', 'password_confirmation' => 'MiClave2026x'];

        $this->get('/invitacion/'.str_repeat('a', 64))->assertRedirect('/login');
        $this->post('/invitacion/'.str_repeat('a', 64), $datos)->assertSessionHas('error');

        DB::table('invitaciones_empresa')->where('email', $correo)->update(['creado_en' => now()->subDays(EmpresasVinculadasService::DIAS_ENLACE + 1)]);
        $this->get($url)->assertRedirect('/login');
        $this->post($url, $datos)->assertSessionHas('error');

        DB::table('invitaciones_empresa')->where('email', $correo)->update(['creado_en' => now()]);
        $this->actingAs($this->otraCuenta)->delete('/usuarios-invitaciones/'.DB::table('invitaciones_empresa')->where('email', $correo)->value('id'));
        auth()->logout();
        $this->post($url, $datos)->assertSessionHas('error');

        $this->assertFalse(Usuario::where('email', $correo)->exists());
    }

    public function test_si_se_registro_despues_de_la_invitacion_el_enlace_lo_manda_a_su_panel(): void
    {
        Mail::fake();
        $correo = 'luego'.uniqid().'@test.local';
        $this->actingAs($this->otraCuenta)->post('/usuarios-invitaciones', ['email' => $correo, 'rol_id' => $this->rol('admin')]);
        $url = null;
        Mail::assertSent(InvitacionEmpresa::class, function (InvitacionEmpresa $m) use (&$url) {
            $url = $m->url;

            return true;
        });
        $cuenta = $this->crearUsuario('cajero', $correo);

        $this->actingAs($cuenta)->get($url)->assertRedirect(route('mis-empresas.index'));
        $this->actingAs($cuenta)->post($url, ['nombre_completo' => 'X', 'password' => 'MiClave2026x', 'password_confirmation' => 'MiClave2026x'])->assertSessionHas('error');
        $this->assertSame(1, Usuario::where('email', $correo)->count());
        // y la acepta como cualquier invitación
        $this->actingAs($cuenta)->get('/mis-empresas')->assertInertia(fn ($p) => $p->has('invitaciones', 1));
    }

    public function test_si_el_correo_no_sale_la_invitacion_queda_y_se_avisa(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp caído'));

        $this->invitar()->assertSessionHas('error');
        $this->assertNotNull($this->invitacion());
    }

    public function test_sin_sesion_no_hay_nada(): void
    {
        $this->get('/mis-empresas')->assertRedirect('/login');
        $this->post("/mis-empresas/{$this->otraCuenta->id}/entrar")->assertRedirect('/login');
        $this->post('/usuarios-invitaciones', ['email' => 'x@test.local', 'rol_id' => 1])->assertRedirect('/login');
    }

    // ---- crear otra empresa desde "Mis empresas" ----

    /** Un RUC nuevo y con dígito verificador correcto. */
    private function rucNuevo(): string
    {
        do {
            $base = '20'.random_int(10000000, 99999999);
            $ruc = collect(range(0, 9))->map(fn ($d) => $base.$d)->first(fn ($r) => DocumentoIdentidad::rucValido($r));
        } while (! $ruc || Empresa::where('ruc', $ruc)->exists());

        return $ruc;
    }

    private function datosEmpresa(array $extra = []): array
    {
        return ['ruc' => $this->rucNuevo(), 'razon_social' => 'MI SEGUNDA EMPRESA S.A.C.', 'nombre_comercial' => 'Segunda', 'rubro_codigo' => Rubro::query()->value('codigo'), 'regimen_tributario' => 'RUS', 'direccion' => 'Jr. Lima 100', ...$extra];
    }

    public function test_el_dueno_crea_otra_empresa_y_queda_dentro_de_ella(): void
    {
        $datos = $this->datosEmpresa();

        $this->actingAs($this->admin)->post('/mis-empresas', $datos)->assertRedirect(route('inicio'));

        $empresa = Empresa::where('ruc', $datos['ruc'])->firstOrFail();
        $nuevo = Usuario::where('empresa_id', $empresa->id)->sole();

        // nace completa: prueba gratuita, sucursal y caja; el usuario es administrador, con el mismo correo y unido a la cuenta
        $this->assertSame($this->admin->email, $nuevo->email);
        $this->assertTrue($nuevo->esAdmin());
        $this->assertTrue((bool) $nuevo->es_invitado);
        $this->assertNotNull($nuevo->email_verificado_en);
        $this->assertDatabaseHas('sucursales', ['empresa_id' => $empresa->id, 'nombre' => 'Principal']);
        $this->assertDatabaseHas('cajas', ['empresa_id' => $empresa->id, 'nombre' => 'Caja 1']);
        $this->assertDatabaseHas('suscripciones', ['empresa_id' => $empresa->id]);
        $this->assertSame(
            DB::table('usuario_vinculos')->where('usuario_id', $this->admin->id)->value('grupo_id'),
            DB::table('usuario_vinculos')->where('usuario_id', $nuevo->id)->value('grupo_id'),
        );

        // la sesión pasó a la empresa nueva
        $this->assertAuthenticatedAs($nuevo);

        // desde la cuenta de siempre se ve en la lista, se puede entrar y no se puede salir (es su único administrador)
        $this->actingAs($this->admin)->get('/mis-empresas')->assertInertia(fn ($p) => $p
            ->where('puedeCrear', true)
            ->where('vinculadas', fn ($v) => collect($v)->contains(fn ($e) => $e['usuario_id'] === $nuevo->id && $e['disponible'] && ! $e['invitado'])));
        $this->actingAs($this->admin)->from('/mis-empresas')->delete("/mis-empresas/{$nuevo->id}")->assertSessionHas('error');
        $this->assertTrue((bool) $nuevo->fresh()->activo);

        // la cuenta de siempre sigue entrando con su correo y contraseña a su empresa original
        $this->assertSame(1, Usuario::where('email', $this->admin->email)->where('es_invitado', false)->count());
    }

    public function test_crear_otra_empresa_valida_el_ruc_y_solo_la_crea_el_administrador(): void
    {
        $antes = Empresa::count();

        // RUC ya registrado
        $this->actingAs($this->admin)->from('/mis-empresas')->post('/mis-empresas', $this->datosEmpresa(['ruc' => $this->otraEmpresa->ruc]))->assertSessionHasErrors('ruc');
        // dígito verificador incorrecto
        $this->actingAs($this->admin)->from('/mis-empresas')->post('/mis-empresas', $this->datosEmpresa(['ruc' => '20123456789']))->assertSessionHasErrors('ruc');
        // faltan el rubro y el régimen
        $this->actingAs($this->admin)->from('/mis-empresas')->post('/mis-empresas', $this->datosEmpresa(['rubro_codigo' => '', 'regimen_tributario' => '']))->assertSessionHasErrors(['rubro_codigo', 'regimen_tributario']);

        // un cajero no crea empresas
        $cajero = Usuario::create(['empresa_id' => $this->admin->empresa_id, 'sucursal_id' => $this->admin->sucursal_id, 'rol_id' => $this->rol('cajero'), 'email' => 'cajero'.random_int(1000, 999999).'@test.local', 'password_hash' => 'clave12345', 'nombre_completo' => 'Cajero', 'activo' => true, 'email_verificado_en' => now()]);
        $this->actingAs($cajero)->post('/mis-empresas', $this->datosEmpresa())->assertForbidden();
        $this->actingAs($cajero)->get('/mis-empresas')->assertInertia(fn ($p) => $p->where('puedeCrear', false));

        $this->assertSame($antes, Empresa::count());
    }
}
