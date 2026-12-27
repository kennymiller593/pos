<?php

namespace App\Services;

use App\Exceptions\ErrorDeNegocio;
use App\Models\Auditoria;
use App\Models\Caja;
use App\Models\Cliente;
use App\Models\Comprobante;
use App\Models\Cotizacion;
use App\Models\Usuario;
use App\Support\DisenoComprobante;
use App\Support\Moneda;
use App\Support\NumeroALetras;
use App\Support\OrdenCliente;
use Barryvdh\Snappy\Facades\SnappyPdf;
use Barryvdh\Snappy\PdfWrapper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Cotizaciones: se calculan con las mismas reglas de la venta (precio de lista o mayorista,
 * descuentos, IGV, Nuevo RUS) pero no tocan stock, caja ni SUNAT.
 */
class CotizacionService
{
    public function __construct(
        private readonly VentaService $ventas,
        private readonly TipoCambioService $tipoCambio,
    ) {}

    /**
     * Crea una cotización o reemplaza el contenido de una pendiente.
     *
     * $datos ya validados: cliente_id?, fecha_emision, valida_hasta, tiempo_entrega?, direccion_envio?,
     * es_credito, observaciones?, items[{presentacion_id, cantidad, precio_unitario?, descuento?}],
     * moneda? (PEN por defecto; USD solo si la empresa lo activó: cada item trae su precio en dólares) y
     * tipo_cambio_manual? (referencial, solo si hoy no hay tipo de cambio oficial) y tipo_cambio_visto? (el que
     * mostró la pantalla: si el oficial de hoy es otro, se rechaza para que se revisen los precios).
     * orden_compra_cliente? (solo empresas con la opción): si la clave viene, se guarda (null = sin número); si no
     * viene, la columna no se toca.
     *
     * @throws ErrorDeNegocio
     */
    public function guardar(Usuario $usuario, string $sucursalId, array $datos, ?Cotizacion $cotizacion = null): Cotizacion
    {
        $empresaId = $usuario->empresa_id;

        if ($cotizacion && $cotizacion->estado !== 'pendiente') {
            throw new ErrorDeNegocio('Solo se puede editar una cotización pendiente. Duplícala para hacer una nueva.');
        }

        $cliente = null;
        if (filled($datos['cliente_id'] ?? null)) {
            $cliente = Cliente::where('empresa_id', $empresaId)->find($datos['cliente_id']);
            if (! $cliente) {
                throw new ErrorDeNegocio('El cliente elegido no existe.');
            }
        }

        // moneda: soles salvo que la empresa cotice en dólares. El tipo de cambio de la cotización es solo
        // referencial (el del día en que se guardó): al vender se toma de nuevo el del día de la venta
        // (si al editar no llega la moneda, se conserva la que ya tenía: sus precios están en esa moneda)
        $moneda = Moneda::normalizar($datos['moneda'] ?? $cotizacion?->moneda);
        $tipoCambio = 1.0;

        if ($moneda === Moneda::USD) {
            if (! $usuario->empresa->moneda_usd_activo) {
                throw new ErrorDeNegocio('Tu empresa no tiene activada la venta en dólares. Actívala en Empresa o cotiza en soles.');
            }

            $manual = filled($datos['tipo_cambio_manual'] ?? null) ? (float) $datos['tipo_cambio_manual'] : null;
            $visto = filled($datos['tipo_cambio_visto'] ?? null) ? (float) $datos['tipo_cambio_visto'] : null;
            // (se consulta aquí, antes de la transacción que guarda la cotización)
            $oficial = $this->tipoCambio->delDia();
            // los precios en dólares se calcularon con el tipo de cambio que mostró la pantalla: si el de hoy ya es otro, se avisa
            if ($oficial !== null) {
                $this->tipoCambio->exigirElVisto($oficial, $visto);
            }
            $tipoCambio = $oficial
                ?? ($manual !== null && $manual >= TipoCambioService::MINIMO && $manual <= TipoCambioService::MAXIMO ? round($manual, 4) : null)
                // sin oficial ni manual se conserva el que ya tenía; 1 = sin tipo de cambio referencial
                ?? ($cotizacion && $cotizacion->monedaCodigo() === Moneda::USD ? (float) $cotizacion->tipo_cambio : 1.0);
        }

        [$lineas, $totales] = $this->ventas->calcularLineas($empresaId, $datos['items'], $usuario->empresa->esRus(), $moneda, $tipoCambio);

        return DB::transaction(function () use ($usuario, $empresaId, $sucursalId, $datos, $cotizacion, $cliente, $lineas, $totales, $moneda, $tipoCambio) {
            $cabecera = [
                'cliente_id' => $cliente?->id,
                'moneda' => $moneda,
                'tipo_cambio' => $tipoCambio,
                'fecha_emision' => $datos['fecha_emision'],
                'valida_hasta' => $datos['valida_hasta'],
                'tiempo_entrega' => $datos['tiempo_entrega'] ?? null,
                'direccion_envio' => $datos['direccion_envio'] ?? null,
                'es_credito' => (bool) ($datos['es_credito'] ?? false),
                'observaciones' => $datos['observaciones'] ?? null,
                // n.º de orden de compra del cliente: la columna solo se escribe si la clave vino (la pone el
                // controlador en empresas con la opción; null = sin número)
                ...(array_key_exists('orden_compra_cliente', $datos) ? ['orden_compra_cliente' => OrdenCliente::normalizar($datos['orden_compra_cliente'])] : []),
                'cliente_tipo_doc' => $cliente?->tipo_documento_codigo,
                'cliente_numero_doc' => $cliente?->numero_documento,
                'cliente_nombre' => $cliente?->nombre,
                'cliente_direccion' => $cliente?->direccion,
                'total_gravado' => round($totales['gravado'], 2),
                'total_exonerado' => round($totales['exonerado'], 2),
                'total_inafecto' => round($totales['inafecto'], 2),
                'total_igv' => round($totales['igv'], 2),
                'total_descuentos' => round($totales['descuentos'], 2),
                'total' => round($totales['total'], 2),
            ];

            if ($cotizacion) {
                $cotizacion->update($cabecera);
                $cotizacion->detalles()->delete();
            } else {
                // el correlativo es por empresa: dos usuarios cotizando a la vez se serializan aqui
                DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ["cotizaciones:{$empresaId}"]);
                $numero = (int) Cotizacion::where('empresa_id', $empresaId)->max('numero') + 1;

                $cotizacion = Cotizacion::create([
                    ...$cabecera,
                    'empresa_id' => $empresaId,
                    'sucursal_id' => $sucursalId,
                    'usuario_id' => $usuario->id,
                    'numero' => $numero,
                    'estado' => 'pendiente',
                ]);
            }

            foreach ($lineas as $orden => $linea) {
                $producto = $linea['producto'];
                $presentacion = $linea['presentacion'];

                $cotizacion->detalles()->create([
                    'empresa_id' => $empresaId,
                    'producto_id' => $producto->id,
                    'presentacion_id' => $presentacion->id,
                    'orden' => $orden,
                    'descripcion' => $presentacion->descripcionConProducto($producto->nombre),
                    'unidad_codigo' => trim((string) $presentacion->unidad_codigo) ?: $producto->unidad_base_codigo,
                    'tipo_afectacion_codigo' => $linea['afectacion'],
                    'cantidad' => $linea['cantidad'],
                    'valor_unitario' => $linea['valor_unitario'],
                    'precio_unitario' => $linea['precio_unitario'],
                    'descuento' => $linea['descuento'],
                    'igv' => $linea['igv'],
                    'total' => $linea['total'],
                ]);
            }

            return $cotizacion;
        });
    }

    /** @throws ErrorDeNegocio */
    public function anular(Cotizacion $cotizacion, Usuario $usuario): void
    {
        if ($cotizacion->estado !== 'pendiente') {
            throw new ErrorDeNegocio($cotizacion->estado === 'convertida'
                ? 'Esta cotización ya se convirtió en venta: si hubo un error, anula el comprobante.'
                : 'La cotización ya está anulada.');
        }

        $cotizacion->update(['estado' => 'anulada', 'anulada_en' => now(), 'anulada_por' => $usuario->id]);

        Auditoria::registrar($usuario, 'cotizacion.anulada', 'cotizacion', $cotizacion->id, ['cotizacion' => $cotizacion->codigo()]);
    }

    /**
     * Cotización que el POS puede cargar en el carrito: de la empresa y aún pendiente.
     * Vencida también se carga, pero ya sin respetar los precios cotizados.
     */
    public function paraVender(string $empresaId, ?string $id): ?Cotizacion
    {
        if (! $id || ! Str::isUuid($id)) {
            return null;
        }

        return Cotizacion::query()
            ->where('empresa_id', $empresaId)
            ->where('estado', 'pendiente')
            ->with(['detalles', 'cliente'])
            ->find($id);
    }

    /** Precio cotizado por presentación, solo mientras la cotización sigue vigente. */
    public function preciosVigentes(?Cotizacion $cotizacion): array
    {
        if (! $cotizacion || $cotizacion->estaVencida()) {
            return [];
        }

        return $cotizacion->detalles
            ->mapWithKeys(fn ($d) => [$d->presentacion_id => (float) $d->precio_unitario])
            ->all();
    }

    /** Deja la cotización enlazada a la venta que la atendió. */
    public function marcarConvertida(Cotizacion $cotizacion, Comprobante $comprobante): void
    {
        Cotizacion::whereKey($cotizacion->id)
            ->where('estado', 'pendiente')
            ->update(['estado' => 'convertida', 'comprobante_id' => $comprobante->id, 'actualizado_en' => now()]);
    }

    /** PDF en A4 para descargar, compartir por enlace o adjuntar al correo. */
    public function pdf(Cotizacion $cotizacion): PdfWrapper
    {
        $cotizacion->loadMissing(['empresa', 'detalles', 'sucursal:id,nombre,direccion', 'usuario:id,nombre_completo']);
        // diseño elegido por la empresa en Empresa → Comprobante PDF (el mismo de sus boletas y facturas)
        $diseno = $cotizacion->empresa->disenoPdf();
        if ($diseno['mostrar_codigo']) {
            $cotizacion->loadMissing('detalles.producto:id,codigo_interno');
        }

        return SnappyPdf::loadView('pdf.cotizacion', [
            'diseno' => $diseno,
            'cotizacion' => $cotizacion,
            'empresa' => $cotizacion->empresa,
            'logo' => $cotizacion->empresa->logoParaPdf(),
            'letras' => NumeroALetras::enMoneda((float) $cotizacion->total, $cotizacion->monedaCodigo()),
            // moneda del documento para la plantilla: código, símbolo (S/ o US$) y tipo de cambio referencial
            'moneda' => $cotizacion->monedaCodigo(),
            'simbolo' => Moneda::simbolo($cotizacion->moneda),
            'tipoCambio' => (float) $cotizacion->tipo_cambio,
        ])
            ->setOption('page-size', 'A4')
            ->setOptions(DisenoComprobante::opcionesHoja($diseno))
            ->setOption('encoding', 'utf-8');
    }

    /** Ancho del papel de la ticketera: el de la primera caja activa de la sucursal de la cotización (80 mm por defecto). */
    public function anchoTicket(Cotizacion $cotizacion): int
    {
        $ancho = (int) Caja::query()
            ->where('sucursal_id', $cotizacion->sucursal_id)
            ->where('activo', true)
            ->orderBy('nombre')
            ->value('ancho_ticket');

        return $ancho === 58 ? 58 : 80;
    }

    /** Datos que recibe la plantilla del ticket (la misma para el PDF y para la impresión directa en HTML). */
    public function datosTicket(Cotizacion $cotizacion, int $ancho): array
    {
        $cotizacion->loadMissing(['empresa', 'detalles', 'sucursal:id,nombre,direccion', 'usuario:id,nombre_completo']);

        return [
            'cotizacion' => $cotizacion,
            'empresa' => $cotizacion->empresa,
            'logo' => $cotizacion->empresa->logoParaTicket(),
            'ancho' => $ancho,
            'letras' => NumeroALetras::enMoneda((float) $cotizacion->total, $cotizacion->monedaCodigo()),
            'moneda' => $cotizacion->monedaCodigo(),
            'simbolo' => Moneda::simbolo($cotizacion->moneda),
            'tipoCambio' => (float) $cotizacion->tipo_cambio,
        ];
    }

    /** La cotización en formato de ticket térmico (58 u 80 mm), con el alto del papel calculado según su contenido. */
    public function ticket(Cotizacion $cotizacion, int $ancho): PdfWrapper
    {
        $datos = $this->datosTicket($cotizacion, $ancho);
        $alto = $this->altoTicket($cotizacion, $ancho, (bool) $datos['logo'], (string) $datos['letras']);

        return SnappyPdf::loadView('pdf.cotizacion-ticket', $datos)
            ->setOptions($cotizacion->empresa->papelTicketPdf($ancho))
            ->setOption('page-height', "{$alto}mm")
            ->setOption('encoding', 'utf-8');
    }

    /**
     * Alto del papel (mm) para que el ticket salga en una sola página: la térmica corta al final, y si el
     * contenido no cabe wkhtmltopdf saca una segunda página y el ticket sale partido. Cada texto se cuenta
     * por los renglones que ocupa en el ancho del rollo (letra de ancho fijo).
     */
    private function altoTicket(Cotizacion $cotizacion, int $ancho, bool $conLogo, string $letras): int
    {
        // caracteres por renglón a todo el ancho y en la columna de descripción; alto de un renglón
        [$porRenglon, $porDescripcion, $renglon] = $ancho === 58 ? [32, 14, 3.1] : [42, 19, 3.4];

        $renglones = fn (?string $texto, int $caben): int => collect(preg_split('/\R/', trim((string) $texto)))
            ->sum(fn (string $linea) => max(1, (int) ceil(mb_strlen($linea) / $caben)));

        $empresa = $cotizacion->empresa;
        $alto = 0.0;

        // encabezado: logo, nombre comercial, razón social, RUC, dirección, "COTIZACIÓN" y su código
        $alto += ($renglones($empresa->nombre_comercial ?? $empresa->razon_social, $porRenglon - 6)
            + $renglones($empresa->razon_social, $porRenglon) + 1
            + ($cotizacion->sucursal?->direccion ? $renglones($cotizacion->sucursal->direccion, $porRenglon) : 0)
            + 2) * $renglon + 3;
        $alto += $cotizacion->estado === 'anulada' ? 10 : 0;

        // datos: fecha, validez, vendedor y condición, más lo que tenga de cliente y entrega
        $alto += 4 + ($renglones('Vendedor: '.$cotizacion->usuario?->nombre_completo, $porRenglon) + 3) * $renglon;
        if ($cotizacion->cliente_nombre) {
            $alto += ($renglones('Cliente: '.$cotizacion->cliente_nombre, $porRenglon) + ($cotizacion->cliente_numero_doc ? 1 : 0)) * $renglon;
        }
        if ($cotizacion->tiempo_entrega) {
            $alto += $renglones('Entrega: '.$cotizacion->tiempo_entrega, $porRenglon) * $renglon;
        }
        if ($cotizacion->direccion_envio) {
            $alto += $renglones('Entregar en: '.$cotizacion->direccion_envio, $porRenglon) * $renglon;
        }

        // productos: la descripción puede ocupar varios renglones (los servicios suelen tener nombres largos)
        $alto += 4;
        foreach ($cotizacion->detalles as $detalle) {
            $alto += $renglones($detalle->descripcion, $porDescripcion) * $renglon + 0.9;
            $alto += (float) $detalle->descuento > 0 ? $renglon + 0.9 : 0;
        }

        // totales, importe en letras y moneda
        $alto += 4 + $renglon * (
            ((float) $cotizacion->total_descuentos > 0 ? 1 : 0)
            + ((float) $cotizacion->total_gravado > 0 ? 2 : 0)
            + ((float) $cotizacion->total_exonerado > 0 ? 1 : 0)
            + ((float) $cotizacion->total_inafecto > 0 ? 1 : 0)
        ) + 5 + $renglones('SON: '.$letras, $porRenglon) * $renglon + 2;
        $alto += $cotizacion->monedaCodigo() === 'USD' ? 2 * $renglon + 2 : 0;

        // observaciones y cuentas para el pago
        foreach ([$cotizacion->observaciones, $empresa->cuentas_bancarias] as $texto) {
            if (filled($texto)) {
                $alto += 4 + ($renglones($texto, $porRenglon) + 1) * $renglon + 1;
            }
        }

        // pie: la leyenda ocupa tres o cuatro renglones
        $alto += 4 * $renglon + 4;

        // el conteo por renglones se calibró contra renders reales (wkhtmltopdf dibuja la letra más pequeña de lo
        // que dicen sus píxeles); el logo y la holgura para el corte van aparte, en milímetros reales
        $alto = $alto * 0.66 + 16 + ($conLogo ? $empresa->altoLogoTicket($ancho) + 2 : 0);

        // siempre más alto que ancho: una página más ancha que alta Chrome la imprime en horizontal
        return (int) max(ceil($alto), $ancho + 5);
    }
}
