<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'Consolas', 'Courier New', monospace;
            font-size: {{ $ancho === 58 ? '8.5px' : '9.5px' }};
            color: #000;
        }
        .centro { text-align: center; }
        .negrita { font-weight: 700; }
        .separador { border-top: 1px dashed #000; margin: 6px 0; }
        .titulo { font-size: 11px; font-weight: 700; }
        .doc { font-size: 10.5px; font-weight: 700; margin-top: 4px; }
        .fila { display: table; width: 100%; }
        .fila .izq { display: table-cell; text-align: left; }
        .fila .der { display: table-cell; text-align: right; }
        table.items { width: 100%; border-collapse: collapse; }
        table.items td { padding: 1.5px 0; vertical-align: top; }
        .cant { width: 12%; }
        .precio { width: 20%; text-align: right; }
        .importe { width: 22%; text-align: right; }
        /* series / IMEI de la línea: renglón propio a todo el ancho; una serie larga se parte y no empuja los precios */
        table.items td.series { padding-top: 0; }
        /* cada serie va entera (no se corta un IMEI a la mitad); solo se parte la que no cabe en el ancho del papel */
        table.items td.series span { display: inline-block; max-width: 100%; word-break: break-all; vertical-align: top; }
        .totales { margin-top: 4px; }
        .total-final { font-size: 12px; font-weight: 700; }
        .anulado {
            border: 2px solid #000; text-align: center; font-size: 13px; font-weight: 700;
            padding: 4px; margin: 6px 0; letter-spacing: 3px;
        }
        .pie { margin-top: 8px; text-align: center; font-size: 8.5px; }
        .credito {
            border: 2px solid #000; text-align: center; padding: 5px 4px; margin: 6px 0;
        }
        .credito .titulo-credito { font-size: 13px; font-weight: 700; letter-spacing: 1px; }
        .credito .vence { font-size: 10.5px; font-weight: 700; margin-top: 2px; }
        @if (!empty($imprimirDirecto))
            /* impresion directa desde el navegador: el papel es del ancho de la caja */
            @page { size: {{ $ancho }}mm auto; margin: {{ $empresa->margenSuperiorTicket() }}mm 4mm 3mm; }
            html, body { width: {{ $ancho - 8 }}mm; }
            @media screen { body { margin: 8mm auto; } }
        @endif
    </style>
    @if (!empty($imprimirDirecto))
        <script>
            // se imprime apenas carga; con Chrome en modo --kiosk-printing sale sin dialogo
            window.addEventListener('load', function () {
                window.print();
                window.addEventListener('afterprint', function () { window.close(); });
            });
        </script>
    @endif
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
    {{-- Encabezado --}}
    <div class="centro">
        @if ($logo)
            <img src="{{ $logo }}" style="max-width: {{ $ancho === 58 ? '40mm' : '56mm' }}; max-height: {{ $empresa->altoLogoTicket($ancho) }}mm; margin-bottom: 4px;">
        @endif
        <div class="titulo">{{ $empresa->nombre_comercial ?? $empresa->razon_social }}</div>
        <div>{{ $empresa->razon_social }}</div>
        <div>RUC {{ $empresa->ruc }}</div>
        @if ($comprobante->sucursal?->direccion)
            <div>{{ $comprobante->sucursal->direccion }}</div>
        @endif
        <div class="doc">
            {{ ['00' => 'NOTA DE VENTA', '01' => 'FACTURA ELECTRÓNICA', '03' => 'BOLETA DE VENTA ELECTRÓNICA', '07' => 'NOTA DE CRÉDITO ELECTRÓNICA'][$comprobante->tipo_comprobante_codigo] ?? 'COMPROBANTE' }}
        </div>
        <div class="negrita">{{ $numero }}</div>
        @if ($comprobante->comprobanteRef)
            <div>
                Modifica: {{ ['01' => 'FACTURA', '03' => 'BOLETA'][$comprobante->comprobanteRef->tipo_comprobante_codigo] ?? '' }}
                {{ $comprobante->comprobanteRef->serie }}-{{ str_pad($comprobante->comprobanteRef->correlativo, 6, '0', STR_PAD_LEFT) }}
            </div>
        @endif
    </div>

    @if ($comprobante->estado === 'anulado')
        <div class="anulado">ANULADO</div>
    @elseif ($comprobante->sunat?->estado === 'rechazado')
        <div class="anulado">RECHAZADO POR SUNAT<br>SIN VALIDEZ TRIBUTARIA</div>
    @endif

    <div class="separador"></div>

    {{-- Datos --}}
    <div class="fila">
        <span class="izq">Fecha: {{ $comprobante->fecha_emision->format('d/m/Y') }} {{ substr($comprobante->hora_emision, 0, 5) }}</span>
    </div>
    <div>Cajero: {{ $comprobante->usuario?->nombre_completo ?? '—' }}</div>
    <div class="negrita">Condición: {{ $comprobante->es_credito ? 'CRÉDITO' : 'CONTADO' }}</div>
    {{-- n.º de orden de compra del cliente (solo si la venta lo trae) --}}
    @if (filled($comprobante->orden_compra_cliente))
        <div>Orden de compra: {{ $comprobante->orden_compra_cliente }}</div>
    @endif
    {{-- dato adicional de la venta, con el nombre que le puso la empresa ("Placa: ABC-123") --}}
    @if (filled($comprobante->dato_extra_valor))
        <div class="negrita">{{ $comprobante->dato_extra_nombre }}: {{ $comprobante->dato_extra_valor }}</div>
    @endif
    @if ($comprobante->cliente_nombre)
        <div>Cliente: {{ $comprobante->cliente_nombre }}</div>
        @if ($comprobante->cliente_numero_doc)
            <div>{{ ['1' => 'DNI', '4' => 'CE', '6' => 'RUC', '7' => 'PAS.'][trim((string) $comprobante->cliente_tipo_doc)] ?? 'Doc' }}: {{ $comprobante->cliente_numero_doc }}</div>
        @endif
        @if ($comprobante->tipo_comprobante_codigo === '01' && $comprobante->cliente_direccion)
            <div>Dir: {{ $comprobante->cliente_direccion }}</div>
        @endif
    @endif

    <div class="separador"></div>

    {{-- Items --}}
    <table class="items">
        @foreach ($comprobante->detalles as $detalle)
            <tr>
                <td class="cant">{{ rtrim(rtrim(number_format($detalle->cantidad, 3), '0'), '.') }}</td>
                <td>{{ $detalle->descripcion }}</td>
                <td class="precio">{{ number_format($detalle->precio_unitario, 2) }}</td>
                <td class="importe">{{ number_format($detalle->total, 2) }}</td>
            </tr>
            @if ($detalle->textoSeries() !== '')
                <tr>
                    <td></td>
                    <td colspan="3" class="series">S/N: @foreach ($detalle->piezasSeries() as $pieza)<span>{{ $pieza }}</span> @endforeach</td>
                </tr>
            @endif
            @if ((float) $detalle->descuento > 0)
                <tr>
                    <td></td>
                    <td colspan="2">DSCTO</td>
                    <td class="importe">-{{ number_format($detalle->descuento, 2) }}</td>
                </tr>
            @endif
        @endforeach
    </table>

    <div class="separador"></div>

    {{-- Totales --}}
    <div class="totales">
        @if ((float) $comprobante->total_descuentos > 0)
            <div class="fila"><span class="izq">DESCUENTOS</span><span class="der">-{{ $simbolo }} {{ number_format($comprobante->total_descuentos, 2) }}</span></div>
        @endif
        @if ((float) $comprobante->total_gravado > 0)
            <div class="fila"><span class="izq">OP. GRAVADA</span><span class="der">{{ $simbolo }} {{ number_format($comprobante->total_gravado, 2) }}</span></div>
            <div class="fila"><span class="izq">IGV (18%)</span><span class="der">{{ $simbolo }} {{ number_format($comprobante->total_igv, 2) }}</span></div>
        @endif
        @if ((float) $comprobante->total_exonerado > 0)
            <div class="fila"><span class="izq">OP. EXONERADA</span><span class="der">{{ $simbolo }} {{ number_format($comprobante->total_exonerado, 2) }}</span></div>
        @endif
        @if ((float) $comprobante->total_inafecto > 0)
            <div class="fila"><span class="izq">OP. INAFECTA</span><span class="der">{{ $simbolo }} {{ number_format($comprobante->total_inafecto, 2) }}</span></div>
        @endif
        @if ((float) $comprobante->total_icbper > 0)
            <div class="fila"><span class="izq">ICBPER (BOLSAS)</span><span class="der">{{ $simbolo }} {{ number_format($comprobante->total_icbper, 2) }}</span></div>
        @endif
        <div class="fila total-final"><span class="izq">TOTAL</span><span class="der">{{ $simbolo }} {{ number_format($comprobante->total, 2) }}</span></div>
        <div style="margin-top: 4px; font-size: 9px; font-weight: bold; line-height: 1.3;">
            SON: {{ \App\Support\NumeroALetras::enMoneda((float) $comprobante->total, $enDolares ? 'USD' : 'PEN') }}
        </div>
        @if ($enDolares)
            <div style="margin-top: 3px; font-size: 9px; line-height: 1.3;">
                TIPO DE MONEDA: DÓLARES AMERICANOS<br>
                TIPO DE CAMBIO: S/ {{ number_format((float) $comprobante->tipo_cambio, 3) }}
            </div>
        @endif
    </div>

    {{-- Detracción (solo facturas sujetas): lo que el cliente deposita en el Banco de la Nación y lo que paga al emisor --}}
    @if (! empty($detraccion))
        <div class="separador"></div>
        <div class="negrita">INFORMACIÓN DE LA DETRACCIÓN</div>
        <div style="font-size: 9px; line-height: 1.3;">{{ $detraccion['leyenda'] }}</div>
        <div>Bien o servicio: {{ $detraccion['nombre'] }}</div>
        <div>Medio de pago: {{ $detraccion['medio_pago'] }}</div>
        <div>Cta. Banco de la Nación: {{ $detraccion['cuenta'] ?? '—' }}</div>
        {{-- el depósito es siempre en soles, también cuando la factura va en dólares --}}
        @php $porcentajeDetraccion = rtrim(rtrim(number_format($detraccion['porcentaje'], 2), '0'), '.'); @endphp
        <div class="fila"><span class="izq">{{ $enDolares ? "Detracción {$porcentajeDetraccion} % (se deposita en soles)" : "Detracción ({$porcentajeDetraccion} %)" }}</span><span class="der" style="white-space: nowrap; padding-left: 6px; vertical-align: bottom;">S/ {{ number_format($detraccion['monto'], 2) }}</span></div>
        <div class="fila total-final"><span class="izq">MONTO NETO A PAGAR</span><span class="der">{{ $simbolo }} {{ number_format($detraccion['neto'], 2) }}</span></div>
    @endif

    {{-- Retención del IGV (solo facturas a un agente de retención): lo que retiene el cliente y lo que paga al emisor --}}
    @if (! empty($retencion))
        <div class="separador"></div>
        <div class="negrita">INFORMACIÓN DE LA RETENCIÓN</div>
        <div style="font-size: 9px; line-height: 1.3;">{{ $retencion['leyenda'] }}</div>
        @php $porcentajeRetencion = rtrim(rtrim(number_format($retencion['porcentaje'], 2), '0'), '.'); @endphp
        <div class="fila"><span class="izq">Base de la retención</span><span class="der">{{ $simbolo }} {{ number_format($retencion['base'], 2) }}</span></div>
        <div class="fila"><span class="izq">Retención del IGV ({{ $porcentajeRetencion }} %)</span><span class="der" style="white-space: nowrap; padding-left: 6px; vertical-align: bottom;">{{ $simbolo }} {{ number_format($retencion['monto'], 2) }}</span></div>
        <div class="fila total-final"><span class="izq">MONTO NETO A PAGAR</span><span class="der">{{ $simbolo }} {{ number_format($retencion['neto'], 2) }}</span></div>
    @endif

    {{-- Pagos --}}
    @if ($comprobante->es_credito)
        <div class="credito">
            <div class="titulo-credito">VENTA AL CRÉDITO</div>
            @if ($comprobante->fecha_vencimiento)
                <div class="vence">Pagar hasta el {{ $comprobante->fecha_vencimiento->format('d/m/Y') }}</div>
            @endif
            @if (!empty($abono))
                {{-- lo que el cliente dejo a cuenta en el momento y lo que le queda por pagar --}}
                <div class="fila" style="margin-top: 3px;">
                    <span class="izq">A CUENTA ({{ $nombreMedio($abono->medioPago, $abono->medio_pago_codigo) }})</span>
                    <span class="der">{{ $simbolo }} {{ number_format($abono->montoDocumento(), 2) }}</span>
                </div>
                <div class="fila negrita">
                    <span class="izq">{{ ! empty($detraccion) ? 'SALDO POR PAGAR (sin la detracción)' : (! empty($retencion) ? 'SALDO POR PAGAR (sin la retención)' : 'SALDO') }}</span>
                    <span class="der">{{ $simbolo }} {{ number_format($porPagar - $abono->montoDocumento(), 2) }}</span>
                </div>
            @elseif (! empty($detraccion))
                {{-- factura con detracción: lo fiado es el neto, no el total --}}
                <div class="fila negrita" style="margin-top: 3px;">
                    <span class="izq">SALDO POR PAGAR (sin la detracción)</span>
                    <span class="der">{{ $simbolo }} {{ number_format($porPagar, 2) }}</span>
                </div>
            @elseif (! empty($retencion))
                {{-- factura con retención del IGV: lo fiado es el neto, no el total --}}
                <div class="fila negrita" style="margin-top: 3px;">
                    <span class="izq">SALDO POR PAGAR (sin la retención)</span>
                    <span class="der">{{ $simbolo }} {{ number_format($porPagar, 2) }}</span>
                </div>
            @endif
        </div>
    @elseif ($comprobante->pagos->isNotEmpty())
        <div class="separador"></div>
        @foreach ($comprobante->pagos as $pago)
            <div class="fila">
                <span class="izq">{{ $nombreMedio($pago->medioPago, $pago->medio_pago_codigo) }}</span>
                <span class="der">{{ $simbolo }} {{ number_format($pago->montoDocumento(), 2) }}</span>
            </div>
        @endforeach
    @endif

    {{-- Programa de puntos: lo que movio esta venta y cuanto tiene el cliente --}}
    @if (!empty($puntos))
        <div class="separador"></div>
        @if ($puntos['canjeados'] > 0)
            <div class="fila"><span class="izq">Puntos canjeados</span><span class="der">-{{ $puntos['canjeados'] }}</span></div>
        @endif
        @if ($puntos['ganados'] > 0)
            <div class="fila"><span class="izq">Puntos ganados</span><span class="der">+{{ $puntos['ganados'] }}</span></div>
        @endif
        <div class="fila negrita"><span class="izq">TUS PUNTOS</span><span class="der">{{ $puntos['saldo'] }}</span></div>
    @endif

    {{-- QR y hash del comprobante electronico --}}
    @if (!empty($qr))
        <div class="separador"></div>
        <div class="centro">
            <img src="{{ $qr }}" style="width: {{ $ancho === 58 ? '20mm' : '24mm' }}; height: {{ $ancho === 58 ? '20mm' : '24mm' }};">
            @if (!empty($hash))
                <div style="font-size: 7.5px; word-break: break-all;">Hash: {{ $hash }}</div>
            @endif
            <div style="font-size: 7.5px; margin-top: 2px;">
                Representación impresa de la
                {{ ['01' => 'Factura', '03' => 'Boleta de Venta', '07' => 'Nota de Crédito'][$comprobante->tipo_comprobante_codigo] ?? 'Comprobante' }} Electrónica.
                <br>Consulte su comprobante en {{ parse_url((string) config('app.url'), PHP_URL_HOST) }}/consulta
            </div>
        </div>
    @endif

    <div class="pie">
        ¡Gracias por su compra!
        @if ($comprobante->tipo_comprobante_codigo === '00')
            <br>Documento interno — no es comprobante de pago
        @endif
    </div>
</body>
</html>
