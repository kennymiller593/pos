<?php

namespace App\Models;

use App\Support\Moneda;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CuentaPorCobrar extends Model
{
    use HasUuids;

    protected $table = 'cuentas_por_cobrar';

    public $timestamps = false;

    protected $fillable = [
        'empresa_id',
        'comprobante_id',
        'cliente_id',
        'monto_total',
        'monto_pagado',
        'estado',
        // la cuenta va en la moneda de su comprobante (monto_total y monto_pagado en esa moneda)
        'moneda',
        'tipo_cambio',
    ];

    protected function casts(): array
    {
        return [
            'monto_total' => 'decimal:2',
            'monto_pagado' => 'decimal:2',
            'tipo_cambio' => 'decimal:4',
        ];
    }

    /** Saldo pendiente en soles, para sumar deudas de distinta moneda. */
    public const SQL_SALDO_SOLES = 'ROUND((cuentas_por_cobrar.monto_total - cuentas_por_cobrar.monto_pagado) * cuentas_por_cobrar.tipo_cambio, 2)';

    public function monedaCodigo(): string
    {
        return Moneda::normalizar($this->moneda);
    }

    /** Saldo pendiente en la moneda de la cuenta. */
    public function saldo(): float
    {
        return round((float) $this->monto_total - (float) $this->monto_pagado, 2);
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class, 'empresa_id');
    }

    public function comprobante(): BelongsTo
    {
        return $this->belongsTo(Comprobante::class, 'comprobante_id');
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class, 'cliente_id');
    }

    public function cobros(): HasMany
    {
        return $this->hasMany(Cobro::class, 'cuenta_id');
    }

    /** El abono que el cliente dejó al momento de la venta ("paga ahora, a cuenta"), si lo hubo. */
    public function abonoInicial(): ?Cobro
    {
        return $this->cobros->firstWhere('abono_inicial', true);
    }
}
