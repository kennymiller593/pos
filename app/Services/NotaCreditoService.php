<?php

namespace App\Services;

use App\Exceptions\ErrorDeNegocio;
use App\Models\Auditoria;
use App\Models\CapaCosto;
use App\Models\Comprobante;
use App\Models\ComprobanteDetalle;
use App\Models\MedioPago;
use App\Models\MovimientoCaja;
use App\Models\SerieCorrelativo;
use App\Models\Usuario;
use App\Support\Moneda;
use Illuminate\Support\Facades\DB;

class NotaCreditoService
{
    /** Motivos soportados del catálogo 09 de SUNAT. */
    public const MOTIVOS = [
        '01' => 'Anulación de la operación',
        '06' => 'Devolución total',
        '07' => 'Devolución por ítem',
    ];

    public function __construct(
        private readonly InventarioService $inventario,
        private readonly CajaService $caja,
        private readonly PuntosService $puntos,
        private readonly SerieService $series,
    ) {}

    /**
     * Emite una nota de crédito sobre una boleta o factura aceptada por SUNAT.
     * Repone el stock de lo devuelto, reduce la deuda si la venta fue al crédito
     * y registra la salida de caja por lo que se devuelve en efectivo.
     *
     * $datos ya validados: motivo (01|06|07), items[{detalle_id, cantidad, series?[ids de las unidades que vuelven]}] solo para 07.
     *
     * @throws ErrorDeNegocio
     */
    public function emitir(Comprobante $original, Usuario $usuario, array $datos): Comprobante
    {
        if (! in_array($original->tipo_comprobante_codigo, ['01', '03'], true)) {
            throw new ErrorDeNegocio('Las notas de crédito solo aplican a boletas o facturas.');
        }

        if ($original->estado !== 'emitido') {
            throw new ErrorDeNegocio('No se puede emitir una nota de crédito sobre un comprobante anulado.');
        }

        if (! in_array($original->sunat?->estado, ['aceptado', 'observado'], true)) {
            throw new ErrorDeNegocio('La nota de crédito solo procede cuando SUNAT ya aceptó el comprobante. Si aún no fue aceptado, usa la anulación.');
        }

        $motivo = $datos['motivo'];
        $original->load(['detalles.producto', 'detalles.presentacion', 'cuentaPorCobrar']);

        // equipos con serie / IMEI: una unidad de esta venta que ya reingresó por otro documento no puede volver otra vez
        $this->series->verificarSinReingresos($original->detalles->pluck('id')->all());

        $lineas = $motivo === '07'
            ? $this->lineasParciales($original, $datos['items'] ?? [])
            : $this->lineasTotales($original);

        $totales = $this->totalizar($lineas);
        $montoNota = $totales['total'];

        // la nota va en la moneda y con el tipo de cambio del comprobante que modifica
        $moneda = $original->monedaCodigo();
        $enDolares = $moneda === Moneda::USD;
        $tipoCambio = $enDolares ? (float) $original->tipo_cambio : 1.0;
        $simbolo = Moneda::simbolo($moneda);

        // lo acreditado (esta nota + las anteriores) no puede superar el total original
        $yaAcreditado = (float) Comprobante::query()
            ->where('comprobante_ref_id', $original->id)
            ->where('estado', 'emitido')
            ->sum('total');

        if ($yaAcreditado + $montoNota > (float) $original->total + 0.01) {
            $disponible = number_format((float) $original->total - $yaAcreditado, 2);

            throw new ErrorDeNegocio("Con esta nota se acreditaría más que el comprobante original (disponible: {$simbolo} {$disponible}).");
        }

        // el dinero: primero se descuenta de la deuda pendiente; lo demas sale de caja
        $cuenta = $original->cuentaPorCobrar;
        $saldoDeuda = $cuenta && $cuenta->estado !== 'pagado'
            ? round((float) $cuenta->monto_total - (float) $cuenta->monto_pagado, 2)
            : 0.0;
        // factura con detracción: el negocio solo cobró (o fió) el neto, así que el dinero de la nota es esa parte
        // (con retención del IGV, el total de la nota menos lo retenido sobre lo gravado que acredita)
        $baseGravadaNota = round($totales['gravado'] + $totales['igv'], 2);
        $dineroNota = $this->dineroDeLaNota($original, $montoNota, $yaAcreditado, $baseGravadaNota);
        $reduccionDeuda = round(min($dineroNota, max(0, $saldoDeuda)), 2);
        $aDevolver = round($dineroNota - $reduccionDeuda, 2);

        // el dinero vuelve por el medio elegido (por defecto, el de la venta);
        // solo el efectivo sale del cajon y por eso solo el efectivo se comprueba
        $medio = $datos['medio_pago_codigo'] ?? $this->medioDeLaVenta($original);
        $referencia = $datos['referencia'] ?? null;
        $apertura = null;

        if ($aDevolver > 0) {
            // lo cobrado en dólares se devuelve en dólares (y lo cobrado en soles, en soles)
            if (Moneda::normalizar(MedioPago::whereKey($medio)->value('moneda')) !== $moneda) {
                throw new ErrorDeNegocio($enDolares
                    ? 'Este comprobante es en dólares: la devolución sale por un medio de pago en dólares.'
                    : 'Este comprobante es en soles: la devolución sale por un medio de pago en soles.');
            }

            $apertura = $this->caja->aperturaDe($usuario);

            if (! $apertura) {
                $monto = number_format($aDevolver, 2);

                throw new ErrorDeNegocio("Para devolver {$simbolo} {$monto} al cliente necesitas tener una caja abierta.");
            }

            if ($medio === 'efectivo') {
                $disponible = $this->caja->resumen($apertura)['esperado'];

                if ($aDevolver > $disponible + 0.001) {
                    throw new ErrorDeNegocio(sprintf(
                        'No hay suficiente efectivo en caja para devolver S/ %s (disponible: S/ %s). Devuelve por otro medio o registra un ingreso.',
                        number_format($aDevolver, 2),
                        number_format($disponible, 2),
                    ));
                }
            }

            // los dólares en efectivo se guardan aparte de los soles: solo se devuelve lo que hay en dólares
            // (lo que entró menos lo que salió por ese medio en el turno), no su equivalente del cajón en soles
            if ($medio === 'efectivo_usd') {
                $fila = collect($this->caja->resumenPorMedio($apertura))->firstWhere('codigo', 'efectivo_usd');
                $disponible = max(0, (float) ($fila['origen'] ?? 0));

                if ($aDevolver > $disponible + 0.001) {
                    throw new ErrorDeNegocio(sprintf(
                        'No hay suficientes dólares en efectivo en caja para devolver US$ %s (disponible: US$ %s). Devuelve por otro medio de pago en dólares.',
                        number_format($aDevolver, 2),
                        number_format($disponible, 2),
                    ));
                }
            }
        }

        return DB::transaction(function () use ($original, $usuario, $motivo, $lineas, $totales, $montoNota, $dineroNota, $cuenta, $reduccionDeuda, $aDevolver, $apertura, $medio, $referencia, $moneda, $enDolares, $tipoCambio, $baseGravadaNota) {
            // con el original bloqueado se recalcula el tope: dos notas simultaneas no pueden acreditar de mas
            $bloqueado = Comprobante::lockForUpdate()->find($original->id);
            $acreditadoAhora = (float) Comprobante::query()
                ->where('comprobante_ref_id', $original->id)
                ->where('estado', 'emitido')
                ->sum('total');

            if (! $bloqueado || $bloqueado->estado !== 'emitido' || $acreditadoAhora + $montoNota > (float) $original->total + 0.01) {
                throw new ErrorDeNegocio('El comprobante cambió mientras emitías la nota (otra nota o una anulación se adelantó). Revisa y vuelve a intentarlo.');
            }

            // factura con detracción: el dinero de la nota depende de lo ya acreditado. Con el original bloqueado se
            // vuelve a calcular; si otra nota parcial entró en medio, el reparto de arriba ya no vale y se reintenta
            // (sin detracción el dinero es siempre el importe de la nota y esto nunca se cumple)
            if (abs($this->dineroDeLaNota($original, $montoNota, $acreditadoAhora, $baseGravadaNota) - $dineroNota) > 0.001) {
                throw new ErrorDeNegocio('El comprobante cambió mientras emitías la nota (otra nota o una anulación se adelantó). Revisa y vuelve a intentarlo.');
            }

            $serie = $this->tomarSerie($original);

            $nota = Comprobante::create([
                'empresa_id' => $original->empresa_id,
                'sucursal_id' => $original->sucursal_id,
                'caja_id' => $apertura?->caja_id,
                'apertura_id' => $apertura?->id,
                'cliente_id' => $original->cliente_id,
                'usuario_id' => $usuario->id,
                'tipo_comprobante_codigo' => '07',
                'serie' => $serie->serie,
                'correlativo' => $serie->correlativo,
                'fecha_emision' => now()->toDateString(),
                'hora_emision' => now()->toTimeString(),
                'moneda' => $moneda,
                'tipo_cambio' => $tipoCambio,
                'cliente_tipo_doc' => $original->cliente_tipo_doc,
                'cliente_numero_doc' => $original->cliente_numero_doc,
                'cliente_nombre' => $original->cliente_nombre,
                'cliente_direccion' => $original->cliente_direccion,
                'total_gravado' => $totales['gravado'],
                'total_exonerado' => $totales['exonerado'],
                'total_inafecto' => $totales['inafecto'],
                'total_igv' => $totales['igv'],
                'total_icbper' => $totales['icbper'],
                'total_descuentos' => $totales['descuentos'],
                'total' => $montoNota,
                'comprobante_ref_id' => $original->id,
                'motivo_nota' => $motivo,
                'es_credito' => false,
                'estado' => 'emitido',
                'origen' => 'online',
            ]);

            $detallesNota = [];
            foreach ($lineas as $linea) {
                $detallesNota[$linea['detalle']->id] = $this->registrarDetalleYReponerStock($nota, $linea, $usuario);
            }

            // las unidades con serie / IMEI vuelven a estar disponibles: todas en una nota total; en la devolución
            // por ítem, solo las elegidas (las demás siguen vendidas)
            if ($motivo !== '07') {
                $this->series->devolver(array_keys($detallesNota), 'devolucion', $nota->sucursal_id, $nota->id, $usuario, $detallesNota);
            } else {
                $elegidas = collect($lineas)->flatMap(fn ($l) => $l['series'] ?? [])->all();
                if ($elegidas !== []) {
                    $devueltas = $this->series->devolver(array_keys($detallesNota), 'devolucion', $nota->sucursal_id, $nota->id, $usuario, $detallesNota, $elegidas);
                    if ($devueltas !== count($elegidas)) {
                        throw new ErrorDeNegocio('Una de las unidades elegidas ya fue devuelta o ya no figura en esta venta. Vuelve a abrir la nota de crédito y elige de nuevo.');
                    }
                }
            }

            if ($reduccionDeuda > 0) {
                $cuenta->monto_total = round((float) $cuenta->monto_total - $reduccionDeuda, 2);

                if ((float) $cuenta->monto_pagado >= (float) $cuenta->monto_total - 0.001) {
                    $cuenta->estado = 'pagado';
                }

                $cuenta->save();
            }

            $numeroNota = "{$nota->serie}-{$nota->correlativo}";
            $numeroOriginal = "{$original->serie}-{$original->correlativo}";

            if ($aDevolver > 0) {
                MovimientoCaja::create([
                    'empresa_id' => $original->empresa_id,
                    'apertura_id' => $apertura->id,
                    'usuario_id' => $usuario->id,
                    'tipo' => 'egreso',
                    'concepto' => "Devolución por nota de crédito {$numeroNota} ({$numeroOriginal})",
                    // a caja siempre en soles; en dólares se guarda además lo devuelto en dólares, al tipo de cambio
                    // del comprobante (la nota revierte la venta al mismo cambio con que entró)
                    ...($enDolares
                        ? ['monto' => Moneda::enSoles($aDevolver, $tipoCambio), 'moneda' => $moneda, 'monto_origen' => $aDevolver, 'tipo_cambio' => $tipoCambio]
                        : ['monto' => $aDevolver]),
                    'medio_pago_codigo' => $medio,
                    'referencia' => $referencia,
                ]);
            }

            // lo devuelto ya no da puntos
            $this->puntos->porNotaCredito($nota, $original, $usuario);

            Auditoria::registrar($usuario, 'nota_credito.emitida', 'comprobante', $nota->id, [
                'nota' => $numeroNota,
                'modifica' => $numeroOriginal,
                'motivo' => self::MOTIVOS[$motivo] ?? $motivo,
                'total' => $montoNota,
                'devuelto' => $aDevolver,
                'medio' => $aDevolver > 0 ? $medio : null,
                'reduccion_deuda' => $reduccionDeuda,
                ...($enDolares ? ['moneda' => $moneda, 'tipo_cambio' => $tipoCambio] : []),
                // factura con detracción: la parte de la nota que nunca cobró el negocio (la depositó el cliente)
                ...($original->tieneDetraccion() ? ['detraccion_no_devuelta' => round($montoNota - $dineroNota, 2)] : []),
                // factura con retención del IGV: la parte de la nota que retuvo el cliente
                ...($original->tieneRetencion() ? ['retencion_no_devuelta' => round($montoNota - $dineroNota, 2)] : []),
            ]);

            return $nota;
        });
    }

    // ---------------------------------------------------------------

    /**
     * Dinero que mueve la nota (lo que baja de la deuda o sale de caja), en la moneda del comprobante. Sin
     * detracción es el importe de la nota. Con detracción el negocio solo cobró el neto: la nota mueve la misma
     * proporción (neto ÷ total). Se calcula sobre lo acumulado, para que varias notas parciales sumen exactamente
     * el neto y no se pierda ni sobre un céntimo.
     */
    private function dineroDeLaNota(Comprobante $original, float $montoNota, float $yaAcreditado, float $baseGravadaNota = 0.0): float
    {
        $total = (float) $original->total;

        if ((! $original->tieneDetraccion() && ! $original->tieneRetencion()) || $total <= 0) {
            return $montoNota;
        }

        // con retención del IGV el negocio también cobró el neto, pero lo retenido salió solo de lo gravado
        if ($original->tieneRetencion()) {
            return $this->dineroDeLaNotaConRetencion($original, $montoNota, $yaAcreditado, $baseGravadaNota);
        }

        $factor = $original->totalACobrar() / $total;
        $hasta = fn (float $acreditado) => round(round(min($acreditado, $total) * $factor, 6), 2);

        return max(0.0, round($hasta($yaAcreditado + $montoNota) - $hasta($yaAcreditado), 2));
    }

    /**
     * Factura con retención del IGV: la nota mueve su total menos el 3 % de lo gravado (valor + IGV) que acredita;
     * lo exonerado o inafecto de una factura mixta nunca llevó retención y se devuelve entero. Igual que con
     * detracción, se calcula sobre lo acumulado: varias notas suman exactamente el neto y la que termina de
     * acreditar la factura absorbe el céntimo.
     *
     * $baseGravadaNota: gravado + IGV de esta nota, en la moneda del comprobante.
     */
    private function dineroDeLaNotaConRetencion(Comprobante $original, float $montoNota, float $yaAcreditado, float $baseGravadaNota): float
    {
        $total = (float) $original->total;
        $retenido = (float) $original->retencion_monto;
        $base = $original->retencionBase();
        $porcentaje = (float) $original->retencion_porcentaje;

        // gravado + IGV ya acreditado por las notas anteriores
        $baseYaAcreditada = (float) Comprobante::query()
            ->where('comprobante_ref_id', $original->id)
            ->where('estado', 'emitido')
            ->sum(DB::raw('total_gravado + total_igv'));

        $hasta = function (float $acreditado, float $baseAcreditada) use ($total, $retenido, $base, $porcentaje): float {
            // con la factura acreditada entera, lo retenido que no se devuelve es exactamente lo retenido
            $retencion = $acreditado >= $total - 0.005
                ? $retenido
                : min($retenido, round(round(min($baseAcreditada, $base) * $porcentaje / 100, 6), 2));

            return round(min($acreditado, $total) - $retencion, 2);
        };

        return max(0.0, round($hasta($yaAcreditado + $montoNota, $baseYaAcreditada + $baseGravadaNota) - $hasta($yaAcreditado, $baseYaAcreditada), 2));
    }

    /** Medio con el que se cobro la venta (el de mayor importe si hubo varios); efectivo (de su moneda) si fue al credito. */
    private function medioDeLaVenta(Comprobante $original): string
    {
        // una devolución no se "paga" con el adelanto de un pedido: ese medio es interno
        return (string) ($original->pagos()
            ->whereNotIn('medio_pago_codigo', MedioPago::INTERNOS)
            ->selectRaw('medio_pago_codigo, SUM(monto) as total')
            ->groupBy('medio_pago_codigo')
            ->orderByDesc('total')
            ->value('medio_pago_codigo') ?? ($original->esDolares() ? 'efectivo_usd' : 'efectivo'));
    }

    /** Nota total: replica todas las líneas del comprobante original. */
    private function lineasTotales(Comprobante $original): array
    {
        return $original->detalles
            ->map(fn (ComprobanteDetalle $d) => $this->lineaDesdeDetalle($d, (float) $d->cantidad))
            ->all();
    }

    /** Nota parcial: solo los ítems elegidos, sin exceder lo aún no acreditado. */
    private function lineasParciales(Comprobante $original, array $items): array
    {
        if ($items === []) {
            throw new ErrorDeNegocio('Elige al menos un producto a devolver.');
        }

        $acreditadas = $this->cantidadesYaAcreditadas($original);
        // líneas que se vendieron eligiendo serie / IMEI y las unidades que siguen vendidas en cada una
        $ids = $original->detalles->pluck('id')->all();
        $conSerie = $this->series->detallesVendidosConSerie($ids);
        $vendidas = $this->series->vendidasPorDetalle($ids);
        $yaElegidas = [];

        return collect($items)->map(function (array $item) use ($original, $acreditadas, $conSerie, $vendidas, &$yaElegidas) {
            $detalle = $original->detalles->firstWhere('id', $item['detalle_id']);

            if (! $detalle) {
                throw new ErrorDeNegocio('Uno de los ítems no pertenece al comprobante.');
            }

            $cantidad = (float) $item['cantidad'];
            $clave = $detalle->producto_id.'|'.$detalle->presentacion_id;
            $disponible = round((float) $detalle->cantidad - ($acreditadas[$clave] ?? 0), 3);

            if ($cantidad <= 0 || $cantidad > $disponible + 0.001) {
                throw new ErrorDeNegocio("De \"{$detalle->descripcion}\" solo queda por acreditar {$disponible}.");
            }

            if (! $detalle->producto?->permite_fraccion && fmod($cantidad, 1) != 0) {
                throw new ErrorDeNegocio("\"{$detalle->descripcion}\" no permite cantidades fraccionadas.");
            }

            $linea = $this->lineaDesdeDetalle($detalle, $cantidad);

            // equipo con serie / IMEI: hay que decir QUÉ unidad vuelve, y debe seguir vendida en esta misma línea
            if (in_array($detalle->id, $conSerie, true)) {
                $elegidas = array_values(array_unique(array_map('strtolower', array_filter((array) ($item['series'] ?? []), 'is_string'))));
                $deLaLinea = ($vendidas->get($detalle->id) ?? collect())->pluck('id')->all();

                if (fmod($cantidad, 1) != 0 || count($elegidas) !== (int) $cantidad) {
                    throw new ErrorDeNegocio(sprintf('"%s" se vendió con serie / IMEI: elige %s (elegiste %d).', $detalle->descripcion, (int) $cantidad === 1 ? 'la unidad que vuelve' : 'las '.(int) $cantidad.' unidades que vuelven', count($elegidas)));
                }
                foreach ($elegidas as $serieId) {
                    if (! in_array($serieId, $deLaLinea, true) || isset($yaElegidas[$serieId])) {
                        throw new ErrorDeNegocio("Una de las unidades elegidas no es de \"{$detalle->descripcion}\" en esta venta o ya fue devuelta.");
                    }
                    $yaElegidas[$serieId] = true;
                }
                $linea['series'] = $elegidas;
            }

            return $linea;
        })->all();
    }

    /** Cantidades por producto/presentación ya incluidas en notas anteriores. */
    private function cantidadesYaAcreditadas(Comprobante $original): array
    {
        return ComprobanteDetalle::query()
            ->whereIn('comprobante_id', Comprobante::query()
                ->where('comprobante_ref_id', $original->id)
                ->where('estado', 'emitido')
                ->select('id'))
            ->get()
            ->groupBy(fn ($d) => $d->producto_id.'|'.$d->presentacion_id)
            ->map(fn ($grupo) => (float) $grupo->sum('cantidad'))
            ->all();
    }

    /** Importes proporcionales a la cantidad acreditada (incluye IGV y descuento). */
    private function lineaDesdeDetalle(ComprobanteDetalle $detalle, float $cantidad): array
    {
        $proporcion = (float) $detalle->cantidad > 0 ? $cantidad / (float) $detalle->cantidad : 0;

        return [
            'detalle' => $detalle,
            'cantidad' => $cantidad,
            'total' => round((float) $detalle->total * $proporcion, 2),
            'igv' => round((float) $detalle->igv * $proporcion, 2),
            // el ICBPER de las bolsas devueltas también se devuelve (cero si la línea no lo llevó)
            'icbper' => round((float) ($detalle->icbper ?? 0) * $proporcion, 2),
            'descuento' => round((float) $detalle->descuento * $proporcion, 2),
        ];
    }

    private function totalizar(array $lineas): array
    {
        $totales = ['gravado' => 0.0, 'exonerado' => 0.0, 'inafecto' => 0.0, 'igv' => 0.0, 'descuentos' => 0.0, 'total' => 0.0, 'icbper' => 0.0];

        foreach ($lineas as $linea) {
            $codigo = trim((string) $linea['detalle']->tipo_afectacion_codigo);

            if ($codigo === '10') {
                $totales['gravado'] += round($linea['total'] - $linea['igv'], 2);
            } else {
                $totales[$codigo === '20' ? 'exonerado' : 'inafecto'] += $linea['total'];
            }

            $totales['igv'] += $linea['igv'];
            $totales['descuentos'] += $linea['descuento'];
            // el total de la nota incluye el ICBPER, igual que el del comprobante que modifica
            $totales['icbper'] += $linea['icbper'] ?? 0;
            $totales['total'] += $linea['total'] + ($linea['icbper'] ?? 0);
        }

        return array_map(fn ($v) => round($v, 2), $totales);
    }

    /** Devuelve el id de la línea creada en la nota. */
    private function registrarDetalleYReponerStock(Comprobante $nota, array $linea, Usuario $usuario): string
    {
        /** @var ComprobanteDetalle $detalle */
        $detalle = $linea['detalle'];
        $cantidad = $linea['cantidad'];

        $detalleNota = $nota->detalles()->create([
            'empresa_id' => $nota->empresa_id,
            'producto_id' => $detalle->producto_id,
            'presentacion_id' => $detalle->presentacion_id,
            'lote_id' => $detalle->lote_id,
            'descripcion' => $detalle->descripcion,
            'unidad_codigo' => $detalle->unidad_codigo,
            'tipo_afectacion_codigo' => $detalle->tipo_afectacion_codigo,
            'cantidad' => $cantidad,
            'valor_unitario' => $detalle->valor_unitario,
            'precio_unitario' => $detalle->precio_unitario,
            'costo_unitario' => $detalle->costo_unitario,
            'descuento' => $linea['descuento'],
            'igv' => $linea['igv'],
            ...(($linea['icbper'] ?? 0) > 0 ? ['icbper' => $linea['icbper']] : []),
            'total' => $linea['total'],
        ]);

        $producto = $detalle->producto;

        if (! $producto || ! $producto->controla_stock) {
            return $detalleNota->id;
        }

        $factor = (float) ($detalle->presentacion?->factor_conversion ?? 1);
        $cantidadBase = round($cantidad * $factor, 3);
        $costoBase = $factor > 0 ? round((float) $detalle->costo_unitario / $factor, 6) : 0;

        $this->inventario->incrementarStock($nota->empresa_id, $producto->id, $nota->sucursal_id, $cantidadBase);

        // lo devuelto reingresa como una capa nueva al costo con el que salio,
        // para que el FIFO siga cuadrando
        CapaCosto::create([
            'empresa_id' => $nota->empresa_id,
            'producto_id' => $producto->id,
            'sucursal_id' => $nota->sucursal_id,
            'cantidad_inicial' => $cantidadBase,
            'cantidad_restante' => $cantidadBase,
            'costo_unitario' => $costoBase,
            'fecha_ingreso' => now(),
        ]);

        $this->inventario->registrarMovimiento(
            $nota->empresa_id,
            $nota->sucursal_id,
            $producto->id,
            'devolucion',
            $cantidadBase,
            $costoBase,
            $nota->id,
            $usuario->id,
        );

        return $detalleNota->id;
    }

    /**
     * Serie propia de la nota según el documento que modifica: FC01 para
     * facturas, BC01 para boletas (SUNAT exige que empiece con F o B).
     */
    private function tomarSerie(Comprobante $original): SerieCorrelativo
    {
        $prefijo = $original->tipo_comprobante_codigo === '01' ? 'FC' : 'BC';

        $serie = SerieCorrelativo::query()
            ->where('empresa_id', $original->empresa_id)
            ->where('sucursal_id', $original->sucursal_id)
            ->where('tipo_comprobante_codigo', '07')
            ->where('serie', 'like', "{$prefijo}%")
            ->lockForUpdate()
            ->first();

        if (! $serie) {
            // la serie es unica por empresa: cada sucursal toma la siguiente libre
            $mayorUsada = SerieCorrelativo::query()
                ->where('empresa_id', $original->empresa_id)
                ->where('tipo_comprobante_codigo', '07')
                ->where('serie', 'like', "{$prefijo}%")
                ->lockForUpdate()
                ->pluck('serie')
                ->map(fn (string $s) => (int) substr($s, 2))
                ->max() ?? 0;

            $serie = SerieCorrelativo::create([
                'empresa_id' => $original->empresa_id,
                'sucursal_id' => $original->sucursal_id,
                'tipo_comprobante_codigo' => '07',
                'serie' => $prefijo.str_pad((string) ($mayorUsada + 1), 2, '0', STR_PAD_LEFT),
                'correlativo' => 0,
            ]);
        }

        $serie->increment('correlativo');

        return $serie;
    }
}
