<?php

namespace App\Models;

use App\Support\Moneda;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Comprobante extends Model
{
    use HasUuids;

    /**
     * Expresión SQL del total con signo y EN SOLES: las notas de crédito restan y lo emitido en dólares
     * se convierte con el tipo de cambio del comprobante (en soles es 1: da lo mismo que antes).
     * Solo para consultas sobre comprobantes sin join (las columnas van sin tabla); con join, multiplicar por SQL_TC.
     */
    public const SQL_TOTAL_NETO = "ROUND((CASE WHEN tipo_comprobante_codigo = '07' THEN -total ELSE total END) * tipo_cambio, 2)";

    /** Tipo de cambio del comprobante, calificado: multiplica importes de comprobantes o de sus detalles para pasarlos a soles. */
    public const SQL_TC = 'comprobantes.tipo_cambio';

    /**
     * Total del comprobante en soles, sin signo, para consultas con join (columnas con tabla). Es la regla única de
     * conversión: se convierte y redondea al céntimo CADA comprobante y después se suma (nunca al revés), igual que
     * SQL_TOTAL_NETO, Moneda::enSoles() y totalEnSoles(). Las líneas: ComprobanteDetalle::SQL_TOTAL_SOLES.
     */
    public const SQL_TOTAL_SOLES = 'ROUND(comprobantes.total * comprobantes.tipo_cambio, 2)';

    protected $table = 'comprobantes';

    public const CREATED_AT = 'creado_en';

    public const UPDATED_AT = null;

    protected $fillable = [
        'empresa_id',
        'sucursal_id',
        'caja_id',
        'apertura_id',
        'cliente_id',
        'usuario_id',
        'tipo_comprobante_codigo',
        'serie',
        'correlativo',
        'fecha_emision',
        'hora_emision',
        'moneda',
        'tipo_cambio',
        'cliente_tipo_doc',
        'cliente_numero_doc',
        'cliente_nombre',
        'cliente_direccion',
        'total_gravado',
        'total_exonerado',
        'total_inafecto',
        'total_igv',
        'total_icbper',
        'total_descuentos',
        'total',
        'comprobante_ref_id',
        'motivo_nota',
        'es_credito',
        'fecha_vencimiento',
        'estado',
        'anulado_en',
        'anulado_por',
        'motivo_anulacion',
        'origen',
        'canal_venta',
        // detracción (SPOT), solo en facturas sujetas: detraccion_monto va en soles y sin decimales;
        // detraccion_monto_moneda es lo que se descuenta del cobro, en la moneda del comprobante
        'detraccion_codigo',
        'detraccion_porcentaje',
        'detraccion_monto',
        'detraccion_monto_moneda',
        'detraccion_cuenta',
        'detraccion_medio_pago',
        'detraccion_constancia',
        'detraccion_fecha_pago',
        // retención del IGV, solo en facturas a un agente de retención: retencion_monto va en la moneda del
        // comprobante; retencion_comprobante y retencion_fecha son el comprobante de retención que entrega el cliente
        'retencion_porcentaje',
        'retencion_monto',
        'retencion_comprobante',
        'retencion_fecha',
        // n.º de orden de compra del cliente (solo empresas con la opción): se imprime y, en factura y boleta,
        // va al XML como OrderReference
        'orden_compra_cliente',
        // dato adicional de la venta (solo empresas con la opción): el nombre que tenía al vender y lo escrito
        'dato_extra_nombre',
        'dato_extra_valor',
    ];

    protected function casts(): array
    {
        return [
            'fecha_emision' => 'date',
            'tipo_cambio' => 'decimal:4',
            'total_gravado' => 'decimal:2',
            'total_exonerado' => 'decimal:2',
            'total_inafecto' => 'decimal:2',
            'total_igv' => 'decimal:2',
            'total_icbper' => 'decimal:2',
            'total_descuentos' => 'decimal:2',
            'total' => 'decimal:2',
            'es_credito' => 'boolean',
            'fecha_vencimiento' => 'date',
            'anulado_en' => 'datetime',
            'creado_en' => 'datetime',
            'sunat_respuesta' => 'array',
            'detraccion_porcentaje' => 'decimal:2',
            'detraccion_monto' => 'decimal:2',
            'detraccion_monto_moneda' => 'decimal:2',
            'detraccion_fecha_pago' => 'date',
            'retencion_porcentaje' => 'decimal:2',
            'retencion_monto' => 'decimal:2',
            'retencion_fecha' => 'date',
        ];
    }

    /** Factura sujeta a detracción (SPOT). */
    public function tieneDetraccion(): bool
    {
        return filled($this->detraccion_codigo);
    }

    /**
     * Lo que el cliente paga al negocio (o le queda debiendo), en la moneda del comprobante: el total menos la
     * detracción, que deposita aparte en el Banco de la Nación. Sin detracción es el total.
     */
    public function totalACobrar(): float
    {
        // (la retención del IGV también se resta; una factura nunca lleva las dos)
        return round((float) $this->total
            - ($this->tieneDetraccion() ? (float) $this->detraccion_monto_moneda : 0.0)
            - ($this->tieneRetencion() ? (float) $this->retencion_monto : 0.0), 2);
    }

    /** Días de plazo que se informan a SUNAT cuando una venta al crédito no indicó fecha de pago. */
    public const DIAS_CREDITO_POR_DEFECTO = 30;

    /**
     * Fecha de vencimiento de la cuota de una venta al crédito: la acordada al fiar o, si no se indicó, la que se
     * informa a SUNAT (30 días desde la emisión). Es la misma que viaja en el XML y la que se imprime.
     */
    public function vencimientoCuota(): CarbonInterface
    {
        return $this->fecha_vencimiento ?? $this->fecha_emision->copy()->addDays(self::DIAS_CREDITO_POR_DEFECTO);
    }

    /** Factura con retención del IGV (el cliente es agente de retención). */
    public function tieneRetencion(): bool
    {
        return (float) $this->retencion_monto > 0;
    }

    /** Importe de la operación gravada sobre el que se calculó la retención, en la moneda del comprobante. */
    public function retencionBase(): float
    {
        return round((float) $this->total_gravado + (float) $this->total_igv, 2);
    }

    /** null si no lleva retención; si la lleva, "con_comprobante" cuando ya se anotó el comprobante de retención del cliente. */
    public function retencionEstado(): ?string
    {
        if (! $this->tieneRetencion()) {
            return null;
        }

        return filled($this->retencion_comprobante) ? 'con_comprobante' : 'sin_comprobante';
    }

    /** null si no lleva detracción; si la lleva, "depositada" cuando ya se registró la constancia del depósito. */
    public function detraccionEstado(): ?string
    {
        if (! $this->tieneDetraccion()) {
            return null;
        }

        return filled($this->detraccion_constancia) ? 'depositada' : 'por_depositar';
    }

    /** PEN o USD (la columna es CHAR(3): se normaliza). */
    public function monedaCodigo(): string
    {
        return Moneda::normalizar($this->moneda);
    }

    public function esDolares(): bool
    {
        return $this->monedaCodigo() === Moneda::USD;
    }

    /** Total del comprobante en soles (con el tipo de cambio con que se emitió). */
    public function totalEnSoles(): float
    {
        return Moneda::enSoles($this->total, $this->tipo_cambio);
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class, 'empresa_id');
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class, 'sucursal_id');
    }

    public function caja(): BelongsTo
    {
        return $this->belongsTo(Caja::class, 'caja_id');
    }

    public function apertura(): BelongsTo
    {
        return $this->belongsTo(AperturaCaja::class, 'apertura_id');
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class, 'cliente_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'usuario_id');
    }

    public function tipoComprobante(): BelongsTo
    {
        return $this->belongsTo(TipoComprobante::class, 'tipo_comprobante_codigo', 'codigo');
    }

    public function comprobanteRef(): BelongsTo
    {
        return $this->belongsTo(Comprobante::class, 'comprobante_ref_id');
    }

    public function notas(): HasMany
    {
        return $this->hasMany(Comprobante::class, 'comprobante_ref_id');
    }

    public function anuladoPor(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'anulado_por');
    }

    public function detalles(): HasMany
    {
        return $this->hasMany(ComprobanteDetalle::class, 'comprobante_id');
    }

    public function pagos(): HasMany
    {
        return $this->hasMany(Pago::class, 'comprobante_id');
    }

    public function sunat(): HasOne
    {
        return $this->hasOne(ComprobanteSunat::class, 'comprobante_id');
    }

    public function cuentaPorCobrar(): HasOne
    {
        return $this->hasOne(CuentaPorCobrar::class, 'comprobante_id');
    }
}
