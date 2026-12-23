<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { Banknote, CreditCard, Landmark, Plus, Smartphone, Split, Trash2 } from '@lucide/vue'

/**
 * Método de pago de un cobro o de un pago, igual al del punto de venta: una ficha por medio y la ficha
 * "Pago mixto" para repartir el monto entre varios ("20 en efectivo y 15 por Yape").
 * Lo usan Cuentas por cobrar y Cuentas por pagar.
 *
 * v-model         las líneas: [{ medio_pago_codigo, monto, referencia }] (una sola si no es mixto)
 * v-model:valido  false mientras el pago mixto no cuadra con el total
 */
const props = defineProps({
    // medios elegibles: { codigo, nombre, requiere_referencia }
    medios: { type: Array, default: () => [] },
    // monto total a repartir
    total: { type: [Number, String], default: 0 },
    simbolo: { type: String, default: 'S/' },
    // medio con el que arranca
    porDefecto: { type: String, default: 'efectivo' },
    maximo: { type: Number, default: 4 },
})
const pagos = defineModel({ type: Array, default: () => [] })
const valido = defineModel('valido', { type: Boolean, default: true })

// fichas en el orden en que más se usan, con los mismos íconos y nombres cortos del punto de venta
const ORDEN = ['efectivo', 'yape', 'plin', 'tarjeta', 'transferencia', 'efectivo_usd', 'transferencia_usd', 'deposito_usd']
const ICONO = { efectivo: Banknote, yape: Smartphone, plin: Smartphone, tarjeta: CreditCard, transferencia: Landmark, efectivo_usd: Banknote, transferencia_usd: Landmark, deposito_usd: Landmark }
// en una sola fila las fichas son angostas: nombres que entran enteros (la moneda ya se ve en el monto)
const NOMBRE_CORTO = { transferencia: 'Transf.', transferencia_usd: 'Transf.' }
const etiqueta = (m) => (NOMBRE_CORTO[m.codigo] ?? m.nombre).replace(/\s*US\$$/, '')
const ordenados = computed(() => [...props.medios].sort((a, b) => {
    const [ia, ib] = [ORDEN.indexOf(a.codigo), ORDEN.indexOf(b.codigo)]
    return (ia < 0 ? 99 : ia) - (ib < 0 ? 99 : ib)
}))
const medioDe = (codigo) => props.medios.find((m) => m.codigo === codigo)

const redondear = (n) => Math.round((Number(n) || 0) * 100) / 100
const totalNumero = computed(() => redondear(props.total))
const dinero = (n) => `${props.simbolo} ${Number(n).toFixed(2)}`

const modoMixto = ref(pagos.value.length > 1)
const medioUnico = computed(() => (!modoMixto.value && pagos.value.length === 1 ? pagos.value[0].medio_pago_codigo : null))

function elegirMedio(codigo) {
    modoMixto.value = false
    pagos.value = [{ medio_pago_codigo: codigo, monto: totalNumero.value, referencia: '' }]
}

function activarMixto() {
    if (modoMixto.value) return
    modoMixto.value = true
    if (pagos.value.length < 2) agregarPago()
}

const totalPagado = computed(() => pagos.value.reduce((suma, p) => suma + Number(p.monto || 0), 0))
const restante = computed(() => redondear(totalNumero.value - totalPagado.value))

// medios que ninguna línea usa todavía: un medio no se repite (sus montos se suman en una sola línea)
const libres = computed(() => ordenados.value.filter((m) => !pagos.value.some((p) => p.medio_pago_codigo === m.codigo)))
const opcionesDe = (pago) => ordenados.value.filter((m) => m.codigo === pago.medio_pago_codigo || libres.value.some((l) => l.codigo === m.codigo))
const puedeAgregar = computed(() => pagos.value.length < props.maximo && libres.value.length > 0)

function agregarPago() {
    if (!libres.value.length) return
    // la primera línea deja lugar a la nueva: con el total entero en una, la otra empezaría en cero
    const monto = restante.value > 0 ? restante.value : ''
    pagos.value = [...pagos.value, { medio_pago_codigo: libres.value[0].codigo, monto, referencia: '' }]
}

function quitarPago(indice) {
    const quedan = pagos.value.filter((_, i) => i !== indice)
    // con una sola línea deja de ser mixto: ese medio lleva el total
    if (quedan.length === 1) elegirMedio(quedan[0].medio_pago_codigo)
    else pagos.value = quedan
}

// con dos medios, al escribir el monto de uno el otro se completa solo con lo que falta
function completarResto(indice) {
    if (pagos.value.length !== 2) return
    const resto = redondear(totalNumero.value - Number(pagos.value[indice].monto || 0))
    pagos.value[1 - indice].monto = resto > 0 ? resto : ''
}

// cambia el monto total: con un medio lo lleva entero; con dos, el segundo se ajusta a lo que falta
watch(totalNumero, (total) => {
    if (!modoMixto.value && pagos.value.length === 1) pagos.value[0].monto = total
    else if (pagos.value.length === 2) completarResto(0)
})

watch([pagos, totalNumero, modoMixto], () => {
    valido.value = !modoMixto.value
        || (pagos.value.length > 1 && pagos.value.every((p) => Number(p.monto) > 0) && Math.abs(restante.value) < 0.005)
}, { deep: true, immediate: true })

onMounted(() => {
    if (!pagos.value.length) elegirMedio(medioDe(props.porDefecto)?.codigo ?? ordenados.value[0]?.codigo ?? props.porDefecto)
})

// las fichas van en una sola fila: tantas columnas como fichas (con "Pago mixto"). En celular, con muchas, en dos filas
const COLUMNAS = { 1: 'grid-cols-1', 2: 'grid-cols-2', 3: 'grid-cols-3', 4: 'grid-cols-4', 5: 'grid-cols-3 sm:grid-cols-5', 6: 'grid-cols-3 sm:grid-cols-6' }
const claseRejilla = computed(() => {
    const fichas = ordenados.value.length + (props.medios.length > 1 ? 1 : 0)
    return COLUMNAS[fichas] ?? 'grid-cols-3 sm:grid-cols-6'
})

const claseFicha = (activa) => (activa
    ? 'border-emerald-600 bg-emerald-50 text-emerald-700 ring-1 ring-emerald-600 dark:bg-emerald-950/40 dark:text-emerald-300'
    : 'border-stone-300 text-neutral-600 hover:bg-stone-50 dark:border-neutral-700 dark:text-neutral-300 dark:hover:bg-neutral-800 dark:hover:text-white')
const claseCampo = 'rounded-xl border border-stone-300 bg-white text-sm placeholder-neutral-400 focus:border-emerald-500 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:placeholder-neutral-500'
</script>

<template>
    <div data-metodo-pago>
        <p class="mb-1.5 text-sm font-medium">Método de pago</p>
        <div class="grid gap-2" :class="claseRejilla" data-medios-pago>
            <button
                v-for="m in ordenados"
                :key="m.codigo"
                type="button"
                class="flex h-14 min-w-0 flex-col items-center justify-center gap-1 rounded-xl border px-1 text-xs font-medium transition-colors"
                :class="claseFicha(medioUnico === m.codigo)"
                :data-medio="m.codigo"
                :title="m.nombre"
                @click="elegirMedio(m.codigo)"
            >
                <component :is="ICONO[m.codigo] ?? Banknote" class="size-5" />
                <span class="w-full truncate text-center">{{ etiqueta(m) }}</span>
            </button>
            <button
                v-if="medios.length > 1"
                type="button"
                class="flex h-14 min-w-0 flex-col items-center justify-center gap-1 rounded-xl border px-1 text-xs font-medium transition-colors"
                :class="claseFicha(modoMixto)"
                data-medio="mixto"
                title="Pago mixto: repartir el monto entre varios medios"
                @click="activarMixto"
            >
                <Split class="size-5" />
                <span class="w-full truncate text-center">Mixto</span>
            </button>
        </div>

        <!-- un solo medio: su número de operación, si el medio lo lleva -->
        <div v-if="medioUnico && medioDe(medioUnico)?.requiere_referencia" class="mt-3">
            <label class="mb-1 block text-sm font-medium" for="metodo_pago_referencia">
                N° de operación <span class="font-normal text-neutral-400">(opcional)</span>
            </label>
            <input
                id="metodo_pago_referencia"
                v-model="pagos[0].referencia"
                type="text"
                maxlength="100"
                placeholder="N° de operación / referencia"
                :class="[claseCampo, 'h-10 w-full px-3']"
                data-pago-referencia
            />
        </div>

        <!-- pago mixto: una línea por medio -->
        <template v-if="modoMixto">
            <div class="mt-3 flex items-center justify-between">
                <p class="text-sm font-medium">Pagos</p>
                <button
                    v-if="puedeAgregar"
                    type="button"
                    class="inline-flex items-center gap-1 rounded-lg px-2 py-1 text-xs font-medium text-emerald-700 hover:bg-emerald-50 dark:text-emerald-400 dark:hover:bg-emerald-950/40"
                    data-pago-agregar
                    @click="agregarPago"
                >
                    <Plus class="size-3.5" />
                    Agregar medio
                </button>
            </div>

            <div class="mt-2 space-y-2">
                <div v-for="(p, i) in pagos" :key="i" class="rounded-xl border border-stone-200 p-3 dark:border-neutral-700" data-pago-linea>
                    <div class="flex gap-2">
                        <select v-model="p.medio_pago_codigo" aria-label="Medio de pago" :class="[claseCampo, 'h-10 min-w-0 flex-1 px-3']" data-pago-medio>
                            <option v-for="m in opcionesDe(p)" :key="m.codigo" :value="m.codigo">{{ m.nombre }}</option>
                        </select>
                        <input
                            v-model="p.monto"
                            type="number"
                            inputmode="decimal"
                            step="0.01"
                            min="0"
                            placeholder="0.00"
                            aria-label="Monto"
                            :class="[claseCampo, 'sin-flechas h-10 w-24 shrink-0 px-3 text-right tabular-nums sm:w-28']"
                            data-pago-monto
                            @input="completarResto(i)"
                            @focus="$event.target.select()"
                        />
                        <button
                            v-if="pagos.length > 1"
                            type="button"
                            class="grid size-10 shrink-0 place-items-center rounded-xl text-neutral-400 hover:bg-red-50 hover:text-red-600 dark:hover:bg-red-950/40 dark:hover:text-red-400"
                            title="Quitar"
                            aria-label="Quitar este medio de pago"
                            data-pago-quitar
                            @click="quitarPago(i)"
                        >
                            <Trash2 class="size-4" />
                        </button>
                    </div>
                    <input
                        v-if="medioDe(p.medio_pago_codigo)?.requiere_referencia"
                        v-model="p.referencia"
                        type="text"
                        maxlength="100"
                        placeholder="N° de operación (opcional)"
                        aria-label="Número de operación"
                        :class="[claseCampo, 'mt-2 h-9 w-full px-3']"
                    />
                </div>
            </div>

            <!-- descuadre -->
            <p
                v-if="Math.abs(restante) >= 0.005"
                class="mt-2 rounded-xl bg-red-100 px-4 py-2.5 text-sm font-semibold text-red-800 dark:bg-red-500/15 dark:text-red-300"
                data-pago-descuadre
            >
                {{ restante > 0 ? `Falta asignar ${dinero(restante)}` : `Sobran ${dinero(-restante)}` }}
            </p>
            <p
                v-else-if="pagos.length > 1 && pagos.every((p) => Number(p.monto) > 0)"
                class="mt-2 rounded-xl bg-emerald-100 px-4 py-2.5 text-sm font-semibold text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300"
                data-pago-completo
            >
                ✓ Pagos completos
            </p>
            <p v-else class="mt-2 rounded-xl bg-red-100 px-4 py-2.5 text-sm font-semibold text-red-800 dark:bg-red-500/15 dark:text-red-300" data-pago-descuadre>
                Escribe el monto de cada medio.
            </p>
        </template>
    </div>
</template>
