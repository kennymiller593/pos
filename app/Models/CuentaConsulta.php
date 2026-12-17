<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Una cuenta de la API de consultas de DNI y RUC (Decolecta o APIsPERU). La plataforma registra varias, marca cuál se
 * usa y las demás quedan de respaldo para cuando a esa se le agota la cuota.
 */
class CuentaConsulta extends Model
{
    use HasUuids;

    protected $table = 'consulta_cuentas';

    public const CREATED_AT = 'creado_en';

    public const UPDATED_AT = 'actualizado_en';

    /** Minutos que se deja de intentar con una cuenta que respondió "sin cuota" o "token inválido". */
    public const MINUTOS_DE_PAUSA = 30;

    public const DECOLECTA = 'decolecta';

    public const APISPERU = 'apisperu';

    /** Proveedores que se pueden registrar. */
    public const PROVEEDORES = [
        self::DECOLECTA => ['nombre' => 'Decolecta', 'web' => 'https://decolecta.com'],
        self::APISPERU => ['nombre' => 'APIsPERU', 'web' => 'https://apisperu.com/servicios/dniruc/'],
    ];

    protected $attributes = ['proveedor' => self::DECOLECTA];

    protected $fillable = ['proveedor', 'nombre', 'token', 'final', 'en_uso', 'orden', 'consultas_mes', 'mes', 'ultimo_ok_en', 'ultimo_error', 'ultimo_error_en', 'pausada_hasta'];

    protected $hidden = ['token'];

    protected function casts(): array
    {
        return [
            // el token nunca queda en claro en la base ni en un respaldo
            'token' => 'encrypted',
            'en_uso' => 'boolean',
            'orden' => 'integer',
            'consultas_mes' => 'integer',
            'ultimo_ok_en' => 'datetime',
            'ultimo_error_en' => 'datetime',
            'pausada_hasta' => 'datetime',
        ];
    }

    public function enPausa(): bool
    {
        return $this->pausada_hasta !== null && $this->pausada_hasta->isFuture();
    }

    /** Las consultas que lleva este mes (el contador guardado es del mes "mes": si ya cambió, vale cero). */
    public function consultasDeEsteMes(): int
    {
        return $this->mes === now()->format('Y-m') ? (int) $this->consultas_mes : 0;
    }
}
