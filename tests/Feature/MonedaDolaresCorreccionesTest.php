<?php

namespace Tests\Feature;

use App\Models\AperturaCaja;
use App\Models\Auditoria;
use App\Models\Cobro;
use App\Models\Comprobante;
use App\Models\Cotizacion;
use App\Models\CuentaPorCobrar;
use App\Models\Producto;
use App\Models\TipoCambio;
use App\Services\CajaService;
use App\Services\TipoCambioService;
use App\Support\Moneda;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreaEscenarioPos;
use Tests\Concerns\PreparaDolares;
use Tests\TestCase;

/**
 * Vender en dólares, segunda ronda: el tipo de cambio se resuelve fuera de la transacción, lo que responde la API
 * con otra fecha no se guarda, la pantalla y el servidor usan el mismo tipo de cambio, la cotización se vende en
 * su moneda, los dólares en efectivo no se devuelven si no los hay y todos los reportes suman lo mismo en soles.
 */
class MonedaDolaresCorreccionesTest extends TestCase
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

        // precio de lista en soles: S/ 375 = US$ 100 al tipo de cambio de la prueba
        $this->producto = $this->crearProducto(precio: 375.00);
        $this->darStock($this->producto, 100, 150.00);
        $this->abrirCaja(100);
    }

    /** @param  list<array{0: Producto, 1: float}>|null  $lineas  [producto, precio en dólares] */
    private function venderUsd(array $extra = [], float $precio = 100.00, ?array $lineas = null, string $medio = 'efectivo_usd'): TestResponse
    {
        $lineas ??= [[$this->producto, $precio]];
        $total = round(collect($lineas)->sum(fn ($l) => $l[1]), 2);

        return $this->actingAs($this->admin)->post('/pos/ventas', [
            'tipo_comprobante_codigo' => '00',
            'moneda' => 'USD',
            'cliente_id' => null,
            'es_credito' => false,
            'items' => collect($lineas)->map(fn ($l) => ['presentacion_id' => $l[0]->presentaciones->first()->id, 'cantidad' => 1, 'precio_unitario' => $l[1]])->all(),
            'pagos' => [['medio_pago_codigo' => $medio, 'monto' => $total, 'referencia' => $medio === 'efectivo_usd' ? null : 'OP-1']],
            ...$extra,
        ]);
    }

    private function ventas(): int
    {
        return Comprobante::where('empresa_id', $this->empresa->id)->count();
    }

    private function cotizar(string $moneda, float $precio, array $extra = []): TestResponse
    {
        return $this->actingAs($this->admin)->post('/cotizaciones', [
            'cliente_id' => null, 'moneda' => $moneda,
            'fecha_emision' => now()->toDateString(), 'valida_hasta' => now()->addDays(7)->toDateString(), 'es_credito' => false,
            'items' => [['presentacion_id' => $this->producto->presentaciones->first()->id, 'cantidad' => 1, 'precio_unitario' => $precio]],
            ...$extra,
        ]);
    }

    private function importe(string $texto): float
    {
        return (float) str_replace(['S/', ',', ' '], '', $texto);
    }

    // ---------------------------------------------------------------
    // B1 · el tipo de cambio se resuelve antes de abrir la transacción
    // ---------------------------------------------------------------

    public function test_el_tipo_de_cambio_se_consulta_fuera_de_la_transaccion_de_la_venta_y_del_cobro(): void
    {
        // (los tests corren dentro de una transacción: ese es el nivel de partida)
        $nivelBase = DB::transactionLevel();
        $niveles = [];
        $this->alConsultarApi = function () use (&$niveles) {
            $niveles[] = DB::transactionLevel();
        };

        // la tabla está vacía: la venta tiene que pedir el tipo de cambio a la API
        $cliente = $this->crearCliente(limiteCredito: 5000);
        $this->venderUsd(['cliente_id' => $cliente->id, 'es_credito' => true, 'pagos' => []])->assertSessionHas('success');

        $this->assertSame([$nivelBase], $niveles, 'La API se consultó con la transacción de la venta abierta.');
        $this->assertSame(1, TipoCambio::count());

        // el cobro de la deuda, igual: se vacía la tabla para que vuelva a consultar
        TipoCambio::query()->delete();
        Cache::flush();
        $cuenta = CuentaPorCobrar::where('cliente_id', $cliente->id)->firstOrFail();
        $this->actingAs($this->admin)->post("/cuentas-por-cobrar/{$cuenta->id}/cobrar", ['monto' => 40, 'medio_pago_codigo' => 'efectivo_usd'])
            ->assertSessionHas('success');

        $this->assertSame([$nivelBase, $nivelBase], $niveles, 'La API se consultó con la transacción del cobro abierta.');
    }

    public function test_una_venta_que_falla_no_pierde_el_tipo_de_cambio_ya_consultado(): void
    {
        // sin stock suficiente la venta falla, pero el tipo de cambio que se trajo de la API queda guardado
        $sinStock = $this->crearProducto(precio: 375.00);

        $this->venderUsd(lineas: [[$sinStock, 100.00]])->assertSessionHas('error');

        $this->assertSame(0, $this->ventas());
        $this->assertSame(1, TipoCambio::count());
        $this->assertSame(1, $this->consultasApi);

        // y la siguiente venta ya no vuelve a consultar
        $this->venderUsd()->assertSessionHas('success');
        $this->assertSame(1, $this->consultasApi);
    }

    // ---------------------------------------------------------------
    // B2 · respuesta con otra fecha y respaldo si la API no responde
    // ---------------------------------------------------------------

    public function test_si_la_api_responde_con_otra_fecha_el_valor_se_usa_pero_no_se_guarda(): void
    {
        $this->fechaApi = now()->subDays(2)->toDateString();
        $servicio = app(TipoCambioService::class);

        $this->assertEqualsWithDelta(self::TC, $servicio->delDia(), 0.0001);
        $this->assertSame(0, TipoCambio::count(), 'Se guardó como de hoy un tipo de cambio de otra fecha.');

        // queda en caché: no se pregunta a la API en cada carga de pantalla
        $this->assertEqualsWithDelta(self::TC, $servicio->delDia(), 0.0001);
        $this->assertSame(1, $this->consultasApi);

        // y sirve para vender
        $this->venderUsd()->assertSessionHas('success');
        $this->assertSame(0, TipoCambio::count());

        // pasada la caché se vuelve a consultar; si ya trae la fecha de hoy, ahora sí se guarda
        $this->travel(TipoCambioService::MINUTOS_PROVISIONAL + 1)->minutes();
        $this->fechaApi = null;
        $this->tipoCambioApi = 3.76;

        $this->assertEqualsWithDelta(3.76, $servicio->delDia(), 0.0001);
        $this->assertSame(2, $this->consultasApi);
        $this->assertEqualsWithDelta(3.76, (float) TipoCambio::whereDate('fecha', now()->toDateString())->value('venta'), 0.0001);
    }

    public function test_si_la_api_no_responde_se_usa_el_ultimo_tipo_de_cambio_solo_si_es_reciente(): void
    {
        $this->apiTipoCambio(null);
        $servicio = app(TipoCambioService::class);

        // sin nada guardado: no hay tipo de cambio (la pantalla lo pide a mano)
        $this->assertNull($servicio->delDia());

        // uno de hace 6 días ya no sirve
        TipoCambio::create(['fecha' => now()->subDays(6)->toDateString(), 'compra' => 3.6, 'venta' => 3.61]);
        Cache::flush();
        $this->assertNull($servicio->delDia());

        // uno de hace 3 días sí (fin de semana largo), y no se guarda como si fuera el de hoy
        TipoCambio::create(['fecha' => now()->subDays(3)->toDateString(), 'compra' => 3.7, 'venta' => 3.71]);
        Cache::flush();
        $this->assertEqualsWithDelta(3.71, $servicio->delDia(), 0.0001);
        $this->assertFalse(TipoCambio::whereDate('fecha', now()->toDateString())->exists());

        // mientras dura la pausa de reintento se sigue respondiendo el respaldo, sin volver a llamar a la API
        $consultas = $this->consultasApi;
        $this->assertEqualsWithDelta(3.71, $servicio->delDia(), 0.0001);
        $this->assertSame($consultas, $this->consultasApi);

        // el POS lo muestra y la venta se registra con él
        $this->actingAs($this->admin)->get('/pos')->assertInertia(fn (Assert $p) => $p
            ->where('tipoCambio', fn ($v) => abs($v - 3.71) < 0.0001)->etc());
        $this->venderUsd()->assertSessionHas('success');
        $this->assertEqualsWithDelta(3.71, (float) Comprobante::where('empresa_id', $this->empresa->id)->value('tipo_cambio'), 0.0001);
    }

    // ---------------------------------------------------------------
    // B3 · el tipo de cambio que vio la pantalla es el del comprobante
    // ---------------------------------------------------------------

    public function test_la_venta_se_rechaza_si_el_tipo_de_cambio_del_servidor_ya_no_es_el_que_mostro_la_pantalla(): void
    {
        // la pantalla calculó con 3.70 (cargada antes) y el oficial es 3.75
        $this->venderUsd(['tipo_cambio_visto' => 3.70], precio: 101.35)
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'El tipo de cambio de hoy cambió (ahora S/ 3.750)') && str_contains($m, 'Actualiza la página'));
        $this->assertSame(0, $this->ventas());

        // también si la pantalla usó uno escrito a mano y el servidor ya tiene el oficial
        $this->venderUsd(['tipo_cambio_visto' => 3.90, 'tipo_cambio_manual' => 3.90])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'El tipo de cambio de hoy cambió'));
        $this->assertSame(0, $this->ventas());

        // con el mismo tipo de cambio se registra, y el precio sugerido (lista ÷ tipo de cambio) no cuenta como modificado
        $this->venderUsd(['tipo_cambio_visto' => 3.75])->assertSessionHas('success');
        $this->assertSame(1, $this->ventas());
        $this->assertFalse(Auditoria::where('empresa_id', $this->empresa->id)->where('accion', 'venta.precio_modificado')->exists());

        // una diferencia de redondeo de la pantalla no es un cambio
        $this->venderUsd(['tipo_cambio_visto' => 3.7504])->assertSessionHas('success');

        // sin el campo se comporta como antes
        $this->venderUsd()->assertSessionHas('success');
        $this->assertSame(3, $this->ventas());
    }

    public function test_sin_oficial_el_manual_visto_por_la_pantalla_se_acepta(): void
    {
        $this->apiTipoCambio(null);

        $this->venderUsd(['tipo_cambio_manual' => 3.9, 'tipo_cambio_visto' => 3.9])->assertSessionHas('success');
        $this->assertEqualsWithDelta(3.9, (float) Comprobante::where('empresa_id', $this->empresa->id)->value('tipo_cambio'), 0.0001);
    }

    public function test_el_cobro_y_la_cotizacion_tambien_exigen_el_tipo_de_cambio_que_mostro_la_pantalla(): void
    {
        $cliente = $this->crearCliente(limiteCredito: 5000);
        $this->venderUsd(['cliente_id' => $cliente->id, 'es_credito' => true, 'pagos' => []])->assertSessionHas('success');
        $cuenta = CuentaPorCobrar::where('cliente_id', $cliente->id)->firstOrFail();
        $cobrar = fn (array $extra) => $this->actingAs($this->admin)->post("/cuentas-por-cobrar/{$cuenta->id}/cobrar", ['monto' => 40, 'medio_pago_codigo' => 'efectivo_usd', ...$extra]);

        $cobrar(['tipo_cambio_visto' => 3.70])->assertSessionHas('error', fn ($m) => str_contains($m, 'El tipo de cambio de hoy cambió (ahora S/ 3.750)'));
        $this->assertSame(0, Cobro::where('cuenta_id', $cuenta->id)->count());

        $cobrar(['tipo_cambio_visto' => 3.75])->assertSessionHas('success');
        $this->assertEqualsWithDelta(150.00, (float) Cobro::where('cuenta_id', $cuenta->id)->value('monto'), 0.001);

        // cotización
        $this->cotizar('USD', 95.00, ['tipo_cambio_visto' => 3.70])->assertSessionHas('error', fn ($m) => str_contains($m, 'El tipo de cambio de hoy cambió'));
        $this->assertSame(0, Cotizacion::where('empresa_id', $this->empresa->id)->count());
        $this->cotizar('USD', 95.00, ['tipo_cambio_visto' => 3.75])->assertSessionHas('success');
        $this->assertSame(1, Cotizacion::where('empresa_id', $this->empresa->id)->count());

        // en soles el campo no pinta nada
        $this->cotizar('PEN', 300.00, ['tipo_cambio_visto' => 9.99])->assertSessionHas('success');
    }

    public function test_sin_tipo_de_cambio_el_cobro_en_dolares_pide_el_manual(): void
    {
        $cliente = $this->crearCliente(limiteCredito: 5000);
        $this->venderUsd(['cliente_id' => $cliente->id, 'es_credito' => true, 'pagos' => []])->assertSessionHas('success');
        $cuenta = CuentaPorCobrar::where('cliente_id', $cliente->id)->firstOrFail();

        $this->apiTipoCambio(null);

        $this->actingAs($this->admin)->post("/cuentas-por-cobrar/{$cuenta->id}/cobrar", ['monto' => 40, 'medio_pago_codigo' => 'efectivo_usd'])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'Escríbelo a mano'));
        $this->actingAs($this->admin)->post("/cuentas-por-cobrar/{$cuenta->id}/cobrar", ['monto' => 40, 'medio_pago_codigo' => 'efectivo_usd', 'tipo_cambio_manual' => 3.8, 'tipo_cambio_visto' => 3.8])
            ->assertSessionHas('success');

        $this->assertEqualsWithDelta(152.00, (float) Cobro::where('cuenta_id', $cuenta->id)->value('monto'), 0.001);
        $this->assertSame(0, TipoCambio::count());
    }

    // ---------------------------------------------------------------
    // B4 · la cotización se vende en su moneda
    // ---------------------------------------------------------------

    public function test_una_venta_en_otra_moneda_no_convierte_la_cotizacion(): void
    {
        $ultima = fn () => Cotizacion::where('empresa_id', $this->empresa->id)->orderByDesc('numero')->firstOrFail();

        // cotización en dólares, venta en soles (aunque el usuario pueda cambiar precios)
        $this->cotizar('USD', 95.00)->assertSessionHas('success');
        $enDolares = $ultima();

        $this->actingAs($this->admin)->post('/pos/ventas', [
            'tipo_comprobante_codigo' => '00', 'cliente_id' => null, 'es_credito' => false, 'cotizacion_id' => $enDolares->id,
            'items' => [['presentacion_id' => $this->producto->presentaciones->first()->id, 'cantidad' => 1, 'precio_unitario' => 95.00]],
            'pagos' => [['medio_pago_codigo' => 'efectivo', 'monto' => 95.00, 'referencia' => null]],
        ])->assertSessionHas('error', fn ($m) => str_contains($m, $enDolares->codigo()) && str_contains($m, 'está en dólares americanos') && str_contains($m, 'va en soles'));

        // cotización en soles, venta en dólares
        $this->cotizar('PEN', 300.00)->assertSessionHas('success');
        $enSoles = $ultima();
        $this->venderUsd(['cotizacion_id' => $enSoles->id])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'está en soles') && str_contains($m, 'va en dólares americanos'));

        $this->assertSame(0, $this->ventas());
        $this->assertSame('pendiente', $enDolares->fresh()->estado);
        $this->assertSame('pendiente', $enSoles->fresh()->estado);

        // en su moneda sí se convierte
        $this->venderUsd(['cotizacion_id' => $enDolares->id], precio: 95.00)->assertSessionHas('success');
        $this->assertSame('convertida', $enDolares->fresh()->estado);
        $this->assertSame('pendiente', $enSoles->fresh()->estado);
    }

    // ---------------------------------------------------------------
    // B5 · devolver dólares en efectivo exige tenerlos
    // ---------------------------------------------------------------

    public function test_la_nota_de_credito_no_devuelve_dolares_en_efectivo_que_la_caja_no_tiene(): void
    {
        // la venta se cobró por transferencia en dólares: en el cajón no hay dólares, aunque sí S/ 100
        $this->venderUsd(['tipo_comprobante_codigo' => '03'], medio: 'transferencia_usd')->assertSessionHas('success');
        $boleta = Comprobante::where('empresa_id', $this->empresa->id)->where('tipo_comprobante_codigo', '03')->firstOrFail();

        $devolver = fn () => $this->actingAs($this->admin)->post("/comprobantes/{$boleta->id}/nota-credito", ['motivo' => '06', 'medio_pago_codigo' => 'efectivo_usd']);

        $devolver()->assertSessionHas('error', fn ($m) => str_contains($m, 'No hay suficientes dólares en efectivo')
            && str_contains($m, 'US$ 100.00') && str_contains($m, 'disponible: US$ 0.00'));
        $this->assertFalse(Comprobante::where('comprobante_ref_id', $boleta->id)->exists());

        // entran US$ 60 en efectivo por otra venta: todavía no alcanza
        $this->venderUsd(precio: 60.00)->assertSessionHas('success');
        $devolver()->assertSessionHas('error', fn ($m) => str_contains($m, 'disponible: US$ 60.00'));

        // con US$ 110 en efectivo ya se puede
        $this->venderUsd(precio: 50.00)->assertSessionHas('success');
        $devolver()->assertSessionHas('success');

        $apertura = AperturaCaja::where('usuario_id', $this->admin->id)->whereNull('cerrada_en')->firstOrFail();
        $medios = collect(app(CajaService::class)->resumenPorMedio($apertura))->keyBy('codigo');
        $this->assertEqualsWithDelta(10.00, $medios['efectivo_usd']['origen'], 0.001);
        // el efectivo en soles no se tocó
        $this->assertEqualsWithDelta(100.00, $medios['efectivo']['esperado'], 0.001);
    }

    // ---------------------------------------------------------------
    // B6 · una sola regla de redondeo
    // ---------------------------------------------------------------

    public function test_convertir_a_soles_redondea_igual_en_php_que_en_la_base_de_datos(): void
    {
        // medio céntimo exacto: 2.50 × 3.774 = 9.435 → 9.44 (el punto flotante lo dejaba en 9.43)
        $this->assertSame(9.44, Moneda::enSoles(2.50, 3.774));
        $this->assertSame(37.59, Moneda::enSoles(10.01, 3.755));
        $this->assertSame(-9.44, Moneda::enSoles(-2.50, 3.774));
        $this->assertSame(20.00, Moneda::enSoles(20, 1));
        $this->assertSame(20.00, Moneda::enSoles(20, null));

        foreach ([[2.50, 3.774], [10.01, 3.755], [1.33, 3.755], [0.15, 3.7], [1234.57, 3.4775], [99.99, 3.751]] as [$monto, $tc]) {
            $enBase = (float) DB::selectOne('SELECT ROUND(?::numeric(12,2) * ?::numeric(8,4), 2) AS v', [$monto, $tc])->v;
            $this->assertSame($enBase, Moneda::enSoles($monto, $tc), "{$monto} x {$tc}");
        }
    }

    public function test_todos_los_reportes_dan_el_mismo_total_en_soles_con_ventas_en_dolares(): void
    {
        // 3.755: US$ 10.01 = S/ 37.58755 → S/ 37.59 por comprobante
        $this->apiTipoCambio(3.755);
        $b = $this->crearProducto(precio: 37.55);
        $c = $this->crearProducto(precio: 37.55);
        $this->darStock($b, 20, 10.00);
        $this->darStock($c, 20, 10.00);

        // cuatro boletas de una línea (4 × 37.59 = 150.36) y una de tres líneas (US$ 30.03 = S/ 112.76;
        // sus líneas redondeadas una a una darían 112.77)
        foreach (range(1, 4) as $i) {
            $this->venderUsd(['tipo_comprobante_codigo' => '03'], precio: 10.01)->assertSessionHas('success');
        }
        $this->venderUsd(['tipo_comprobante_codigo' => '03'], lineas: [[$this->producto, 10.01], [$b, 10.01], [$c, 10.01]])->assertSessionHas('success');

        $comprobantes = Comprobante::where('empresa_id', $this->empresa->id)->get();
        $esperado = round($comprobantes->sum(fn (Comprobante $x) => round((float) $x->total * (float) $x->tipo_cambio, 2)), 2);
        $this->assertSame(263.12, $esperado);
        // el escenario distingue las reglas: sumar y convertir al final, o redondear línea a línea, dan otro número
        $this->assertSame(263.11, round((float) $comprobantes->sum('total') * 3.755, 2));
        $this->assertSame(263.13, round(7 * 37.59, 2));

        $texto = 'S/ 263.12';

        // (el reporte por canal solo existe con el canal de venta activo)
        $this->empresa->update(['canal_venta_activo' => true]);
        $this->admin->unsetRelation('empresa');

        $this->actingAs($this->admin)->get('/dashboard')->assertInertia(fn (Assert $p) => $p
            ->where('hoy.total', fn ($v) => abs($v - $esperado) < 0.001)
            ->where('topProductos', fn ($t) => abs(collect($t)->sum('total') - $esperado) < 0.001)
            // margen = venta − costo (4 × 150 + 150 + 10 + 10 de costo)
            ->where('hoy.margen', fn ($v) => abs($v - ($esperado - 770.00)) < 0.001)
            ->etc());

        // Detalle de ventas
        $this->actingAs($this->admin)->get('/reportes?tipo=ventas')->assertInertia(fn (Assert $p) => $p
            ->where('datos.resumen.1.valor', $texto)
            ->where('datos.filas', fn ($f) => abs(collect($f)->sum(fn ($x) => $this->importe($x[6])) - $esperado) < 0.001)
            ->etc());

        // Ventas con sus productos: el total y la suma de las filas; las líneas de la boleta de tres suman 112.76
        $this->actingAs($this->admin)->get('/reportes?tipo=ventas_productos')->assertInertia(fn (Assert $p) => $p
            ->where('datos.resumen.2.valor', $texto)
            ->where('datos.filas', fn ($f) => abs(collect($f)->sum(fn ($x) => $this->importe($x[8])) - $esperado) < 0.001)
            ->where('datos.filas', fn ($f) => collect($f)->groupBy(fn ($x) => $x[1])->map(fn ($g) => round($g->sum(fn ($x) => $this->importe($x[8])), 2))->sort()->values()->all() === [37.59, 37.59, 37.59, 37.59, 112.76])
            ->etc());

        // reportes que suman por línea (producto, categoría, margen) y por comprobante (vendedor, canal, hora, día, clientes)
        foreach (['productos', 'categorias', 'vendedores', 'canales', 'horas', 'dias'] as $tipo) {
            $this->actingAs($this->admin)->get("/reportes?tipo={$tipo}")->assertInertia(fn (Assert $p) => $p
                ->where('datos.resumen', fn ($r) => (collect($r)->firstWhere('etiqueta', 'Venta total')['valor'] ?? "sin Venta total en {$tipo}") === $texto)
                ->etc());
        }
        $this->actingAs($this->admin)->get('/reportes?tipo=margen')->assertInertia(fn (Assert $p) => $p
            ->where('datos.resumen.0.valor', $texto)->etc());
        $this->actingAs($this->admin)->get('/reportes?tipo=utilidad')->assertInertia(fn (Assert $p) => $p
            ->where('datos.resumen', fn ($r) => collect($r)->contains(fn ($x) => $x['valor'] === $texto))
            ->etc());

        // Registro de ventas: mismo total, y en cada fila base + exonerado + inafecto + IGV = total
        $this->actingAs($this->admin)->get('/reportes?tipo=libro')->assertInertia(fn (Assert $p) => $p
            ->where('datos.resumen.4.valor', $texto)
            ->where('datos.filas', fn ($f) => collect($f)->every(fn ($x) => abs((float) $x[7] + (float) $x[8] + (float) $x[9] + (float) $x[10] - (float) $x[11]) < 0.001))
            ->where('datos.resumen', fn ($r) => abs($this->importe($r[1]['valor']) + $this->importe($r[2]['valor']) + $this->importe($r[3]['valor']) - $esperado) < 0.001)
            ->etc());
    }

    public function test_registro_de_ventas_ajusta_el_centimo_en_la_base(): void
    {
        // US$ 10.03 a 3.755: base 8.50 → 31.92, IGV 1.53 → 5.75 (suman 37.67) y total 37.66
        $this->apiTipoCambio(3.755);
        $this->venderUsd(['tipo_comprobante_codigo' => '03'], precio: 10.03)->assertSessionHas('success');

        $boleta = Comprobante::where('empresa_id', $this->empresa->id)->firstOrFail();
        $base = Moneda::enSoles($boleta->total_gravado, 3.755);
        $igv = Moneda::enSoles($boleta->total_igv, 3.755);
        $total = Moneda::enSoles($boleta->total, 3.755);
        $this->assertNotEqualsWithDelta($total, $base + $igv, 0.001, 'El escenario debe tener un céntimo de diferencia.');

        $this->actingAs($this->admin)->get('/reportes?tipo=libro')->assertInertia(fn (Assert $p) => $p
            ->where('datos.filas.0.11', number_format($total, 2, '.', ''))
            // el IGV no se toca; el céntimo va en la base
            ->where('datos.filas.0.10', number_format($igv, 2, '.', ''))
            ->where('datos.filas.0.7', number_format($total - $igv, 2, '.', ''))
            ->etc());
    }

    public function test_total_por_cobrar_redondea_el_saldo_igual_en_todas_las_pantallas(): void
    {
        // deuda de US$ 10.01 a 3.755 con US$ 1.33 pagados: saldo US$ 8.68 = S/ 32.5934 → S/ 32.59
        // (convertir total y pagado por separado y restar daba 37.59 − 4.99 = 32.60)
        $this->apiTipoCambio(3.755);
        $cliente = $this->crearCliente(limiteCredito: 5000);
        $this->venderUsd(['cliente_id' => $cliente->id, 'es_credito' => true, 'pagos' => []], precio: 10.01)->assertSessionHas('success');
        $cuenta = CuentaPorCobrar::where('cliente_id', $cliente->id)->firstOrFail();
        $this->actingAs($this->admin)->post("/cuentas-por-cobrar/{$cuenta->id}/cobrar", ['monto' => 1.33, 'medio_pago_codigo' => 'efectivo_usd'])
            ->assertSessionHas('success');

        $this->actingAs($this->admin)->get('/cuentas-por-cobrar')->assertInertia(fn (Assert $p) => $p
            ->where('resumen.por_cobrar', fn ($v) => abs($v - 32.59) < 0.001)->etc());
        $this->actingAs($this->admin)->get('/dashboard')->assertInertia(fn (Assert $p) => $p
            ->where('pendientes.por_cobrar', fn ($v) => abs($v - 32.59) < 0.001)->etc());
        $this->actingAs($this->admin)->get('/reportes?tipo=cobranza')->assertInertia(fn (Assert $p) => $p
            ->where('datos.resumen.0.valor', 'S/ 32.59')
            // en la fila: total − pagado = saldo
            ->where('datos.filas.0', fn ($f) => abs($this->importe($f[7]) - $this->importe($f[8]) - $this->importe($f[9])) < 0.001 && abs($this->importe($f[9]) - 32.59) < 0.001)
            ->etc());
        $this->assertEqualsWithDelta(32.59, (float) $this->actingAs($this->admin)->getJson('/pos/clientes?id='.$cliente->id)->json('0.deuda'), 0.001);
    }
}
