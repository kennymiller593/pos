<?php

namespace App\Services\Pse;

/** Lo que devuelve un PSE al firmar: el XML ya firmado y el identificador que le dio al documento. */
final class XmlFirmado
{
    public function __construct(public readonly string $xml, public readonly ?string $externalId = null) {}
}
