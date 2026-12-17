<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un pago de suscripción registrado por el superadmin (o copiado del historial de la auditoría). Su número es
 * correlativo en toda la plataforma y es el del recibo en PDF.
 */
class SuscripcionPago extends Model
{
    use HasUuids;

    protected $table = 'suscripcion_pagos';

    public const CREATED_AT = 'creado_en';

    public const UPDATED_AT = 'actualizado_en';

    protected $fillable = [
        'empresa_id',
        'suscripcion_id',
        'plan_id',
        'meses',
        'monto',
        'fecha_pago',
        'medio',
        'nota',
        'periodo_desde',
        'periodo_hasta',
        'usuario_id',
        'origen',
    ];

    protected function casts(): array
    {
        return [
            'numero' => 'integer',
            'meses' => 'integer',
            'monto' => 'decimal:2',
            'fecha_pago' => 'date',
            'periodo_desde' => 'date',
            'periodo_hasta' => 'date',
            'creado_en' => 'datetime',
            'actualizado_en' => 'datetime',
        ];
    }

    /** Número del recibo: 000012. */
    public function codigo(): string
    {
        return str_pad((string) $this->numero, 6, '0', STR_PAD_LEFT);
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class, 'empresa_id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'plan_id');
    }

    public function suscripcion(): BelongsTo
    {
        return $this->belongsTo(Suscripcion::class, 'suscripcion_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'usuario_id');
    }
}
