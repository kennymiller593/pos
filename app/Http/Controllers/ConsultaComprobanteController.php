<?php

namespace App\Http\Controllers;

use App\Models\Comprobante;
use App\Models\Empresa;
use App\Models\Plan;
use App\Services\SuscripcionService;
use App\Support\Moneda;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Consulta pública de comprobantes electrónicos (/consulta): quien recibió una boleta, factura o nota de crédito
 * la busca con sus datos y descarga el PDF, el XML y el CDR, sin tener cuenta.
 *
 * Solo responde cuando coinciden TODOS los datos (RUC del emisor, tipo, serie, número, fecha y total): así no
 * sirve para adivinar comprobantes ajenos. Cualquier dato que no coincida da el mismo "no encontrado".
 */
class ConsultaComprobanteController extends Controller
{
    private const TIPOS = ['01' => 'Factura electrónica', '03' => 'Boleta de venta electrónica', '07' => 'Nota de crédito electrónica'];

    /** Minutos que valen los enlaces de descarga que entrega la consulta. */
    private const MINUTOS_ENLACE = 30;

    public function ver(): Response
    {
        return $this->pagina();
    }

    public function buscar(Request $request): Response
    {
        $datos = $request->validate([
            'ruc' => ['required', 'digits:11'],
            'tipo' => ['required', 'in:'.implode(',', array_keys(self::TIPOS))],
            'serie' => ['required', 'string', 'regex:/^[A-Za-z0-9]{4}$/'],
            'numero' => ['required', 'integer', 'min:1', 'max:99999999'],
            'fecha' => ['required', 'date_format:Y-m-d'],
            'total' => ['required', 'numeric', 'min:0', 'max:999999999'],
        ], [
            'ruc.required' => 'Escribe el RUC del negocio que emitió el comprobante.',
            'ruc.digits' => 'El RUC tiene 11 números.',
            'serie.required' => 'Escribe la serie (por ejemplo F001).',
            'serie.regex' => 'La serie tiene 4 letras o números (por ejemplo F001).',
            'numero.required' => 'Escribe el número del comprobante.',
            'numero.integer' => 'El número lleva solo dígitos.',
            'numero.min' => 'El número lleva solo dígitos.',
            'numero.max' => 'El número lleva solo dígitos.',
            'fecha.required' => 'Elige la fecha de emisión.',
            'fecha.date_format' => 'Elige la fecha de emisión.',
            'total.required' => 'Escribe el importe total.',
            'total.numeric' => 'El importe total es un número (por ejemplo 320.00).',
            'total.min' => 'El importe total es un número (por ejemplo 320.00).',
            'total.max' => 'El importe total es un número (por ejemplo 320.00).',
        ]);

        $comprobante = $this->encontrar($datos);

        return $this->pagina($comprobante ? $this->resultado($comprobante) : null, $comprobante === null);
    }

    /** XML firmado o CDR de un comprobante, con el enlace firmado que entregó la consulta. */
    public function archivo(Comprobante $comprobante, string $archivo)
    {
        abort_unless(isset(self::TIPOS[trim((string) $comprobante->tipo_comprobante_codigo)]), 404);

        $ruta = $comprobante->sunat?->{$archivo === 'cdr' ? 'cdr_url' : 'xml_url'};
        abort_unless($ruta && Storage::exists($ruta), 404);

        return Storage::download($ruta, basename($ruta));
    }

    private function pagina(?array $resultado = null, bool $noEncontrado = false): Response
    {
        return Inertia::render('Consulta/Comprobante', [
            'tipos' => collect(self::TIPOS)->map(fn ($nombre, $codigo) => ['codigo' => $codigo, 'nombre' => $nombre])->values(),
            'resultado' => $resultado,
            'noEncontrado' => $noEncontrado,
            // los planes del sistema, al pie: quien consulta su comprobante suele tener también un negocio
            'planes' => Plan::paraElPublico(),
            'diasPrueba' => SuscripcionService::DIAS_PRUEBA,
        ]);
    }

    /**
     * El comprobante que coincide con todos los datos, o null. De empresas con facturación electrónica, también las
     * que están en SUNAT Beta (las demos se muestran igual que las de producción, a pedido del dueño del sistema).
     */
    private function encontrar(array $datos): ?Comprobante
    {
        $empresa = Empresa::where('ruc', $datos['ruc'])->where('activo', true)
            ->where('facturacion_electronica', true)->first(['id']);
        if (! $empresa) {
            return null;
        }

        $comprobante = Comprobante::where('empresa_id', $empresa->id)
            ->where('tipo_comprobante_codigo', $datos['tipo'])
            ->where('serie', strtoupper($datos['serie']))
            ->where('correlativo', (int) $datos['numero'])
            ->whereDate('fecha_emision', $datos['fecha'])
            ->with(['empresa:id,ruc,razon_social,nombre_comercial', 'sunat:comprobante_id,estado,xml_url,cdr_url'])
            ->first();

        // el total, al céntimo
        return $comprobante && abs((float) $comprobante->total - (float) $datos['total']) < 0.005 ? $comprobante : null;
    }

    private function resultado(Comprobante $comprobante): array
    {
        $sunat = $comprobante->sunat;
        $vence = now()->addMinutes(self::MINUTOS_ENLACE);
        $enlace = fn (string $archivo) => URL::temporarySignedRoute('consulta.archivo', $vence, ['comprobante' => $comprobante->id, 'archivo' => $archivo]);
        $existe = fn (?string $ruta) => filled($ruta) && Storage::exists($ruta);

        [$estado, $tono] = match (true) {
            $comprobante->estado === 'anulado' || $sunat?->estado === 'baja' => ['Anulado', 'rojo'],
            $sunat?->estado === 'rechazado' => ['Rechazado por SUNAT · sin validez tributaria', 'rojo'],
            $sunat?->estado === 'aceptado' => ['Aceptado por SUNAT', 'verde'],
            default => ['Emitido · pendiente de confirmación de SUNAT', 'ambar'],
        };

        return [
            'emisor' => $comprobante->empresa->nombre_comercial ?: $comprobante->empresa->razon_social,
            'razon_social' => $comprobante->empresa->razon_social,
            'ruc' => $comprobante->empresa->ruc,
            'tipo' => self::TIPOS[trim((string) $comprobante->tipo_comprobante_codigo)],
            'numero' => "{$comprobante->serie}-".str_pad((string) $comprobante->correlativo, 6, '0', STR_PAD_LEFT),
            'fecha' => $comprobante->fecha_emision->format('d/m/Y'),
            'cliente' => $comprobante->cliente_nombre,
            'cliente_doc' => $comprobante->cliente_numero_doc,
            'total' => Moneda::simbolo($comprobante->moneda).' '.number_format((float) $comprobante->total, 2),
            'estado' => $estado,
            'tono' => $tono,
            'pdf' => URL::temporarySignedRoute('comprobantes.publico', $vence, ['comprobante' => $comprobante->id]),
            'xml' => $existe($sunat?->xml_url) ? $enlace('xml') : null,
            'cdr' => $existe($sunat?->cdr_url) ? $enlace('cdr') : null,
            'minutos' => self::MINUTOS_ENLACE,
        ];
    }
}
