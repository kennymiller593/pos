<?php

namespace App\Services;

use App\Models\Comprobante;
use App\Models\Empresa;
use App\Support\Detracciones;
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
            'detalles:id,comprobante_id,descripcion,unidad_codigo,cantidad,precio_unitario,descuento,total',
            'detalles.series',
            'pagos.medioPago:codigo,nombre',
            'sucursal:id,nombre,direccion',
            'comprobanteRef:id,serie,correlativo,tipo_comprobante_codigo',
            'sunat:comprobante_id,estado',
            'cuentaPorCobrar.cobros.medioPago:codigo,nombre',
        ]);

        $empresa = $comprobante->empresa;
        $numero = "{$comprobante->serie}-".str_pad($comprobante->correlativo, 6, '0', STR_PAD_LEFT);

        return SnappyPdf::loadView('pdf.comprobante-a4', [
            'comprobante' => $comprobante,
            'empresa' => $empresa,
            'numero' => $numero,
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
        ])
            ->setOption('page-size', $hoja === 'A5' ? 'A5' : 'A4')
            // en A5 la plantilla A4 entra reducida al 70 %
            ->setOption('zoom', $hoja === 'A5' ? 0.7 : 1)
            ->setOption('margin-top', $hoja === 'A5' ? '8' : '12')
            ->setOption('margin-bottom', $hoja === 'A5' ? '8' : '12')
            ->setOption('margin-left', $hoja === 'A5' ? '8' : '14')
            ->setOption('margin-right', $hoja === 'A5' ? '8' : '14')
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
