<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * Ajustes generales de la plataforma (no de una empresa) que el superadmin cambia sin tocar el código,
 * como las horas de gracia de las suscripciones. Se leen en cada pedido: van en caché y se renueva al guardar.
 */
class PlataformaAjuste extends Model
{
    protected $table = 'plataforma_ajustes';

    protected $primaryKey = 'clave';

    protected $keyType = 'string';

    public $incrementing = false;

    public const CREATED_AT = null;

    public const UPDATED_AT = 'actualizado_en';

    protected $fillable = ['clave', 'valor'];

    protected function casts(): array
    {
        return ['valor' => 'json'];
    }

    private static function claveDeCache(string $clave): string
    {
        return "plataforma.ajuste.{$clave}";
    }

    /** El valor guardado, o el que se indique si todavía no existe. */
    public static function valor(string $clave, mixed $porDefecto = null): mixed
    {
        $guardado = Cache::remember(self::claveDeCache($clave), now()->addHour(), fn () => ['v' => static::find($clave)?->valor]);

        return $guardado['v'] ?? $porDefecto;
    }

    public static function guardar(string $clave, mixed $valor): void
    {
        static::updateOrCreate(['clave' => $clave], ['valor' => $valor]);
        Cache::forget(self::claveDeCache($clave));
    }

    public static function borrar(string $clave): void
    {
        static::whereKey($clave)->delete();
        Cache::forget(self::claveDeCache($clave));
    }
}
