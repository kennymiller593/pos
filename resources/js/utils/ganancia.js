// Ganancia en porcentaje SOBRE EL COSTO: compro a 10 y gano 25 % → vendo a 12.50.
// (Los reportes muestran el margen sobre la venta: ese mismo producto sale con 20 %.)

const redondear = (n, decimales) => {
    const f = 10 ** decimales
    // toFixed(6) quita el ruido binario: 15.075 × 100 = 1507.4999… debe redondear a 15.08
    return Math.round(Number((n * f).toFixed(6))) / f
}

const esNumero = (v) => v !== '' && v !== null && v !== undefined && Number.isFinite(Number(v))

/** Precio de venta para ganar ese porcentaje; null si falta el costo o el porcentaje. */
export function precioConGanancia(costo, porcentaje) {
    if (!esNumero(costo) || !esNumero(porcentaje) || !(Number(costo) > 0)) return null
    return Math.max(0, redondear(Number(costo) * (1 + Number(porcentaje) / 100), 2))
}

/** Porcentaje que se gana con ese precio (1 decimal); null si falta el costo o el precio. */
export function gananciaDePrecio(costo, precio) {
    if (!esNumero(costo) || !esNumero(precio) || !(Number(costo) > 0)) return null
    return redondear(((Number(precio) - Number(costo)) / Number(costo)) * 100, 1)
}

/** Lo que se gana en soles por cada una; null si falta alguno. */
export function gananciaEnSoles(costo, precio) {
    if (!esNumero(costo) || !esNumero(precio)) return null
    return redondear(Number(precio) - Number(costo), 2)
}
