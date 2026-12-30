<?php

namespace Tests\Feature;

use App\Models\Comprobante;
use App\Models\CuentaPorCobrar;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreaEscenarioPos;
use Tests\TestCase;

/** Fecha de pago acordada al vender al crédito: opcional, sale en el comprobante y marca las deudas vencidas. */
class FechaPagoCreditoTest extends TestCase
{
    use CreaEscenarioPos;

    private $producto;

    private $cliente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenarioBase();
        $this->producto = $this->crearProducto(precio: 30.00);
        $this->darStock($this->producto, 50, 20.00);
        $this->abrirCaja(100);
        $this->cliente = $this->crearCliente(limiteCredito: 1000);
    }

    /** Las ventas de este test (la base de pruebas puede traer otras). */
    private function ventas()
    {
        return Comprobante::where('cliente_id', $this->cliente->id);
    }

    private function fiar(array $extra = [], bool $credito = true)
    {
        return $this->actingAs($this->admin)->from('/pos')->post('/pos/ventas', [
            'tipo_comprobante_codigo' => '00',
            'cliente_id' => $this->cliente->id,
            'es_credito' => $credito,
            'items' => [['presentacion_id' => $this->producto->presentaciones->first()->id, 'cantidad' => 1]],
            'pagos' => $credito ? [] : [['medio_pago_codigo' => 'efectivo', 'monto' => 30]],
            ...$extra,
        ]);
    }

    public function test_sin_fecha_la_venta_al_credito_queda_como_siempre(): void
    {
        $this->fiar()->assertSessionHas('success');

        $this->assertNull($this->ventas()->firstOrFail()->fecha_vencimiento);
    }

    public function test_guarda_la_fecha_de_pago_acordada_y_sale_en_el_ticket(): void
    {
        $fecha = now()->addDays(15)->toDateString();

        $this->fiar(['fecha_vencimiento' => $fecha])->assertSessionHas('success');

        $comprobante = $this->ventas()->firstOrFail();
        $this->assertSame($fecha, $comprobante->fecha_vencimiento->toDateString());

        $this->actingAs($this->admin)->get("/comprobantes/{$comprobante->id}/ticket?formato=html")
            ->assertOk()
            ->assertSee('Pagar hasta el '.now()->addDays(15)->format('d/m/Y'));
    }

    public function test_rechaza_una_fecha_pasada_o_mal_escrita(): void
    {
        $this->fiar(['fecha_vencimiento' => now()->subDay()->toDateString()])->assertSessionHasErrors('fecha_vencimiento');
        // el mismo día tampoco: SUNAT rechaza una cuota que no venza después de la emisión
        $this->fiar(['fecha_vencimiento' => now()->toDateString()])->assertSessionHasErrors('fecha_vencimiento');
        $this->fiar(['fecha_vencimiento' => 'mañana'])->assertSessionHasErrors('fecha_vencimiento');
        $this->fiar(['fecha_vencimiento' => now()->addYears(6)->toDateString()])->assertSessionHasErrors('fecha_vencimiento');

        $this->assertSame(0, $this->ventas()->count());
    }

    public function test_al_contado_la_fecha_no_se_guarda(): void
    {
        $this->fiar(['fecha_vencimiento' => now()->addDays(7)->toDateString()], credito: false)->assertSessionHas('success');

        $this->assertNull($this->ventas()->firstOrFail()->fecha_vencimiento);
    }

    public function test_cuentas_por_cobrar_ordena_por_vencimiento_y_cuenta_las_vencidas(): void
    {
        $this->fiar()->assertSessionHas('success'); // sin fecha
        $this->fiar(['fecha_vencimiento' => now()->addDays(30)->toDateString()])->assertSessionHas('success');
        $this->fiar(['fecha_vencimiento' => now()->addDays(7)->toDateString()])->assertSessionHas('success');
        $this->fiar(['fecha_vencimiento' => now()->addDays(3)->toDateString()])->assertSessionHas('success');
        // vence hoy: aún no está vencida
        $this->ventas()->whereDate('fecha_vencimiento', now()->addDays(3)->toDateString())->firstOrFail()->forceFill(['fecha_vencimiento' => now()->toDateString()])->save();

        // una de las deudas venció ayer (la fecha no se puede fiar al pasado: se mueve a mano)
        $vencida = $this->ventas()->whereDate('fecha_vencimiento', now()->addDays(30)->toDateString())->firstOrFail();
        $vencida->forceFill(['fecha_vencimiento' => now()->subDay()->toDateString()])->save();

        $this->actingAs($this->admin)->get('/cuentas-por-cobrar')
            ->assertInertia(fn (Assert $p) => $p
                ->where('resumen.vencidas', 1)
                ->where('resumen.cuentas_pendientes', 4)
                ->where('cuentas.data.0.comprobante.id', $vencida->id)
                ->where('cuentas.data.1.comprobante.fecha_vencimiento', fn ($f) => str_starts_with((string) $f, now()->toDateString()))
                ->where('cuentas.data.3.comprobante.fecha_vencimiento', null));

        $this->actingAs($this->admin)->get('/cuentas-por-cobrar?estado=vencida')
            ->assertInertia(fn (Assert $p) => $p->has('cuentas.data', 1)->where('cuentas.data.0.comprobante.id', $vencida->id));

        // pagada deja de contar como vencida
        $cuenta = CuentaPorCobrar::where('comprobante_id', $vencida->id)->firstOrFail();
        $this->actingAs($this->admin)->post("/cuentas-por-cobrar/{$cuenta->id}/cobrar", ['monto' => 30, 'medio_pago_codigo' => 'efectivo'])
            ->assertSessionHas('success');

        $this->actingAs($this->admin)->get('/cuentas-por-cobrar')
            ->assertInertia(fn (Assert $p) => $p->where('resumen.vencidas', 0));
    }

    public function test_la_campanita_avisa_de_las_deudas_vencidas(): void
    {
        $this->fiar(['fecha_vencimiento' => now()->addDays(7)->toDateString()])->assertSessionHas('success');

        $porCobrar = fn () => collect($this->actingAs($this->admin)->getJson('/notificaciones')->json('items') ?? [])->firstWhere('clave', 'por_cobrar');

        $this->assertStringNotContainsString('vencida', $porCobrar()['detalle']);

        $this->ventas()->firstOrFail()->forceFill(['fecha_vencimiento' => now()->subDays(2)->toDateString()])->save();

        $this->assertStringContainsString('(1 vencida)', $porCobrar()['detalle']);
    }
}
