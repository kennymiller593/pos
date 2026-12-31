<?php

namespace App\Http\Controllers;

use App\Exceptions\ErrorDeNegocio;
use App\Models\Rubro;
use App\Models\Usuario;
use App\Services\AltaEmpresaService;
use App\Services\EmpresasVinculadasService;
use App\Services\ImpersonacionService;
use App\Services\SuscripcionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as RespuestaHttp;

/** "Mis empresas": aceptar invitaciones de otras empresas y pasar de una a otra sin cerrar sesión. */
class MisEmpresasController extends Controller
{
    public function __construct(
        private readonly EmpresasVinculadasService $vinculos,
        private readonly ImpersonacionService $impersonacion,
    ) {}

    public function index(Request $request): Response
    {
        $usuario = $request->user();
        $usuario->loadMissing('empresa');

        return Inertia::render('Cuenta/MisEmpresas', [
            'actual' => [
                'empresa' => $this->vinculos->nombreEmpresa($usuario),
                'ruc' => $usuario->empresa->ruc,
                'logo_url' => $usuario->empresa->logo_url,
                'cuenta' => $usuario->email,
            ],
            'vinculadas' => $this->soloLectura($request) ? [] : $this->vinculos->otras($usuario, soloDisponibles: false)->map(fn (Usuario $u) => [
                'usuario_id' => $u->id,
                'empresa' => $this->vinculos->nombreEmpresa($u),
                'ruc' => $u->empresa->ruc,
                'logo_url' => $u->empresa->logo_url,
                'cuenta' => $u->email,
                // la cuenta principal no se quita; de las empresas a las que se entró por invitación se puede salir
                // tampoco se sale de una empresa de la que se es el único administrador (p. ej. la que uno mismo creó)
                'invitado' => (bool) $u->es_invitado && ! $this->vinculos->esUnicoAdmin($u),
                'disponible' => $u->activo && $u->empresa->activo,
                'motivo' => ! $u->empresa->activo ? 'La empresa está desactivada' : (! $u->activo ? 'Tu usuario en esa empresa está desactivado' : null),
            ])->all(),
            // empresas que invitaron a este correo y esperan respuesta
            'invitaciones' => $this->soloLectura($request) ? [] : $this->vinculos->invitaciones(email: $usuario->email)->map(fn ($i) => collect($i)->only(['id', 'empresa', 'ruc', 'logo_url', 'rol', 'invitado_por', 'fecha'])->all())->values(),
            // crear otra empresa propia: solo el administrador, con su sesión de siempre
            'puedeCrear' => $puedeCrear = ! $this->soloLectura($request) && $usuario->esAdmin(),
            'rubros' => $puedeCrear ? Rubro::where('activo', true)->orderBy('nombre')->get(['codigo', 'nombre']) : [],
            // el soporte que entró a la cuenta no toca las empresas del cliente
            'soloLectura' => $this->soloLectura($request),
        ]);
    }

    /** Crea otra empresa del mismo dueño y pasa a ella. */
    public function store(Request $request, AltaEmpresaService $alta): RespuestaHttp
    {
        $this->exigirDueno($request);
        $usuario = $request->user();
        abort_unless($usuario->esAdmin(), 403, 'Solo el administrador puede crear otra empresa.');

        $datos = $request->validate($alta->reglas(), AltaEmpresaService::MENSAJES);

        $nuevo = $this->vinculos->crearEmpresa($usuario, $datos, $alta);

        try {
            $this->vinculos->cambiar($request, $usuario, $nuevo->id);
        } catch (ErrorDeNegocio $e) {
            return back()->with('success', 'Empresa creada. Entra a ella desde esta lista.');
        }

        $request->session()->flash('success', '¡Listo! '.$this->vinculos->nombreEmpresa($nuevo).' quedó creada con '.SuscripcionService::DIAS_PRUEBA.' días de prueba. Ya estás dentro: cambia de empresa cuando quieras desde el menú.');

        return Inertia::location(route('inicio'));
    }

    public function aceptar(Request $request, string $invitacion): RedirectResponse
    {
        $this->exigirDueno($request);

        try {
            $invitado = $this->vinculos->aceptar($request->user(), $invitacion);
        } catch (ErrorDeNegocio $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Listo: ya puedes pasar a '.$this->vinculos->nombreEmpresa($invitado).' desde el menú, sin cerrar sesión.');
    }

    public function rechazar(Request $request, string $invitacion): RedirectResponse
    {
        $this->exigirDueno($request);
        $this->vinculos->rechazar($request->user(), $invitacion);

        return back()->with('success', 'Invitación rechazada.');
    }

    public function destroy(Request $request, string $usuario): RedirectResponse
    {
        $this->exigirDueno($request);

        try {
            $otra = $this->vinculos->quitar($request->user(), $usuario);
        } catch (ErrorDeNegocio $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Saliste de '.$this->vinculos->nombreEmpresa($otra).'. Para volver, su administrador te tiene que invitar otra vez.');
    }

    /** Pasa a la otra empresa: la página se carga completa para que no quede nada de la anterior en pantalla. */
    public function cambiar(Request $request, string $usuario): RespuestaHttp
    {
        try {
            $destino = $this->vinculos->cambiar($request, $request->user(), $usuario);
        } catch (ErrorDeNegocio $e) {
            return back()->with('error', $e->getMessage());
        }

        $request->session()->flash('success', 'Ahora estás en '.$this->vinculos->nombreEmpresa($destino).'.');

        return Inertia::location(route('inicio'));
    }

    private function soloLectura(Request $request): bool
    {
        return (bool) $request->user()->es_superadmin || $this->impersonacion->activa($request) !== null;
    }

    private function exigirDueno(Request $request): void
    {
        abort_if($this->soloLectura($request), 403, 'Desde una sesión de soporte no se cambian las empresas vinculadas.');
    }
}
