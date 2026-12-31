<?php

namespace Tests\Feature;

use App\Models\Comprobante;
use App\Models\CuentaPorCobrar;
use App\Services\ComprobantePdfService;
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

    /** El HTML del A4, como lo arma el servicio de PDF. */
    private function a4(Comprobante $comprobante): string
    {
        $servicio = app(ComprobantePdfService::class);
        $comprobante = $comprobante->fresh()->load(['empresa', 'sucursal', 'detalles.series', 'pagos.medioPago', 'comprobanteRef', 'sunat', 'cuentaPorCobrar.cobros.medioPago']);
        $datos = (new \ReflectionMethod($servicio, 'datos'))->invoke($servicio, $comprobante, $comprobante->empresa->disenoPdf());

        return view('pdf.comprobante-a4', $datos)->render();
    }

    public function test_el_a4_muestra_la_informacion_del_credito_con_su_cuota(): void
    {
        // con fecha acordada: sale en cualquier comprobante al crédito
        $this->fiar(['fecha_vencimiento' => now()->addDays(60)->toDateString()])->assertSessionHas('success');
        $conFecha = $this->a4($this->ventas()->firstOrFail());

        $this->assertStringContainsString('Información del crédito', $conFecha);
        $this->assertStringContainsString('Monto neto pendiente de pago', $conFecha);
        $this->assertStringContainsString(now()->addDays(60)->format('d/m/Y'), $conFecha);

        // sin fecha: una nota de venta o boleta queda como antes, sin el bloque
        $this->fiar()->assertSessionHas('success');
        $sinFecha = $this->ventas()->whereNull('fecha_vencimiento')->firstOrFail();
        $this->assertStringNotContainsString('Información del crédito', $this->a4($sinFecha));

        // una factura sin fecha sí lo lleva, con los 30 días que se informan a SUNAT
        $sinFecha->forceFill(['tipo_comprobante_codigo' => '01'])->save();
        $factura = $this->a4($sinFecha);
        $this->assertStringContainsString('Información del crédito', $factura);
        $this->assertStringContainsString($sinFecha->fecha_emision->copy()->addDays(30)->format('d/m/Y'), $factura);
    }

    public function test_se_puede_corregir_la_fecha_de_pago_de_una_deuda_pendiente(): void
    {
        $this->fiar(['fecha_vencimiento' => now()->addDays(30)->toDateString()])->assertSessionHas('success');
        $venta = $this->ventas()->firstOrFail();
        $cuenta = CuentaPorCobrar::where('comprobante_id', $venta->id)->firstOrFail();
        $url = "/cuentas-por-cobrar/{$cuenta->id}/fecha-pago";

        // se corrige a 7 días
        $nueva = now()->addDays(7)->toDateString();
        $this->actingAs($this->admin)->from('/cuentas-por-cobrar')->put($url, ['fecha_vencimiento' => $nueva])->assertSessionHas('success');
        $this->assertSame($nueva, $venta->fresh()->fecha_vencimiento->toDateString());
        $this->assertDatabaseHas('auditoria', ['accion' => 'comprobante.fecha_pago', 'entidad_id' => $venta->id]);

        // no puede ser el mismo día de la venta ni antes
        $this->actingAs($this->admin)->from('/cuentas-por-cobrar')->put($url, ['fecha_vencimiento' => $venta->fecha_emision->toDateString()])->assertSessionHasErrors('fecha_vencimiento');
        $this->assertSame($nueva, $venta->fresh()->fecha_vencimiento->toDateString());

        // vacía: la deuda queda sin fecha
        $this->actingAs($this->admin)->from('/cuentas-por-cobrar')->put($url, ['fecha_vencimiento' => null])->assertSessionHas('success');
        $this->assertNull($venta->fresh()->fecha_vencimiento);

        // una deuda ya pagada no se toca
        $cuenta->forceFill(['estado' => 'pagado', 'monto_pagado' => $cuenta->monto_total])->save();
        $this->actingAs($this->admin)->from('/cuentas-por-cobrar')->put($url, ['fecha_vencimiento' => $nueva])->assertSessionHas('error');
        $this->assertNull($venta->fresh()->fecha_vencimiento);
    }
}
