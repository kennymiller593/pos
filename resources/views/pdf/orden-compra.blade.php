<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    {{-- diseño elegido por la empresa (Empresa → Comprobante PDF), el mismo de sus boletas y facturas; sin nada
         elegido sale el de siempre --}}
    @php
        $diseno = $diseno ?? \App\Support\DisenoComprobante::normalizar(null);
        $recuadros = $diseno['plantilla'] === 'recuadros';
        $conColor = $diseno['color'] !== null;
        $color = $diseno['color'] ?? \App\Support\DisenoComprobante::COLOR_BASE;
        $sobreColor = \App\Support\DisenoComprobante::textoSobre($color);
        $masBorde = \App\Support\DisenoComprobante::BORDES[$diseno['borde'] ?? 'fino'] ?? 0;
        $contacto = collect([$diseno['telefono'] ? 'Tel. ' . $diseno['telefono'] : null, $diseno['correo']])->filter()->implode(' · ');
    @endphp
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Helvetica', 'Arial', sans-serif; font-size: 10.5px; color: #1c1917; }
        table { border-collapse: collapse; width: 100%; }

        .encabezado td { vertical-align: top; }
        .empresa-nombre { font-size: 16px; font-weight: 700; }
        .empresa-lema { margin-top: 2px; font-size: 10px; font-weight: 700; color: #44403c; line-height: 1.35; }
        .empresa-datos { margin-top: 3px; color: #44403c; line-height: 1.5; }

        .cuadro-doc { width: 230px; border: 2px solid #1c1917; border-radius: 6px; text-align: center; padding: 10px 8px; }
        .cuadro-doc .ruc { font-size: 12px; font-weight: 700; }
        .cuadro-doc .tipo { font-size: 12px; font-weight: 700; margin: 6px 0; padding: 5px 0; background: #1c1917; color: #fff; border-radius: 4px; letter-spacing: 0.5px; }
        .cuadro-doc .numero { font-size: 14px; font-weight: 700; letter-spacing: 1px; }

        .seccion { margin-top: 12px; }
        .bloques td.bloque { width: 50%; vertical-align: top; }
        .caja { border: 1px solid #d6d3d1; border-radius: 6px; padding: 8px 10px; }
        .caja-titulo { font-size: 9px; font-weight: 700; color: #57534e; text-transform: uppercase; letter-spacing: 0.8px; margin-bottom: 4px; }
        .caja td { padding: 2px 3px; vertical-align: top; }
        .etiqueta { color: #78716c; font-size: 9px; text-transform: uppercase; letter-spacing: 0.4px; white-space: nowrap; width: 112px; }
        .fuerte { font-weight: 700; }

        .items th {
            background: #f5f5f4; border: 1px solid #d6d3d1; padding: 6px 6px;
            font-size: 9px; text-transform: uppercase; letter-spacing: 0.4px; color: #57534e;
        }
        .items td { border: 1px solid #e7e5e4; padding: 5px 6px; vertical-align: top; }
        .items .codigo { font-family: 'Courier New', monospace; font-size: 9.5px; color: #44403c; word-break: break-all; }
        .num { text-align: right; white-space: nowrap; }
        .centrado { text-align: center; }

        .letras { border: 1px solid #d6d3d1; border-radius: 6px; padding: 8px 12px; background: #fafaf9; }
        .letras .rotulo { display: block; font-size: 9px; color: #78716c; letter-spacing: 0.5px; text-transform: uppercase; margin-bottom: 2px; }
        .letras .monto { font-size: 11px; font-weight: 700; }

        .totales td { padding: 3px 8px; }
        .totales .fila-total td { border-top: 2px solid #1c1917; font-size: 13px; font-weight: 700; padding-top: 6px; }

        .nota { border: 1px solid #d6d3d1; border-radius: 6px; padding: 8px 12px; line-height: 1.55; }
        .nota .rotulo { display: block; font-size: 9px; color: #78716c; letter-spacing: 0.5px; text-transform: uppercase; margin-bottom: 2px; }

        .firma { width: 240px; text-align: center; }
        .firma .espacio { height: 58px; }
        .firma img { max-height: 58px; max-width: 200px; }
        .firma .linea { border-top: 1px solid #1c1917; margin-top: 4px; padding-top: 4px; }
        .firma .nombre { font-weight: 700; font-size: 10.5px; }
        .firma .cargo { color: #57534e; font-size: 9.5px; }

        .leyenda { margin-top: 14px; font-size: 8.5px; color: #78716c; line-height: 1.5; text-align: center; }
        .anulado {
            margin-top: 12px; border: 3px solid #dc2626; color: #dc2626; text-align: center;
            font-size: 20px; font-weight: 700; letter-spacing: 8px; padding: 6px; border-radius: 6px;
        }
        .evitar-corte { page-break-inside: avoid; }
        @include('pdf.partials.diseno-documento')
    </style>
</head>
<body>
    @php
        $enDolares = \App\Support\Moneda::esDolares($orden->moneda);
        $modo = $orden->igv_modo;
        $cantidad = fn ($n) => rtrim(rtrim(number_format((float) $n, 3), '0'), '.');
        // el precio unitario lleva más decimales solo si los tiene (0.125 sale como 0.125, 10.5 como 10.50)
        $precio = function ($n) {
            $decimales = strlen(rtrim(substr(number_format((float) $n, 6, '.', ''), -6), '0'));
            return number_format((float) $n, max(2, $decimales));
        };
        $conCodigo = $orden->detalles->contains(fn ($d) => filled($d->codigo_proveedor));
        $leyendaPrecios = match ($modo) {
            'incluido' => 'Precios con IGV incluido',
            'sin_igv' => 'Precios sin IGV',
            default => 'Precios sin IGV (el IGV se suma al final)',
        };
    @endphp

    {{-- Encabezado: datos de la empresa que emite + cuadro del documento --}}
    <table class="encabezado">
        <tr>
            <td class="celda-emisor">
                {{-- el logo va arriba del nombre; en "Recuadros", a su izquierda --}}
                @if ($logo && ! $recuadros)
                    <img src="{{ $logo }}" style="max-height: 58px; max-width: 180px; margin-bottom: 6px;">
                @endif
                <table class="emisor">
                    <tr>
                        @if ($logo && $recuadros)
                            <td class="emisor-logo"><img src="{{ $logo }}" style="max-height: 92px; max-width: 170px;"></td>
                        @endif
                        <td>
                            <div class="empresa-nombre">{{ $empresa->nombre_comercial ?: $empresa->razon_social }}</div>
                            @if ($diseno['lema'])
                                <div class="empresa-lema">{{ $diseno['lema'] }}</div>
                            @endif
                            <div class="empresa-datos">
                                @if ($empresa->nombre_comercial)
                                    {{ $empresa->razon_social }}<br>
                                @endif
                                @if ($orden->sucursal?->direccion)
                                    {{ $orden->sucursal->direccion }}<br>
                                @endif
                                {{-- el teléfono y el correo del diseño, si la empresa los puso; si no, el de la sucursal --}}
                                @if ($contacto !== '')
                                    {{ $contacto }}
                                @elseif ($orden->sucursal?->telefono)
                                    Tel. {{ $orden->sucursal->telefono }}
                                @endif
                            </div>
                        </td>
                    </tr>
                </table>
            </td>
            @if ($recuadros)
                <td class="separador"></td>
            @endif
            <td class="celda-doc" style="width: 240px; text-align: {{ $recuadros ? 'center' : 'right' }};">
                <div class="cuadro-doc">
                    <div class="ruc">RUC {{ $empresa->ruc }}</div>
                    <div class="tipo">{{ mb_strtoupper($orden->titulo()) }}</div>
                    <div class="numero">{{ $orden->codigo() }}</div>
                </div>
            </td>
        </tr>
    </table>

    @if ($orden->estado === 'anulada')
        <div class="anulado">ANULADA</div>
    @endif

    {{-- Proveedor y datos de la orden --}}
    <table class="seccion bloques">
        <tr>
            <td class="bloque" style="padding-right: 6px;">
                <div class="caja"><div class="caja-interior">
                    <div class="caja-titulo">Proveedor</div>
                    <table>
                        <tr><td class="etiqueta">Señores</td><td class="fuerte">{{ $orden->proveedor_razon_social }}</td></tr>
                        <tr><td class="etiqueta">RUC</td><td>{{ $orden->proveedor_ruc ?: '—' }}</td></tr>
                        <tr><td class="etiqueta">Dirección</td><td>{{ $orden->proveedor_direccion ?: '—' }}</td></tr>
                        <tr><td class="etiqueta">Atención</td><td>{{ $orden->atencion ?: '—' }}</td></tr>
                    </table>
                </div></div>
            </td>
            <td class="bloque" style="padding-left: 6px;">
                <div class="caja"><div class="caja-interior">
                    <div class="caja-titulo">Datos de la orden</div>
                    <table>
                        <tr><td class="etiqueta">Fecha</td><td>{{ $orden->fecha_emision->format('d/m/Y') }}</td></tr>
                        <tr><td class="etiqueta">{{ $orden->tipo === 'servicio' ? 'Fecha del servicio' : 'Entrega' }}</td><td>{{ $orden->fecha_entrega?->format('d/m/Y') ?? '—' }}</td></tr>
                        <tr>
                            <td class="etiqueta">Moneda</td>
                            <td>
                                {{ $enDolares ? 'Dólares americanos (US$)' : 'Soles (S/)' }}
                                @if ($enDolares && (float) $orden->tipo_cambio > 1)
                                    · T.C. {{ number_format((float) $orden->tipo_cambio, 3) }}
                                @endif
                            </td>
                        </tr>
                        @if ($orden->referencia_proveedor)
                            <tr><td class="etiqueta">Ref. cotización</td><td class="fuerte" style="word-break: break-all;">{{ $orden->referencia_proveedor }}</td></tr>
                        @endif
                        <tr><td class="etiqueta">Condición de pago</td><td>{{ $orden->condicion_pago ?: '—' }}</td></tr>
                    </table>
                </div></div>
            </td>
        </tr>
    </table>

    {{-- A quién se factura y dónde se entrega --}}
    @if ($orden->facturar_a || $orden->enviar_a || $orden->contacto_recepcion)
        <div class="seccion caja"><div class="caja-interior">
            <table>
                @if ($orden->facturar_a)
                    <tr><td class="etiqueta">Facturar a</td><td>{{ $orden->facturar_a }}</td></tr>
                @endif
                @if ($orden->enviar_a)
                    <tr><td class="etiqueta">{{ $orden->tipo === 'servicio' ? 'Lugar del servicio' : 'Enviar a' }}</td><td>{{ $orden->enviar_a }}</td></tr>
                @endif
                @if ($orden->contacto_recepcion)
                    <tr><td class="etiqueta">Recibe</td><td>{{ $orden->contacto_recepcion }}</td></tr>
                @endif
            </table>
        </div></div>
    @endif

    {{-- Ítems --}}
    <div class="seccion">
        <table class="items">
            <thead>
                <tr>
                    <th style="width: 28px;">Ítem</th>
                    @if ($conCodigo)
                        <th style="width: 82px;">Código</th>
                    @endif
                    <th>Descripción</th>
                    <th style="width: 40px;">Unid.</th>
                    <th style="width: 48px;">Cant.</th>
                    <th style="width: 72px;">P. unit. {{ $simbolo }}</th>
                    <th style="width: 78px;">Total {{ $simbolo }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($orden->detalles as $i => $detalle)
                    <tr>
                        <td class="centrado">{{ $i + 1 }}</td>
                        @if ($conCodigo)
                            <td class="codigo">{{ $detalle->codigo_proveedor ?: '—' }}</td>
                        @endif
                        <td>{{ $diseno['descripcion_mayusculas'] ? mb_strtoupper((string) $detalle->descripcion) : $detalle->descripcion }}</td>
                        <td class="centrado">{{ $detalle->unidad ?: '—' }}</td>
                        <td class="centrado">{{ $cantidad($detalle->cantidad) }}</td>
                        <td class="num">{{ $precio($detalle->precio_unitario) }}</td>
                        <td class="num">{{ number_format((float) $detalle->total, 2) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    {{-- Importe en letras y totales --}}
    <table style="margin-top: 10px;" class="evitar-corte">
        <tr>
            <td style="vertical-align: bottom; padding-right: 16px;">
                <div class="letras"><div class="caja-interior">
                    <span class="rotulo">Importe en letras · {{ $leyendaPrecios }}</span>
                    <span class="monto">SON: {{ $letras }}</span>
                </div></div>
            </td>
            <td style="width: 230px; vertical-align: bottom;">
                <table class="totales">
                    @if ($modo !== 'sin_igv')
                        <tr><td class="etiqueta">Sub total</td><td class="num">{{ $simbolo }} {{ number_format((float) $orden->subtotal, 2) }}</td></tr>
                        <tr><td class="etiqueta">IGV 18 %</td><td class="num">{{ $simbolo }} {{ number_format((float) $orden->igv, 2) }}</td></tr>
                    @endif
                    <tr class="fila-total"><td>TOTAL</td><td class="num">{{ $simbolo }} {{ number_format((float) $orden->total, 2) }}</td></tr>
                </table>
            </td>
        </tr>
    </table>

    @if ($orden->observaciones)
        <div class="seccion nota"><div class="caja-interior">
            <span class="rotulo">Observaciones</span>
            {!! nl2br(e($orden->observaciones)) !!}
        </div></div>
    @endif

    {{-- Firma: imagen (si la empresa la subió), línea, nombre y cargo --}}
    <table class="seccion evitar-corte" style="margin-top: 26px;">
        <tr>
            <td style="vertical-align: bottom; font-size: 9px; color: #78716c; line-height: 1.5; padding-right: 16px;">
                Emitida por {{ $orden->usuario?->nombre_completo ?? $empresa->razon_social }} el {{ $orden->fecha_emision->format('d/m/Y') }}.<br>
                Indique el número {{ $orden->codigo() }} en su factura y en su guía de remisión.
            </td>
            <td class="firma">
                @if ($firma)
                    <img src="{{ $firma }}">
                @else
                    <div class="espacio"></div>
                @endif
                <div class="linea">
                    <div class="nombre">{{ $empresa->orden_firma_nombre ?: 'Firma autorizada' }}</div>
                    @if ($empresa->orden_firma_cargo)
                        <div class="cargo">{{ $empresa->orden_firma_cargo }}</div>
                    @endif
                    <div class="cargo">{{ $empresa->razon_social }}</div>
                </div>
            </td>
        </tr>
    </table>

    <div class="leyenda">
        Esta {{ mb_strtolower($orden->titulo()) }} no es un comprobante de pago.
    </div>
</body>
</html>
