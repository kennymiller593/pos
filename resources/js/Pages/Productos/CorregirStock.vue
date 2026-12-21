<script setup>
// "Corregir stock y costo": deja el stock de una sucursal en la cantidad real y con el costo correcto,
// en un solo paso (por dentro es el mismo ajuste de Stock: sale lo que había y entra lo real con su costo)
import { computed, ref, watch } from 'vue'
import { LoaderCircle, X } from '@lucide/vue'
import { limpiarNumero } from '@/utils/numeros'

const props = defineProps({
    abierto: { type: Boolean, default: false },
    producto: { type: Object, required: true },
})
const emit = defineEmits(['cerrar', 'corregido'])

const cargando = ref(false)
const guardando = ref(false)
const error = ref('')
const errores = ref({})
const info = ref(null) // { sucursales: [{ id, nombre, stock }], sucursal_id, costo, unidad, permite_fraccion }
const sucursalId = ref('')
const stockReal = ref('')
const costo = ref('')
const motivo = ref('')

const sucursal = computed(() => info.value?.sucursales.find((s) => s.id === sucursalId.value) ?? null)
const stockActual = computed(() => Number(sucursal.value?.stock ?? 0))
const fmt = (n) => Number(n).toLocaleString('es-PE', { maximumFractionDigits: 3 })
const soles = (n) => 'S/ ' + Number(n).toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 4 })
const unidad = computed(() => (info.value?.unidad ?? 'Unidad').toLowerCase())
// "1 unidad", "45 unidades", "3 galones"
const unidades = (n) => (Number(n) === 1 || /\s/.test(unidad.value) ? unidad.value : unidad.value + (/[aeiou]$/.test(unidad.value) ? 's' : 'es'))

const diferencia = computed(() => (stockReal.value === '' ? null : Math.round((Number(stockReal.value) - stockActual.value) * 1000) / 1000))
const valorizado = computed(() => (stockReal.value === '' || costo.value === '' ? null : Number(stockReal.value) * Number(costo.value)))
const listo = computed(() => !!sucursalId.value && stockReal.value !== '' && Number(stockReal.value) >= 0 && costo.value !== '' && Number(costo.value) >= 0)

function cabecera() {
    return {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-XSRF-TOKEN': decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? ''),
    }
}

async function cargar() {
    cargando.value = true
    error.value = ''
    errores.value = {}
    info.value = null
    motivo.value = ''
    try {
        const r = await fetch(`/productos/${props.producto.id}/correccion-stock`, { headers: cabecera() })
        if (!r.ok) throw new Error()
        info.value = await r.json()
        sucursalId.value = info.value.sucursal_id ?? info.value.sucursales[0]?.id ?? ''
        elegirSucursal()
        costo.value = info.value.costo === null ? '' : String(Number(info.value.costo))
    } catch {
        error.value = 'No se pudo cargar el stock del producto. Cierra e intenta de nuevo.'
    } finally {
        cargando.value = false
    }
}
watch(() => props.abierto, (a) => a && cargar(), { immediate: true })

function elegirSucursal() {
    stockReal.value = String(stockActual.value)
}

function mover(delta) {
    const n = Math.max(0, Math.round((Number(stockReal.value || 0) + delta) * 1000) / 1000)
    stockReal.value = String(n)
}

async function guardar() {
    if (!listo.value || guardando.value) return
    guardando.value = true
    error.value = ''
    errores.value = {}
    try {
        const r = await fetch(`/productos/${props.producto.id}/correccion-stock`, {
            method: 'POST',
            headers: cabecera(),
            body: JSON.stringify({ sucursal_id: sucursalId.value, stock_real: stockReal.value, costo_unitario: costo.value, motivo: motivo.value }),
        })
        const datos = await r.json().catch(() => ({}))
        if (!r.ok) {
            errores.value = datos.errors ?? {}
            error.value = datos.errors ? '' : datos.message || 'No se pudo corregir el stock. Intenta de nuevo.'
            return
        }
        emit('corregido', { stock: datos.stock, costo: datos.costo, sucursal: sucursal.value?.nombre })
        emit('cerrar')
    } catch {
        error.value = 'Sin conexión. Intenta de nuevo.'
    } finally {
        guardando.value = false
    }
}

const claseInput = 'w-full rounded-xl border border-stone-300 bg-white px-3 py-2.5 text-sm focus:border-emerald-500 focus:outline-none focus:ring-2 focus:ring-emerald-500/20 dark:border-neutral-700 dark:bg-neutral-950'
</script>

<template>
    <Teleport to="body">
        <div v-if="abierto" class="fixed inset-0 z-[60] flex items-end justify-center sm:items-center sm:p-4" data-corregir-stock>
            <div class="absolute inset-0 bg-neutral-950/60" @click="emit('cerrar')" />

            <form class="relative w-full max-w-md rounded-t-2xl bg-white text-neutral-900 shadow-xl sm:rounded-2xl dark:bg-neutral-900 dark:text-neutral-100" @submit.prevent="guardar">
                <div class="flex items-start justify-between gap-3 border-b border-stone-200 px-5 py-4 dark:border-neutral-800">
                    <div class="min-w-0">
                        <p class="text-[11px] font-semibold tracking-wider text-neutral-400 uppercase">Corregir stock y costo</p>
                        <h2 class="truncate text-base font-semibold">{{ producto.nombre }}</h2>
                    </div>
                    <button type="button" class="rounded-lg p-1.5 text-neutral-400 hover:bg-stone-100 hover:text-neutral-700 dark:hover:bg-neutral-800" aria-label="Cerrar" @click="emit('cerrar')">
                        <X class="size-5" />
                    </button>
                </div>

                <div v-if="cargando" class="grid h-48 place-items-center"><LoaderCircle class="size-6 animate-spin text-neutral-400" /></div>

                <div v-else-if="info" class="space-y-4 px-5 py-4">
                    <div v-if="info.sucursales.length > 1">
                        <label class="mb-1 block text-sm font-medium" for="corregir_sucursal">Sucursal</label>
                        <select id="corregir_sucursal" v-model="sucursalId" :class="claseInput" @change="elegirSucursal">
                            <option v-for="s in info.sucursales" :key="s.id" :value="s.id">{{ s.nombre }} · {{ fmt(s.stock) }}</option>
                        </select>
                    </div>

                    <div class="grid grid-cols-2 gap-3 rounded-xl bg-stone-50 px-4 py-3 text-sm dark:bg-neutral-950">
                        <div>
                            <p class="text-xs text-neutral-500 dark:text-neutral-400">Stock en el sistema</p>
                            <p class="font-semibold tabular-nums" data-corregir-actual>{{ fmt(stockActual) }} <span class="font-normal text-neutral-500">{{ unidades(stockActual) }}</span></p>
                        </div>
                        <div>
                            <p class="text-xs text-neutral-500 dark:text-neutral-400">Costo registrado</p>
                            <p class="font-semibold tabular-nums">{{ info.costo === null ? 'Sin costo' : soles(info.costo) }} <span v-if="info.costo !== null" class="font-normal text-neutral-500">c/u</span></p>
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="mb-1 block text-sm font-medium" for="corregir_stock">Stock real</label>
                            <div class="flex h-11 overflow-hidden rounded-xl border border-stone-300 focus-within:border-emerald-500 focus-within:ring-2 focus-within:ring-emerald-500/20 dark:border-neutral-700">
                                <button type="button" class="grid w-10 shrink-0 place-items-center text-lg text-neutral-500 hover:bg-stone-100 disabled:opacity-30 dark:hover:bg-neutral-800" aria-label="Restar" :disabled="Number(stockReal) <= 0" @click="mover(-1)">−</button>
                                <input
                                    id="corregir_stock"
                                    v-model="stockReal"
                                    type="text"
                                    inputmode="decimal"
                                    autocomplete="off"
                                    class="w-full min-w-0 bg-transparent text-center text-base font-semibold tabular-nums focus:outline-none"
                                    data-corregir-stock-real
                                    @input="stockReal = limpiarNumero(stockReal, info.permite_fraccion ? 3 : 0)"
                                />
                                <button type="button" class="grid w-10 shrink-0 place-items-center text-lg text-neutral-500 hover:bg-stone-100 dark:hover:bg-neutral-800" aria-label="Sumar" @click="mover(1)">+</button>
                            </div>
                            <p v-if="errores.stock_real" class="mt-1 text-xs text-red-600">{{ errores.stock_real[0] }}</p>
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium" for="corregir_costo">Costo por {{ unidad }}</label>
                            <div class="relative">
                                <span class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-sm text-neutral-400">S/</span>
                                <input
                                    id="corregir_costo"
                                    v-model="costo"
                                    type="text"
                                    inputmode="decimal"
                                    autocomplete="off"
                                    :class="[claseInput, 'h-11 pl-9 text-base font-semibold tabular-nums']"
                                    placeholder="0.00"
                                    data-corregir-costo
                                    @input="costo = limpiarNumero(costo, 4)"
                                />
                            </div>
                            <p v-if="errores.costo_unitario" class="mt-1 text-xs text-red-600">{{ errores.costo_unitario[0] }}</p>
                        </div>
                    </div>

                    <div>
                        <label class="mb-1 block text-sm font-medium" for="corregir_motivo">Motivo <span class="font-normal text-neutral-400">(opcional)</span></label>
                        <input id="corregir_motivo" v-model="motivo" type="text" maxlength="250" :class="claseInput" placeholder="Corrección de registro" />
                    </div>

                    <p class="text-xs leading-relaxed text-neutral-500 dark:text-neutral-400">
                        <template v-if="diferencia !== null && diferencia !== 0">
                            {{ diferencia > 0 ? 'Suben' : 'Bajan' }} <b class="text-neutral-700 dark:text-neutral-200">{{ fmt(Math.abs(diferencia)) }}</b> {{ unidades(Math.abs(diferencia)) }}.
                        </template>
                        Las ventas ya hechas no cambian. Queda en el kardex y en Auditoría.
                    </p>

                    <p v-if="error" class="rounded-xl bg-red-50 px-3 py-2 text-sm text-red-700 dark:bg-red-950/40 dark:text-red-300">{{ error }}</p>
                </div>

                <p v-else-if="error" class="m-5 rounded-xl bg-red-50 px-3 py-2 text-sm text-red-700 dark:bg-red-950/40 dark:text-red-300">{{ error }}</p>

                <div class="flex items-center justify-between gap-3 border-t border-stone-200 px-5 py-4 dark:border-neutral-800">
                    <div class="min-w-0">
                        <p class="text-[11px] font-semibold tracking-wider text-neutral-400 uppercase">Valor del stock</p>
                        <p class="text-lg font-bold tabular-nums">{{ valorizado === null ? '—' : soles(valorizado) }}</p>
                    </div>
                    <div class="flex gap-2">
                        <button type="button" class="rounded-xl border border-stone-300 px-4 py-2.5 text-sm font-medium hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800" @click="emit('cerrar')">Cancelar</button>
                        <button
                            type="submit"
                            class="inline-flex items-center gap-2 rounded-xl bg-emerald-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-50"
                            :disabled="!listo || guardando"
                            data-corregir-guardar
                        >
                            <LoaderCircle v-if="guardando" class="size-4 animate-spin" />
                            Guardar
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </Teleport>
</template>
