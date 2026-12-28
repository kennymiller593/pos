<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ErrorDeNegocio;
use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Services\ImpersonacionService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/** Entrar como un usuario de una empresa (soporte) y volver a la plataforma. */
class ImpersonacionController extends Controller
{
    public function __construct(private readonly ImpersonacionService $impersonacion) {}

    public function entrar(Request $request, Empresa $empresa): Response
    {
        $datos = $request->validate(['usuario_id' => ['nullable', 'uuid']]);

        try {
            $usuario = $this->impersonacion->entrar($request, $request->user(), $empresa, $datos['usuario_id'] ?? null);
        } catch (ErrorDeNegocio $e) {
            return back()->with('error', $e->getMessage());
        }

        // la sesión cambió de usuario: recarga completa, para que la pestaña no siga enviando al usuario anterior
        // (si no, SesionCoherente la toma por una pestaña vieja y muestra su aviso en rojo)
        $request->session()->flash('success', "Estás dentro de {$empresa->razon_social} como {$usuario->nombre_completo}.");

        return Inertia::location('/dashboard');
    }

    public function salir(Request $request): Response
    {
        $superadmin = $this->impersonacion->salir($request);

        if (! $superadmin) {
            return redirect('/login');
        }

        // igual que al entrar: la sesión volvió a ser del superadmin, se recarga la página completa
        $request->session()->flash('success', 'Volviste a la plataforma.');

        return Inertia::location(route('admin.empresas.index'));
    }
}
