<?php

namespace Tests\Feature;

use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\Plan;
use App\Models\PlataformaAjuste;
use App\Models\Rubro;
use App\Models\SerieCorrelativo;
use App\Models\Suscripcion;
use App\Models\Usuario;
use App\Services\Sunat\EnviadorSunat;
use App\Services\SuscripcionService;
use App\Support\DocumentoIdentidad;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\Concerns\CreaEscenarioPos;
use Tests\Fakes\EnviadorSunatFalso;
use Tests\TestCase;

class SuscripcionTest extends TestCase
{
    use CreaEscenarioPos;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenarioBase();
    }

    /** Mueve la prueba al pasado (la BD exige fecha_fin > fecha_inicio). */
    private function vencerSuscripcion(int $diasAtras = 10): void
    {
        Suscripcion::where('empresa_id', $this->empresa->id)->update([
            'fecha_inicio' => now()->subDays($diasAtras + 14)->toDateString(),
            'fecha_fin' => now()->subDays($diasAtras)->toDateString(),
        ]);
    }

    public function test_el_registro_crea_una_prueba_gratuita_de_14_dias(): void
    {
        $ruc = DocumentoIdentidad::completarRuc('20'.random_int(10000000, 99999999));

        $this->post('/registro', [
            'ruc' => $ruc,
            'razon_social' => 'Nueva Empresa SAC',
            'nombre_comercial' => null,
            'rubro_codigo' => Rubro::query()->value('codigo'),
            'regimen_tributario' => 'RUS',
            'direccion' => null,
            'ubigeo' => null,
            'nombre_completo' => 'Dueño',
            'email' => "dueno{$ruc}@test.local",
            'password' => 'secreto123',
            'password_confirmation' => 'secreto123',
        ])->assertRedirect('/dashboard');

        $empresa = Empresa::where('ruc', $ruc)->firstOrFail();
        $suscripcion = Suscripcion::where('empresa_id', $empresa->id)->firstOrFail();

        $this->assertTrue($suscripcion->es_prueba);
        $this->assertSame('prueba', $suscripcion->plan->codigo);
        $this->assertSame(now()->addDays(SuscripcionService::DIAS_PRUEBA)->toDateString(), $suscripcion->fecha_fin->toDateString());

        $this->get('/dashboard')->assertInertia(fn ($p) => $p
            ->where('auth.user.suscripcion.es_prueba', true)
            ->where('auth.user.suscripcion.vigente', true)
            ->where('auth.user.suscripcion.dias_restantes', SuscripcionService::DIAS_PRUEBA));
    }

    public function test_con_la_suscripcion_vencida_solo_se_puede_ver_la_pantalla_de_suscripcion(): void
    {
        $this->vencerSuscripcion();

        $this->actingAs($this->admin)->get('/dashboard')->assertRedirect('/suscripcion');
        $this->actingAs($this->admin)->get('/pos')->assertRedirect('/suscripcion');
        $this->actingAs($this->admin)->get('/suscripcion')->assertOk()
            ->assertInertia(fn ($p) => $p->where('suscripcion.estado', 'vencida')->where('suscripcion.vigente', false));

        $this->actingAs($this->admin)->post('/logout')->assertRedirect('/login');
    }

    /** El plan termina el 30 de noviembre: cubre ese día entero y la gracia corre desde las 00:00 del 1 de diciembre. */
    private function planQueTerminaEl30(): void
    {
        Suscripcion::where('empresa_id', $this->empresa->id)->update(['fecha_inicio' => '2026-11-01', 'fecha_fin' => '2026-11-30']);
    }

    private function horasDeGracia(int $horas): void
    {
        PlataformaAjuste::guardar(SuscripcionService::AJUSTE_GRACIA, $horas);
    }

    private function estado(): string
    {
        return app(SuscripcionService::class)->resumen($this->empresa->refresh())['estado'];
    }

    public function test_la_gracia_es_de_una_hora_despues_del_ultimo_dia_del_plan(): void
    {
        $this->horasDeGracia(1);
        $this->planQueTerminaEl30();

        // el último día se opera normal, hasta las 23:59
        $this->travelTo(Carbon::parse('2026-11-30 23:59:00'));
        $this->assertSame('activa', $this->estado());

        // de 00:00 a 00:59 está en gracia: se sigue operando y el aviso dice hasta cuándo
        $this->travelTo(Carbon::parse('2026-12-01 00:30:00'));
        $this->assertSame('en_gracia', $this->estado());
        $this->actingAs($this->admin)->get('/dashboard')->assertOk()->assertInertia(fn ($p) => $p
            ->where('auth.user.suscripcion.estado', 'en_gracia')
            ->where('auth.user.suscripcion.gracia_hasta', '2026-12-01 01:00:00')
            ->where('auth.user.suscripcion.gracia_horas', 1));

        // a la 1:00 se bloquea
        $this->travelTo(Carbon::parse('2026-12-01 01:00:00'));
        $this->assertSame('vencida', $this->estado());
        $this->assertNull(app(SuscripcionService::class)->vigente($this->empresa));
        $this->actingAs($this->admin)->get('/pos')->assertRedirect('/suscripcion');
    }

    public function test_las_horas_de_gracia_se_configuran_y_cero_bloquea_al_terminar_el_dia(): void
    {
        $this->planQueTerminaEl30();
        $this->travelTo(Carbon::parse('2026-12-01 00:10:00'));

        $this->horasDeGracia(0);
        $this->assertSame('vencida', $this->estado());

        // 72 horas = los 3 días de antes
        $this->horasDeGracia(72);
        $this->travelTo(Carbon::parse('2026-12-03 23:59:00'));
        $this->assertSame('en_gracia', $this->estado());
        $this->travelTo(Carbon::parse('2026-12-04 00:00:00'));
        $this->assertSame('vencida', $this->estado());
    }

    public function test_sin_el_ajuste_guardado_la_gracia_es_de_una_hora(): void
    {
        PlataformaAjuste::query()->where('clave', SuscripcionService::AJUSTE_GRACIA)->delete();
        Cache::flush();

        $this->assertSame(1, SuscripcionService::horasGracia());
    }

    public function test_la_tienda_en_linea_tambien_se_apaga_al_terminar_la_gracia(): void
    {
        $this->empresa->forceFill(['tienda_habilitada' => true])->save();
        $this->empresa->update(['tienda_slug' => 'gracia', 'tienda_publicada' => true, 'tienda_config' => ['whatsapp' => '987654321']]);
        $this->horasDeGracia(1);
        $this->planQueTerminaEl30();

        $this->travelTo(Carbon::parse('2026-12-01 00:30:00'));
        $this->get('http://gracia.tienda.test/')->assertOk();

        $this->travelTo(Carbon::parse('2026-12-01 01:05:00'));
        $this->get('http://gracia.tienda.test/')->assertNotFound();
        URL::setRequest(Request::create(config('app.url')));
    }

    public function test_el_superadmin_cambia_las_horas_de_gracia(): void
    {
        $plataforma = $this->crearUsuario('admin', 'plataforma'.random_int(1000, 999999).'@test.local');
        $plataforma->forceFill(['es_superadmin' => true])->save();

        $this->actingAs($plataforma)->get('/admin/planes')->assertInertia(fn ($p) => $p
            ->where('gracia.horas', SuscripcionService::horasGracia())
            ->where('gracia.maximo', SuscripcionService::HORAS_GRACIA_MAXIMO));

        $this->actingAs($plataforma)->put('/admin/planes/gracia', ['horas' => 24])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(24, SuscripcionService::horasGracia());
        $this->assertDatabaseHas('auditoria', ['accion' => 'plataforma.gracia_editada']);

        $this->actingAs($plataforma)->put('/admin/planes/gracia', ['horas' => 0])->assertSessionHasNoErrors();
        $this->assertSame(0, SuscripcionService::horasGracia());

        foreach ([-1, 721, 'dos', null, 1.5] as $malo) {
            $this->actingAs($plataforma)->put('/admin/planes/gracia', ['horas' => $malo])->assertSessionHasErrors('horas');
        }
        $this->assertSame(0, SuscripcionService::horasGracia());

        // el administrador de un negocio no puede cambiarla
        $this->actingAs($this->admin)->put('/admin/planes/gracia', ['horas' => 100])->assertForbidden();
        $this->assertSame(0, SuscripcionService::horasGracia());
    }

    public function test_una_empresa_desactivada_no_entra(): void
    {
        $this->empresa->update(['activo' => false]);

        $this->actingAs($this->admin)->get('/dashboard')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_el_plan_limita_usuarios_sucursales_y_comprobantes(): void
    {
        $plan = Plan::where('codigo', 'prueba')->firstOrFail();
        $plan->update(['max_usuarios' => 1, 'max_sucursales' => 1, 'max_comprobantes_mes' => 1]);

        $this->actingAs($this->admin)->post('/usuarios', [
            'nombre_completo' => 'Otro', 'email' => 'otro'.random_int(1000, 99999).'@test.local',
            'password' => 'secreto123', 'password_confirmation' => 'secreto123',
            'rol_id' => $this->admin->rol_id, 'activo' => true, 'sucursal_ids' => [$this->sucursal->id],
        ])->assertSessionHas('error', fn ($m) => str_contains($m, 'límite'));
        $this->assertSame(1, Usuario::where('empresa_id', $this->empresa->id)->count());

        $this->actingAs($this->admin)->post('/sucursales', [
            'codigo_sunat' => '0001', 'nombre' => 'Sede 2', 'direccion' => null, 'ubigeo' => null, 'activo' => true,
        ])->assertSessionHas('error', fn ($m) => str_contains($m, 'límite'));

        $producto = $this->crearProducto(precio: 5.00);
        $this->darStock($producto, 10, 1.00);
        $this->abrirCaja();
        // el cupo es de comprobantes electrónicos: una boleta lo gasta
        Storage::fake('local');
        $this->empresa->update(['certificado_digital' => 'CERTIFICADO-DE-PRUEBA', 'clave_certificado' => 'clave123', 'usuario_sol' => 'MODDATOS', 'clave_sol' => 'moddatos', 'entorno_sunat' => 'beta', 'facturacion_electronica' => true]);
        $this->admin->unsetRelation('empresa');
        SerieCorrelativo::create(['empresa_id' => $this->empresa->id, 'sucursal_id' => $this->sucursal->id, 'tipo_comprobante_codigo' => '03', 'serie' => 'B001', 'correlativo' => 0]);
        $this->app->instance(EnviadorSunat::class, new EnviadorSunatFalso);
        $boleta = fn () => $this->actingAs($this->admin)->post('/pos/ventas', [
            'tipo_comprobante_codigo' => '03', 'cliente_id' => null, 'es_credito' => false,
            'items' => [['presentacion_id' => $producto->presentaciones->first()->id, 'cantidad' => 1]],
            'pagos' => [['medio_pago_codigo' => 'efectivo', 'monto' => 5, 'referencia' => null]],
        ]);
        $boleta()->assertSessionHas('success');
        $boleta()->assertSessionHas('error', fn ($m) => str_contains($m, 'límite'));

        // las notas de venta son ilimitadas: se venden aunque el cupo esté lleno y no lo gastan
        $this->venderContado($producto->presentaciones->first(), 1)->assertSessionHas('success');
        $this->assertSame(1, app(SuscripcionService::class)->comprobantesParaLimite($this->empresa));
        $this->assertSame(2, app(SuscripcionService::class)->comprobantesDelMes($this->empresa));

        // un comprobante anulado no cuenta para el plan: libera su cupo
        $emitido = Comprobante::where('empresa_id', $this->empresa->id)->where('tipo_comprobante_codigo', '03')->firstOrFail();
        $emitido->forceFill(['estado' => 'anulado'])->save();
        $this->assertSame(0, app(SuscripcionService::class)->comprobantesParaLimite($this->empresa));
        $boleta()->assertSessionHas('success');
        $boleta()->assertSessionHas('error', fn ($m) => str_contains($m, 'límite'));

        // al ampliar el plan, vuelve a vender
        $plan->update(['max_comprobantes_mes' => null]);
        $boleta()->assertSessionHas('success');
    }

    public function test_activar_un_plan_reemplaza_la_prueba_y_renovar_extiende_desde_el_fin(): void
    {
        $servicio = app(SuscripcionService::class);
        $negocio = Plan::where('codigo', 'negocio')->firstOrFail();

        $primera = $servicio->activar($this->empresa, $negocio, meses: 1, nota: 'pago 1');
        $this->assertSame(now()->toDateString(), $primera->fecha_inicio->toDateString());
        $this->assertSame(now()->addMonthNoOverflow()->toDateString(), $primera->fecha_fin->toDateString());
        $this->assertSame('vencida', Suscripcion::where('empresa_id', $this->empresa->id)->where('es_prueba', true)->value('estado'));

        // renovar el mismo plan extiende la misma suscripcion (solo puede haber una activa)
        $renovada = $servicio->activar($this->empresa, $negocio, meses: 2, nota: 'pago 2');
        $this->assertSame($primera->id, $renovada->id);
        $this->assertSame($primera->fecha_inicio->toDateString(), $renovada->fecha_inicio->toDateString());
        $this->assertSame($primera->fecha_fin->copy()->addMonthsNoOverflow(2)->toDateString(), $renovada->fecha_fin->toDateString());
        $this->assertSame('pago 1 | pago 2', $renovada->nota);
        $this->assertSame(1, Suscripcion::where('empresa_id', $this->empresa->id)->where('estado', 'activa')->count());

        // cambiar de plan cierra la anterior y abre otra desde hoy
        $empresaPlan = Plan::where('codigo', 'empresa')->firstOrFail();
        $cambiada = $servicio->activar($this->empresa, $empresaPlan, meses: 1);
        $this->assertNotSame($primera->id, $cambiada->id);
        $this->assertSame(now()->toDateString(), $cambiada->fecha_inicio->toDateString());
        $this->assertSame('vencida', $primera->fresh()->estado);

        $resumen = $servicio->resumen($this->empresa);
        $this->assertSame('Empresa', $resumen['plan']);
        $this->assertFalse($resumen['es_prueba']);
        $this->assertSame($cambiada->fecha_fin->toDateString(), $resumen['fecha_fin']);
    }

    public function test_resumen_con_plan_negocio(): void
    {
        $servicio = app(SuscripcionService::class);
        $negocio = Plan::where('codigo', 'negocio')->firstOrFail();
        $renovada = $servicio->activar($this->empresa, $negocio, meses: 1);

        $resumen = $servicio->resumen($this->empresa);
        $this->assertSame('Negocio', $resumen['plan']);
        $this->assertFalse($resumen['es_prueba']);
        $this->assertSame($renovada->fecha_fin->toDateString(), $resumen['fecha_fin']);
    }

    public function test_el_comando_activa_planes_por_ruc(): void
    {
        $this->artisan('suscripcion:activar', ['ruc' => $this->empresa->ruc, 'plan' => 'emprendedor', '--meses' => 3])
            ->assertSuccessful();

        $vigente = app(SuscripcionService::class)->vigente($this->empresa);
        $this->assertSame('emprendedor', $vigente->plan->codigo);
        $this->assertSame(now()->addMonthsNoOverflow(3)->toDateString(), $vigente->fecha_fin->toDateString());

        $this->artisan('suscripcion:activar', ['ruc' => '00000000000', 'plan' => 'negocio'])->assertFailed();
    }

    public function test_el_comando_de_vencimiento_marca_las_pasadas(): void
    {
        $this->vencerSuscripcion(diasAtras: 10);

        $this->artisan('suscripciones:vencer')->assertSuccessful();

        $this->assertSame('vencida', Suscripcion::where('empresa_id', $this->empresa->id)->value('estado'));
    }

    public function test_el_comando_de_vencimiento_respeta_la_gracia(): void
    {
        $this->horasDeGracia(1);
        $this->planQueTerminaEl30();

        // a las 00:10 del día siguiente sigue en gracia: no se marca
        $this->travelTo(Carbon::parse('2026-12-01 00:10:00'));
        $this->artisan('suscripciones:vencer')->assertSuccessful();
        $this->assertSame('activa', Suscripcion::where('empresa_id', $this->empresa->id)->value('estado'));

        $this->travelTo(Carbon::parse('2026-12-01 01:10:00'));
        $this->artisan('suscripciones:vencer')->assertSuccessful();
        $this->assertSame('vencida', Suscripcion::where('empresa_id', $this->empresa->id)->value('estado'));
    }
}
