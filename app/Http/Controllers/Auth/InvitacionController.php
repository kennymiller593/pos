<?php

namespace App\Http\Controllers\Auth;

use App\Exceptions\ErrorDeNegocio;
use App\Http\Controllers\Controller;
use App\Services\EmpresasVinculadasService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/** Enlace del correo de invitación: quien todavía no tiene cuenta la crea aquí y entra a la empresa que lo invitó. */
class InvitacionController extends Controller
{
    public function __construct(private readonly EmpresasVinculadasService $vinculos) {}

    public function ver(string $token): Response|RedirectResponse
    {
        $invitacion = $this->vinculos->porEnlace($token);
        if (! $invitacion) {
            return redirect('/login')->with('error', 'El enlace de la invitación no es válido o ya venció. Pide que te inviten otra vez.');
        }
        // ya tiene cuenta (se registró después de que lo invitaran): la acepta desde su panel
        if ($this->vinculos->cuentaDe($invitacion['email'])) {
            return redirect()->route('mis-empresas.index');
        }

        return Inertia::render('Auth/Invitacion', [
            'token' => $token,
            'invitacion' => collect($invitacion)->only(['email', 'empresa', 'logo_url', 'rol'])->all(),
        ]);
    }

    public function crear(Request $request, string $token): RedirectResponse
    {
        $datos = $request->validate([
            'nombre_completo' => ['required', 'string', 'max:150'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ], [
            'nombre_completo.required' => 'Escribe tu nombre.',
            'password.required' => 'Elige una contraseña.',
            'password.confirmed' => 'Las contraseñas no coinciden.',
            'password.min' => 'La contraseña debe tener al menos 8 caracteres.',
        ]);

        try {
            $usuario = $this->vinculos->registrarPorEnlace($token, trim($datos['nombre_completo']), $datos['password']);
        } catch (ErrorDeNegocio $e) {
            return back()->with('error', $e->getMessage());
        }

        Auth::login($usuario);
        $request->session()->regenerate();

        return redirect('/dashboard')->with('success', '¡Bienvenido! Tu cuenta quedó creada.');
    }
}
