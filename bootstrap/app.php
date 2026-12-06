<?php

use App\Http\Middleware\CabecerasSeguridad;
use App\Http\Middleware\ConservarFlash;
use App\Http\Middleware\CorreoVerificado;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\ImpersonacionVigente;
use App\Http\Middleware\MezclasActivas;
use App\Http\Middleware\OrdenesCompraActivas;
use App\Http\Middleware\SeriesActivas;
use App\Http\Middleware\SesionCoherente;
use App\Http\Middleware\SoloDominioPrincipal;
use App\Http\Middleware\SoloPlataforma;
use App\Http\Middleware\SuscripcionVigente;
use App\Http\Middleware\UsuarioActivo;
use App\Http\Middleware\VariantesActivas;
use App\Support\Tienda;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        // API para otras plataformas (VentaBot): prefijo /api, sin sesión, autenticada por token de empresa
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )

    ->withMiddleware(function (Middleware $middleware): void {
        // Solo el dominio de la app genera URLs absolutas (enlaces de correo, redirecciones): sin esto un
        // Host falso en la peticion envenena el enlace de recuperacion de contrasena. La lista se lee al
        // atender cada peticion (config() aun no existe aqui). No aplica en local ni en tests.
        // Las tiendas en linea viven en {slug}.dominio: esos nombres tambien son de confianza.
        $middleware->trustHosts(at: fn () => [...config('app.trusted_hosts'), ...Tienda::hostsDeConfianza()]);

        // los proxies de confianza se configuran en AppServiceProvider por la misma razon
        // el sistema no se atiende en la direccion de una tienda (alli solo esta el catalogo publico)
        $middleware->web(prepend: [SoloDominioPrincipal::class]);

        $middleware->web(append: [
            CabecerasSeguridad::class,
            UsuarioActivo::class,
            ImpersonacionVigente::class,
            SoloPlataforma::class,
            SuscripcionVigente::class,
            CorreoVerificado::class,
            SesionCoherente::class,
            HandleInertiaRequests::class,
        ]);

        $middleware->alias([
            'flash.conservar' => ConservarFlash::class,
            'mezclas.activas' => MezclasActivas::class,
            'ordenes_compra.activas' => OrdenesCompraActivas::class,
            'variantes.activas' => VariantesActivas::class,
            'series.activas' => SeriesActivas::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Con Inertia, un 419 (sesion vencida, p. ej. la caja abierta toda la manana) o un error
        // del servidor no deben mostrar el HTML crudo de Laravel dentro de un modal.
        $exceptions->respond(function (Response $response, Throwable $e, Request $request) {
            $estado = $response->getStatusCode();

            // la API responde siempre {"ok": false, "mensaje": ...}: ni la pagina de Inertia ni la de la tienda.
            // Lo que ya salio con esa forma (401, 422, 429 del propio codigo) pasa tal cual.
            if ($request->is('api/*')) {
                if ($estado < 400 || str_contains((string) $response->getContent(), '"ok":false')) {
                    return $response;
                }

                $mensaje = match (true) {
                    $estado === 404 => 'Esa dirección no existe en la API.',
                    $estado === 405 => 'Método no permitido: la API es de solo lectura (GET).',
                    $estado === 429 => 'Demasiadas consultas. Espera un momento y vuelve a intentarlo.',
                    $estado >= 500 => 'Error interno. Vuelve a intentarlo en unos minutos.',
                    default => 'No se pudo atender la consulta.',
                };

                return response()->json(['ok' => false, 'mensaje' => $mensaje], $estado);
            }

            // en la direccion de una tienda los errores salen con su propia pagina, sin nada del sistema
            if (Tienda::esHostDeTienda($request->getHost()) && ($estado === 404 || (! app()->environment(['local', 'testing']) && in_array($estado, [403, 429, 500, 503], true)))) {
                return response()->view('tienda.error', ['estado' => $estado], $estado);
            }

            if ($estado === 419) {
                return back()->with('error', 'Tu sesión expiró. Vuelve a intentarlo.');
            }

            if (! app()->environment(['local', 'testing']) && in_array($estado, [403, 404, 500, 503], true)) {
                return Inertia::render('Error', ['estado' => $estado])
                    ->toResponse($request)
                    ->setStatusCode($estado);
            }

            return $response;
        });
    })->create();
