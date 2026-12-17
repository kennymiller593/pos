<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Plan;
use App\Models\Rubro;
use App\Models\SuscripcionPago;
use App\Services\SuscripcionService;
use App\Support\DocumentoIdentidad;
use Tests\Concerns\CreaEscenarioPos;
use Tests\TestCase;

/**
 * Superadmin: cada plan activado deja su pago (monto, fecha, medio, periodo) con un recibo en PDF; la fecha de
 * vencimiento se puede poner a mano (p. ej. para que el cliente pague siempre el mismo día del mes) y el último
 * pago pasa a cubrir hasta esa fecha.
 */
class SuscripcionPagosTest extends TestCase
{
    use CreaEscenarioPos;

    private Empresa $otra;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenarioBase();

        $this->otra = Empresa::create([
            'ruc' => DocumentoIdentidad::completarRuc('20'.random_int(10000000, 99999999)),
            'razon_social' => 'Cliente Prueba SAC',
            'regimen_tributario' => 'RUS',
            'rubro_codigo' => Rubro::query()->value('codigo'),
            'activo' => true,
        ]);
        app(SuscripcionService::class)->iniciarPrueba($this->otra);
        $this->admin->forceFill(['es_superadmin' => true])->save();
    }

    private function super()
    {
        return $this->actingAs($this->admin->fresh());
    }

    private function pagos()
    {
        return SuscripcionPago::where('empresa_id', $this->otra->id)->orderBy('numero')->get();
    }

    public function test_activar_un_plan_registra_su_pago_y_la_renovacion_sigue_el_periodo(): void
    {
        $negocio = Plan::where('codigo', 'negocio')->firstOrFail();

        $this->super()->post("/admin/empresas/{$this->otra->id}/plan", [
            'plan' => 'negocio', 'meses' => 1, 'medio' => 'Yape', 'fecha_pago' => now()->subDay()->toDateString(),
        ])->assertSessionHas('success');

        $primero = $this->pagos()->sole();
        $this->assertEqualsWithDelta((float) $negocio->precio_mensual, (float) $primero->monto, 0.001);
        $this->assertSame('Yape', $primero->medio);
        $this->assertSame(now()->subDay()->toDateString(), $primero->fecha_pago->toDateString());
        $this->assertSame(now()->toDateString(), $primero->periodo_desde->toDateString());
        $this->assertSame(now()->addMonthsNoOverflow(1)->toDateString(), $primero->periodo_hasta->toDateString());
        $this->assertSame('registro', $primero->origen);
        $this->assertSame($this->admin->id, $primero->usuario_id);

        // renovación con descuento: el periodo empieza donde terminaba el anterior y se respeta el monto escrito
        $this->super()->post("/admin/empresas/{$this->otra->id}/plan", ['plan' => 'negocio', 'meses' => 2, 'monto' => 70])
            ->assertSessionHas('success');

        [$a, $b] = $this->pagos()->all();
        $this->assertSame($a->numero + 1, $b->numero);
        $this->assertSame($a->periodo_hasta->toDateString(), $b->periodo_desde->toDateString());
        $this->assertSame(now()->addMonthsNoOverflow(1)->addMonthsNoOverflow(2)->toDateString(), $b->periodo_hasta->toDateString());
        $this->assertSame('70.00', (string) $b->monto);
        $this->assertSame(now()->toDateString(), $b->fecha_pago->toDateString());

        $this->super()->get("/admin/empresas/{$this->otra->id}")->assertOk()
            ->assertInertia(fn ($p) => $p->component('Admin/Empresas/Show')->has('pagos', 2)
                ->where('pagos.0.numero', $b->codigo())->where('pagos.0.monto', 70));
    }

    public function test_la_fecha_de_pago_no_puede_ser_futura(): void
    {
        $this->super()->post("/admin/empresas/{$this->otra->id}/plan", [
            'plan' => 'negocio', 'meses' => 1, 'fecha_pago' => now()->addDay()->toDateString(),
        ])->assertSessionHasErrors('fecha_pago');

        $this->assertCount(0, $this->pagos());
    }

    public function test_activar_desde_el_servicio_sin_pago_no_crea_recibo(): void
    {
        // el comando de consola sigue igual: sin datos de pago no hay recibo
        app(SuscripcionService::class)->activar($this->otra, Plan::where('codigo', 'negocio')->firstOrFail(), 1);

        $this->assertCount(0, $this->pagos());
    }

    public function test_cambiar_el_vencimiento_mueve_la_suscripcion_y_el_ultimo_pago(): void
    {
        $this->super()->post("/admin/empresas/{$this->otra->id}/plan", ['plan' => 'negocio', 'meses' => 1])->assertSessionHas('success');
        $nueva = now()->addDays(25)->toDateString();

        $this->super()->post("/admin/empresas/{$this->otra->id}/vencimiento", ['fecha_fin' => $nueva])->assertSessionHas('success');

        $vigente = app(SuscripcionService::class)->vigente($this->otra);
        $this->assertSame($nueva, $vigente->fecha_fin->toDateString());
        $this->assertSame($nueva, $this->pagos()->sole()->periodo_hasta->toDateString());
        $this->assertDatabaseHas('auditoria', ['entidad_id' => $this->otra->id, 'accion' => 'plataforma.vencimiento_cambiado']);

        // la siguiente renovación parte de la fecha puesta a mano
        $this->super()->post("/admin/empresas/{$this->otra->id}/plan", ['plan' => 'negocio', 'meses' => 1])->assertSessionHas('success');
        $this->assertSame($nueva, $this->pagos()->last()->periodo_desde->toDateString());
    }

    public function test_el_vencimiento_no_puede_quedar_antes_del_inicio(): void
    {
        $this->super()->post("/admin/empresas/{$this->otra->id}/plan", ['plan' => 'negocio', 'meses' => 1])->assertSessionHas('success');
        $antes = app(SuscripcionService::class)->vigente($this->otra)->fecha_fin->toDateString();

        $this->super()->post("/admin/empresas/{$this->otra->id}/vencimiento", ['fecha_fin' => now()->subDay()->toDateString()])
            ->assertSessionHas('error');
        $this->super()->post("/admin/empresas/{$this->otra->id}/vencimiento", ['fecha_fin' => 'mañana'])
            ->assertSessionHasErrors('fecha_fin');

        $this->assertSame($antes, app(SuscripcionService::class)->vigente($this->otra)->fecha_fin->toDateString());
    }

    public function test_corregir_un_pago(): void
    {
        $this->super()->post("/admin/empresas/{$this->otra->id}/plan", ['plan' => 'negocio', 'meses' => 1])->assertSessionHas('success');
        $pago = $this->pagos()->sole();

        $this->super()->put("/admin/empresas/{$this->otra->id}/pagos/{$pago->id}", [
            'monto' => 35.5, 'fecha_pago' => now()->subDays(3)->toDateString(), 'medio' => ' Plin ', 'nota' => 'op. 123',
        ])->assertSessionHas('success');

        $pago->refresh();
        $this->assertSame('35.50', (string) $pago->monto);
        $this->assertSame(now()->subDays(3)->toDateString(), $pago->fecha_pago->toDateString());
        $this->assertSame('Plin', $pago->medio);
        $this->assertSame('op. 123', $pago->nota);
        $this->assertDatabaseHas('auditoria', ['entidad_id' => $this->otra->id, 'accion' => 'plataforma.pago_corregido']);

        $this->super()->put("/admin/empresas/{$this->otra->id}/pagos/{$pago->id}", [
            'monto' => 40, 'fecha_pago' => now()->addDay()->toDateString(),
        ])->assertSessionHasErrors('fecha_pago');
    }

    public function test_recibo_en_pdf_solo_de_su_empresa_y_solo_para_el_superadmin(): void
    {
        $this->super()->post("/admin/empresas/{$this->otra->id}/plan", ['plan' => 'negocio', 'meses' => 1, 'medio' => 'Yape'])
            ->assertSessionHas('success');
        $pago = $this->pagos()->sole();

        $html = view('pdf.recibo-suscripcion', [
            'pago' => $pago->load('plan'),
            'empresa' => $this->otra,
            'emisor' => ['marca' => 'InkaPos', 'razon_social' => 'EMISOR SAC', 'ruc' => '20608731653'],
            'letras' => 'CUARENTA CON 00/100 SOLES',
        ])->render();
        $this->assertStringContainsString('RECIBO DE PAGO', $html);
        $this->assertStringContainsString('N.° '.$pago->codigo(), $html);
        $this->assertStringContainsString('Cliente Prueba SAC', $html);
        $this->assertStringContainsString('Yape', $html);

        $respuesta = $this->super()->get("/admin/empresas/{$this->otra->id}/pagos/{$pago->id}/recibo")->assertOk();
        $this->assertSame('application/pdf', $respuesta->headers->get('Content-Type'));

        // con otra empresa en la URL no aparece; un usuario normal no entra
        $this->super()->get("/admin/empresas/{$this->empresa->id}/pagos/{$pago->id}/recibo")->assertNotFound();
        $this->super()->put("/admin/empresas/{$this->empresa->id}/pagos/{$pago->id}", ['monto' => 1, 'fecha_pago' => now()->toDateString()])->assertNotFound();
        $this->admin->forceFill(['es_superadmin' => false])->save();
        $this->actingAs($this->admin->fresh())->get("/admin/empresas/{$this->otra->id}/pagos/{$pago->id}/recibo")->assertForbidden();
        $this->actingAs($this->admin->fresh())->post("/admin/empresas/{$this->otra->id}/vencimiento", ['fecha_fin' => now()->addDays(5)->toDateString()])->assertForbidden();
    }

    public function test_la_empresa_ve_sus_pagos_y_baja_solo_sus_recibos_aunque_este_vencida(): void
    {
        $this->super()->post("/admin/empresas/{$this->otra->id}/plan", ['plan' => 'negocio', 'meses' => 1, 'medio' => 'Yape'])
            ->assertSessionHas('success');
        $ajeno = $this->pagos()->sole();

        $this->super()->post("/admin/empresas/{$this->empresa->id}/plan", ['plan' => 'negocio', 'meses' => 1, 'medio' => 'Plin'])
            ->assertSessionHas('success');
        $propio = SuscripcionPago::where('empresa_id', $this->empresa->id)->sole();

        $dueno = $this->crearUsuario('admin', 'dueno'.random_int(10000, 99999).'@test.local');
        $this->actingAs($dueno)->get('/suscripcion')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Suscripcion/Index')
                ->has('pagos', 1)
                ->where('pagos.0.numero', $propio->codigo())
                ->where('pagos.0.medio', 'Plin')
                ->missing('pagos.0.historial')
                ->missing('historial'));

        $respuesta = $this->actingAs($dueno)->get("/suscripcion/pagos/{$propio->id}/recibo")->assertOk();
        $this->assertSame('application/pdf', $respuesta->headers->get('Content-Type'));
        $this->actingAs($dueno)->get("/suscripcion/pagos/{$ajeno->id}/recibo")->assertNotFound();

        // con la suscripción vencida sigue pudiendo bajar sus recibos
        \App\Models\Suscripcion::where('empresa_id', $this->empresa->id)
            ->update(['fecha_inicio' => now()->subMonths(3)->toDateString(), 'fecha_fin' => now()->subMonth()->toDateString()]);
        $this->actingAs($dueno)->get('/pos')->assertRedirect('/suscripcion');
        $this->actingAs($dueno)->get("/suscripcion/pagos/{$propio->id}/recibo")->assertOk();
    }

    public function test_desplegar_no_deshace_lo_editado_en_los_planes(): void
    {
        // el 004 se vuelve a correr en cada despliegue: antes devolvía nombre, descripción y límites a los de fábrica
        Plan::where('codigo', 'negocio')->update(['max_usuarios' => 3, 'max_sucursales' => 2, 'descripcion' => 'Editado en el panel', 'orden' => 7]);

        \Illuminate\Support\Facades\DB::unprepared(file_get_contents(base_path('database/sql/004_suscripciones.sql')));

        $plan = Plan::where('codigo', 'negocio')->first();
        $this->assertSame(3, (int) $plan->max_usuarios);
        $this->assertSame(2, (int) $plan->max_sucursales);
        $this->assertSame('Editado en el panel', $plan->descripcion);
        $this->assertSame(7, (int) $plan->orden);
    }

    public function test_desplegar_no_confirma_el_correo_de_quien_no_lo_confirmo(): void
    {
        $nuevo = $this->crearUsuario('admin', 'sinconfirmar'.random_int(10000, 99999).'@test.local');
        $nuevo->forceFill(['email_verificado_en' => null])->save();

        \Illuminate\Support\Facades\DB::unprepared(file_get_contents(base_path('database/sql/007_verificacion_correo.sql')));

        $this->assertNull($nuevo->fresh()->email_verificado_en);
    }
}
