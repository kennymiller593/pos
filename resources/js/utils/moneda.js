// Moneda de un documento (comprobante, cotización, cuenta por cobrar): soles por defecto o dólares.
// La caja y los reportes van siempre en soles; aquí solo se decide el símbolo con que se muestra un importe.

export const esDolares = (moneda) => String(moneda ?? '').trim().toUpperCase() === 'USD'

/** "S/" o "US$" */
export const simboloMoneda = (moneda) => (esDolares(moneda) ? 'US$' : 'S/')

/**
 * "S/ 1234.50" o "US$ 1234.50". Con `miles: true` separa los miles ("S/ 1,234.50"), como las pantallas
 * de resumen (ficha de cliente, dashboard, caja).
 */
export function formatoMoneda(valor, moneda = 'PEN', { miles = false } = {}) {
    const n = Number(valor ?? 0)
    const texto = miles
        ? n.toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
        : n.toFixed(2)
    return `${simboloMoneda(moneda)} ${texto}`
}

/** Equivalente en soles de un importe en la moneda del documento (redondeado al céntimo). */
// Misma regla que el servidor (Moneda::enSoles y ROUND en la base de datos): el producto se limpia a 6 decimales
// (2 del importe + 4 del tipo de cambio) antes de redondear, para que un medio céntimo exacto (2.50 × 3.774 = 9.435)
// suba a 9.44 y no quede en 9.43 por el punto flotante.
export function enSoles(valor, tipoCambio) {
    const producto = Number(valor ?? 0) * Number(tipoCambio || 1)
    if (!Number.isFinite(producto)) return 0
    const signo = producto < 0 ? -1 : 1
    return (signo * Math.round(Number(`${Math.abs(producto).toFixed(6)}e2`))) / 100
}
