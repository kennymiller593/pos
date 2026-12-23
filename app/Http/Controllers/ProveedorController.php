<?php

namespace App\Http\Controllers;

use App\Models\Compra;
use App\Models\Proveedor;
use App\Support\Recientes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ProveedorController extends Controller
{
    public function index(Request $request): Response
    {
        $filtros = $request->only(['buscar']);

        $proveedores = Proveedor::query()
            ->where('empresa_id', $request->user()->empresa_id)
            ->withCount('compras')
            ->addSelect(['total_comprado' => Compra::query()
                ->selectRaw('COALESCE(SUM(total), 0)')
                ->whereColumn('proveedor_id', 'proveedores.id'),
            ])
            ->when($filtros['buscar'] ?? null, fn ($q, $buscar) => $q->where(fn ($w) => $w
                ->where('razon_social', 'ilike', "%{$buscar}%")
                ->orWhere('ruc', 'ilike', "{$buscar}%")))
            ->orderBy('razon_social')
            ->paginate(10)
            ->withQueryString();

        // con órdenes de compra (opción de la empresa) cada proveedor muestra y edita su dirección y su correo
        $conOrdenes = (bool) $request->user()->empresa->ordenes_compra_activo;
        if ($conOrdenes) {
            $proveedores->getCollection()->each->makeVisible(['direccion', 'email']);
        }

        return Inertia::render('Proveedores/Index', [
            'proveedores' => $proveedores,
            'filtros' => $filtros,
            ...($conOrdenes ? ['conDireccion' => true] : []),
        ]);
    }

    public function buscar(Request $request): JsonResponse
    {
        $buscar = trim((string) $request->query('buscar'));

        if ($buscar === '') {
            // al hacer clic en el buscador, sin escribir: los proveedores recientes
            if (! $request->boolean('recientes')) {
                return response()->json([]);
            }

            $ids = Recientes::proveedores($request->user()->empresa_id);

            return response()->json(Recientes::ordenar(
                Proveedor::query()->where('empresa_id', $request->user()->empresa_id)->whereIn('id', $ids)->get(['id', 'razon_social', 'ruc']),
                $ids,
            ));
        }

        return response()->json(
            Proveedor::query()
                ->where('empresa_id', $request->user()->empresa_id)
                ->where(fn ($q) => $q
                    ->where('razon_social', 'ilike', "%{$buscar}%")
                    ->orWhere('ruc', 'ilike', "{$buscar}%"))
                ->orderBy('razon_social')
                ->limit(Recientes::LIMITE)
                ->get(['id', 'razon_social', 'ruc'])
        );
    }

    /** Crea un proveedor. Responde JSON al modal de compras e Inertia a la página. */
    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $proveedor = Proveedor::create([
            ...$this->validar($request),
            'empresa_id' => $request->user()->empresa_id,
        ]);

        if ($request->expectsJson()) {
            return response()->json($proveedor->only('id', 'razon_social', 'ruc'), 201);
        }

        return back()->with('success', 'Proveedor creado.');
    }

    public function update(Request $request, Proveedor $proveedor): RedirectResponse
    {
        abort_unless($proveedor->empresa_id === $request->user()->empresa_id, 403);

        $proveedor->update($this->validar($request, $proveedor));

        return back()->with('success', 'Proveedor actualizado.');
    }

    public function destroy(Request $request, Proveedor $proveedor): RedirectResponse
    {
        abort_unless($proveedor->empresa_id === $request->user()->empresa_id, 403);

        $proveedor->delete();

        return back()->with('success', 'Proveedor eliminado. Sus compras históricas se conservan.');
    }

    private function validar(Request $request, ?Proveedor $proveedor = null): array
    {
        // dirección y correo: solo con órdenes de compra (opción de la empresa); sin ella ni se miran
        $conOrdenes = (bool) $request->user()->empresa->ordenes_compra_activo;

        $datos = $request->validate([
            ...($conOrdenes ? [
                'direccion' => ['nullable', 'string', 'max:250'],
                'email' => ['nullable', 'email', 'max:150'],
            ] : []),
            'razon_social' => ['required', 'string', 'max:200'],
            'ruc' => [
                'nullable', 'digits:11',
                Rule::unique('proveedores', 'ruc')
                    ->where('empresa_id', $request->user()->empresa_id)
                    ->whereNull('eliminado_en')
                    ->ignore($proveedor?->id),
            ],
            'contacto' => ['nullable', 'string', 'max:150'],
            'telefono' => ['nullable', 'string', 'max:20'],
        ], [
            'razon_social.required' => 'Ingresa la razón social.',
            'ruc.digits' => 'El RUC debe tener 11 dígitos.',
            'ruc.unique' => 'Ya tienes un proveedor con este RUC.',
            'direccion.max' => 'La dirección no debe pasar de 250 caracteres.',
            'email.email' => 'El correo no es válido.',
            'email.max' => 'El correo no debe pasar de 150 caracteres.',
        ]);

        // con la opción, solo se escriben si el formulario los envía (vacío = sin dato)
        foreach (['direccion', 'email'] as $campo) {
            if ($conOrdenes && $request->has($campo)) {
                $datos[$campo] = filled($datos[$campo] ?? null) ? trim((string) $datos[$campo]) : null;
            } else {
                unset($datos[$campo]);
            }
        }

        return $datos;
    }
}
