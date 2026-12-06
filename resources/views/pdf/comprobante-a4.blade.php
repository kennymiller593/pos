<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Helvetica', 'Arial', sans-serif; font-size: 11px; color: #1c1917; }
        table { border-collapse: collapse; width: 100%; }

        .encabezado { width: 100%; }
        .encabezado td { vertical-align: top; }
        .empresa-nombre { font-size: 16px; font-weight: 700; }
        .empresa-datos { margin-top: 3px; color: #44403c; line-height: 1.5; }

        .cuadro-doc {
            width: 220px; border: 2px solid #1c1917; border-radius: 6px;
            text-align: center; padding: 10px 8px;
        }
        .cuadro-doc .ruc { font-size: 12px; font-weight: 700; }
        .cuadro-doc .tipo { font-size: 12px; font-weight: 700; margin: 6px 0; padding: 5px 0; background: #1c1917; color: #fff; border-radius: 4px; }
        .cuadro-doc .numero { font-size: 13px; font-weight: 700; letter-spacing: 1px; }

        .seccion { margin-top: 14px; }
        .caja-cliente { border: 1px solid #d6d3d1; border-radius: 6px; padding: 8px 10px; }
        .caja-cliente td { padding: 2px 4px; vertical-align: top; }
        .etiqueta { color: #78716c; font-size: 9.5px; text-transform: uppercase; letter-spacing: 0.5px; white-space: nowrap; }

        .items th {
            background: #f5f5f4; border: 1px solid #d6d3d1; padding: 6px 8px;
            font-size: 9.5px; text-transform: uppercase; letter-spacing: 0.5px; color: #57534e;
        }
        .items td { border: 1px solid #e7e5e4; padding: 5px 8px; }
        .num { text-align: right; white-space: nowrap; }
        .centrado { text-align: center; }

        .letras { border: 1px solid #d6d3d1; border-radius: 6px; padding: 8px 12px; background: #fafaf9; }
        .letras .rotulo { display: block; font-size: 9px; color: #78716c; letter-spacing: 0.5px; text-transform: uppercase; margin-bottom: 2px; }
        .letras .monto { font-size: 12px; font-weight: 700; color: #1c1917; }

        .totales td { padding: 3px 8px; }
        .totales .fila-total td { border-top: 2px solid #1c1917; font-size: 13px; font-weight: 700; padding-top: 6px; }

        .pie-electronico { margin-top: 16px; }
        .pie-electronico td { vertical-align: top; }
        .hash { font-size: 9px; color: #57534e; word-break: break-all; margin-top: 4px; }
        .leyenda { font-size: 9px; color: #78716c; margin-top: 4px; line-height: 1.5; }

        .anulado {
            margin-top: 14px; border: 3px solid #dc2626; color: #dc2626; text-align: center;
            font-size: 20px; font-weight: 700; letter-spacing: 8px; padding: 8px; border-radius: 6px;
        }
        .ref-nota { margin-top: 8px; font-size: 11px; }

        /* solo en facturas con detracción */
        .detraccion { border: 1px solid #d6d3d1; border-radius: 6px; padding: 8px 10px; }
        .detraccion .titulo-detraccion { font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 4px; }
        .detraccion td { padding: 2px 4px; vertical-align: top; }
        /* el neto es lo que el cliente paga al emisor: mismo tamaño que la fila TOTAL */
        .detraccion .neto td { border-top: 1px solid #d6d3d1; padding-top: 5px; font-size: 13px; font-weight: 700; }
    </style>
</head>
<body>
    {{-- moneda del documento: S/ (por defecto) o US$; en soles todo sale igual que siempre --}}
    @php
        $simbolo = $simbolo ?? \App\Support\Moneda::simbolo($comprobante->moneda);
        $enDolares = \App\Support\Moneda::esDolares($comprobante->moneda);
        // "Efectivo US$ US$ 100.00" se lee mal: en dólares el nombre del medio va sin su "US$"
        $nombreMedio = fn ($medio, $codigo) => $enDolares ? trim(str_replace('US$', '', (string) ($medio?->nombre ?? $codigo))) : ($medio?->nombre ?? $codigo);
        // lo que el cliente paga al negocio: con detracción, el total menos lo que deposita en el Banco de la Nación; sin ella, el total
        $porPagar = ! empty($detraccion) ? (float) $detraccion['neto'] : (float) $comprobante->total;
        // con retención del IGV, el total menos lo que retiene el cliente (nunca van las dos juntas)
        if (! empty($retencion)) {
            $porPagar = (float) $retencion['neto'];
        }
    @endphp
    {{-- Encabezado: datos del emisor + cuadro del documento --}}
    <table class="encabezado">
        <tr>
            <td>
                @if ($logo)
                    <img src="{{ $logo }}" style="max-height: 100px; max-width: 280px; margin-bottom: 6px;">
                @endif
                <div class="empresa-nombre">{{ $empresa->nombre_comercial ?? $empresa->razon_social }}</div>
                <div class="empresa-datos">
                    {{ $empresa->razon_social }}<br>
                    @if ($comprobante->sucursal?->direccion)
                        {{ $comprobante->sucursal->direccion }}<br>
                    @endif
                </div>
            </td>
            <td style="width: 230px; text-align: right;">
                <div class="cuadro-doc">
                    <div class="ruc">RUC {{ $empresa->ruc }}</div>
                    <div class="tipo">
                        {{ ['00' => 'NOTA DE VENTA', '01' => 'FACTURA ELECTRÓNICA', '03' => 'BOLETA DE VENTA ELECTRÓNICA', '07' => 'NOTA DE CRÉDITO ELECTRÓNICA'][$comprobante->tipo_comprobante_codigo] ?? 'COMPROBANTE' }}
                    </div>
                    <div class="numero">{{ $numero }}</div>
                </div>
            </td>
        </tr>
    </table>

    @if ($comprobante->estado === 'anulado')
        <div class="anulado">ANULADO</div>
    @elseif ($comprobante->sunat?->estado === 'rechazado')
        <div class="anulado">RECHAZADO POR SUNAT · SIN VALIDEZ TRIBUTARIA</div>
    @endif

    @if ($comprobante->comprobanteRef)
        <div class="ref-nota">
            <span class="etiqueta">Documento que modifica:</span>
            <strong>
                {{ ['01' => 'Factura', '03' => 'Boleta'][$comprobante->comprobanteRef->tipo_comprobante_codigo] ?? '' }}
                {{ $comprobante->comprobanteRef->serie }}-{{ str_pad($comprobante->comprobanteRef->correlativo, 6, '0', STR_PAD_LEFT) }}
            </strong>
            @if ($motivoNota)
                &nbsp;·&nbsp; <span class="etiqueta">Motivo:</span> <strong>{{ $motivoNota }}</strong>
            @endif
        </div>
    @endif

    {{-- Cliente y datos de emision --}}
    <div class="seccion caja-cliente">
        <table>
            <tr>
                <td class="etiqueta" style="width: 90px;">Señor(es)</td>
                <td>{{ $comprobante->cliente_nombre ?? 'Público general' }}</td>
                <td class="etiqueta" style="width: 110px;">Fecha de emisión</td>
                <td style="width: 120px;">{{ $comprobante->fecha_emision->format('d/m/Y') }} {{ substr($comprobante->hora_emision, 0, 5) }}</td>
            </tr>
            <tr>
                <td class="etiqueta">{{ trim((string) $comprobante->cliente_tipo_doc) === '6' ? 'RUC' : 'Documento' }}</td>
                <td>{{ $comprobante->cliente_numero_doc ?? '—' }}</td>
                @if ($enDolares)
                    <td class="etiqueta">Tipo de moneda</td>
                    <td style="white-space: nowrap;">DÓLARES AMERICANOS</td>
                @else
                    <td class="etiqueta">Moneda</td>
                    <td>Soles (PEN)</td>
                @endif
            </tr>
            <tr>
                <td class="etiqueta">Dirección</td>
                <td>{{ $comprobante->cliente_direccion ?? '—' }}</td>
                @if ($enDolares)
                    {{-- en dólares la fila lleva el tipo de cambio y la condición baja a una fila propia --}}
                    <td class="etiqueta">Tipo de cambio</td>
                    <td>S/ {{ number_format((float) $comprobante->tipo_cambio, 3) }}</td>
            </tr>
            <tr>
                <td class="etiqueta"></td>
                <td></td>
                @endif
                <td class="etiqueta">Condición</td>
                <td>
                    @if ($comprobante->es_credito)
                        <strong>CRÉDITO</strong>{{ $comprobante->fecha_vencimiento ? ' — vence ' . $comprobante->fecha_vencimiento->format('d/m/Y') : '' }}{{ !empty($abono) ? ' — a cuenta ' . $simbolo . ' ' . number_format($abono->montoDocumento(), 2) . ' · saldo ' . $simbolo . ' ' . number_format($porPagar - $abono->montoDocumento(), 2) : '' }}
                    @else
                        CONTADO
                    @endif
                </td>
            </tr>
            {{-- n.º de orden de compra del cliente (solo si la venta lo trae) --}}
            @if (filled($comprobante->orden_compra_cliente))
                <tr>
                    <td class="etiqueta"></td>
                    <td></td>
                    <td class="etiqueta">Orden de compra</td>
                    <td style="word-break: break-all;"><strong>{{ $comprobante->orden_compra_cliente }}</strong></td>
                </tr>
            @endif
        </table>
    </div>

    {{-- Items --}}
    <div class="seccion">
        <table class="items">
            <thead>
                <tr>
                    <th style="width: 55px;">Cant.</th>
                    <th style="width: 50px;">Unidad</th>
                    <th>Descripción</th>
                    <th style="width: 75px;">P. Unit.</th>
                    <th style="width: 65px;">Dscto.</th>
                    <th style="width: 85px;">{{ $enDolares ? 'Importe US$' : 'Importe' }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($comprobante->detalles as $detalle)
                    <tr>
                        <td class="centrado">{{ rtrim(rtrim(number_format($detalle->cantidad, 3), '0'), '.') }}</td>
                        <td class="centrado">{{ trim((string) $detalle->unidad_codigo) ?: 'NIU' }}</td>
                        <td>{{ $detalle->descripcion }}@if ($detalle->textoSeries() !== '')<div style="word-break: break-all;">{{ $detalle->textoSeries() }}</div>@endif</td>
                        <td class="num">{{ number_format($detalle->precio_unitario, 2) }}</td>
                        <td class="num">{{ (float) $detalle->descuento > 0 ? number_format($detalle->descuento, 2) : '—' }}</td>
                        <td class="num">{{ number_format($detalle->total, 2) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    {{-- Importe en letras (a la izquierda) y totales (a la derecha) --}}
    <table style="margin-top: 10px;">
        <tr>
            <td style="vertical-align: bottom; padding-right: 16px;">
                <div class="letras">
                    <span class="rotulo">Importe en letras</span>
                    <span class="monto">SON: {{ $letras }}</span>
                </div>
            </td>
            <td style="width: 240px; vertical-align: bottom;">
                <table class="totales">
                    @if ((float) $comprobante->total_gravado > 0)
                        <tr><td class="etiqueta">Op. gravada</td><td class="num">{{ $simbolo }} {{ number_format($comprobante->total_gravado, 2) }}</td></tr>
                    @endif
                    @if ((float) $comprobante->total_exonerado > 0)
                        <tr><td class="etiqueta">Op. exonerada</td><td class="num">{{ $simbolo }} {{ number_format($comprobante->total_exonerado, 2) }}</td></tr>
                    @endif
                    @if ((float) $comprobante->total_inafecto > 0)
                        <tr><td class="etiqueta">Op. inafecta</td><td class="num">{{ $simbolo }} {{ number_format($comprobante->total_inafecto, 2) }}</td></tr>
                    @endif
                    @if ((float) $comprobante->total_descuentos > 0)
                        <tr><td class="etiqueta">Descuentos</td><td class="num">-{{ $simbolo }} {{ number_format($comprobante->total_descuentos, 2) }}</td></tr>
                    @endif
                    @if ((float) $comprobante->total_gravado > 0)
                        <tr><td class="etiqueta">IGV (18%)</td><td class="num">{{ $simbolo }} {{ number_format($comprobante->total_igv, 2) }}</td></tr>
                    @endif
                    <tr class="fila-total"><td>TOTAL</td><td class="num">{{ $simbolo }} {{ number_format($comprobante->total, 2) }}</td></tr>
                </table>
            </td>
        </tr>
    </table>

    {{-- Detracción (solo facturas sujetas): lo que el cliente deposita en el Banco de la Nación y lo que paga al emisor --}}
    @if (! empty($detraccion))
        <div class="seccion detraccion">
            <div class="titulo-detraccion">Información de la detracción</div>
            <table>
                <tr>
                    <td class="etiqueta" style="width: 150px;">Leyenda</td>
                    <td colspan="3">{{ $detraccion['leyenda'] }}</td>
                </tr>
                <tr>
                    <td class="etiqueta">Bien o servicio</td>
                    <td>{{ $detraccion['nombre'] }}</td>
                    <td class="etiqueta" style="width: 130px;">Medio de pago</td>
                    <td style="width: 150px;">{{ $detraccion['medio_pago'] }}</td>
                </tr>
                <tr>
                    <td class="etiqueta">Cta. detracciones (Banco de la Nación)</td>
                    <td>{{ $detraccion['cuenta'] ?? '—' }}</td>
                    <td class="etiqueta">Porcentaje de detracción</td>
                    <td>{{ rtrim(rtrim(number_format($detraccion['porcentaje'], 2), '0'), '.') }} %</td>
                </tr>
                <tr>
                    {{-- el depósito es siempre en soles, también cuando la factura va en dólares --}}
                    <td class="etiqueta">{{ $enDolares ? 'Monto de la detracción (en soles)' : 'Monto de la detracción' }}</td>
                    <td><strong>S/ {{ number_format($detraccion['monto'], 2) }}</strong></td>
                    @if (! empty($detraccion['constancia']))
                        <td class="etiqueta">Constancia de depósito</td>
                        <td>{{ $detraccion['constancia'] }}{{ $detraccion['fecha_pago'] ? ' · ' . $detraccion['fecha_pago'] : '' }}</td>
                    @else
                        <td></td>
                        <td></td>
                    @endif
                </tr>
                <tr class="neto">
                    <td colspan="2">MONTO NETO A PAGAR</td>
                    <td colspan="2" class="num">{{ $simbolo }} {{ number_format($detraccion['neto'], 2) }}</td>
                </tr>
            </table>
        </div>
    @endif

    {{-- Retención del IGV (solo facturas a un agente de retención): lo que retiene el cliente y lo que paga al emisor.
         Usa el mismo recuadro que la detracción --}}
    @if (! empty($retencion))
        <div class="seccion detraccion">
            <div class="titulo-detraccion">Información de la retención</div>
            <table>
                <tr>
                    <td class="etiqueta" style="width: 150px;">Leyenda</td>
                    <td colspan="3">{{ $retencion['leyenda'] }}</td>
                </tr>
                <tr>
                    <td class="etiqueta">Base de la retención</td>
                    <td>{{ $simbolo }} {{ number_format($retencion['base'], 2) }}</td>
                    <td class="etiqueta" style="width: 130px;">Porcentaje de retención</td>
                    <td style="width: 150px;">{{ rtrim(rtrim(number_format($retencion['porcentaje'], 2), '0'), '.') }} %</td>
                </tr>
                <tr>
                    <td class="etiqueta">Retención del IGV</td>
                    <td><strong>{{ $simbolo }} {{ number_format($retencion['monto'], 2) }}</strong></td>
                    @if (! empty($retencion['comprobante']))
                        <td class="etiqueta">Comprobante de retención</td>
                        <td>{{ $retencion['comprobante'] }}{{ $retencion['fecha'] ? ' · ' . $retencion['fecha'] : '' }}</td>
                    @else
                        <td></td>
                        <td></td>
                    @endif
                </tr>
                <tr class="neto">
                    <td colspan="2">MONTO NETO A PAGAR</td>
                    <td colspan="2" class="num">{{ $simbolo }} {{ number_format($retencion['neto'], 2) }}</td>
                </tr>
            </table>
        </div>
    @endif

    {{-- Pagos --}}
    @if (! $comprobante->es_credito && $comprobante->pagos->isNotEmpty())
        <div class="seccion" style="font-size: 10px; color: #57534e;">
            <span class="etiqueta">Forma de pago:</span>
            {{ $comprobante->pagos->map(fn ($p) => $nombreMedio($p->medioPago, $p->medio_pago_codigo) . ' ' . $simbolo . ' ' . number_format($p->montoDocumento(), 2))->implode(' · ') }}
        </div>
    @elseif (!empty($abono))
        {{-- venta fiada con abono en el momento --}}
        <div class="seccion" style="font-size: 10px; color: #57534e;">
            <span class="etiqueta">Forma de pago:</span>
            A cuenta: {{ $nombreMedio($abono->medioPago, $abono->medio_pago_codigo) }} {{ $simbolo }} {{ number_format($abono->montoDocumento(), 2) }}
            · Saldo: {{ $simbolo }} {{ number_format($porPagar - $abono->montoDocumento(), 2) }}
        </div>
    @endif

    {{-- QR + hash (solo comprobantes electronicos) --}}
    @if (!empty($qr))
        <table class="pie-electronico">
            <tr>
                <td style="width: 100px;">
                    <img src="{{ $qr }}" style="width: 90px; height: 90px;">
                </td>
                <td style="padding-left: 10px; padding-top: 8px;">
                    @if (!empty($hash))
                        <div class="hash"><strong>Hash:</strong> {{ $hash }}</div>
                    @endif
                    <div class="leyenda">
                        Representación impresa de la
                        {{ ['01' => 'Factura', '03' => 'Boleta de Venta', '07' => 'Nota de Crédito'][$comprobante->tipo_comprobante_codigo] ?? 'Comprobante' }} Electrónica.
                        <br>Consulte su comprobante en www.sunat.gob.pe
                    </div>
                </td>
            </tr>
        </table>
    @endif
</body>
</html>
