<?php

namespace Tests\Feature;

use App\Models\Compra;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\Sucursal;
use App\Support\ExportadorExcel;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Concerns\CreaEscenarioPos;
use Tests\Concerns\LeeExcel;
use Tests\TestCase;

/**
 * Reportes de compras (grupo "Compras" y el Registro de compras de Contabilidad): solo leen, para todas las
 * empresas, por la fecha de la compra y sin las anuladas.
 */
class ReporteComprasTest extends TestCase
{
    use CreaEscenarioPos;
    use LeeExcel;

    private Producto $abono;

    private Producto $semilla;

    private Proveedor $agro;

    private Proveedor $campo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crearEscenarioBase();

        $this->abono = $this->crearProducto(precio: 20, atributos: ['nombre' => 'Abono foliar']);
        $this->semilla = $this->crearProducto(precio: 8, atributos: ['nombre' => 'Semilla de maíz']);
        $this->agro = Proveedor::create(['empresa_id' => $this->empresa->id, 'razon_social' => 'Agro Insumos SAC', 'ruc' => '20100000001']);
        $this->campo = Proveedor::create(['empresa_id' => $this->empresa->id, 'razon_social' => 'Campo Verde EIRL', 'ruc' => '20100000002']);
    }

    /** Registra una compra por la pantalla de siempre y la devuelve. */
    private function comprar(array $items, array $cabecera = [], array $sesion = []): Compra
    {
        $this->actingAs($this->admin)->withSession($sesion)->post('/compras', [
            'proveedor_id' => $this->agro->id,
            'tipo_comprobante_codigo' => '01',
            'serie_numero' => 'F001-'.random_int(100000, 999999),
            'fecha' => now()->toDateString(),
            'es_credito' => false,
            'items' => $items,
            ...$cabecera,
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        return Compra::where('empresa_id', $this->empresa->id)->latest('id')->firstOrFail();
    }

    private function linea(Producto $producto, float $cantidad, float $costo): array
    {
        return ['presentacion_id' => $producto->presentaciones->first()->id, 'cantidad' => $cantidad, 'costo_unitario' => $costo];
    }

    private function reporte(string $consulta, array $sesion = [])
    {
        return $this->actingAs($this->admin)->withSession($sesion)->get("/reportes?{$consulta}");
    }

    public function test_el_catalogo_trae_el_grupo_compras_y_el_registro_en_contabilidad(): void
    {
        $this->reporte('tipo=compras')->assertInertia(fn (Assert $p) => $p
            ->where('filtros.tipo', 'compras')
            ->where('catalogo', function ($catalogo) {
                $grupos = collect($catalogo)->keyBy('grupo');

                return array_column($grupos['Compras']['reportes'], 'valor') === ['compras', 'compras_proveedores', 'compras_productos']
                    && array_column($grupos['Contabilidad']['reportes'], 'valor') === ['libro', 'libro_compras'];
            }));
    }

    public function test_detalle_por_rango_excluye_anuladas(): void
    {
        $hoy = now()->format('d/m/Y');
        $this->comprar([$this->linea($this->abono, 10, 12)], ['serie_numero' => 'F001-000010']);
        $this->comprar([$this->linea($this->semilla, 4, 5)], ['proveedor_id' => $this->campo->id, 'tipo_comprobante_codigo' => '03', 'serie_numero' => 'B002-000020', 'es_credito' => true]);
        $this->comprar([$this->linea($this->abono, 1, 9)], ['proveedor_id' => null, 'tipo_comprobante_codigo' => null, 'serie_numero' => null]);
        // una del mes pasado (fuera del rango) y una anulada: no cuentan
        $this->comprar([$this->linea($this->abono, 2, 12)], ['serie_numero' => 'F001-000001', 'fecha' => now()->subDays(40)->toDateString()]);
        $anulada = $this->comprar([$this->linea($this->semilla, 3, 5)], ['serie_numero' => 'F001-000099']);
        $this->actingAs($this->admin)->post("/compras/{$anulada->id}/anular", ['motivo' => 'Se registró dos veces'])->assertSessionHas('success');

        $desde = now()->subDays(5)->toDateString();
        $hasta = now()->toDateString();
        $this->reporte("tipo=compras&desde={$desde}&hasta={$hasta}")->assertInertia(fn (Assert $p) => $p
            ->where('datos.titulo', 'Detalle de compras')
            ->where('datos.columnas', ['Fecha', 'Comprobante', 'Tipo', 'Proveedor', 'Condición', 'Total'])
            ->has('datos.filas', 3)
            ->where('datos.filas.0', [$hoy, 'F001-000010', 'Factura', 'Agro Insumos SAC', 'Contado', '120.00'])
            ->where('datos.filas.1', [$hoy, 'B002-000020', 'Boleta', 'Campo Verde EIRL', 'Crédito', '20.00'])
            ->where('datos.filas.2', [$hoy, '—', 'Sin documento', 'Sin proveedor', 'Contado', '9.00'])
            ->where('datos.resumen.0', ['etiqueta' => 'Compras', 'valor' => '3'])
            ->where('datos.resumen.1', ['etiqueta' => 'Total comprado', 'valor' => 'S/ 149.00']));

        // el rango que solo abarca la compra antigua
        $antes = now()->subDays(40)->toDateString();
        $this->reporte("tipo=compras&desde={$antes}&hasta={$antes}")->assertInertia(fn (Assert $p) => $p
            ->has('datos.filas', 1)
            ->where('datos.filas.0.1', 'F001-000001')
            ->where('datos.resumen.1.valor', 'S/ 24.00'));
    }

    public function test_por_proveedor_suma_y_ordena(): void
    {
        $this->comprar([$this->linea($this->abono, 5, 10)], ['fecha' => now()->subDays(3)->toDateString()]);   // Agro 50
        $this->comprar([$this->linea($this->abono, 3, 10)]);                                                    // Agro 30
        $this->comprar([$this->linea($this->semilla, 30, 4)], ['proveedor_id' => $this->campo->id, 'fecha' => now()->subDays(2)->toDateString()]); // Campo 120
        $anulada = $this->comprar([$this->linea($this->semilla, 100, 4)], ['proveedor_id' => $this->campo->id]);
        $this->actingAs($this->admin)->post("/compras/{$anulada->id}/anular", ['motivo' => 'Error'])->assertSessionHas('success');

        $desde = now()->subDays(10)->toDateString();
        $this->reporte("tipo=compras_proveedores&desde={$desde}")->assertInertia(fn (Assert $p) => $p
            ->where('datos.columnas', ['Proveedor', 'Nº de compras', 'Total comprado', 'Última compra', '% del total'])
            ->has('datos.filas', 2)
            ->where('datos.filas.0', ['Campo Verde EIRL', 1, '120.00', now()->subDays(2)->format('d/m/Y'), '60.0%'])
            ->where('datos.filas.1', ['Agro Insumos SAC', 2, '80.00', now()->format('d/m/Y'), '40.0%'])
            ->where('datos.resumen.0', ['etiqueta' => 'Proveedores', 'valor' => '2'])
            ->where('datos.resumen.1', ['etiqueta' => 'Compras', 'valor' => '3'])
            ->where('datos.resumen.2', ['etiqueta' => 'Total comprado', 'valor' => 'S/ 200.00'])
            ->where('datos.resumen.3.valor', 'Campo Verde EIRL')
            ->where('datos.grafico.etiquetas', ['Campo Verde EIRL', 'Agro Insumos SAC']));
    }

    public function test_con_sus_productos_una_fila_por_linea(): void
    {
        $caja = $this->agregarPresentacion($this->abono, 'Caja x12', 12, 200);
        $hoy = now()->format('d/m/Y');
        $this->comprar([
            ['presentacion_id' => $caja->id, 'cantidad' => 2, 'costo_unitario' => 96],
            $this->linea($this->semilla, 5, 4.5),
        ], ['serie_numero' => 'F001-000300']);
        $this->comprar([$this->linea($this->abono, 1, 9)], ['proveedor_id' => null, 'tipo_comprobante_codigo' => null, 'serie_numero' => null]);

        $this->reporte('tipo=compras_productos')->assertInertia(fn (Assert $p) => $p
            ->where('datos.columnas', ['Fecha', 'Comprobante', 'Proveedor', 'Producto', 'Unidad', 'Cantidad', 'Costo unitario', 'Total'])
            ->has('datos.filas', 3)
            ->where('datos.filas.0', [$hoy, 'F001-000300', 'Agro Insumos SAC', 'Abono foliar', 'Caja x12', '2', '96.00', '192.00'])
            ->where('datos.filas.1', [$hoy, 'F001-000300', 'Agro Insumos SAC', 'Semilla de maíz', 'Unidad', '5', '4.50', '22.50'])
            ->where('datos.filas.2', [$hoy, '—', 'Sin proveedor', 'Abono foliar', 'Unidad', '1', '9.00', '9.00'])
            ->where('datos.resumen.0', ['etiqueta' => 'Compras', 'valor' => '2'])
            ->where('datos.resumen.1', ['etiqueta' => 'Productos comprados', 'valor' => '3'])
            ->where('datos.resumen.2', ['etiqueta' => 'Total comprado', 'valor' => 'S/ 223.50']));
    }

    public function test_registro_parte_serie_y_numero_y_deja_vacio_lo_no_desglosado(): void
    {
        $hoy = now()->format('d/m/Y');
        // sin la opción: compras sin desglose
        $this->comprar([$this->linea($this->abono, 10, 11.80)], ['serie_numero' => 'F001-000123']);
        $this->comprar([$this->linea($this->abono, 1, 50)], ['serie_numero' => '0004567', 'es_credito' => true]);
        // con la opción: esta guarda base, IGV y no gravado
        $this->empresa->update(['compras_contable_activo' => true]);
        $this->admin->unsetRelation('empresa'); // el admin ya trae la empresa cargada de las compras anteriores
        $this->comprar([$this->linea($this->abono, 10, 11.80), $this->linea($this->semilla, 2, 10)], [
            'serie_numero' => 'F002-77-A', 'total_gravado' => 100, 'total_igv' => 18, 'total_no_gravado' => 20,
        ]);

        $this->reporte('tipo=libro_compras')->assertInertia(fn (Assert $p) => $p
            ->where('datos.titulo', 'Registro de compras')
            ->where('datos.columnas', ['Fecha', 'Tipo', 'Serie', 'Número', 'RUC', 'Proveedor', 'Base gravada', 'IGV', 'No gravado', 'Total', 'Condición'])
            ->has('datos.filas', 3)
            // sin guion: todo va en Número; nada se estima a partir del total (118 no se parte en 100 + 18)
            ->where('datos.filas.0', [$hoy, '01', '', '0004567', '20100000001', 'Agro Insumos SAC', '', '', '', '50.00', 'Crédito'])
            ->where('datos.filas.1', [$hoy, '01', 'F001', '000123', '20100000001', 'Agro Insumos SAC', '', '', '', '118.00', 'Contado'])
            // se parte por el primer guion
            ->where('datos.filas.2', [$hoy, '01', 'F002', '77-A', '20100000001', 'Agro Insumos SAC', '100.00', '18.00', '20.00', '138.00', 'Contado'])
            ->where('datos.resumen.0', ['etiqueta' => 'Compras', 'valor' => '3'])
            ->where('datos.resumen.1', ['etiqueta' => 'Base gravada', 'valor' => 'S/ 100.00'])
            ->where('datos.resumen.2', ['etiqueta' => 'IGV', 'valor' => 'S/ 18.00'])
            ->where('datos.resumen.3', ['etiqueta' => 'No gravado', 'valor' => 'S/ 20.00'])
            ->where('datos.resumen.4', ['etiqueta' => 'Total', 'valor' => 'S/ 306.00'])
            ->where('datos.resumen.5', ['etiqueta' => 'Sin base ni IGV', 'valor' => '2 compras'])
            // con la opción ya encendida el aviso no manda a activarla
            ->where('datos.nota', '2 compras salen con la base y el IGV en blanco porque se registraron sin los datos para el contador. Para esas, tu contador toma los importes de la factura. Las sumas de arriba solo cuentan las compras que sí los tienen.'));

        // todas desglosadas: sin aviso
        $ayer = now()->subDay()->toDateString();
        Compra::where('empresa_id', $this->empresa->id)->whereNull('total_gravado')->toBase()->update(['fecha' => now()->subDays(20)->toDateString()]);
        $this->reporte("tipo=libro_compras&desde={$ayer}")->assertInertia(fn (Assert $p) => $p
            ->has('datos.filas', 1)
            ->has('datos.resumen', 5)
            ->missing('datos.nota'));
    }

    public function test_registro_sin_ninguna_compra_desglosada_no_muestra_ceros_y_dice_como_activarlo(): void
    {
        $sinRuc = Proveedor::create(['empresa_id' => $this->empresa->id, 'razon_social' => 'Vivero Los Andes']);
        $this->comprar([$this->linea($this->abono, 1, 50)], ['serie_numero' => 'F001-000001']);

        $activar = ' Para que las próximas salgan completas, activa «Datos para el contador en compras» en Configuración → Empresa.';
        $this->reporte('tipo=libro_compras')->assertInertia(fn (Assert $p) => $p
            ->where('datos.resumen.1', ['etiqueta' => 'Base gravada', 'valor' => '—'])
            ->where('datos.resumen.2', ['etiqueta' => 'IGV', 'valor' => '—'])
            ->where('datos.resumen.3', ['etiqueta' => 'No gravado', 'valor' => '—'])
            ->where('datos.resumen.4', ['etiqueta' => 'Total', 'valor' => 'S/ 50.00'])
            ->where('datos.resumen.5', ['etiqueta' => 'Sin base ni IGV', 'valor' => '1 compra'])
            ->where('datos.nota', '1 compra sale con la base y el IGV en blanco porque se registró sin los datos para el contador. Para esa, tu contador toma los importes de la factura. Las sumas de arriba solo cuentan las compras que sí los tienen.'.$activar));

        // proveedor sin RUC: raya larga, como el resto de celdas vacías del sistema
        $this->comprar([$this->linea($this->abono, 1, 30)], ['proveedor_id' => $sinRuc->id, 'serie_numero' => 'F001-000002']);
        $this->reporte('tipo=libro_compras')->assertInertia(fn (Assert $p) => $p
            ->where('datos.filas.1.4', '—')
            ->where('datos.resumen.5.valor', '2 compras')
            ->where('datos.nota', fn ($nota) => str_starts_with($nota, '2 compras salen con la base y el IGV en blanco porque se registraron') && str_ends_with($nota, $activar)));

        // un rango sin compras no tiene nada que avisar: ceros y sin nota
        $antes = now()->subDays(60)->toDateString();
        $this->reporte("tipo=libro_compras&desde={$antes}&hasta={$antes}")->assertInertia(fn (Assert $p) => $p
            ->has('datos.filas', 0)
            ->where('datos.resumen.1.valor', 'S/ 0.00')
            ->missing('datos.nota'));
    }

    public function test_el_excel_deja_serie_numero_ruc_y_comprobante_como_texto(): void
    {
        $this->comprar([$this->linea($this->abono, 1, 50)], ['serie_numero' => 'F001-47691']);
        $this->comprar([$this->linea($this->abono, 2, 50)], ['serie_numero' => 'F001-004873']);
        // sin guion y solo dígitos: antes salía como el número 7,976,876
        $this->comprar([$this->linea($this->abono, 3, 50)], ['serie_numero' => '7976876']);
        $this->empresa->update(['compras_contable_activo' => true]);
        $this->admin->unsetRelation('empresa');
        $this->comprar([$this->linea($this->abono, 10, 11.80)], ['serie_numero' => '123-456', 'total_gravado' => 100, 'total_igv' => 18, 'total_no_gravado' => 0]);

        $texto = DataType::TYPE_STRING;
        $numero = DataType::TYPE_NUMERIC;
        // [tipo, valor] de una celda; una celda en blanco no existe o no tiene valor
        $celda = function ($hoja, string $columna, int $fila) {
            $c = $hoja->getCell($columna.$fila);

            return $c->getValue() === null ? [null, null] : [$c->getDataType(), $c->getValue()];
        };
        // fila (de la hoja) cuya columna dada vale exactamente ese texto
        $filaDe = function ($hoja, string $columna, string $valor): int {
            foreach (range(5, $hoja->getHighestRow()) as $fila) {
                if ((string) $hoja->getCell($columna.$fila)->getValue() === $valor) {
                    return $fila;
                }
            }
            $this->fail("No está «{$valor}» en la columna {$columna}");
        };

        // ---- Registro de compras: Serie (C), Número (D), RUC (E), Base (G), IGV (H), No gravado (I), Total (J)
        $hoja = $this->abrirExcel($this->actingAs($this->admin)->get('/reportes/exportar?tipo=libro_compras&formato=xlsx'))->getSheet(0);
        $this->assertSame(['Serie', 'Número', 'RUC'], [$hoja->getCell('C4')->getValue(), $hoja->getCell('D4')->getValue(), $hoja->getCell('E4')->getValue()]);

        foreach (['47691' => 'F001', '004873' => 'F001', '7976876' => null, '456' => '123'] as $numeroComprobante => $serie) {
            $fila = $filaDe($hoja, 'D', (string) $numeroComprobante);
            $this->assertSame([$texto, (string) $numeroComprobante], $celda($hoja, 'D', $fila), "Número {$numeroComprobante}");
            // sin serie la celda queda vacía; con serie, texto aunque sean solo dígitos ("123")
            $this->assertSame($serie === null ? [null, null] : [$texto, $serie], $celda($hoja, 'C', $fila), "Serie de {$numeroComprobante}");
            $this->assertSame([$texto, '20100000001'], $celda($hoja, 'E', $fila));
            $this->assertSame($numero, $celda($hoja, 'J', $fila)[0], "El total de {$numeroComprobante} debe ser numérico");
        }

        // sin desglose: base, IGV y no gravado en blanco (no 0); el total, número
        $fila = $filaDe($hoja, 'D', '47691');
        foreach (['G', 'H', 'I'] as $columna) {
            $this->assertSame([null, null], $celda($hoja, $columna, $fila), "La celda {$columna} de una compra sin desglose debe ir vacía");
        }
        $this->assertEqualsWithDelta(50.0, $celda($hoja, 'J', $fila)[1], 0.001);

        // con desglose: importes numéricos, también el 0 de lo no gravado
        $fila = $filaDe($hoja, 'D', '456');
        $this->assertSame([$numero, $numero, $numero], [$celda($hoja, 'G', $fila)[0], $celda($hoja, 'H', $fila)[0], $celda($hoja, 'I', $fila)[0]]);
        $this->assertEqualsWithDelta(100.0, $celda($hoja, 'G', $fila)[1], 0.001);
        $this->assertEqualsWithDelta(18.0, $celda($hoja, 'H', $fila)[1], 0.001);
        $this->assertEqualsWithDelta(0.0, $celda($hoja, 'I', $fila)[1], 0.001);
        $this->assertEqualsWithDelta(118.0, $celda($hoja, 'J', $fila)[1], 0.001);

        // la nota del reporte va en una línea bajo el subtítulo
        $this->assertStringStartsWith('3 compras salen con la base y el IGV en blanco', (string) $hoja->getCell('A3')->getValue());

        // ---- Detalle de compras y Compras con sus productos: Comprobante (B) como texto; importes numéricos
        foreach (['compras' => 'F', 'compras_productos' => 'H'] as $tipo => $columnaTotal) {
            $hoja = $this->abrirExcel($this->actingAs($this->admin)->get("/reportes/exportar?tipo={$tipo}&formato=xlsx"))->getSheet(0);
            $this->assertSame('Comprobante', $hoja->getCell('B4')->getValue());
            $this->assertSame([$texto, '7976876'], $celda($hoja, 'B', $filaDe($hoja, 'B', '7976876')), $tipo);
            $this->assertSame([$texto, 'F001-47691'], $celda($hoja, 'B', $filaDe($hoja, 'B', 'F001-47691')), $tipo);
            $this->assertSame($numero, $celda($hoja, $columnaTotal, $filaDe($hoja, 'B', '7976876'))[0], $tipo);
            $this->assertEqualsWithDelta(150.0, $celda($hoja, $columnaTotal, $filaDe($hoja, 'B', '7976876'))[1], 0.001, $tipo);
            // estos reportes no llevan nota: la fila 3 sigue vacía
            $this->assertNull($hoja->getCell('A3')->getValue(), $tipo);
        }

        // los reportes de antes que ya tenían nota en pantalla (utilidad, caja) no cambian su Excel: fila 3 vacía
        foreach (['utilidad', 'caja'] as $tipo) {
            $hoja = $this->abrirExcel($this->actingAs($this->admin)->get("/reportes/exportar?tipo={$tipo}&formato=xlsx"))->getSheet(0);
            $this->assertNull($hoja->getCell('A3')->getValue(), $tipo);
        }
    }

    public function test_un_reporte_sin_columnas_de_texto_exporta_como_siempre(): void
    {
        // quien no declara 'texto' ni 'nota' conserva la conversión de siempre: "47691" es número y "004873" texto
        $respuesta = (new ExportadorExcel)
            ->hoja('Prueba', 'Prueba', 'Del 2026-01-01 al 2026-01-31', ['Código', 'Importe'], [['47691', '1,234.50'], ['004873', '']])
            ->descargar('prueba');

        $archivo = tempnam(sys_get_temp_dir(), 'xlsx');
        ob_start();
        $respuesta->sendContent();
        file_put_contents($archivo, ob_get_clean());
        $hoja = IOFactory::load($archivo)->getSheet(0);
        @unlink($archivo);

        $this->assertSame(DataType::TYPE_NUMERIC, $hoja->getCell('A5')->getDataType());
        $this->assertEqualsWithDelta(47691, $hoja->getCell('A5')->getValue(), 0.001);
        $this->assertSame(DataType::TYPE_STRING, $hoja->getCell('A6')->getDataType());
        $this->assertSame('004873', $hoja->getCell('A6')->getValue());
        $this->assertEqualsWithDelta(1234.5, $hoja->getCell('B5')->getValue(), 0.001);
        $this->assertNull($hoja->getCell('B6')->getValue());
        $this->assertNull($hoja->getCell('A3')->getValue());
        $this->assertSame('Código', $hoja->getCell('A4')->getValue());
    }

    public function test_el_pdf_alinea_los_importes_a_la_derecha_y_trae_la_nota(): void
    {
        $datos = [
            'empresa' => $this->empresa,
            'titulo' => 'Registro de compras',
            'subtitulo' => 'Del 01/09/2026 al 05/12/2026',
            'columnas' => ['Proveedor', 'Total', 'Condición'],
            'filas' => [['Agro Insumos SAC', '118.00', 'Contado']],
            'resumen' => [['etiqueta' => 'Compras', 'valor' => '1']],
        ];

        $html = view('pdf.reporte', [...$datos, 'numericas' => [1], 'nota' => '1 compra sale con la base y el IGV en blanco.'])->render();
        $this->assertStringContainsString('<th class="num">Total</th>', $html);
        $this->assertStringContainsString('<td class="num">118.00</td>', $html);
        $this->assertStringContainsString('<td>Agro Insumos SAC</td>', $html);
        $this->assertSame(1, substr_count($html, '<td class="num">'));
        $this->assertStringContainsString('<p class="nota">1 compra sale con la base y el IGV en blanco.</p>', $html);
        // la nota va entre el resumen y la tabla
        $this->assertLessThan(strpos($html, '<p class="nota">'), strpos($html, 'class="resumen"'));
        $this->assertLessThan(strpos($html, '<table class="datos">'), strpos($html, '<p class="nota">'));

        // un reporte que no declara numéricas ni nota sale como siempre
        $html = view('pdf.reporte', $datos)->render();
        $this->assertStringNotContainsString('class="num"', $html);
        $this->assertStringNotContainsString('<p class="nota">', $html);
        $this->assertStringContainsString('118.00', $html);
    }

    public function test_usuario_de_una_sola_sucursal_no_ve_compras_de_otra(): void
    {
        $norte = Sucursal::create(['empresa_id' => $this->empresa->id, 'codigo_sunat' => '0001', 'nombre' => 'Norte', 'activo' => true]);
        $this->comprar([$this->linea($this->abono, 1, 100)], ['serie_numero' => 'F001-000001'], ['sucursal_activa_id' => $this->sucursal->id]);
        $this->comprar([$this->linea($this->semilla, 1, 40)], ['proveedor_id' => $this->campo->id, 'serie_numero' => 'F001-000002'], ['sucursal_activa_id' => $norte->id]);

        // otro administrador (único rol con reportes), limitado a la sucursal Norte
        $restringido = $this->crearUsuario('admin', 'admin-norte'.random_int(10000, 99999).'@test.local');
        $restringido->update(['sucursal_id' => $norte->id]);
        $restringido->sucursales()->sync([$norte->id]);

        $celdas = ['compras' => 'datos.resumen.1.valor', 'compras_proveedores' => 'datos.resumen.2.valor', 'compras_productos' => 'datos.resumen.2.valor', 'libro_compras' => 'datos.resumen.4.valor'];

        // sin elegir, eligiendo "todas" o forzando la sucursal ajena: siempre solo lo de Norte
        foreach ([[], ['sucursal_activa_id' => null], ['sucursal_activa_id' => $this->sucursal->id]] as $sesion) {
            foreach ($celdas as $tipo => $celda) {
                $pagina = $this->actingAs($restringido)->withSession($sesion)->get("/reportes?tipo={$tipo}");
                $pagina->assertInertia(fn (Assert $p) => $p->has('datos.filas', 1)->where($celda, 'S/ 40.00'));
                $filas = json_encode($pagina->viewData('page')['props']['datos'], JSON_UNESCAPED_UNICODE);
                $this->assertStringContainsString('Campo Verde EIRL', $filas, $tipo);
                $this->assertStringNotContainsString('Agro Insumos SAC', $filas, $tipo);
                $this->assertStringNotContainsString('Abono foliar', $filas, $tipo);

                // y lo mismo al exportar
                $excel = json_encode($this->filasDe($this->abrirExcel($this->actingAs($restringido)->withSession($sesion)->get("/reportes/exportar?tipo={$tipo}&formato=xlsx"))), JSON_UNESCAPED_UNICODE);
                $this->assertStringContainsString('Campo Verde EIRL', $excel, $tipo);
                $this->assertStringNotContainsString('Agro Insumos SAC', $excel, $tipo);
            }
        }

        // el administrador sin restricción ve las dos
        $this->reporte('tipo=compras', ['sucursal_activa_id' => null])->assertInertia(fn (Assert $p) => $p->has('datos.filas', 2)->where('datos.resumen.1.valor', 'S/ 140.00'));
    }

    public function test_proveedor_y_producto_eliminados_siguen_saliendo_con_su_nombre(): void
    {
        $this->comprar([$this->linea($this->abono, 2, 10), $this->linea($this->semilla, 1, 5)], ['serie_numero' => 'F001-000010']);

        // borrado lógico del proveedor y de un producto después de la compra
        $this->agro->delete();
        $this->abono->delete();
        $this->assertSoftDeleted('proveedores', ['id' => $this->agro->id], deletedAtColumn: 'eliminado_en');
        $this->assertSoftDeleted('productos', ['id' => $this->abono->id], deletedAtColumn: 'eliminado_en');

        $this->reporte('tipo=compras')->assertInertia(fn (Assert $p) => $p
            ->has('datos.filas', 1)
            ->where('datos.filas.0.3', 'Agro Insumos SAC')
            ->where('datos.resumen.1.valor', 'S/ 25.00'));

        $this->reporte('tipo=compras_proveedores')->assertInertia(fn (Assert $p) => $p
            ->has('datos.filas', 1)
            ->where('datos.filas.0.0', 'Agro Insumos SAC')
            ->where('datos.filas.0.2', '25.00')
            ->where('datos.resumen.0.valor', '1')
            ->where('datos.resumen.3.valor', 'Agro Insumos SAC'));

        $this->reporte('tipo=compras_productos')->assertInertia(fn (Assert $p) => $p
            ->has('datos.filas', 2)
            ->where('datos.filas.0.2', 'Agro Insumos SAC')
            ->where('datos.filas.0.3', 'Abono foliar')
            ->where('datos.filas.0.7', '20.00')
            ->where('datos.filas.1.3', 'Semilla de maíz')
            ->where('datos.resumen.1.valor', '2')
            ->where('datos.resumen.2.valor', 'S/ 25.00'));

        $this->reporte('tipo=libro_compras')->assertInertia(fn (Assert $p) => $p
            ->has('datos.filas', 1)
            ->where('datos.filas.0.4', '20100000001')
            ->where('datos.filas.0.5', 'Agro Insumos SAC')
            ->where('datos.filas.0.9', '25.00'));
    }

    public function test_registro_solo_incluye_facturas_y_boletas(): void
    {
        $this->comprar([$this->linea($this->abono, 1, 10)], ['serie_numero' => 'F001-000001']);
        $this->comprar([$this->linea($this->abono, 1, 20)], ['tipo_comprobante_codigo' => '03', 'serie_numero' => 'B001-000002']);
        $this->comprar([$this->linea($this->abono, 1, 30)], ['tipo_comprobante_codigo' => '00', 'serie_numero' => 'NV-3']);
        $this->comprar([$this->linea($this->abono, 1, 40)], ['tipo_comprobante_codigo' => null, 'serie_numero' => null]);
        $anulada = $this->comprar([$this->linea($this->abono, 1, 50)], ['serie_numero' => 'F001-000005']);
        $this->actingAs($this->admin)->post("/compras/{$anulada->id}/anular", ['motivo' => 'Error'])->assertSessionHas('success');

        $this->reporte('tipo=libro_compras')->assertInertia(fn (Assert $p) => $p
            ->has('datos.filas', 2)
            ->where('datos.filas.0.1', '03')->where('datos.filas.0.2', 'B001')->where('datos.filas.0.3', '000002')
            ->where('datos.filas.1.1', '01')->where('datos.filas.1.2', 'F001')->where('datos.filas.1.3', '000001')
            ->where('datos.resumen.4.valor', 'S/ 30.00'));

        // el detalle sí las trae todas (menos la anulada)
        $this->reporte('tipo=compras')->assertInertia(fn (Assert $p) => $p->has('datos.filas', 4)->where('datos.resumen.1.valor', 'S/ 100.00'));
    }

    public function test_exporta_excel_y_pdf(): void
    {
        $this->comprar([$this->linea($this->abono, 10, 12), $this->linea($this->semilla, 2, 5)], ['serie_numero' => 'F001-000010']);

        foreach (['compras', 'compras_proveedores', 'compras_productos', 'libro_compras'] as $tipo) {
            $libro = $this->abrirExcel($this->actingAs($this->admin)->get("/reportes/exportar?tipo={$tipo}&formato=xlsx"));
            $filas = $this->filasDe($libro);
            $this->assertGreaterThan(3, count($filas), "El Excel de {$tipo} salió vacío");
            $this->assertStringContainsString('Agro Insumos SAC', json_encode($filas, JSON_UNESCAPED_UNICODE), "El Excel de {$tipo} no trae al proveedor");

            $pdf = $this->actingAs($this->admin)->get("/reportes/exportar?tipo={$tipo}&formato=pdf");
            $pdf->assertOk();
            $this->assertStringStartsWith('%PDF', $pdf->getContent(), "El PDF de {$tipo} no se generó");
        }
    }

    public function test_respeta_la_sucursal_elegida(): void
    {
        $norte = Sucursal::create(['empresa_id' => $this->empresa->id, 'codigo_sunat' => '0001', 'nombre' => 'Norte', 'activo' => true]);
        $enPrincipal = ['sucursal_activa_id' => $this->sucursal->id];
        $enNorte = ['sucursal_activa_id' => $norte->id];

        $this->comprar([$this->linea($this->abono, 1, 100)], ['serie_numero' => 'F001-000001'], $enPrincipal);
        $this->comprar([$this->linea($this->abono, 1, 40)], ['serie_numero' => 'F001-000002'], $enNorte);

        foreach (['compras' => 'datos.resumen.1.valor', 'compras_proveedores' => 'datos.resumen.2.valor', 'compras_productos' => 'datos.resumen.2.valor', 'libro_compras' => 'datos.resumen.4.valor'] as $tipo => $celda) {
            $this->reporte("tipo={$tipo}", $enPrincipal)->assertInertia(fn (Assert $p) => $p->where($celda, 'S/ 100.00'));
            $this->reporte("tipo={$tipo}", $enNorte)->assertInertia(fn (Assert $p) => $p->where($celda, 'S/ 40.00'));
            // viendo todas las sucursales
            $this->reporte("tipo={$tipo}", ['sucursal_activa_id' => null])->assertInertia(fn (Assert $p) => $p->where($celda, 'S/ 140.00'));
        }
    }

    public function test_otra_empresa_no_ve_nada(): void
    {
        $this->comprar([$this->linea($this->abono, 10, 12)]);

        $this->crearEscenarioBase(); // otra empresa, otro admin

        foreach (['compras', 'compras_proveedores', 'compras_productos', 'libro_compras'] as $tipo) {
            $this->reporte("tipo={$tipo}")->assertInertia(fn (Assert $p) => $p->where('filtros.tipo', $tipo)->has('datos.filas', 0));
        }
    }

    public function test_solo_quien_tiene_permiso_de_reportes(): void
    {
        $this->comprar([$this->linea($this->abono, 10, 12)]);
        $cajero = $this->crearUsuario('cajero', 'cajero'.random_int(10000, 99999).'@test.local');

        foreach (['compras', 'compras_proveedores', 'compras_productos', 'libro_compras'] as $tipo) {
            $this->actingAs($cajero)->get("/reportes?tipo={$tipo}")->assertForbidden();
            $this->actingAs($cajero)->get("/reportes/exportar?tipo={$tipo}&formato=xlsx")->assertForbidden();
        }
    }
}
