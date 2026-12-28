<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ErrorDeNegocio;
use App\Http\Controllers\Controller;
use App\Models\AgenteEmpresa;
use App\Models\AgenteIa;
use App\Models\Auditoria;
use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\GuiaRemision;
use App\Models\Plan;
use App\Models\PseFirma;
use App\Models\Suscripcion;
use App\Models\SuscripcionPago;
use App\Services\DominioTiendaService;
use App\Services\IA\AsistenteIaService;
use App\Services\Pse\ProveedoresPse;
use App\Services\SuscripcionService;
use App\Support\Tienda;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as RespuestaHttp;

/** Panel de la plataforma: todas las empresas, sus planes y su actividad. */
class EmpresaController extends Controller
{
    public function __construct(private readonly SuscripcionService $suscripciones) {}

    public function index(Request $request): Response
    {
        $buscar = trim((string) $request->query('buscar'));
        $estado = $request->query('estado'); // activa | prueba | vencida | inactiva

        $empresas = Empresa::query()
            ->withCount([
                'usuarios as usuarios_activos' => fn ($q) => $q->where('activo', true)->where('es_superadmin', false),
                'sucursales as sucursales_activas' => fn ($q) => $q->where('activo', true),
                // los anulados no cuentan como uso
                'comprobantes as comprobantes_mes' => fn ($q) => $q->where('fecha_emision', '>=', now()->startOfMonth()->toDateString())->where('estado', '!=', 'anulado'),
                // productos registrados (sin los eliminados)
                'productos',
            ])
            ->with([
                'suscripciones' => fn ($q) => $q->with('plan:id,codigo,nombre')->orderByDesc('fecha_fin')->limit(1),
                'rubro:codigo,nombre',
                // para el celular de contacto cuando la tienda en línea no tiene uno
                'sucursales' => fn ($q) => $q->where('activo', true)->whereNotNull('telefono')->where('telefono', '!=', '')->orderBy('nombre')->select(['id', 'empresa_id', 'telefono']),
            ])
            ->when($buscar !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('razon_social', 'ilike', "%{$buscar}%")
                ->orWhere('nombre_comercial', 'ilike', "%{$buscar}%")
                ->orWhere('ruc', 'like', "{$buscar}%")))
            ->when($estado === 'inactiva', fn ($q) => $q->where('activo', false))
            ->orderByDesc('creado_en')
            ->paginate(20)
            ->withQueryString();

        $emitidos = $this->emitidosPorTipo($empresas->getCollection()->pluck('id')->all());

        $empresas->through(function (Empresa $e) use ($emitidos) {
            $resumen = $this->suscripciones->resumen($e);

            return [
                'id' => $e->id,
                'ruc' => $e->ruc,
                'razon_social' => $e->razon_social,
                'nombre_comercial' => $e->nombre_comercial,
                'logo_url' => $e->logo_url,
                'rubro' => $e->rubro?->nombre,
                // celular de contacto: el WhatsApp o teléfono de su tienda en línea y, si no, el de una sucursal
                'telefono' => self::primerTexto($e->tienda_config['whatsapp'] ?? null, $e->tienda_config['telefono'] ?? null, $e->sucursales->first()?->telefono),
                'activo' => (bool) $e->activo,
                'facturacion_electronica' => (bool) $e->facturacion_electronica,
                'entorno_sunat' => $e->entorno_sunat,
                'creado_en' => $e->creado_en?->toDateString(),
                'usuarios' => (int) $e->usuarios_activos,
                'sucursales' => (int) $e->sucursales_activas,
                'comprobantes_mes' => (int) $e->comprobantes_mes,
                'emitidos' => $emitidos[$e->id] ?? self::EMITIDOS_VACIO,
                'productos' => (int) $e->productos_count,
                'suscripcion' => $resumen,
            ];
        });

        // el filtro por estado de suscripcion se calcula en PHP (depende de fechas y gracia)
        if (in_array($estado, ['activa', 'prueba', 'vencida'], true)) {
            $empresas->setCollection($empresas->getCollection()->filter(fn ($e) => match ($estado) {
                'prueba' => $e['suscripcion']['es_prueba'] && $e['suscripcion']['vigente'],
                'activa' => ! $e['suscripcion']['es_prueba'] && $e['suscripcion']['vigente'],
                'vencida' => ! $e['suscripcion']['vigente'],
            })->values());
        }

        return Inertia::render('Admin/Empresas/Index', [
            'empresas' => $empresas,
            'filtros' => ['buscar' => $buscar, 'estado' => $estado],
            'totales' => [
                'empresas' => Empresa::count(),
                'activas' => Empresa::where('activo', true)->count(),
                'registradas_mes' => Empresa::where('creado_en', '>=', now()->startOfMonth())->count(),
                // documentos emitidos por todas las empresas juntas (no solo las de esta página ni las del filtro)
                'emitidos' => $this->emitidosGenerales(),
            ],
        ]);
    }

    /** El primer texto con contenido, ya sin espacios sobrantes; null si ninguno tiene. */
    private static function primerTexto(mixed ...$valores): ?string
    {
        foreach ($valores as $v) {
            if (is_string($v) && trim($v) !== '') {
                return trim($v);
            }
        }

        return null;
    }

    public function show(Empresa $empresa): Response
    {
        $empresa->loadCount([
            'usuarios as usuarios_activos' => fn ($q) => $q->where('activo', true)->where('es_superadmin', false),
            'sucursales as sucursales_activas' => fn ($q) => $q->where('activo', true),
            'productos', 'clientes',
        ]);

        return Inertia::render('Admin/Empresas/Show', [
            'empresa' => [
                'id' => $empresa->id,
                'ruc' => $empresa->ruc,
                'razon_social' => $empresa->razon_social,
                'nombre_comercial' => $empresa->nombre_comercial,
                'rubro' => $empresa->rubro?->nombre,
                'rubro_codigo' => $empresa->rubro_codigo,
                'regimen_tributario' => $empresa->regimen_tributario,
                'activo' => (bool) $empresa->activo,
                'tienda' => [
                    'habilitada' => (bool) $empresa->tienda_habilitada,
                    'publicada' => (bool) $empresa->tienda_publicada,
                    'url' => Tienda::urlDe($empresa),
                ],
                'dominio' => [
                    'habilitado' => (bool) $empresa->tienda_dominio_habilitado,
                    'disponible' => DominioTiendaService::disponible(),
                    'dominio' => $empresa->tienda_dominio,
                    'estado' => $empresa->tienda_dominio_estado,
                ],
                'facturacion_electronica' => (bool) $empresa->facturacion_electronica,
                'entorno_sunat' => $empresa->entorno_sunat,
                'certificado_vence_en' => $empresa->certificado_vence_en?->toDateString(),
                'tiene_certificado' => filled($empresa->certificado_digital),
                // con qué firma sus comprobantes: certificado propio o un PSE (se configura aquí, no lo ve el dueño)
                'firma' => $this->firmaDe($empresa),
                'creado_en' => $empresa->creado_en?->toDateTimeString(),
                'usuarios' => (int) $empresa->usuarios_activos,
                'sucursales' => (int) $empresa->sucursales_activas,
                'productos' => (int) $empresa->productos_count,
                'clientes' => (int) $empresa->clientes_count,
                // los anulados no cuentan como uso
                'comprobantes_mes' => $this->suscripciones->comprobantesDelMes($empresa),
                'comprobantes_total' => Comprobante::where('empresa_id', $empresa->id)->where('estado', '!=', 'anulado')->count(),
                'ultima_venta' => Comprobante::where('empresa_id', $empresa->id)->max('creado_en'),
            ],
            'suscripcion' => $this->suscripciones->resumen($empresa),
            'historial' => Suscripcion::query()
                ->where('empresa_id', $empresa->id)
                ->with('plan:id,codigo,nombre,precio_mensual')
                ->orderByDesc('fecha_fin')
                ->get(['id', 'plan_id', 'fecha_inicio', 'fecha_fin', 'estado', 'es_prueba', 'nota', 'creado_en']),
            'pagos' => $this->suscripciones->pagosDe($empresa),
            'usuarios' => $empresa->usuarios()->where('es_superadmin', false)->with('rol:id,nombre')->orderBy('nombre_completo')
                ->get(['id', 'nombre_completo', 'email', 'rol_id', 'activo', 'email_verificado_en', 'creado_en']),
            'planes' => Plan::where('activo', true)->where('codigo', '!=', 'prueba')->orderBy('orden')
                ->get(['codigo', 'nombre', 'precio_mensual', 'max_sucursales', 'max_usuarios', 'max_comprobantes_mes']),
            'agentes' => $this->agentesDe($empresa),
        ]);
    }

    /** Sin documentos emitidos: [total, este mes] por tipo. */
    private const EMITIDOS_VACIO = [
        'boletas' => [0, 0], 'facturas' => [0, 0], 'notas_venta' => [0, 0], 'notas_credito' => [0, 0], 'guias' => [0, 0],
    ];

    /**
     * Documentos emitidos por cada empresa, por tipo: [total desde el alta, este mes]. Los anulados no cuentan.
     * Dos consultas para toda la página, no una por empresa.
     *
     * @param  list<string>  $empresaIds
     * @return array<string, array<string, array{0: int, 1: int}>>
     */
    private function emitidosPorTipo(array $empresaIds): array
    {
        if ($empresaIds === []) {
            return [];
        }

        $inicioMes = now()->startOfMonth()->toDateString();
        $claves = ['03' => 'boletas', '01' => 'facturas', '00' => 'notas_venta', '07' => 'notas_credito'];
        $emitidos = [];

        $comprobantes = Comprobante::query()
            ->whereIn('empresa_id', $empresaIds)
            ->whereIn('tipo_comprobante_codigo', array_keys($claves))
            ->where('estado', '!=', 'anulado')
            ->groupBy('empresa_id', 'tipo_comprobante_codigo')
            ->selectRaw('empresa_id, tipo_comprobante_codigo as tipo, count(*) as total, count(*) filter (where fecha_emision >= ?) as mes', [$inicioMes])
            ->toBase()->get();

        foreach ($comprobantes as $fila) {
            $emitidos[$fila->empresa_id] ??= self::EMITIDOS_VACIO;
            $emitidos[$fila->empresa_id][$claves[trim((string) $fila->tipo)]] = [(int) $fila->total, (int) $fila->mes];
        }

        $guias = GuiaRemision::query()
            ->whereIn('empresa_id', $empresaIds)
            ->where('estado', '!=', 'anulada')
            ->groupBy('empresa_id')
            ->selectRaw('empresa_id, count(*) as total, count(*) filter (where fecha_emision >= ?) as mes', [$inicioMes])
            ->toBase()->get();

        foreach ($guias as $fila) {
            $emitidos[$fila->empresa_id] ??= self::EMITIDOS_VACIO;
            $emitidos[$fila->empresa_id]['guias'] = [(int) $fila->total, (int) $fila->mes];
        }

        return $emitidos;
    }

    /**
     * Documentos emitidos por toda la plataforma, por tipo: [total, este mes]. Los anulados no cuentan.
     *
     * @return array<string, array{0: int, 1: int}>
     */
    private function emitidosGenerales(): array
    {
        $inicioMes = now()->startOfMonth()->toDateString();
        $claves = ['03' => 'boletas', '01' => 'facturas', '00' => 'notas_venta', '07' => 'notas_credito'];
        $emitidos = self::EMITIDOS_VACIO;

        $comprobantes = Comprobante::query()
            ->whereIn('tipo_comprobante_codigo', array_keys($claves))
            ->where('estado', '!=', 'anulado')
            ->groupBy('tipo_comprobante_codigo')
            ->selectRaw('tipo_comprobante_codigo as tipo, count(*) as total, count(*) filter (where fecha_emision >= ?) as mes', [$inicioMes])
            ->toBase()->get();

        foreach ($comprobantes as $fila) {
            $emitidos[$claves[trim((string) $fila->tipo)]] = [(int) $fila->total, (int) $fila->mes];
        }

        $guias = GuiaRemision::query()
            ->where('estado', '!=', 'anulada')
            ->selectRaw('count(*) as total, count(*) filter (where fecha_emision >= ?) as mes', [$inicioMes])
            ->toBase()->first();
        $emitidos['guias'] = [(int) ($guias->total ?? 0), (int) ($guias->mes ?? 0)];

        return $emitidos;
    }

    /** Modo de firma de la empresa y su situación en el PSE. */
    private function firmaDe(Empresa $empresa): array
    {
        $proveedores = app(ProveedoresPse::class);
        $proveedor = $proveedores->de($proveedores->existe($empresa->pse_proveedor) ? $empresa->pse_proveedor : ProveedoresPse::POR_DEFECTO);

        return [
            'modo' => $empresa->firma_modo ?? 'propio',
            'proveedor' => $proveedor->nombre(),
            'configurado' => $proveedor->configurado(),
            'alta' => $proveedor->datosAlta(),
            'registrada' => filled($empresa->pse_usuario),
            'pse_entorno' => $empresa->pse_entorno,
            'registrado_en' => $empresa->pse_registrado_en?->toDateTimeString(),
            'firmas_mes' => PseFirma::where('empresa_id', $empresa->id)->where('creado_en', '>=', now()->startOfMonth())->count(),
        ];
    }

    /** Agentes de IA de la plataforma con su estado en esta empresa (adicional de pago). */
    private function agentesDe(Empresa $empresa): array
    {
        $asistente = app(AsistenteIaService::class);
        $activaciones = AgenteEmpresa::where('empresa_id', $empresa->id)->get()->keyBy('agente_id');

        return AgenteIa::with('rubro:codigo,nombre')->where('activo', true)->orderBy('nombre')->get()->map(function (AgenteIa $a) use ($empresa, $activaciones, $asistente) {
            $activacion = $activaciones->get($a->id);
            $activo = (bool) $activacion?->activo;

            return [
                'id' => $a->id,
                'nombre' => $a->nombre,
                'tipo' => $a->tipo,
                'rubro' => $a->rubro?->nombre,
                'rubro_codigo' => $a->rubro_codigo,
                'descripcion' => $a->descripcion,
                'activo' => $activo,
                'activado_en' => $activacion?->activado_en?->toDateTimeString(),
                'limite_mensual' => $activacion?->limite_mensual ?: $a->limite_mensual,
                'consultas_mes' => $activo ? $asistente->consultasDelMes($empresa, $a) : 0,
            ];
        })->values()->all();
    }

    /** Activa o quita un agente de IA en la empresa (adicional de pago). */
    public function alternarAgente(Request $request, Empresa $empresa, AgenteIa $agente): RedirectResponse
    {
        $datos = $request->validate(['limite_mensual' => ['nullable', 'integer', 'min:1', 'max:1000000']]);

        $activacion = AgenteEmpresa::firstOrNew(['empresa_id' => $empresa->id, 'agente_id' => $agente->id]);
        $activar = ! ($activacion->exists && $activacion->activo);
        $activacion->fill($activar
            ? ['activo' => true, 'activado_en' => now(), 'desactivado_en' => null, 'limite_mensual' => $datos['limite_mensual'] ?? null]
            : ['activo' => false, 'desactivado_en' => now()])->save();

        Auditoria::registrar($request->user(), $activar ? 'plataforma.ia_agente_activado' : 'plataforma.ia_agente_desactivado', 'empresa', $empresa->id, [
            'empresa' => $empresa->razon_social, 'agente' => $agente->nombre,
        ]);

        return back()->with('success', $activar
            ? "\"{$agente->nombre}\" activado para {$empresa->razon_social}: ".(match ($agente->tipo) {
                AgenteIa::TIPO_DIAGNOSTICO => 'su tienda en línea ya muestra "Diagnóstico con IA".',
                AgenteIa::TIPO_DESCRIPCION => 'ya puede generar descripciones con IA en Tienda en línea → Productos.',
                default => 'ya ve "Asistente" en su menú.',
            })
            : "\"{$agente->nombre}\" desactivado para {$empresa->razon_social}.");
    }

    /** Activa o renueva un plan (tras recibir el pago). */
    public function activarPlan(Request $request, Empresa $empresa): RedirectResponse
    {
        $datos = $request->validate([
            'plan' => ['required', Rule::exists('planes', 'codigo')->where('activo', true)],
            'meses' => ['required', 'integer', 'min:1', 'max:36'],
            'nota' => ['nullable', 'string', 'max:250'],
            'monto' => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'fecha_pago' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:2020-01-01', 'before_or_equal:today'],
            'medio' => ['nullable', 'string', 'max:40'],
        ], [
            'fecha_pago.before_or_equal' => 'La fecha de pago no puede ser futura.',
        ]);

        $plan = Plan::where('codigo', $datos['plan'])->firstOrFail();
        $suscripcion = $this->suscripciones->activar($empresa, $plan, (int) $datos['meses'], $datos['nota'] ?? null, [
            'monto' => $datos['monto'] ?? null,
            'fecha_pago' => $datos['fecha_pago'] ?? null,
            'medio' => filled($datos['medio'] ?? null) ? trim($datos['medio']) : null,
            'usuario_id' => $request->user()->id,
        ]);

        Auditoria::registrar($request->user(), 'plataforma.plan_activado', 'empresa', $empresa->id, [
            'empresa' => $empresa->razon_social,
            'plan' => $plan->codigo,
            'meses' => (int) $datos['meses'],
            'hasta' => $suscripcion->fecha_fin->toDateString(),
            'nota' => $datos['nota'] ?? null,
        ]);

        return back()->with('success', "Plan {$plan->nombre} activo hasta el {$suscripcion->fecha_fin->format('d/m/Y')}.");
    }

    /** Cambia la fecha de vencimiento de la suscripción, p. ej. para que pague siempre el mismo día del mes. */
    public function cambiarVencimiento(Request $request, Empresa $empresa): RedirectResponse
    {
        $datos = $request->validate([
            'fecha_fin' => ['required', 'date_format:Y-m-d', 'after_or_equal:2020-01-01', 'before:'.now()->addYears(4)->toDateString()],
        ], [
            'fecha_fin.required' => 'Elige la nueva fecha de vencimiento.',
            'fecha_fin.before' => 'La fecha es demasiado lejana.',
        ]);

        try {
            ['suscripcion' => $suscripcion, 'anterior' => $anterior] = $this->suscripciones->cambiarVencimiento($empresa, $datos['fecha_fin']);
        } catch (ErrorDeNegocio $e) {
            return back()->with('error', $e->getMessage());
        }

        Auditoria::registrar($request->user(), 'plataforma.vencimiento_cambiado', 'empresa', $empresa->id, [
            'empresa' => $empresa->razon_social,
            'antes' => $anterior,
            'hasta' => $suscripcion->fecha_fin->toDateString(),
        ]);

        return back()->with('success', "Vencimiento cambiado al {$suscripcion->fecha_fin->format('d/m/Y')}.");
    }

    /** Corrige monto, fecha, medio o nota de un pago (los copiados del historial llevan el precio actual del plan). */
    public function actualizarPago(Request $request, Empresa $empresa, SuscripcionPago $pago): RedirectResponse
    {
        abort_unless($pago->empresa_id === $empresa->id, 404);

        $datos = $request->validate([
            'monto' => ['required', 'numeric', 'min:0', 'max:99999'],
            'fecha_pago' => ['required', 'date_format:Y-m-d', 'after_or_equal:2020-01-01', 'before_or_equal:today'],
            'medio' => ['nullable', 'string', 'max:40'],
            'nota' => ['nullable', 'string', 'max:250'],
        ], [
            'fecha_pago.before_or_equal' => 'La fecha de pago no puede ser futura.',
        ]);

        $antes = $pago->only(['monto', 'fecha_pago', 'medio', 'nota']);
        $pago->update([
            'monto' => round((float) $datos['monto'], 2),
            'fecha_pago' => $datos['fecha_pago'],
            'medio' => filled($datos['medio'] ?? null) ? trim($datos['medio']) : null,
            'nota' => filled($datos['nota'] ?? null) ? trim($datos['nota']) : null,
        ]);

        Auditoria::registrar($request->user(), 'plataforma.pago_corregido', 'empresa', $empresa->id, [
            'empresa' => $empresa->razon_social,
            'recibo' => $pago->codigo(),
            'antes' => ['monto' => (float) $antes['monto'], 'fecha_pago' => $antes['fecha_pago']?->toDateString(), 'medio' => $antes['medio'], 'nota' => $antes['nota']],
            'despues' => ['monto' => (float) $pago->monto, 'fecha_pago' => $pago->fecha_pago->toDateString(), 'medio' => $pago->medio, 'nota' => $pago->nota],
        ]);

        return back()->with('success', "Pago N.° {$pago->codigo()} actualizado.");
    }

    /** Recibo del pago en PDF (A4), para imprimir o enviar por WhatsApp. */
    public function reciboPago(Empresa $empresa, SuscripcionPago $pago): RespuestaHttp
    {
        abort_unless($pago->empresa_id === $empresa->id, 404);

        return $this->suscripciones->reciboPdf($pago)
            ->inline("recibo-{$pago->codigo()}.pdf");
    }

    /** Alarga la prueba (o la suscripción vigente) N días, p. ej. mientras el cliente decide. */
    public function extender(Request $request, Empresa $empresa): RedirectResponse
    {
        $datos = $request->validate(['dias' => ['required', 'integer', 'min:1', 'max:90']]);

        $suscripcion = $this->suscripciones->vigente($empresa) ?? $this->suscripciones->ultima($empresa);

        if (! $suscripcion) {
            return back()->with('error', 'La empresa no tiene ninguna suscripción que extender.');
        }

        $base = $suscripcion->fecha_fin->isFuture() ? $suscripcion->fecha_fin : now();
        $suscripcion->update(['estado' => 'activa', 'fecha_fin' => $base->copy()->addDays((int) $datos['dias'])->toDateString()]);

        Auditoria::registrar($request->user(), 'plataforma.suscripcion_extendida', 'empresa', $empresa->id, [
            'empresa' => $empresa->razon_social,
            'dias' => (int) $datos['dias'],
            'hasta' => $suscripcion->fecha_fin->toDateString(),
        ]);

        return back()->with('success', "Suscripción extendida hasta el {$suscripcion->fecha_fin->format('d/m/Y')}.");
    }

    /** Suspende o reactiva el acceso de toda la empresa. */
    /** Activa o quita el adicional "Tienda en línea" de una empresa. */
    public function alternarTienda(Request $request, Empresa $empresa): RedirectResponse
    {
        $empresa->forceFill(['tienda_habilitada' => ! $empresa->tienda_habilitada])->save();

        Auditoria::registrar($request->user(), $empresa->tienda_habilitada ? 'plataforma.tienda_activada' : 'plataforma.tienda_desactivada', 'empresa', $empresa->id, [
            'empresa' => $empresa->razon_social,
        ]);

        return back()->with('success', $empresa->tienda_habilitada
            ? "Tienda en línea activada para {$empresa->razon_social}: ya la ve en su menú."
            : "Tienda en línea desactivada para {$empresa->razon_social}: su tienda dejó de mostrarse.");
    }

    /** Adicional "dominio propio": al quitarlo, el dominio deja de atender (la configuración se conserva). */
    public function alternarDominio(Request $request, Empresa $empresa): RedirectResponse
    {
        $empresa->forceFill(['tienda_dominio_habilitado' => ! $empresa->tienda_dominio_habilitado])->save();

        Auditoria::registrar($request->user(), $empresa->tienda_dominio_habilitado ? 'plataforma.dominio_activado' : 'plataforma.dominio_desactivado', 'empresa', $empresa->id, [
            'empresa' => $empresa->razon_social,
            'dominio' => $empresa->tienda_dominio,
        ]);

        return back()->with('success', $empresa->tienda_dominio_habilitado
            ? "Dominio propio activado para {$empresa->razon_social}: ya puede registrarlo en su tienda."
            : "Dominio propio desactivado para {$empresa->razon_social}: su tienda vuelve a su dirección gratuita.");
    }

    public function alternarActivo(Request $request, Empresa $empresa): RedirectResponse
    {
        if ($empresa->id === $request->user()->empresa_id) {
            return back()->with('error', 'No puedes desactivar tu propia empresa.');
        }

        $empresa->update(['activo' => ! $empresa->activo]);

        Auditoria::registrar($request->user(), $empresa->activo ? 'plataforma.empresa_activada' : 'plataforma.empresa_desactivada', 'empresa', $empresa->id, [
            'empresa' => $empresa->razon_social,
        ]);

        return back()->with('success', $empresa->activo
            ? "{$empresa->razon_social} reactivada."
            : "{$empresa->razon_social} desactivada: sus usuarios ya no pueden entrar.");
    }
}
