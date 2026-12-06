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
 * Detracciones en pantallas y documentos: el permiso de ajustarla solo se lista en empresas con la opción, y el
 * ticket y el A4 imprimen el bloque "Información de la detracción" y el neto solo en las facturas que la llevan.
 */
class DetraccionPantallasTest extends TestCase
{
    use CreaEscenarioPos;
    use PreparaDolares;

    private const CUENTA = '00-741-123456';

    private const DESCRIPCION_PERMISO = 'Cambiar o quitar la detracción de una factura al cobrar';

    private Cliente $cliente;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->crearEscenarioBase();
        $this->prepararFacturacion();

        Http::preventStrayRequests();
        Http::fake();

        $this->cliente = $this->clienteConRuc(limiteCredito: 20000);
        $this->abrirCaja(100);
    }

    private function activarDetraccion(bool $activo = true): void
    {
        $this->empresa->update(['detraccion_activo' => $activo, 'detraccion_cuenta_bn' => $activo ? self::CUENTA : null]);
        $this->admin->unsetRelation('empresa');
    }

    private function producto(float $precio, ?string $codigo = null, ?float $porcentaje = null): Producto
    {
        $producto = $this->crearProducto($precio, ['detraccion_codigo' => $codigo, 'detraccion_porcentaje' => $porcentaje]);
        $this->darStock($producto, 50, 1.00);

        return $producto;
    }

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

    public function test_el_permiso_de_detraccion_solo_se_lista_con_la_opcion(): void
    {
        // sin la opción: ningún rol lo muestra en Usuarios, aunque el permiso se siga evaluando igual
        $sin = $this->permisosEnPantalla();
        foreach ($sin as $rol => $lista) {
            $this->assertNotContains(self::DESCRIPCION_PERMISO, $lista, "El rol {$rol} no debe listar el permiso sin la opción");
            $this->assertSame(array_values($lista), $lista, 'La lista de permisos debe llegar como arreglo, no como objeto');
        }
        $this->assertContains('Cambiar el precio de lista en una venta', $sin['cajero']);
        $this->assertTrue(Permisos::tiene('cajero', 'pos.detraccion'));
        $this->assertTrue($this->admin->can('pos.detraccion'));

        // con la opción: lo ven los roles que lo tienen (admin y cajero), no los demás
        $this->activarDetraccion();
        $con = $this->permisosEnPantalla();
        $this->assertContains(self::DESCRIPCION_PERMISO, $con['admin']);
        $this->assertContains(self::DESCRIPCION_PERMISO, $con['cajero']);
        $this->assertNotContains(self::DESCRIPCION_PERMISO, $con['vendedor']);
        $this->assertNotContains(self::DESCRIPCION_PERMISO, $con['almacenero']);

        // lo único que cambia entre una pantalla y otra es ese permiso
        foreach ($con as $rol => $lista) {
            $this->assertSame($sin[$rol], array_values(array_diff($lista, [self::DESCRIPCION_PERMISO])));
        }
    }

    public function test_ticket_y_a4_imprimen_la_detraccion_y_el_neto(): void
    {
        $this->activarDetraccion();
        // S/ 3250 al 12 %: detracción de S/ 390, el cliente queda debiendo S/ 2860
        $factura = $this->facturar($this->producto(3250.00, '022', 12));
        $this->assertSame('022', $factura->detraccion_codigo);

        $ticket = $this->actingAs($this->admin)->get("/comprobantes/{$factura->id}/ticket?formato=html")->assertOk();
        $ticket->assertSeeInOrder([
            'TOTAL',
            'S/ 3,250.00',
            'INFORMACIÓN DE LA DETRACCIÓN',
            'Operación sujeta al Sistema de Pago de Obligaciones Tributarias con el Gobierno Central',
            '022 Otros servicios empresariales',
            '001 Depósito en cuenta',
            self::CUENTA,
            // porcentaje y monto en una sola fila
            'Detracción (12 %)',
            'S/ 390.00',
            'MONTO NETO A PAGAR',
            'S/ 2,860.00',
            'VENTA AL CRÉDITO',
            'SALDO POR PAGAR (sin la detracción)',
            'S/ 2,860.00',
        ], false);
        // en soles no hace falta aclarar la moneda del depósito
        $ticket->assertDontSee('se deposita en soles');

        $a4 = view('pdf.comprobante-a4', $this->datosA4($factura))->render();
        foreach (['Información de la detracción', '022 Otros servicios empresariales', '001 Depósito en cuenta', 'Cta. detracciones (Banco de la Nación)', self::CUENTA, '12 %', 'S/ 390.00', 'MONTO NETO A PAGAR', 'S/ 2,860.00'] as $texto) {
            $this->assertStringContainsString($texto, $a4);
        }
        $this->assertStringNotContainsString('(en soles)', $a4);

        // con la constancia registrada, el A4 la muestra
        $factura->forceFill(['detraccion_constancia' => '987654321', 'detraccion_fecha_pago' => now()->toDateString()])->save();
        $a4 = view('pdf.comprobante-a4', $this->datosA4($factura->fresh()))->render();
        $this->assertStringContainsString('Constancia de depósito', $a4);
        $this->assertStringContainsString('987654321', $a4);
    }

    public function test_credito_con_abono_imprime_el_saldo_sobre_el_neto(): void
    {
        $this->activarDetraccion();
        // S/ 3250 al 12 % → neto 2860; deja 860 a cuenta → saldo 2000 (no 2390)
        $factura = $this->facturar($this->producto(3250.00, '022', 12), [
            'abono' => ['medio_pago_codigo' => 'efectivo', 'monto' => 860, 'referencia' => null],
        ]);

        $ticket = $this->actingAs($this->admin)->get("/comprobantes/{$factura->id}/ticket?formato=html")->assertOk();
        $ticket->assertSeeInOrder(['VENTA AL CRÉDITO', 'A CUENTA', 'S/ 860.00', 'SALDO POR PAGAR (sin la detracción)', 'S/ 2,000.00'], false);
        $ticket->assertDontSee('2,390.00');

        $a4 = view('pdf.comprobante-a4', $this->datosA4($factura))->render();
        $this->assertStringContainsString('saldo S/ 2,000.00', $a4);
        $this->assertStringContainsString('Saldo: S/ 2,000.00', $a4);
        $this->assertStringNotContainsString('2,390.00', $a4);
    }

    public function test_sin_detraccion_los_documentos_no_cambian(): void
    {
        // empresa sin la opción y un producto que tiene código: la factura no lleva nada de detracción
        $factura = $this->facturar($this->producto(3250.00, '022', 12));
        $this->assertNull($factura->detraccion_codigo);

        $ticket = $this->actingAs($this->admin)->get("/comprobantes/{$factura->id}/ticket?formato=html")->assertOk();
        $a4 = view('pdf.comprobante-a4', $this->datosA4($factura))->render();

        foreach (['DETRACCIÓN', 'detracción', 'NETO A PAGAR', 'Banco de la Nación', '>SALDO<'] as $texto) {
            $ticket->assertDontSee($texto, false);
        }
        foreach (['detracción', 'NETO A PAGAR', 'Banco de la Nación'] as $texto) {
            $this->assertStringNotContainsString($texto, strip_tags(preg_replace('#<style.*?</style>#s', '', $a4)));
        }
        $ticket->assertSee('VENTA AL CRÉDITO');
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
        ];
    }
}
