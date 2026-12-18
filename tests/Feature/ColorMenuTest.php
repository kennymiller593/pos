<?php

namespace Tests\Feature;

use Tests\Concerns\CreaEscenarioPos;
use Tests\TestCase;

/** Color del menú izquierdo y la barra superior, elegido por la empresa en Datos de la empresa. */
class ColorMenuTest extends TestCase
{
    use CreaEscenarioPos;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenarioBase();
    }

    private function guardar(array $extra)
    {
        return $this->actingAs($this->admin)->put('/empresa', [
            'razon_social' => $this->empresa->razon_social,
            'regimen_tributario' => $this->empresa->regimen_tributario,
            'rubro_codigo' => $this->empresa->rubro_codigo,
            ...$extra,
        ]);
    }

    public function test_por_defecto_no_hay_color_y_el_menu_queda_como_siempre(): void
    {
        $this->actingAs($this->admin)->get('/dashboard')->assertInertia(fn ($p) => $p->where('auth.user.empresa.color_menu', null));
        $this->actingAs($this->admin)->get('/empresa')->assertInertia(fn ($p) => $p->where('empresa.color_menu', null));
    }

    public function test_el_administrador_elige_un_color_y_lo_ven_todos_los_usuarios_de_la_empresa(): void
    {
        $this->guardar(['color_menu' => '#0B3D91'])->assertSessionHasNoErrors();

        $this->assertSame('#0B3D91', $this->empresa->fresh()->color_menu);
        $cajero = $this->crearUsuario('cajero', 'cajero'.uniqid().'@test.local');
        $this->actingAs($cajero)->get('/pos')->assertInertia(fn ($p) => $p->where('auth.user.empresa.color_menu', '#0B3D91'));
    }

    public function test_volver_al_original_quita_el_color_y_guardar_otros_datos_no_lo_toca(): void
    {
        $this->guardar(['color_menu' => '#047857']);

        // un guardado que no manda el campo (otra pantalla, versión vieja abierta) lo deja igual
        $this->guardar([])->assertSessionHasNoErrors();
        $this->assertSame('#047857', $this->empresa->fresh()->color_menu);

        $this->guardar(['color_menu' => ''])->assertSessionHasNoErrors();
        $this->assertNull($this->empresa->fresh()->color_menu);
    }

    public function test_se_puede_pintar_solo_el_menu_izquierdo_o_solo_la_barra_superior(): void
    {
        // por defecto, los dos
        $this->guardar(['color_menu' => '#0B3D91'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->get('/dashboard')->assertInertia(fn ($p) => $p->where('auth.user.empresa.color_menu_zona', 'ambos'));

        foreach (['lateral', 'superior', 'ambos'] as $zona) {
            $this->guardar(['color_menu' => '#0B3D91', 'color_menu_zona' => $zona])->assertSessionHasNoErrors();
            $this->actingAs($this->admin)->get('/dashboard')->assertInertia(fn ($p) => $p->where('auth.user.empresa.color_menu_zona', $zona)->where('auth.user.empresa.color_menu', '#0B3D91'));
        }

        $this->guardar(['color_menu' => '#0B3D91', 'color_menu_zona' => 'abajo'])->assertSessionHasErrors('color_menu_zona');
        $this->assertSame('ambos', $this->empresa->fresh()->color_menu_zona);
    }

    public function test_solo_acepta_colores_validos(): void
    {
        foreach (['rojo', '#FFF', '#12345G', 'red; background:url(x)', '#0B3D91"onload='] as $malo) {
            $this->guardar(['color_menu' => $malo])->assertSessionHasErrors('color_menu');
        }
        $this->assertNull($this->empresa->fresh()->color_menu);
    }

    public function test_un_cajero_no_cambia_el_color(): void
    {
        $cajero = $this->crearUsuario('cajero', 'cajero'.uniqid().'@test.local');

        $this->actingAs($cajero)->put('/empresa', ['razon_social' => 'x', 'regimen_tributario' => 'MYPE', 'rubro_codigo' => $this->empresa->rubro_codigo, 'color_menu' => '#B91C1C'])->assertForbidden();
        $this->assertNull($this->empresa->fresh()->color_menu);
    }
}
