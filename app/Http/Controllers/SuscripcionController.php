<?php

namespace App\Http\Controllers;

use App\Models\Comprobante;
use App\Models\Plan;
use App\Models\Sucursal;
use App\Models\SuscripcionPago;
use App\Models\Usuario;
use App\Services\SuscripcionService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class SuscripcionController extends Controller
{
    public function __construct(private readonly SuscripcionService $suscripciones) {}

    /** Estado del plan, uso actual frente a los límites y catálogo de planes. */
    public function index(Request $request): Response
    {
        $empresa = $request->user()->empresa;
        $vigente = $this->suscripciones->vigente($empresa);

        return Inertia::render('Suscripcion/Index', [
            'suscripcion' => $this->suscripciones->resumen($empresa),
            'uso' => [
                'usuarios' => Usuario::where('empresa_id', $empresa->id)->where('activo', true)->where('es_superadmin', false)->count(),
                'sucursales' => Sucursal::where('empresa_id', $empresa->id)->where('activo', true)->count(),
                'comprobantes_mes' => Comprobante::where('empresa_id', $empresa->id)
                    ->where('fecha_emision', '>=', now()->startOfMonth()->toDateString())
                    ->count(),
            ],
            'limites' => $vigente?->plan ? [
                'usuarios' => $vigente->plan->max_usuarios,
                'sucursales' => $vigente->plan->max_sucursales,
                'comprobantes_mes' => $vigente->plan->max_comprobantes_mes,
            ] : null,
            'planes' => Plan::query()
                ->where('activo', true)
                ->where('publico', true)
                ->where('codigo', '!=', 'prueba')
                ->orderBy('orden')
                ->get(['id', 'codigo', 'nombre', 'descripcion', 'precio_mensual', 'max_sucursales', 'max_usuarios', 'max_comprobantes_mes']),
            // el origen (copiado del historial) es interno de la plataforma: el cliente ve lo mismo que dice su recibo
            'pagos' => array_map(fn (array $p) => array_diff_key($p, array_flip(['historial'])), $this->suscripciones->pagosDe($empresa)),
            'contacto' => [
                'whatsapp' => config('app.soporte_whatsapp'),
                'email' => config('app.soporte_email'),
            ],
            'empresa' => ['ruc' => $empresa->ruc, 'razon_social' => $empresa->razon_social],
        ]);
    }

    /** Recibo en PDF de un pago de la propia empresa. */
    public function recibo(Request $request, SuscripcionPago $pago): SymfonyResponse
    {
        abort_unless($pago->empresa_id === $request->user()->empresa_id, 404);

        return $this->suscripciones->reciboPdf($pago)->inline("recibo-{$pago->codigo()}.pdf");
    }
}
