<?php

namespace App\Services;

use App\Models\Comprobante;
use App\Models\ComprobanteDetalle;
use App\Models\Empresa;
use App\Models\MedioPago;
use App\Models\Pago;
use App\Models\Producto;
use App\Models\Sucursal;
use App\Support\Detracciones;
use App\Support\DisenoComprobante;
use App\Support\Moneda;
use App\Support\NumeroALetras;
use App\Support\Retenciones;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Barryvdh\Snappy\Facades\SnappyPdf;
use Barryvdh\Snappy\PdfWrapper;

/**
 * Representación impresa en A4 de un comprobante (la usan la descarga desde
 * Comprobantes y el envío por correo) y su QR reglamentario.
 */
class ComprobantePdfService
{
    /**
     * Representación impresa en hoja A4 (o A5: la misma plantilla reducida)
     * lista para ->inline(), ->download() u ->output().
     */
    public function a4(Comprobante $comprobante, string $hoja = 'A4'): PdfWrapper
    {
        $comprobante->loadMissing([
            'empresa',
            'detalles:id,comprobante_id,producto_id,descripcion,unidad_codigo,cantidad,precio_unitario,descuento,total',
            'detalles.series',
            'pagos.medioPago:codigo,nombre',
            'sucursal:id,nombre,direccion',
            'comprobanteRef:id,serie,correlativo,tipo_comprobante_codigo',
            'sunat:comprobante_id,estado',
            'cuentaPorCobrar.cobros.medioPago:codigo,nombre',
        ]);

        $diseno = $comprobante->empresa->disenoPdf();
        // la columna "Código" es opcional: el código del producto solo se consulta si la empresa la pidió
        if ($diseno['mostrar_codigo']) {
            $comprobante->detalles->loadMissing('producto:id,codigo_interno');
        }

        return $this->enHoja(SnappyPdf::loadView('pdf.comprobante-a4', $this->datos($comprobante, $diseno)), $hoja, $diseno);
    }

    /**
     * Comprobante de ejemplo con el diseño que se está eligiendo en Empresa → Comprobante PDF, antes de
     * guardarlo: una factura inventada con los datos y el logo de la empresa. No toca la base de datos.
     * Devuelve los datos de la plantilla; "previa" hace que el HTML lleve los márgenes de la hoja.
     */
    public function datosEjemplo(Empresa $empresa, array $diseno, ?Sucursal $sucursal = null): array
    {
        $linea = function (string $codigo, string $descripcion, float $cantidad, float $precio, string $unidad = 'NIU') {
            $detalle = (new ComprobanteDetalle)->forceFill([
                'descripcion' => $descripcion, 'unidad_codigo' => $unidad, 'cantidad' => $cantidad,
                'precio_unitario' => $precio, 'descuento' => 0, 'total' => round($cantidad * $precio, 2),
            ]);
            $detalle->setRelation('series', collect());
            $detalle->setRelation('producto', (new Producto)->forceFill(['codigo_interno' => $codigo]));

            return $detalle;
        };
        $detalles = collect([
            $linea('P0001', 'Producto de ejemplo, presentación grande', 1, 210.00),
            $linea('P0002', 'Producto de ejemplo, presentación chica', 2, 45.00),
            $linea('P0003', 'Servicio de ejemplo', 1, 20.00, 'ZZ'),
        ]);
        $total = (float) $detalles->sum('total');
        $gravado = round($total / 1.18, 2);

        $comprobante = (new Comprobante)->forceFill([
            'tipo_comprobante_codigo' => '01', 'serie' => 'F001', 'correlativo' => 123,
            'fecha_emision' => now()->toDateString(), 'hora_emision' => now()->format('H:i:s'), 'moneda' => 'PEN',
            'cliente_tipo_doc' => '6', 'cliente_numero_doc' => '20123456789', 'cliente_nombre' => 'CLIENTE DE EJEMPLO S.A.C.',
            'cliente_direccion' => 'Av. Principal 123, Lima',
            'total_gravado' => $gravado, 'total_exonerado' => 0, 'total_inafecto' => 0, 'total_descuentos' => 0,
            'total_igv' => round($total - $gravado, 2), 'total' => $total, 'es_credito' => false, 'estado' => 'emitido',
        ]);
        $pago = (new Pago)->forceFill(['medio_pago_codigo' => 'EFE', 'monto' => $total]);
        $pago->setRelation('medioPago', (new MedioPago)->forceFill(['codigo' => 'EFE', 'nombre' => 'Efectivo']));
        $comprobante->setRelation('empresa', $empresa);
        $comprobante->setRelation('detalles', $detalles);
        $comprobante->setRelation('pagos', collect([$pago]));
        $comprobante->setRelation('sucursal', $sucursal);
        $comprobante->setRelation('comprobanteRef', null);
        $comprobante->setRelation('sunat', null);
        $comprobante->setRelation('cuentaPorCobrar', null);

        return $this->datos($comprobante, $diseno) + ['previa' => true];
    }

    /** El ejemplo de datosEjemplo() ya como PDF, para verlo tal como saldrá impreso. */
    public function ejemplo(Empresa $empresa, array $diseno, ?Sucursal $sucursal = null): PdfWrapper
    {
        return $this->enHoja(SnappyPdf::loadView('pdf.comprobante-a4', ['previa' => false] + $this->datosEjemplo($empresa, $diseno, $sucursal)), 'A4', $diseno);
    }

    /** Datos de la plantilla A4 para un comprobante con sus relaciones ya cargadas. */
    private function datos(Comprobante $comprobante, array $diseno): array
    {
        $empresa = $comprobante->empresa;

        return [
            'comprobante' => $comprobante,
            'empresa' => $empresa,
            'numero' => "{$comprobante->serie}-".str_pad((string) $comprobante->correlativo, 6, '0', STR_PAD_LEFT),
            'logo' => $empresa->logoParaPdf(),
            'qr' => $this->qr($comprobante, $empresa),
            'hash' => $comprobante->hash_cpe,
            'letras' => NumeroALetras::enMoneda((float) $comprobante->total, $comprobante->monedaCodigo()),
            // moneda del comprobante para la plantilla: código y símbolo (S/ o US$)
            'moneda' => $comprobante->monedaCodigo(),
            'simbolo' => Moneda::simbolo($comprobante->moneda),
            'motivoNota' => NotaCreditoService::MOTIVOS[trim((string) $comprobante->motivo_nota)] ?? null,
            // venta fiada con abono en el momento: lo pagado a cuenta y el saldo
            'abono' => $comprobante->cuentaPorCobrar?->abonoInicial(),
            // factura sujeta a detracción: datos del bloque "Información de la detracción" y el neto a pagar; null si no lleva
            'detraccion' => $this->detraccion($comprobante),
            // factura con retención del IGV: datos del bloque "Información de la retención" y el neto a pagar; null si no lleva
            'retencion' => $this->retencion($comprobante),
            // diseño elegido por la empresa (plantilla, color, frase, teléfono, correo, código, pie)
            'diseno' => $diseno,
        ];
    }

    /**
     * Tamaño de hoja y márgenes: A4, o A5 con la misma plantilla reducida. Del diseño de la empresa salen el
     * tamaño de letra (amplía la hoja entera) y los márgenes; en A5 los márgenes se reducen en la misma proporción.
     */
    private function enHoja(PdfWrapper $pdf, string $hoja, array $diseno): PdfWrapper
    {
        $a5 = $hoja === 'A5';
        $superior = (int) $diseno['margen_superior'];
        $lateral = (int) $diseno['margen_lateral'];
        if ($a5) {
            // los de siempre en A5 son 8 y 8 (para 12 y 14 en A4)
            $superior = max(2, (int) round($superior * 8 / 12));
            $lateral = max(2, (int) round($lateral * 8 / 14));
        }

        return $pdf
            ->setOption('page-size', $a5 ? 'A5' : 'A4')
            // en A5 la plantilla A4 entra reducida al 70 %
            ->setOption('zoom', round(($a5 ? 0.7 : 1) * DisenoComprobante::ampliacion($diseno), 3))
            ->setOption('margin-top', (string) $superior)
            ->setOption('margin-bottom', (string) $superior)
            ->setOption('margin-left', (string) $lateral)
            ->setOption('margin-right', (string) $lateral)
            ->setOption('encoding', 'utf-8');
    }

    /**
     * Datos de la detracción para la representación impresa (A4 y ticket), o null si el comprobante no la lleva.
     * "monto" va en soles y sin decimales (lo que el cliente deposita en el Banco de la Nación); "neto" es lo que
     * paga al negocio, en la moneda del documento.
     *
     * @return array{leyenda: string, codigo: string, nombre: string, porcentaje: float, monto: float, monto_moneda: float, cuenta: ?string, medio_pago: string, neto: float, constancia: ?string, fecha_pago: ?string}|null
     */
    public function detraccion(Comprobante $comprobante): ?array
    {
        if (! $comprobante->tieneDetraccion()) {
            return null;
        }

        $medio = trim((string) $comprobante->detraccion_medio_pago) ?: Detracciones::MEDIO_PAGO;

        return [
            'leyenda' => Detracciones::LEYENDA_IMPRESA,
            'codigo' => trim((string) $comprobante->detraccion_codigo),
            // "019 Arrendamiento de bienes muebles"
            'nombre' => Detracciones::etiqueta($comprobante->detraccion_codigo),
            'porcentaje' => (float) $comprobante->detraccion_porcentaje,
            'monto' => (float) $comprobante->detraccion_monto,
            'monto_moneda' => (float) $comprobante->detraccion_monto_moneda,
            'cuenta' => $comprobante->detraccion_cuenta,
            // "001 Depósito en cuenta"
            'medio_pago' => $medio === Detracciones::MEDIO_PAGO ? $medio.' '.Detracciones::MEDIO_PAGO_NOMBRE : $medio,
            'neto' => $comprobante->totalACobrar(),
            'constancia' => $comprobante->detraccion_constancia,
            'fecha_pago' => $comprobante->detraccion_fecha_pago?->format('d/m/Y'),
        ];
    }

    /**
     * Datos de la retención del IGV para la representación impresa (A4 y ticket), o null si el comprobante no la
     * lleva. Todos los importes van en la moneda del documento; "neto" es lo que el cliente paga al negocio.
     *
     * @return array{leyenda: string, porcentaje: float, base: float, monto: float, neto: float, comprobante: ?string, fecha: ?string}|null
     */
    public function retencion(Comprobante $comprobante): ?array
    {
        if (! $comprobante->tieneRetencion()) {
            return null;
        }

        return [
            'leyenda' => Retenciones::LEYENDA_IMPRESA,
            'porcentaje' => (float) $comprobante->retencion_porcentaje,
            'base' => $comprobante->retencionBase(),
            'monto' => (float) $comprobante->retencion_monto,
            'neto' => $comprobante->totalACobrar(),
            'comprobante' => $comprobante->retencion_comprobante,
            'fecha' => $comprobante->retencion_fecha?->format('d/m/Y'),
        ];
    }

    /**
     * QR reglamentario de la representación impresa (solo comprobantes electrónicos):
     * RUC | tipo | serie | correlativo | IGV | total | fecha | doc. cliente | hash.
     */
    public function qr(Comprobante $comprobante, Empresa $empresa): ?string
    {
        if (! in_array($comprobante->tipo_comprobante_codigo, ['01', '03', '07'], true)) {
            return null;
        }

        $contenido = implode('|', [
            $empresa->ruc,
            $comprobante->tipo_comprobante_codigo,
            $comprobante->serie,
            $comprobante->correlativo,
            number_format((float) $comprobante->total_igv, 2, '.', ''),
            number_format((float) $comprobante->total, 2, '.', ''),
            $comprobante->fecha_emision->format('Y-m-d'),
            trim((string) $comprobante->cliente_tipo_doc) ?: '0',
            $comprobante->cliente_numero_doc ?: '-',
            (string) $comprobante->hash_cpe,
        ]);

        $svg = (new Writer(new ImageRenderer(new RendererStyle(300, 1), new SvgImageBackEnd)))
            ->writeString($contenido);

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
