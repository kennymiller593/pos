{{-- Diseño de la empresa (Empresa → Comprobante PDF) para cotizaciones y órdenes de compra / servicio: las mismas
     reglas que comprobante-a4, sobre las clases de esos documentos (.caja, .nota, .letras, .items, .totales).
     Va dentro del <style>, después de las reglas de siempre: sin nada elegido no escribe ninguna regla.
     wkhtmltopdf no entiende variables CSS: el color va escrito en cada regla.
     Recibe: $color, $sobreColor, $conColor, $recuadros, $masBorde --}}
@if ($conColor)
        /* color elegido: cuadro del documento, línea del total y títulos de la tabla */
        .cuadro-doc { border-color: {{ $color }}; }
        .cuadro-doc .tipo { background: {{ $color }}; color: {{ $sobreColor }}; }
        .totales .fila-total td { border-top-color: {{ $color }}; }
        .items th { background: {{ $color }}; border-color: {{ $color }}; color: {{ $sobreColor }}; }
@endif
@if ($recuadros)
        /* plantilla "Recuadros": emisor y documento en recuadros redondeados, cajas, tabla y totales con borde */
        .encabezado { border-collapse: separate; border-spacing: 0; }
        .encabezado td.celda-emisor, .encabezado td.celda-doc { border: 1.5px solid {{ $color }}; border-radius: 10px; padding: 10px 12px; vertical-align: middle; }
        .encabezado td.separador { width: 12px; }
        .emisor td { vertical-align: middle; }
        .emisor td.emisor-logo { width: 1%; padding-right: 14px; }
        .cuadro-doc { width: auto; border: 0; border-radius: 0; padding: 4px 0; }
        .cuadro-doc .ruc { font-size: 14px; }
        .cuadro-doc .tipo { margin: 9px 0; padding: 0; background: transparent; color: #1c1917; font-size: 14px; }
        .cuadro-doc .numero { font-size: 15px; letter-spacing: 0.5px; color: {{ $conColor && $sobreColor === '#ffffff' ? $color : '#1c1917' }}; }
        /* wkhtmltopdf dibuja a medias el borde de un bloque redondeado con fondo: aquí el "borde" es el fondo
           del bloque de afuera y el contenido va en uno de adentro, un poco más chico */
        .caja, .letras, .nota { border: 0; padding: 1.5px; background: {{ $color }}; border-radius: 10px; }
        .caja-interior { border-radius: 8.5px; padding: 8px 10px; background: #fff; }
        .caja .caja-interior { background: #f4f4f5; }
        .letras .caja-interior { padding: 8px 12px; background: #fafaf9; }
        .nota .caja-interior { padding: 8px 12px; }
        .caja .etiqueta, .caja-titulo { color: #1c1917; font-weight: 700; }
        .items th, .items td { border: 1px solid {{ $color }}; }
        @if (! $conColor)
        .items th { background: #f4f4f5; color: #1c1917; }
        @endif
        .totales td { border: 1px solid {{ $color }}; padding: 4px 8px; }
        .totales .etiqueta { color: #1c1917; }
        .totales .fila-total td { border-top: 1px solid {{ $color }}; padding-top: 5px; background: {{ $conColor ? $color : '#f4f4f5' }}; color: {{ $conColor ? $sobreColor : '#1c1917' }}; }
@endif
@if ($masBorde > 0)
        /* bordes más gruesos (opción "Grosor de los bordes") */
        .items th, .items td { border-width: {{ 1 + $masBorde }}px; }
        @if ($recuadros)
        .encabezado td.celda-emisor, .encabezado td.celda-doc { border-width: {{ 1.5 + $masBorde }}px; }
        .caja, .letras, .nota { padding: {{ 1.5 + $masBorde }}px; }
        .totales td { border-width: {{ 1 + $masBorde }}px; }
        @else
        .cuadro-doc { border-width: {{ 2 + $masBorde }}px; }
        .caja, .letras, .nota { border-width: {{ 1 + $masBorde }}px; }
        .totales .fila-total td { border-top-width: {{ 2 + $masBorde }}px; }
        @endif
@endif
