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
        .totales { margin-top: 4px; }
        .total-final { font-size: 12px; font-weight: 700; }
        .anulado {
            border: 2px solid #000; text-align: center; font-size: 13px; font-weight: 700;
            padding: 4px; margin: 6px 0; letter-spacing: 3px;
        }
        .nota { margin-top: 2px; line-height: 1.3; word-wrap: break-word; }
        .pie { margin-top: 8px; text-align: center; font-size: 8.5px; line-height: 1.3; }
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
    @php
        $enDolares = \App\Support\Moneda::esDolares($moneda);
        $tcReferencial = (float) ($tipoCambio ?? 1);
    @endphp

    {{-- Encabezado --}}
    <div class="centro">
        @if ($logo)
            <img src="{{ $logo }}" style="max-width: {{ $ancho === 58 ? '40mm' : '56mm' }}; max-height: {{ $empresa->altoLogoTicket($ancho) }}mm; margin-bottom: 4px;">
        @endif
        <div class="titulo">{{ $empresa->nombre_comercial ?? $empresa->razon_social }}</div>
        <div>{{ $empresa->razon_social }}</div>
        <div>RUC {{ $empresa->ruc }}</div>
        @if ($cotizacion->sucursal?->direccion)
            <div>{{ $cotizacion->sucursal->direccion }}</div>
        @endif
        <div class="doc">COTIZACIÓN</div>
        <div class="negrita">{{ $cotizacion->codigo() }}</div>
    </div>

    @if ($cotizacion->estado === 'anulada')
        <div class="anulado">ANULADA</div>
    @endif

    <div class="separador"></div>

    {{-- Datos --}}
    <div>Fecha: {{ $cotizacion->fecha_emision->format('d/m/Y') }}</div>
    <div class="negrita">Válida hasta: {{ $cotizacion->valida_hasta->format('d/m/Y') }}</div>
    <div>Vendedor: {{ $cotizacion->usuario?->nombre_completo ?? '—' }}</div>
    <div>Condición: {{ $cotizacion->es_credito ? 'CRÉDITO' : 'CONTADO' }}</div>
    @if ($cotizacion->cliente_nombre)
        <div>Cliente: {{ $cotizacion->cliente_nombre }}</div>
        @if ($cotizacion->cliente_numero_doc)
            <div>{{ ['1' => 'DNI', '4' => 'CE', '6' => 'RUC', '7' => 'PAS.'][trim((string) $cotizacion->cliente_tipo_doc)] ?? 'Doc' }}: {{ $cotizacion->cliente_numero_doc }}</div>
        @endif
    @endif
    @if ($cotizacion->tiempo_entrega)
        <div>Entrega: {{ $cotizacion->tiempo_entrega }}</div>
    @endif
    @if ($cotizacion->direccion_envio)
        <div>Entregar en: {{ $cotizacion->direccion_envio }}</div>
    @endif

    <div class="separador"></div>

    {{-- Items --}}
    <table class="items">
        @foreach ($cotizacion->detalles as $detalle)
            <tr>
                <td class="cant">{{ rtrim(rtrim(number_format($detalle->cantidad, 3), '0'), '.') }}</td>
                <td>{{ $detalle->descripcion }}</td>
                <td class="precio">{{ number_format($detalle->precio_unitario, 2) }}</td>
                <td class="importe">{{ number_format($detalle->total, 2) }}</td>
            </tr>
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
        @if ((float) $cotizacion->total_descuentos > 0)
            <div class="fila"><span class="izq">DESCUENTOS</span><span class="der">-{{ $simbolo }} {{ number_format($cotizacion->total_descuentos, 2) }}</span></div>
        @endif
        @if ((float) $cotizacion->total_gravado > 0)
            <div class="fila"><span class="izq">OP. GRAVADA</span><span class="der">{{ $simbolo }} {{ number_format($cotizacion->total_gravado, 2) }}</span></div>
            <div class="fila"><span class="izq">IGV (18%)</span><span class="der">{{ $simbolo }} {{ number_format($cotizacion->total_igv, 2) }}</span></div>
        @endif
        @if ((float) $cotizacion->total_exonerado > 0)
            <div class="fila"><span class="izq">OP. EXONERADA</span><span class="der">{{ $simbolo }} {{ number_format($cotizacion->total_exonerado, 2) }}</span></div>
        @endif
        @if ((float) $cotizacion->total_inafecto > 0)
            <div class="fila"><span class="izq">OP. INAFECTA</span><span class="der">{{ $simbolo }} {{ number_format($cotizacion->total_inafecto, 2) }}</span></div>
        @endif
        <div class="fila total-final"><span class="izq">TOTAL</span><span class="der">{{ $simbolo }} {{ number_format($cotizacion->total, 2) }}</span></div>
        <div style="margin-top: 4px; font-size: 9px; font-weight: bold; line-height: 1.3;">
            SON: {{ $letras }}
        </div>
        @if ($enDolares)
            <div style="margin-top: 3px; font-size: 9px; line-height: 1.3;">
                TIPO DE MONEDA: DÓLARES AMERICANOS
                @if ($tcReferencial > 1)
                    <br>TIPO DE CAMBIO: S/ {{ number_format($tcReferencial, 3) }} (referencial)
                @endif
            </div>
        @endif
    </div>

    @if ($cotizacion->observaciones)
        <div class="separador"></div>
        <div class="negrita">OBSERVACIONES</div>
        <div class="nota">{!! nl2br(e($cotizacion->observaciones)) !!}</div>
    @endif

    @if ($empresa->cuentas_bancarias)
        <div class="separador"></div>
        <div class="negrita">CUENTAS PARA EL PAGO</div>
        <div class="nota">{!! nl2br(e($empresa->cuentas_bancarias)) !!}</div>
    @endif

    <div class="pie">
        Esta cotización no es un comprobante de pago.
        <br>Precios válidos hasta el {{ $cotizacion->valida_hasta->format('d/m/Y') }}, sujetos a disponibilidad de stock.
    </div>
</body>
</html>
