<?php

namespace Tests\Feature;

use App\Models\Cotizacion;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreaEscenarioPos;
use Tests\TestCase;

/** Logo en negro y sin bordes vacíos para las ticketeras, solo en las empresas que lo tienen activo. */
class TicketLogoNegroTest extends TestCase
{
    use CreaEscenarioPos;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenarioBase();
        Storage::fake('public');
    }

    /** Logo de 200x200 con un cuadro verde claro de 100x60 en (50, 80); el resto, del color de fondo. */
    private function ponerLogo(?int $fondo = 0xFFFFFF): void
    {
        $img = imagecreatetruecolor(200, 200);
        if ($fondo === null) {
            imagealphablending($img, false);
            imagesavealpha($img, true);
            $fondo = imagecolorallocatealpha($img, 0, 0, 0, 127);
        }
        imagefilledrectangle($img, 0, 0, 199, 199, $fondo);
        imagefilledrectangle($img, 50, 80, 149, 139, 0x8FD000);
        ob_start();
        imagepng($img);
        Storage::disk('public')->put('logos/prueba.png', (string) ob_get_clean());
        $this->empresa->forceFill(['logo_url' => '/storage/logos/prueba.png'])->save();
    }

    private function activar(): void
    {
        $this->empresa->forceFill(['ticket_logo_negro' => true])->save();
    }

    private function abrir(string $dataUri): \GdImage
    {
        return imagecreatefromstring((string) base64_decode(substr($dataUri, strpos($dataUri, ',') + 1)));
    }

    public function test_apagado_el_ticket_usa_el_mismo_logo_y_medidas_de_siempre(): void
    {
        $this->ponerLogo();
        $empresa = $this->empresa->fresh();

        $this->assertFalse($empresa->ticket_logo_negro);
        $this->assertSame($empresa->logoParaPdf(), $empresa->logoParaTicket());
        $this->assertSame([30, 24, 3], [$empresa->altoLogoTicket(80), $empresa->altoLogoTicket(58), $empresa->margenSuperiorTicket()]);
        $this->assertSame(['80mm', '3', '3', '4', '4'], array_values($empresa->papelTicketPdf(80)));
        $this->assertSame('58mm', $empresa->papelTicketPdf(58)['page-width']);
    }

    public function test_activo_el_logo_sale_negro_y_recortado_y_el_de_los_a4_no_cambia(): void
    {
        $this->ponerLogo();
        $antes = $this->empresa->logoParaPdf();
        $this->activar();
        $empresa = $this->empresa->fresh();

        $logo = $this->abrir($empresa->logoParaTicket());
        $this->assertSame([100, 60], [imagesx($logo), imagesy($logo)]);
        $this->assertSame(0, imagecolorat($logo, 50, 30) & 0xFFFFFF);
        $this->assertSame($antes, $empresa->logoParaPdf());
    }

    public function test_un_png_transparente_no_sale_como_bloque_negro(): void
    {
        $this->ponerLogo(null);
        $this->activar();

        $logo = $this->abrir($this->empresa->fresh()->logoParaTicket());
        $this->assertSame([100, 60], [imagesx($logo), imagesy($logo)]);
    }

    public function test_un_logo_con_fondo_de_color_se_queda_con_el_original(): void
    {
        $this->ponerLogo(0x103060);
        $this->activar();
        $empresa = $this->empresa->fresh();

        $this->assertSame($empresa->logoParaPdf(), $empresa->logoParaTicket());
    }

    public function test_sin_logo_no_falla(): void
    {
        $this->activar();

        $this->assertNull($this->empresa->fresh()->logoParaTicket());
    }

    public function test_el_ticket_impreso_usa_el_logo_negro(): void
    {
        $this->ponerLogo();
        $this->activar();
        $producto = $this->crearProducto(precio: 10);
        $this->actingAs($this->admin->fresh())->post('/cotizaciones', [
            'cliente_id' => null,
            'fecha_emision' => now()->toDateString(),
            'valida_hasta' => now()->addDays(7)->toDateString(),
            'es_credito' => false,
            'items' => [['presentacion_id' => $producto->presentaciones->first()->id, 'cantidad' => 1]],
        ])->assertSessionHas('success');
        $cotizacion = Cotizacion::where('empresa_id', $this->empresa->id)->firstOrFail();

        $this->get("/cotizaciones/{$cotizacion->id}/ticket?formato=html")->assertOk()
            ->assertSee($this->empresa->fresh()->logoParaTicket(), false)
            ->assertSee('max-height: 22mm', false)
            ->assertSee('margin: 1mm 4mm 3mm', false);
        // el PDF mide lo que la ticketera imprime de verdad (72 mm = 204 pt), no los 80 del rollo
        $pdf = $this->get("/cotizaciones/{$cotizacion->id}/ticket")->assertOk()->getContent();
        preg_match('/MediaBox\s*\[\s*0 0 (\d+)/', $pdf, $m);
        $this->assertEqualsWithDelta(204, (int) ($m[1] ?? 0), 2);
        $this->assertSame('72mm', $this->empresa->fresh()->papelTicketPdf(80)['page-width']);
    }
}
