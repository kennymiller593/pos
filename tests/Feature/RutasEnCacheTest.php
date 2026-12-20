<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Routing\Route as Ruta;
use Illuminate\Routing\RouteCollectionInterface;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * En producción las rutas van en caché (route:cache) y el enrutador en caché no resuelve igual que el normal:
 * junta host y ruta en un solo texto. Una exclusión de dominio mal escrita funciona en local y falla solo en
 * producción (pasó: /asistente del panel dio 404 porque lo atendía una ruta de las tiendas).
 *
 * Aquí se cargan las rutas reales con la configuración de producción (panel en pos.inkanet.pro, tiendas en
 * *.inkanet.pro y en dominios propios), se compilan como en caché y se comprueba quién atiende cada dirección.
 */
class RutasEnCacheTest extends TestCase
{
    private const PANEL = 'pos.inkanet.pro';

    /** @return array{0: RouteCollectionInterface, 1: RouteCollectionInterface} normales y en caché */
    private function rutasComoEnProduccion(): array
    {
        config([
            'app.url' => 'https://'.self::PANEL,
            'tienda.dominio' => 'inkanet.pro',
            'tienda.host_app' => self::PANEL,
            'tienda.origen' => 'tiendas.inkanet.pro',
            'tienda.dominios' => 'cloudflare',
        ]);

        // un enrutador aparte: las rutas del test en curso no se tocan
        $original = $this->app['router'];
        $router = new Router($this->app['events'], $this->app);
        $this->app->instance('router', $router);
        Route::clearResolvedInstance('router');

        try {
            $router->middleware('web')->group(base_path('routes/web.php'));
            $router->middleware('api')->prefix('api')->group(base_path('routes/api.php'));
            $normales = $router->getRoutes();
            $normales->refreshNameLookups();

            return [$normales, $normales->toCompiledRouteCollection($router, $this->app)];
        } finally {
            $this->app->instance('router', $original);
            Route::clearResolvedInstance('router');
        }
    }

    private function quienAtiende($rutas, string $metodo, string $url): ?Ruta
    {
        try {
            return $rutas->match(Request::create($url, $metodo));
        } catch (\Throwable) {
            return null;
        }
    }

    public function test_en_el_dominio_del_panel_ninguna_direccion_la_atiende_una_ruta_de_tienda(): void
    {
        [$normales, $enCache] = $this->rutasComoEnProduccion();

        $revisadas = 0;
        foreach ($normales->getRoutes() as $ruta) {
            if ($ruta->getDomain() !== null) {
                continue;
            }

            // una dirección de ejemplo para cada ruta del sistema: los parámetros se llenan con un valor que cumpla su regla
            $uri = preg_replace_callback('/\{(\w+)\??\}/', fn ($m) => match (true) {
                isset($ruta->wheres[$m[1]]) && preg_match('/^\[0-9\]|\\\\d/', $ruta->wheres[$m[1]]) => '7',
                default => '01a0d680-c2b7-725b-97b3-dfd7aa67054f',
            }, $ruta->uri());

            foreach (array_diff($ruta->methods(), ['HEAD']) as $metodo) {
                $atiende = $this->quienAtiende($enCache, $metodo, 'https://'.self::PANEL.'/'.ltrim($uri, '/'));
                if ($atiende === null) {
                    continue; // el valor de ejemplo no cumplió la regla de la ruta: no es lo que se prueba aquí
                }

                $this->assertNull($atiende->getDomain(), "{$metodo} /{$uri} del panel lo atiende la ruta de tienda \"{$atiende->getName()}\" ({$atiende->getDomain()}/{$atiende->uri()})");
                $revisadas++;
            }
        }

        $this->assertGreaterThan(200, $revisadas);
    }

    public function test_las_direcciones_que_el_panel_comparte_con_las_tiendas_van_a_donde_corresponde(): void
    {
        [$normales, $enCache] = $this->rutasComoEnProduccion();

        $casos = [
            // [método, dirección, nombre de la ruta que debe atender]
            ['GET', 'https://pos.inkanet.pro/asistente', 'asistente.config'],
            ['PUT', 'https://pos.inkanet.pro/asistente', 'asistente.config.update'],
            ['GET', 'https://pos.inkanet.pro/asistente/consultas', 'asistente.consultas'],
            ['POST', 'https://pos.inkanet.pro/asistente/mensajes', 'asistente.enviar'],
            ['GET', 'https://pos.inkanet.pro/empresa/api', 'empresa.api.edit'],
            // consulta pública de comprobantes
            ['GET', 'https://pos.inkanet.pro/consulta', 'consulta.ver'],
            ['POST', 'https://pos.inkanet.pro/consulta', 'consulta.buscar'],
            ['GET', 'https://pos.inkanet.pro/consulta/01a28b59-11d1-732c-8fd2-7261bf7c3182/xml', 'consulta.archivo'],
            // la tienda en su dirección gratuita y en su dominio propio
            ['GET', 'https://agro-market.inkanet.pro/', 'tienda.inicio'],
            ['GET', 'https://agro-market.inkanet.pro/catalogo/urea-46', 'tienda.producto'],
            ['POST', 'https://agro-market.inkanet.pro/asistente', 'tienda.asistente'],
            ['GET', 'https://www.agrovetfalcon.com/', 'tienda-dominio.inicio'],
            ['GET', 'https://www.agrovetfalcon.com/catalogo/urea-46', 'tienda-dominio.producto'],
            ['POST', 'https://www.agrovetfalcon.com/asistente', 'tienda-dominio.asistente'],
            ['GET', 'https://www.agrovetfalcon.com/diagnostico', 'tienda-dominio.diagnostico'],
            // un dominio que solo "contiene" el nuestro es un dominio propio cualquiera
            ['GET', 'https://inkanet.pro.otrositio.com/catalogo', 'tienda-dominio.catalogo'],
        ];

        foreach ($casos as [$metodo, $url, $esperada]) {
            foreach (['sin caché' => $normales, 'en caché' => $enCache] as $modo => $rutas) {
                $atiende = $this->quienAtiende($rutas, $metodo, $url);
                $this->assertNotNull($atiende, "{$metodo} {$url} no tiene ruta ({$modo})");
                $this->assertSame($esperada, $atiende->getName(), "{$metodo} {$url} ({$modo})");
            }
        }

        // las páginas viejas de la web anterior (/asistente, /combos...) solo existen en las tiendas
        foreach (['asistente', 'combos', 'blog', 'calculadora'] as $vieja) {
            $this->assertSame('{dominio}', $this->quienAtiende($enCache, 'GET', "https://www.agrovetfalcon.com/{$vieja}")?->getDomain(), $vieja);
            $this->assertNull($this->quienAtiende($enCache, 'GET', "https://pos.inkanet.pro/{$vieja}")?->getDomain(), $vieja);
        }
    }
}
