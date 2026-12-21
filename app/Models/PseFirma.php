<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Un XML firmado por un PSE: evita pedir (y pagar) la misma firma dos veces y deja el consumo por empresa. */
class PseFirma extends Model
{
    use HasUuids;

    protected $table = 'pse_firmas';

    public const CREATED_AT = 'creado_en';

    public const UPDATED_AT = null;

    protected $fillable = ['empresa_id', 'proveedor', 'entorno', 'nombre', 'huella', 'external_id', 'xml_firmado'];
}
