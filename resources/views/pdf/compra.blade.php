<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', Arial, sans-serif; font-size: 12px; color: #262626; padding: 32px; }

        .encabezado { display: table; width: 100%; margin-bottom: 24px; }
        .encabezado .col { display: table-cell; vertical-align: top; }
        .empresa-nombre { font-size: 18px; font-weight: 700; }
        .empresa-dato { color: #737373; margin-top: 2px; }
        .titulo { text-align: right; }
        .titulo h1 { font-size: 16px; letter-spacing: 2px; color: #059669; }
        .titulo .fecha { color: #737373; margin-top: 4px; }

        .info { width: 100%; border: 1px solid #e7e5e4; border-radius: 8px; padding: 12px 16px; margin-bottom: 20px; }
        .info table { width: 100%; border-collapse: collapse; }
        .info td { padding: 3px 0; vertical-align: top; }
        .info .etiqueta { color: #737373; width: 130px; }

        table.items { width: 100%; border-collapse: collapse; }
        table.items th {
            text-align: left; font-size: 10px; text-transform: uppercase; letter-spacing: 1px;
            color: #737373; border-bottom: 2px solid #059669; padding: 6px 8px;
        }
        table.items td { padding: 7px 8px; border-bottom: 1px solid #f5f5f4; }
        table.items .num { text-align: right; }
        table.items .cant { text-align: center; }
        .presentacion { color: #737373; font-size: 11px; }

        .total-fila td { border-bottom: none; padding-top: 12px; }
        .total-etiqueta { text-align: right; font-weight: 700; }
        .total-valor { text-align: right; font-weight: 700; font-size: 15px; color: #059669; }

        table.items .desglose-fila td { border-bottom: none; padding: 2px 8px; color: #737373; font-size: 11px; }
        table.items .desglose-etiqueta, table.items .desglose-valor { text-align: right; }
        table.items .desglose-primera td { padding-top: 12px; }
        table.items .total-tras-desglose td { padding-top: 6px; }
        table.items .percepcion-fila td { padding-top: 8px; }

        .pie { margin-top: 28px; padding-top: 12px; border-top: 1px solid #e7e5e4; color: #a3a3a3; font-size: 10px; }
    </style>
</head>
<body>
    <div class="encabezado">
        <div class="col">
            <div class="empresa-nombre">{{ $empresa->nombre_comercial ?? $empresa->razon_social }}</div>
            <div class="empresa-dato">{{ $empresa->razon_social }}</div>
            <div class="empresa-dato">RUC {{ $empresa->ruc }}</div>
        </div>
        <div class="col titulo">
            <h1>REGISTRO DE COMPRA</h1>
            <div class="fecha">{{ $compra->fecha->format('d/m/Y') }}</div>
        </div>
    </div>

    <div class="info">
        <table>
            <tr>
                <td class="etiqueta">Proveedor</td>
                <td><strong>{{ $compra->proveedor?->razon_social ?? 'Sin proveedor' }}</strong></td>
                <td class="etiqueta">Documento</td>
                <td>{{ $compra->serie_numero ?? '—' }}</td>
            </tr>
            <tr>
                <td class="etiqueta">RUC proveedor</td>
                <td>{{ $compra->proveedor?->ruc ? trim($compra->proveedor->ruc) : '—' }}</td>
                <td class="etiqueta">Condición</td>
                <td>{{ $compra->es_credito ? 'Crédito' : 'Contado' }}</td>
            </tr>
            <tr>
                <td class="etiqueta">Sucursal</td>
                <td>{{ $compra->sucursal?->nombre ?? '—' }}</td>
                <td class="etiqueta">Registrada por</td>
                <td>{{ $compra->usuario?->nombre_completo ?? '—' }}</td>
            </tr>
        </table>
    </div>

    <table class="items">
        <thead>
            <tr>
                <th class="cant">Cant.</th>
                <th>Producto</th>
                <th class="num">Costo unit.</th>
                <th class="num">Subtotal</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($compra->detalles as $detalle)
                <tr>
                    <td class="cant">{{ rtrim(rtrim(number_format($detalle->cantidad, 3), '0'), '.') }}</td>
                    <td>
                        {{ $detalle->producto?->nombre ?? '—' }}
                        @if ($detalle->presentacion && $detalle->presentacion->nombre !== 'Unidad')
                            <span class="presentacion">({{ $detalle->presentacion->nombre }})</span>
                        @endif
                    </td>
                    <td class="num">S/ {{ number_format($detalle->costo_unitario, 2) }}</td>
                    <td class="num">S/ {{ number_format($detalle->total, 2) }}</td>
                </tr>
            @endforeach
            {{-- datos para el contador: solo en las compras que los guardaron; van encima del total, como en una factura --}}
            @if ($compra->tieneDesglose())
                <tr class="desglose-fila desglose-primera">
                    <td colspan="2"></td>
                    <td class="desglose-etiqueta">Base gravada</td>
                    <td class="desglose-valor">S/ {{ number_format((float) $compra->total_gravado, 2) }}</td>
                </tr>
                <tr class="desglose-fila">
                    <td colspan="2"></td>
                    <td class="desglose-etiqueta">IGV</td>
                    <td class="desglose-valor">S/ {{ number_format((float) $compra->total_igv, 2) }}</td>
                </tr>
                @if ((float) $compra->total_no_gravado > 0)
                    <tr class="desglose-fila">
                        <td colspan="2"></td>
                        <td class="desglose-etiqueta">No gravado</td>
                        <td class="desglose-valor">S/ {{ number_format((float) $compra->total_no_gravado, 2) }}</td>
                    </tr>
                @endif
            @endif
            <tr @class(['total-fila', 'total-tras-desglose' => $compra->tieneDesglose()])>
                <td colspan="2"></td>
                <td class="total-etiqueta">TOTAL</td>
                <td class="total-valor">S/ {{ number_format($compra->total, 2) }}</td>
            </tr>
            {{-- percepción que cobró el proveedor: va aparte del total del comprobante y se suma a lo que se le paga --}}
            @if ($compra->tienePercepcion())
                <tr class="desglose-fila percepcion-fila">
                    <td colspan="2"></td>
                    <td class="desglose-etiqueta">{{ $compra->etiquetaPercepcion() }}</td>
                    <td class="desglose-valor">S/ {{ number_format((float) $compra->percepcion_monto, 2) }}</td>
                </tr>
                <tr class="total-fila total-tras-desglose">
                    <td colspan="2"></td>
                    <td class="total-etiqueta">TOTAL A PAGAR</td>
                    <td class="total-valor">S/ {{ number_format($compra->totalAPagar(), 2) }}</td>
                </tr>
            @endif
        </tbody>
    </table>

    <div class="pie">
        Documento interno de control de compras · generado el {{ now()->format('d/m/Y H:i') }}
    </div>
</body>
</html>
