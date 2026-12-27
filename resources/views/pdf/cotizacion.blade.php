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
        body { font-family: 'Helvetica', 'Arial', sans-serif; font-size: 11px; color: #1c1917; }
        table { border-collapse: collapse; width: 100%; }

        .encabezado { width: 100%; }
        .encabezado td { vertical-align: top; }
        .empresa-nombre { font-size: 16px; font-weight: 700; }
        .empresa-lema { margin-top: 2px; font-size: 10px; font-weight: 700; color: #44403c; line-height: 1.35; }
        .empresa-datos { margin-top: 3px; color: #44403c; line-height: 1.5; }

        .cuadro-doc {
            width: 220px; border: 2px solid #1c1917; border-radius: 6px;
            text-align: center; padding: 10px 8px;
        }
        .cuadro-doc .ruc { font-size: 12px; font-weight: 700; }
        .cuadro-doc .tipo { font-size: 12px; font-weight: 700; margin: 6px 0; padding: 5px 0; background: #1c1917; color: #fff; border-radius: 4px; }
        .cuadro-doc .numero { font-size: 13px; font-weight: 700; letter-spacing: 1px; }

        .seccion { margin-top: 14px; }
        .caja { border: 1px solid #d6d3d1; border-radius: 6px; padding: 8px 10px; }
        .caja td { padding: 2px 4px; vertical-align: top; }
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

        .nota { border: 1px solid #d6d3d1; border-radius: 6px; padding: 8px 12px; line-height: 1.6; }
        .pie-empresa { margin-top: 16px; line-height: 1.5; }
        .pie-destacado { text-align: center; font-weight: bold; font-size: 13px; }
        .pie-linea { font-size: 11px; }
        .pie-espacio { height: 8px; }
        .nota .rotulo { display: block; font-size: 9px; color: #78716c; letter-spacing: 0.5px; text-transform: uppercase; margin-bottom: 2px; }
        .leyenda { margin-top: 14px; font-size: 9px; color: #78716c; line-height: 1.5; text-align: center; }

        .anulado {
            margin-top: 14px; border: 3px solid #dc2626; color: #dc2626; text-align: center;
            font-size: 20px; font-weight: 700; letter-spacing: 8px; padding: 8px; border-radius: 6px;
        }
        @include('pdf.partials.diseno-documento')
    </style>
</head>
<body>
    {{-- moneda de la cotización: S/ (por defecto) o US$; en soles todo sale igual que siempre --}}
    @php
        $simbolo = $simbolo ?? \App\Support\Moneda::simbolo($cotizacion->moneda);
        $enDolares = \App\Support\Moneda::esDolares($cotizacion->moneda);
        // 1 = se cotizó sin tipo de cambio referencial: no se muestra
        $tcReferencial = (float) ($tipoCambio ?? $cotizacion->tipo_cambio);
    @endphp
    {{-- Encabezado: datos del emisor + cuadro del documento --}}
    <table class="encabezado">
        <tr>
            <td class="celda-emisor">
                {{-- el logo va arriba del nombre; en "Recuadros", a su izquierda --}}
                @if ($logo && ! $recuadros)
                    <img src="{{ $logo }}" style="max-height: 60px; max-width: 180px; margin-bottom: 6px;">
                @endif
                <table class="emisor">
                    <tr>
                        @if ($logo && $recuadros)
                            <td class="emisor-logo"><img src="{{ $logo }}" style="max-height: 92px; max-width: 170px;"></td>
                        @endif
                        <td>
                            <div class="empresa-nombre">{{ $empresa->nombre_comercial ?? $empresa->razon_social }}</div>
                            @if ($diseno['lema'])
                                <div class="empresa-lema">{{ $diseno['lema'] }}</div>
                            @endif
                            <div class="empresa-datos">
                                {{ $empresa->razon_social }}<br>
                                @if ($cotizacion->sucursal?->direccion)
                                    {{ $cotizacion->sucursal->direccion }}<br>
                                @endif
                                @if ($contacto !== '')
                                    {{ $contacto }}<br>
                                @endif
                            </div>
                        </td>
                    </tr>
                </table>
            </td>
            @if ($recuadros)
                <td class="separador"></td>
            @endif
            <td class="celda-doc" style="width: 230px; text-align: {{ $recuadros ? 'center' : 'right' }};">
                <div class="cuadro-doc">
                    <div class="ruc">RUC {{ $empresa->ruc }}</div>
                    <div class="tipo">COTIZACIÓN</div>
                    <div class="numero">{{ $cotizacion->codigo() }}</div>
                </div>
            </td>
        </tr>
    </table>

    @if ($cotizacion->estado === 'anulada')
        <div class="anulado">ANULADA</div>
    @endif

    {{-- Cliente y condiciones --}}
    <div class="seccion caja"><div class="caja-interior">
        <table>
            <tr>
                <td class="etiqueta" style="width: 90px;">Señor(es)</td>
                <td>{{ $cotizacion->cliente_nombre ?? 'Público general' }}</td>
                <td class="etiqueta" style="width: 125px;">Fecha de emisión</td>
                <td style="width: 120px;">{{ $cotizacion->fecha_emision->format('d/m/Y') }}</td>
            </tr>
            <tr>
                <td class="etiqueta">{{ trim((string) $cotizacion->cliente_tipo_doc) === '6' ? 'RUC' : 'Documento' }}</td>
                <td>{{ $cotizacion->cliente_numero_doc ?? '—' }}</td>
                <td class="etiqueta">Válida hasta</td>
                <td><strong>{{ $cotizacion->valida_hasta->format('d/m/Y') }}</strong></td>
            </tr>
            <tr>
                <td class="etiqueta">Dirección</td>
                <td>{{ $cotizacion->cliente_direccion ?? '—' }}</td>
                <td class="etiqueta">Condición de pago</td>
                <td>{{ $cotizacion->es_credito ? 'Crédito' : 'Contado' }}</td>
            </tr>
            <tr>
                <td class="etiqueta">Entrega en</td>
                <td>{{ $cotizacion->direccion_envio ?? '—' }}</td>
                <td class="etiqueta">Tiempo de entrega</td>
                <td>{{ $cotizacion->tiempo_entrega ?? '—' }}</td>
            </tr>
            <tr>
                <td class="etiqueta">Vendedor</td>
                <td>{{ $cotizacion->usuario?->nombre_completo ?? '—' }}</td>
                @if ($enDolares)
                    <td class="etiqueta">Tipo de moneda</td>
                    <td style="white-space: nowrap;">DÓLARES AMERICANOS</td>
                @else
                    <td class="etiqueta">Moneda</td>
                    <td>Soles (PEN)</td>
                @endif
            </tr>
            @if ($enDolares && $tcReferencial > 1)
                <tr>
                    <td class="etiqueta"></td>
                    <td></td>
                    <td class="etiqueta">Tipo de cambio</td>
                    <td>S/ {{ number_format($tcReferencial, 3) }} (referencial)</td>
                </tr>
            @endif
            {{-- n.º de orden de compra del cliente (solo si la cotización lo trae) --}}
            @if (filled($cotizacion->orden_compra_cliente))
                <tr>
                    <td class="etiqueta"></td>
                    <td></td>
                    <td class="etiqueta">Orden de compra</td>
                    <td style="word-break: break-all;"><strong>{{ $cotizacion->orden_compra_cliente }}</strong></td>
                </tr>
            @endif
        </table>
    </div></div>

    {{-- Items --}}
    <div class="seccion">
        <table class="items">
            {{-- el descuento solo aparece si alguna línea lo tiene: sin él, cantidad × precio no cuadraría con el total --}}
            @php($conDescuento = $cotizacion->detalles->contains(fn ($d) => (float) $d->descuento > 0))
            <thead>
                <tr>
                    <th style="width: 34px;">Ítem</th>
                    @if ($diseno['mostrar_codigo'])
                        <th style="width: 70px;">Código</th>
                    @endif
                    <th>Descripción</th>
                    <th style="width: 50px;">Cant.</th>
                    <th style="width: 50px;">U/Med</th>
                    <th style="width: 72px;">Prec/Uni</th>
                    @if ($conDescuento)
                        <th style="width: 60px;">Dscto.</th>
                    @endif
                    <th style="width: 80px;">Total {{ $simbolo }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($cotizacion->detalles as $i => $detalle)
                    <tr>
                        <td class="centrado">{{ $i + 1 }}</td>
                        @if ($diseno['mostrar_codigo'])
                            <td class="centrado" style="word-break: break-all;">{{ $detalle->producto?->codigo_interno }}</td>
                        @endif
                        <td>{{ $diseno['descripcion_mayusculas'] ? mb_strtoupper((string) $detalle->descripcion) : $detalle->descripcion }}</td>
                        <td class="centrado">{{ rtrim(rtrim(number_format($detalle->cantidad, 3), '0'), '.') }}</td>
                        <td class="centrado">{{ trim((string) $detalle->unidad_codigo) ?: 'NIU' }}</td>
                        <td class="num">{{ number_format($detalle->precio_unitario, 2) }}</td>
                        @if ($conDescuento)
                            <td class="num">{{ (float) $detalle->descuento > 0 ? number_format($detalle->descuento, 2) : '—' }}</td>
                        @endif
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
                <div class="letras"><div class="caja-interior">
                    <span class="rotulo">Importe en letras</span>
                    <span class="monto">SON: {{ $letras }}</span>
                </div></div>
            </td>
            <td style="width: 240px; vertical-align: bottom;">
                <table class="totales">
                    @if ((float) $cotizacion->total_gravado > 0)
                        <tr><td class="etiqueta">Op. gravada</td><td class="num">{{ $simbolo }} {{ number_format($cotizacion->total_gravado, 2) }}</td></tr>
                    @endif
                    @if ((float) $cotizacion->total_exonerado > 0)
                        <tr><td class="etiqueta">Op. exonerada</td><td class="num">{{ $simbolo }} {{ number_format($cotizacion->total_exonerado, 2) }}</td></tr>
                    @endif
                    @if ((float) $cotizacion->total_inafecto > 0)
                        <tr><td class="etiqueta">Op. inafecta</td><td class="num">{{ $simbolo }} {{ number_format($cotizacion->total_inafecto, 2) }}</td></tr>
                    @endif
                    @if ((float) $cotizacion->total_descuentos > 0)
                        <tr><td class="etiqueta">Descuentos</td><td class="num">-{{ $simbolo }} {{ number_format($cotizacion->total_descuentos, 2) }}</td></tr>
                    @endif
                    @if ((float) $cotizacion->total_gravado > 0)
                        <tr><td class="etiqueta">IGV (18%)</td><td class="num">{{ $simbolo }} {{ number_format($cotizacion->total_igv, 2) }}</td></tr>
                    @endif
                    <tr class="fila-total"><td>TOTAL</td><td class="num">{{ $simbolo }} {{ number_format($cotizacion->total, 2) }}</td></tr>
                </table>
            </td>
        </tr>
    </table>

    @if ($cotizacion->observaciones)
        <div class="seccion nota"><div class="caja-interior">
            <span class="rotulo">Observaciones</span>
            {!! nl2br(e($cotizacion->observaciones)) !!}
        </div></div>
    @endif

    @if ($empresa->cuentas_bancarias)
        <div class="seccion nota"><div class="caja-interior">
            <span class="rotulo">Cuentas para el pago</span>
            {!! nl2br(e($empresa->cuentas_bancarias)) !!}
        </div></div>
    @endif

    @if ($empresa->pie_cotizacion)
        {{-- texto propio de la empresa: las líneas en MAYÚSCULAS van centradas y en negrita --}}
        <div class="pie-empresa">
            @foreach (preg_split('/\R/', trim($empresa->pie_cotizacion)) as $linea)
                @php($linea = trim($linea))
                @if ($linea === '')
                    <div class="pie-espacio"></div>
                @elseif (preg_match('/\p{L}/u', $linea) && mb_strtoupper($linea) === $linea)
                    <div class="pie-destacado">{{ $linea }}</div>
                @else
                    <div class="pie-linea">{{ $linea }}</div>
                @endif
            @endforeach
        </div>
    @endif

    <div class="leyenda">
        Esta cotización no es un comprobante de pago. Los precios se mantienen hasta el {{ $cotizacion->valida_hasta->format('d/m/Y') }} y están sujetos a disponibilidad de stock.
    </div>
</body>
</html>
