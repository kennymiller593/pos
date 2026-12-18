<!DOCTYPE html>
<html lang="es" class="panel">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title inertia>{{ config('app.name') }}</title>
    {{-- Vista previa al compartir el enlace (WhatsApp, Facebook): la ven sobre todo el ingreso y el registro --}}
    <meta name="description" content="Sistema de punto de venta en la nube con boletas y facturas electrónicas SUNAT, inventario y caja." />
    <meta property="og:type" content="website" />
    <meta property="og:site_name" content="InkaPos" />
    <meta property="og:locale" content="es_PE" />
    <meta property="og:title" content="InkaPos | Sistema POS y facturación electrónica SUNAT" />
    <meta property="og:description" content="Vende, factura a SUNAT y controla tu stock y tu caja desde tu computadora o celular." />
    <meta property="og:url" content="{{ url()->current() }}" />
    <meta property="og:image" content="{{ url('/images/inkapos-portada.jpg') }}" />
    <meta property="og:image:width" content="1200" />
    <meta property="og:image:height" content="630" />
    <meta name="twitter:card" content="summary_large_image" />
    <meta name="twitter:image" content="{{ url('/images/inkapos-portada.jpg') }}" />
    {{-- Ícono de la marca InkaPos (las tiendas siguen con el suyo o con /favicon.ico) --}}
    <link rel="icon" type="image/svg+xml" href="/images/inkapos-icono.svg?v=1" />
    {{-- Íconos grandes para cuando se agrega la página a la pantalla de inicio del celular --}}
    <link rel="icon" type="image/png" sizes="192x192" href="/icons/inkapos-192.png?v=1" />
    <link rel="apple-touch-icon" href="/icons/inkapos-apple-180.png?v=1" />
    <link rel="manifest" href="/manifest.json?v=2" />
    {{-- Aplica .dark antes de pintar para evitar flash blanco; usa la misma clave que useDark --}}
    <script>
        (function () {
            var t = localStorage.getItem('vueuse-color-scheme') || 'auto';
            if (t === 'dark' || (t === 'auto' && window.matchMedia('(prefers-color-scheme: dark)').matches)) {
                document.documentElement.classList.add('dark');
            }
        })();
    </script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @inertiaHead
</head>
<body class="antialiased">
    @inertia
</body>
</html>