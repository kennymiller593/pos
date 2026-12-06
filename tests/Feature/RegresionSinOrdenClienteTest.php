<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Comprobante;
use App\Models\Cotizacion;
use App\Models\Producto;
use App\Services\ComprobantePdfService;
use App\Services\SunatService;
use Greenter\Xml\Builder\InvoiceBuilder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreaEscenarioPos;
use Tests\Concerns\PreparaDolares;
use Tests\TestCase;

/**
 * El n.º de orden de compra del cliente es opcional: una empresa que no lo activó (todas las que ya estaban) debe
 * seguir exactamente igual, y una que lo activó pero vende sin escribirlo, también. Estos tests fijan ese comportamiento.
 */
class RegresionSinOrdenClienteTest extends TestCase
{
    use CreaEscenarioPos;
    use PreparaDolares;

    private Producto $producto;

    private Cliente $cliente;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->crearEscenarioBase();
        $this->prepararFacturacion();

        Http::preventStrayRequests();
        Http::fake();

        $this->producto = $this->crearProducto(precio: 100.00);
        $this->darStock($this->producto, 500, 40.00);
        $this->cliente = $this->clienteConRuc(limiteCredito: 5000);
        $this->abrirCaja(100);
    }

    private function activarOrden(bool $activo = true): void
    {
        $this->empresa->update(['orden_cliente_activo' => $activo]);
        $this->admin->unsetRelation('empresa');
    }

    private function items(): array
    {
        return [['presentacion_id' => $this->producto->presentaciones->first()->id, 'cantidad' => 1]];
    }

    private function pagos(): array
    {
        return [['medio_pago_codigo' => 'efectivo', 'monto' => 100.00, 'referencia' => null]];
    }

    private function vender(array $extra = []): TestResponse
    {
        return $this->actingAs($this->admin)->post('/pos/ventas', [
            'tipo_comprobante_codigo' => '00',
            'cliente_id' => null,
            'es_credito' => false,
            'items' => $this->items(),
            'pagos' => $this->pagos(),
            ...$extra,
        ]);
    }

    private function cotizar(array $extra = []): Cotizacion
    {
        $this->actingAs($this->admin)->post('/cotizaciones', [
            'cliente_id' => $this->cliente->id,
            'fecha_emision' => now()->toDateString(),
            'valida_hasta' => now()->addDays(7)->toDateString(),
            'tiempo_entrega' => null,
            'direccion_envio' => null,
            'es_credito' => false,
            'observaciones' => null,
            'items' => $this->items(),
            ...$extra,
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        return Cotizacion::where('empresa_id', $this->empresa->id)->orderByDesc('numero')->firstOrFail();
    }

    private function ultimo(string $tipo = '00'): Comprobante
    {
        return Comprobante::where('empresa_id', $this->empresa->id)->where('tipo_comprobante_codigo', $tipo)->orderByDesc('id')->firstOrFail();
    }

    private function xml(Comprobante $comprobante): string
    {
        return (new InvoiceBuilder)->build(app(SunatService::class)->construirInvoice($comprobante->fresh()));
    }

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

    public function test_xml_sin_orden_no_lleva_order_reference(): void
    {
        // factura al crédito con abono (la que más nodos lleva) y boleta al contado, en una empresa sin la opción
        $this->vender([
            'tipo_comprobante_codigo' => '01', 'cliente_id' => $this->cliente->id, 'es_credito' => true, 'pagos' => [],
            'abono' => ['medio_pago_codigo' => 'efectivo', 'monto' => 25.00, 'referencia' => null],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');
        $factura = $this->ultimo('01');
        $this->assertNull($this->enviador->ultimoInvoice->getCompra());

        $this->vender(['tipo_comprobante_codigo' => '03'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $boleta = $this->ultimo('03');
        $this->assertNull($this->enviador->ultimoInvoice->getCompra());

        foreach ([$factura, $boleta] as $comprobante) {
            $sinOrden = $this->xml($comprobante);
            $this->assertStringNotContainsString('OrderReference', $sinOrden);
            $this->assertNull(app(SunatService::class)->construirInvoice($comprobante->fresh())->getCompra());

            // la referencia: el MISMO comprobante con un n.º de orden. Lo único que cambia en el XML es el nodo
            // cac:OrderReference; quitándolo, el resto es idéntico byte a byte
            DB::table('comprobantes')->where('id', $comprobante->id)->update(['orden_compra_cliente' => '5100000889']);
            $conOrden = $this->xml($comprobante);
            $this->assertSame(1, substr_count($conOrden, '<cac:OrderReference>'));

            $sinElNodo = preg_replace('#\s*<cac:OrderReference>\s*<cbc:ID>5100000889</cbc:ID>\s*</cac:OrderReference>#', '', $conOrden, -1, $quitados);
            $this->assertSame(1, $quitados);
            $this->assertSame(
                preg_replace('/>\s+</', '><', $sinOrden),
                preg_replace('/>\s+</', '><', $sinElNodo),
            );

            // y de vuelta sin el dato, el XML es exactamente el del principio
            DB::table('comprobantes')->where('id', $comprobante->id)->update(['orden_compra_cliente' => null]);
            $this->assertSame($sinOrden, $this->xml($comprobante));

            // un valor que no cumple el formato (llegado por fuera del sistema) tampoco entra al XML
            DB::table('comprobantes')->where('id', $comprobante->id)->update(['orden_compra_cliente' => 'OC<1>&']);
            $this->assertSame($sinOrden, $this->xml($comprobante));
            DB::table('comprobantes')->where('id', $comprobante->id)->update(['orden_compra_cliente' => null]);
        }

        // con la opción encendida y el campo vacío, la factura sale igual que con la opción apagada
        $this->activarOrden();
        $normalizar = fn (string $xml) => preg_replace(['#<cbc:ID>F001-\d+</cbc:ID>#', '#<cbc:IssueTime>.*?</cbc:IssueTime>#'], '', $xml);

        $this->vender(['tipo_comprobante_codigo' => '01', 'cliente_id' => $this->cliente->id])->assertSessionHas('success');
        $apagadaEquivalente = $this->ultimo('01');
        $this->vender(['tipo_comprobante_codigo' => '01', 'cliente_id' => $this->cliente->id, 'orden_compra_cliente' => ''])->assertSessionHas('success');
        $vacia = $this->ultimo('01');
        $this->assertNotSame($apagadaEquivalente->id, $vacia->id);
        $this->assertSame($normalizar($this->xml($apagadaEquivalente)), $normalizar($this->xml($vacia)));
        $this->assertStringNotContainsString('OrderReference', $this->xml($vacia));
        $this->assertNull($this->enviador->ultimoInvoice->getCompra());

        Http::assertNothingSent();
    }

    public function test_la_firma_de_venta_duplicada_no_cambia(): void
    {
        // la firma de siempre: tipo, cliente, crédito, items, pagos, abono y pedido (ni un elemento más)
        $firmaDeSiempre = md5(json_encode(['00', null, false, $this->items(), $this->pagos(), null, null]));
        $firmaGuardada = fn (string $clave) => Cache::get("pos.venta.{$this->admin->id}.{$clave}")['firma'] ?? null;

        // empresa sin la opción, como el POS de hoy
        $clave = (string) Str::uuid();
        $this->vender(['clave' => $clave])->assertSessionHas('success', 'Venta NV01-000001 registrada por S/ 100.00.');
        $this->assertSame($firmaDeSiempre, $firmaGuardada($clave));
        $this->vender(['clave' => $clave])->assertSessionHas('success', 'La venta NV01-000001 por S/ 100.00 ya estaba registrada; no se repitió.');

        // sin la opción, un n.º de orden que llegue se ignora: ni cambia la firma ni deja de ser la misma venta
        $this->vender(['clave' => $clave, 'orden_compra_cliente' => '5100000889'])
            ->assertSessionHas('success', 'La venta NV01-000001 por S/ 100.00 ya estaba registrada; no se repitió.');
        $otra = (string) Str::uuid();
        $this->vender(['clave' => $otra, 'orden_compra_cliente' => '5100000889'])->assertSessionHas('success', 'Venta NV01-000002 registrada por S/ 100.00.');
        $this->assertSame($firmaDeSiempre, $firmaGuardada($otra));

        // con la opción encendida y el campo vacío (o sin enviarlo), la firma también es la de siempre
        $this->activarOrden();
        foreach ([[], ['orden_compra_cliente' => ''], ['orden_compra_cliente' => '   '], ['orden_compra_cliente' => null]] as $extra) {
            $clave = (string) Str::uuid();
            $this->vender(['clave' => $clave, ...$extra])->assertSessionHas('success');
            $this->assertSame($firmaDeSiempre, $firmaGuardada($clave));
        }

        // solo cuando viene escrito entra en la firma
        $clave = (string) Str::uuid();
        $this->vender(['clave' => $clave, 'orden_compra_cliente' => '5100000889'])->assertSessionHas('success');
        $this->assertNotSame($firmaDeSiempre, $firmaGuardada($clave));

        $this->assertSame(7, Comprobante::where('empresa_id', $this->empresa->id)->count());
    }

    public function test_venta_normal_deja_la_columna_vacia(): void
    {
        $this->assertFalse((bool) $this->empresa->fresh()->orden_cliente_activo);

        // nota de venta, boleta y factura, al contado y al crédito: como el POS de hoy
        $this->vender()->assertSessionHasNoErrors()->assertSessionHas('success', 'Venta NV01-000001 registrada por S/ 100.00.');
        $this->vender(['tipo_comprobante_codigo' => '03'])->assertSessionHas('success', 'Venta B001-000001 registrada por S/ 100.00.');
        $this->vender(['tipo_comprobante_codigo' => '01', 'cliente_id' => $this->cliente->id])->assertSessionHas('success', 'Venta F001-000001 registrada por S/ 100.00.');
        $this->vender(['tipo_comprobante_codigo' => '01', 'cliente_id' => $this->cliente->id, 'es_credito' => true, 'pagos' => []])->assertSessionHas('success');

        // con la opción encendida y sin escribir el número, igual
        $this->activarOrden();
        $this->vender()->assertSessionHasNoErrors()->assertSessionHas('success', 'Venta NV01-000002 registrada por S/ 100.00.');
        $this->vender(['tipo_comprobante_codigo' => '01', 'cliente_id' => $this->cliente->id])->assertSessionHas('success');

        $filas = DB::table('comprobantes')->where('empresa_id', $this->empresa->id)->get();
        $this->assertCount(6, $filas);
        foreach ($filas as $fila) {
            $this->assertNull($fila->orden_compra_cliente);
            // y nada de lo demás se movió: soles, sin detracción ni retención
            $this->assertSame('PEN', trim($fila->moneda));
            $this->assertEqualsWithDelta(1.0, (float) $fila->tipo_cambio, 0.00001);
            $this->assertEqualsWithDelta(100.00, (float) $fila->total, 0.001);
            $this->assertNull($fila->detraccion_codigo);
            $this->assertNull($fila->retencion_monto);
        }

        // la cotización tampoco guarda nada
        $this->activarOrden(false);
        $this->assertNull(DB::table('cotizaciones')->where('id', $this->cotizar()->id)->value('orden_compra_cliente'));

        Http::assertNothingSent();
    }

    public function test_props_del_pos_y_de_cotizaciones_sin_claves_nuevas(): void
    {
        $cotizacion = $this->cotizar();
        $this->vender()->assertSessionHas('success');

        $this->actingAs($this->admin)->get("/pos?cotizacion={$cotizacion->id}")->assertInertia(fn (Assert $p) => $p
            ->missing('ordenCliente')
            ->where('cotizacion', fn ($c) => $c['codigo'] === $cotizacion->codigo() && ! array_key_exists('orden_compra_cliente', collect($c)->all()))
            ->where('auth.user.empresa', fn ($e) => ! array_key_exists('orden_cliente_activo', collect($e)->all()))
            ->etc());
        $this->actingAs($this->admin)->get('/pos')->assertInertia(fn (Assert $p) => $p->missing('ordenCliente')->where('cotizacion', null)->etc());

        $this->actingAs($this->admin)->get('/cotizaciones/crear')->assertInertia(fn (Assert $p) => $p->missing('ordenCliente')->where('inicial', null)->etc());
        $this->actingAs($this->admin)->get("/cotizaciones/{$cotizacion->id}/editar")->assertInertia(fn (Assert $p) => $p
            ->missing('ordenCliente')->missing('inicial.orden_compra_cliente')->etc());
        $this->actingAs($this->admin)->get("/cotizaciones/crear?duplicar={$cotizacion->id}")->assertInertia(fn (Assert $p) => $p
            ->missing('ordenCliente')->missing('inicial.orden_compra_cliente')->etc());
        $this->actingAs($this->admin)->get('/cotizaciones')->assertInertia(fn (Assert $p) => $p
            ->where('cotizaciones.data', fn ($lista) => collect($lista)->isNotEmpty() && collect($lista)->every(fn ($fila) => ! array_key_exists('orden_compra_cliente', $fila)))
            ->etc());

        // Comprobantes: la columna viaja con el comprobante, vacía; el buscador sigue como siempre
        $this->actingAs($this->admin)->get('/comprobantes')->assertInertia(fn (Assert $p) => $p
            ->where('comprobantes.data', fn ($lista) => collect($lista)->isNotEmpty() && collect($lista)->every(fn ($fila) => $fila['orden_compra_cliente'] === null))
            ->etc());
        DB::table('comprobantes')->where('empresa_id', $this->empresa->id)->update(['orden_compra_cliente' => 'ZZ-77']);
        DB::enableQueryLog();
        $this->actingAs($this->admin)->get('/comprobantes?buscar=ZZ-77')->assertInertia(fn (Assert $p) => $p->has('comprobantes.data', 0)->etc());
        $this->actingAs($this->admin)->get('/comprobantes?buscar=ZZ')->assertInertia(fn (Assert $p) => $p->has('comprobantes.data', 0)->etc());
        $consultas = collect(DB::getQueryLog())->pluck('query')->implode("\n");
        DB::disableQueryLog();
        // sin la opción, ninguna consulta de la lista nombra la columna nueva
        $this->assertStringNotContainsString('orden_compra_cliente', $consultas);
        $this->assertStringNotContainsString('orden_cliente_activo', $consultas);

        // con la opción encendida aparece solo el interruptor de cada pantalla
        $this->activarOrden();
        $this->actingAs($this->admin)->get('/pos')->assertInertia(fn (Assert $p) => $p->where('ordenCliente', true)->etc());
        $this->actingAs($this->admin)->get('/cotizaciones/crear')->assertInertia(fn (Assert $p) => $p->where('ordenCliente', true)->etc());
        $this->actingAs($this->admin)->get('/comprobantes?buscar=ZZ-77')->assertInertia(fn (Assert $p) => $p->has('comprobantes.data', 1)->etc());

        Http::assertNothingSent();
    }

    public function test_pdf_y_ticket_sin_linea_nueva(): void
    {
        $revisar = function (Comprobante $comprobante) {
            $this->actingAs($this->admin)->get("/comprobantes/{$comprobante->id}/ticket?formato=html")->assertOk()
                ->assertSee('Condición: CONTADO', false)->assertDontSee('Orden de compra');
            $a4 = view('pdf.comprobante-a4', $this->datosA4($comprobante))->render();
            $this->assertStringContainsString('>Condición</td>', $a4);
            $this->assertStringNotContainsString('Orden de compra', $a4);
        };

        $this->vender()->assertSessionHas('success');
        $revisar($this->ultimo());
        $this->vender(['tipo_comprobante_codigo' => '01', 'cliente_id' => $this->cliente->id])->assertSessionHas('success');
        $revisar($this->ultimo('01'));

        $htmlCotizacion = fn (Cotizacion $c) => view('pdf.cotizacion', [
            'cotizacion' => $c->load(['empresa', 'detalles', 'sucursal', 'usuario']),
            'empresa' => $c->empresa,
            'logo' => null,
            'letras' => 'CIEN CON 00/100 SOLES',
        ])->render();
        $this->assertStringNotContainsString('Orden de compra', $htmlCotizacion($this->cotizar()));

        // con la opción encendida y sin número, tampoco
        $this->activarOrden();
        $this->vender(['tipo_comprobante_codigo' => '01', 'cliente_id' => $this->cliente->id])->assertSessionHas('success');
        $revisar($this->ultimo('01'));
        $this->assertStringNotContainsString('Orden de compra', $htmlCotizacion($this->cotizar()));

        Http::assertNothingSent();
    }
}
