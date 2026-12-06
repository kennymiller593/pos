<?php

namespace App\Services;

use App\Exceptions\ErrorDeNegocio;
use App\Models\Empresa;
use App\Models\Usuario;
use App\Support\Detracciones;
use App\Support\Moneda;

/**
 * Detracciones (SPOT) en ventas: decide si una factura queda sujeta a detracción, con qué código y porcentaje,
 * y calcula los importes. Aquí viven todas las reglas; quien vende solo resta "monto_moneda" de lo que cobra.
 *
 * Aplica sola cuando, a la vez: la empresa tiene la opción, el comprobante es factura, alguna línea es de un
 * producto con código de detracción y el total en soles supera el mínimo del código. Con permiso, el cajero
 * puede quitarla o cambiarla al cobrar (como en el portal de SUNAT).
 */
class DetraccionService
{
    public const PERMISO_AJUSTE = 'pos.detraccion';

    /**
     * La detracción de la venta, o null si no lleva.
     *
     * $lineas: las de VentaService::calcularLineas (cada una con su 'producto'), o cualquier lista de elementos
     * con su producto (array con clave 'producto' u objeto con ->producto).
     * $total va en la moneda del comprobante; $ajuste es lo que pidió el cajero: null = automático,
     * ['aplicar' => false] = sin detracción, ['aplicar' => true, 'codigo' => '019', 'porcentaje' => 10] = forzar.
     *
     * @return array{codigo: string, porcentaje: float, monto: float, monto_moneda: float, cuenta: string, medio_pago: string, ajustada: bool}|null
     *
     * @throws ErrorDeNegocio
     */
    public function calcular(Empresa $empresa, string $tipoComprobante, iterable $lineas, float $total, float $tc, string $moneda, ?array $ajuste, Usuario $usuario): ?array
    {
        return $this->resolver($empresa, $tipoComprobante, $lineas, $total, $tc, $moneda, $ajuste, $usuario)['detraccion'];
    }

    /**
     * Lo mismo que calcular(), con lo necesario para dejar constancia de un ajuste manual: si lo hubo
     * (también cuando se QUITÓ la detracción y el resultado es null) y qué habría aplicado sola.
     *
     * @return array{detraccion: ?array, ajustada: bool, automatica: ?array}
     *
     * @throws ErrorDeNegocio
     */
    public function resolver(Empresa $empresa, string $tipoComprobante, iterable $lineas, float $total, float $tc, string $moneda, ?array $ajuste, Usuario $usuario): array
    {
        $nada = ['detraccion' => null, 'ajustada' => false, 'automatica' => null];
        $pideAplicar = $ajuste !== null && filter_var($ajuste['aplicar'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if (! $empresa->detraccion_activo) {
            if ($pideAplicar) {
                throw new ErrorDeNegocio('Tu empresa no tiene activadas las detracciones. Actívalas en Configuración → Empresa.');
            }

            return $nada;
        }

        $totalSoles = Moneda::enSoles($total, $tc);

        // lo que aplicaría sola. Dos códigos distintos no se resuelven solos: lo decide el cajero (o se separa la venta)
        $automatica = null;
        $conflicto = null;
        try {
            $automatica = $this->automatica($tipoComprobante, $lineas, $totalSoles);
        } catch (ErrorDeNegocio $e) {
            if ($ajuste === null) {
                throw $e;
            }
            $conflicto = $e;
        }

        $elegida = $automatica;
        $ajustada = false;

        if ($ajuste !== null) {
            $elegida = $pideAplicar ? $this->manual($tipoComprobante, $ajuste, $totalSoles) : null;
            $ajustada = $conflicto !== null || ! $this->iguales($elegida, $automatica);

            // repetir lo que ya saldría solo no es un ajuste: solo lo distinto exige el permiso
            if ($ajustada && ! $usuario->can(self::PERMISO_AJUSTE)) {
                throw new ErrorDeNegocio('Tu rol no puede cambiar ni quitar la detracción de una venta. Pide a un administrador o cajero que lo haga.');
            }
        }

        if ($elegida === null) {
            return ['detraccion' => null, 'ajustada' => $ajustada, 'automatica' => $automatica];
        }

        $cuenta = trim((string) $empresa->detraccion_cuenta_bn);
        if ($cuenta === '') {
            throw new ErrorDeNegocio('Configura tu cuenta de detracciones del Banco de la Nación en Configuración → Empresa.');
        }

        $importes = $this->importes($elegida['codigo'], $elegida['porcentaje'], $total, $tc, $moneda);

        // un porcentaje muy alto (y el redondeo a soles enteros) puede dejar al negocio sin nada que cobrar
        if (round($total - $importes['monto_moneda'], 2) <= 0) {
            throw new ErrorDeNegocio('Con ese porcentaje la detracción iguala o supera el total de la factura.');
        }

        return [
            'detraccion' => [
                ...$importes,
                'cuenta' => $cuenta,
                'medio_pago' => Detracciones::MEDIO_PAGO,
                'ajustada' => $ajustada,
            ],
            'ajustada' => $ajustada,
            'automatica' => $automatica,
        ];
    }

    /**
     * ¿Esta venta, emitida como $tipoComprobante, quedaría sujeta a detracción por las reglas automáticas?
     * No mira la cuenta del banco ni falla con dos códigos: basta con que alguno aplique.
     */
    public function quedariaSujeta(Empresa $empresa, string $tipoComprobante, iterable $lineas, float $totalSoles): bool
    {
        if (! $empresa->detraccion_activo || $tipoComprobante !== '01') {
            return false;
        }

        foreach (array_keys($this->codigosDe($lineas)) as $codigo) {
            if ($totalSoles > Detracciones::minimo((string) $codigo)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Importes de la detracción. "monto" va en soles y sin decimales (regla del SPOT); "monto_moneda" es lo que
     * se descuenta del cobro, en la moneda del comprobante: en soles es el mismo entero (cobrado + detraído = total)
     * y en dólares, el porcentaje del total al céntimo.
     *
     * @return array{codigo: string, porcentaje: float, monto: float, monto_moneda: float}
     */
    public function importes(string $codigo, float $porcentaje, float $total, float $tc, string $moneda): array
    {
        $totalSoles = Moneda::enSoles($total, $tc);
        // el redondeo previo quita el ruido del punto flotante, para que un .5 exacto suba
        $monto = round(round($totalSoles * $porcentaje / 100, 6), 0);

        return [
            'codigo' => $codigo,
            'porcentaje' => $porcentaje,
            'monto' => $monto,
            'monto_moneda' => Moneda::esDolares($moneda) ? round(round($total * $porcentaje / 100, 6), 2) : $monto,
        ];
    }

    // ---------------------------------------------------------------

    /**
     * La detracción que aplica sola: código de los productos de la venta (uno solo) y su mayor porcentaje.
     *
     * @return array{codigo: string, porcentaje: float}|null
     *
     * @throws ErrorDeNegocio si la venta mezcla dos códigos
     */
    private function automatica(string $tipoComprobante, iterable $lineas, float $totalSoles): ?array
    {
        if ($tipoComprobante !== '01') {
            return null;
        }

        // solo cuentan los tipos cuyo mínimo supera esta factura: por debajo no hay detracción ni nada que elegir
        $codigos = array_filter(
            $this->codigosDe($lineas),
            fn ($codigo) => $totalSoles > Detracciones::minimo((string) $codigo),
            ARRAY_FILTER_USE_KEY,
        );

        if ($codigos === []) {
            return null;
        }

        if (count($codigos) > 1) {
            $lista = array_map('strval', array_keys($codigos));
            sort($lista);
            $ultimo = array_pop($lista);

            throw new ErrorDeNegocio('Esta venta tiene productos con dos tipos de detracción ('.implode(', ', $lista)." y {$ultimo}). "
                .'SUNAT admite uno solo por factura: sepáralos en dos facturas o elige cuál aplicar al cobrar.');
        }

        $codigo = (string) array_key_first($codigos);

        return ['codigo' => $codigo, 'porcentaje' => $codigos[$codigo]];
    }

    /**
     * Lo que pidió el cajero al forzar una detracción, ya comprobado.
     *
     * @return array{codigo: string, porcentaje: float}
     *
     * @throws ErrorDeNegocio
     */
    private function manual(string $tipoComprobante, array $ajuste, float $totalSoles): array
    {
        if ($tipoComprobante !== '01') {
            throw new ErrorDeNegocio('La detracción solo aplica a facturas: en boletas y notas de venta se cobra el total.');
        }

        $codigo = trim((string) ($ajuste['codigo'] ?? ''));
        if (! Detracciones::valido($codigo)) {
            throw new ErrorDeNegocio('Elige el tipo de detracción de la lista.');
        }

        $porcentaje = round((float) ($ajuste['porcentaje'] ?? 0), 2);
        if ($porcentaje < 0.01 || $porcentaje > 100) {
            throw new ErrorDeNegocio('El porcentaje de detracción debe estar entre 0.01 y 100.');
        }

        $minimo = Detracciones::minimo($codigo);
        if ($totalSoles <= $minimo) {
            throw new ErrorDeNegocio(sprintf(
                'La detracción aplica a facturas de más de S/ %s y esta suma S/ %s: se cobra el total.',
                number_format($minimo, 2), number_format($totalSoles, 2),
            ));
        }

        return ['codigo' => $codigo, 'porcentaje' => $porcentaje];
    }

    /**
     * Códigos de detracción presentes en las líneas, con el mayor porcentaje de cada uno. Un código que ya no
     * está en el catálogo se ignora; un producto con código y sin porcentaje usa el sugerido.
     *
     * @return array<string, float>
     */
    private function codigosDe(iterable $lineas): array
    {
        $codigos = [];

        foreach ($lineas as $linea) {
            $producto = is_array($linea) ? ($linea['producto'] ?? null) : ($linea->producto ?? null);
            $codigo = trim((string) ($producto?->detraccion_codigo ?? ''));

            if ($codigo === '' || ! Detracciones::valido($codigo)) {
                continue;
            }

            $porcentaje = (float) ($producto->detraccion_porcentaje ?? 0);
            if ($porcentaje <= 0) {
                $porcentaje = (float) Detracciones::sugerido($codigo);
            }

            $codigos[$codigo] = max($codigos[$codigo] ?? 0.0, $porcentaje);
        }

        return $codigos;
    }

    private function iguales(?array $a, ?array $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }

        return $a['codigo'] === $b['codigo'] && abs($a['porcentaje'] - $b['porcentaje']) < 0.005;
    }
}
