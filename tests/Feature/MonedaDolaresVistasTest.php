<?php

namespace Tests\Feature;

use App\Mail\ComprobanteEmitido;
use App\Mail\CotizacionEnviada;
use App\Models\Comprobante;
use App\Models\Cotizacion;
use App\Models\Producto;
use App\Services\CajaService;
use App\Services\ComprobantePdfService;
use App\Services\CotizacionService;
use Barryvdh\Snappy\PdfWrapper;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use ReflectionProperty;
use Tests\Concerns\CreaEscenarioPos;
use Tests\Concerns\PreparaDolares;
use Tests\TestCase;

/**
 * Lo impreso y lo enviado (ticket, A4, cotización, correos, cierre de caja) sale en la moneda del documento:
 * US$ con "Tipo de moneda" y "Tipo de cambio" en dólares, y exactamente igual que siempre en soles.
 */
class MonedaDolaresVistasTest extends TestCase
{
    use CreaEscenarioPos;
    use PreparaDolares;

    private const TC = 3.75;

    private Producto $producto;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->crearEscenarioBase();
        $this->prepararFacturacion();
        $this->activarDolares();
        $this->apiTipoCambio(self::TC);

        $this->producto = $this->crearProducto(precio: 375.00);
        $this->darStock($this->producto, 50, 150.00);
        $this->abrirCaja(100);
    }

    private function vender(string $moneda, array $extra = []): Comprobante
    {
        $enDolares = $moneda === 'USD';

        $this->actingAs($this->admin)->post('/pos/ventas', [
            'tipo_comprobante_codigo' => '00',
            ...($enDolares ? ['moneda' => 'USD'] : []),
            'cliente_id' => null,
            'es_credito' => false,
            'items' => [['presentacion_id' => $this->producto->presentaciones->first()->id, 'cantidad' => 1, 'precio_unitario' => $enDolares ? 100.00 : null]],
            'pagos' => [['medio_pago_codigo' => $enDolares ? 'efectivo_usd' : 'efectivo', 'monto' => $enDolares ? 100.00 : 375.00, 'referencia' => null]],
            ...$extra,
        ])->assertSessionHas('success');

        return Comprobante::where('empresa_id', $this->empresa->id)->orderByDesc('id')->firstOrFail();
    }

    private function cotizar(string $moneda): Cotizacion
    {
        $enDolares = $moneda === 'USD';

        $this->actingAs($this->admin)->post('/cotizaciones', [
            'cliente_id' => null,
            ...($enDolares ? ['moneda' => 'USD'] : []),
            'fecha_emision' => now()->toDateString(),
            'valida_hasta' => now()->addDays(7)->toDateString(),
            'es_credito' => false,
            'items' => [['presentacion_id' => $this->producto->presentaciones->first()->id, 'cantidad' => 2, 'precio_unitario' => $enDolares ? 95.00 : null]],
        ])->assertSessionHas('success');

        return Cotizacion::where('empresa_id', $this->empresa->id)->orderByDesc('id')->firstOrFail();
    }

    /** El HTML que Snappy convertiría a PDF (no se llama a wkhtmltopdf). */
    private function html(PdfWrapper $pdf): string
    {
        return (string) (new ReflectionProperty(PdfWrapper::class, 'html'))->getValue($pdf);
    }

    public function test_ticket_en_dolares_lleva_simbolo_moneda_y_tipo_de_cambio(): void
    {
        $venta = $this->vender('USD');

        $ticket = $this->actingAs($this->admin)->get("/comprobantes/{$venta->id}/ticket?formato=html")
            ->assertOk()
            ->assertSee('US$ 100.00')
            ->assertSee('CIEN CON 00/100 DÓLARES AMERICANOS')
            ->assertSee('TIPO DE MONEDA: DÓLARES AMERICANOS')
            ->assertSee('TIPO DE CAMBIO: S/ 3.750')
            // el pago sale en dólares, no por su equivalente en soles
            ->assertDontSee('375.00');

        // lo único en soles del ticket es el tipo de cambio
        $this->assertSame(1, substr_count($ticket->getContent(), 'S/ '));
    }

    public function test_ticket_en_soles_no_cambia(): void
    {
        $venta = $this->vender('PEN');

        $this->actingAs($this->admin)->get("/comprobantes/{$venta->id}/ticket?formato=html")
            ->assertOk()
            ->assertSee('S/ 375.00')
            ->assertSee('SOLES')
            ->assertDontSee('US$')
            ->assertDontSee('TIPO DE MONEDA')
            ->assertDontSee('TIPO DE CAMBIO')
            ->assertDontSee('DÓLARES');
    }

    public function test_a4_en_dolares_y_en_soles(): void
    {
        $pdf = app(ComprobantePdfService::class);

        $dolares = $this->html($pdf->a4($this->vender('USD')));
        $this->assertStringContainsString('US$ 100.00', $dolares);
        $this->assertStringContainsString('Tipo de moneda', $dolares);
        $this->assertStringContainsString('DÓLARES AMERICANOS', $dolares);
        $this->assertStringContainsString('Tipo de cambio', $dolares);
        $this->assertStringContainsString('S/ 3.750', $dolares);
        $this->assertStringContainsString('Importe US$', $dolares);
        $this->assertStringContainsString('Efectivo US$ 100.00', $dolares);
        $this->assertStringNotContainsString('US$ US$', $dolares);
        // el único importe en soles del documento es el tipo de cambio
        $this->assertSame(1, substr_count($dolares, 'S/ '));
        $this->assertStringNotContainsString('Soles (PEN)', $dolares);

        $soles = $this->html($pdf->a4($this->vender('PEN')));
        $this->assertStringContainsString('S/ 375.00', $soles);
        $this->assertStringContainsString('Soles (PEN)', $soles);
        $this->assertStringNotContainsString('US$', $soles);
        $this->assertStringNotContainsString('Tipo de cambio', $soles);
        $this->assertStringNotContainsString('Tipo de moneda', $soles);
        $this->assertStringNotContainsString('Importe US$', $soles);
    }

    public function test_venta_fiada_en_dolares_muestra_abono_y_saldo_en_dolares(): void
    {
        $cliente = $this->clienteConRuc(limiteCredito: 5000);
        $venta = $this->vender('USD', [
            'cliente_id' => $cliente->id,
            'es_credito' => true,
            'pagos' => [],
            'abono' => ['medio_pago_codigo' => 'efectivo_usd', 'monto' => 40.00, 'referencia' => null],
        ]);

        $this->actingAs($this->admin)->get("/comprobantes/{$venta->id}/ticket?formato=html")
            ->assertOk()
            ->assertSee('US$ 40.00')
            ->assertSee('US$ 60.00')
            // 40 dólares a 3.75 son S/ 150: ese equivalente es de la caja, no del ticket
            ->assertDontSee('150.00');

        $a4 = $this->html(app(ComprobantePdfService::class)->a4($venta->fresh()));
        $this->assertStringContainsString('a cuenta US$ 40.00', $a4);
        $this->assertStringContainsString('saldo US$ 60.00', $a4);
    }

    public function test_pdf_y_correo_de_cotizacion_en_dolares_y_en_soles(): void
    {
        $enDolares = $this->cotizar('USD');
        $html = $this->html(app(CotizacionService::class)->pdf($enDolares));
        $this->assertStringContainsString('US$ 190.00', $html);
        $this->assertStringContainsString('Total US$', $html);
        $this->assertStringContainsString('DÓLARES AMERICANOS', $html);
        $this->assertStringContainsString('Tipo de cambio', $html);
        $this->assertStringContainsString('S/ 3.750 (referencial)', $html);
        // lo único en soles del documento es el tipo de cambio
        $this->assertSame(1, substr_count($html, 'S/ '));
        $this->assertStringContainsString('US$ 190.00', (new CotizacionEnviada($enDolares))->render());

        $enSoles = $this->cotizar('PEN');
        $html = $this->html(app(CotizacionService::class)->pdf($enSoles));
        $this->assertStringContainsString('S/ 750.00', $html);
        $this->assertStringContainsString('Total S/', $html);
        $this->assertStringContainsString('Soles (PEN)', $html);
        $this->assertStringNotContainsString('US$', $html);
        $this->assertStringNotContainsString('Tipo de cambio', $html);
        $this->assertStringContainsString('S/ 750.00', (new CotizacionEnviada($enSoles))->render());
    }

    public function test_correo_del_comprobante_lleva_el_simbolo_de_su_moneda(): void
    {
        $this->assertStringContainsString('US$ 100.00', (new ComprobanteEmitido($this->vender('USD')))->render());

        $soles = (new ComprobanteEmitido($this->vender('PEN')))->render();
        $this->assertStringContainsString('S/ 375.00', $soles);
        $this->assertStringNotContainsString('US$', $soles);
    }

    public function test_ticket_de_cierre_muestra_los_dolares_y_su_equivalente_sin_pedir_declarado(): void
    {
        $this->vender('USD');
        $this->vender('PEN');
        $apertura = app(CajaService::class)->aperturaDe($this->admin);
        $apertura->load(['caja.sucursal', 'usuario', 'cierresMedios']);

        $html = view('pdf.cierre-caja', [
            'apertura' => $apertura,
            'empresa' => $this->empresa,
            'medios' => app(CajaService::class)->resumenPorMedio($apertura),
            'cierres' => $apertura->cierresMedios->keyBy('medio_pago_codigo'),
            'ventas' => (object) ['n' => 2, 'total' => 750.00],
            'anuladas' => 0,
            'ancho' => 80,
        ])->render();

        $this->assertStringContainsString('EFECTIVO US$', $html);
        $this->assertStringContainsString('US$ 100.00', $html);
        $this->assertStringContainsString('≈ S/ 375.00', $html);
        // el efectivo en soles sigue con su "Contado"; el de dólares no tiene fila de declarado
        $this->assertSame(1, substr_count($html, 'Contado'));
        $this->assertSame(0, substr_count($html, 'Declarado'));
    }

    public function test_formulario_de_cotizacion_avisa_la_moneda_original_si_la_opcion_se_apago(): void
    {
        $cotizacion = $this->cotizar('USD');

        $this->actingAs($this->admin)->get("/cotizaciones/{$cotizacion->id}/editar")->assertInertia(fn (Assert $p) => $p
            ->where('inicial.moneda', 'USD')->where('inicial.moneda_original', 'USD')->etc());

        $this->activarDolares(false);

        // con la opción apagada el formulario abre en soles, pero sabe que la cotización era en dólares
        $this->actingAs($this->admin)->get("/cotizaciones/{$cotizacion->id}/editar")->assertInertia(fn (Assert $p) => $p
            ->where('monedaUsd', false)->where('inicial.moneda', 'PEN')->where('inicial.moneda_original', 'USD')->etc());
    }
}
