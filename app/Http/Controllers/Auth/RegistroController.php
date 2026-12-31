<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Rol;
use App\Models\Rubro;
use App\Models\Usuario;
use App\Services\AltaEmpresaService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class RegistroController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('Auth/Registro', [
            'rubros' => Rubro::where('activo', true)->orderBy('nombre')->get(['codigo', 'nombre']),
        ]);
    }

    public function store(Request $request, AltaEmpresaService $alta): RedirectResponse
    {
        // el correo se guarda y se compara siempre en minusculas
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);

        $datos = $request->validate([
            ...$alta->reglas(),
            'nombre_completo' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:150', Rule::unique('usuarios', 'email')],
            'password' => ['required', 'confirmed', Password::defaults()],
        ], [
            ...AltaEmpresaService::MENSAJES,
            'nombre_completo.required' => 'Ingresa tu nombre.',
            'email.required' => 'Ingresa tu correo.',
            'email.email' => 'El correo no es válido.',
            'email.unique' => 'Este correo ya está registrado.',
            'password.required' => 'Ingresa una contraseña.',
            'password.confirmed' => 'Las contraseñas no coinciden.',
            'password.min' => 'La contraseña debe tener al menos 8 caracteres.',
        ]);

        $usuario = DB::transaction(function () use ($datos, $alta) {
            [$empresa, $sucursal] = $alta->crear($datos);

            return Usuario::create([
                'empresa_id' => $empresa->id,
                'sucursal_id' => $sucursal->id,
                'rol_id' => Rol::where('codigo', 'admin')->value('id'),
                'email' => $datos['email'],
                'password_hash' => $datos['password'],
                'nombre_completo' => $datos['nombre_completo'],
                'activo' => true,
            ]);
        });

        Auth::login($usuario);
        $request->session()->regenerate();

        // el correo se confirma con un enlace; hay 3 dias de gracia para usar el sistema mientras tanto
        VerificacionCorreoController::enviar($usuario);

        return redirect('/dashboard')->with('success', '¡Bienvenido! Tu negocio quedó registrado. Te enviamos un correo para confirmar tu cuenta.');
    }
}
