<?php

namespace App\Support;

/**
 * Matriz de permisos por rol. Los roles viven en la tabla `roles` (admin,
 * cajero, vendedor, almacenero); qué puede hacer cada uno se define aquí y
 * se aplica con Gates (`can:` en rutas, `$usuario->can()` en código) y en el
 * frontend con la lista compartida en `auth.user.permisos`.
 */
final class Permisos
{
    /** Descripción de cada permiso, para mostrarla al asignar roles. */
    public const DESCRIPCIONES = [
        'pos.vender' => 'Vender en el POS',
        'pos.precio_manual' => 'Cambiar el precio de lista en una venta',
        'pos.detraccion' => 'Cambiar o quitar la detracción de una factura al cobrar',
        'pos.retencion' => 'No aplicar la retención del IGV de una factura al cobrar',
        'caja.operar' => 'Abrir y cerrar su caja, registrar ingresos',
        'caja.egresos' => 'Registrar egresos de caja',
        'caja.ver_todas' => 'Ver los turnos de caja de todos los usuarios',
        'cotizaciones.ver' => 'Ver cotizaciones',
        'cotizaciones.gestionar' => 'Crear, editar y enviar cotizaciones',
        'cotizaciones.anular' => 'Anular cotizaciones',
        'pedidos.ver' => 'Ver pedidos (encargos)',
        'pedidos.gestionar' => 'Registrar pedidos, recibir adelantos y marcarlos listos',
        'pedidos.anular' => 'Anular pedidos',
        'guias.ver' => 'Ver guías de remisión',
        'guias.gestionar' => 'Emitir guías de remisión y enviarlas a SUNAT',
        'guias.anular' => 'Anular guías de remisión',
        'comprobantes.ver' => 'Ver e imprimir comprobantes',
        'comprobantes.sunat' => 'Reenviar comprobantes a SUNAT',
        'comprobantes.convertir' => 'Convertir notas de venta en boleta o factura',
        'comprobantes.anular' => 'Anular comprobantes',
        'comprobantes.nota_credito' => 'Emitir notas de crédito',
        'clientes.ver' => 'Ver clientes',
        'clientes.gestionar' => 'Crear y editar clientes',
        'clientes.credito' => 'Asignar línea de crédito a clientes',
        'clientes.eliminar' => 'Eliminar clientes',
        'clientes.puntos' => 'Configurar el programa de puntos y ajustar puntos',
        'cuentas_cobrar.ver' => 'Ver cuentas por cobrar',
        'cuentas_cobrar.cobrar' => 'Registrar cobros de clientes',
        'productos.ver' => 'Ver productos',
        'productos.gestionar' => 'Crear y editar productos',
        'productos.precios' => 'Cambiar precios de venta',
        'productos.eliminar' => 'Eliminar productos',
        'catalogos.gestionar' => 'Gestionar categorías y marcas',
        'stock.ver' => 'Ver stock',
        'stock.costos' => 'Ver costos y valor del inventario',
        'stock.ajustar' => 'Registrar entradas y salidas de stock',
        'series.ver' => 'Consultar series/IMEI y a quién se vendieron',
        'compras.ver' => 'Ver compras',
        'compras.gestionar' => 'Registrar compras',
        'compras.anular' => 'Anular compras',
        // solo se listan en Usuarios en empresas con órdenes de compra (opción de la empresa)
        'ordenes_compra.ver' => 'Ver órdenes de compra y de servicio',
        'ordenes_compra.gestionar' => 'Crear, editar, enviar y convertir en compra las órdenes de compra y de servicio',
        'ordenes_compra.anular' => 'Anular órdenes de compra y de servicio',
        'cuentas_pagar.ver' => 'Ver deudas con proveedores',
        'cuentas_pagar.pagar' => 'Pagar a proveedores',
        'proveedores.ver' => 'Ver proveedores',
        'proveedores.gestionar' => 'Crear y editar proveedores',
        'transferencias.ver' => 'Ver transferencias entre sucursales',
        'transferencias.gestionar' => 'Enviar transferencias a otra sucursal',
        'transferencias.recibir' => 'Recibir transferencias en su sucursal',
        'transferencias.anular' => 'Anular transferencias',
        'mezclas.ver' => 'Ver mezclas y preparados',
        'mezclas.gestionar' => 'Preparar mezclas (los insumos salen del stock y entra el producto obtenido)',
        'mezclas.anular' => 'Anular mezclas',
        'dashboard.finanzas' => 'Ver margen, ventas del mes y deudas en el dashboard',
        'reportes.ver' => 'Ver reportes',
        'auditoria.ver' => 'Ver la auditoría',
        'usuarios.gestionar' => 'Gestionar usuarios',
        'sucursales.gestionar' => 'Gestionar sucursales, cajas y series',
        'empresa.gestionar' => 'Configurar la empresa y la facturación',
    ];

    /**
     * Permisos que por ahora solo ejerce la plataforma (superadmin): ningun rol de empresa
     * los tiene, aunque sigan en DESCRIPCIONES. Para devolverselos al dueño, basta quitarlos de aqui.
     */
    private const RESERVADOS_PLATAFORMA = ['auditoria.ver'];

    /** '*' = todos los permisos. */
    private const POR_ROL = [
        'admin' => '*',
        'cajero' => [
            'pos.vender', 'pos.precio_manual', 'pos.detraccion', 'pos.retencion',
            'caja.operar', 'caja.egresos',
            'cotizaciones.ver', 'cotizaciones.gestionar',
            'pedidos.ver', 'pedidos.gestionar',
            'guias.ver', 'guias.gestionar',
            'comprobantes.ver', 'comprobantes.sunat', 'comprobantes.convertir',
            'clientes.ver', 'clientes.gestionar',
            'cuentas_cobrar.ver', 'cuentas_cobrar.cobrar',
            'cuentas_pagar.ver', 'cuentas_pagar.pagar',
            'productos.ver', 'stock.ver', 'series.ver',
            'transferencias.ver', 'transferencias.recibir',
        ],
        'vendedor' => [
            'pos.vender',
            'caja.operar',
            'cotizaciones.ver', 'cotizaciones.gestionar',
            'pedidos.ver', 'pedidos.gestionar',
            'guias.ver', 'guias.gestionar',
            'comprobantes.ver',
            'clientes.ver', 'clientes.gestionar',
            'cuentas_cobrar.ver',
            'productos.ver', 'stock.ver', 'series.ver',
        ],
        'almacenero' => [
            'productos.ver', 'productos.gestionar',
            'catalogos.gestionar',
            'stock.ver', 'stock.costos', 'stock.ajustar', 'series.ver',
            'compras.ver', 'compras.gestionar',
            'ordenes_compra.ver', 'ordenes_compra.gestionar',
            'cuentas_pagar.ver',
            'proveedores.ver', 'proveedores.gestionar',
            'transferencias.ver', 'transferencias.gestionar', 'transferencias.recibir',
            'mezclas.ver', 'mezclas.gestionar',
            'guias.ver', 'guias.gestionar',
            'clientes.ver',
            'pedidos.ver',
        ],
    ];

    /** @return list<string> */
    public static function deRol(?string $rol): array
    {
        $permisos = self::POR_ROL[$rol] ?? [];
        $permisos = $permisos === '*' ? array_keys(self::DESCRIPCIONES) : $permisos;

        return array_values(array_diff($permisos, self::RESERVADOS_PLATAFORMA));
    }

    public static function tiene(?string $rol, string $permiso): bool
    {
        return in_array($permiso, self::deRol($rol), true);
    }

    /**
     * Permisos de cada rol con su descripción, para la pantalla de usuarios.
     *
     * $ocultar: permisos de opciones que la empresa no tiene activas (p. ej. 'pos.detraccion' sin detracciones).
     * Solo dejan de listarse en esa pantalla: cómo se evalúa cada permiso no cambia.
     *
     * @param  list<string>  $ocultar
     */
    public static function resumenPorRol(array $ocultar = []): array
    {
        return collect(array_keys(self::POR_ROL))
            ->mapWithKeys(fn ($rol) => [$rol => array_values(array_map(
                fn ($p) => self::DESCRIPCIONES[$p],
                array_diff(self::deRol($rol), $ocultar),
            ))])
            ->all();
    }
}
