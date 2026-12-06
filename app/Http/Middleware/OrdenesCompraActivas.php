<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Las órdenes de compra y de servicio son opcionales: solo entra quien las activó en Configuración → Empresa. */
class OrdenesCompraActivas
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->empresa?->ordenes_compra_activo, 403, 'Activa "Órdenes de compra y de servicio" en Configuración → Empresa para usar esta sección.');

        return $next($request);
    }
}
