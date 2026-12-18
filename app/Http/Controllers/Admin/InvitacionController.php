<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ErrorDeNegocio;
use App\Http\Controllers\Controller;
use App\Services\EmpresasVinculadasService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Invitaciones entre empresas que siguen pendientes: la plataforma puede aceptarlas en nombre del invitado. */
class InvitacionController extends Controller
{
    public function __construct(private readonly EmpresasVinculadasService $vinculos) {}

    public function index(): Response
    {
        return Inertia::render('Admin/Invitaciones/Index', ['invitaciones' => $this->vinculos->invitaciones()->values()]);
    }

    public function aceptar(Request $request, string $invitacion): RedirectResponse
    {
        try {
            $invitado = $this->vinculos->aceptarDesdePlataforma($request->user(), $invitacion);
        } catch (ErrorDeNegocio $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Listo: {$invitado->nombre_completo} ya tiene acceso a ".$this->vinculos->nombreEmpresa($invitado).'.');
    }

    public function rechazar(Request $request, string $invitacion): RedirectResponse
    {
        $this->vinculos->rechazar($request->user(), $invitacion);

        return back()->with('success', 'Invitación descartada.');
    }
}
