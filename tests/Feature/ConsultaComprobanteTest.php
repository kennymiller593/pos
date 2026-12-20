<?php

namespace Tests\Feature;

use App\Models\Comprobante;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreaEscenarioPos;
use Tests\Concerns\PreparaDolares;
use Tests\TestCase;

/**
 * /consulta: quien recibió una boleta o factura la busca sin cuenta. Solo aparece si coinciden todos los datos,
 * y las descargas van con enlaces firmados de corta duración.
 */
class ConsultaComprobanteTest extends TestCase
{
    use CreaEscenarioPos;
    use PreparaDolares;

    private Comprobante $boleta;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->crearEscenarioBase();
        $this->prepararFacturacion();
        $this->empresa->update(['entorno_sunat' => 'produccion']);
        $producto = $this->crearProducto(precio: 50.00);
        $this->darStock($producto, 20, 30.00);
        $this->abrirCaja(100);

        // una boleta ya registrada (sin pasar por el envío a SUNAT)
        $this->boleta = Comprobante::create([
            'empresa_id' => $this->empresa->id, 'sucursal_id' => $this->sucursal->id, 'usuario_id' => $this->admin->id,
            'tipo_comprobante_codigo' => '03', 'serie' => 'B001', 'correlativo' => 7,
            'fecha_emision' => '2026-12-18', 'hora_emision' => '10:30:00', 'moneda' => 'PEN',
            'cliente_tipo_doc' => '1', 'cliente_numero_doc' => '45678912', 'cliente_nombre' => 'Juan Pérez',
            'total_gravado' => 42.37, 'total_exonerado' => 0, 'total_inafecto' => 0, 'total_igv' => 7.63, 'total_descuentos' => 0,
            'total' => 50.00, 'es_credito' => false, 'estado' => 'emitido', 'estado_sunat' => 'aceptado',
        ]);
        Storage::put('sunat/prueba.xml', '<Invoice/>');
        DB::table('comprobantes_sunat')->insert([
            'comprobante_id' => $this->boleta->id, 'estado' => 'aceptado', 'xml_url' => 'sunat/prueba.xml', 'intentos' => 1,
        ]);
    }

    private function datos(array $cambios = []): array
    {
        return [...['ruc' => $this->empresa->ruc, 'tipo' => '03', 'serie' => 'b001', 'numero' => '7', 'fecha' => '2026-12-18', 'total' => '50.00'], ...$cambios];
    }

    public function test_la_pagina_es_publica(): void
    {
        $this->get('/consulta')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Consulta/Comprobante')->where('resultado', null)->where('noEncontrado', false)->has('tipos', 3));
    }

    public function test_con_todos_los_datos_muestra_el_comprobante_y_sus_descargas(): void
    {
        $respuesta = $this->post('/consulta', $this->datos())->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('noEncontrado', false)
            ->where('resultado.numero', 'B001-000007')
            ->where('resultado.estado', 'Aceptado por SUNAT')
            ->where('resultado.total', 'S/ 50.00')
            ->where('resultado.cliente', 'Juan Pérez')
            ->where('resultado.cdr', null));
        $resultado = $respuesta->viewData('page')['props']['resultado'];

        // el XML baja con su enlace firmado; sin firma o alterado, no
        $this->get($resultado['xml'])->assertOk();
        $this->get("/consulta/{$this->boleta->id}/xml")->assertForbidden();
        $this->get(str_replace('/xml?', '/cdr?', $resultado['xml']))->assertForbidden();
        $this->assertStringContainsString('/c/'.$this->boleta->id, $resultado['pdf']);

        // el enlace vence
        $this->travel(31)->minutes();
        $this->get($resultado['xml'])->assertForbidden();
    }

    public function test_si_un_dato_no_coincide_no_muestra_nada(): void
    {
        $casos = [
            ['total' => '50.01'], ['numero' => '8'], ['serie' => 'B002'], ['fecha' => '2026-12-17'], ['tipo' => '01'], ['ruc' => '20999999991'],
        ];
        foreach ($casos as $cambio) {
            $this->post('/consulta', $this->datos($cambio))->assertOk()->assertInertia(fn (Assert $p) => $p
                ->where('resultado', null)->where('noEncontrado', true));
        }

        // una empresa en pruebas (Beta) también se consulta, igual que una de producción
        $this->empresa->update(['entorno_sunat' => 'beta']);
        $this->post('/consulta', $this->datos())->assertInertia(fn (Assert $p) => $p->where('noEncontrado', false)
            ->where('resultado.numero', fn ($n) => $n !== null));

        // sin facturación electrónica no expone nada
        $this->empresa->update(['facturacion_electronica' => false]);
        $this->post('/consulta', $this->datos())->assertInertia(fn (Assert $p) => $p->where('noEncontrado', true));
    }

    public function test_valida_los_datos_y_limita_los_intentos(): void
    {
        $this->post('/consulta', ['ruc' => '123', 'tipo' => '00', 'serie' => 'B', 'numero' => 'x', 'fecha' => 'ayer', 'total' => 'mucho'])
            ->assertSessionHasErrors(['ruc', 'tipo', 'serie', 'numero', 'fecha', 'total']);

        for ($i = 0; $i < 9; $i++) {
            $this->post('/consulta', $this->datos(['numero' => (string) (100 + $i)]))->assertOk();
        }
        $this->post('/consulta', $this->datos())->assertStatus(429);
    }

    public function test_los_impresos_apuntan_a_la_consulta(): void
    {
        config(['app.url' => 'https://pos.inkanet.pro']);

        $this->actingAs($this->admin)->get("/comprobantes/{$this->boleta->id}/ticket?formato=html")
            ->assertOk()->assertSee('Consulte su comprobante en pos.inkanet.pro/consulta');
    }
}
