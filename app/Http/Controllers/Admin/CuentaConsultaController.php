<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Auditoria;
use App\Models\CuentaConsulta;
use App\Services\ConsultaApiService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Cuentas de la API de consultas de DNI y RUC (Decolecta o APIsPERU) que usan todos los negocios: la plataforma las
 * registra, marca cuál se usa y las demás quedan de respaldo para cuando se agota la cuota.
 */
class CuentaConsultaController extends Controller
{
    /** RUC de SUNAT: existe siempre, sirve para probar que una cuenta responde. */
    private const RUC_DE_PRUEBA = '20131312955';

    public function index(): Response
    {
        return Inertia::render('Admin/Consultas', [
            'cuentas' => CuentaConsulta::query()->orderByDesc('en_uso')->orderBy('orden')->orderBy('creado_en')->get()->map(fn (CuentaConsulta $c) => [
                'id' => $c->id,
                'proveedor' => $c->proveedor,
                'nombre' => $c->nombre,
                'final' => $c->final,
                'en_uso' => $c->en_uso,
                'en_pausa' => $c->enPausa(),
                'pausada_hasta' => $c->pausada_hasta?->toDateTimeString(),
                'consultas_mes' => $c->consultasDeEsteMes(),
                'ultimo_ok_en' => $c->ultimo_ok_en?->toDateTimeString(),
                'ultimo_error' => $c->ultimo_error,
                'ultimo_error_en' => $c->ultimo_error_en?->toDateTimeString(),
            ]),
            // el token del .env del servidor: solo se usa mientras no haya ninguna cuenta registrada
            'token_servidor' => filled(config('services.decolecta.token')) ? substr((string) config('services.decolecta.token'), -4) : null,
            'proveedores' => collect(CuentaConsulta::PROVEEDORES)->map(fn (array $p, string $codigo) => ['codigo' => $codigo, ...$p])->values(),
            'minutos_pausa' => CuentaConsulta::MINUTOS_DE_PAUSA,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $datos = $this->validar($request, tokenObligatorio: true);
        $token = trim($datos['token']);

        $cuenta = DB::transaction(function () use ($datos, $token) {
            // la primera que se registra queda en uso: si no, seguiría mandando el token del .env sin que se note
            $primera = CuentaConsulta::query()->doesntExist();

            return CuentaConsulta::create([
                'proveedor' => $datos['proveedor'] ?? CuentaConsulta::DECOLECTA,
                'nombre' => trim($datos['nombre']),
                'token' => $token,
                'final' => substr($token, -4),
                'en_uso' => $primera,
                'orden' => (int) CuentaConsulta::max('orden') + 1,
            ]);
        });

        Auditoria::registrar($request->user(), 'plataforma.consulta_cuenta', 'consulta_cuenta', $cuenta->id, ['accion' => 'agregada', 'proveedor' => $cuenta->proveedor, 'nombre' => $cuenta->nombre, 'final' => $cuenta->final]);

        return back()->with('success', $cuenta->en_uso
            ? "\"{$cuenta->nombre}\" agregada y en uso: las consultas de DNI y RUC ya salen por esta cuenta."
            : "\"{$cuenta->nombre}\" agregada como respaldo. Para consultar con ella, pulsa \"Usar esta\".");
    }

    public function update(Request $request, CuentaConsulta $cuenta): RedirectResponse
    {
        $datos = $this->validar($request, tokenObligatorio: false);
        $cambios = ['nombre' => trim($datos['nombre'])];
        $detalle = ['accion' => 'editada', 'nombre' => $cambios['nombre'], 'token' => 'sin cambios'];

        if (filled($datos['token'] ?? null)) {
            $token = trim($datos['token']);
            // un token nuevo empieza limpio: sin pausa ni error de la cuota anterior
            $cambios += ['token' => $token, 'final' => substr($token, -4), 'pausada_hasta' => null, 'ultimo_error' => null, 'ultimo_error_en' => null];
            $detalle['token'] = 'reemplazado';
            $detalle['final'] = $cambios['final'];
        }

        $cuenta->update($cambios);
        Auditoria::registrar($request->user(), 'plataforma.consulta_cuenta', 'consulta_cuenta', $cuenta->id, $detalle);

        return back()->with('success', "\"{$cuenta->nombre}\" guardada.");
    }

    /** Marca esta cuenta como la que se usa (las demás pasan a respaldo) y le quita la pausa. */
    public function usar(Request $request, CuentaConsulta $cuenta): RedirectResponse
    {
        DB::transaction(function () use ($cuenta) {
            // primero se desmarca la anterior: el índice único admite una sola "en uso"
            CuentaConsulta::where('en_uso', true)->whereKeyNot($cuenta->id)->update(['en_uso' => false]);
            $cuenta->update(['en_uso' => true, 'pausada_hasta' => null]);
        });

        Auditoria::registrar($request->user(), 'plataforma.consulta_cuenta', 'consulta_cuenta', $cuenta->id, ['accion' => 'en uso', 'nombre' => $cuenta->nombre, 'final' => $cuenta->final]);

        return back()->with('success', "Ahora las consultas de DNI y RUC salen por \"{$cuenta->nombre}\".");
    }

    /** Hace una consulta real de RUC con esta cuenta (gasta una consulta de su cuota). */
    public function probar(CuentaConsulta $cuenta, ConsultaApiService $api): RedirectResponse
    {
        $inicio = hrtime(true);
        $respuesta = $api->pedir('sunat/ruc', ['numero' => self::RUC_DE_PRUEBA], $cuenta);
        $ms = (int) ((hrtime(true) - $inicio) / 1_000_000);
        $cuenta->refresh();

        if ($respuesta?->successful() && is_array($respuesta->json())) {
            return back()->with('success', "\"{$cuenta->nombre}\" responde bien ({$ms} ms): ".($respuesta->json('razon_social') ?: 'consulta correcta').'.');
        }

        return back()->with('error', "\"{$cuenta->nombre}\" no pudo consultar: ".($cuenta->ultimo_error ?: 'no hubo conexión con la API. Inténtalo de nuevo en un momento.'));
    }

    public function destroy(Request $request, CuentaConsulta $cuenta): RedirectResponse
    {
        $nombre = $cuenta->nombre;
        $eraLaEnUso = $cuenta->en_uso;

        $siguiente = DB::transaction(function () use ($cuenta, $eraLaEnUso) {
            $cuenta->delete();

            // si se borra la que estaba en uso, toma su lugar la siguiente (mejor una que no esté en pausa)
            $siguiente = $eraLaEnUso
                ? CuentaConsulta::query()->orderBy('orden')->orderBy('creado_en')->get()->sortBy(fn (CuentaConsulta $c) => $c->enPausa() ? 1 : 0)->first()
                : null;
            $siguiente?->update(['en_uso' => true]);

            return $siguiente;
        });

        Auditoria::registrar($request->user(), 'plataforma.consulta_cuenta', 'consulta_cuenta', null, ['accion' => 'eliminada', 'nombre' => $nombre, 'final' => $cuenta->final]);

        return back()->with('success', "\"{$nombre}\" eliminada.".($siguiente ? " Ahora está en uso \"{$siguiente->nombre}\"." : ''));
    }

    private function validar(Request $request, bool $tokenObligatorio): array
    {
        return $request->validate([
            // solo al agregar: el token es de un proveedor concreto, así que al editar no se cambia
            'proveedor' => ['sometimes', 'required', Rule::in(array_keys(CuentaConsulta::PROVEEDORES))],
            'nombre' => ['required', 'string', 'max:60'],
            'token' => [$tokenObligatorio ? 'required' : 'nullable', 'string', 'min:10', 'max:500'],
        ], [
            'proveedor.*' => 'Elige de qué proveedor es la cuenta.',
            'nombre.required' => 'Ponle un nombre a la cuenta (por ejemplo "Cuenta 1" o el correo con que la creaste).',
            'token.required' => 'Pega el token de la cuenta.',
            'token.min' => 'Ese token es demasiado corto: copia el token completo.',
        ]);
    }
}
