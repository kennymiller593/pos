import { ref } from 'vue'

/**
 * Color del menú izquierdo y de la barra superior, elegido por la empresa (#RRGGBB o null = el diseño de siempre).
 * `previaColorMenu` deja ver el color en vivo mientras se elige en Datos de la empresa, antes de guardar:
 * undefined = sin vista previa (manda el color guardado); null = vista previa del diseño de siempre.
 */
export const previaColorMenu = ref(undefined)

/** Lo mismo para dónde se aplica: 'ambos' | 'lateral' | 'superior' (undefined = sin vista previa). */
export const previaZonaMenu = ref(undefined)

export const ZONAS_MENU = [
    { valor: 'ambos', nombre: 'Los dos' },
    { valor: 'lateral', nombre: 'Solo el menú izquierdo' },
    { valor: 'superior', nombre: 'Solo la barra de arriba' },
]

export const COLORES_MENU = [
    { nombre: 'Azul', valor: '#0B3D91' },
    { nombre: 'Índigo', valor: '#4338CA' },
    { nombre: 'Morado', valor: '#6D28D9' },
    { nombre: 'Vino', valor: '#9F1239' },
    { nombre: 'Rojo', valor: '#B91C1C' },
    { nombre: 'Naranja', valor: '#C2410C' },
    { nombre: 'Verde', valor: '#047857' },
    { nombre: 'Verde azulado', valor: '#0F766E' },
    { nombre: 'Gris azulado', valor: '#334155' },
    { nombre: 'Negro', valor: '#111827' },
]

const ES_HEX = /^#[0-9a-fA-F]{6}$/

/** true si sobre ese fondo se lee mejor el texto blanco que el oscuro (contraste WCAG). */
export function fondoPideTextoBlanco(hex) {
    const [r, g, b] = [1, 3, 5].map((i) => {
        const c = parseInt(hex.slice(i, i + 2), 16) / 255
        return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4
    })
    const luminancia = 0.2126 * r + 0.7152 * g + 0.0722 * b
    // contraste con blanco (1.05 / (L + .05)) frente a contraste con #0F172A
    return 1.05 / (luminancia + 0.05) >= (luminancia + 0.05) / 0.0589
}

/**
 * Variables CSS del menú para ese color, o null si no hay color (o no es válido).
 * Las letras, los bordes y los resaltados salen del blanco o del oscuro, según cuál se lea mejor.
 */
export function estiloMenu(hex) {
    if (!hex || !ES_HEX.test(hex)) return null
    const blanco = fondoPideTextoBlanco(hex)
    const t = blanco ? '255 255 255' : '15 23 42'
    return {
        textoBlanco: blanco,
        variables: {
            '--m-fondo': hex,
            '--m-texto': `rgb(${t})`,
            '--m-suave': `rgb(${t} / 0.74)`,
            '--m-borde': `rgb(${t} / 0.16)`,
            '--m-hover': `rgb(${t} / 0.1)`,
            '--m-activo': `rgb(${t} / 0.2)`,
            '--m-boton': `rgb(${t} / 0.08)`,
        },
    }
}
