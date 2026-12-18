<?php

namespace App\Http\Controllers;

use App\Exceptions\ErrorDeNegocio;
use App\Models\Usuario;
use App\Services\EmpresasVinculadasService;
use App\Services\ImpersonacionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as RespuestaHttp;

/** "Mis empresas": vincular las cuentas que una persona tiene en otras empresas y pasar de una a otra. */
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
                // sin contraseña propia (se la puso el administrador) todavía no se vinculan empresas
                'password_propia' => $usuario->password_propia_en !== null,
            ],
            'vinculadas' => $this->soloLectura($request) ? [] : $this->vinculos->otras($usuario, soloDisponibles: false)->map(fn (Usuario $u) => [
                'usuario_id' => $u->id,
                'empresa' => $this->vinculos->nombreEmpresa($u),
                'ruc' => $u->empresa->ruc,
                'logo_url' => $u->empresa->logo_url,
                'cuenta' => $u->email,
                'disponible' => $u->activo && $u->empresa->activo,
                'motivo' => ! $u->empresa->activo ? 'La empresa está desactivada' : (! $u->activo ? 'Tu usuario en esa empresa está desactivado' : null),
            ])->all(),
            // el soporte que entró a la cuenta no toca las empresas del cliente
            'soloLectura' => $this->soloLectura($request),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->exigirDueno($request);

        $datos = $request->validate([
            'email' => ['required', 'email', 'max:150'],
            'password' => ['required', 'string', 'max:200'],
        ], [
            'email.required' => 'Escribe el correo con el que entras a la otra empresa.',
            'email.email' => 'El correo no es válido.',
            'password.required' => 'Escribe la contraseña de esa cuenta.',
        ]);

        try {
            $otra = $this->vinculos->vincular($request->user(), $datos['email'], $datos['password']);
        } catch (ErrorDeNegocio $e) {
            return back()->withErrors(['email' => $e->getMessage()]);
        }

        return back()->with('success', 'Listo: ya puedes pasar a '.$this->vinculos->nombreEmpresa($otra).' desde el menú, sin cerrar sesión.');
    }

    /** El usuario cambia la contraseña que le dieron por una propia: es el requisito para vincular empresas. */
    public function password(Request $request): RedirectResponse
    {
        $this->exigirDueno($request);

        $datos = $request->validate([
            'password_actual' => ['required', 'string', 'max:200'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ], [
            'password_actual.required' => 'Escribe tu contraseña actual.',
            'password.required' => 'Escribe la contraseña nueva.',
            'password.confirmed' => 'Las contraseñas nuevas no coinciden.',
            'password.min' => 'La contraseña debe tener al menos 8 caracteres.',
        ]);

        try {
            $this->vinculos->crearPasswordPropia($request->user(), $datos['password_actual'], $datos['password']);
        } catch (ErrorDeNegocio $e) {
            return back()->withErrors(['password_actual' => $e->getMessage()]);
        }

        return back()->with('success', 'Contraseña creada. Desde ahora entras con ella, y ya puedes agregar tus otras empresas.');
    }

    public function destroy(Request $request, string $usuario): RedirectResponse
    {
        $this->exigirDueno($request);

        try {
            $otra = $this->vinculos->quitar($request->user(), $usuario);
        } catch (ErrorDeNegocio $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $this->vinculos->nombreEmpresa($otra).' ya no está en tu lista. Esa cuenta sigue entrando con su correo y contraseña.');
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
