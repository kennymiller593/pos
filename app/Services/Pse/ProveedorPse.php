<?php

namespace App\Services\Pse;

use App\Models\Empresa;

/**
 * Un PSE (Proveedor de Servicios Electrónicos) que firma los XML de las empresas con su propio certificado.
 * Cada proveedor es una clase que cumple este contrato y se registra en ProveedoresPse: sumar otro PSE no
 * toca el envío a SUNAT ni las pantallas.
 */
interface ProveedorPse
{
    /** Código corto que se guarda en empresas.pse_proveedor ('qpse'). */
    public function codigo(): string;

    public function nombre(): string;

    /** A quién debe autorizar cada empresa como PSE en SUNAT SOL: ['razon_social' => ..., 'ruc' => ...]. */
    public function datosAlta(): array;

    /** La plataforma ya cargó las credenciales de su cuenta en este proveedor. */
    public function configurado(): bool;

    /**
     * Comprueba la cuenta de la plataforma.
     *
     * @return array{empresas: int} cuántas empresas hay registradas en la cuenta
     */
    public function probar(): array;

    /**
     * Da de alta a la empresa en la cuenta de la plataforma (o recupera su registro si ya existía).
     *
     * @return array{usuario: string, clave: string, external_id: ?string, entorno: string}
     */
    public function registrarEmpresa(Empresa $empresa): array;

    /**
     * Pasa a la empresa de pruebas a producción en el PSE. No tiene vuelta atrás.
     *
     * @return array{usuario: string, clave: string, external_id: ?string, entorno: string}
     */
    public function pasarAProduccion(Empresa $empresa): array;

    /** Firma el XML (sin firmar) de un documento con nombre SUNAT RUC-TIPO-SERIE-NUMERO. */
    public function firmar(Empresa $empresa, string $nombre, string $xml): XmlFirmado;
}
