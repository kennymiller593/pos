<?php

namespace App\Models;

use App\Support\Moneda;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

class MedioPago extends Model
{
    /** Medio interno: el adelanto de un pedido ya entró a caja el día que lo dejaron; solo lo escribe el sistema al entregar. */
    public const ADELANTO = 'adelanto';

    /** Medios que las pantallas no ofrecen ni aceptan como pago. */
    public const INTERNOS = [self::ADELANTO];

    protected $table = 'medios_pago';

    protected $primaryKey = 'codigo';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = [
        'codigo',
        'nombre',
        'requiere_referencia',
        'moneda',
    ];

    protected function casts(): array
    {
        return [
            'requiere_referencia' => 'boolean',
        ];
    }

    /** Medios en soles con los que se puede pagar (sin los internos): lo que ofrecen todas las pantallas. */
    public function scopeElegibles(Builder $query): Builder
    {
        return $query->elegiblesEn(Moneda::PEN);
    }

    /** Medios de una moneda (sin los internos): un documento en dólares se paga y se cobra solo con medios en dólares. */
    public function scopeElegiblesEn(Builder $query, string $moneda): Builder
    {
        return $query->whereNotIn('codigo', self::INTERNOS)->where('moneda', Moneda::normalizar($moneda));
    }

    /** Regla de validación: el código existe, no es interno y es de esa moneda (por defecto soles). */
    public static function reglaElegible(string $moneda = Moneda::PEN): Exists
    {
        return Rule::exists('medios_pago', 'codigo')
            ->whereNotIn('codigo', self::INTERNOS)
            ->where('moneda', Moneda::normalizar($moneda));
    }

    public function pagos(): HasMany
    {
        return $this->hasMany(Pago::class, 'medio_pago_codigo', 'codigo');
    }

    public function cobros(): HasMany
    {
        return $this->hasMany(Cobro::class, 'medio_pago_codigo', 'codigo');
    }
}
