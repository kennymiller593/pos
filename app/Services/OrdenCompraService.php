<?php

namespace App\Services;

use App\Exceptions\ErrorDeNegocio;
use App\Models\Auditoria;
use App\Models\OrdenCompra;
use App\Models\ProductoPresentacion;
use App\Models\Proveedor;
use App\Models\Usuario;
use App\Support\DisenoComprobante;
use App\Support\Moneda;
use App\Support\NumeroALetras;
use Barryvdh\Snappy\Facades\SnappyPdf;
use Barryvdh\Snappy\PdfWrapper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Órdenes de compra (OC) y de servicio (OS) a proveedores. No tocan stock, caja ni deuda: solo se emiten,
 * se envían y, cuando llega la mercadería o la factura, se convierten en una compra (CompraController::store).
 */
class OrdenCompraService
{
    /** Permisos del módulo: sin la opción de la empresa no se listan en Usuarios. */
    public const PERMISOS = ['ordenes_compra.ver', 'ordenes_compra.gestionar', 'ordenes_compra.anular'];

    public function __construct(private readonly TipoCambioService $tipoCambio) {}

    /**
     * Total de cada línea y subtotal, IGV y total de la orden según cómo se escribieron los precios:
     *   · mas_igv: precios sin IGV; el IGV (18 %) se suma al final.
     *   · incluido: precios con IGV; el subtotal sale del total ÷ 1.18.
     *   · sin_igv: sin IGV.
     *
     * @param  list<array{cantidad: float|string, precio_unitario: float|string}>  $items
     * @return array{lineas: list<float>, subtotal: float, igv: float, total: float}
     */
    public static function calcular(array $items, string $modo): array
    {
        $lineas = array_map(fn ($i) => round(round((float) $i['cantidad'] * (float) $i['precio_unitario'], 6), 2), $items);
        $suma = round(array_sum($lineas), 2);

        [$subtotal, $igv, $total] = match ($modo) {
            OrdenCompra::IGV_INCLUIDO => [$base = round($suma / (1 + OrdenCompra::TASA_IGV), 2), round($suma - $base, 2), $suma],
            OrdenCompra::IGV_SIN => [$suma, 0.0, $suma],
            default => [$suma, $igv = round($suma * OrdenCompra::TASA_IGV, 2), round($suma + $igv, 2)],
        };

        return ['lineas' => $lineas, 'subtotal' => $subtotal, 'igv' => $igv, 'total' => $total];
    }

    /**
     * Costo unitario en soles y con IGV que se propone al convertir una línea en compra (la convención del costo
     * FIFO: con IGV, como figura en el comprobante). Editable en la pantalla de la compra.
     */
    public static function costoPropuesto(float $precio, string $modo, string $moneda, float $tipoCambio): float
    {
        $conIgv = $modo === OrdenCompra::IGV_MAS ? $precio * (1 + OrdenCompra::TASA_IGV) : $precio;

        return round(round($conIgv * (Moneda::esDolares($moneda) ? $tipoCambio : 1), 6), 4);
    }

    /**
     * Crea una orden o reemplaza el contenido de una emitida.
     *
     * $datos ya validados: tipo, proveedor_id, fecha_emision, fecha_entrega?, moneda, tipo_cambio?, igv_modo,
     * atencion?, referencia_proveedor?, facturar_a?, enviar_a?, contacto_recepcion?, condicion_pago?, observaciones?,
     * items[{presentacion_id?, descripcion?, codigo_proveedor?, unidad?, cantidad, precio_unitario}].
     *
     * @throws ErrorDeNegocio
     */
    public function guardar(Usuario $usuario, string $sucursalId, array $datos, ?OrdenCompra $orden = null): OrdenCompra
    {
        $empresaId = $usuario->empresa_id;

        if ($orden && $orden->estado !== 'emitida') {
            throw new ErrorDeNegocio($orden->estado === 'convertida'
                ? 'Esta orden ya se convirtió en compra: no se puede editar.'
                : 'Esta orden está anulada: no se puede editar.');
        }

        // al editar se conserva el proveedor aunque luego lo hayan eliminado (la orden guarda su foto)
        $proveedor = Proveedor::query()
            ->where('empresa_id', $empresaId)
            ->when($orden && $orden->proveedor_id === ($datos['proveedor_id'] ?? null), fn ($q) => $q->withTrashed())
            ->find($datos['proveedor_id'] ?? null);
        if (! $proveedor) {
            throw new ErrorDeNegocio('El proveedor elegido no existe.');
        }

        $moneda = Moneda::normalizar($datos['moneda'] ?? $orden?->moneda);
        $tipoCambio = 1.0;
        if ($moneda === Moneda::USD) {
            // referencial y editable: el escrito; si no vino, el oficial de hoy o el que ya tenía la orden
            $tipoCambio = filled($datos['tipo_cambio'] ?? null)
                ? round((float) $datos['tipo_cambio'], 4)
                : ($this->tipoCambio->delDia() ?? ($orden && $orden->monedaCodigo() === Moneda::USD ? (float) $orden->tipo_cambio : null));

            if ($tipoCambio === null) {
                throw new ErrorDeNegocio('Hoy no se pudo traer el tipo de cambio: escríbelo (por ejemplo 3.75).');
            }
        }

        $modo = in_array($datos['igv_modo'] ?? null, OrdenCompra::IGV_MODOS, true) ? $datos['igv_modo'] : OrdenCompra::IGV_MAS;
        $lineas = $this->prepararLineas($empresaId, $datos['items']);
        $calculo = self::calcular($lineas, $modo);
        // los importes se guardan en NUMERIC(12,2): un total mayor no cabe y la base lo rechazaría con un error genérico
        if ($calculo['total'] > 9999999999.99 || collect($calculo['lineas'])->contains(fn ($t) => (float) $t > 9999999999.99)) {
            throw new ErrorDeNegocio('El total de la orden es demasiado grande. Revisa las cantidades y los precios.');
        }

        return DB::transaction(function () use ($usuario, $empresaId, $sucursalId, $datos, $orden, $proveedor, $moneda, $tipoCambio, $modo, $lineas, $calculo) {
            $cabecera = [
                'proveedor_id' => $proveedor->id,
                'fecha_emision' => $datos['fecha_emision'],
                'fecha_entrega' => $datos['fecha_entrega'] ?? null,
                'moneda' => $moneda,
                'tipo_cambio' => $tipoCambio,
                // foto del proveedor al emitir: la orden enviada no cambia si después se edita su ficha
                'proveedor_ruc' => filled($proveedor->ruc) ? trim((string) $proveedor->ruc) : null,
                'proveedor_razon_social' => Str::limit((string) $proveedor->razon_social, 250, ''),
                'proveedor_direccion' => $proveedor->direccion,
                'atencion' => self::texto($datos['atencion'] ?? null),
                'referencia_proveedor' => self::texto($datos['referencia_proveedor'] ?? null),
                'facturar_a' => self::texto($datos['facturar_a'] ?? null),
                'enviar_a' => self::texto($datos['enviar_a'] ?? null),
                'contacto_recepcion' => self::texto($datos['contacto_recepcion'] ?? null),
                'condicion_pago' => self::texto($datos['condicion_pago'] ?? null),
                'observaciones' => self::texto($datos['observaciones'] ?? null),
                'igv_modo' => $modo,
                'subtotal' => $calculo['subtotal'],
                'igv' => $calculo['igv'],
                'total' => $calculo['total'],
            ];

            if ($orden) {
                // otro usuario pudo convertirla o anularla mientras se editaba
                $bloqueada = OrdenCompra::lockForUpdate()->find($orden->id);
                if (! $bloqueada || $bloqueada->estado !== 'emitida') {
                    throw new ErrorDeNegocio('Esta orden ya no se puede editar: se convirtió en compra o se anuló.');
                }
                // el número lleva el año (OC-2026-0001): la fecha se puede corregir, pero dentro del mismo año
                if ((int) substr((string) $datos['fecha_emision'], 0, 4) !== (int) $bloqueada->anio) {
                    throw new ErrorDeNegocio("La orden {$bloqueada->codigo()} es del año {$bloqueada->anio}: su fecha debe quedar en ese año. Para otro año, anúlala y emite una nueva.");
                }
                $orden->update($cabecera);
                $orden->detalles()->delete();
            } else {
                $tipo = in_array($datos['tipo'] ?? null, OrdenCompra::TIPOS, true) ? $datos['tipo'] : 'compra';
                $anio = (int) substr((string) $datos['fecha_emision'], 0, 4);

                // el correlativo es por empresa, tipo y año: dos usuarios emitiendo a la vez se serializan aquí
                DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ["ordenes_compra:{$empresaId}:{$tipo}:{$anio}"]);
                $numero = (int) OrdenCompra::where('empresa_id', $empresaId)->where('tipo', $tipo)->where('anio', $anio)->max('numero') + 1;

                $orden = OrdenCompra::create([
                    ...$cabecera,
                    'empresa_id' => $empresaId,
                    'sucursal_id' => $sucursalId,
                    'usuario_id' => $usuario->id,
                    'tipo' => $tipo,
                    'anio' => $anio,
                    'numero' => $numero,
                    'estado' => 'emitida',
                ]);
            }

            foreach ($lineas as $i => $linea) {
                $orden->detalles()->create([
                    'empresa_id' => $empresaId,
                    'orden' => $i,
                    'producto_id' => $linea['producto_id'],
                    'presentacion_id' => $linea['presentacion_id'],
                    'descripcion' => $linea['descripcion'],
                    'codigo_proveedor' => $linea['codigo_proveedor'],
                    'unidad' => $linea['unidad'],
                    'cantidad' => $linea['cantidad'],
                    'precio_unitario' => $linea['precio_unitario'],
                    'total' => $calculo['lineas'][$i],
                ]);
            }

            Auditoria::registrar($usuario, $orden->wasRecentlyCreated ? 'orden_compra.emitida' : 'orden_compra.editada', 'orden_compra', $orden->id, [
                'orden' => $orden->codigo(),
                'proveedor' => $orden->proveedor_razon_social,
                'total' => Moneda::formato($orden->total, $orden->moneda),
            ]);

            return $orden;
        });
    }

    /**
     * Líneas listas para guardar: las de un producto del catálogo toman su nombre y unidad si no se escribieron;
     * las de texto libre necesitan su descripción.
     *
     * @return list<array{producto_id: ?string, presentacion_id: ?string, descripcion: string, codigo_proveedor: ?string, unidad: ?string, cantidad: float, precio_unitario: float}>
     *
     * @throws ErrorDeNegocio
     */
    private function prepararLineas(string $empresaId, array $items): array
    {
        $presentaciones = ProductoPresentacion::query()
            ->where('empresa_id', $empresaId)
            ->whereIn('id', collect($items)->pluck('presentacion_id')->filter()->values())
            ->with('producto:id,empresa_id,nombre,unidad_base_codigo')
            ->get()
            ->keyBy('id');

        $lineas = [];
        foreach ($items as $item) {
            $presentacion = filled($item['presentacion_id'] ?? null) ? $presentaciones->get($item['presentacion_id']) : null;
            if (filled($item['presentacion_id'] ?? null) && (! $presentacion || ! $presentacion->producto)) {
                throw new ErrorDeNegocio('Uno de los productos elegidos ya no existe.');
            }

            $descripcion = self::texto($item['descripcion'] ?? null)
                ?? ($presentacion ? $presentacion->descripcionConProducto($presentacion->producto->nombre) : null);
            if ($descripcion === null) {
                throw new ErrorDeNegocio('Escribe la descripción de cada línea sin producto.');
            }

            $unidad = self::texto($item['unidad'] ?? null)
                ?? ($presentacion ? self::unidadVisible(trim((string) $presentacion->unidad_codigo) ?: $presentacion->producto->unidad_base_codigo) : null);

            $lineas[] = [
                'producto_id' => $presentacion?->producto_id,
                'presentacion_id' => $presentacion?->id,
                'descripcion' => Str::limit($descripcion, 250, ''),
                'codigo_proveedor' => self::texto($item['codigo_proveedor'] ?? null),
                'unidad' => $unidad !== null ? Str::limit($unidad, 20, '') : null,
                'cantidad' => round((float) $item['cantidad'], 3),
                'precio_unitario' => round((float) $item['precio_unitario'], 6),
            ];
        }

        return $lineas;
    }

    /** Código de unidad SUNAT como lo entiende el proveedor: NIU → UND, ZZ → SERV; los demás tal cual (KGM, LTR...). */
    public static function unidadVisible(?string $codigo): ?string
    {
        $codigo = strtoupper(trim((string) $codigo));

        return match ($codigo) {
            '' => null,
            'NIU' => 'UND',
            'ZZ' => 'SERV',
            default => $codigo,
        };
    }

    /** @throws ErrorDeNegocio */
    public function anular(OrdenCompra $orden, Usuario $usuario): void
    {
        DB::transaction(function () use ($orden, $usuario) {
            $bloqueada = OrdenCompra::lockForUpdate()->find($orden->id);

            if (! $bloqueada || $bloqueada->estado !== 'emitida') {
                throw new ErrorDeNegocio(($bloqueada?->estado ?? $orden->estado) === 'convertida'
                    ? 'Esta orden ya se convirtió en compra: si hubo un error, anula la compra y luego la orden.'
                    : 'La orden ya está anulada.');
            }

            $orden->update(['estado' => 'anulada', 'anulada_en' => now(), 'anulada_por' => $usuario->id]);

            Auditoria::registrar($usuario, 'orden_compra.anulada', 'orden_compra', $orden->id, ['orden' => $orden->codigo()]);
        });
    }

    /**
     * Orden que se puede convertir en compra: de la empresa, emitida y (si se indica) de una sucursal que el
     * usuario puede ver.
     *
     * @param  list<string>|null  $sucursales  null = todas
     */
    public function paraConvertir(string $empresaId, ?string $id, ?array $sucursales = null): ?OrdenCompra
    {
        if (! $id || ! Str::isUuid($id)) {
            return null;
        }

        return OrdenCompra::query()
            ->where('empresa_id', $empresaId)
            ->where('estado', 'emitida')
            ->when($sucursales, fn ($q, $ids) => $q->whereIn('sucursal_id', $ids))
            ->with(['detalles', 'detalles.presentacion' => fn ($q) => $q->where('activo', true), 'detalles.producto' => fn ($q) => $q->where('activo', true)])
            ->find($id);
    }

    /**
     * Deja la orden convertida (dentro de la transacción de la compra, con la orden ya bloqueada).
     *
     * @throws ErrorDeNegocio
     */
    public function marcarConvertida(OrdenCompra $orden): void
    {
        $filas = OrdenCompra::whereKey($orden->id)
            ->where('estado', 'emitida')
            ->update(['estado' => 'convertida', 'actualizado_en' => now()]);

        if ($filas !== 1) {
            throw new ErrorDeNegocio("La orden {$orden->codigo()} ya se convirtió en compra o se anuló.");
        }
    }

    /** La compra que nació de la orden se anuló: la orden vuelve a emitida (se puede convertir de nuevo o anular). */
    public function reabrir(string $ordenId): void
    {
        OrdenCompra::whereKey($ordenId)
            ->where('estado', 'convertida')
            ->update(['estado' => 'emitida', 'actualizado_en' => now()]);
    }

    /** PDF en A4 para descargar, compartir por enlace o adjuntar al correo. */
    public function pdf(OrdenCompra $orden): PdfWrapper
    {
        $orden->loadMissing(['empresa', 'detalles', 'sucursal:id,nombre,direccion,telefono', 'usuario:id,nombre_completo']);

        // diseño elegido por la empresa en Empresa → Comprobante PDF (el mismo de sus boletas y facturas)
        $diseno = $orden->empresa->disenoPdf();

        return SnappyPdf::loadView('pdf.orden-compra', [
            'diseno' => $diseno,
            'orden' => $orden,
            'empresa' => $orden->empresa,
            'logo' => $orden->empresa->logoParaPdf(),
            'firma' => $orden->empresa->firmaOrdenParaPdf(),
            'letras' => NumeroALetras::enMoneda((float) $orden->total, $orden->monedaCodigo()),
            'simbolo' => Moneda::simbolo($orden->moneda),
        ])
            ->setOption('page-size', 'A4')
            ->setOptions(DisenoComprobante::opcionesHoja($diseno))
            ->setOption('encoding', 'utf-8');
    }

    /** Texto recortado; vacío = null. */
    private static function texto(mixed $valor): ?string
    {
        $texto = trim((string) $valor);

        return $texto === '' ? null : $texto;
    }
}
