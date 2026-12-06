<?php

namespace App\Services;

use App\Exceptions\ErrorDeNegocio;
use App\Models\Cliente;
use App\Models\Empresa;
use App\Models\Usuario;
use App\Support\Moneda;
use App\Support\Retenciones;

/**
 * Retenciones del IGV en ventas: decide si una factura lleva retención y calcula su importe. Aquí viven todas
 * las reglas; quien vende solo resta "monto" de lo que cobra.
 *
 * Aplica sola cuando, a la vez: la empresa tiene la opción, el comprobante es factura, el cliente es agente de
 * retención, la factura tiene IGV, su total en soles supera el mínimo y NO lleva detracción (nunca van juntas).
 * Con permiso, el cajero puede no aplicarla al cobrar; no se puede forzar ni cambiar el porcentaje.
 */
class RetencionService
{
    public const PERMISO_AJUSTE = 'pos.retencion';

    /**
     * La retención de la venta, o null si no lleva.
     *
     * $totales: los de VentaService::calcularLineas (se usan 'gravado' e 'igv'). $total va en la moneda del
     * comprobante. $detraccion: la que ya se resolvió para esta venta (si la hay, no hay retención).
     * $ajuste es lo que pidió el cajero: null = automático, ['aplicar' => false] = sin retención.
     *
     * @return array{porcentaje: float, base: float, monto: float, ajustada: bool}|null
     *
     * @throws ErrorDeNegocio
     */
    public function calcular(Empresa $empresa, string $tipoComprobante, ?Cliente $cliente, array $totales, float $total, float $tc, ?array $detraccion, ?array $ajuste, Usuario $usuario): ?array
    {
        return $this->resolver($empresa, $tipoComprobante, $cliente, $totales, $total, $tc, $detraccion, $ajuste, $usuario)['retencion'];
    }

    /**
     * Lo mismo que calcular(), con lo necesario para dejar constancia cuando el cajero no la aplicó: si hubo
     * ajuste y qué habría aplicado sola.
     *
     * @return array{retencion: ?array, ajustada: bool, automatica: ?array}
     *
     * @throws ErrorDeNegocio
     */
    public function resolver(Empresa $empresa, string $tipoComprobante, ?Cliente $cliente, array $totales, float $total, float $tc, ?array $detraccion, ?array $ajuste, Usuario $usuario): array
    {
        $nada = ['retencion' => null, 'ajustada' => false, 'automatica' => null];

        // sin la opción no hay nada que calcular ni que ajustar, aunque el cliente esté marcado como agente
        if (! $empresa->retencion_activo || $detraccion !== null) {
            return $nada;
        }

        $gravado = round((float) ($totales['gravado'] ?? 0), 2);
        $igv = round((float) ($totales['igv'] ?? 0), 2);

        if (! $this->quedariaSujeta($empresa, $tipoComprobante, $cliente, $igv, Moneda::enSoles($total, $tc))) {
            return $nada;
        }

        $automatica = $this->importes($gravado, $igv);

        // lo único que puede pedir el cajero es no aplicarla ("aplicar: true" es lo que ya sale solo)
        $quita = $ajuste !== null && ! filter_var($ajuste['aplicar'] ?? true, FILTER_VALIDATE_BOOLEAN);

        if ($quita) {
            if (! $usuario->can(self::PERMISO_AJUSTE)) {
                throw new ErrorDeNegocio('Tu rol no puede quitar la retención de una venta. Pide a un administrador o cajero que lo haga.');
            }

            return ['retencion' => null, 'ajustada' => true, 'automatica' => $automatica];
        }

        return ['retencion' => [...$automatica, 'ajustada' => false], 'ajustada' => false, 'automatica' => $automatica];
    }

    /**
     * ¿Esta venta, emitida como $tipoComprobante a $cliente, llevaría retención por las reglas automáticas?
     * No mira la detracción (quien llama la evalúa antes). $totalSoles es el total del comprobante en soles.
     */
    public function quedariaSujeta(Empresa $empresa, string $tipoComprobante, ?Cliente $cliente, float $igv, float $totalSoles): bool
    {
        return $empresa->retencion_activo
            && $tipoComprobante === '01'
            && $cliente !== null
            && (bool) $cliente->agente_retencion
            && round($igv, 2) > 0
            && round($totalSoles, 2) > Retenciones::MINIMO;
    }

    /**
     * Importes de la retención, en la moneda del comprobante y con céntimos. La base es el importe de la
     * operación gravada (valor de venta gravado + su IGV): lo exonerado o inafecto de la misma factura no entra.
     *
     * @return array{porcentaje: float, base: float, monto: float}
     */
    public function importes(float $gravado, float $igv): array
    {
        $base = round($gravado + $igv, 2);

        return [
            'porcentaje' => Retenciones::PORCENTAJE,
            'base' => $base,
            // el redondeo previo quita el ruido del punto flotante, para que un .5 exacto suba
            'monto' => round(round($base * Retenciones::PORCENTAJE / 100, 6), 2),
        ];
    }
}
