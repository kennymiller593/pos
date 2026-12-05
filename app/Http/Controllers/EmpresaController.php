<?php

namespace App\Http\Controllers;

use App\Exceptions\ErrorDeNegocio;
use App\Models\Auditoria;
use App\Models\Empresa;
use App\Models\Rubro;
use App\Models\SerieCorrelativo;
use App\Support\CertificadoDigital;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class EmpresaController extends Controller
{
    public function edit(Request $request): Response
    {
        $this->autorizarAdmin($request);

        $empresa = $request->user()->empresa;

        return Inertia::render('Empresa/Editar', [
            'empresa' => [
                'ruc' => $empresa->ruc,
                'razon_social' => $empresa->razon_social,
                'nombre_comercial' => $empresa->nombre_comercial,
                'regimen_tributario' => $empresa->regimen_tributario,
                'rubro_codigo' => $empresa->rubro_codigo,
                'logo_url' => $empresa->logo_url,
                'cuentas_bancarias' => $empresa->cuentas_bancarias,
                'pie_cotizacion' => $empresa->pie_cotizacion,
                'mezclas_activo' => (bool) $empresa->mezclas_activo,
                'variantes_activo' => (bool) $empresa->variantes_activo,
                'series_activo' => (bool) $empresa->series_activo,
                'canal_venta_activo' => (bool) $empresa->canal_venta_activo,
                // opción: cotizar y vender también en dólares
                'moneda_usd_activo' => (bool) $empresa->moneda_usd_activo,
                // para el acceso a la facturación electrónica (se configura en su propia pantalla)
                'facturacion_electronica' => (bool) $empresa->facturacion_electronica,
                'entorno_sunat' => $empresa->entorno_sunat,
            ],
            // activos, mas el que ya tiene la empresa aunque este desactivado
            'rubros' => Rubro::where('activo', true)->orWhere('codigo', $empresa->rubro_codigo)->orderBy('nombre')->get(['codigo', 'nombre']),
        ]);
    }

    /** Facturación electrónica: credenciales SUNAT, certificado, entorno y el interruptor, en su propia pantalla. */
    public function facturacion(Request $request): Response
    {
        $this->autorizarAdmin($request);

        $empresa = $request->user()->empresa;

        return Inertia::render('Empresa/Facturacion', [
            'empresa' => [
                'ruc' => $empresa->ruc,
                'regimen_tributario' => $empresa->regimen_tributario,
                'usuario_sol' => $empresa->usuario_sol,
                'gre_client_id' => $empresa->gre_client_id,
                'tiene_gre_client_secret' => filled($empresa->gre_client_secret),
                'tiene_certificado' => filled($empresa->certificado_digital),
                'tiene_clave_sol' => filled($empresa->clave_sol),
                'tiene_clave_certificado' => filled($empresa->clave_certificado),
                'facturacion_electronica' => (bool) $empresa->facturacion_electronica,
                'entorno_sunat' => $empresa->entorno_sunat,
                'certificado_vence_en' => $empresa->certificado_vence_en?->toDateString(),
            ],
            'requisitosFacturacion' => $this->requisitosFacturacion($request),
        ]);
    }

    /**
     * Enciende o apaga la facturación electrónica. Para encenderla,
     * el checklist de requisitos debe estar completo.
     */
    public function alternarFacturacion(Request $request): RedirectResponse
    {
        $this->autorizarAdmin($request);

        $empresa = $request->user()->empresa;

        if ($empresa->facturacion_electronica) {
            $empresa->update(['facturacion_electronica' => false]);
            Auditoria::registrar($request->user(), 'empresa.facturacion_desactivada', 'empresa', $empresa->id);

            return back()->with('success', 'Facturación electrónica desactivada. El POS volverá a emitir solo notas de venta.');
        }

        $faltantes = collect($this->requisitosFacturacion($request))
            ->filter(fn ($cumplido) => ! $cumplido)
            ->keys();

        if ($faltantes->isNotEmpty()) {
            $etiquetas = [
                'certificado' => 'el certificado digital',
                'clave_certificado' => 'la contraseña del certificado',
                'credenciales_sol' => 'el usuario y la clave SOL',
                'serie' => 'una serie de boleta (B...) o factura (F...) en Sucursales',
            ];

            return back()->with('error', 'Para activar la facturación falta: '
                .$faltantes->map(fn ($clave) => $etiquetas[$clave] ?? $clave)->implode(', ').'.');
        }

        $empresa->update(['facturacion_electronica' => true]);
        Auditoria::registrar($request->user(), 'empresa.facturacion_activada', 'empresa', $empresa->id, [
            'entorno' => $empresa->entorno_sunat,
        ]);

        return back()->with('success', 'Facturación electrónica activada en entorno '
            .($empresa->entorno_sunat === 'produccion' ? 'de producción' : 'beta (pruebas)').'.');
    }

    /** Checklist para poder facturar electronicamente. */
    private function requisitosFacturacion(Request $request): array
    {
        $empresa = $request->user()->empresa;

        return [
            'certificado' => filled($empresa->certificado_digital),
            'clave_certificado' => filled($empresa->clave_certificado),
            'credenciales_sol' => filled($empresa->usuario_sol) && filled($empresa->clave_sol),
            'serie' => SerieCorrelativo::query()
                ->where('empresa_id', $empresa->id)
                ->whereIn('tipo_comprobante_codigo', ['01', '03'])
                ->exists(),
        ];
    }

    public function update(Request $request): RedirectResponse
    {
        $this->autorizarAdmin($request);

        $datos = $request->validate([
            'razon_social' => ['required', 'string', 'max:200'],
            'nombre_comercial' => ['nullable', 'string', 'max:200'],
            'regimen_tributario' => ['required', Rule::in(['RUS', 'RER', 'MYPE', 'GENERAL'])],
            'rubro_codigo' => ['required', Rule::exists('rubros', 'codigo')],
            'logo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'logo_eliminar' => ['nullable', 'boolean'],
            'cuentas_bancarias' => ['nullable', 'string', 'max:500'],
            'pie_cotizacion' => ['nullable', 'string', 'max:1000'],
            'mezclas_activo' => ['nullable', 'boolean'],
            'variantes_activo' => ['nullable', 'boolean'],
            'series_activo' => ['nullable', 'boolean'],
            'canal_venta_activo' => ['nullable', 'boolean'],
            'moneda_usd_activo' => ['nullable', 'boolean'],
        ], [
            'pie_cotizacion.max' => 'El texto al pie de la cotización no debe pasar de 1000 caracteres.',
            'razon_social.required' => 'Ingresa la razón social.',
            'rubro_codigo.required' => 'Elige el rubro.',
            'logo.image' => 'El logo debe ser una imagen.',
            'logo.mimes' => 'Formatos permitidos: JPG, PNG o WEBP.',
            'logo.max' => 'El logo no debe pesar más de 2 MB.',
        ]);

        $empresa = $request->user()->empresa;

        if ($request->hasFile('logo')) {
            $ruta = $request->file('logo')->store('logos', 'public');
            $this->eliminarLogoLocal($empresa->logo_url);
            $datos['logo_url'] = Storage::url($ruta);
        } elseif ($request->boolean('logo_eliminar')) {
            $this->eliminarLogoLocal($empresa->logo_url);
            $datos['logo_url'] = null;
        }

        unset($datos['logo'], $datos['logo_eliminar']);
        $datos['mezclas_activo'] = $request->boolean('mezclas_activo');
        $datos['variantes_activo'] = $request->boolean('variantes_activo');
        $datos['series_activo'] = $request->boolean('series_activo');
        $datos['canal_venta_activo'] = $request->boolean('canal_venta_activo');
        // solo cambia si el formulario lo envía: una pantalla que aún no conoce la opción no la apaga
        if ($request->has('moneda_usd_activo')) {
            $datos['moneda_usd_activo'] = $request->boolean('moneda_usd_activo');
        } else {
            unset($datos['moneda_usd_activo']);
        }

        $empresa->update($datos);

        return back()->with('success', 'Datos de la empresa actualizados.');
    }

    /** Cambia solo el logo, desde la cámara que está sobre el logo en el menú lateral. */
    public function logo(Request $request): RedirectResponse
    {
        $this->autorizarAdmin($request);

        $request->validate([
            'logo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ], [
            'logo.required' => 'Elige una imagen para el logo.',
            'logo.image' => 'El logo debe ser una imagen.',
            'logo.mimes' => 'Formatos permitidos: JPG, PNG o WEBP.',
            'logo.max' => 'El logo no debe pesar más de 2 MB.',
            'logo.uploaded' => 'No se pudo subir la imagen. Prueba con una que pese menos de 2 MB.',
        ]);

        $empresa = $request->user()->empresa;
        $ruta = $request->file('logo')->store('logos', 'public');
        $this->eliminarLogoLocal($empresa->logo_url);
        $empresa->update(['logo_url' => Storage::url($ruta)]);

        return back()->with('success', 'Logo actualizado.');
    }

    /** Guarda las credenciales de SUNAT (solo lo que se escribe: lo vacío conserva lo guardado). */
    public function guardarFacturacion(Request $request): RedirectResponse
    {
        $this->autorizarAdmin($request);

        $datos = $request->validate([
            'usuario_sol' => ['nullable', 'string', 'max:50'],
            'certificado_digital' => ['nullable', 'string'],
            'clave_sol' => ['nullable', 'string', 'max:100'],
            'gre_client_id' => ['nullable', 'string', 'max:100'],
            'gre_client_secret' => ['nullable', 'string', 'max:200'],
            'clave_certificado' => ['nullable', 'string', 'max:100'],
            'entorno_sunat' => ['nullable', Rule::in(['beta', 'produccion'])],
        ]);

        $empresa = $request->user()->empresa;

        // credenciales de solo escritura: si vienen vacias, se conserva la actual
        foreach (['certificado_digital', 'clave_sol', 'clave_certificado', 'gre_client_secret'] as $campo) {
            if (blank($datos[$campo] ?? null)) {
                unset($datos[$campo]);
            }
        }
        if (blank($datos['entorno_sunat'] ?? null)) {
            unset($datos['entorno_sunat']);
        }

        // el certificado se valida al cargarlo (que abra con su contraseña y no este vencido)
        if (isset($datos['certificado_digital'])) {
            try {
                $analisis = CertificadoDigital::analizar($datos['certificado_digital'], $datos['clave_certificado'] ?? $empresa->clave_certificado);
            } catch (ErrorDeNegocio $e) {
                return back()->withErrors(['certificado_digital' => $e->getMessage()]);
            }

            if ($analisis['ruc'] && $analisis['ruc'] !== $empresa->ruc) {
                return back()->withErrors(['certificado_digital' => "El certificado pertenece al RUC {$analisis['ruc']}, no al de esta empresa ({$empresa->ruc})."]);
            }

            $datos['certificado_vence_en'] = $analisis['vence_en']->toDateString();
        }

        // cambiar beta <-> produccion con la facturacion encendida mezclaria numeraciones y archivos
        $cambiaEntorno = isset($datos['entorno_sunat']) && $datos['entorno_sunat'] !== $empresa->entorno_sunat;
        if ($cambiaEntorno && $empresa->facturacion_electronica) {
            return back()->withErrors(['entorno_sunat' => 'Desactiva la facturación electrónica antes de cambiar el entorno SUNAT.']);
        }

        $empresa->update($datos);

        if ($cambiaEntorno) {
            Auditoria::registrar($request->user(), 'empresa.entorno_sunat', 'empresa', $empresa->id, [
                'de' => $empresa->getOriginal('entorno_sunat'),
                'a' => $datos['entorno_sunat'],
            ]);
        }

        if (isset($datos['certificado_digital'])) {
            Auditoria::registrar($request->user(), 'empresa.certificado_cargado', 'empresa', $empresa->id, [
                'vence_en' => $datos['certificado_vence_en'],
                'emitido_a' => $analisis['emitido_a'] ?? null,
            ]);
        }

        return back()->with('success', 'Datos de facturación electrónica guardados.');
    }

    private function autorizarAdmin(Request $request): void
    {
        abort_unless($request->user()->can('empresa.gestionar'), 403);
    }

    /** Borra el archivo del logo solo si fue subido a nuestro almacenamiento. */
    private function eliminarLogoLocal(?string $url): void
    {
        if ($url && str_starts_with($url, '/storage/')) {
            $ruta = substr($url, strlen('/storage/'));
            Storage::disk('public')->delete([$ruta, Empresa::rutaLogoLigero($ruta)]);
        }
    }
}
