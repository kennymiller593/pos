<?php

namespace App\Services\Pse;

use App\Models\Empresa;
use App\Models\PseFirma;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Firma un XML con el PSE de la empresa. Cada firma se guarda: si el mismo documento (mismo nombre y mismo
 * contenido) vuelve a pedirse —un reintento de envío a SUNAT— se devuelve la firma guardada en vez de pedir
 * (y pagar) otra.
 */
class FirmadorPse
{
    public function __construct(private readonly ProveedoresPse $proveedores) {}

    public function firmar(Empresa $empresa, string $nombre, string $xml): string
    {
        $proveedor = $this->proveedores->deEmpresa($empresa);
        $entorno = $this->entorno($empresa);
        $clave = [
            'empresa_id' => $empresa->id,
            'proveedor' => $proveedor->codigo(),
            'entorno' => $entorno,
            'nombre' => $nombre,
            'huella' => hash('sha256', $xml),
        ];

        if ($guardada = PseFirma::where($clave)->value('xml_firmado')) {
            return $guardada;
        }

        $firmado = $proveedor->firmar($empresa, $nombre, $xml);

        try {
            PseFirma::create($clave + ['external_id' => $firmado->externalId, 'xml_firmado' => $firmado->xml]);
        } catch (UniqueConstraintViolationException) {
            // dos envíos del mismo documento a la vez: vale la firma que quedó guardada
            return PseFirma::where($clave)->value('xml_firmado') ?? $firmado->xml;
        }

        return $firmado->xml;
    }

    /**
     * El entorno del PSE tiene que acompañar al de SUNAT: en producción se firma con el certificado real del
     * PSE; en Beta, con el de pruebas (así las pruebas no gastan firmas ni salen con una firma real).
     */
    private function entorno(Empresa $empresa): string
    {
        $esperado = $empresa->entorno_sunat === 'produccion' ? 'produccion' : 'demo';

        if (blank($empresa->pse_usuario) || blank($empresa->pse_entorno)) {
            throw new ErrorPse('La empresa firma con PSE pero aún no está registrada en el proveedor. Regístrala desde el superadmin.', false);
        }

        if ($empresa->pse_entorno !== $esperado) {
            throw new ErrorPse($esperado === 'produccion'
                ? 'La empresa está en SUNAT producción pero en el PSE sigue en pruebas. Pásala a producción en el PSE desde el superadmin.'
                : 'La empresa está en SUNAT Beta pero en el PSE ya está en producción: en Beta no se puede firmar con el PSE.', false);
        }

        return $esperado;
    }
}
