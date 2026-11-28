<?php

namespace App\Services\IA;

use App\Exceptions\ErrorDeNegocio;
use Closure;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Descarga una página pública que alguien pegó (la ficha de un producto) y devuelve su texto, sin menús,
 * pies ni scripts, o el PDF tal cual.
 *
 * El servidor va a buscar una dirección que escribió un usuario: sin cuidado, eso sirve para alcanzar
 * servicios internos (la base, el panel de otro sitio del VPS, los metadatos del proveedor) o para tumbar
 * el proceso con una respuesta enorme. Por eso:
 *  - solo http/https en sus puertos normales, sin credenciales, y con un nombre de dominio normal (no
 *    "2130706433" ni "127.1", que cURL convierte a 127.0.0.1) o una IP escrita en su forma canónica;
 *  - se resuelve el nombre y se rechaza si ALGUNA de sus IP no es de internet público;
 *  - la conexión se hace a esa misma IP (no se vuelve a resolver) y se comprueba a cuál se conectó;
 *  - cada redirección pasa por lo mismo, con un tiempo total para todos los saltos;
 *  - la descarga se corta por tamaño, y lo comprimido se descomprime aquí con tope (una respuesta gzip de
 *    300 KB puede inflar a cientos de MB).
 */
class LectorDePagina
{
    /** Segundos por petición y para toda la lectura (con sus redirecciones). */
    public const SEGUNDOS = 12;

    public const SEGUNDOS_TOTAL = 25;

    public const MAX_HTML = 3_000_000;

    public const MAX_PDF = 5_000_000;

    /** Caracteres de texto que se le pasan al modelo: unos 6 000 tokens, suficiente para una ficha. */
    public const MAX_TEXTO = 24_000;

    /** Etiquetas que se aceptan en una página: más que esto es una página hecha para agotar la memoria. */
    private const MAX_ETIQUETAS = 150_000;

    private const REDIRECCIONES = 3;

    /** En tests: sustituye la resolución de nombres (host → lista de IP). */
    public static ?Closure $resolver = null;

    /**
     * @return array{tipo: 'texto'|'pdf', titulo: string, texto: string, pdf: ?string, url: string}
     *
     * @throws ErrorDeNegocio
     */
    public function leer(string $url): array
    {
        $url = trim($url);
        $limite = microtime(true) + self::SEGUNDOS_TOTAL;

        for ($salto = 0; $salto <= self::REDIRECCIONES; $salto++) {
            [$host, $puerto, $ip] = $this->validar($url);

            $quedan = $limite - microtime(true);
            if ($quedan < 2) {
                throw new ErrorDeNegocio('Esa página tardó demasiado en responder. Prueba con otro enlace.');
            }

            try {
                $respuesta = Http::timeout((int) max(2, min(self::SEGUNDOS, $quedan)))
                    ->connectTimeout(6)
                    ->withHeaders([
                        'User-Agent' => 'Mozilla/5.0 (compatible; InkaPosBot/1.0; lector de fichas de producto)',
                        'Accept' => 'text/html,application/xhtml+xml,application/pdf;q=0.9,*/*;q=0.5',
                        'Accept-Language' => 'es-PE,es;q=0.9',
                        // se pide comprimido, pero se descomprime aquí con tope (decode_content apagado)
                        'Accept-Encoding' => 'gzip, deflate',
                    ])
                    ->withOptions([
                        'allow_redirects' => false,
                        'decode_content' => false,
                        // la conexión va a la IP ya comprobada: un DNS que cambie de respuesta no cuela una IP interna
                        'curl' => [CURLOPT_RESOLVE => ["{$host}:{$puerto}:{$ip}"], CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS],
                        // corta la descarga apenas pasa del máximo (un archivo enorme no llena la memoria ni el disco)
                        'progress' => function ($total, $bajado) {
                            if ($bajado > self::MAX_PDF) {
                                throw new ErrorDeNegocio('Esa página pesa demasiado para leerla. Prueba con otro enlace.');
                            }
                        },
                    ])
                    ->get($url);
            } catch (ErrorDeNegocio $e) {
                throw $e;
            } catch (Throwable $e) {
                if ($e->getPrevious() instanceof ErrorDeNegocio) {
                    throw $e->getPrevious();
                }

                throw new ErrorDeNegocio('No se pudo abrir ese enlace (la página no respondió). Revisa la dirección o prueba con otra.');
            }

            // segunda barrera: si cURL terminó conectando a otra IP que la comprobada, no se usa la respuesta
            $conectada = (string) ($respuesta->handlerStats()['primary_ip'] ?? '');
            if ($conectada !== '' && @inet_pton($conectada) !== @inet_pton($ip)) {
                throw new ErrorDeNegocio('Ese enlace no es de una página pública.');
            }

            if ($respuesta->redirect()) {
                $destino = (string) $respuesta->header('Location');
                if ($destino === '') {
                    break;
                }
                $url = $this->absoluta($destino, $url);

                continue;
            }

            if (! $respuesta->successful()) {
                throw new ErrorDeNegocio("Ese enlace respondió con error {$respuesta->status()}. Ábrelo en tu navegador y copia la dirección de la ficha.");
            }

            $cuerpo = $this->descomprimir((string) $respuesta->body(), mb_strtolower(trim((string) $respuesta->header('Content-Encoding'))));

            return $this->contenido($cuerpo, mb_strtolower((string) $respuesta->header('Content-Type')), $url);
        }

        throw new ErrorDeNegocio('Ese enlace redirige demasiadas veces. Abre la ficha en tu navegador y copia su dirección final.');
    }

    /**
     * @return array{0: string, 1: int, 2: string} host, puerto e IP pública a la que conectar
     *
     * @throws ErrorDeNegocio
     */
    private function validar(string $url): array
    {
        $partes = parse_url($url);
        $esquema = mb_strtolower((string) ($partes['scheme'] ?? ''));
        $host = rtrim(mb_strtolower(trim((string) ($partes['host'] ?? ''), '[]')), '.');

        if (! in_array($esquema, ['http', 'https'], true) || $host === '' || isset($partes['user']) || isset($partes['pass']) || preg_match('/[\s\\\\@]/', $url)) {
            throw new ErrorDeNegocio('El enlace debe ser la dirección de una página web (empieza con https://).');
        }

        $puerto = (int) ($partes['port'] ?? ($esquema === 'https' ? 443 : 80));
        if (! in_array($puerto, [80, 443], true)) {
            throw new ErrorDeNegocio('Ese enlace usa un puerto que no se permite. Usa la dirección normal de la página.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            // una IPv4 solo en su forma normal: "127.000.0.1" u otras variantes no se aceptan
            if (! str_contains($host, ':') && long2ip((int) ip2long($host)) !== $host) {
                throw new ErrorDeNegocio('Ese enlace no es de una página pública.');
            }
            $ips = [$host];
        } else {
            // un dominio de verdad: con punto y con un final que empieza por letra. "2130706433", "127.1" o
            // "0x7f.0.0.1" no son nombres: cURL los convierte a 127.0.0.1 sin pasar por la resolución fijada
            if (! preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/', $host)) {
                throw new ErrorDeNegocio('No se encontró ese sitio. Revisa que el enlace esté bien escrito.');
            }
            $ips = $this->resolver($host);
        }

        if ($ips === []) {
            throw new ErrorDeNegocio('No se encontró ese sitio. Revisa que el enlace esté bien escrito.');
        }

        foreach ($ips as $ip) {
            if (! self::esPublica($ip)) {
                throw new ErrorDeNegocio('Ese enlace no es de una página pública.');
            }
        }

        // IPv4 primero: es lo que el servidor seguro puede alcanzar
        usort($ips, fn ($a, $b) => (int) str_contains($a, ':') <=> (int) str_contains($b, ':'));

        return [$host, $puerto, $ips[0]];
    }

    /** Solo direcciones de internet público: ni privadas, ni reservadas, ni de enlace local, CGNAT, multidifusión o túneles. */
    public static function esPublica(string $ip): bool
    {
        // GLOBAL_RANGE deja fuera, además de lo privado y reservado, 100.64/10 (CGNAT), 192.0.0/24, 198.18/15 y 2002::/16
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }

        $binario = @inet_pton($ip);
        if ($binario === false) {
            return false;
        }

        if (strlen($binario) === 4) {
            // 224.0.0.0/4 (multidifusión) y 240.0.0.0/4 (reservado)
            return ord($binario[0]) < 224;
        }

        $primero = ord($binario[0]);
        $segundo = ord($binario[1]);

        return ! (
            $primero === 0xFF                                                // ff00::/8 multidifusión
            || ($primero === 0xFE && $segundo >= 0x80)                       // fe80::/10 enlace local y fec0::/10 de sitio
            || ($primero & 0xFE) === 0xFC                                    // fc00::/7 local única
            || str_starts_with($binario, "\x00\x64\xff\x9b")                 // 64:ff9b::/96 NAT64 (lleva una IPv4 dentro)
            || str_starts_with($binario, str_repeat("\x00", 10)."\xff\xff")  // ::ffff:a.b.c.d IPv4 mapeada
            || str_starts_with($binario, str_repeat("\x00", 12))             // ::a.b.c.d y ::, ::1
        );
    }

    /** @return list<string> */
    private function resolver(string $host): array
    {
        if (self::$resolver) {
            return array_values((array) (self::$resolver)($host));
        }

        // el punto final evita que se pruebe con los dominios "search" del servidor (host.midominio.pe)
        $ips = [];
        foreach (@dns_get_record($host.'.', DNS_A | DNS_AAAA) ?: [] as $registro) {
            $ips[] = $registro['ip'] ?? $registro['ipv6'] ?? null;
        }

        return array_values(array_unique(array_filter($ips)));
    }

    /** Una redirección puede venir relativa ("/ficha/123"): se completa con el sitio de origen. */
    private function absoluta(string $destino, string $origen): string
    {
        if (preg_match('#^https?://#i', $destino)) {
            return $destino;
        }

        $p = parse_url($origen);
        $base = ($p['scheme'] ?? 'https').'://'.($p['host'] ?? '').(isset($p['port']) ? ':'.$p['port'] : '');

        if (str_starts_with($destino, '//')) {
            return ($p['scheme'] ?? 'https').':'.$destino;
        }

        return str_starts_with($destino, '/') ? $base.$destino : $base.rtrim(dirname($p['path'] ?? '/'), '/\\').'/'.$destino;
    }

    /**
     * Descomprime gzip/deflate por partes y se detiene al pasar del máximo: nunca se infla todo en memoria.
     *
     * @throws ErrorDeNegocio
     */
    private function descomprimir(string $cuerpo, string $codificacion): string
    {
        if ($codificacion === '' || $codificacion === 'identity') {
            return $cuerpo;
        }

        $modo = match ($codificacion) {
            'gzip', 'x-gzip' => ZLIB_ENCODING_GZIP,
            'deflate' => ZLIB_ENCODING_DEFLATE,
            default => null,
        };
        $contexto = $modo !== null ? @inflate_init($modo) : false;
        if ($contexto === false) {
            throw new ErrorDeNegocio('No se pudo leer esa página (viene en un formato comprimido que no se admite). Prueba con otro enlace.');
        }

        $salida = '';
        foreach (str_split($cuerpo, 65536) as $trozo) {
            $parte = @inflate_add($contexto, $trozo);
            if ($parte === false) {
                throw new ErrorDeNegocio('No se pudo leer esa página (llegó dañada). Prueba con otro enlace.');
            }
            $salida .= $parte;
            if (strlen($salida) > self::MAX_PDF) {
                throw new ErrorDeNegocio('Esa página pesa demasiado para leerla. Prueba con otro enlace.');
            }
        }

        return $salida;
    }

    /**
     * @return array{tipo: 'texto'|'pdf', titulo: string, texto: string, pdf: ?string, url: string}
     *
     * @throws ErrorDeNegocio
     */
    private function contenido(string $cuerpo, string $tipo, string $url): array
    {
        if (str_starts_with($cuerpo, '%PDF-') || str_contains($tipo, 'application/pdf')) {
            if (strlen($cuerpo) > self::MAX_PDF) {
                throw new ErrorDeNegocio('Ese PDF pesa más de 5 MB. Prueba con la página web del producto.');
            }

            return ['tipo' => 'pdf', 'titulo' => '', 'texto' => '', 'pdf' => $cuerpo, 'url' => $url];
        }

        if ($tipo !== '' && ! str_contains($tipo, 'html') && ! str_contains($tipo, 'text/plain') && ! str_contains($tipo, 'xml')) {
            throw new ErrorDeNegocio('Ese enlace no es una página ni un PDF (parece una imagen u otro archivo). Pega la dirección de la ficha del producto.');
        }

        // la codificación se detecta ANTES de recortar: cortar por bytes puede partir una letra con tilde
        $cuerpo = mb_convert_encoding($cuerpo, 'UTF-8', mb_detect_encoding($cuerpo, ['UTF-8', 'Windows-1252'], true) ?: 'UTF-8');
        if (strlen($cuerpo) > self::MAX_HTML) {
            $cuerpo = mb_strcut($cuerpo, 0, self::MAX_HTML, 'UTF-8');
        }

        if (substr_count($cuerpo, '<') > self::MAX_ETIQUETAS) {
            throw new ErrorDeNegocio('Esa página es demasiado grande para leerla. Prueba con la ficha del producto y no con un listado.');
        }

        [$titulo, $texto] = str_contains($tipo, 'text/plain') ? ['', $this->limpiar($cuerpo)] : $this->textoDeHtml($cuerpo);

        // una página que arma su contenido con JavaScript llega casi vacía
        if (mb_strlen($texto) < 200) {
            throw new ErrorDeNegocio('No se pudo leer el contenido de esa página (carga su información después de abrirse). Prueba con otra página del producto o con su ficha en PDF.');
        }

        return ['tipo' => 'texto', 'titulo' => $titulo, 'texto' => mb_substr($texto, 0, self::MAX_TEXTO), 'pdf' => null, 'url' => $url];
    }

    /** @return array{0: string, 1: string} título y texto visible, sin menús, pies, formularios ni scripts (el HTML ya viene en UTF-8) */
    private function textoDeHtml(string $html): array
    {
        $dom = new DOMDocument;
        $previo = libxml_use_internal_errors(true);
        // el prefijo fija la codificación: sin él, DOMDocument lee las tildes como Latin-1
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOWARNING | LIBXML_NOERROR | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previo);

        $xpath = new DOMXPath($dom);
        $titulo = $this->limpiar((string) $xpath->evaluate('string(//title)'));

        foreach (iterator_to_array($xpath->query('//script|//style|//noscript|//svg|//nav|//header|//footer|//aside|//form|//iframe|//template|//button|//select')) as $nodo) {
            $nodo->parentNode?->removeChild($nodo);
        }

        // si la página marca su contenido principal, se usa solo eso (menos ruido para el modelo)
        $principal = null;
        foreach (['//main', '//article', '//*[@role="main"]', '//*[@itemtype="http://schema.org/Product" or @itemtype="https://schema.org/Product"]'] as $ruta) {
            $nodo = $xpath->query($ruta)->item(0);
            if ($nodo && mb_strlen(trim($nodo->textContent)) >= 400) {
                $principal = $nodo;
                break;
            }
        }
        $principal ??= $xpath->query('//body')->item(0) ?? $dom->documentElement;

        // saltos de línea donde termina un bloque, para que no se peguen los párrafos ni las filas de las tablas
        foreach (iterator_to_array($xpath->query('.//p|.//div|.//li|.//tr|.//br|.//h1|.//h2|.//h3|.//h4|.//td|.//th|.//section', $principal)) as $bloque) {
            $bloque->parentNode?->insertBefore($dom->createTextNode(in_array($bloque->nodeName, ['td', 'th'], true) ? ' | ' : "\n"), $bloque->nextSibling);
        }

        $descripcion = $this->limpiar((string) $xpath->evaluate('string(//meta[@name="description"]/@content)'));
        $texto = $this->limpiar($principal?->textContent ?? '');

        return [$titulo, trim(($descripcion !== '' && ! str_contains($texto, $descripcion) ? $descripcion."\n\n" : '').$texto)];
    }

    private function limpiar(string $texto): string
    {
        $texto = html_entity_decode($texto, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $texto = preg_replace('/[^\S\n]+/u', ' ', $texto) ?? $texto;
        $texto = preg_replace('/ ?\n ?/u', "\n", $texto) ?? $texto;
        $texto = preg_replace('/(\| ?){2,}/u', '| ', $texto) ?? $texto;

        return trim(preg_replace('/\n{3,}/u', "\n\n", $texto) ?? $texto);
    }
}
