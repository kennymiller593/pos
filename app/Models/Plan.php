<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Plan extends Model
{
    use HasUuids;

    protected $table = 'planes';

    public $timestamps = false;

    protected $fillable = [
        'codigo',
        'nombre',
        'descripcion',
        'precio_mensual',
        'max_sucursales',
        'max_usuarios',
        'max_comprobantes_mes',
        'activo',
        'publico',
        'orden',
    ];

    protected function casts(): array
    {
        return [
            'precio_mensual' => 'decimal:2',
            'activo' => 'boolean',
            'publico' => 'boolean',
        ];
    }

    public function esGratis(): bool
    {
        return (float) $this->precio_mensual <= 0;
    }

    /**
     * Lo que incluye el plan, tal como se ofrece al público (portada y consulta de comprobantes). El soporte
     * personalizado es solo de los planes de pago.
     *
     * @return array<int, string>
     */
    public function caracteristicas(): array
    {
        $limite = fn ($valor, string $singular, string $plural, string $ilimitado) => $valor === null
            ? $ilimitado
            : number_format((int) $valor, 0, '.', ',').' '.((int) $valor === 1 ? $singular : $plural);

        return [
            $limite($this->max_sucursales, 'sucursal', 'sucursales', 'Sucursales ilimitadas'),
            $limite($this->max_usuarios, 'usuario', 'usuarios', 'Usuarios ilimitados'),
            $this->max_comprobantes_mes === null
                ? 'Comprobantes electrónicos ilimitados'
                : $limite($this->max_comprobantes_mes, 'comprobante electrónico', 'comprobantes electrónicos', '').' al mes',
            'Notas de venta ilimitadas',
            'Facturación electrónica SUNAT',
            'Certificado digital PSE',
            ...($this->esGratis() ? [] : ['Soporte personalizado telefónico', 'Soporte personalizado por chat']),
        ];
    }

    /**
     * Los planes públicos listos para mostrar fuera del panel.
     *
     * @return array<int, array{codigo: string, nombre: string, descripcion: ?string, precio: string, gratis: bool, destacado: bool, caracteristicas: array<int, string>}>
     */
    public static function paraElPublico(): array
    {
        return static::query()->where('activo', true)->where('publico', true)->orderBy('orden')->get()
            ->map(fn (self $p) => [
                'codigo' => $p->codigo,
                'nombre' => $p->nombre,
                'descripcion' => $p->descripcion,
                'precio' => rtrim(rtrim(number_format((float) $p->precio_mensual, 2, '.', ','), '0'), '.'),
                'gratis' => $p->esGratis(),
                'destacado' => $p->codigo === 'negocio',
                'caracteristicas' => $p->caracteristicas(),
            ])->all();
    }

    public function suscripciones(): HasMany
    {
        return $this->hasMany(Suscripcion::class, 'plan_id');
    }
}
