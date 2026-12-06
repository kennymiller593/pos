<?php

namespace App\Services;

use App\Models\Compra;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

/**
 * Reportes de compras: qué se compró, a quién y con qué comprobante.
 *
 * Devuelven la misma forma que los demás reportes (titulo, columnas, filas, resumen y, opcionalmente,
 * numericas, nota y grafico). Solo leen: cuentan las compras registradas (las anuladas no) por la fecha de
 * la compra y de las sucursales que el usuario puede ver.
 */
class ReportesComprasService
{
    private const TIPOS = ['00' => 'Nota de venta', '01' => 'Factura', '03' => 'Boleta'];

    private const TOPE_GRAFICO = 10;

    /** Una fila por compra registrada. */
    public function detalle(string $empresaId, ?array $sucursalIds, string $desde, string $hasta): array
    {
        $compras = $this->compras($empresaId, $sucursalIds, $desde, $hasta)
            ->with(['proveedor' => fn ($q) => $q->withTrashed()->select('id', 'razon_social')])
            ->orderBy('fecha')
            ->orderBy('creado_en')
            ->get();

        // la columna y la tarjeta de percepción solo existen si alguna compra del rango la tiene
        $conPercepcion = $compras->contains(fn (Compra $c) => $c->tienePercepcion());

        return [
            'titulo' => 'Detalle de compras',
            'columnas' => ['Fecha', 'Comprobante', 'Tipo', 'Proveedor', 'Condición', 'Total', ...($conPercepcion ? ['Percepción S/'] : [])],
            'numericas' => [5, ...($conPercepcion ? [6] : [])],
            // en Excel el comprobante es texto aunque solo tenga dígitos ("7976876" no es un importe)
            'texto' => [1],
            'filas' => $compras->map(fn (Compra $c) => [
                $c->fecha->format('d/m/Y'),
                $c->serie_numero ?: '—',
                $this->tipo($c),
                $c->proveedor?->razon_social ?? 'Sin proveedor',
                $c->es_credito ? 'Crédito' : 'Contado',
                $this->numero((float) $c->total),
                // en blanco (no 0) en las compras sin percepción
                ...($conPercepcion ? [$c->tienePercepcion() ? $this->numero((float) $c->percepcion_monto) : ''] : []),
            ])->values(),
            'resumen' => [
                ['etiqueta' => 'Compras', 'valor' => (string) $compras->count()],
                ['etiqueta' => 'Total comprado', 'valor' => $this->soles((float) $compras->sum(fn (Compra $c) => (float) $c->total))],
                ...($conPercepcion ? [['etiqueta' => 'Percepción', 'valor' => $this->soles((float) $compras->sum(fn (Compra $c) => (float) $c->percepcion_monto))]] : []),
            ],
        ];
    }

    /** Cuánto se compró a cada proveedor, del que más al que menos. */
    public function porProveedor(string $empresaId, ?array $sucursalIds, string $desde, string $hasta): array
    {
        $filas = $this->compras($empresaId, $sucursalIds, $desde, $hasta)
            ->leftJoin('proveedores', 'proveedores.id', '=', 'compras.proveedor_id')
            ->groupBy('compras.proveedor_id', 'proveedores.razon_social')
            ->selectRaw('
                compras.proveedor_id,
                proveedores.razon_social as nombre,
                COUNT(*) as compras,
                COALESCE(SUM(compras.total), 0) as total,
                MAX(compras.fecha) as ultima
            ')
            ->orderByDesc('total')
            ->orderBy('proveedores.razon_social')
            ->toBase()
            ->get();

        $total = (float) $filas->sum('total');
        $identificados = $filas->whereNotNull('proveedor_id');
        $nombre = fn ($f) => $f->proveedor_id ? $f->nombre : 'Sin proveedor';

        return [
            'titulo' => 'Compras por proveedor',
            'columnas' => ['Proveedor', 'Nº de compras', 'Total comprado', 'Última compra', '% del total'],
            'numericas' => [1, 2, 4],
            'filas' => $filas->map(fn ($f) => [
                $nombre($f),
                (int) $f->compras,
                $this->numero((float) $f->total),
                $f->ultima ? Carbon::parse($f->ultima)->format('d/m/Y') : '—',
                ($total > 0 ? number_format((float) $f->total / $total * 100, 1) : '0.0').'%',
            ])->values(),
            'resumen' => [
                ['etiqueta' => 'Proveedores', 'valor' => (string) $identificados->count()],
                ['etiqueta' => 'Compras', 'valor' => (string) $filas->sum('compras')],
                ['etiqueta' => 'Total comprado', 'valor' => $this->soles($total)],
                ['etiqueta' => 'Principal proveedor', 'valor' => $identificados->first()?->nombre ?? '—'],
            ],
            // las compras sin proveedor no compiten en la gráfica
            'grafico' => $this->grafico('Proveedores a los que más compras', $identificados->pluck('nombre'), $identificados->pluck('total')),
        ];
    }

    /** Cada compra con los productos que trajo: una fila por producto, en el orden de las compras. */
    public function conProductos(string $empresaId, ?array $sucursalIds, string $desde, string $hasta): array
    {
        $compras = $this->compras($empresaId, $sucursalIds, $desde, $hasta)
            ->with([
                'proveedor' => fn ($q) => $q->withTrashed()->select('id', 'razon_social'),
                'detalles' => fn ($q) => $q->orderBy('id')->select('id', 'compra_id', 'producto_id', 'presentacion_id', 'cantidad', 'costo_unitario', 'total'),
                'detalles.producto' => fn ($q) => $q->withTrashed()->select('id', 'nombre'),
                'detalles.presentacion:id,nombre',
            ])
            ->orderBy('fecha')
            ->orderBy('creado_en')
            ->get();

        $filas = collect();
        foreach ($compras as $c) {
            foreach ($c->detalles as $d) {
                $filas->push([
                    $c->fecha->format('d/m/Y'),
                    $c->serie_numero ?: '—',
                    $c->proveedor?->razon_social ?? 'Sin proveedor',
                    $d->producto?->nombre ?? '—',
                    $d->presentacion?->nombre ?? 'Unidad',
                    $this->cantidad((float) $d->cantidad),
                    $this->numero((float) $d->costo_unitario),
                    $this->numero((float) $d->total),
                ]);
            }
        }

        return [
            'titulo' => 'Compras con sus productos',
            'columnas' => ['Fecha', 'Comprobante', 'Proveedor', 'Producto', 'Unidad', 'Cantidad', 'Costo unitario', 'Total'],
            'numericas' => [5, 6, 7],
            'texto' => [1],
            'filas' => $filas->values(),
            'resumen' => [
                ['etiqueta' => 'Compras', 'valor' => (string) $compras->count()],
                ['etiqueta' => 'Productos comprados', 'valor' => (string) $filas->count()],
                ['etiqueta' => 'Total comprado', 'valor' => $this->soles((float) $compras->sum(fn (Compra $c) => (float) $c->total))],
            ],
        ];
    }

    /**
     * Registro de compras para el contador: solo facturas y boletas. La base, el IGV y lo no gravado salen
     * únicamente de lo que se guardó con la compra ("Datos para el contador"); una compra sin ese desglose va
     * con esas celdas en blanco: nunca se deducen del total.
     *
     * $contableActivo: si la empresa ya tiene encendido "Datos para el contador en compras"; apagado, el aviso
     * de compras sin desglose explica además dónde se activa.
     */
    public function registro(string $empresaId, ?array $sucursalIds, string $desde, string $hasta, bool $contableActivo = true): array
    {
        $compras = $this->compras($empresaId, $sucursalIds, $desde, $hasta)
            ->whereIn('tipo_comprobante_codigo', ['01', '03'])
            ->with(['proveedor' => fn ($q) => $q->withTrashed()->select('id', 'razon_social', 'ruc')])
            ->orderBy('fecha')
            ->orderBy('serie_numero')
            ->orderBy('creado_en')
            ->get();

        // con desglose = se guardó al menos la base o el IGV (las tres columnas se escriben juntas)
        $conDesglose = fn (Compra $c) => $c->total_gravado !== null || $c->total_igv !== null || $c->total_no_gravado !== null;
        $importe = fn (Compra $c, string $campo) => $conDesglose($c) ? number_format((float) $c->{$campo}, 2, '.', '') : '';

        $desglosadas = $compras->filter($conDesglose);
        $sinDesglose = $compras->count() - $desglosadas->count();
        // si ninguna compra del rango trae desglose no hay nada que sumar: una raya, no "S/ 0.00"
        $suma = fn (string $campo) => $desglosadas->isEmpty() && $compras->isNotEmpty()
            ? '—'
            : $this->soles((float) $desglosadas->sum(fn (Compra $c) => (float) $c->{$campo}));

        // la columna y la tarjeta de percepción solo existen si alguna compra del rango la tiene; va tras el Total
        // (que no la incluye), así las columnas de antes no se mueven
        $conPercepcion = $compras->contains(fn (Compra $c) => $c->tienePercepcion());

        return [
            'titulo' => 'Registro de compras',
            'columnas' => ['Fecha', 'Tipo', 'Serie', 'Número', 'RUC', 'Proveedor', 'Base gravada', 'IGV', 'No gravado', 'Total', ...($conPercepcion ? ['Percepción S/'] : []), 'Condición'],
            'numericas' => [6, 7, 8, 9, ...($conPercepcion ? [10] : [])],
            // en Excel la serie, el número y el RUC son texto aunque solo tengan dígitos ("47691" no es un importe)
            'texto' => [2, 3, 4],
            'filas' => $compras->map(function (Compra $c) use ($importe, $conPercepcion) {
                [$serie, $numero] = self::partirSerieNumero($c->serie_numero);

                return [
                    $c->fecha->format('d/m/Y'),
                    trim((string) $c->tipo_comprobante_codigo),
                    $serie,
                    $numero,
                    trim((string) $c->proveedor?->ruc) ?: '—',
                    $c->proveedor?->razon_social ?? 'Sin proveedor',
                    $importe($c, 'total_gravado'),
                    $importe($c, 'total_igv'),
                    $importe($c, 'total_no_gravado'),
                    number_format((float) $c->total, 2, '.', ''),
                    // en blanco (no 0) en las compras sin percepción
                    ...($conPercepcion ? [$c->tienePercepcion() ? number_format((float) $c->percepcion_monto, 2, '.', '') : ''] : []),
                    $c->es_credito ? 'Crédito' : 'Contado',
                ];
            })->values(),
            'resumen' => [
                ['etiqueta' => 'Compras', 'valor' => (string) $compras->count()],
                ['etiqueta' => 'Base gravada', 'valor' => $suma('total_gravado')],
                ['etiqueta' => 'IGV', 'valor' => $suma('total_igv')],
                ['etiqueta' => 'No gravado', 'valor' => $suma('total_no_gravado')],
                ['etiqueta' => 'Total', 'valor' => $this->soles((float) $compras->sum(fn (Compra $c) => (float) $c->total))],
                ...($conPercepcion ? [['etiqueta' => 'Percepción', 'valor' => $this->soles((float) $compras->sum(fn (Compra $c) => (float) $c->percepcion_monto))]] : []),
                // el aviso se lee de corrido: "Sin base ni IGV · 3 compras" (la nota de abajo lo explica)
                ...($sinDesglose > 0 ? [['etiqueta' => 'Sin base ni IGV', 'valor' => $sinDesglose === 1 ? '1 compra' : "{$sinDesglose} compras"]] : []),
            ],
            // nota_excel: el aviso acompaña también al Excel (es el archivo que recibe el contador)
            ...($sinDesglose > 0 ? ['nota' => self::avisoSinDesglose($sinDesglose, $contableActivo), 'nota_excel' => true] : []),
        ];
    }

    /**
     * "F001-000123" => ['F001', '000123'] (se parte por el primer guion). Sin guion todo es el número.
     *
     * @return array{0: string, 1: string}
     */
    public static function partirSerieNumero(?string $serieNumero): array
    {
        $texto = trim((string) $serieNumero);
        $guion = strpos($texto, '-');

        if ($guion === false) {
            return ['', $texto];
        }

        return [trim(substr($texto, 0, $guion)), trim(substr($texto, $guion + 1))];
    }

    private static function avisoSinDesglose(int $cuantas, bool $contableActivo): string
    {
        $aviso = $cuantas === 1
            ? '1 compra sale con la base y el IGV en blanco porque se registró sin los datos para el contador. Para esa, tu contador toma los importes de la factura.'
            : "{$cuantas} compras salen con la base y el IGV en blanco porque se registraron sin los datos para el contador. Para esas, tu contador toma los importes de la factura.";

        $aviso .= ' Las sumas de arriba solo cuentan las compras que sí los tienen.';

        return $contableActivo
            ? $aviso
            : $aviso.' Para que las próximas salgan completas, activa «Datos para el contador en compras» en Configuración → Empresa.';
    }

    // ---------------------------------------------------------------

    /** Compras registradas de la empresa en el rango (por la fecha de la compra) y en las sucursales que se ven. */
    private function compras(string $empresaId, ?array $sucursalIds, string $desde, string $hasta): Builder
    {
        return Compra::query()
            ->where('compras.empresa_id', $empresaId)
            ->when($sucursalIds, fn ($q, $ids) => $q->whereIn('compras.sucursal_id', $ids))
            ->where('compras.estado', 'registrada')
            ->whereDate('compras.fecha', '>=', $desde)
            ->whereDate('compras.fecha', '<=', $hasta);
    }

    private function tipo(Compra $compra): string
    {
        $codigo = trim((string) $compra->tipo_comprobante_codigo);

        return $codigo === '' ? 'Sin documento' : (self::TIPOS[$codigo] ?? $codigo);
    }

    private function grafico(string $titulo, iterable $etiquetas, iterable $valores): ?array
    {
        $etiquetas = collect($etiquetas)->values();
        $valores = collect($valores)->map(fn ($v) => round((float) $v, 2))->values();

        if ($etiquetas->isEmpty()) {
            return null;
        }

        if ($etiquetas->count() > self::TOPE_GRAFICO) {
            $titulo .= ' (primeros '.self::TOPE_GRAFICO.')';
            $etiquetas = $etiquetas->take(self::TOPE_GRAFICO);
            $valores = $valores->take(self::TOPE_GRAFICO);
        }

        return ['titulo' => $titulo, 'etiquetas' => $etiquetas->all(), 'valores' => $valores->all(), 'horizontal' => true];
    }

    private function soles(float $valor): string
    {
        return 'S/ '.number_format($valor, 2);
    }

    private function numero(float $valor): string
    {
        return number_format($valor, 2);
    }

    private function cantidad(float $valor): string
    {
        return rtrim(rtrim(number_format($valor, 3), '0'), '.');
    }
}
