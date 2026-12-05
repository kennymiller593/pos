<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Cobro extends Model
{
    use HasUuids;

    protected $table = 'cobros';

    public const CREATED_AT = 'creado_en';

    public const UPDATED_AT = null;

    protected $fillable = [
        'empresa_id',
        'cuenta_id',
        'apertura_id',
        'usuario_id',
        'medio_pago_codigo',
        'monto',
        'referencia',
        // solo en operaciones en dólares: monto va siempre en soles y monto_origen guarda los dólares
        'moneda',
        'monto_origen',
        'tipo_cambio',
        'abono_inicial',
    ];

    protected function casts(): array
    {
        return [
            'monto' => 'decimal:2',
            'monto_origen' => 'decimal:2',
            'tipo_cambio' => 'decimal:4',
            'abono_inicial' => 'boolean',
            'creado_en' => 'datetime',
        ];
    }

    /** Importe en la moneda del documento: los dólares originales si la operación fue en dólares; si no, el monto (soles). */
    public function montoDocumento(): float
    {
        return (float) ($this->monto_origen ?? $this->monto);
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class, 'empresa_id');
    }

    public function cuenta(): BelongsTo
    {
        return $this->belongsTo(CuentaPorCobrar::class, 'cuenta_id');
    }

    public function apertura(): BelongsTo
    {
        return $this->belongsTo(AperturaCaja::class, 'apertura_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'usuario_id');
    }

    public function medioPago(): BelongsTo
    {
        return $this->belongsTo(MedioPago::class, 'medio_pago_codigo', 'codigo');
    }
}
