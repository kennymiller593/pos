<?php

namespace App\Services\Pse;

use App\Models\Empresa;

/**
 * Los PSE disponibles en la plataforma. Para sumar uno: crear su clase (ProveedorPse) y agregarla aquí.
 */
class ProveedoresPse
{
    /** @var array<string, class-string<ProveedorPse>> */
    private const DISPONIBLES = [
        QpseProveedor::CODIGO => QpseProveedor::class,
    ];

    public const POR_DEFECTO = QpseProveedor::CODIGO;

    public function existe(?string $codigo): bool
    {
        return $codigo !== null && isset(self::DISPONIBLES[$codigo]);
    }

    public function de(?string $codigo): ProveedorPse
    {
        if (! $this->existe($codigo)) {
            throw new ErrorPse('La empresa no tiene un PSE configurado. Regístrala desde el superadmin.', false);
        }

        return app(self::DISPONIBLES[$codigo]);
    }

    public function deEmpresa(Empresa $empresa): ProveedorPse
    {
        return $this->de($empresa->pse_proveedor);
    }

    /** @return list<ProveedorPse> */
    public function todos(): array
    {
        return array_map(fn ($clase) => app($clase), array_values(self::DISPONIBLES));
    }
}
