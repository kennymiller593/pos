<?php

namespace App\Services;

use App\Exceptions\ErrorDeNegocio;
use App\Models\AperturaCaja;
use App\Models\Auditoria;
use App\Models\Cliente;
use App\Models\Cobro;
use App\Models\Comprobante;
use App\Models\ComprobanteSunat;
use App\Models\CuentaPorCobrar;
use App\Models\DetalleConsumoCapa;
use App\Models\Empresa;
use App\Models\MedioPago;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\ProductoPresentacion;
use App\Models\SerieCorrelativo;
use App\Models\TipoAfectacionIgv;
use App\Models\Usuario;
use App\Support\DatoExtra;
use App\Support\DescripcionVenta;
use App\Support\DocumentoIdentidad;
use App\Support\Icbper;
use App\Support\Moneda;
use App\Support\OrdenCliente;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class VentaService
{
    private const IGV = 0.18;

    private const SERIES_POR_DEFECTO = ['00' => 'NV01', '03' => 'B001', '01' => 'F001', '09' => 'T001'];

    /** Dias calendario, contados desde la emision, en que SUNAT admite el envio (facturas 3, boletas 7). */
    private const PLAZO_ENVIO_DIAS = ['01' => 3, '03' => 7];

    /** Desde este importe la boleta debe identificar al comprador (Reglamento de Comprobantes de Pago). */
    private const BOLETA_EXIGE_DOCUMENTO_DESDE = 700.0;

    public function __construct(
        private readonly InventarioService $inventario,
        private readonly SunatService $sunat,
        private readonly SuscripcionService $suscripciones,
        private readonly PuntosService $puntos,
        private readonly SerieService $series,
        private readonly TipoCambioService $tipoCambio,
        private readonly DetraccionService $detracciones,
        private readonly RetencionService $retenciones,
    ) {}

    /**
     * Registra una venta completa: comprobante, detalles, FIFO, stock, kardex y pagos.
     *
     * $datos ya validados: tipo_comprobante_codigo, cliente_id?, es_credito,
     * items[{presentacion_id, cantidad, series?[id de cada unidad, solo en productos que controlan serie]}], pagos[{medio_pago_codigo, monto, referencia?}],
     * puntos_canjeados? (su valor ya viene repartido como descuento en los items),
     * abono?{medio_pago_codigo, monto, referencia?} solo con es_credito: lo que el cliente
     * paga ahora a cuenta; queda como cobro del turno y la deuda nace por el saldo.
     * adelanto?{monto, referencia?}: lo arma el controlador desde el pedido que se entrega (nunca viene
     * del cliente); ese dinero ya entró a caja el día que lo dejaron, aquí solo completa el total.
     * moneda? (PEN por defecto; USD solo si la empresa lo activó), tipo_cambio_manual? (solo vale si hoy no hay
     * tipo de cambio oficial), tipo_cambio_visto? (el que mostró la pantalla: si el del servidor es otro, se rechaza)
     * y tipo_cambio_resuelto? ([valor, ¿manual?], lo pone el controlador cuando ya lo resolvió fuera de su transacción). En dólares cada item trae su precio_unitario en dólares, los pagos y el abono van
     * en dólares con medios en dólares, y a caja entra el equivalente en soles.
     * detraccion? (solo empresas con la opción): ajuste del cajero a la detracción de una factura; ausente = se aplica
     * sola según los productos, ['aplicar' => false] = sin detracción, ['aplicar' => true, 'codigo', 'porcentaje'] = forzar.
     * Con detracción el cliente paga (o queda debiendo) el total menos lo detraído: pagos, abono y deuda van por ese neto.
     * retencion? (solo empresas con la opción): ['aplicar' => false] = no aplicar la retención del IGV que saldría sola
     * en una factura a un agente de retención; ausente = automático. Con retención también se cobra (o se fía) el neto.
     * orden_compra_cliente? (solo empresas con la opción): el n.º de orden de compra del cliente, para cualquier tipo
     * de comprobante; se imprime y, en factura y boleta, va al XML. Ausente = la venta queda como siempre.
     *
     * @throws ErrorDeNegocio
     */
    public function registrar(Usuario $usuario, AperturaCaja $apertura, array $datos): Comprobante
    {
        $empresaId = $usuario->empresa_id;
        $sucursalId = $apertura->caja->sucursal_id;
        $esCredito = (bool) $datos['es_credito'];

        $cliente = $this->resolverCliente($empresaId, $datos['cliente_id'] ?? null, $esCredito);

        $esRus = $usuario->empresa->esRus();
        if ($esRus && $datos['tipo_comprobante_codigo'] === '01') {
            throw new ErrorDeNegocio('Tu empresa está en el Nuevo RUS: solo puede emitir boletas, no facturas.');
        }

        // moneda del comprobante: soles salvo que la empresa venda en dólares y esta venta lo pida
        $moneda = Moneda::normalizar($datos['moneda'] ?? null);
        $enDolares = $moneda === Moneda::USD;
        $puntosCanjeados = (int) ($datos['puntos_canjeados'] ?? 0);
        $adelanto = round((float) ($datos['adelanto']['monto'] ?? 0), 2);
        $tipoCambio = 1.0;
        $tipoCambioManual = false;

        if ($enDolares) {
            if (! $usuario->empresa->moneda_usd_activo) {
                throw new ErrorDeNegocio('Tu empresa no tiene activada la venta en dólares. Actívala en Empresa o registra la venta en soles.');
            }
            if ($puntosCanjeados > 0) {
                throw new ErrorDeNegocio('El canje de puntos solo aplica a ventas en soles.');
            }
            if ($adelanto > 0 || filled($datos['pedido_id'] ?? null)) {
                throw new ErrorDeNegocio('Un pedido con adelanto se entrega en soles: no se puede cobrar en dólares.');
            }

            // quien llama con una transacción abierta lo trae ya resuelto (tipo_cambio_resuelto: [valor, ¿manual?]):
            // resolverlo puede consultar la API. Si no viene, se resuelve aquí
            [$tipoCambio, $tipoCambioManual] = $datos['tipo_cambio_resuelto'] ?? $this->tipoCambio->resolverConOrigen(
                $usuario->empresa,
                filled($datos['tipo_cambio_manual'] ?? null) ? (float) $datos['tipo_cambio_manual'] : null,
                filled($datos['tipo_cambio_visto'] ?? null) ? (float) $datos['tipo_cambio_visto'] : null,
            );
            $tipoCambio = (float) $tipoCambio;
            $tipoCambioManual = (bool) $tipoCambioManual;
        }

        // detracciones (opción por empresa): solo entonces se leen del producto su código y su porcentaje
        $conDetraccion = (bool) $usuario->empresa->detraccion_activo;
        $ajusteDetraccion = is_array($datos['detraccion'] ?? null) && $datos['detraccion'] !== [] ? $datos['detraccion'] : null;

        [$lineas, $totales] = $this->calcularLineas($empresaId, $datos['items'], $esRus, $moneda, $tipoCambio, $conDetraccion, (bool) $usuario->empresa->icbper_activo);
        // el ICBPER de las bolsas se cobra con la venta: sin bolsas (o sin la opción) es cero y el total no cambia
        $totalIcbper = round($totales['icbper'], 2);
        $totalVenta = round($totales['total'] + $totalIcbper, 2);
        $simbolo = Moneda::simbolo($moneda);

        // importe que el cliente debe pagar o que queda fiado: el total, menos la detracción si la factura la lleva
        // (la retención, etapa siguiente, solo tendrá que cambiar este valor)
        $totalACobrar = $totalVenta;

        // las reglas tributarias y la línea de crédito se miden en soles
        $this->validarClienteParaTipo($datos['tipo_comprobante_codigo'], $cliente, Moneda::enSoles($totalVenta, $tipoCambio));

        // detracción (SPOT): esa parte del total la deposita el cliente en el Banco de la Nación, no entra a caja
        // ni queda como deuda. Sin la opción y sin ajuste pedido, ni se consulta
        $detraccion = null;
        $detraccionResuelta = null;
        if ($conDetraccion || $ajusteDetraccion !== null) {
            $detraccionResuelta = $this->detracciones->resolver($usuario->empresa, $datos['tipo_comprobante_codigo'], $lineas, $totalVenta, $tipoCambio, $moneda, $ajusteDetraccion, $usuario);
            $detraccion = $detraccionResuelta['detraccion'];

            if ($detraccion) {
                $totalACobrar = round($totalVenta - $detraccion['monto_moneda'], 2);
            }
        }

        // retención del IGV (opción por empresa): en una factura a un agente de retención, el 3 % se lo queda el
        // cliente para pagarlo a SUNAT; no entra a caja ni queda como deuda. Nunca junto con la detracción.
        // Sin la opción no se consulta nada
        $retencion = null;
        $retencionResuelta = null;
        if ($usuario->empresa->retencion_activo) {
            $ajusteRetencion = is_array($datos['retencion'] ?? null) && $datos['retencion'] !== [] ? $datos['retencion'] : null;
            $retencionResuelta = $this->retenciones->resolver($usuario->empresa, $datos['tipo_comprobante_codigo'], $cliente, $totales, $totalVenta, $tipoCambio, $detraccion, $ajusteRetencion, $usuario);
            $retencion = $retencionResuelta['retencion'];

            if ($retencion) {
                $totalACobrar = round($totalVenta - $retencion['monto'], 2);
            }
        }

        // n.º de orden de compra del cliente (opción por empresa): sin la opción, o sin el dato, no se guarda nada
        $ordenCliente = isset($datos['orden_compra_cliente']) && $usuario->empresa->orden_cliente_activo
            ? OrdenCliente::normalizar($datos['orden_compra_cliente'])
            : null;

        // dato adicional de la venta (opción por empresa, con nombre propio: "Placa"…): se guarda con el nombre que
        // tiene hoy, para que el comprobante lo conserve aunque la empresa lo cambie después
        $datoExtraNombre = DatoExtra::nombreDe($usuario->empresa);
        $datoExtraValor = $datoExtraNombre !== null ? DatoExtra::valor($datos['dato_extra'] ?? null) : null;

        $this->puntos->validarCanje($usuario->empresa, $cliente, $puntosCanjeados, (float) $totales['descuentos']);

        // "paga ahora, a cuenta": solo lo que queda fiado consume la linea de credito
        $abono = $esCredito ? $this->normalizarAbono($datos['abono'] ?? null, $totalACobrar) : null;
        $saldoCredito = round($totalACobrar - ($abono['monto'] ?? 0), 2);
        $saldoCreditoSoles = Moneda::enSoles($saldoCredito, $tipoCambio);

        if ($esCredito) {
            if ($adelanto > 0) {
                throw new ErrorDeNegocio('Un pedido con adelanto se entrega al contado: el saldo se cobra ahora.');
            }
            $this->validarLineaDeCredito($cliente, $saldoCreditoSoles);
            $datos['pagos'] = [];
            $this->validarMonedaDeMedios($abono ? [$abono] : [], $moneda);
        } else {
            // con detracción se cobra el neto: los dos errores propios de ese caso se explican aquí, con sus importes;
            // cualquier otro lo da validarPagos con su mensaje de siempre
            if ($detraccion) {
                // adelanto mayor que la venta entera: el mensaje de siempre, pero con el total real (no el neto)
                if ($adelanto > $totalVenta + 0.01) {
                    throw new ErrorDeNegocio(sprintf(
                        'El adelanto del pedido (S/ %s) supera el total de la venta (S/ %s). Vuelve a cargar el pedido completo o anúlalo y devuelve la diferencia.',
                        number_format($adelanto, 2), number_format($totalVenta, 2),
                    ));
                }

                // pedido cuyo adelanto cabía en el total pero no en el neto: el negocio ya recibió más de lo que le toca
                if ($adelanto > $totalACobrar + 0.01 && $adelanto <= $totalVenta + 0.01) {
                    throw new ErrorDeNegocio(sprintf(
                        'El adelanto de este pedido (%s) es mayor que lo que el cliente te paga con la detracción (%s). Para entregarlo, emite una boleta o quita la detracción de esta factura.',
                        Moneda::formato($adelanto, $moneda), Moneda::formato($totalACobrar, $moneda),
                    ));
                }

                $totalPagos = round((float) collect($datos['pagos'] ?? [])->sum('monto'), 2);
                if ($adelanto <= $totalACobrar + 0.01 && abs($totalPagos + $adelanto - $totalACobrar) > 0.01) {
                    throw new ErrorDeNegocio(sprintf(
                        'Esta factura lleva detracción: el cliente te paga %s (total %s menos la detracción de S/ %s, que deposita en el Banco de la Nación). Los pagos registrados no coinciden con ese importe.',
                        Moneda::formato($totalACobrar, $moneda), Moneda::formato($totalVenta, $moneda), number_format($detraccion['monto'], 2),
                    ));
                }
            }

            // con retención pasa lo mismo: se cobra el neto y sus dos errores propios se explican con sus importes
            if ($retencion) {
                if ($adelanto > $totalVenta + 0.01) {
                    throw new ErrorDeNegocio(sprintf(
                        'El adelanto del pedido (S/ %s) supera el total de la venta (S/ %s). Vuelve a cargar el pedido completo o anúlalo y devuelve la diferencia.',
                        number_format($adelanto, 2), number_format($totalVenta, 2),
                    ));
                }

                if ($adelanto > $totalACobrar + 0.01) {
                    throw new ErrorDeNegocio(sprintf(
                        'El adelanto de este pedido (%s) es mayor que lo que el cliente te paga con la retención (%s). Para entregarlo, emite una boleta o no apliques la retención en esta factura.',
                        Moneda::formato($adelanto, $moneda), Moneda::formato($totalACobrar, $moneda),
                    ));
                }

                $totalPagos = round((float) collect($datos['pagos'] ?? [])->sum('monto'), 2);
                if (abs($totalPagos + $adelanto - $totalACobrar) > 0.01) {
                    throw new ErrorDeNegocio(sprintf(
                        'Esta factura lleva retención: el cliente te paga %s (total %s menos la retención de %s, que él paga a SUNAT a tu nombre). Los pagos registrados no coinciden con ese importe.',
                        Moneda::formato($totalACobrar, $moneda), Moneda::formato($totalVenta, $moneda), Moneda::formato($retencion['monto'], $moneda),
                    ));
                }
            }

            $this->validarPagos($datos['pagos'] ?? [], $totalACobrar, $adelanto, $simbolo);
            $this->validarMonedaDeMedios($datos['pagos'] ?? [], $moneda);
        }

        $this->validarStock($lineas, $sucursalId);
        $this->validarSeries($lineas);
        // las notas de venta son ilimitadas en todos los planes: el cupo del mes es de comprobantes electrónicos
        if ($datos['tipo_comprobante_codigo'] !== '00') {
            $this->suscripciones->verificarLimite($usuario->empresa, 'comprobantes');
        }

        return DB::transaction(function () use ($datos, $lineas, $totales, $totalVenta, $totalIcbper, $totalACobrar, $abono, $saldoCreditoSoles, $adelanto, $apertura, $usuario, $empresaId, $sucursalId, $cliente, $esCredito, $puntosCanjeados, $moneda, $enDolares, $tipoCambio, $tipoCambioManual, $detraccion, $detraccionResuelta, $retencion, $retencionResuelta, $ordenCliente, $datoExtraNombre, $datoExtraValor) {
            // dentro de la transaccion se vuelve a validar con bloqueo: dos cajas vendiendo
            // el mismo producto a la vez se serializan aqui y la segunda ve el stock real
            $this->validarStock($lineas, $sucursalId, bloquear: true);

            // productos con serie / IMEI: las unidades elegidas se toman con bloqueo (dos cajas no venden la misma)
            foreach ($lineas as $i => $linea) {
                if ($linea['series'] !== []) {
                    $lineas[$i]['series_reservadas'] = $this->series->reservarParaVenta($linea['series'], $linea['producto']->id, $sucursalId);
                }
            }

            if ($esCredito) {
                $this->validarLineaDeCredito($cliente, $saldoCreditoSoles, bloquear: true);
            }

            // con el cliente bloqueado: dos cajas no canjean los mismos puntos a la vez
            $this->puntos->validarCanje($usuario->empresa, $cliente, $puntosCanjeados, (float) $totales['descuentos'], bloquear: true);

            $aperturaViva = AperturaCaja::lockForUpdate()->find($apertura->id);
            if (! $aperturaViva || $aperturaViva->cerrada_en) {
                throw new ErrorDeNegocio('Tu caja ya está cerrada. Ábrela de nuevo para seguir vendiendo.');
            }

            $serie = $this->tomarCorrelativo($empresaId, $sucursalId, $apertura->caja_id, $datos['tipo_comprobante_codigo']);

            $comprobante = Comprobante::create([
                'empresa_id' => $empresaId,
                'sucursal_id' => $sucursalId,
                'caja_id' => $apertura->caja_id,
                'apertura_id' => $apertura->id,
                'cliente_id' => $cliente?->id,
                'usuario_id' => $usuario->id,
                'tipo_comprobante_codigo' => $datos['tipo_comprobante_codigo'],
                'serie' => $serie->serie,
                'correlativo' => $serie->correlativo,
                'fecha_emision' => now()->toDateString(),
                'hora_emision' => now()->toTimeString(),
                'moneda' => $moneda,
                'tipo_cambio' => $tipoCambio,
                'cliente_tipo_doc' => $cliente?->tipo_documento_codigo,
                'cliente_numero_doc' => $cliente?->numero_documento,
                'cliente_nombre' => $cliente?->nombre,
                'cliente_direccion' => $cliente?->direccion,
                'total_gravado' => round($totales['gravado'], 2),
                'total_exonerado' => round($totales['exonerado'], 2),
                'total_inafecto' => round($totales['inafecto'], 2),
                'total_igv' => round($totales['igv'], 2),
                'total_icbper' => $totalIcbper,
                'total_descuentos' => round($totales['descuentos'], 2),
                'total' => $totalVenta,
                'es_credito' => $esCredito,
                // fecha de pago acordada: solo al crédito y solo si se indicó (sin ella la columna ni se escribe)
                ...($esCredito && filled($datos['fecha_vencimiento'] ?? null) ? ['fecha_vencimiento' => $datos['fecha_vencimiento']] : []),
                'estado' => 'emitido',
                'origen' => 'online',
                // solo si la empresa lo usa; si no se indicó, la venta es de tienda
                'canal_venta' => $usuario->empresa->canal_venta_activo ? ($datos['canal_venta'] ?? 'tienda') : null,
                // solo en facturas sujetas a detracción: sin ella estas columnas ni se escriben
                ...($detraccion ? [
                    'detraccion_codigo' => $detraccion['codigo'],
                    'detraccion_porcentaje' => $detraccion['porcentaje'],
                    'detraccion_monto' => $detraccion['monto'],
                    'detraccion_monto_moneda' => $detraccion['monto_moneda'],
                    'detraccion_cuenta' => $detraccion['cuenta'],
                    'detraccion_medio_pago' => $detraccion['medio_pago'],
                ] : []),
                // solo en facturas con retención del IGV: sin ella estas columnas ni se escriben
                ...($retencion ? [
                    'retencion_porcentaje' => $retencion['porcentaje'],
                    'retencion_monto' => $retencion['monto'],
                ] : []),
                // solo si la venta trae el n.º de orden de compra del cliente: sin él la columna ni se escribe
                ...($ordenCliente !== null ? ['orden_compra_cliente' => $ordenCliente] : []),
                // solo si la venta trae el dato adicional: sin él las columnas ni se escriben
                ...($datoExtraValor !== null ? ['dato_extra_nombre' => $datoExtraNombre, 'dato_extra_valor' => $datoExtraValor] : []),
            ]);

            if ($esCredito) {
                $cuenta = CuentaPorCobrar::create([
                    'empresa_id' => $empresaId,
                    'comprobante_id' => $comprobante->id,
                    'cliente_id' => $cliente->id,
                    'monto_total' => $totalACobrar,
                    'monto_pagado' => $abono['monto'] ?? 0,
                    'estado' => $abono ? 'parcial' : 'pendiente',
                    // la deuda va en la moneda del comprobante
                    ...($enDolares ? ['moneda' => $moneda, 'tipo_cambio' => $tipoCambio] : []),
                ]);

                if ($abono) {
                    $this->registrarAbonoInicial($cuenta, $abono, $apertura, $usuario, $moneda, $tipoCambio);
                }
            }

            foreach ($lineas as $linea) {
                $this->registrarDetalle($comprobante, $linea, $sucursalId, $usuario);
            }

            // "Guardar también en el producto": el nombre y el precio escritos en la venta pasan al catálogo
            $this->guardarEnProductos($lineas, $usuario, $enDolares);

            // constancia de las lineas vendidas con precio distinto al de lista
            $editadas = collect($lineas)
                ->filter(fn ($l) => abs($l['precio_unitario'] - $l['precio_lista']) >= 0.005)
                ->map(fn ($l) => [
                    'producto' => $l['producto']->nombre,
                    'precio_lista' => $l['precio_lista'],
                    'precio_cobrado' => $l['precio_unitario'],
                ])
                ->values();

            if ($editadas->isNotEmpty()) {
                Auditoria::registrar($usuario, 'venta.precio_modificado', 'comprobante', $comprobante->id, [
                    'comprobante' => "{$comprobante->serie}-{$comprobante->correlativo}",
                    'lineas' => $editadas->all(),
                    // en dólares los dos precios van en dólares (el de lista, convertido con el tipo de cambio)
                    ...($enDolares ? ['moneda' => $moneda, 'tipo_cambio' => $tipoCambio] : []),
                ]);
            }

            // sin tipo de cambio oficial se usó el que escribió el usuario: queda constancia
            if ($tipoCambioManual) {
                Auditoria::registrar($usuario, 'venta.tipo_cambio_manual', 'comprobante', $comprobante->id, [
                    'comprobante' => "{$comprobante->serie}-{$comprobante->correlativo}",
                    'tipo_cambio' => $tipoCambio,
                    'total' => $totalVenta,
                ]);
            }

            // el cajero quitó o cambió la detracción que aplicaba sola: queda constancia del antes y el después
            if ($detraccionResuelta && $detraccionResuelta['ajustada']) {
                $resumen = fn (?array $d) => $d ? ['codigo' => $d['codigo'], 'porcentaje' => $d['porcentaje']] : null;

                Auditoria::registrar($usuario, 'venta.detraccion_ajustada', 'comprobante', $comprobante->id, [
                    'comprobante' => "{$comprobante->serie}-{$comprobante->correlativo}",
                    'total' => $totalVenta,
                    'antes' => $resumen($detraccionResuelta['automatica']),
                    'despues' => $detraccion ? [...$resumen($detraccion), 'monto' => $detraccion['monto']] : null,
                    ...($enDolares ? ['moneda' => $moneda, 'tipo_cambio' => $tipoCambio] : []),
                ]);
            }

            // el cajero no aplicó la retención que salía sola: queda constancia de cuánto era
            if ($retencionResuelta && $retencionResuelta['ajustada']) {
                Auditoria::registrar($usuario, 'venta.retencion_no_aplicada', 'comprobante', $comprobante->id, [
                    'comprobante' => "{$comprobante->serie}-{$comprobante->correlativo}",
                    'cliente' => $cliente?->nombre,
                    'total' => $totalVenta,
                    'porcentaje' => $retencionResuelta['automatica']['porcentaje'],
                    'retencion' => $retencionResuelta['automatica']['monto'],
                    ...($enDolares ? ['moneda' => $moneda, 'tipo_cambio' => $tipoCambio] : []),
                ]);
            }

            foreach ($datos['pagos'] as $pago) {
                Pago::create([
                    'empresa_id' => $empresaId,
                    'comprobante_id' => $comprobante->id,
                    'apertura_id' => $apertura->id,
                    'usuario_id' => $usuario->id,
                    'medio_pago_codigo' => $pago['medio_pago_codigo'],
                    ...$this->importeDeCaja(round((float) $pago['monto'], 2), $moneda, $tipoCambio),
                    'referencia' => $pago['referencia'] ?? null,
                ]);
            }

            // el adelanto del pedido completa el total de la venta pero SIN apertura: ese dinero ya entró a caja
            // como ingreso el día que lo dejaron (CajaService y el historial solo suman los pagos del turno)
            if ($adelanto > 0) {
                Pago::create([
                    'empresa_id' => $empresaId,
                    'comprobante_id' => $comprobante->id,
                    'apertura_id' => null,
                    'usuario_id' => $usuario->id,
                    'medio_pago_codigo' => MedioPago::ADELANTO,
                    'monto' => $adelanto,
                    'referencia' => $datos['adelanto']['referencia'] ?? null,
                ]);
            }

            $this->puntos->porVenta($comprobante, $cliente, $puntosCanjeados, $usuario);

            return $comprobante;
        });
    }

    /**
     * Anula un comprobante: repone stock y capas, retira pagos y elimina la deuda si la hubiera.
     *
     * Devuelve 'anulado' si la anulación se completó, o 'baja_pendiente' si SUNAT
     * recibió la baja pero aún la procesa: en ese caso el comprobante sigue
     * emitido y la anulación interna se completa al confirmarla.
     *
     * @throws ErrorDeNegocio
     */
    public function anular(Comprobante $comprobante, Usuario $usuario, string $motivo): string
    {
        $this->validarAnulable($comprobante);

        // un comprobante electronico ya aceptado exige comunicar la baja a SUNAT
        // antes de anularlo internamente (si SUNAT no la recibe o la rechaza, se aborta)
        if (in_array($comprobante->tipo_comprobante_codigo, ['01', '03'], true)) {
            $registro = $this->sunat->solicitarBaja($comprobante, $motivo, $usuario->id);

            if ($registro->estado === 'baja_pendiente') {
                return 'baja_pendiente';
            }
        }

        $this->completarAnulacion($comprobante, $usuario, $motivo);

        return 'anulado';
    }

    /**
     * Vuelve a consultar una baja en proceso y, si SUNAT la confirmó,
     * completa la anulación interna con el motivo y el usuario que la pidieron.
     */
    public function confirmarBajaPendiente(Comprobante $comprobante): ComprobanteSunat
    {
        $registro = $this->sunat->consultarBaja($comprobante);

        if ($registro->estado === 'baja' && $comprobante->fresh()->estado === 'emitido') {
            $baja = (array) ($comprobante->sunat_respuesta['baja'] ?? []);
            $usuario = Usuario::find($baja['usuario_id'] ?? null) ?? $comprobante->usuario;

            $this->completarAnulacion($comprobante, $usuario, (string) ($baja['motivo'] ?? 'Baja confirmada por SUNAT'));
        }

        return $registro;
    }

    /**
     * Convierte una nota de venta ya cobrada en boleta o factura electrónica:
     * el mismo comprobante toma el tipo, la serie y el correlativo nuevos y
     * conserva detalles, pagos, stock y caja. Solo dentro del plazo en que
     * SUNAT admite el envío contado desde la fecha de la venta.
     *
     * @throws ErrorDeNegocio
     */
    public function convertir(Comprobante $comprobante, Usuario $usuario, string $tipo, ?string $clienteId): Comprobante
    {
        if (! isset(self::PLAZO_ENVIO_DIAS[$tipo])) {
            throw new ErrorDeNegocio('Solo se puede convertir en boleta o factura.');
        }

        if ($comprobante->tipo_comprobante_codigo !== '00') {
            throw new ErrorDeNegocio('Solo una nota de venta se puede convertir en comprobante electrónico.');
        }

        if ($comprobante->estado !== 'emitido') {
            throw new ErrorDeNegocio('Una nota de venta anulada no se puede convertir.');
        }

        if (! $comprobante->empresa->facturacion_electronica) {
            throw new ErrorDeNegocio('Activa la facturación electrónica en Empresa para emitir boletas y facturas.');
        }

        if ($comprobante->empresa->esRus()) {
            if ($tipo === '01') {
                throw new ErrorDeNegocio('Tu empresa está en el Nuevo RUS: solo puede emitir boletas, no facturas.');
            }
            if ((float) $comprobante->total_igv > 0) {
                throw new ErrorDeNegocio('Esta nota de venta se registró con IGV (antes de pasar al Nuevo RUS). Registra una venta nueva para emitir la boleta.');
            }
        }

        $dias = $comprobante->fecha_emision->startOfDay()->diffInDays(now()->startOfDay());
        if ($dias > self::PLAZO_ENVIO_DIAS[$tipo]) {
            throw new ErrorDeNegocio(sprintf(
                'Ya pasaron %d días desde la venta: SUNAT solo admite %s hasta %d días después. Registra una venta nueva.',
                $dias,
                $tipo === '01' ? 'facturas' : 'boletas',
                self::PLAZO_ENVIO_DIAS[$tipo],
            ));
        }

        $cliente = $clienteId
            ? $this->resolverCliente($comprobante->empresa_id, $clienteId, false)
            : $comprobante->cliente;

        $this->validarClienteParaTipo($tipo, $cliente, $comprobante->totalEnSoles());

        // la nota de venta ya se cobró completa: como factura con detracción el cliente habría pagado solo el neto
        // (solo se consulta en empresas con la opción y al pasar a factura)
        if ($tipo === '01' && $comprobante->empresa->detraccion_activo) {
            $lineas = $comprobante->detalles()->with('producto:id,detraccion_codigo,detraccion_porcentaje')->get(['id', 'comprobante_id', 'producto_id']);

            if ($this->detracciones->quedariaSujeta($comprobante->empresa, $tipo, $lineas, $comprobante->totalEnSoles())) {
                throw new ErrorDeNegocio('Esta venta quedaría con detracción y ya está registrada por su total. Anúlala y emite la factura desde el POS.');
            }
        }

        // lo mismo con la retención del IGV: a un agente de retención la factura se le cobra por el neto
        // (solo se consulta en empresas con la opción y al pasar a factura)
        if ($tipo === '01' && $comprobante->empresa->retencion_activo
            && $this->retenciones->quedariaSujeta($comprobante->empresa, $tipo, $cliente, (float) $comprobante->total_igv, $comprobante->totalEnSoles())) {
            throw new ErrorDeNegocio('Esta venta quedaría con retención y ya está registrada por su total. Anúlala y emite la factura desde el POS.');
        }

        return DB::transaction(function () use ($comprobante, $usuario, $tipo, $cliente) {
            $bloqueado = Comprobante::lockForUpdate()->find($comprobante->id);

            if (! $bloqueado || $bloqueado->tipo_comprobante_codigo !== '00' || $bloqueado->estado !== 'emitido') {
                throw new ErrorDeNegocio('Esta nota de venta ya fue convertida o anulada.');
            }

            $origen = "{$comprobante->serie}-".str_pad($comprobante->correlativo, 6, '0', STR_PAD_LEFT);
            $serie = $this->tomarCorrelativo($comprobante->empresa_id, $comprobante->sucursal_id, $comprobante->caja_id, $tipo);

            $comprobante->forceFill([
                'tipo_comprobante_codigo' => $tipo,
                'serie' => $serie->serie,
                'correlativo' => $serie->correlativo,
                'cliente_id' => $cliente?->id,
                'cliente_tipo_doc' => $cliente?->tipo_documento_codigo,
                'cliente_numero_doc' => $cliente?->numero_documento,
                'cliente_nombre' => $cliente?->nombre,
                'cliente_direccion' => $cliente?->direccion,
                'sunat_respuesta' => array_merge((array) $comprobante->sunat_respuesta, ['convertido_de' => $origen]),
            ])->save();

            Auditoria::registrar($usuario, 'comprobante.convertido', 'comprobante', $comprobante->id, [
                'de' => $origen,
                'a' => "{$serie->serie}-".str_pad($serie->correlativo, 6, '0', STR_PAD_LEFT),
                'tipo' => $tipo,
                'total' => (float) $comprobante->total,
            ]);

            return $comprobante;
        });
    }

    /**
     * Vuelve a enviar a SUNAT un comprobante rechazado con el mismo número:
     * SUNAT no registra los rechazados, así que basta corregir los datos del
     * cliente (se toman de nuevo de su ficha) y reenviar.
     *
     * @throws ErrorDeNegocio
     */
    public function reemitir(Comprobante $comprobante): ComprobanteSunat
    {
        if ($comprobante->estado !== 'emitido') {
            throw new ErrorDeNegocio('Un comprobante anulado no se reenvía.');
        }

        if ($comprobante->sunat?->estado !== 'rechazado') {
            throw new ErrorDeNegocio('Solo un comprobante rechazado por SUNAT se corrige y reenvía; los pendientes usan "Enviar".');
        }

        $cliente = $comprobante->cliente;

        if ($cliente) {
            $comprobante->forceFill([
                'cliente_tipo_doc' => $cliente->tipo_documento_codigo,
                'cliente_numero_doc' => $cliente->numero_documento,
                'cliente_nombre' => $cliente->nombre,
                'cliente_direccion' => $cliente->direccion,
            ]);
        }

        // el comprobante conserva el tipo original; si es una nota de credito se valida como su referencia
        $tipoParaValidar = $comprobante->tipo_comprobante_codigo === '07'
            ? (string) $comprobante->comprobanteRef?->tipo_comprobante_codigo
            : $comprobante->tipo_comprobante_codigo;

        $this->validarClienteParaTipo($tipoParaValidar, $cliente, $comprobante->totalEnSoles());
        $comprobante->save();

        return $this->sunat->emitir($comprobante->fresh(['empresa', 'sucursal', 'detalles']));
    }

    /**
     * Reglas del Reglamento de Comprobantes de Pago sobre el adquirente:
     * la factura exige RUC válido; la boleta identifica al cliente desde
     * S/ 700; y cualquier documento informado debe tener el formato correcto.
     *
     * $total va en soles (un comprobante en dólares se mide con su tipo de cambio).
     *
     * @throws ErrorDeNegocio
     */
    private function validarClienteParaTipo(string $tipo, ?Cliente $cliente, float $total): void
    {
        if ($tipo === '00') {
            return;
        }

        $tipoDoc = trim((string) $cliente?->tipo_documento_codigo);
        $numeroDoc = trim((string) $cliente?->numero_documento);
        $identificado = $cliente && $tipoDoc !== DocumentoIdentidad::SIN_DOCUMENTO && $numeroDoc !== '';

        if ($tipo === '01') {
            if (! $cliente || $tipoDoc !== DocumentoIdentidad::RUC) {
                throw new ErrorDeNegocio('La factura necesita un cliente con RUC. Selecciónalo o créalo desde el buscador de clientes.');
            }

            if (! DocumentoIdentidad::rucValido($numeroDoc)) {
                throw new ErrorDeNegocio("El RUC de \"{$cliente->nombre}\" ({$numeroDoc}) no es válido. Corrígelo en Clientes antes de facturar.");
            }

            return;
        }

        if ($total >= self::BOLETA_EXIGE_DOCUMENTO_DESDE && ! $identificado) {
            throw new ErrorDeNegocio(sprintf(
                'Las boletas desde S/ %s deben identificar al cliente con su DNI u otro documento.',
                number_format(self::BOLETA_EXIGE_DOCUMENTO_DESDE, 2),
            ));
        }

        if ($identificado && ! DocumentoIdentidad::esValido($tipoDoc, $numeroDoc)) {
            throw new ErrorDeNegocio(sprintf(
                'El %s de "%s" (%s) no es válido: %s Corrígelo en Clientes.',
                DocumentoIdentidad::nombre($tipoDoc),
                $cliente->nombre,
                $numeroDoc,
                DocumentoIdentidad::mensaje($tipoDoc),
            ));
        }
    }

    /** @throws ErrorDeNegocio */
    private function validarAnulable(Comprobante $comprobante): void
    {
        if ($comprobante->estado !== 'emitido') {
            throw new ErrorDeNegocio('Este comprobante ya está anulado.');
        }

        if ($comprobante->tipo_comprobante_codigo === '07') {
            throw new ErrorDeNegocio('Una nota de crédito no se puede anular.');
        }

        // el abono dejado en la propia venta se revierte con ella; un cobro posterior ya no
        $cuenta = $comprobante->cuentaPorCobrar;
        if ($cuenta && $cuenta->cobros()->where('abono_inicial', false)->exists()) {
            throw new ErrorDeNegocio('No se puede anular: la venta al crédito ya tiene cobros registrados.');
        }

        // lo devuelto por una nota de credito ya repuso stock y dinero: anular encima lo duplicaria
        if ($comprobante->notas()->where('estado', 'emitido')->exists()) {
            throw new ErrorDeNegocio('No se puede anular: este comprobante ya tiene notas de crédito emitidas.');
        }

        // equipos con serie / IMEI: si una unidad de esta venta ya reingresó por otro documento, reponerla de nuevo
        // dejaría stock sin serie. Se comprueba aquí, antes de comunicar la baja a SUNAT
        $this->series->verificarSinReingresos($comprobante->detalles()->pluck('id')->all());
    }

    /** Parte interna de la anulación: stock, capas, pagos, deuda y estado. */
    private function completarAnulacion(Comprobante $comprobante, Usuario $usuario, string $motivo): void
    {
        DB::transaction(function () use ($comprobante, $usuario, $motivo) {
            // se vuelve a leer con bloqueo: dos anulaciones simultaneas no deben reponer el stock dos veces
            $bloqueado = Comprobante::lockForUpdate()->find($comprobante->id);

            if (! $bloqueado || $bloqueado->estado !== 'emitido') {
                throw new ErrorDeNegocio('Este comprobante ya está anulado.');
            }

            $comprobante->load(['detalles.presentacion', 'detalles.producto']);

            foreach ($comprobante->detalles as $detalle) {
                $producto = $detalle->producto;
                if (! $producto || ! $producto->controla_stock) {
                    continue;
                }

                $factor = (float) ($detalle->presentacion?->factor_conversion ?? 1);
                $cantidadBase = round((float) $detalle->cantidad * $factor, 3);

                $consumos = DetalleConsumoCapa::where('detalle_id', $detalle->id)->get();
                $this->inventario->revertirConsumos($consumos);
                DetalleConsumoCapa::where('detalle_id', $detalle->id)->delete();

                $this->inventario->incrementarStock($comprobante->empresa_id, $producto->id, $comprobante->sucursal_id, $cantidadBase);

                // la BD solo admite los tipos del CHECK; devolucion = reingreso por anulacion
                $this->inventario->registrarMovimiento(
                    $comprobante->empresa_id,
                    $comprobante->sucursal_id,
                    $producto->id,
                    'devolucion',
                    $cantidadBase,
                    referenciaId: $comprobante->id,
                    usuarioId: $usuario->id,
                );
            }

            // las unidades con serie / IMEI de la venta vuelven a estar disponibles (no hace nada si no las hubo)
            $this->series->devolver($comprobante->detalles->pluck('id')->all(), 'venta_anulada', $comprobante->sucursal_id, $comprobante->id, $usuario);

            // los pagos dejan de ser ingresos validos (el arqueo del turno abierto se ajusta solo)
            $comprobante->pagos()->delete();

            // si la venta entregaba un pedido, el pedido vuelve a "listo" con sus adelantos intactos (ese dinero
            // sigue en la caja del día que entró): se vuelve a entregar o se anula devolviéndolo
            Pedido::where('comprobante_id', $comprobante->id)
                ->where('estado', 'entregado')
                ->update(['estado' => 'listo', 'comprobante_id' => null, 'entregado_en' => null, 'actualizado_en' => now()]);

            // solo se revierte el abono dejado en la propia venta; si entre la anulación y su confirmación
            // (baja pendiente en SUNAT) se cobró algo más, ese dinero ya está en caja y no se puede borrar
            $cuenta = $comprobante->cuentaPorCobrar;
            if ($cuenta) {
                if ($cuenta->cobros()->where('abono_inicial', false)->exists()) {
                    throw new ErrorDeNegocio('No se puede anular: la venta al crédito ya tiene cobros registrados.');
                }
                $cuenta->cobros()->where('abono_inicial', true)->delete();
                $cuenta->delete();
            }

            // se quitan los puntos que dio la venta y se devuelven los que se canjearon en ella
            $this->puntos->porAnulacion($comprobante, $usuario);

            $comprobante->update([
                'estado' => 'anulado',
                'anulado_en' => now(),
                'anulado_por' => $usuario->id,
                'motivo_anulacion' => $motivo,
            ]);

            Auditoria::registrar($usuario, 'comprobante.anulado', 'comprobante', $comprobante->id, [
                'comprobante' => "{$comprobante->serie}-{$comprobante->correlativo}",
                'total' => (float) $comprobante->total,
                'motivo' => $motivo,
                ...($comprobante->esDolares() ? ['moneda' => $comprobante->monedaCodigo(), 'tipo_cambio' => (float) $comprobante->tipo_cambio] : []),
            ]);
        });
    }

    // ---------------------------------------------------------------

    private function resolverCliente(string $empresaId, ?string $clienteId, bool $esCredito): ?Cliente
    {
        if (! $clienteId) {
            if ($esCredito) {
                throw new ErrorDeNegocio('La venta al crédito necesita un cliente.');
            }

            return null;
        }

        $cliente = Cliente::where('empresa_id', $empresaId)->find($clienteId);

        if (! $cliente) {
            throw new ErrorDeNegocio('El cliente elegido no existe.');
        }

        return $cliente;
    }

    /**
     * Construye las lineas de venta con su calculo de IGV (tambien las usa la cotizacion,
     * para que cotizar y vender den exactamente los mismos importes).
     *
     * En dólares ($moneda = USD) los precios de lista siguen en soles: cada línea debe traer su precio en
     * dólares (si no, se vendería el precio en soles como si fueran dólares) y "precio_lista" se devuelve
     * convertido con el tipo de cambio, para comparar contra lo cobrado.
     *
     * @return array{0: list<array<string, mixed>>, 1: array<string, float>}
     */
    public function calcularLineas(string $empresaId, array $items, bool $esRus = false, string $moneda = Moneda::PEN, float $tipoCambio = 1, bool $conDetraccion = false, bool $conIcbper = false): array
    {
        $enDolares = Moneda::esDolares($moneda);

        $presentaciones = ProductoPresentacion::query()
            ->where('empresa_id', $empresaId)
            ->whereIn('id', collect($items)->pluck('presentacion_id'))
            // $conDetraccion (empresas con la opción): el producto trae además su código y porcentaje de detracción
            ->with('producto:id,nombre,controla_stock,controla_serie,permite_fraccion,unidad_base_codigo,tipo_afectacion_codigo'.($conDetraccion ? ',detraccion_codigo,detraccion_porcentaje' : '').($conIcbper ? ',es_bolsa_plastica' : ''))
            ->get()
            ->keyBy('id');

        $afectaciones = TipoAfectacionIgv::all()->keyBy('codigo');

        $lineas = [];
        // 'icbper' va aparte: 'total' sigue siendo la suma de las líneas y quien cobra le suma el impuesto
        $totales = ['gravado' => 0.0, 'exonerado' => 0.0, 'inafecto' => 0.0, 'igv' => 0.0, 'descuentos' => 0.0, 'total' => 0.0, 'icbper' => 0.0];

        foreach ($items as $item) {
            $presentacion = $presentaciones->get($item['presentacion_id']);
            if (! $presentacion) {
                throw new ErrorDeNegocio('Uno de los productos del carrito ya no existe.');
            }

            $producto = $presentacion->producto;
            $cantidad = (float) $item['cantidad'];

            if (! $producto->permite_fraccion && fmod($cantidad, 1) != 0) {
                throw new ErrorDeNegocio("\"{$producto->nombre}\" no permite cantidades fraccionadas.");
            }

            // el cajero puede fijar un precio manual; si no, aplica el de lista (o mayorista)
            $precioLista = $this->precioAplicable($presentacion, $cantidad);
            $precioManual = $item['precio_unitario'] ?? null;

            if ($enDolares) {
                if ($precioManual === null || $precioManual === '') {
                    throw new ErrorDeNegocio("Indica el precio en dólares de \"{$producto->nombre}\".");
                }
                $precioLista = $tipoCambio > 0 ? round($precioLista / $tipoCambio, 2) : $precioLista;
            }

            $precio = ($precioManual !== null && $precioManual !== '')
                ? round((float) $precioManual, 2)
                : $precioLista;

            if ($precio <= 0) {
                throw new ErrorDeNegocio("El precio de \"{$producto->nombre}\" debe ser mayor a 0.");
            }

            $bruto = round($precio * $cantidad, 2);
            $descuento = round((float) ($item['descuento'] ?? 0), 2);

            if ($descuento < 0 || ($descuento > 0 && $descuento >= $bruto)) {
                throw new ErrorDeNegocio("El descuento en \"{$producto->nombre}\" no puede igualar o superar el importe de la línea.");
            }

            // el IGV se calcula sobre el importe ya rebajado
            $totalLinea = round($bruto - $descuento, 2);
            $totales['descuentos'] += $descuento;
            $afectacion = $producto->tipo_afectacion_codigo;
            $esGravado = (bool) ($afectaciones->get($afectacion)?->afecto);

            // Nuevo RUS: no discrimina IGV, lo gravado se emite como exonerado
            if ($esRus && $esGravado) {
                $afectacion = Empresa::AFECTACION_RUS;
                $esGravado = false;
            }

            if ($esGravado) {
                $base = round($totalLinea / (1 + self::IGV), 2);
                $igvLinea = round($totalLinea - $base, 2);
                $valorUnitario = round($precio / (1 + self::IGV), 6);
                $totales['gravado'] += $base;
                $totales['igv'] += $igvLinea;
            } else {
                $igvLinea = 0.0;
                $valorUnitario = $precio;
                $clave = $afectacion === '20' ? 'exonerado' : 'inafecto';
                $totales[$clave] += $totalLinea;
            }

            $totales['total'] += $totalLinea;

            // bolsas de plástico (opción por empresa): un monto fijo por bolsa, sin IGV, fuera del total de la línea
            $icbperLinea = 0.0;
            if ($conIcbper && $producto->es_bolsa_plastica) {
                // SUNAT espera bolsas enteras, de una en una y con el monto del año en soles: una presentación
                // con varias bolsas o una venta en dólares sale observada, así que no se dejan pasar
                if ($enDolares) {
                    throw new ErrorDeNegocio("\"{$producto->nombre}\" lleva ICBPER y solo se vende en soles: quítala de esta venta en dólares.");
                }
                if (abs((float) $presentacion->factor_conversion - 1) > 0.0001) {
                    throw new ErrorDeNegocio("\"{$producto->nombre}\" lleva ICBPER y se vende por unidad: elige la presentación de una bolsa.");
                }
                if (fmod($cantidad, 1) != 0) {
                    throw new ErrorDeNegocio("\"{$producto->nombre}\" lleva ICBPER: la cantidad de bolsas debe ser un número entero.");
                }
                $icbperLinea = Icbper::deLinea($cantidad);
            }
            $totales['icbper'] += $icbperLinea;

            $lineas[] = [
                'presentacion' => $presentacion,
                'producto' => $producto,
                'afectacion' => $afectacion,
                'cantidad' => $cantidad,
                'cantidad_base' => round($cantidad * (float) $presentacion->factor_conversion, 3),
                'precio_unitario' => $precio,
                'precio_lista' => $precioLista,
                'valor_unitario' => $valorUnitario,
                'descuento' => $descuento,
                'igv' => $igvLinea,
                'icbper' => $icbperLinea,
                'total' => $totalLinea,
                // descripción escrita al vender (empresas con la opción; el POS es el único que la envía) y si además
                // se guarda en el producto del catálogo
                'descripcion' => DescripcionVenta::limpiar($item['descripcion'] ?? null),
                'guardar' => ! empty($item['guardar']),
                // ids de las unidades elegidas (solo productos que controlan serie; cotizaciones y pedidos no las envían)
                // en minúsculas: el mismo id escrito con mayúsculas es la misma unidad
                'series' => $producto->controla_serie ? array_values(array_unique(array_map('strtolower', array_filter((array) ($item['series'] ?? []), 'is_string')))) : [],
            ];
        }

        return [$lineas, $totales];
    }

    /**
     * Al llegar a la cantidad minima mayorista, el precio mayorista
     * se aplica automaticamente sobre toda la linea.
     */
    private function precioAplicable(ProductoPresentacion $presentacion, float $cantidad): float
    {
        $umbral = (float) ($presentacion->cantidad_mayorista ?? 0);

        if ($umbral > 0 && $presentacion->precio_mayorista !== null && $cantidad >= $umbral) {
            return (float) $presentacion->precio_mayorista;
        }

        return (float) $presentacion->precio_venta;
    }

    /**
     * Abono que el cliente deja al fiar ("paga ahora, a cuenta"): null si no hubo.
     * Debe ser mayor a 0 y menor al total; si lo cubre, la venta es al contado.
     *
     * @return array{medio_pago_codigo: string, monto: float, referencia: ?string}|null
     *
     * @throws ErrorDeNegocio
     */
    private function normalizarAbono(?array $abono, float $totalVenta): ?array
    {
        if (! $abono || ! isset($abono['monto']) || $abono['monto'] === '') {
            return null;
        }

        $monto = round((float) $abono['monto'], 2);

        if ($monto <= 0) {
            throw new ErrorDeNegocio('El monto a cuenta debe ser mayor a 0.');
        }

        if ($monto >= $totalVenta - 0.005) {
            throw new ErrorDeNegocio('El abono cubre el total de la venta: regístrala al contado en vez de fiarla.');
        }

        return [
            'medio_pago_codigo' => (string) $abono['medio_pago_codigo'],
            'monto' => $monto,
            'referencia' => filled($abono['referencia'] ?? null) ? (string) $abono['referencia'] : null,
        ];
    }

    /** El abono inicial entra como cobro del turno abierto, marcado para que la anulación de la venta lo revierta. */
    private function registrarAbonoInicial(CuentaPorCobrar $cuenta, array $abono, AperturaCaja $apertura, Usuario $usuario, string $moneda = Moneda::PEN, float $tipoCambio = 1): Cobro
    {
        return Cobro::create([
            'empresa_id' => $cuenta->empresa_id,
            'cuenta_id' => $cuenta->id,
            'apertura_id' => $apertura->id,
            'usuario_id' => $usuario->id,
            'medio_pago_codigo' => $abono['medio_pago_codigo'],
            ...$this->importeDeCaja((float) $abono['monto'], $moneda, $tipoCambio),
            'referencia' => $abono['referencia'],
            'abono_inicial' => true,
        ]);
    }

    /**
     * Columnas de importe de un pago o cobro. A caja entra siempre soles: en dólares "monto" es el equivalente
     * y el importe original queda en monto_origen con su tipo de cambio. En soles solo se escribe "monto", como siempre.
     *
     * @return array<string, mixed>
     */
    public function importeDeCaja(float $monto, string $moneda, float $tipoCambio): array
    {
        if (! Moneda::esDolares($moneda)) {
            return ['monto' => $monto];
        }

        return [
            'monto' => Moneda::enSoles($monto, $tipoCambio),
            'moneda' => Moneda::USD,
            'monto_origen' => $monto,
            'tipo_cambio' => $tipoCambio,
        ];
    }

    /**
     * Un comprobante en dólares se paga solo con medios en dólares y uno en soles solo con medios en soles
     * (así el arqueo no mezcla monedas en una misma fila).
     *
     * @throws ErrorDeNegocio
     */
    private function validarMonedaDeMedios(array $pagos, string $moneda): void
    {
        $codigos = collect($pagos)->pluck('medio_pago_codigo')->filter()->unique()->values();

        if ($codigos->isEmpty()) {
            return;
        }

        if (MedioPago::whereIn('codigo', $codigos)->where('moneda', '!=', $moneda)->exists()) {
            throw new ErrorDeNegocio(Moneda::esDolares($moneda)
                ? 'Una venta en dólares se paga con un medio de pago en dólares (Efectivo US$, Transferencia US$ o Depósito US$).'
                : 'Una venta en soles se paga con un medio de pago en soles.');
        }
    }

    /** $saldoFiado es lo que queda por cobrar de la venta (total menos el abono a cuenta, si lo hubo), en soles. */
    private function validarLineaDeCredito(Cliente $cliente, float $saldoFiado, bool $bloquear = false): void
    {
        if ($bloquear) {
            // serializa dos ventas al credito simultaneas del mismo cliente
            $cliente = Cliente::lockForUpdate()->find($cliente->id) ?? $cliente;
        }

        $limite = (float) $cliente->limite_credito;

        if ($limite <= 0) {
            throw new ErrorDeNegocio("\"{$cliente->nombre}\" no tiene línea de crédito. Asígnale un límite en Clientes.");
        }

        $deuda = (float) CuentaPorCobrar::query()
            ->where('cliente_id', $cliente->id)
            ->where('estado', '!=', 'pagado')
            // el límite de crédito es en soles: las deudas en dólares cuentan a su tipo de cambio
            ->selectRaw('COALESCE(SUM('.CuentaPorCobrar::SQL_SALDO_SOLES.'), 0) as saldo')
            ->value('saldo');

        if ($deuda + $saldoFiado > $limite) {
            $disponible = number_format(max(0, $limite - $deuda), 2);
            $fiado = number_format($saldoFiado, 2);

            throw new ErrorDeNegocio("El saldo fiado (S/ {$fiado}) excede el crédito de \"{$cliente->nombre}\" (disponible: S/ {$disponible}).");
        }
    }

    private function validarPagos(array $pagos, float $totalVenta, float $adelanto = 0, string $simbolo = 'S/'): void
    {
        $totalPagos = round(collect($pagos)->sum('monto'), 2);

        if ($adelanto > $totalVenta + 0.01) {
            throw new ErrorDeNegocio(sprintf(
                'El adelanto del pedido (S/ %s) supera el total de la venta (S/ %s). Vuelve a cargar el pedido completo o anúlalo y devuelve la diferencia.',
                number_format($adelanto, 2), number_format($totalVenta, 2),
            ));
        }

        if (abs($totalPagos + $adelanto - $totalVenta) > 0.01) {
            throw new ErrorDeNegocio($adelanto > 0
                ? sprintf('Los pagos (S/ %s) más el adelanto (S/ %s) no coinciden con el total (S/ %s).', number_format($totalPagos, 2), number_format($adelanto, 2), number_format($totalVenta, 2))
                : "Los pagos ({$simbolo} {$totalPagos}) no coinciden con el total ({$simbolo} {$totalVenta}).");
        }
    }

    private function validarStock(array $lineas, string $sucursalId, bool $bloquear = false): void
    {
        foreach ($lineas as $linea) {
            if (! $linea['producto']->controla_stock) {
                continue;
            }

            $disponible = $this->inventario->stockDisponible($linea['producto']->id, $sucursalId, $bloquear);
            $requerido = collect($lineas)
                ->filter(fn ($l) => $l['producto']->id === $linea['producto']->id)
                ->sum('cantidad_base');

            if ($requerido > $disponible) {
                throw new ErrorDeNegocio("Stock insuficiente de \"{$linea['producto']->nombre}\" (disponible: {$disponible}).");
            }
        }
    }

    /**
     * Un producto que controla serie se vende eligiendo cada unidad: tantas series como unidades, sin repetir.
     * (Que sigan disponibles y sean de esta sucursal se comprueba con bloqueo dentro de la transacción.)
     *
     * @throws ErrorDeNegocio
     */
    private function validarSeries(array $lineas): void
    {
        $elegidas = [];

        foreach ($lineas as $linea) {
            if (! $linea['producto']->controla_serie) {
                continue;
            }

            $unidades = $linea['cantidad_base'];
            if (fmod($unidades, 1) != 0 || count($linea['series']) !== (int) $unidades) {
                throw new ErrorDeNegocio(sprintf(
                    '"%s" se vende por serie / IMEI: elige %s (elegiste %d).',
                    $linea['producto']->nombre,
                    (int) $unidades === 1 ? 'la unidad que entregas' : 'las '.(int) $unidades.' unidades que entregas',
                    count($linea['series']),
                ));
            }

            foreach ($linea['series'] as $serieId) {
                if (isset($elegidas[$serieId])) {
                    throw new ErrorDeNegocio("Elegiste la misma serie dos veces en \"{$linea['producto']->nombre}\".");
                }
                $elegidas[$serieId] = true;
            }
        }
    }

    public function tomarCorrelativo(string $empresaId, string $sucursalId, ?string $cajaId, string $tipoComprobante): SerieCorrelativo
    {
        // prefiere la serie asignada a la caja; si no hay, usa la general de la sucursal
        $serie = SerieCorrelativo::query()
            ->where('empresa_id', $empresaId)
            ->where('sucursal_id', $sucursalId)
            ->where('tipo_comprobante_codigo', $tipoComprobante)
            ->where(fn ($q) => $q->where('caja_id', $cajaId)->orWhereNull('caja_id'))
            ->orderByRaw('caja_id is null')
            ->lockForUpdate()
            ->first();

        if (! $serie) {
            // la primera venta de una sucursal crea su serie: el lock evita que dos
            // primeras ventas simultaneas generen la misma (el FOR UPDATE de arriba no bloquea filas inexistentes)
            $serie = Cache::lock("serie:{$empresaId}:{$tipoComprobante}", 10)->block(5, function () use ($empresaId, $sucursalId, $tipoComprobante) {
                return SerieCorrelativo::query()
                    ->where('empresa_id', $empresaId)
                    ->where('sucursal_id', $sucursalId)
                    ->where('tipo_comprobante_codigo', $tipoComprobante)
                    ->whereNull('caja_id')
                    ->lockForUpdate()
                    ->first() ?? SerieCorrelativo::create([
                        'empresa_id' => $empresaId,
                        'sucursal_id' => $sucursalId,
                        'tipo_comprobante_codigo' => $tipoComprobante,
                        'serie' => $this->siguienteSerieLibre($empresaId, $tipoComprobante),
                        'correlativo' => 0,
                    ]);
            });
        }

        $serie->increment('correlativo');

        return $serie;
    }

    /**
     * Series iniciales de una sucursal nueva (nota de venta, boleta, factura y guía) con el
     * siguiente número libre, para que el admin las vea y pueda cambiarlas antes de la primera venta.
     */
    public function crearSeriesIniciales(string $empresaId, string $sucursalId): void
    {
        foreach (array_keys(self::SERIES_POR_DEFECTO) as $tipo) {
            Cache::lock("serie:{$empresaId}:{$tipo}", 10)->block(5, function () use ($empresaId, $sucursalId, $tipo) {
                DB::transaction(function () use ($empresaId, $sucursalId, $tipo) {
                    $existe = SerieCorrelativo::query()
                        ->where('empresa_id', $empresaId)
                        ->where('sucursal_id', $sucursalId)
                        ->where('tipo_comprobante_codigo', $tipo)
                        ->whereNull('caja_id')
                        ->exists();
                    if (! $existe) {
                        SerieCorrelativo::create([
                            'empresa_id' => $empresaId,
                            'sucursal_id' => $sucursalId,
                            'tipo_comprobante_codigo' => $tipo,
                            'serie' => $this->siguienteSerieLibre($empresaId, $tipo),
                            'correlativo' => 0,
                        ]);
                    }
                });
            });
        }
    }

    /**
     * La serie es unica por empresa, asi que cada sucursal recibe la siguiente
     * libre del mismo prefijo: B001 (principal), B002 (segunda sucursal), etc.
     */
    private function siguienteSerieLibre(string $empresaId, string $tipoComprobante): string
    {
        $porDefecto = self::SERIES_POR_DEFECTO[$tipoComprobante];
        $prefijo = preg_replace('/\d+$/', '', $porDefecto);

        $mayorUsada = SerieCorrelativo::query()
            ->where('empresa_id', $empresaId)
            ->where('tipo_comprobante_codigo', $tipoComprobante)
            ->lockForUpdate()
            ->pluck('serie')
            ->map(fn (string $serie) => (int) substr($serie, strlen($prefijo)))
            ->max() ?? 0;

        return $prefijo.str_pad((string) ($mayorUsada + 1), strlen($porDefecto) - strlen($prefijo), '0', STR_PAD_LEFT);
    }

    /**
     * Líneas marcadas con "Guardar también en el producto": el nombre escrito pasa a productos.nombre y el precio
     * cambiado a mano pasa a la presentación vendida. Va dentro de la transacción de la venta: si la venta falla,
     * el catálogo queda como estaba.
     */
    private function guardarEnProductos(array $lineas, Usuario $usuario, bool $enDolares): void
    {
        foreach ($lineas as $linea) {
            if (empty($linea['guardar'])) {
                continue;
            }
            if (! $usuario->can('productos.gestionar')) {
                throw new ErrorDeNegocio('Tu rol no puede editar productos: quita la marca "Guardar también en el producto".');
            }

            $presentacion = $linea['presentacion'];
            // el producto de la línea vino con pocas columnas: se vuelve a leer entero (y bloqueado) para guardarlo
            $producto = Producto::where('empresa_id', $presentacion->empresa_id)->lockForUpdate()->find($linea['producto']->id);
            if (! $producto) {
                continue;
            }

            $nombre = $linea['descripcion'] ?? null;
            if ($nombre !== null && $nombre !== $producto->nombre) {
                // con una presentación con nombre propio la línea sale "Producto (Caja x12)": eso no es un nombre de producto
                if ($presentacion->descripcionConProducto($producto->nombre) !== trim((string) $producto->nombre)) {
                    throw new ErrorDeNegocio("\"{$producto->nombre}\" se vende en varias presentaciones: cambia su nombre desde Productos.");
                }
                $anterior = $producto->nombre;
                $producto->nombre = $nombre;
                $producto->save();
                Auditoria::registrar($usuario, 'producto.nombre_actualizado', 'producto', $producto->id, ['de' => $anterior, 'a' => $nombre, 'origen' => 'venta']);
            }

            // el precio solo se guarda si el cajero lo cambió a mano (no el mayorista automático) y en soles: la lista está en soles
            $precio = (float) $linea['precio_unitario'];
            if (! $enDolares && abs($precio - (float) $linea['precio_lista']) >= 0.005 && abs($precio - (float) $presentacion->precio_venta) >= 0.005) {
                if (! $usuario->can('productos.precios')) {
                    throw new ErrorDeNegocio('Tu rol no puede cambiar precios de venta: quita la marca "Guardar también en el producto".');
                }
                $antes = (float) $presentacion->precio_venta;
                $presentacion->update(['precio_venta' => $precio]);
                Auditoria::registrar($usuario, 'producto.precio_actualizado', 'producto', $producto->id, [
                    'producto' => $producto->nombre,
                    'cambios' => [['presentacion' => $presentacion->nombre, 'de' => $antes, 'a' => $precio]],
                ]);
            }
        }
    }

    private function registrarDetalle(Comprobante $comprobante, array $linea, string $sucursalId, Usuario $usuario): void
    {
        $producto = $linea['producto'];
        $consumo = ['consumos' => [], 'costo_total' => 0.0];

        if ($producto->controla_stock) {
            $consumo = $this->inventario->consumirFifo($producto->id, $sucursalId, $linea['cantidad_base']);
        }

        $detalle = $comprobante->detalles()->create([
            'empresa_id' => $comprobante->empresa_id,
            'producto_id' => $producto->id,
            'presentacion_id' => $linea['presentacion']->id,
            'lote_id' => $consumo['consumos'][0]['lote_id'] ?? null,
            // lo escrito al vender, si lo hay; si no, el nombre del producto con su presentación
            'descripcion' => ($linea['descripcion'] ?? null) ?? $linea['presentacion']->descripcionConProducto($producto->nombre),
            // la unidad que va a SUNAT es la de la presentacion vendida (1 saco = SA, no 1 KGM)
            'unidad_codigo' => trim((string) $linea['presentacion']->unidad_codigo) ?: $producto->unidad_base_codigo,
            'tipo_afectacion_codigo' => $linea['afectacion'],
            'cantidad' => $linea['cantidad'],
            'valor_unitario' => $linea['valor_unitario'],
            'precio_unitario' => $linea['precio_unitario'],
            'costo_unitario' => $linea['cantidad'] > 0 ? round($consumo['costo_total'] / $linea['cantidad'], 6) : 0,
            'descuento' => $linea['descuento'],
            'igv' => $linea['igv'],
            ...(($linea['icbper'] ?? 0) > 0 ? ['icbper' => $linea['icbper']] : []),
            'total' => $linea['total'],
        ]);

        if (! empty($linea['series_reservadas'])) {
            $this->series->vender($linea['series_reservadas'], $detalle, $comprobante, $usuario);
        }

        foreach ($consumo['consumos'] as $datosConsumo) {
            DetalleConsumoCapa::create([
                'detalle_id' => $detalle->id,
                'capa_id' => $datosConsumo['capa_id'],
                'cantidad' => $datosConsumo['cantidad'],
                'costo_unitario' => $datosConsumo['costo_unitario'],
            ]);
        }

        if ($producto->controla_stock) {
            $this->inventario->descontarStock($producto->id, $sucursalId, $linea['cantidad_base']);
            $this->inventario->registrarMovimiento(
                $comprobante->empresa_id,
                $sucursalId,
                $producto->id,
                'venta',
                $linea['cantidad_base'],
                $linea['cantidad_base'] > 0 ? $consumo['costo_total'] / $linea['cantidad_base'] : 0,
                $comprobante->id,
                $usuario->id,
            );
        }
    }
}
