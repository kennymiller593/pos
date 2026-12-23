import { ref } from 'vue'
import { watchDebounced } from '@vueuse/core'

/**
 * Buscador de clientes o proveedores contra el servidor.
 *
 * Al hacer clic en el campo, sin escribir nada, trae los recientes: ver la lista deja claro que ya
 * están registrados y evita que el vendedor los registre otra vez. Al escribir, filtra.
 *
 * En el campo:   @focus="abrir" @blur="cerrar" @keydown.esc="cerrar"
 * En la lista:   @mousedown.prevent   (para que el clic en un resultado no quite el foco antes de elegir)
 *
 * @param {string} url        dirección de búsqueda (acepta ?buscar= y ?recientes=1)
 * @param {import('vue').Ref<string>} texto       lo que se escribe
 * @param {import('vue').Ref<Array>} resultados   donde se dejan los resultados
 * @param {{ buscando?: import('vue').Ref<boolean> }} [opciones]
 */
export function useBuscadorRemoto(url, texto, resultados, { buscando = null } = {}) {
    // el campo que tiene el foco: solo con él a la vista se muestran los recientes
    let campo = null
    // cada pedido lleva su turno: una respuesta vieja que llega tarde no pisa a la nueva
    let turno = 0
    const mostrandoRecientes = ref(false)

    const conFoco = () => !!campo && campo.isConnected && document.activeElement === campo

    async function traer(consulta) {
        const mio = ++turno
        if (buscando) buscando.value = true
        let lista = []
        try {
            const r = await fetch(`${url}?${consulta}`, { headers: { Accept: 'application/json' } })
            lista = r.ok ? await r.json() : []
        } catch {
            lista = []
        }
        if (mio !== turno) return
        if (buscando) buscando.value = false
        const esRecientes = consulta === 'recientes=1'
        // se cerró o se eligió mientras llegaba la respuesta: los recientes ya no van
        if (esRecientes && (!conFoco() || texto.value.trim())) return
        resultados.value = lista
        mostrandoRecientes.value = esRecientes
    }

    function limpiar() {
        turno++
        if (buscando) buscando.value = false
        resultados.value = []
        mostrandoRecientes.value = false
    }

    watchDebounced(texto, (valor) => {
        const limpio = String(valor ?? '').trim()
        if (limpio) return traer(`buscar=${encodeURIComponent(limpio)}`)
        // se borró lo escrito con el campo todavía en uso: vuelven los recientes
        return conFoco() ? traer('recientes=1') : limpiar()
    }, { debounce: 300 })

    function abrir(evento) {
        campo = evento?.target ?? campo
        if (!String(texto.value ?? '').trim()) traer('recientes=1')
    }

    function cerrar() {
        // con texto escrito los resultados se quedan, como siempre; los recientes se van con el foco
        if (!String(texto.value ?? '').trim()) limpiar()
    }

    return { abrir, cerrar, mostrandoRecientes }
}
