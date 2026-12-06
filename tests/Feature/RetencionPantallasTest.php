<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Comprobante;
use App\Models\Producto;
use App\Services\ComprobantePdfService;
use App\Support\Permisos;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreaEscenarioPos;
use Tests\Concerns\PreparaDolares;
use Tests\TestCase;

/**
 * Retenciones del IGV en pantallas y documentos: el permiso de no aplicarla solo se lista en empresas con la
 * opción, y el ticket y el A4 imprimen el bloque "Información de la retención" y el neto solo en las facturas
 * que la llevan.
 */
class RetencionPantallasTest extends TestCase
{
    use CreaEscenarioPos;
    use PreparaDolares;

    private const DESCRIPCION_PERMISO = 'No aplicar la retención del IGV de una factura al cobrar';

    private const DESCRIPCION_PERMISO_DETRACCION = 'Cambiar o quitar la detracción de una factura al cobrar';

    private Cliente $cliente;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->crearEscenarioBase();
        $this->prepararFacturacion();

        Http::preventStrayRequests();
        Http::fake();

        // el cliente ya es agente de retención; lo que cambia en cada test es la opción de la empresa
        $this->cliente = $this->clienteConRuc(limiteCredito: 20000);
        $this->cliente->update(['agente_retencion' => true]);
        $this->abrirCaja(100);
    }

    private function activarRetencion(bool $activo = true): void
    {
        $this->empresa->update(['retencion_activo' => $activo]);
        $this->admin->unsetRelation('empresa');
    }

    private function producto(float $precio): Producto
    {
        $producto = $this->crearProducto($precio);
        $this->darStock($producto, 50, 1.00);

        return $producto;
    }

    /** Factura al crédito al agente. */
    private function facturar(Producto $producto, array $extra = []): Comprobante
    {
        $this->actingAs($this->admin)->post('/pos/ventas', [
            'tipo_comprobante_codigo' => '01',
            'cliente_id' => $this->cliente->id,
            'es_credito' => true,
            'items' => [['presentacion_id' => $producto->presentaciones->first()->id, 'cantidad' => 1]],
            'pagos' => [],
            ...$extra,
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        return Comprobante::where('empresa_id', $this->empresa->id)->where('tipo_comprobante_codigo', '01')->orderByDesc('id')->firstOrFail();
    }

    private function permisosEnPantalla(): array
    {
        $permisos = [];
        $this->actingAs($this->admin)->get('/usuarios')->assertOk()->assertInertia(function (Assert $page) use (&$permisos) {
            $permisos = $page->toArray()['props']['permisosPorRol'];

            return $page->component('Usuarios/Index');
        });

        return $permisos;
    }

    public function test_el_permiso_de_retencion_solo_se_lista_con_la_opcion(): void
    {
        // sin la opción: ningún rol lo muestra en Usuarios, aunque el permiso se siga evaluando igual
        $sin = $this->permisosEnPantalla();
        foreach ($sin as $rol => $lista) {
            $this->assertNotContains(self::DESCRIPCION_PERMISO, $lista, "El rol {$rol} no debe listar el permiso sin la opción");
            $this->assertSame(array_values($lista), $lista, 'La lista de permisos debe llegar como arreglo, no como objeto');
        }
        $this->assertContains('Cambiar el precio de lista en una venta', $sin['cajero']);
        $this->assertTrue(Permisos::tiene('cajero', 'pos.retencion'));
        $this->assertFalse(Permisos::tiene('vendedor', 'pos.retencion'));
        $this->assertTrue($this->admin->can('pos.retencion'));

        // con la opción: lo ven los roles que lo tienen (admin y cajero), no los demás
        $this->activarRetencion();
        $con = $this->permisosEnPantalla();
        $this->assertContains(self::DESCRIPCION_PERMISO, $con['admin']);
        $this->assertContains(self::DESCRIPCION_PERMISO, $con['cajero']);
        $this->assertNotContains(self::DESCRIPCION_PERMISO, $con['vendedor']);
        $this->assertNotContains(self::DESCRIPCION_PERMISO, $con['almacenero']);

        // lo único que cambia entre una pantalla y otra es ese permiso; el de detracción sigue con su propia opción
        foreach ($con as $rol => $lista) {
            $this->assertSame($sin[$rol], array_values(array_diff($lista, [self::DESCRIPCION_PERMISO])));
            $this->assertNotContains(self::DESCRIPCION_PERMISO_DETRACCION, $lista);
        }

        // y la opción llega a todas las pantallas
        $this->actingAs($this->admin)->get('/usuarios')->assertInertia(fn (Assert $p) => $p->where('auth.user.empresa.retencion_activo', true)->etc());
    }

    public function test_ticket_y_a4_imprimen_la_retencion_y_el_neto(): void
    {
        $this->activarRetencion();
        // S/ 3250: retención de S/ 97.50, el cliente queda debiendo S/ 3152.50
        $factura = $this->facturar($this->producto(3250.00));
        $this->assertEqualsWithDelta(97.50, (float) $factura->retencion_monto, 0.001);

        $ticket = $this->actingAs($this->admin)->get("/comprobantes/{$factura->id}/ticket?formato=html")->assertOk();
        $ticket->assertSeeInOrder([
            'TOTAL',
            'S/ 3,250.00',
            'INFORMACIÓN DE LA RETENCIÓN',
            'Operación sujeta a retención del IGV',
            'Base de la retención',
            'S/ 3,250.00',
            'Retención del IGV (3 %)',
            'S/ 97.50',
            'MONTO NETO A PAGAR',
            'S/ 3,152.50',
            'VENTA AL CRÉDITO',
            'SALDO POR PAGAR (sin la retención)',
            'S/ 3,152.50',
        ], false);
        $ticket->assertDontSee('DETRACCIÓN');
        $ticket->assertDontSee('Banco de la Nación');

        // el PDF del ticket se genera (alto calculado con el bloque nuevo), en 80 y en 58 mm
        foreach ([80, 58] as $ancho) {
            $this->caja->update(['ancho_ticket' => $ancho]);
            $pdf = $this->actingAs($this->admin)->get("/comprobantes/{$factura->id}/ticket");
            $pdf->assertOk();
            $this->assertStringContainsString('pdf', (string) $pdf->headers->get('content-type'));
        }

        $a4 = view('pdf.comprobante-a4', $this->datosA4($factura))->render();
        foreach (['Información de la retención', 'Operación sujeta a retención del IGV', 'Base de la retención', 'Porcentaje de retención', '3 %', 'S/ 97.50', 'MONTO NETO A PAGAR', 'S/ 3,152.50'] as $texto) {
            $this->assertStringContainsString($texto, $a4);
        }
        $this->assertStringNotContainsString('Información de la detracción', $a4);
        $this->assertStringNotContainsString('Comprobante de retención', $a4);

        // con el comprobante de retención anotado, el A4 lo muestra
        $factura->forceFill(['retencion_comprobante' => 'R001-55', 'retencion_fecha' => now()->toDateString()])->save();
        $a4 = view('pdf.comprobante-a4', $this->datosA4($factura->fresh()))->render();
        $this->assertStringContainsString('Comprobante de retención', $a4);
        $this->assertStringContainsString('R001-55', $a4);
    }

    public function test_credito_con_abono_imprime_el_saldo_sobre_el_neto(): void
    {
        $this->activarRetencion();
        // S/ 1000 → neto 970; deja 170 a cuenta → saldo 800 (no 830)
        $factura = $this->facturar($this->producto(1000.00), [
            'abono' => ['medio_pago_codigo' => 'efectivo', 'monto' => 170, 'referencia' => null],
        ]);

        $ticket = $this->actingAs($this->admin)->get("/comprobantes/{$factura->id}/ticket?formato=html")->assertOk();
        $ticket->assertSeeInOrder(['VENTA AL CRÉDITO', 'A CUENTA', 'S/ 170.00', 'SALDO POR PAGAR (sin la retención)', 'S/ 800.00'], false);
        $ticket->assertDontSee('830.00');

        $a4 = view('pdf.comprobante-a4', $this->datosA4($factura))->render();
        $this->assertStringContainsString('saldo S/ 800.00', $a4);
        $this->assertStringContainsString('Saldo: S/ 800.00', $a4);
        $this->assertStringNotContainsString('830.00', $a4);
    }

    public function test_sin_retencion_los_documentos_no_cambian(): void
    {
        // empresa sin la opción y un cliente marcado como agente: la factura no lleva nada de retención
        $factura = $this->facturar($this->producto(3250.00));
        $this->assertNull($factura->retencion_monto);

        $ticket = $this->actingAs($this->admin)->get("/comprobantes/{$factura->id}/ticket?formato=html")->assertOk();
        $a4 = view('pdf.comprobante-a4', $this->datosA4($factura))->render();

        foreach (['RETENCIÓN', 'retención', 'Retención', 'NETO A PAGAR', '>SALDO<'] as $texto) {
            $ticket->assertDontSee($texto, false);
        }
        foreach (['retención', 'Retención', 'NETO A PAGAR'] as $texto) {
            $this->assertStringNotContainsString($texto, strip_tags(preg_replace('#<style.*?</style>#s', '', $a4)));
        }
        $ticket->assertSee('VENTA AL CRÉDITO');

        // y con la opción encendida, la boleta al mismo cliente tampoco
        $this->activarRetencion();
        $this->actingAs($this->admin)->post('/pos/ventas', [
            'tipo_comprobante_codigo' => '03',
            'cliente_id' => $this->cliente->id,
            'es_credito' => false,
            'items' => [['presentacion_id' => $this->producto(1000.00)->presentaciones->first()->id, 'cantidad' => 1]],
            'pagos' => [['medio_pago_codigo' => 'efectivo', 'monto' => 1000, 'referencia' => null]],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');
        $boleta = Comprobante::where('empresa_id', $this->empresa->id)->where('tipo_comprobante_codigo', '03')->firstOrFail();
        $this->actingAs($this->admin)->get("/comprobantes/{$boleta->id}/ticket?formato=html")->assertOk()->assertDontSee('RETENCIÓN');
    }

    /** Las mismas variables que ComprobantePdfService::a4 entrega a la plantilla. */
    private function datosA4(Comprobante $comprobante): array
    {
        $comprobante->load(['detalles', 'pagos.medioPago', 'sucursal', 'comprobanteRef', 'cuentaPorCobrar.cobros.medioPago', 'sunat']);

        return [
            'comprobante' => $comprobante,
            'empresa' => $this->empresa,
            'numero' => "{$comprobante->serie}-".str_pad((string) $comprobante->correlativo, 6, '0', STR_PAD_LEFT),
            'logo' => null,
            'qr' => null,
            'hash' => null,
            'letras' => '',
            'moneda' => $comprobante->monedaCodigo(),
            'simbolo' => 'S/',
            'motivoNota' => null,
            'abono' => $comprobante->cuentaPorCobrar?->abonoInicial(),
            'detraccion' => app(ComprobantePdfService::class)->detraccion($comprobante),
            'retencion' => app(ComprobantePdfService::class)->retencion($comprobante),
        ];
    }
}
