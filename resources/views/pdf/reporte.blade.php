<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    {{-- con "también en los reportes" (Empresa → Comprobante PDF) llevan el logo y el color de la empresa; si no, el verde de siempre --}}
    @php
        $colorReporte = ! empty($diseno['reportes']) && ! empty($diseno['color']) ? $diseno['color'] : '#059669';
        $logo = $logo ?? null;
        $conDiseno = ! empty($diseno['reportes']);
        $sobreColorReporte = \App\Support\DisenoComprobante::textoSobre($colorReporte);
        // con el diseño "Recuadros" los bordes van del color elegido; con el clásico, en gris
        $bordeReporte = $conDiseno && ($diseno['plantilla'] ?? '') === 'recuadros' ? ($diseno['color'] ?? \App\Support\DisenoComprobante::COLOR_BASE) : '#d6d3d1';
        if ($conDiseno && empty($diseno['color'])) {
            $colorReporte = \App\Support\DisenoComprobante::COLOR_BASE;
            $sobreColorReporte = '#ffffff';
        }
    @endphp
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', Arial, sans-serif; font-size: 11px; color: #262626; padding: 28px; }

        .encabezado { display: table; width: 100%; margin-bottom: 18px; }
        .encabezado .col { display: table-cell; vertical-align: top; }
        .encabezado .col-logo { width: 1%; padding-right: 12px; vertical-align: middle; }
        .encabezado .col-logo img { max-height: 56px; max-width: 150px; }
        .empresa-nombre { font-size: 15px; font-weight: 700; }
        .empresa-dato { color: #737373; margin-top: 1px; font-size: 10px; }
        .titulo { text-align: right; }
        .titulo h1 { font-size: 14px; letter-spacing: 1px; color: {{ $colorReporte }}; }
        .titulo .sub { color: #737373; margin-top: 3px; font-size: 10px; }

        .resumen { display: table; width: 100%; margin-bottom: 14px; border: 1px solid #e7e5e4; border-radius: 8px; }
        .resumen .celda { display: table-cell; padding: 8px 14px; border-right: 1px solid #e7e5e4; }
        .resumen .celda:last-child { border-right: none; }
        .resumen .etiqueta { color: #737373; font-size: 9px; text-transform: uppercase; letter-spacing: 1px; }
        .resumen .valor { font-weight: 700; font-size: 12px; margin-top: 2px; }

        table.datos { width: 100%; border-collapse: collapse; }
        table.datos th {
            text-align: left; font-size: 9px; text-transform: uppercase; letter-spacing: 1px;
            color: #737373; border-bottom: 2px solid {{ $colorReporte }}; padding: 5px 7px;
        }
        table.datos td { padding: 5px 7px; border-bottom: 1px solid #f5f5f4; }
        table.datos tr:nth-child(even) td { background: #fafaf9; }
        table.datos th.num, table.datos td.num { text-align: right; }

        .nota { color: #737373; font-size: 10px; line-height: 1.45; margin-bottom: 14px; }

        .vacio { text-align: center; color: #a3a3a3; padding: 30px 0; }
        @if ($conDiseno)
        /* con "Usar también en los reportes": encabezado en recuadro y tabla con bordes y títulos pintados */
        .encabezado { border: 1px solid {{ $bordeReporte }}; border-radius: 8px; padding: 10px 14px; margin-bottom: 14px; }
        .encabezado .col { vertical-align: middle; }
        .empresa-nombre { font-size: 16px; }
        .titulo h1 { font-size: 15px; }
        .resumen { border-color: {{ $bordeReporte }}; }
        .resumen .celda { border-right-color: {{ $bordeReporte }}; }
        .resumen .valor { font-size: 13px; }
        table.datos th {
            background: {{ $colorReporte }}; color: {{ $sobreColorReporte }}; border: 1px solid {{ $colorReporte }};
            padding: 6px 7px; letter-spacing: 0.5px;
        }
        table.datos td { border: 1px solid {{ $bordeReporte }}; color: #1c1917; }
        table.datos tr:nth-child(even) td { background: #f7f7f6; }
        @endif

        .pie { margin-top: 20px; padding-top: 10px; border-top: 1px solid #e7e5e4; color: #a3a3a3; font-size: 9px; }
    </style>
</head>
<body>
    <div class="encabezado">
        @if ($logo)
            <div class="col col-logo"><img src="{{ $logo }}"></div>
        @endif
        <div class="col"@if ($logo) style="vertical-align: middle;"@endif>
            <div class="empresa-nombre">{{ $empresa->nombre_comercial ?? $empresa->razon_social }}</div>
            <div class="empresa-dato">{{ $empresa->razon_social }} · RUC {{ $empresa->ruc }}</div>
        </div>
        <div class="col titulo">
            <h1>{{ mb_strtoupper($titulo) }}</h1>
            <div class="sub">{{ $subtitulo }}</div>
        </div>
    </div>

    @if (count($resumen))
        <div class="resumen">
            @foreach ($resumen as $celda)
                <div class="celda">
                    <div class="etiqueta">{{ $celda['etiqueta'] }}</div>
                    <div class="valor">{{ $celda['valor'] }}</div>
                </div>
            @endforeach
        </div>
    @endif

    @if (filled($nota ?? null))
        <p class="nota">{{ $nota }}</p>
    @endif

    @php
        $numericas = array_values((array) ($numericas ?? []));
    @endphp
    <table class="datos">
        <thead>
            <tr>
                @foreach ($columnas as $i => $columna)
                    <th{!! in_array($i, $numericas, true) ? ' class="num"' : '' !!}>{{ $columna }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse ($filas as $fila)
                <tr>
                    @foreach ($fila as $i => $celda)
                        <td{!! in_array($i, $numericas, true) ? ' class="num"' : '' !!}>{{ $celda }}</td>
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="{{ count($columnas) }}" class="vacio">Sin datos en el rango seleccionado.</td></tr>
            @endforelse
        </tbody>
    </table>

    <div class="pie">
        Generado el {{ now()->format('d/m/Y H:i') }} · {{ count($filas) }} registro{{ count($filas) === 1 ? '' : 's' }}
    </div>
</body>
</html>
