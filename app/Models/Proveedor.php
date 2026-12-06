<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Proveedor extends Model
{
    use HasUuids;
    use SoftDeletes;

    protected $table = 'proveedores';

    public $timestamps = false;

    public const DELETED_AT = 'eliminado_en';

    protected $fillable = [
        'empresa_id',
        'ruc',
        'razon_social',
        'contacto',
        'telefono',
        // solo con órdenes de compra (opción de la empresa): la orden los copia y el correo se propone al enviarla
        'direccion',
        'email',
    ];

    /** Sin la opción de órdenes de compra no viajan a las pantallas (Proveedores se ve igual que siempre). */
    protected $hidden = ['direccion', 'email'];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class, 'empresa_id');
    }

    public function compras(): HasMany
    {
        return $this->hasMany(Compra::class, 'proveedor_id');
    }
}
