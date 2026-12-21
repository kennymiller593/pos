<?php

namespace App\Services\Pse;

use App\Models\Empresa;
use Greenter\XMLSecLibs\Sunat\SignedXml;

/**
 * Adaptador para Greenter: ocupa el lugar de su firmador local, pero en vez de firmar con un certificado
 * manda el XML al PSE de la empresa. Así el armado del XML y el envío a SUNAT siguen siendo los de siempre.
 */
class FirmaPseGreenter extends SignedXml
{
    public function __construct(
        private readonly FirmadorPse $firmador,
        private readonly Empresa $empresa,
        private readonly string $nombre,
    ) {}

    public function signXml($content)
    {
        return $this->firmador->firmar($this->empresa, $this->nombre, (string) $content);
    }
}
