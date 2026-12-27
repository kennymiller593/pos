<?php

namespace Tests\Feature;

use App\Jobs\EnviarOrdenCompraPorCorreo;
use App\Mail\OrdenCompraEnviada;
use App\Models\CapaCosto;
use App\Models\Compra;
use App\Models\CompraDetalle;
use App\Models\CuentaPorPagar;
use App\Models\Empresa;
use App\Models\MovimientoInventario;
use App\Models\OrdenCompra;
use App\Models\PagoProveedor;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\Rol;
use App\Models\Rubro;
use App\Models\Sucursal;
use App\Models\TipoCambio;
use App\Models\Usuario;
use App\Services\OrdenCompraService;
use App\Services\SuscripcionService;
use App\Support\DisenoComprobante;
use Barryvdh\Snappy\PdfWrapper;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreaEscenarioPos;
use Tests\TestCase;

/** Órdenes de compra (OC) y de servicio (OS) a proveedores (SQL 058, opción de la empresa). */
class OrdenCompraTest extends TestCase
{
    use CreaEscenarioPos;

    private Proveedor $proveedor;

    private Producto $producto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenarioBase();
        $this->empresa->update(['ordenes_compra_activo' => true]);

        $this->proveedor = Proveedor::create([
            'empresa_id' => $this->empresa->id,
            'razon_social' => 'Importaciones Andinas SAC',
            'ruc' => '20100000002',
            'contacto' => 'César Oliveros',
            'direccion' => 'Av. Argentina 1234 - Lima',
            'email' => 'ventas@andinas.test',
        ]);
        $this->producto = $this->crearProducto(precio: 80.00, atributos: ['nombre' => 'Bomba de mochila 20 L']);

        // el tipo de cambio de hoy (así ninguna pantalla sale a pedirlo a la API)
        TipoCambio::updateOrCreate(['fecha' => now()->toDateString()], ['compra' => 3.79, 'venta' => 3.80]);
    }

    /** Apaga la opción (el usuario del test guarda su empresa en memoria: se vuelve a leer). */
    private function apagarOrdenes(): void
    {
        $this->empresa->update(['ordenes_compra_activo' => false]);
        $this->admin->unsetRelation('empresa');
    }

    private function payload(array $items, array $extra = []): array
    {
        return [
            'tipo' => 'compra',
            'proveedor_id' => $this->proveedor->id,
            'fecha_emision' => now()->toDateString(),
            'fecha_entrega' => now()->addDays(5)->toDateString(),
            'moneda' => 'PEN',
            'tipo_cambio' => null,
            'igv_modo' => 'mas_igv',
            'atencion' => 'César Oliveros',
            'referencia_proveedor' => 'QUO-24701786-K2N3Z1-0',
            'facturar_a' => 'Mi empresa SAC · RUC 20123456789',
            'enviar_a' => 'Jr. Lamas 123',
            'contacto_recepcion' => 'Ana 999888777',
            'condicion_pago' => 'Crédito 30 días',
            'observaciones' => 'Entregar con guía.',
            'items' => $items,
            ...$extra,
        ];
    }

    private function emitir(array $items, array $extra = [], ?Usuario $usuario = null): OrdenCompra
    {
        $this->actingAs($usuario ?? $this->admin)
            ->post('/ordenes-compra', $this->payload($items, $extra))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('ordenes-compra.index'))
            ->assertSessionHas('success');

        return OrdenCompra::where('empresa_id', $this->empresa->id)->orderByDesc('id')->firstOrFail();
    }

    private function lineaProducto(float $cantidad = 10, float $precio = 10): array
    {
        return ['presentacion_id' => $this->producto->presentaciones->first()->id, 'cantidad' => $cantidad, 'precio_unitario' => $precio, 'codigo_proveedor' => 'P-77'];
    }

    private function lineaLibre(string $texto = 'Boquilla regulable de latón', float $cantidad = 4, float $precio = 2.5): array
    {
        return ['descripcion' => $texto, 'codigo_proveedor' => 'IM-1020', 'unidad' => 'UND', 'cantidad' => $cantidad, 'precio_unitario' => $precio];
    }

    /** Orden en dólares, más IGV, con una línea del catálogo (10 × US$ 10) y una libre (4 × US$ 2.50). */
    private function ordenEnDolares(): OrdenCompra
    {
        return $this->emitir([$this->lineaProducto(), $this->lineaLibre()], ['moneda' => 'USD', 'tipo_cambio' => 3.70]);
    }

    private function convertir(OrdenCompra $orden, array $items, array $extra = [])
    {
        return $this->actingAs($this->admin)->post('/compras', [
            'proveedor_id' => $this->proveedor->id,
            'orden_compra_id' => $orden->id,
            'tipo_cambio' => 3.80,
            'tipo_comprobante_codigo' => '01',
            'serie_numero' => 'F001-'.random_int(100000, 999999),
            'fecha' => now()->toDateString(),
            'es_credito' => true,
            'fecha_vencimiento' => now()->addDays(30)->toDateString(),
            'items' => $items,
            ...$extra,
        ]);
    }

    public function test_numera_por_tipo_y_anio(): void
    {
        $anio = now()->year;
        $a = $this->emitir([$this->lineaProducto()]);
        $b = $this->emitir([$this->lineaProducto()]);
        $s = $this->emitir([$this->lineaLibre('Mantenimiento de bomba')], ['tipo' => 'servicio']);
        $viejo = $this->emitir([$this->lineaProducto()], ['fecha_emision' => ($anio - 1).'-12-20', 'fecha_entrega' => null]);

        $this->assertSame("OC-{$anio}-0001", $a->codigo());
        $this->assertSame("OC-{$anio}-0002", $b->codigo());
        $this->assertSame("OS-{$anio}-0001", $s->codigo());
        $this->assertSame('OC-'.($anio - 1).'-0001', $viejo->codigo());
        $this->assertSame('Orden de servicio', $s->titulo());

        // buscar por el código completo trae esa orden y no las de otro tipo o año con el mismo número
        $this->actingAs($this->admin)->get("/ordenes-compra?buscar=OS-{$anio}-0001")
            ->assertInertia(fn (Assert $p) => $p->has('ordenes.data', 1)->where('ordenes.data.0.codigo', "OS-{$anio}-0001"));
        $this->actingAs($this->admin)->get('/ordenes-compra?buscar=oc 1')
            ->assertInertia(fn (Assert $p) => $p->has('ordenes.data', 2));
        $this->actingAs($this->admin)->get('/ordenes-compra?buscar=Andinas')
            ->assertInertia(fn (Assert $p) => $p->has('ordenes.data', 4));
    }

    public function test_orden_no_toca_stock_caja_ni_deuda(): void
    {
        $this->darStock($this->producto, 3, 50);
        $apertura = $this->abrirCaja(100);

        $orden = $this->emitir([$this->lineaProducto()]);

        $this->assertSame('emitida', $orden->estado);
        $this->assertEqualsWithDelta(3, $this->stockDe($this->producto), 0.001);
        $this->assertSame(0, Compra::where('empresa_id', $this->empresa->id)->count());
        $this->assertSame(0, CuentaPorPagar::where('empresa_id', $this->empresa->id)->count());
        $this->assertSame(0, PagoProveedor::where('apertura_id', $apertura->id)->count());
        $this->assertSame(0, MovimientoInventario::where('producto_id', $this->producto->id)->count());
        $this->assertSame(1, CapaCosto::where('producto_id', $this->producto->id)->count());
    }

    public function test_orden_de_servicio_con_lineas_sin_producto(): void
    {
        $orden = $this->emitir([
            ['descripcion' => 'Instalación de fibra óptica 2 km', 'codigo_proveedor' => 'SRV-01', 'unidad' => 'SERV', 'cantidad' => 1, 'precio_unitario' => 1500],
            $this->lineaProducto(2, 10),
        ], ['tipo' => 'servicio', 'moneda' => 'PEN']);

        $orden->load('detalles');
        $this->assertSame('servicio', $orden->tipo);
        $this->assertNull($orden->detalles[0]->producto_id);
        $this->assertNull($orden->detalles[0]->presentacion_id);
        $this->assertSame('Instalación de fibra óptica 2 km', $orden->detalles[0]->descripcion);
        $this->assertSame('SRV-01', $orden->detalles[0]->codigo_proveedor);
        $this->assertSame('SERV', $orden->detalles[0]->unidad);
        // la de catálogo toma el nombre del producto si no se escribe otro
        $this->assertSame($this->producto->id, $orden->detalles[1]->producto_id);
        $this->assertSame('Bomba de mochila 20 L', $orden->detalles[1]->descripcion);
        // foto del proveedor
        $this->assertSame('20100000002', $orden->proveedor_ruc);
        $this->assertSame('Av. Argentina 1234 - Lima', $orden->proveedor_direccion);

        // una línea libre sin descripción no se acepta
        $this->actingAs($this->admin)->post('/ordenes-compra', $this->payload([['cantidad' => 1, 'precio_unitario' => 5]]))
            ->assertSessionHasErrors('items.0.descripcion');
    }

    public function test_calcula_subtotal_igv_total_en_los_tres_modos(): void
    {
        $items = [['cantidad' => 2, 'precio_unitario' => 100], ['cantidad' => 3, 'precio_unitario' => 33.33]];

        $mas = OrdenCompraService::calcular($items, 'mas_igv');
        $this->assertSame([200.0, 99.99], $mas['lineas']);
        $this->assertEqualsWithDelta(299.99, $mas['subtotal'], 0.001);
        $this->assertEqualsWithDelta(54.00, $mas['igv'], 0.001);
        $this->assertEqualsWithDelta(353.99, $mas['total'], 0.001);

        $incluido = OrdenCompraService::calcular($items, 'incluido');
        $this->assertEqualsWithDelta(254.23, $incluido['subtotal'], 0.001);
        $this->assertEqualsWithDelta(45.76, $incluido['igv'], 0.001);
        $this->assertEqualsWithDelta(299.99, $incluido['total'], 0.001);

        $sin = OrdenCompraService::calcular($items, 'sin_igv');
        $this->assertEqualsWithDelta(299.99, $sin['subtotal'], 0.001);
        $this->assertEqualsWithDelta(0, $sin['igv'], 0.001);
        $this->assertEqualsWithDelta(299.99, $sin['total'], 0.001);

        // y lo mismo queda guardado en la orden
        $orden = $this->emitir([$this->lineaLibre('A', 2, 100), $this->lineaLibre('B', 3, 33.33)], ['igv_modo' => 'incluido']);
        $this->assertEqualsWithDelta(254.23, (float) $orden->subtotal, 0.001);
        $this->assertEqualsWithDelta(45.76, (float) $orden->igv, 0.001);
        $this->assertEqualsWithDelta(299.99, (float) $orden->total, 0.001);
        $this->assertEqualsWithDelta(99.99, (float) $orden->detalles()->where('orden', 1)->value('total'), 0.001);
    }

    public function test_editar_solo_emitida(): void
    {
        $orden = $this->emitir([$this->lineaProducto()]);
        $numero = $orden->numero;

        $this->actingAs($this->admin)->get("/ordenes-compra/{$orden->id}/editar")->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('OrdenesCompra/Formulario')->where('orden.codigo', $orden->codigo())->has('inicial.items', 1));

        $this->actingAs($this->admin)->put("/ordenes-compra/{$orden->id}", $this->payload([$this->lineaProducto(5, 12), $this->lineaLibre()], ['tipo' => 'servicio']))
            ->assertRedirect(route('ordenes-compra.index'))->assertSessionHas('success');
        $orden->refresh();
        $this->assertSame($numero, $orden->numero);
        $this->assertSame('compra', $orden->tipo, 'El tipo no cambia al editar');
        $this->assertSame(2, $orden->detalles()->count());
        $this->assertEqualsWithDelta(70.00, (float) $orden->subtotal, 0.001);

        $this->actingAs($this->admin)->post("/ordenes-compra/{$orden->id}/anular")->assertSessionHas('success');

        $this->actingAs($this->admin)->get("/ordenes-compra/{$orden->id}/editar")->assertRedirect(route('ordenes-compra.index'))->assertSessionHas('error');
        $this->actingAs($this->admin)->put("/ordenes-compra/{$orden->id}", $this->payload([$this->lineaProducto(1, 1)]))->assertSessionHas('error');
        $this->assertSame(2, $orden->detalles()->count());
    }

    public function test_convertir_precarga_costos_con_igv_y_tipo_de_cambio(): void
    {
        $orden = $this->ordenEnDolares();

        $this->actingAs($this->admin)->get("/compras/crear?orden={$orden->id}")->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Compras/Crear')
                ->where('orden.codigo', $orden->codigo())
                ->where('orden.moneda', 'USD')
                // se propone el tipo de cambio de hoy (la orden se emitió a 3.70)
                ->where('orden.tipo_cambio', 3.8)
                ->where('orden.tipo_cambio_orden', 3.7)
                ->where('orden.proveedor.id', $this->proveedor->id)
                ->has('orden.lineas', 2)
                ->where('orden.lineas.0.presentacion_id', $this->producto->presentaciones->first()->id)
                // US$ 10 + IGV = 11.80 × 3.80 = S/ 44.84
                ->where('orden.lineas.0.costo_propuesto', 44.84)
                ->where('orden.lineas.1.presentacion_id', null)
                // US$ 2.50 + IGV = 2.95 × 3.80 = S/ 11.21
                ->where('orden.lineas.1.costo_propuesto', 11.21));

        // con IGV incluido y en soles el costo es el precio tal cual
        $this->assertSame(25.0, OrdenCompraService::costoPropuesto(25, 'incluido', 'PEN', 1));
        $this->assertSame(29.5, OrdenCompraService::costoPropuesto(25, 'mas_igv', 'PEN', 1));
        $this->assertSame(25.0, OrdenCompraService::costoPropuesto(25, 'sin_igv', 'PEN', 3.8));
    }

    public function test_convertir_crea_la_compra_en_soles_y_marca_la_orden(): void
    {
        $orden = $this->ordenEnDolares();
        $servicio = $this->crearProducto(precio: 1, atributos: ['nombre' => 'Boquillas varias', 'controla_stock' => false]);

        // llegaron 5 de las 10 bombas; la línea libre se enlaza a un producto sin stock
        $this->convertir($orden, [
            ['presentacion_id' => $this->producto->presentaciones->first()->id, 'cantidad' => 5, 'costo_unitario' => 44.84, 'descripcion' => 'Bomba de mochila 20 L'],
            ['presentacion_id' => $servicio->presentaciones->first()->id, 'cantidad' => 4, 'costo_unitario' => 11.21, 'descripcion' => 'Boquilla regulable de latón'],
        ])->assertSessionHasNoErrors()->assertSessionHas('success', fn ($m) => str_contains($m, "La orden {$orden->codigo()} quedó convertida"));

        $compra = Compra::where('empresa_id', $this->empresa->id)->firstOrFail();
        $fila = DB::table('compras')->where('id', $compra->id)->first();
        // todo en soles: 5 × 44.84 + 4 × 11.21 = 224.20 + 44.84 = 269.04
        $this->assertEqualsWithDelta(269.04, (float) $fila->total, 0.001);
        $this->assertSame($orden->id, $fila->orden_compra_id);
        $this->assertSame('USD', trim($fila->moneda));
        $this->assertEqualsWithDelta(3.80, (float) $fila->tipo_cambio, 0.0001);
        $this->assertEqualsWithDelta(70.80, (float) $fila->total_origen, 0.001);

        // deuda en soles por el total
        $this->assertEqualsWithDelta(269.04, (float) CuentaPorPagar::where('compra_id', $compra->id)->value('monto_total'), 0.001);
        // inventario: 5 unidades con costo 44.84; el producto sin stock no genera capa
        $this->assertEqualsWithDelta(5, $this->stockDe($this->producto), 0.001);
        $this->assertSame([44.84], CapaCosto::where('producto_id', $this->producto->id)->pluck('costo_unitario')->map(fn ($c) => (float) $c)->all());
        $this->assertSame(0, CapaCosto::where('producto_id', $servicio->id)->count());
        // el texto de la orden se conserva en la compra
        $this->assertSame(['Bomba de mochila 20 L', 'Boquilla regulable de latón'], CompraDetalle::where('compra_id', $compra->id)->orderBy('total', 'desc')->pluck('descripcion')->all());

        $this->assertSame('convertida', $orden->fresh()->estado);
        $this->assertSame($compra->id, $orden->fresh()->compra?->id);
    }

    public function test_linea_sin_producto_no_se_convierte_sin_enlazar(): void
    {
        $orden = $this->ordenEnDolares();

        $this->convertir($orden, [
            ['presentacion_id' => $this->producto->presentaciones->first()->id, 'cantidad' => 10, 'costo_unitario' => 44.84],
            ['presentacion_id' => null, 'cantidad' => 4, 'costo_unitario' => 11.21, 'descripcion' => 'Boquilla regulable de latón'],
        ])->assertSessionHasErrors(['items.1.presentacion_id' => 'Enlaza cada línea de la orden a un producto de tu catálogo o quítala.']);

        $this->assertSame(0, Compra::where('empresa_id', $this->empresa->id)->count());
        $this->assertSame('emitida', $orden->fresh()->estado);
    }

    public function test_no_se_convierte_dos_veces(): void
    {
        $orden = $this->emitir([$this->lineaProducto()]);
        $items = [['presentacion_id' => $this->producto->presentaciones->first()->id, 'cantidad' => 10, 'costo_unitario' => 11.80]];

        $this->convertir($orden, $items)->assertSessionHas('success');
        $this->convertir($orden, $items)->assertSessionHas('error', 'Esa orden ya se convirtió en compra o se anuló.');

        $this->assertSame(1, Compra::where('empresa_id', $this->empresa->id)->count());
        $this->assertEqualsWithDelta(10, $this->stockDe($this->producto), 0.001);
        // tampoco se puede volver a abrir la pantalla de convertir
        $this->actingAs($this->admin)->get("/compras/crear?orden={$orden->id}")->assertRedirect(route('ordenes-compra.index'))->assertSessionHas('error');
        // la compra en soles de una orden en soles: moneda PEN, tipo de cambio 1, sin total de origen
        $fila = DB::table('compras')->where('orden_compra_id', $orden->id)->first();
        $this->assertSame('PEN', trim($fila->moneda));
        $this->assertEqualsWithDelta(1, (float) $fila->tipo_cambio, 0.0001);
        $this->assertNull($fila->total_origen);
    }

    public function test_anular_la_compra_reabre_la_orden(): void
    {
        $orden = $this->emitir([$this->lineaProducto()]);
        $items = [['presentacion_id' => $this->producto->presentaciones->first()->id, 'cantidad' => 10, 'costo_unitario' => 11.80]];
        $this->convertir($orden, $items)->assertSessionHas('success');
        $compra = Compra::where('orden_compra_id', $orden->id)->firstOrFail();

        $this->actingAs($this->admin)->post("/compras/{$compra->id}/anular", ['motivo' => 'Factura equivocada'])->assertSessionHas('success');

        $this->assertSame('emitida', $orden->fresh()->estado);
        $this->assertEqualsWithDelta(0, $this->stockDe($this->producto), 0.001);

        // se puede convertir de nuevo
        $this->convertir($orden, $items)->assertSessionHas('success');
        $this->assertSame('convertida', $orden->fresh()->estado);
        $this->assertSame(2, Compra::where('orden_compra_id', $orden->id)->count());
    }

    public function test_anular_la_orden(): void
    {
        $orden = $this->emitir([$this->lineaProducto()]);

        $vendedor = $this->crearUsuario('vendedor', 'vend'.random_int(10000, 99999).'@test.local');
        $this->actingAs($vendedor)->post("/ordenes-compra/{$orden->id}/anular")->assertForbidden();

        $this->actingAs($this->admin)->post("/ordenes-compra/{$orden->id}/anular")->assertSessionHas('success');
        $orden->refresh();
        $this->assertSame('anulada', $orden->estado);
        $this->assertSame($this->admin->id, $orden->anulada_por);
        $this->assertNotNull($orden->anulada_en);

        $this->actingAs($this->admin)->post("/ordenes-compra/{$orden->id}/anular")->assertSessionHas('error', 'La orden ya está anulada.');
        // anulada no se convierte
        $this->convertir($orden, [['presentacion_id' => $this->producto->presentaciones->first()->id, 'cantidad' => 1, 'costo_unitario' => 1]])->assertSessionHas('error');

        // convertida no se anula
        $otra = $this->emitir([$this->lineaProducto()]);
        $this->convertir($otra, [['presentacion_id' => $this->producto->presentaciones->first()->id, 'cantidad' => 1, 'costo_unitario' => 1]])->assertSessionHas('success');
        $this->actingAs($this->admin)->post("/ordenes-compra/{$otra->id}/anular")->assertSessionHas('error');
        $this->assertSame('convertida', $otra->fresh()->estado);
    }

    /** El HTML y las opciones de hoja que Snappy pasaría a wkhtmltopdf (no se lo llama). */
    private function htmlPdf(PdfWrapper $pdf): string
    {
        return (string) (new \ReflectionProperty(PdfWrapper::class, 'html'))->getValue($pdf);
    }

    private function opcionesPdf(PdfWrapper $pdf): array
    {
        return $pdf->snappy()->getOptions();
    }

    public function test_el_pdf_lleva_el_diseno_de_comprobantes_de_la_empresa(): void
    {
        $orden = $this->ordenEnDolares();
        $servicio = app(OrdenCompraService::class);

        // sin diseño elegido: el de siempre
        $pdf = $servicio->pdf(OrdenCompra::findOrFail($orden->id));
        $html = $this->htmlPdf($pdf);
        $this->assertStringContainsString('border: 2px solid #1c1917', $html);
        $this->assertStringNotContainsString('celda-emisor, .encabezado', $html);
        $opciones = $this->opcionesPdf($pdf);
        $this->assertSame(['12', '12', '14', '14'], [$opciones['margin-top'], $opciones['margin-bottom'], $opciones['margin-left'], $opciones['margin-right']]);
        $this->assertEquals(1, $opciones['zoom']);

        $this->empresa->update(['pdf_config' => DisenoComprobante::paraGuardar([
            'plantilla' => 'recuadros', 'color' => '#047857', 'lema' => 'Todo para tu campo', 'telefono' => '987 654 321', 'correo' => 'compras@prueba.pe',
            'descripcion_mayusculas' => true, 'tamano' => 90, 'margen_superior' => 9, 'margen_lateral' => 8,
        ])]);
        $pdf = $servicio->pdf(OrdenCompra::findOrFail($orden->id));
        $html = $this->htmlPdf($pdf);
        $this->assertStringContainsString('Todo para tu campo', $html);
        $this->assertStringContainsString('Tel. 987 654 321 · compras@prueba.pe', $html);
        $this->assertStringContainsString('border: 1.5px solid #047857', $html);
        $this->assertStringContainsString(mb_strtoupper($orden->detalles()->first()->descripcion), $html);
        $opciones = $this->opcionesPdf($pdf);
        $this->assertSame(['9', '9', '8', '8'], [$opciones['margin-top'], $opciones['margin-bottom'], $opciones['margin-left'], $opciones['margin-right']]);
        $this->assertEquals(0.9, $opciones['zoom']);

        $this->assertStringStartsWith('%PDF', $this->actingAs($this->admin)->get("/ordenes-compra/{$orden->id}/pdf")->assertOk()->getContent());
    }

    public function test_pdf_enlace_publico_y_correo(): void
    {
        $this->empresa->update(['orden_firma_nombre' => 'Juan Pérez Quispe', 'orden_firma_cargo' => 'Gerente general']);
        $orden = $this->ordenEnDolares();

        $html = view('pdf.orden-compra', [
            'orden' => $orden->load(['empresa', 'detalles', 'sucursal', 'usuario']),
            'empresa' => $orden->empresa,
            'logo' => null,
            'firma' => null,
            'letras' => 'CIEN',
            'simbolo' => 'US$',
        ])->render();
        $this->assertStringContainsString('ORDEN DE COMPRA', $html);
        $this->assertStringContainsString($orden->codigo(), $html);
        $this->assertStringContainsString('QUO-24701786-K2N3Z1-0', $html);
        $this->assertStringContainsString('IM-1020', $html);
        $this->assertStringContainsString('Juan Pérez Quispe', $html);
        $this->assertStringContainsString('Gerente general', $html);
        $this->assertStringContainsString('IGV 18 %', $html);

        $pdf = $this->actingAs($this->admin)->get("/ordenes-compra/{$orden->id}/pdf");
        $pdf->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        // enlace firmado (para WhatsApp): sin firma no se abre
        $enlace = URL::temporarySignedRoute('ordenes-compra.publico', now()->addDays(30), ['orden' => $orden->id]);
        $this->assertStringStartsWith('%PDF', $this->get($enlace)->assertOk()->getContent());
        $this->get("/oc/{$orden->id}")->assertForbidden();

        // la lista trae el enlace listo
        $this->actingAs($this->admin)->get('/ordenes-compra')->assertInertia(fn (Assert $p) => $p
            ->component('OrdenesCompra/Index')
            ->where('ordenes.data.0.codigo', $orden->codigo())
            ->where('ordenes.data.0.proveedor_email', 'ventas@andinas.test')
            ->where('ordenes.data.0.enlace_publico', fn ($url) => str_contains($url, "/oc/{$orden->id}") && str_contains($url, 'signature=')));

        // correo: se encola después de responder
        Bus::fake();
        $this->actingAs($this->admin)->post("/ordenes-compra/{$orden->id}/correo", ['email' => 'compras@proveedor.test'])
            ->assertSessionHas('success');
        Bus::assertDispatchedAfterResponse(EnviarOrdenCompraPorCorreo::class, fn ($job) => $job->ordenId === $orden->id && $job->email === 'compras@proveedor.test');

        // y el trabajo manda el PDF adjunto
        Mail::fake();
        (new EnviarOrdenCompraPorCorreo($orden->id, 'compras@proveedor.test'))->handle();
        Mail::assertSent(OrdenCompraEnviada::class, fn ($mail) => $mail->hasTo('compras@proveedor.test')
            && $mail->orden->is($orden)
            && count($mail->attachments()) === 1);

        $this->actingAs($this->admin)->post("/ordenes-compra/{$orden->id}/correo", ['email' => 'no-es-correo'])->assertSessionHasErrors('email');
    }

    public function test_permisos_por_rol(): void
    {
        $almacenero = $this->crearUsuario('almacenero', 'alm'.random_int(10000, 99999).'@test.local');
        $cajero = $this->crearUsuario('cajero', 'caj'.random_int(10000, 99999).'@test.local');
        $vendedor = $this->crearUsuario('vendedor', 'ven'.random_int(10000, 99999).'@test.local');

        // almacén: ve, emite y convierte; no anula
        $orden = $this->emitir([$this->lineaProducto()], [], $almacenero);
        $this->actingAs($almacenero)->get('/ordenes-compra')->assertOk();
        $this->actingAs($almacenero)->get("/compras/crear?orden={$orden->id}")->assertOk()->assertInertia(fn (Assert $p) => $p->has('orden'));
        $this->actingAs($almacenero)->post("/ordenes-compra/{$orden->id}/anular")->assertForbidden();

        foreach ([$cajero, $vendedor] as $usuario) {
            $this->actingAs($usuario)->get('/ordenes-compra')->assertForbidden();
            $this->actingAs($usuario)->post('/ordenes-compra', $this->payload([$this->lineaProducto()]))->assertForbidden();
            $this->actingAs($usuario)->get("/ordenes-compra/{$orden->id}/pdf")->assertForbidden();
        }

        // en Usuarios los permisos nuevos se listan solo con la opción
        $descripcion = 'Ver órdenes de compra y de servicio';
        $permisos = fn () => $this->actingAs($this->admin)->get('/usuarios')->viewData('page')['props']['permisosPorRol'];
        $this->assertContains($descripcion, $permisos()['admin']);
        $this->assertContains($descripcion, $permisos()['almacenero']);
        $this->assertNotContains($descripcion, $permisos()['cajero']);

        $this->apagarOrdenes();
        $this->assertNotContains($descripcion, $permisos()['admin']);
        $this->assertNotContains($descripcion, $permisos()['almacenero']);
    }

    public function test_otra_empresa_no_la_ve(): void
    {
        $orden = $this->emitir([$this->lineaProducto()]);

        $otra = Empresa::create([
            'ruc' => '20'.random_int(10000000, 99999999).'1',
            'razon_social' => 'Otra Empresa SAC',
            'regimen_tributario' => 'MYPE',
            'rubro_codigo' => Rubro::query()->value('codigo'),
            'activo' => true,
            'ordenes_compra_activo' => true,
        ]);
        $sucursal = Sucursal::create(['empresa_id' => $otra->id, 'codigo_sunat' => '0000', 'nombre' => 'Central', 'activo' => true]);
        app(SuscripcionService::class)->iniciarPrueba($otra);
        $intruso = Usuario::create([
            'empresa_id' => $otra->id,
            'sucursal_id' => $sucursal->id,
            'rol_id' => Rol::where('codigo', 'admin')->value('id'),
            'email' => 'otro'.random_int(10000, 99999).'@test.local',
            'password_hash' => 'secreto123',
            'nombre_completo' => 'Admin Otro',
            'activo' => true,
            'email_verificado_en' => now(),
        ]);

        $this->actingAs($intruso)->get('/ordenes-compra')->assertOk()->assertInertia(fn (Assert $p) => $p->has('ordenes.data', 0));
        $this->actingAs($intruso)->get("/ordenes-compra/{$orden->id}/pdf")->assertForbidden();
        $this->actingAs($intruso)->get("/ordenes-compra/{$orden->id}/editar")->assertForbidden();
        $this->actingAs($intruso)->put("/ordenes-compra/{$orden->id}", $this->payload([$this->lineaLibre()]))->assertForbidden();
        $this->actingAs($intruso)->post("/ordenes-compra/{$orden->id}/anular")->assertForbidden();
        $this->actingAs($intruso)->post("/ordenes-compra/{$orden->id}/correo", ['email' => 'x@y.test'])->assertForbidden();
        // ni puede convertirla en compra suya
        $this->actingAs($intruso)->get("/compras/crear?orden={$orden->id}")->assertRedirect(route('ordenes-compra.index'));
        $this->actingAs($intruso)->post('/compras', [
            'orden_compra_id' => $orden->id,
            'fecha' => now()->toDateString(),
            'es_credito' => false,
            'items' => [['presentacion_id' => $this->producto->presentaciones->first()->id, 'cantidad' => 1, 'costo_unitario' => 1]],
        ])->assertSessionHas('error');
        // ni usar a su proveedor
        $this->actingAs($intruso)->post('/ordenes-compra', $this->payload([$this->lineaLibre()]))->assertSessionHas('error', 'El proveedor elegido no existe.');

        $this->assertSame('emitida', $orden->fresh()->estado);
    }

    public function test_respeta_sucursal(): void
    {
        $orden = $this->emitir([$this->lineaProducto()]);

        $norte = Sucursal::create(['empresa_id' => $this->empresa->id, 'codigo_sunat' => '0001', 'nombre' => 'Norte', 'activo' => true]);
        $almacenero = $this->crearUsuario('almacenero', 'alm'.random_int(10000, 99999).'@test.local');
        $almacenero->update(['sucursal_id' => $norte->id]);
        $almacenero->sucursales()->sync([$norte->id]);

        // la orden es de la sucursal principal: quien solo entra a Norte no la ve ni la convierte
        $this->actingAs($almacenero)->get('/ordenes-compra')->assertInertia(fn (Assert $p) => $p->has('ordenes.data', 0));
        $this->actingAs($almacenero)->get("/ordenes-compra/{$orden->id}/pdf")->assertForbidden();
        $this->actingAs($almacenero)->get("/compras/crear?orden={$orden->id}")->assertRedirect(route('ordenes-compra.index'));

        // la que emite en Norte queda en Norte
        $propia = $this->emitir([$this->lineaProducto()], [], $almacenero);
        $this->assertSame($norte->id, $propia->sucursal_id);
        $this->actingAs($almacenero)->get('/ordenes-compra')->assertInertia(fn (Assert $p) => $p->has('ordenes.data', 1)->where('ordenes.data.0.id', $propia->id));
        // el admin ve las dos
        $this->actingAs($this->admin)->get('/ordenes-compra')->assertInertia(fn (Assert $p) => $p->has('ordenes.data', 2));
    }

    public function test_registrar_la_compra_respeta_la_sucursal_de_la_orden(): void
    {
        $orden = $this->emitir([$this->lineaProducto()]);

        $norte = Sucursal::create(['empresa_id' => $this->empresa->id, 'codigo_sunat' => '0001', 'nombre' => 'Norte', 'activo' => true]);
        $almacenero = $this->crearUsuario('almacenero', 'alm'.random_int(10000, 99999).'@test.local');
        $almacenero->update(['sucursal_id' => $norte->id]);
        $almacenero->sucursales()->sync([$norte->id]);

        // con el id de una orden de la sucursal principal, quien solo entra a Norte tampoco la convierte por el POST
        $this->actingAs($almacenero)->post('/compras', [
            'proveedor_id' => $this->proveedor->id,
            'orden_compra_id' => $orden->id,
            'tipo_comprobante_codigo' => '01',
            'serie_numero' => 'F001-'.random_int(100000, 999999),
            'fecha' => now()->toDateString(),
            'es_credito' => true,
            'fecha_vencimiento' => now()->addDays(30)->toDateString(),
            'items' => [['presentacion_id' => $this->producto->presentaciones->first()->id, 'cantidad' => 10, 'costo_unitario' => 11.8]],
        ])->assertSessionHas('error');

        $this->assertSame('emitida', $orden->fresh()->estado);
        $this->assertSame(0, Compra::where('orden_compra_id', $orden->id)->count());
    }

    public function test_buscar_por_ruc_no_falla_y_la_fecha_es_valida(): void
    {
        $orden = $this->emitir([$this->lineaProducto()]);

        foreach (['20123456789', '5100000889', '123456789012345678901234'] as $texto) {
            $this->actingAs($this->admin)->get('/ordenes-compra?buscar='.urlencode($texto))->assertOk();
        }
        $this->actingAs($this->admin)->get('/ordenes-compra?buscar='.urlencode($orden->codigo()))
            ->assertInertia(fn (Assert $p) => $p->has('ordenes.data', 1));

        // una fecha en otro formato daba una orden "OC-5-0001"
        $this->actingAs($this->admin)->post('/ordenes-compra', $this->payload([$this->lineaProducto()], ['fecha_emision' => '05-12-2026']))
            ->assertSessionHasErrors('fecha_emision');
        $this->actingAs($this->admin)->post('/ordenes-compra', $this->payload([$this->lineaProducto()], ['fecha_emision' => '1999-12-31']))
            ->assertSessionHasErrors('fecha_emision');

        // al editar, la fecha se puede corregir dentro del mismo año, no pasarla a otro (el número lleva el año)
        $otroAnio = now()->addYear()->startOfYear()->toDateString();
        $this->actingAs($this->admin)->put("/ordenes-compra/{$orden->id}", $this->payload([$this->lineaProducto()], ['fecha_emision' => $otroAnio, 'fecha_entrega' => null]))
            ->assertSessionHas('error');
        $this->assertSame(now()->toDateString(), $orden->fresh()->fecha_emision->toDateString());
    }

    public function test_un_total_que_no_cabe_se_rechaza_con_mensaje(): void
    {
        $this->actingAs($this->admin)->post('/ordenes-compra', $this->payload([$this->lineaProducto(999999999, 99999999)]))
            ->assertSessionHas('error', 'El total de la orden es demasiado grande. Revisa las cantidades y los precios.');
        $this->assertSame(0, OrdenCompra::where('empresa_id', $this->empresa->id)->count());
    }

    public function test_sin_flag_las_rutas_responden_403_y_no_hay_menu(): void
    {
        $orden = $this->emitir([$this->lineaProducto()]);
        $this->actingAs($this->admin)->get('/ordenes-compra')->assertInertia(fn (Assert $p) => $p->where('auth.user.empresa.ordenes_compra_activo', true));

        $this->apagarOrdenes();

        $this->actingAs($this->admin)->get('/ordenes-compra')->assertForbidden();
        $this->actingAs($this->admin)->get('/ordenes-compra/crear')->assertForbidden();
        $this->actingAs($this->admin)->get('/ordenes-compra/proveedores?buscar=a')->assertForbidden();
        $this->actingAs($this->admin)->post('/ordenes-compra', $this->payload([$this->lineaProducto()]))->assertForbidden();
        $this->actingAs($this->admin)->get("/ordenes-compra/{$orden->id}/pdf")->assertForbidden();
        $this->actingAs($this->admin)->get("/ordenes-compra/{$orden->id}/editar")->assertForbidden();
        $this->actingAs($this->admin)->put("/ordenes-compra/{$orden->id}", $this->payload([$this->lineaProducto()]))->assertForbidden();
        $this->actingAs($this->admin)->post("/ordenes-compra/{$orden->id}/anular")->assertForbidden();
        $this->actingAs($this->admin)->post("/ordenes-compra/{$orden->id}/correo", ['email' => 'a@b.test'])->assertForbidden();

        // el menú no la muestra (la clave ni viaja) y Compras ignora ?orden=
        $this->actingAs($this->admin)->get('/dashboard')->assertInertia(fn (Assert $p) => $p->missing('auth.user.empresa.ordenes_compra_activo'));
        $this->actingAs($this->admin)->get("/compras/crear?orden={$orden->id}")->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Compras/Crear')->missing('orden'));
    }

    public function test_proveedor_guarda_direccion_y_correo(): void
    {
        $this->actingAs($this->admin)->post('/proveedores', [
            'razon_social' => 'Ferretería El Clavo EIRL', 'ruc' => '20100000003', 'contacto' => null, 'telefono' => null,
            'direccion' => 'Jr. Huallaga 456 - Tarapoto', 'email' => 'ventas@elclavo.test',
        ])->assertSessionHasNoErrors();
        $nuevo = Proveedor::where('ruc', '20100000003')->where('empresa_id', $this->empresa->id)->firstOrFail();
        $this->assertSame('Jr. Huallaga 456 - Tarapoto', $nuevo->direccion);
        $this->assertSame('ventas@elclavo.test', $nuevo->email);

        $this->actingAs($this->admin)->put("/proveedores/{$nuevo->id}", ['razon_social' => 'Ferretería El Clavo EIRL', 'email' => 'mal-correo'])
            ->assertSessionHasErrors('email');

        $this->actingAs($this->admin)->get('/proveedores')->assertInertia(fn (Assert $p) => $p
            ->where('conDireccion', true)
            ->where('proveedores.data.0.direccion', 'Jr. Huallaga 456 - Tarapoto')
            ->where('proveedores.data.0.email', 'ventas@elclavo.test'));

        // el buscador del formulario de la orden trae lo que la orden copia
        $this->actingAs($this->admin)->getJson('/ordenes-compra/proveedores?buscar=Clavo')
            ->assertOk()->assertJsonPath('0.direccion', 'Jr. Huallaga 456 - Tarapoto')->assertJsonPath('0.email', 'ventas@elclavo.test');

        // sin la opción, la dirección y el correo ni se guardan ni se muestran
        $this->apagarOrdenes();
        $this->actingAs($this->admin)->put("/proveedores/{$nuevo->id}", [
            'razon_social' => 'Ferretería El Clavo EIRL', 'ruc' => '20100000003', 'direccion' => 'Otra', 'email' => 'otro@x.test',
        ])->assertSessionHasNoErrors();
        $this->assertSame('Jr. Huallaga 456 - Tarapoto', $nuevo->fresh()->direccion);
        $this->assertSame('ventas@elclavo.test', $nuevo->fresh()->email);
        $this->actingAs($this->admin)->get('/proveedores')->assertInertia(fn (Assert $p) => $p
            ->missing('conDireccion')
            ->missing('proveedores.data.0.direccion')
            ->missing('proveedores.data.0.email'));
    }
}
