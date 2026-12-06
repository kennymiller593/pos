<?php

namespace Tests\Feature;

use App\Models\Caja;
use App\Models\Cotizacion;
use App\Models\Producto;
use App\Services\CotizacionService;
use Tests\Concerns\CreaEscenarioPos;
use Tests\TestCase;

/** La cotización también se imprime en ticketera (58 u 80 mm), no solo en hoja A4. */
class CotizacionTicketTest extends TestCase
{
    use CreaEscenarioPos;

    private Producto $producto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenarioBase();
    }

    private function cotizar(array $extra = []): Cotizacion
    {
        $this->producto = $this->crearProducto(precio: 10);

        $this->actingAs($this->admin)->post('/cotizaciones', [
            'cliente_id' => null,
            'fecha_emision' => now()->toDateString(),
            'valida_hasta' => now()->addDays(7)->toDateString(),
            'es_credito' => false,
            'items' => [['presentacion_id' => $this->producto->presentaciones->first()->id, 'cantidad' => 2]],
            ...$extra,
        ])->assertRedirect(route('cotizaciones.index'))->assertSessionHas('success');

        return Cotizacion::where('empresa_id', $this->empresa->id)->orderByDesc('numero')->firstOrFail();
    }

    public function test_el_ticket_de_la_cotizacion_se_descarga_en_pdf(): void
    {
        $cotizacion = $this->cotizar();

        $respuesta = $this->actingAs($this->admin)->get("/cotizaciones/{$cotizacion->id}/ticket");

        $respuesta->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $respuesta->headers->get('Content-Type'));
        $this->assertStringContainsString("ticket-{$cotizacion->codigo()}.pdf", (string) $respuesta->headers->get('Content-Disposition'));
    }

    public function test_la_impresion_directa_trae_la_cotizacion_completa_y_se_imprime_sola(): void
    {
        $cotizacion = $this->cotizar(['observaciones' => 'Incluye instalación.', 'tiempo_entrega' => '2 días hábiles']);

        $this->actingAs($this->admin)->get("/cotizaciones/{$cotizacion->id}/ticket?formato=html")
            ->assertOk()
            ->assertSee('COTIZACIÓN')
            ->assertSee($cotizacion->codigo())
            ->assertSee($this->producto->nombre)
            ->assertSee('Válida hasta: '.$cotizacion->valida_hasta->format('d/m/Y'))
            ->assertSee('TOTAL')
            ->assertSee(number_format((float) $cotizacion->total, 2))
            ->assertSee('Incluye instalación.')
            ->assertSee('Entrega: 2 días hábiles')
            ->assertSee('no es un comprobante de pago')
            ->assertSee('window.print()', false);
    }

    public function test_usa_el_ancho_de_papel_de_la_caja_de_la_sucursal(): void
    {
        $cotizacion = $this->cotizar();
        $servicio = app(CotizacionService::class);

        Caja::where('sucursal_id', $cotizacion->sucursal_id)->update(['ancho_ticket' => 58]);
        $this->assertSame(58, $servicio->anchoTicket($cotizacion));
        $this->actingAs($this->admin)->get("/cotizaciones/{$cotizacion->id}/ticket?formato=html")
            ->assertOk()->assertSee('size: 58mm auto', false);

        Caja::where('sucursal_id', $cotizacion->sucursal_id)->update(['ancho_ticket' => 80]);
        $this->assertSame(80, $servicio->anchoTicket($cotizacion));
    }

    public function test_otra_empresa_no_imprime_el_ticket(): void
    {
        $cotizacion = $this->cotizar();

        $this->crearEscenarioBase(); // otra empresa con su admin

        $this->actingAs($this->admin)->get("/cotizaciones/{$cotizacion->id}/ticket")->assertForbidden();
        $this->actingAs($this->admin)->get("/cotizaciones/{$cotizacion->id}/ticket?formato=html")->assertForbidden();
    }

    public function test_el_pdf_en_hoja_a4_sigue_igual(): void
    {
        $cotizacion = $this->cotizar();

        $respuesta = $this->actingAs($this->admin)->get("/cotizaciones/{$cotizacion->id}/pdf");

        $respuesta->assertOk();
        $this->assertStringContainsString("{$cotizacion->codigo()}.pdf", (string) $respuesta->headers->get('Content-Disposition'));
        $this->assertStringNotContainsString('ticket-', (string) $respuesta->headers->get('Content-Disposition'));
    }
}
