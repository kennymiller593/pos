<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Token con que otra plataforma (VentaBot) lee por la API el catálogo de UNA empresa.
 * Solo se guarda su hash: el token en claro existe únicamente en la respuesta que lo genera.
 */
class TokenApi extends Model
{
    use HasUuids;

    public const VENTABOT = 'ventabot';

    /** Lo que antecede al token: permite reconocerlo si aparece pegado en un log o un repositorio. */
    public const PREFIJO = 'ipos_';

    protected $table = 'tokens_api';

    public const CREATED_AT = 'creado_en';

    public const UPDATED_AT = null;

    protected $fillable = ['empresa_id', 'integracion', 'token_hash', 'final', 'creado_por', 'ultimo_uso_en', 'revocado_en'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'ultimo_uso_en' => 'datetime',
            'revocado_en' => 'datetime',
        ];
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** El token vigente de la empresa para esa integración (a lo más hay uno). */
    public static function vigenteDe(string $empresaId, string $integracion = self::VENTABOT): ?self
    {
        return static::where('empresa_id', $empresaId)->where('integracion', $integracion)->whereNull('revocado_en')->first();
    }

    /**
     * Genera un token nuevo para la empresa y revoca el anterior. Devuelve el token EN CLARO:
     * es la única vez que existe fuera de quien lo recibe.
     */
    public static function generar(Empresa $empresa, ?Usuario $usuario, string $integracion = self::VENTABOT): string
    {
        $claro = self::PREFIJO.Str::random(40);

        // revocar y crear van juntos: si el alta falla, el token anterior sigue valiendo. El bloqueo de la fila
        // de la empresa pone en fila dos "Generar" simultáneos (sin él, el segundo chocaría con el índice único)
        DB::transaction(function () use ($empresa, $usuario, $integracion, $claro) {
            Empresa::whereKey($empresa->id)->lockForUpdate()->first();

            static::where('empresa_id', $empresa->id)->where('integracion', $integracion)->whereNull('revocado_en')->update(['revocado_en' => now()]);

            static::create([
                'empresa_id' => $empresa->id,
                'integracion' => $integracion,
                'token_hash' => self::hash($claro),
                'final' => substr($claro, -4),
                'creado_por' => $usuario?->id,
            ]);
        });

        return $claro;
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class, 'empresa_id');
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'creado_por');
    }
}
