<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Helvetica', 'Arial', sans-serif; font-size: 11px; color: #1c1917; }
        table { border-collapse: collapse; width: 100%; }

        .encabezado td { vertical-align: top; }
        .marca { font-size: 22px; font-weight: 700; color: #047857; letter-spacing: -0.3px; }
        .emisor { margin-top: 4px; color: #44403c; line-height: 1.55; font-size: 10px; }
        .emisor .razon { font-weight: 700; color: #1c1917; font-size: 10.5px; }

        .cuadro-doc { width: 220px; border: 2px solid #047857; border-radius: 6px; text-align: center; padding: 10px 8px; }
        .cuadro-doc .ruc { font-size: 11.5px; font-weight: 700; }
        .cuadro-doc .tipo { font-size: 12px; font-weight: 700; margin: 6px 0; padding: 5px 0; background: #047857; color: #fff; border-radius: 4px; letter-spacing: 0.6px; }
        .cuadro-doc .numero { font-size: 15px; font-weight: 700; letter-spacing: 1px; }

        .seccion { margin-top: 16px; }
        .caja { border: 1px solid #d6d3d1; border-radius: 6px; padding: 10px 12px; }
        .caja-titulo { font-size: 9px; font-weight: 700; color: #57534e; text-transform: uppercase; letter-spacing: 0.8px; margin-bottom: 6px; }
        .caja td { padding: 3px 3px; vertical-align: top; }
        .etiqueta { color: #78716c; font-size: 9.5px; text-transform: uppercase; letter-spacing: 0.4px; white-space: nowrap; width: 130px; }
        .fuerte { font-weight: 700; }

        .items th {
            background: #f5f5f4; border: 1px solid #d6d3d1; padding: 7px 8px;
            font-size: 9px; text-transform: uppercase; letter-spacing: 0.4px; color: #57534e; text-align: left;
        }
        .items td { border: 1px solid #e7e5e4; padding: 8px 8px; vertical-align: top; }
        .num { text-align: right !important; white-space: nowrap; }
        .detalle { color: #57534e; font-size: 10px; margin-top: 2px; }

        .total td { padding: 8px 8px; font-size: 14px; font-weight: 700; border-top: 2px solid #1c1917; }

        .letras { border: 1px solid #d6d3d1; border-radius: 6px; padding: 8px 12px; background: #fafaf9; }
        .letras .rotulo { display: block; font-size: 9px; color: #78716c; letter-spacing: 0.5px; text-transform: uppercase; margin-bottom: 2px; }
        .letras .monto { font-size: 11px; font-weight: 700; }

        .sello { margin-top: 18px; text-align: center; }
        .sello span { display: inline-block; border: 2px solid #047857; color: #047857; border-radius: 6px; padding: 5px 18px; font-size: 13px; font-weight: 700; letter-spacing: 4px; }

        .leyenda { margin-top: 22px; font-size: 8.5px; color: #78716c; line-height: 1.55; text-align: center; }
    </style>
</head>
<body>
@php
    $fecha = fn ($f) => $f ? \Carbon\Carbon::parse($f)->format('d/m/Y') : '—';
    $mesesTexto = $pago->meses === 1 ? '1 mes' : "{$pago->meses} meses";
@endphp

<table class="encabezado">
    <tr>
        <td>
            <div class="marca">{{ $emisor['marca'] ?? 'InkaPos' }}</div>
            <div class="emisor">
                @if (! empty($emisor['razon_social']))<div class="razon">{{ $emisor['razon_social'] }}</div>@endif
                @if (! empty($emisor['direccion'])){{ $emisor['direccion'] }}<br>@endif
                @if (! empty($emisor['telefono']))Tel. {{ $emisor['telefono'] }}@endif
                @if (! empty($emisor['telefono']) && ! empty($emisor['web'])) · @endif
                @if (! empty($emisor['web'])){{ $emisor['web'] }}@endif
            </div>
        </td>
        <td style="width: 230px; text-align: right;">
            <div class="cuadro-doc" style="margin-left: auto;">
                @if (! empty($emisor['ruc']))<div class="ruc">R.U.C. {{ $emisor['ruc'] }}</div>@endif
                <div class="tipo">RECIBO DE PAGO</div>
                <div class="numero">N.° {{ $pago->codigo() }}</div>
            </div>
        </td>
    </tr>
</table>

<div class="seccion caja">
    <div class="caja-titulo">Recibimos de</div>
    <table>
        <tr><td class="etiqueta">Razón social</td><td class="fuerte">{{ $empresa->razon_social }}</td></tr>
        <tr><td class="etiqueta">R.U.C.</td><td>{{ $empresa->ruc }}</td></tr>
        @if ($empresa->nombre_comercial && $empresa->nombre_comercial !== $empresa->razon_social)
            <tr><td class="etiqueta">Nombre comercial</td><td>{{ $empresa->nombre_comercial }}</td></tr>
        @endif
        <tr><td class="etiqueta">Fecha de pago</td><td class="fuerte">{{ $fecha($pago->fecha_pago) }}</td></tr>
        @if ($pago->medio)
            <tr><td class="etiqueta">Medio de pago</td><td>{{ $pago->medio }}</td></tr>
        @endif
    </table>
</div>

<div class="seccion">
    <table class="items">
        <thead>
            <tr>
                <th>Concepto</th>
                <th style="width: 190px;">Periodo</th>
                <th class="num" style="width: 110px;">Importe</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td>
                    <div class="fuerte">Suscripción {{ $emisor['marca'] ?? 'InkaPos' }} — plan {{ $pago->plan?->nombre ?? '—' }}</div>
                    <div class="detalle">{{ $mesesTexto }}</div>
                    @if ($pago->nota)<div class="detalle">{{ $pago->nota }}</div>@endif
                </td>
                <td>Del {{ $fecha($pago->periodo_desde) }}<br>al {{ $fecha($pago->periodo_hasta) }}</td>
                <td class="num">S/ {{ number_format((float) $pago->monto, 2) }}</td>
            </tr>
        </tbody>
    </table>
    <table class="total">
        <tr>
            <td style="text-align: right;">TOTAL PAGADO</td>
            <td class="num" style="width: 130px;">S/ {{ number_format((float) $pago->monto, 2) }}</td>
        </tr>
    </table>
</div>

<div class="seccion letras">
    <span class="rotulo">Son</span>
    <span class="monto">{{ $letras }}</span>
</div>

<div class="sello"><span>PAGADO</span></div>

<p class="leyenda">
    Este recibo acredita el pago de la suscripción al sistema {{ $emisor['marca'] ?? 'InkaPos' }} por el periodo indicado.<br>
    No es un comprobante de pago electrónico SUNAT.
</p>
</body>
</html>
