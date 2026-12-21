<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Auditoria;
use App\Models\Empresa;
use App\Models\PlataformaAjuste;
use App\Models\PseFirma;
use App\Services\Pse\ErrorPse;
use App\Services\Pse\ProveedoresPse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Firma de comprobantes a cargo de un PSE: la cuenta de la plataforma en cada proveedor (su token) y, por
 * empresa, el alta en el proveedor, el paso a producción y con qué firma (certificado propio o PSE).
 * Las empresas que firman con su certificado no se tocan: el modo por defecto es "propio".
 */
class FirmaPseController extends Controller
{
    public function __construct(private readonly ProveedoresPse $proveedores) {}

    public function index(): Response
    {
        $inicioMes = now()->startOfMonth();
        $firmasMes = PseFirma::where('creado_en', '>=', $inicioMes)->selectRaw('empresa_id, count(*) as total')->groupBy('empresa_id')->pluck('total', 'empresa_id');

        return Inertia::render('Admin/FirmaPse', [
            'proveedores' => collect($this->proveedores->todos())->map(fn ($p) => [
                'codigo' => $p->codigo(),
                'nombre' => $p->nombre(),
                'configurado' => $p->configurado(),
                // últimos 4 caracteres del token guardado; null si se está usando el del .env del servidor
                'final' => PlataformaAjuste::valor('pse_'.$p->codigo())['final'] ?? null,
                'alta' => $p->datosAlta(),
            ])->values(),
            'empresas' => Empresa::query()->whereNotNull('pse_proveedor')->orderBy('razon_social')
                ->get(['id', 'ruc', 'razon_social', 'firma_modo', 'pse_proveedor', 'pse_entorno', 'entorno_sunat', 'facturacion_electronica'])
                ->map(fn (Empresa $e) => [
                    'id' => $e->id,
                    'ruc' => $e->ruc,
                    'razon_social' => $e->razon_social,
                    'firma_modo' => $e->firma_modo,
                    'proveedor' => $e->pse_proveedor,
                    'pse_entorno' => $e->pse_entorno,
                    'entorno_sunat' => $e->entorno_sunat,
                    'facturacion_electronica' => (bool) $e->facturacion_electronica,
                    'firmas_mes' => (int) ($firmasMes[$e->id] ?? 0),
                ]),
            'firmas_mes' => (int) $firmasMes->sum(),
        ]);
    }

    /** Guarda (cifrado) el token de la cuenta de la plataforma en el proveedor y comprueba que funcione. */
    public function guardarToken(Request $request, string $proveedor): RedirectResponse
    {
        abort_unless($this->proveedores->existe($proveedor), 404);
        $token = trim($request->validate(['token' => ['required', 'string', 'min:10', 'max:500']])['token']);

        $anterior = PlataformaAjuste::valor('pse_'.$proveedor);
        PlataformaAjuste::guardar('pse_'.$proveedor, ['token' => Crypt::encryptString($token), 'final' => substr($token, -4)]);

        try {
            $resumen = $this->proveedores->de($proveedor)->probar();
        } catch (ErrorPse $e) {
            // un token que no funciona no reemplaza al que ya servía
            $anterior === null ? PlataformaAjuste::borrar('pse_'.$proveedor) : PlataformaAjuste::guardar('pse_'.$proveedor, $anterior);

            return back()->with('error', 'No se guardó el token: '.$e->getMessage());
        }

        Auditoria::registrar($request->user(), 'plataforma.pse_token', 'plataforma', null, ['proveedor' => $proveedor, 'final' => substr($token, -4)]);

        return back()->with('success', "Token guardado. La cuenta responde y tiene {$resumen['empresas']} empresa(s) registrada(s).");
    }

    public function probar(string $proveedor): RedirectResponse
    {
        abort_unless($this->proveedores->existe($proveedor), 404);

        try {
            $resumen = $this->proveedores->de($proveedor)->probar();
        } catch (ErrorPse $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "La cuenta responde: {$resumen['empresas']} empresa(s) registrada(s).");
    }

    /** Da de alta a la empresa en el PSE (queda en pruebas) y guarda las credenciales que le asignan. */
    public function registrar(Request $request, Empresa $empresa): RedirectResponse
    {
        $codigo = $request->validate(['proveedor' => ['nullable', 'string', Rule::in(array_map(fn ($p) => $p->codigo(), $this->proveedores->todos()))]])['proveedor']
            ?? ProveedoresPse::POR_DEFECTO;

        try {
            $datos = $this->proveedores->de($codigo)->registrarEmpresa($empresa);
        } catch (ErrorPse $e) {
            return back()->with('error', $e->getMessage());
        }

        $this->guardarDatos($empresa, $codigo, $datos);
        Auditoria::registrar($request->user(), 'plataforma.pse_registro', 'empresa', $empresa->id, ['empresa' => $empresa->razon_social, 'proveedor' => $codigo, 'entorno' => $datos['entorno']]);

        return back()->with('success', "{$empresa->razon_social} registrada en ".$this->proveedores->de($codigo)->nombre().' ('.($datos['entorno'] === 'produccion' ? 'producción' : 'pruebas').').');
    }

    /** Pasa a la empresa a producción en el PSE. No tiene vuelta atrás. */
    public function produccion(Request $request, Empresa $empresa): RedirectResponse
    {
        if (blank($empresa->pse_proveedor) || blank($empresa->pse_usuario)) {
            return back()->with('error', 'Primero registra la empresa en el PSE.');
        }

        try {
            $datos = $this->proveedores->deEmpresa($empresa)->pasarAProduccion($empresa);
        } catch (ErrorPse $e) {
            return back()->with('error', $e->getMessage());
        }

        $this->guardarDatos($empresa, $empresa->pse_proveedor, $datos);
        Auditoria::registrar($request->user(), 'plataforma.pse_produccion', 'empresa', $empresa->id, ['empresa' => $empresa->razon_social, 'proveedor' => $empresa->pse_proveedor]);

        return back()->with('success', "{$empresa->razon_social} ya está en producción en el PSE.");
    }

    /** Con qué firma la empresa: su certificado propio o el PSE. */
    public function modo(Request $request, Empresa $empresa): RedirectResponse
    {
        $modo = $request->validate(['modo' => ['required', Rule::in(['propio', 'pse'])]])['modo'];

        if ($modo === $empresa->firma_modo) {
            return back();
        }

        if ($modo === 'pse') {
            if (blank($empresa->pse_proveedor) || blank($empresa->pse_usuario) || blank($empresa->pse_clave)) {
                return back()->with('error', 'Primero registra la empresa en el PSE.');
            }
            $esperado = $empresa->entorno_sunat === 'produccion' ? 'produccion' : 'demo';
            if ($empresa->pse_entorno !== $esperado) {
                return back()->with('error', $esperado === 'produccion'
                    ? 'La empresa está en SUNAT producción: pásala primero a producción en el PSE.'
                    : 'La empresa está en SUNAT Beta pero en el PSE ya está en producción: cambia primero su entorno SUNAT a producción.');
            }
        } elseif ($empresa->facturacion_electronica && (blank($empresa->certificado_digital) || blank($empresa->clave_certificado))) {
            return back()->with('error', 'La empresa tiene la facturación activa y no tiene certificado propio cargado: sin el PSE no podría firmar.');
        }

        $empresa->update(['firma_modo' => $modo]);
        Auditoria::registrar($request->user(), 'plataforma.pse_modo', 'empresa', $empresa->id, ['empresa' => $empresa->razon_social, 'modo' => $modo, 'proveedor' => $empresa->pse_proveedor]);

        return back()->with('success', $modo === 'pse'
            ? "{$empresa->razon_social} ahora firma con el PSE."
            : "{$empresa->razon_social} vuelve a firmar con su certificado propio.");
    }

    private function guardarDatos(Empresa $empresa, string $proveedor, array $datos): void
    {
        $empresa->update([
            'pse_proveedor' => $proveedor,
            'pse_usuario' => $datos['usuario'],
            'pse_clave' => $datos['clave'],
            'pse_external_id' => $datos['external_id'],
            'pse_entorno' => $datos['entorno'],
            'pse_registrado_en' => $empresa->pse_registrado_en ?? now(),
        ]);
    }
}
