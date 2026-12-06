// Tipos de detracción en los selectores (producto, variantes y cobro del POS): primero los que más se usan.

// códigos del catálogo 54 que piden casi todos los negocios, en este orden
export const DETRACCIONES_MAS_USADAS = ['037', '022', '019', '020', '012', '030']

// "10 %", "1.5 %"
export const porcentajeDetraccion = (n) => `${Number(Number(n).toFixed(2))} %`

// como se lee en la lista: nombre y porcentaje primero, el código al final
// "Arrendamiento de bienes muebles · 10 % (019)"
export const etiquetaDetraccion = (d) => `${d.nombre} · ${porcentajeDetraccion(d.porcentaje)} (${d.codigo})`

// el catálogo partido en dos grupos para <optgroup>: "Más usados" y "Otros"
export function gruposDetraccion(catalogo) {
    const lista = catalogo ?? []
    const usados = DETRACCIONES_MAS_USADAS.map((codigo) => lista.find((d) => d.codigo === codigo)).filter(Boolean)
    const otros = lista.filter((d) => !DETRACCIONES_MAS_USADAS.includes(d.codigo))

    return [
        { nombre: 'Más usados', opciones: usados },
        { nombre: 'Otros', opciones: otros },
    ].filter((g) => g.opciones.length)
}
