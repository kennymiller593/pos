<?php

namespace App\Http\Middleware;

use App\Models\TokenApi;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API para otras plataformas: el token "Authorization: Bearer ..." identifica a la empresa. La empresa
 * queda en $request->attributes('empresa_api') y es lo ÚNICO con que los controladores filtran: ningún
 * parámetro de la petición puede cambiar de empresa.
 */
class AutenticarTokenApi
{
    public function handle(Request $request, Closure $next, string $integracion = TokenApi::VENTABOT): Response
    {
        $claro = (string) $request->bearerToken();

        $token = $claro !== '' && str_starts_with($claro, TokenApi::PREFIJO)
            ? TokenApi::with('empresa')->where('token_hash', TokenApi::hash($claro))->where('integracion', $integracion)->whereNull('revocado_en')->first()
            : null;

        // una empresa desactivada por la plataforma tampoco entra: para quien consulta es un token que ya no vale
        if (! $token || ! $token->empresa || ! $token->empresa->activo) {
            return response()->json(['ok' => false, 'mensaje' => 'Token inválido o revocado.'], 401);
        }

        // "último uso" para la pantalla de configuración: basta con el minuto, no una escritura por consulta
        if (! $token->ultimo_uso_en || $token->ultimo_uso_en->lt(now()->subMinute())) {
            $token->forceFill(['ultimo_uso_en' => now()])->saveQuietly();
        }

        $request->attributes->set('empresa_api', $token->empresa);

        return $next($request);
    }
}
