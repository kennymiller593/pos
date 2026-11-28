<?php

use App\Http\Controllers\Api\VentabotController;
use App\Http\Middleware\ApiSiempreJson;
use App\Http\Middleware\AutenticarTokenApi;
use App\Http\Middleware\SoloDominioPrincipal;
use Illuminate\Support\Facades\Route;

/*
| API para otras plataformas (prefijo /api, sin sesión ni cookies). Hoy solo VentaBot: lee el catálogo de
| la empresa dueña del token. El límite va antes de la autenticación: 60 por minuto por token y, además,
| 600 por minuto por IP, que es lo que frena a quien prueba tokens inventados (AppServiceProvider).
*/
Route::middleware([ApiSiempreJson::class, SoloDominioPrincipal::class, 'throttle:ventabot', AutenticarTokenApi::class])
    ->prefix('ventabot')
    ->group(function () {
        Route::get('/ping', [VentabotController::class, 'ping']);
        Route::get('/productos', [VentabotController::class, 'productos']);
    });
