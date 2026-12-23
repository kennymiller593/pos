<script setup>
import { ref } from 'vue'
import { Plus, UserRound, X } from '@lucide/vue'

/** Cliente de la venta: el elegido con su botón para quitarlo, o el buscador. Lo usan el carrito y el cobro. */
defineProps({
    cliente: { type: Object, default: null },
    resultados: { type: Array, default: () => [] },
    esAgente: { type: Boolean, default: false },
    puedeCrear: { type: Boolean, default: false },
    // en el cobro va con el mismo borde que los demás campos
    enCobro: { type: Boolean, default: false },
    // la lista muestra los clientes recientes (se hizo clic sin escribir)
    recientes: { type: Boolean, default: false },
})
defineEmits(['elegir', 'quitar', 'nuevo', 'abrir', 'cerrar'])
const busqueda = defineModel('busqueda', { type: String, default: '' })

const input = ref(null)
defineExpose({ enfocar: () => input.value?.focus() })
</script>

<template>
    <div
        v-if="cliente"
        class="flex items-center justify-between gap-2"
        :class="enCobro ? 'rounded-xl border border-stone-300 py-1.5 pr-1.5 pl-2 dark:border-neutral-700' : ''"
        data-cliente-elegido
    >
        <div class="flex min-w-0 items-center gap-2.5">
            <div class="grid size-8 shrink-0 place-items-center rounded-full bg-emerald-100 text-emerald-700 dark:bg-emerald-950/60 dark:text-emerald-400">
                <UserRound class="size-4" />
            </div>
            <div class="min-w-0">
                <p class="truncate text-sm font-medium">{{ cliente.nombre }}</p>
                <p class="text-xs text-neutral-500 dark:text-neutral-400">
                    {{ cliente.numero_documento ?? 'Sin documento' }}
                    <!-- solo con la opción de retenciones: una marca discreta junto al documento -->
                    <span v-if="esAgente" class="font-medium text-emerald-700 dark:text-emerald-400" data-agente-retencion-marca>· Agente de retención</span>
                </p>
            </div>
        </div>
        <button
            type="button"
            class="rounded-lg p-1.5 text-neutral-400 hover:bg-stone-100 hover:text-neutral-700 dark:hover:bg-neutral-800 dark:hover:text-neutral-200"
            aria-label="Quitar cliente"
            data-cliente-quitar
            @click="$emit('quitar')"
        >
            <X class="size-4" />
        </button>
    </div>
    <div v-else class="flex gap-2">
        <div class="relative min-w-0 flex-1">
            <UserRound class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-neutral-400" />
            <input
                ref="input"
                v-model="busqueda"
                type="text"
                autocomplete="off"
                :placeholder="enCobro ? 'Buscar por nombre o documento' : 'Cliente (opcional) — Público general'"
                class="h-10 w-full rounded-xl border pr-3 pl-9 text-sm placeholder-neutral-400 focus:border-emerald-500 focus:bg-white focus:outline-none dark:bg-neutral-950 dark:placeholder-neutral-500 dark:focus:bg-neutral-950"
                :class="enCobro ? 'border-stone-300 bg-white dark:border-neutral-700' : 'border-stone-200 bg-stone-50 dark:border-neutral-800'"
                data-cliente-buscar
                @focus="$emit('abrir', $event)"
                @blur="$emit('cerrar')"
                @keydown.esc="$emit('cerrar')"
            />
            <div
                v-if="resultados.length"
                class="scroll-fino absolute top-11 right-0 left-0 z-20 max-h-64 overflow-y-auto rounded-xl border border-stone-200 bg-white shadow-lg dark:border-neutral-700 dark:bg-neutral-800"
                data-cliente-resultados
                @mousedown.prevent
            >
                <p v-if="recientes" class="px-3.5 pt-2.5 pb-1 text-[11px] font-semibold tracking-wide text-neutral-400 uppercase dark:text-neutral-500" data-recientes>Clientes recientes</p>
                <button
                    v-for="c in resultados"
                    :key="c.id"
                    type="button"
                    class="block w-full px-3.5 py-2.5 text-left text-sm hover:bg-stone-50 dark:hover:bg-neutral-700"
                    @click="$emit('elegir', c)"
                >
                    <span class="font-medium">{{ c.nombre }}</span>
                    <span v-if="c.numero_documento" class="ml-2 text-xs text-neutral-500 dark:text-neutral-400">{{ c.numero_documento }}</span>
                </button>
            </div>
        </div>
        <button
            v-if="puedeCrear"
            type="button"
            class="grid size-10 shrink-0 place-items-center rounded-xl border text-neutral-500 hover:border-emerald-400 hover:text-emerald-600 dark:text-neutral-400 dark:hover:border-emerald-600 dark:hover:text-emerald-400"
            :class="enCobro ? 'border-stone-300 dark:border-neutral-700' : 'border-stone-200 dark:border-neutral-800'"
            title="Nuevo cliente"
            aria-label="Nuevo cliente"
            data-cliente-nuevo
            @click="$emit('nuevo')"
        >
            <Plus class="size-4" />
        </button>
    </div>
</template>
