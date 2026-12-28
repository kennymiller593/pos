<?php

namespace App\Http\Controllers;

use App\Exceptions\ErrorDeNegocio;
use App\Models\Auditoria;
use App\Models\Empresa;
use App\Models\Rubro;
use App\Models\SerieCorrelativo;
use App\Models\Sucursal;
use App\Services\ComprobantePdfService;
use App\Support\CertificadoDigital;
use App\Support\DatoExtra;
use App\Support\DisenoComprobante;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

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
                // color del menú izquierdo y la barra superior (null = el de siempre)
                'color_menu' => $empresa->color_menu,
                // dónde se aplica: ambos | lateral | superior
                'color_menu_zona' => $empresa->color_menu_zona ?: 'ambos',
                // diseño del PDF de comprobantes: plantilla, color, frase, teléfono, correo, código y pie
                'pdf_config' => $empresa->disenoPdf(),
                'mezclas_activo' => (bool) $empresa->mezclas_activo,
                'variantes_activo' => (bool) $empresa->variantes_activo,
                'series_activo' => (bool) $empresa->series_activo,
                'canal_venta_activo' => (bool) $empresa->canal_venta_activo,
                // opción: cotizar y vender también en dólares
                'moneda_usd_activo' => (bool) $empresa->moneda_usd_activo,
                // opción: detracciones (SPOT) en facturas, y la cuenta de detracciones del Banco de la Nación
                'detraccion_activo' => (bool) $empresa->detraccion_activo,
                'detraccion_cuenta_bn' => $empresa->detraccion_cuenta_bn,
                // opción: retenciones del IGV en facturas a clientes que son agentes de retención
                'retencion_activo' => (bool) $empresa->retencion_activo,
                // opción: datos para el contador (base, IGV y no gravado) al registrar una compra
                'compras_contable_activo' => (bool) $empresa->compras_contable_activo,
                // opción: n.º de orden de compra del cliente al cotizar y al vender
                'orden_cliente_activo' => (bool) $empresa->orden_cliente_activo,
                // opción: dato adicional de la venta con el nombre que elige la empresa ("Placa", "Mesa"…)
                'dato_extra_activo' => (bool) $empresa->dato_extra_activo,
                'dato_extra_nombre' => $empresa->dato_extra_nombre,
                // opción: editar la descripción de una línea al vender
                'descripcion_venta_activo' => (bool) $empresa->descripcion_venta_activo,
                'icbper_activo' => (bool) $empresa->icbper_activo,
                // opción: órdenes de compra y de servicio a proveedores, y quién las firma
                'ordenes_compra_activo' => (bool) $empresa->ordenes_compra_activo,
                'orden_firma_nombre' => $empresa->orden_firma_nombre,
                'orden_firma_cargo' => $empresa->orden_firma_cargo,
                'orden_firma_url' => $empresa->orden_firma_url,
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
                // firma a cargo de un PSE (lo configura la plataforma): no hace falta certificado propio
                'firma_pse' => $empresa->firmaConPse(),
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
                'pse' => 'el registro de la empresa en el PSE (lo hace inkaPos: escríbenos)',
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

        // con PSE la firma la pone el proveedor: en vez del certificado se pide que la empresa esté registrada en él
        $firma = $empresa->firmaConPse()
            ? ['pse' => filled($empresa->pse_usuario) && filled($empresa->pse_clave)]
            : ['certificado' => filled($empresa->certificado_digital), 'clave_certificado' => filled($empresa->clave_certificado)];

        return [
            ...$firma,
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
            'color_menu' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'color_menu_zona' => ['sometimes', 'required', 'in:ambos,lateral,superior'],
            'pdf_config' => ['sometimes', 'nullable', 'array'],
            ...DisenoComprobante::reglas(),
            'mezclas_activo' => ['nullable', 'boolean'],
            'variantes_activo' => ['nullable', 'boolean'],
            'series_activo' => ['nullable', 'boolean'],
            'canal_venta_activo' => ['nullable', 'boolean'],
            'moneda_usd_activo' => ['nullable', 'boolean'],
            'detraccion_activo' => ['nullable', 'boolean'],
            // cuenta de detracciones del Banco de la Nación: solo dígitos y guiones
            'detraccion_cuenta_bn' => ['nullable', 'string', 'regex:/^[0-9-]{8,20}$/'],
            'retencion_activo' => ['nullable', 'boolean'],
            'compras_contable_activo' => ['nullable', 'boolean'],
            'orden_cliente_activo' => ['nullable', 'boolean'],
            'dato_extra_activo' => ['nullable', 'boolean'],
            'descripcion_venta_activo' => ['nullable', 'boolean'],
            'icbper_activo' => ['nullable', 'boolean'],
            'dato_extra_nombre' => ['nullable', 'string', 'max:'.DatoExtra::MAXIMO_NOMBRE],
            'ordenes_compra_activo' => ['nullable', 'boolean'],
            'orden_firma_nombre' => ['nullable', 'string', 'max:120'],
            'orden_firma_cargo' => ['nullable', 'string', 'max:80'],
            'orden_firma' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:1024'],
            'orden_firma_eliminar' => ['nullable', 'boolean'],
        ], [
            'orden_firma_nombre.max' => 'El nombre de quien firma no debe pasar de 120 caracteres.',
            'orden_firma_cargo.max' => 'El cargo no debe pasar de 80 caracteres.',
            'orden_firma.image' => 'La firma debe ser una imagen.',
            'orden_firma.mimes' => 'Formatos permitidos para la firma: JPG, PNG o WEBP.',
            'orden_firma.max' => 'La imagen de la firma no debe pesar más de 1 MB.',
            'orden_firma.uploaded' => 'No se pudo subir la firma. Prueba con una imagen que pese menos de 1 MB.',
            'detraccion_cuenta_bn.regex' => 'La cuenta de detracciones lleva solo números y guiones (de 8 a 20 caracteres).',
            'detraccion_cuenta_bn.string' => 'La cuenta de detracciones lleva solo números y guiones (de 8 a 20 caracteres).',
            'color_menu.regex' => 'El color del menú no es válido.',
            'dato_extra_nombre.max' => 'El nombre del dato adicional no debe pasar de '.DatoExtra::MAXIMO_NOMBRE.' caracteres.',
            ...DisenoComprobante::mensajes(),
            'pie_cotizacion.max' => 'El texto al pie de la cotización no debe pasar de 1000 caracteres.',
            'razon_social.required' => 'Ingresa la razón social.',
            'rubro_codigo.required' => 'Elige el rubro.',
            'logo.image' => 'El logo debe ser una imagen.',
            'logo.mimes' => 'Formatos permitidos: JPG, PNG o WEBP.',
            'logo.max' => 'El logo no debe pesar más de 2 MB.',
        ]);

        $empresa = $request->user()->empresa;

        // detracciones: cada campo solo cambia si el formulario lo envía (una pantalla que aún no conoce la opción
        // no la apaga). Para tenerla encendida hace falta la cuenta del Banco de la Nación: va impresa y en el XML
        // de cada factura con detracción. Se comprueba antes de tocar el logo: si se rechaza, no cambia nada
        if ($request->has('detraccion_activo')) {
            $datos['detraccion_activo'] = $request->boolean('detraccion_activo');
        } else {
            unset($datos['detraccion_activo']);
        }
        if ($request->has('detraccion_cuenta_bn')) {
            $datos['detraccion_cuenta_bn'] = filled($datos['detraccion_cuenta_bn'] ?? null) ? trim((string) $datos['detraccion_cuenta_bn']) : null;
        } else {
            unset($datos['detraccion_cuenta_bn']);
        }
        if (array_key_exists('detraccion_activo', $datos) || array_key_exists('detraccion_cuenta_bn', $datos)) {
            $quedaActiva = $datos['detraccion_activo'] ?? (bool) $empresa->detraccion_activo;
            $quedaCuenta = array_key_exists('detraccion_cuenta_bn', $datos) ? $datos['detraccion_cuenta_bn'] : $empresa->detraccion_cuenta_bn;

            if ($quedaActiva && blank($quedaCuenta)) {
                throw ValidationException::withMessages([
                    'detraccion_cuenta_bn' => 'Para usar detracciones escribe tu cuenta de detracciones del Banco de la Nación.',
                ]);
            }
        }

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
        // retenciones del IGV: igual, solo cambia si el formulario lo envía, y solo se escribe cuando el valor
        // enviado difiere del guardado (guardar la empresa sin tocar el interruptor no toca esa columna)
        if ($request->has('retencion_activo') && $request->boolean('retencion_activo') !== (bool) $empresa->retencion_activo) {
            $datos['retencion_activo'] = $request->boolean('retencion_activo');
        } else {
            unset($datos['retencion_activo']);
        }
        // datos para el contador en compras: igual que las retenciones (solo si se envía y solo si cambia)
        if ($request->has('compras_contable_activo') && $request->boolean('compras_contable_activo') !== (bool) $empresa->compras_contable_activo) {
            $datos['compras_contable_activo'] = $request->boolean('compras_contable_activo');
        } else {
            unset($datos['compras_contable_activo']);
        }
        // n.º de orden de compra del cliente: igual (solo si se envía y solo si cambia)
        if ($request->has('orden_cliente_activo') && $request->boolean('orden_cliente_activo') !== (bool) $empresa->orden_cliente_activo) {
            $datos['orden_cliente_activo'] = $request->boolean('orden_cliente_activo');
        } else {
            unset($datos['orden_cliente_activo']);
        }
        // editar la descripción al vender: igual, solo si el formulario lo envía y cambia
        if ($request->has('descripcion_venta_activo') && $request->boolean('descripcion_venta_activo') !== (bool) $empresa->descripcion_venta_activo) {
            $datos['descripcion_venta_activo'] = $request->boolean('descripcion_venta_activo');
        } else {
            unset($datos['descripcion_venta_activo']);
        }
        // ICBPER (bolsas de plástico): igual, solo si el formulario lo envía y cambia
        if ($request->has('icbper_activo') && $request->boolean('icbper_activo') !== (bool) $empresa->icbper_activo) {
            $datos['icbper_activo'] = $request->boolean('icbper_activo');
        } else {
            unset($datos['icbper_activo']);
        }
        // dato adicional de la venta: el interruptor y su nombre, solo si el formulario los envía. Para tenerlo
        // encendido hace falta el nombre: es la etiqueta que ve el cajero y la que sale impresa
        if ($request->has('dato_extra_activo') || $request->has('dato_extra_nombre')) {
            $activo = $request->has('dato_extra_activo') ? $request->boolean('dato_extra_activo') : (bool) $empresa->dato_extra_activo;
            $nombre = $request->has('dato_extra_nombre') ? DatoExtra::nombre($datos['dato_extra_nombre'] ?? null) : $empresa->dato_extra_nombre;
            if ($activo && blank($nombre)) {
                throw ValidationException::withMessages([
                    'dato_extra_nombre' => 'Escribe cómo se llama el dato (por ejemplo: Placa).',
                ]);
            }
            $datos['dato_extra_activo'] = $activo;
            $datos['dato_extra_nombre'] = $nombre;
        } else {
            unset($datos['dato_extra_activo'], $datos['dato_extra_nombre']);
        }
        // órdenes de compra: el interruptor y el nombre y cargo de quien firma, igual (solo si se envían y solo si
        // cambian). Guardar la empresa sin tocarlos no escribe esas columnas
        if ($request->has('ordenes_compra_activo') && $request->boolean('ordenes_compra_activo') !== (bool) $empresa->ordenes_compra_activo) {
            $datos['ordenes_compra_activo'] = $request->boolean('ordenes_compra_activo');
        } else {
            unset($datos['ordenes_compra_activo']);
        }
        foreach (['orden_firma_nombre', 'orden_firma_cargo'] as $campo) {
            $valor = filled($datos[$campo] ?? null) ? trim((string) $datos[$campo]) : null;
            if ($request->has($campo) && $valor !== $empresa->{$campo}) {
                $datos[$campo] = $valor;
            } else {
                unset($datos[$campo]);
            }
        }
        // imagen de la firma (opcional): se sube y se borra como el logo
        if ($request->hasFile('orden_firma')) {
            $ruta = $request->file('orden_firma')->store('firmas', 'public');
            $this->eliminarFirmaLocal($empresa->orden_firma_url);
            $datos['orden_firma_url'] = Storage::url($ruta);
        } elseif ($request->boolean('orden_firma_eliminar') && $empresa->orden_firma_url) {
            $this->eliminarFirmaLocal($empresa->orden_firma_url);
            $datos['orden_firma_url'] = null;
        }
        unset($datos['orden_firma'], $datos['orden_firma_eliminar']);

        // diseño del PDF: solo cambia si el formulario lo envía; todo en su valor predeterminado se guarda como NULL
        if ($request->has('pdf_config')) {
            $datos['pdf_config'] = DisenoComprobante::paraGuardar($request->input('pdf_config'));
        } else {
            unset($datos['pdf_config']);
        }

        $empresa->update($datos);

        return back()->with('success', 'Datos de la empresa actualizados.');
    }

    /**
     * Comprobante de ejemplo con el diseño que se está eligiendo en la pestaña "Comprobante PDF", antes de
     * guardarlo: en HTML para la vista previa de la pantalla, o en PDF con ?pdf=1. No guarda nada.
     */
    public function previaComprobante(Request $request, ComprobantePdfService $pdf): HttpResponse
    {
        $this->autorizarAdmin($request);

        $validador = Validator::make($request->query(), DisenoComprobante::reglas(''));
        // la vista previa se pide mientras se escribe: un campo a medias (un correo incompleto) no la rompe, se omite
        $diseno = DisenoComprobante::normalizar(Arr::except($request->query(), $validador->errors()->keys()));

        $usuario = $request->user();
        $empresa = $usuario->empresa;
        $sucursal = Sucursal::where('empresa_id', $empresa->id)->where('activo', true)
            ->orderByRaw('id = ? desc', [$usuario->sucursal_id])->first(['id', 'nombre', 'direccion']);

        if ($request->boolean('pdf')) {
            return $pdf->ejemplo($empresa, $diseno, $sucursal)->inline('comprobante-ejemplo.pdf');
        }

        return response()->view('pdf.comprobante-a4', $pdf->datosEjemplo($empresa, $diseno, $sucursal))
            ->header('Cache-Control', 'no-store');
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

    /** Borra la imagen de la firma de las órdenes solo si fue subida a nuestro almacenamiento. */
    private function eliminarFirmaLocal(?string $url): void
    {
        if ($url && str_starts_with($url, '/storage/')) {
            Storage::disk('public')->delete(substr($url, strlen('/storage/')));
        }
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
