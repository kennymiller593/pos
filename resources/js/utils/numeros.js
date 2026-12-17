/**
 * Deja solo un número válido en lo que se escribe en un campo de texto: la coma vale como punto decimal,
 * se quitan letras y signos, y se corta a los decimales permitidos. Devuelve texto ("12." se respeta mientras se escribe).
 */
export function limpiarNumero(valor, decimales = 2, negativo = false) {
    let t = String(valor ?? '')
    // "1,500.00" pegado: ahí la coma es de miles
    t = /,.*\./.test(t) ? t.replace(/,/g, '') : t.replace(/,/g, '.')
    const signo = negativo && t.trim().startsWith('-') ? '-' : ''
    const [entero, ...resto] = t.replace(/[^\d.]/g, '').split('.')
    if (!resto.length) return signo + entero
    return `${signo}${entero || '0'}.${resto.join('').slice(0, decimales)}`
}
