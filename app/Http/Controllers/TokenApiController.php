<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\VentabotController;
use App\Models\Auditoria;
use App\Models\TokenApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Configuración → Empresa → Conexión con VentaBot: generar y revocar el token de la API de la empresa. */
class TokenApiController extends Controller
{
    public function edit(Request $request): Response
    {
        // el token en claro nunca es dato de esta página: ni en la sesión ni en el historial del navegador
        return Inertia::render('Empresa/ApiVentabot', [
            'token' => $this->resumen($request->user()->empresa_id),
            'url_base' => rtrim((string) config('app.url'), '/').'/api/ventabot',
            'por_pagina_maximo' => VentabotController::POR_PAGINA_MAXIMO,
        ]);
    }

    /**
     * Genera el token (o lo reemplaza: el anterior deja de funcionar en el acto) y lo devuelve EN CLARO
     * en esta única respuesta. Es una llamada directa de la pantalla (no una visita de Inertia) para que
     * el token no pase por la sesión ni quede entre los datos de página que el navegador guarda en su
     * historial: solo vive en la memoria de la pantalla que lo pidió.
     */
    public function generar(Request $request): JsonResponse
    {
        $usuario = $request->user();
        $habia = TokenApi::vigenteDe($usuario->empresa_id) !== null;

        $claro = TokenApi::generar($usuario->empresa, $usuario);

        Auditoria::registrar($usuario, 'empresa.token_api', 'token_api', null, ['integracion' => TokenApi::VENTABOT, 'accion' => $habia ? 'reemplazado' : 'generado', 'final' => substr($claro, -4)]);

        return response()
            ->json([
                'token' => $claro,
                // el estado para la tarjeta de la pantalla, sin tener que recargarla
                'resumen' => $this->resumen($usuario->empresa_id),
                'mensaje' => $habia ? 'Token reemplazado. El anterior ya no funciona.' : 'Token generado. Cópialo ahora: no se volverá a mostrar.',
            ])
            ->header('Cache-Control', 'no-store');
    }

    /** Lo que la pantalla muestra del token vigente: nunca el secreto ni su hash. */
    private function resumen(string $empresaId): ?array
    {
        $token = TokenApi::with('creador:id,nombre_completo')
            ->where('empresa_id', $empresaId)
            ->where('integracion', TokenApi::VENTABOT)
            ->whereNull('revocado_en')
            ->first();

        return $token ? [
            'final' => $token->final,
            'creado_en' => $token->creado_en?->toDateTimeString(),
            'creado_por' => $token->creador?->nombre_completo,
            'ultimo_uso_en' => $token->ultimo_uso_en?->toDateTimeString(),
        ] : null;
    }

    public function revocar(Request $request): RedirectResponse
    {
        $usuario = $request->user();
        $token = TokenApi::vigenteDe($usuario->empresa_id);

        if (! $token) {
            return back()->with('error', 'No hay un token vigente que revocar.');
        }

        $token->update(['revocado_en' => now()]);

        Auditoria::registrar($usuario, 'empresa.token_api', 'token_api', $token->id, ['integracion' => TokenApi::VENTABOT, 'accion' => 'revocado', 'final' => $token->final]);

        return redirect()->route('empresa.api.edit')->with('success', 'Token revocado. VentaBot ya no puede leer tu catálogo.');
    }
}
