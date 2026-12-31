<script setup>
import { computed, ref, watch } from 'vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import { watchDebounced } from '@vueuse/core'
import { AlertCircle, Banknote, CalendarClock, Eye, HandCoins, Plus, Printer, Search, X } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import MetodoPago from '@/Components/Caja/MetodoPago.vue'
import { usePermisos } from '@/composables/permisos'
import { useSucursales } from '@/composables/sucursales'
import { useImpresion } from '@/composables/impresion'
import DetalleProductos from '@/Components/Comprobantes/DetalleProductos.vue'
import { enSoles, esDolares, formatoMoneda, simboloMoneda } from '@/utils/moneda'
import { fechaLocal } from '@/utils/fechas'

const props = defineProps({
    cuentas: { type: Object, required: true },
    filtros: { type: Object, default: () => ({}) },
    resumen: { type: Object, required: true },
    mediosPago: { type: Array, required: true },
    cajaAbierta: { type: Boolean, default: false },
    cajaSucursalId: { type: String, default: null },
    // código de unidad -> nombre, para el detalle de la venta
    unidades: { type: Object, default: () => ({}) },
    // deudas en dólares: se cobran con medios en dólares, al tipo de cambio de hoy (null = hay que escribirlo)
    monedaUsd: { type: Boolean, default: false },
    tipoCambio: { type: Number, default: null },
    mediosPagoUsd: { type: Array, default: () => [] },
})

const { puede } = usePermisos()
const { multisucursal } = useSucursales()
const { imprimirTicket } = useImpresion()

// ---- lo que compró el cliente (la venta de la deuda) ----
const cuentaVer = ref(null)

// importe en la moneda de la cuenta (soles si no se indica)
const soles = (n, moneda) => formatoMoneda(n, moneda)
const numero = (c) => c.comprobante ? `${c.comprobante.serie}-${String(c.comprobante.correlativo).padStart(6, '0')}` : '—'
const fecha = (f) => f ? new Date(`${f.slice(0, 10)}T00:00:00`).toLocaleDateString('es-PE', { day: '2-digit', month: 'short', year: 'numeric' }) : '—'
const saldoDe = (c) => Number(c.monto_total) - Number(c.monto_pagado)
// fecha de pago acordada al fiar (las deudas antiguas no la tienen) y si ya pasó
const venceDe = (c) => (c.comprobante?.fecha_vencimiento ? String(c.comprobante.fecha_vencimiento).slice(0, 10) : null)
const estaVencida = (c) => c.estado !== 'pagado' && venceDe(c) !== null && venceDe(c) < fechaLocal()

const ESTADOS = {
    pendiente: { label: 'Pendiente', clase: 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300' },
    parcial: { label: 'Parcial', clase: 'bg-sky-100 text-sky-800 dark:bg-sky-500/15 dark:text-sky-300' },
    pagado: { label: 'Pagado', clase: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300' },
}

// ---- filtros ----
const buscar = ref(props.filtros.buscar ?? '')
const estado = ref(props.filtros.estado ?? '')

function aplicarFiltros() {
    router.get('/cuentas-por-cobrar', {
        buscar: buscar.value || undefined,
        estado: estado.value || undefined,
    }, { preserveState: true, preserveScroll: true, replace: true })
}

watchDebounced(buscar, aplicarFiltros, { debounce: 350 })
watch(estado, aplicarFiltros)

// ---- cobro ----
const cuentaCobrar = ref(null)
const formCobro = useForm({
    monto: '',
    medio_pago_codigo: 'efectivo',
    referencia: '',
    tipo_cambio_manual: '',
    // solo en cuentas cuya factura lleva retención del IGV: el comprobante de retención que entregó el cliente (opcional)
    retencion_comprobante: '',
    retencion_fecha: '',
})
const hoy = () => new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10)
// una deuda en dólares se cobra en dólares, con medios en dólares; a caja entra su equivalente en soles de hoy
const cobroEnDolares = computed(() => esDolares(cuentaCobrar.value?.moneda))
// en dólares: mismo orden y nombres cortos que el punto de venta (Efectivo, Transferencia, Depósito)
const ORDEN_USD = ['efectivo_usd', 'transferencia_usd', 'deposito_usd']
const NOMBRE_CORTO_USD = { transferencia_usd: 'Transf. US$' }
const mediosCobro = computed(() => (cobroEnDolares.value
    ? [...props.mediosPagoUsd]
        .sort((a, b) => (ORDEN_USD.indexOf(a.codigo) + 1 || 99) - (ORDEN_USD.indexOf(b.codigo) + 1 || 99))
        .map((m) => ({ ...m, nombre: NOMBRE_CORTO_USD[m.codigo] ?? m.nombre }))
    : props.mediosPago))
const tcManualValido = computed(() => {
    const n = Number(String(formCobro.tipo_cambio_manual ?? '').replace(',', '.'))
    return n >= 1 && n <= 20 ? n : null
})
const tcCobro = computed(() => props.tipoCambio ?? tcManualValido.value)

// ---- fecha de pago acordada: se corrige (o se pone, o se quita) en una deuda pendiente ----
const PLAZOS_FECHA = [7, 15, 30, 60, 90, 120]
const cuentaFecha = ref(null)
const formFecha = useForm({ fecha_vencimiento: '' })
const emisionDe = (c) => String(c.comprobante?.fecha_emision ?? '').slice(0, 10)
// el día siguiente a la venta: la fecha de pago no puede ser el mismo día ni antes
const minimaFecha = computed(() => {
    if (!cuentaFecha.value || !emisionDe(cuentaFecha.value)) return undefined
    const d = new Date(`${emisionDe(cuentaFecha.value)}T00:00:00`)
    d.setDate(d.getDate() + 1)
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
})
const fechaNuevaInvalida = computed(() => !!formFecha.fecha_vencimiento && !!minimaFecha.value && formFecha.fecha_vencimiento < minimaFecha.value)
const fechaNuevaTexto = computed(() => (formFecha.fecha_vencimiento
    ? new Date(`${formFecha.fecha_vencimiento}T00:00:00`).toLocaleDateString('es-PE', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })
    : ''))
const sinCambioFecha = computed(() => !!cuentaFecha.value && (formFecha.fecha_vencimiento || null) === venceDe(cuentaFecha.value))
// boleta o factura: SUNAT ya recibió la fecha con la que se emitió
const esElectronico = (c) => ['01', '03'].includes(c.comprobante?.tipo_comprobante_codigo)

function abrirFecha(cuenta) {
    cuentaFecha.value = cuenta
    formFecha.clearErrors()
    formFecha.fecha_vencimiento = venceDe(cuenta) ?? ''
}

function guardarFecha() {
    if (fechaNuevaInvalida.value || sinCambioFecha.value) return
    formFecha.put(`/cuentas-por-cobrar/${cuentaFecha.value.id}/fecha-pago`, {
        preserveScroll: true,
        onSuccess: () => { cuentaFecha.value = null },
    })
}

// método de pago como en el punto de venta: un medio o pago mixto (una línea por medio)
const pagosCobro = ref([])
const pagosCobroValidos = ref(true)

function abrirCobro(cuenta) {
    cuentaCobrar.value = cuenta
    formCobro.clearErrors()
    formCobro.monto = saldoDe(cuenta).toFixed(2)
    formCobro.medio_pago_codigo = esDolares(cuenta.moneda) ? 'efectivo_usd' : 'efectivo'
    formCobro.referencia = ''
    formCobro.tipo_cambio_manual = ''
    pagosCobro.value = [{ medio_pago_codigo: formCobro.medio_pago_codigo, monto: Number(formCobro.monto), referencia: '' }]
    pagosCobroValidos.value = true
    // el comprobante de retención empieza cerrado: se abre con "+ Anotar…" (o con "Corregir" si ya lo anotaron)
    retencionAbierta.value = false
    formCobro.retencion_comprobante = ''
    formCobro.retencion_fecha = ''
}

// ---- comprobante de retención dentro del cobro (solo cuentas cuya factura lleva retención) ----
const retencionAbierta = ref(false)
const fechaCorta = (f) => (f ? String(f).slice(0, 10).split('-').reverse().join('/') : '')
function abrirRetencionCobro() {
    // si ya lo anotaron antes, se muestra para poder corregirlo; si no, la fecha propuesta es hoy
    formCobro.retencion_comprobante = cuentaCobrar.value?.retencion_comprobante ?? ''
    formCobro.retencion_fecha = cuentaCobrar.value?.retencion_fecha?.slice(0, 10) || hoy()
    retencionAbierta.value = true
}

// cada sucursal cobra sus propias deudas: con caja abierta en otra, el botón se apaga
const deOtraSucursal = (c) => !!props.cajaSucursalId && !!c.comprobante?.sucursal_id && c.comprobante.sucursal_id !== props.cajaSucursalId

function cobrar() {
    formCobro.transform(({ tipo_cambio_manual, retencion_comprobante, retencion_fecha, ...data }) => ({
        // pago mixto: viaja una línea por medio; con un solo medio, el formato de siempre
        ...(pagosCobro.value.length > 1
            ? { pagos: pagosCobro.value.map((l) => ({ medio_pago_codigo: l.medio_pago_codigo, monto: Number(l.monto), referencia: l.referencia || null })) }
            : { monto: data.monto, medio_pago_codigo: pagosCobro.value[0]?.medio_pago_codigo ?? data.medio_pago_codigo, referencia: pagosCobro.value[0]?.referencia || null }),
        // el comprobante de retención solo viaja si la factura lleva retención, abrieron su bloque y escribieron
        // su número (sin fecha, va hoy)
        ...(cuentaCobrar.value?.con_retencion && retencionAbierta.value && String(retencion_comprobante ?? '').trim()
            ? { retencion_comprobante: String(retencion_comprobante).trim(), retencion_fecha: retencion_fecha || hoy() }
            : {}),
        // solo en deudas en dólares y solo si hoy no hay tipo de cambio oficial
        ...(cobroEnDolares.value && !props.tipoCambio ? { tipo_cambio_manual: tcManualValido.value } : {}),
        // el tipo de cambio con que esta pantalla mostró el equivalente en soles: si el de hoy ya es otro, el servidor avisa
        ...(cobroEnDolares.value ? { tipo_cambio_visto: tcCobro.value } : {}),
    })).post(`/cuentas-por-cobrar/${cuentaCobrar.value.id}/cobrar`, {
        preserveScroll: true,
        onSuccess: () => (cuentaCobrar.value = null),
    })
}

const claseInput =
    'h-10 w-full rounded-xl border border-stone-300 bg-white px-3 text-sm placeholder-neutral-400 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/30 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:placeholder-neutral-500'
const claseLabel = 'mb-1 block text-sm font-medium'
const claseError = 'mt-1 text-xs text-red-600 dark:text-red-400'
</script>

<template>
    <AppLayout titulo="Cuentas por cobrar">
        <!-- Resumen -->
        <div class="mb-4 grid gap-4 sm:grid-cols-2">
            <div class="rounded-2xl bg-amber-500 p-4 text-white">
                <div class="flex items-center justify-between">
                    <p class="text-sm text-amber-50">Total por cobrar</p>
                    <HandCoins class="size-4 text-amber-100" />
                </div>
                <p class="mt-2 text-2xl font-bold tracking-tight">{{ soles(resumen.por_cobrar) }}</p>
                <p v-if="resumen.por_cobrar_usd > 0" class="mt-0.5 text-xs text-amber-50" data-por-cobrar-usd>
                    Incluye {{ soles(resumen.por_cobrar_usd, 'USD') }} en dólares, ya convertidos a soles.
                </p>
            </div>
            <div class="rounded-2xl border border-stone-200 bg-white p-4 dark:border-neutral-800 dark:bg-neutral-900">
                <div class="flex items-center justify-between">
                    <p class="text-sm text-neutral-500 dark:text-neutral-400">Cuentas pendientes</p>
                    <AlertCircle class="size-4 text-neutral-400" />
                </div>
                <p class="mt-2 text-2xl font-bold tracking-tight">{{ resumen.cuentas_pendientes }}</p>
                <button
                    v-if="resumen.vencidas > 0"
                    type="button"
                    class="mt-0.5 text-xs font-semibold text-red-600 hover:underline dark:text-red-400"
                    data-resumen-vencidas
                    @click="estado = 'vencida'"
                >
                    {{ resumen.vencidas === 1 ? '1 vencida' : `${resumen.vencidas} vencidas` }} · ver
                </button>
            </div>
        </div>

        <!-- Aviso caja -->
        <div
            v-if="!cajaAbierta"
            class="mb-4 flex items-center gap-2.5 rounded-xl bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:bg-amber-950/40 dark:text-amber-300"
        >
            <AlertCircle class="size-4 shrink-0" />
            <span>
                Para registrar cobros necesitas
                <Link href="/caja" class="font-semibold underline">abrir caja</Link>
                (el dinero cobrado entra al arqueo).
            </span>
        </div>

        <!-- Filtros -->
        <div class="mb-4 flex flex-col gap-3 sm:flex-row">
            <div class="relative w-full sm:max-w-xs">
                <Search class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-neutral-400" />
                <input
                    v-model="buscar"
                    type="text"
                    placeholder="Buscar por cliente o documento..."
                    class="h-10 w-full rounded-xl border border-stone-200 bg-white pr-4 pl-10 text-sm placeholder-neutral-400 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/30 focus:outline-none dark:border-neutral-800 dark:bg-neutral-900 dark:placeholder-neutral-500"
                />
            </div>
            <select
                v-model="estado"
                class="h-10 rounded-xl border border-stone-200 bg-white px-3 text-sm focus:border-emerald-500 focus:outline-none dark:border-neutral-800 dark:bg-neutral-900"
            >
                <option value="">Todas</option>
                <option value="pendiente">Pendientes</option>
                <option value="parcial">Parciales</option>
                <option value="vencida">Vencidas</option>
                <option value="pagado">Pagadas</option>
            </select>
        </div>

        <!-- Tabla -->
        <div class="overflow-hidden rounded-2xl border border-stone-200 bg-white dark:border-neutral-800 dark:bg-neutral-900">
            <div class="@container relative overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="border-b border-stone-200 text-xs text-neutral-400 uppercase dark:border-neutral-800 dark:text-neutral-500">
                        <tr>
                            <th class="px-4 py-3.5 font-semibold tracking-wider">Cliente</th>
                            <th class="px-4 py-3.5 font-semibold tracking-wider">Venta</th>
                            <th class="px-4 py-3.5 font-semibold tracking-wider">Fecha</th>
                            <th v-if="multisucursal" class="px-4 py-3.5 font-semibold tracking-wider">Sucursal</th>
                            <th class="px-4 py-3.5 text-right font-semibold tracking-wider">Total</th>
                            <th class="px-4 py-3.5 text-right font-semibold tracking-wider">Pagado</th>
                            <th class="px-4 py-3.5 text-right font-semibold tracking-wider">Saldo</th>
                            <th class="px-4 py-3.5 text-center font-semibold tracking-wider">Estado</th>
                            <th class="px-4 py-3.5 text-right font-semibold tracking-wider">Acciones</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-stone-100 dark:divide-neutral-800">
                        <tr v-if="!cuentas.data.length">
                            <td :colspan="multisucursal ? 9 : 8" class="px-4 py-12 text-center text-neutral-500 dark:text-neutral-400">
                                <div class="sticky left-4 max-w-[calc(100cqw-2rem)]">
                                    <HandCoins class="mx-auto mb-2 size-8 text-neutral-300 dark:text-neutral-600" />
                                    No hay cuentas por cobrar. Las ventas al crédito del POS aparecerán aquí.
                                </div>
                            </td>
                        </tr>
                        <tr v-for="c in cuentas.data" :key="c.id" class="transition-colors hover:bg-stone-50 dark:hover:bg-neutral-800/50">
                            <td class="px-4 py-3">
                                <p class="font-medium">{{ c.cliente?.nombre ?? '—' }}</p>
                                <p class="text-xs text-neutral-500 dark:text-neutral-400">
                                    {{ c.cliente?.numero_documento ?? '' }}{{ c.cliente?.telefono ? ` · ${c.cliente.telefono}` : '' }}
                                </p>
                            </td>
                            <td class="px-4 py-3 font-mono text-xs">{{ numero(c) }}</td>
                            <td class="px-4 py-3 whitespace-nowrap text-neutral-600 dark:text-neutral-300">
                                {{ fecha(c.comprobante?.fecha_emision) }}
                                <!-- fecha de pago acordada al fiar: en rojo si ya pasó y aún debe -->
                                <span
                                    v-if="venceDe(c) && c.estado !== 'pagado'"
                                    class="block text-xs"
                                    :class="estaVencida(c) ? 'font-semibold text-red-600 dark:text-red-400' : 'text-neutral-500 dark:text-neutral-400'"
                                    data-cuenta-vence
                                >
                                    {{ estaVencida(c) ? 'Venció el' : 'Vence el' }} {{ fecha(venceDe(c)) }}
                                </span>
                                <button
                                    v-if="c.comprobante && c.estado !== 'pagado' && puede('cuentas_cobrar.cobrar')"
                                    type="button"
                                    class="mt-0.5 flex items-center gap-1 rounded-md text-xs font-semibold text-emerald-700 hover:underline dark:text-emerald-400"
                                    :title="venceDe(c) ? 'Cambiar la fecha de pago acordada' : 'Indicar cuándo paga el cliente'"
                                    data-cambiar-fecha
                                    @click="abrirFecha(c)"
                                >
                                    <CalendarClock class="size-3.5" />
                                    {{ venceDe(c) ? 'Cambiar fecha' : 'Poner fecha de pago' }}
                                </button>
                            </td>
                            <td v-if="multisucursal" class="px-4 py-3 whitespace-nowrap text-neutral-600 dark:text-neutral-300">{{ c.comprobante?.sucursal?.nombre ?? '—' }}</td>
                            <td class="px-4 py-3 text-right">
                                {{ soles(c.monto_total, c.moneda) }}
                                <!-- factura con detracción: la deuda nace sin lo que el cliente deposita en el Banco de la Nación -->
                                <span v-if="c.con_detraccion" class="block text-xs whitespace-nowrap text-neutral-500 dark:text-neutral-400" data-detraccion-nota>No incluye la detracción de S/ {{ Number(c.detraccion_monto).toFixed(2) }}</span>
                                <!-- factura con retención del IGV: la deuda nace sin lo que retiene el cliente -->
                                <span v-if="c.con_retencion" class="block text-xs whitespace-nowrap text-neutral-500 dark:text-neutral-400" data-retencion-nota>No incluye la retención de {{ soles(c.retencion_monto, c.moneda) }}</span>
                            </td>
                            <td class="px-4 py-3 text-right text-neutral-600 dark:text-neutral-300">{{ soles(c.monto_pagado, c.moneda) }}</td>
                            <td class="px-4 py-3 text-right font-semibold" :class="saldoDe(c) > 0 ? 'text-amber-600 dark:text-amber-400' : ''">
                                {{ soles(saldoDe(c), c.moneda) }}
                            </td>
                            <td class="px-4 py-3 text-center">
                                <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold" :class="ESTADOS[c.estado]?.clase">
                                    {{ ESTADOS[c.estado]?.label ?? c.estado }}
                                </span>
                                <span v-if="estaVencida(c)" class="mt-1 block text-xs font-semibold text-red-600 dark:text-red-400" data-cuenta-vencida>Vencida</span>
                            </td>
                            <td class="px-4 py-3 text-right">
                                <div class="flex items-center justify-end gap-1">
                                <button
                                    v-if="c.comprobante"
                                    type="button"
                                    class="rounded-lg p-2 text-neutral-500 hover:bg-stone-100 hover:text-neutral-800 dark:text-neutral-400 dark:hover:bg-neutral-800 dark:hover:text-neutral-100"
                                    title="Ver lo que compró"
                                    aria-label="Ver lo que compró"
                                    data-ver-venta
                                    @click="cuentaVer = c"
                                >
                                    <Eye class="size-4" />
                                </button>
                                <button
                                    v-if="c.comprobante && puede('comprobantes.ver')"
                                    type="button"
                                    class="rounded-lg p-2 text-neutral-500 hover:bg-stone-100 hover:text-emerald-600 dark:text-neutral-400 dark:hover:bg-neutral-800 dark:hover:text-emerald-400"
                                    title="Imprimir o descargar el ticket"
                                    aria-label="Imprimir o descargar el ticket"
                                    data-ticket-venta
                                    @click="imprimirTicket(`/comprobantes/${c.comprobante.id}/ticket`)"
                                >
                                    <Printer class="size-4" />
                                </button>
                                <button
                                    v-if="puede('cuentas_cobrar.cobrar') && c.estado !== 'pagado'"
                                    class="inline-flex items-center gap-1.5 rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-50"
                                    :disabled="!cajaAbierta || deOtraSucursal(c)"
                                    :title="!cajaAbierta ? 'Abre caja para cobrar' : (deOtraSucursal(c) ? `Se cobra desde una caja de ${c.comprobante?.sucursal?.nombre ?? 'su sucursal'}` : undefined)"
                                    @click="abrirCobro(c)"
                                >
                                    <Banknote class="size-3.5" />
                                    Cobrar
                                </button>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- Paginación -->
            <div
                v-if="cuentas.data.length"
                class="flex flex-col items-center justify-between gap-3 border-t border-stone-200 px-4 py-3 text-sm text-neutral-500 sm:flex-row dark:border-neutral-800 dark:text-neutral-400"
            >
                <span>Mostrando {{ cuentas.from }}–{{ cuentas.to }} de {{ cuentas.total }} cuentas</span>
                <div class="flex flex-wrap gap-1.5">
                    <template v-for="(link, i) in cuentas.links" :key="i">
                        <Link
                            v-if="link.url"
                            :href="link.url"
                            preserve-scroll
                            preserve-state
                            class="rounded-lg border px-3.5 py-1.5"
                            :class="link.active
                                ? 'border-emerald-600 bg-emerald-600 font-semibold text-white'
                                : 'border-stone-200 hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800'"
                            v-html="link.label"
                        />
                        <span
                            v-else
                            class="rounded-lg border border-stone-200 px-3.5 py-1.5 opacity-50 dark:border-neutral-700"
                            v-html="link.label"
                        />
                    </template>
                </div>
            </div>
        </div>

        <!-- Modal fecha de pago -->
        <Teleport to="body">
            <div v-if="cuentaFecha" class="fixed inset-0 z-50 grid place-items-center p-4" data-modal-fecha>
                <div class="fixed inset-0 bg-neutral-950/60" @click="cuentaFecha = null" />
                <form
                    class="scroll-fino relative max-h-[calc(100dvh-2rem)] w-full max-w-md overflow-y-auto rounded-2xl border border-stone-200 bg-white p-6 text-neutral-900 shadow-xl dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-100"
                    @submit.prevent="guardarFecha"
                >
                    <div class="mb-4 flex items-center justify-between gap-3">
                        <div class="min-w-0">
                            <h3 class="font-semibold tracking-tight">Fecha de pago</h3>
                            <p class="truncate text-xs text-neutral-500 dark:text-neutral-400">
                                {{ cuentaFecha.cliente?.nombre }} · {{ numero(cuentaFecha) }} · venta del {{ fecha(emisionDe(cuentaFecha)) }}
                            </p>
                        </div>
                        <button
                            type="button"
                            class="rounded-lg p-1.5 text-neutral-400 hover:bg-stone-100 hover:text-neutral-700 dark:hover:bg-neutral-800 dark:hover:text-neutral-200"
                            aria-label="Cerrar"
                            @click="cuentaFecha = null"
                        >
                            <X class="size-5" />
                        </button>
                    </div>

                    <label class="text-sm font-medium" for="nueva_fecha_pago">¿Cuándo paga?</label>
                    <p class="text-xs text-neutral-500 dark:text-neutral-400">Días contados desde hoy, o elige el día exacto.</p>
                    <div class="mt-2 grid grid-cols-3 gap-2">
                        <button
                            v-for="dias in PLAZOS_FECHA"
                            :key="dias"
                            type="button"
                            class="h-10 rounded-xl border text-sm font-semibold transition-colors"
                            :class="formFecha.fecha_vencimiento === fechaLocal(dias)
                                ? 'border-emerald-600 bg-emerald-600 text-white'
                                : 'border-stone-300 bg-white text-neutral-700 hover:border-emerald-500 dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-200'"
                            :aria-pressed="formFecha.fecha_vencimiento === fechaLocal(dias)"
                            :data-fecha-plazo="dias"
                            @click="formFecha.fecha_vencimiento = fechaLocal(dias)"
                        >
                            {{ dias }} días
                        </button>
                    </div>
                    <input
                        id="nueva_fecha_pago"
                        v-model="formFecha.fecha_vencimiento"
                        type="date"
                        :min="minimaFecha"
                        class="mt-2 h-11 w-full rounded-xl border border-stone-300 bg-white px-3 text-base focus:border-emerald-500 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950"
                        data-fecha-input
                    />
                    <p v-if="fechaNuevaInvalida" class="mt-1 text-xs font-medium text-red-600 dark:text-red-400" data-fecha-error>La fecha de pago debe ser posterior al día de la venta.</p>
                    <p v-else-if="formFecha.errors.fecha_vencimiento" class="mt-1 text-xs font-medium text-red-600 dark:text-red-400" data-fecha-error>{{ formFecha.errors.fecha_vencimiento }}</p>
                    <p v-else-if="formFecha.fecha_vencimiento" class="mt-1 text-xs text-neutral-600 dark:text-neutral-300" data-fecha-texto>Paga hasta el {{ fechaNuevaTexto }}.</p>
                    <p v-else class="mt-1 text-xs text-neutral-500 dark:text-neutral-400" data-fecha-texto>Sin fecha: la deuda no tendrá vencimiento.</p>

                    <button
                        v-if="formFecha.fecha_vencimiento"
                        type="button"
                        class="mt-2 text-xs font-semibold text-neutral-500 underline-offset-2 hover:text-neutral-800 hover:underline dark:text-neutral-400 dark:hover:text-neutral-100"
                        data-fecha-quitar
                        @click="formFecha.fecha_vencimiento = ''"
                    >
                        Quitar la fecha
                    </button>

                    <p v-if="esElectronico(cuentaFecha)" class="mt-3 rounded-xl bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:bg-amber-500/10 dark:text-amber-300" data-fecha-sunat>
                        Es un comprobante electrónico: en SUNAT queda la fecha con la que se emitió. Aquí cambia para tus avisos, el orden de la lista y lo que imprimas desde ahora.
                    </p>

                    <div class="mt-5 flex gap-2">
                        <button
                            type="button"
                            class="h-11 flex-1 rounded-xl border border-stone-300 text-sm font-semibold hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800"
                            @click="cuentaFecha = null"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            class="h-11 flex-1 rounded-xl bg-emerald-600 text-sm font-semibold text-white hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-50"
                            :disabled="formFecha.processing || fechaNuevaInvalida || sinCambioFecha"
                            data-fecha-guardar
                        >
                            Guardar fecha
                        </button>
                    </div>
                </form>
            </div>
        </Teleport>

        <!-- Modal cobro -->
        <Teleport to="body">
            <div v-if="cuentaCobrar" class="fixed inset-0 z-50 grid place-items-center p-4">
                <div class="fixed inset-0 bg-neutral-950/60" @click="cuentaCobrar = null" />
                <form
                    class="scroll-fino relative max-h-[calc(100dvh-2rem)] w-full max-w-lg overflow-y-auto rounded-2xl border border-stone-200 bg-white p-6 text-neutral-900 shadow-xl dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-100"
                    @submit.prevent="cobrar"
                >
                    <div class="mb-4 flex items-center justify-between">
                        <div>
                            <h3 class="font-semibold tracking-tight">Registrar cobro</h3>
                            <p class="text-xs text-neutral-500 dark:text-neutral-400">
                                {{ cuentaCobrar.cliente?.nombre }} · {{ numero(cuentaCobrar) }}
                            </p>
                        </div>
                        <button
                            type="button"
                            class="rounded-lg p-1.5 text-neutral-400 hover:bg-stone-100 hover:text-neutral-700 dark:hover:bg-neutral-800 dark:hover:text-neutral-200"
                            @click="cuentaCobrar = null"
                        >
                            <X class="size-5" />
                        </button>
                    </div>

                    <div class="rounded-xl bg-stone-50 p-4 text-sm dark:bg-neutral-950">
                        <div class="flex justify-between">
                            <span class="text-neutral-500 dark:text-neutral-400">Saldo pendiente</span>
                            <span class="font-semibold text-amber-600 dark:text-amber-400">{{ soles(saldoDe(cuentaCobrar), cuentaCobrar.moneda) }}</span>
                        </div>
                        <!-- deuda en dólares: tipo de cambio de hoy (con él entra a caja en soles) -->
                        <div v-if="cobroEnDolares" class="mt-2 border-t border-stone-200 pt-2 dark:border-neutral-800" data-cobro-tc>
                            <div class="flex items-center justify-between gap-3">
                                <span class="text-neutral-500 dark:text-neutral-400">Tipo de cambio de hoy</span>
                                <span v-if="tipoCambio" class="font-semibold tabular-nums">S/ {{ Number(tipoCambio).toFixed(3) }}</span>
                                <input
                                    v-else
                                    v-model="formCobro.tipo_cambio_manual"
                                    type="text"
                                    inputmode="decimal"
                                    autocomplete="off"
                                    placeholder="Ej. 3.75"
                                    aria-label="Tipo de cambio de hoy"
                                    class="h-10 w-24 rounded-xl border bg-white px-2 text-right text-base tabular-nums placeholder:text-neutral-400 focus:outline-none sm:h-9 sm:text-sm dark:bg-neutral-900"
                                    :class="tcManualValido
                                        ? 'border-stone-300 focus:border-emerald-500 dark:border-neutral-700'
                                        : 'border-amber-400 focus:border-amber-500 dark:border-amber-500'"
                                    data-cobro-tc-manual
                                />
                            </div>
                            <p v-if="!tcCobro" class="mt-1 text-xs text-amber-700 dark:text-amber-400" data-tipo-cambio-aviso>
                                Hoy no se pudo traer el tipo de cambio. Escribe cuántos soles vale un dólar (ej. 3.75) para calcular los precios.
                            </p>
                            <p v-else-if="!tipoCambio" class="mt-1 text-xs text-neutral-500 dark:text-neutral-400" data-tipo-cambio-escrito>
                                Tipo de cambio escrito por ti: S/ {{ Number(tcCobro).toFixed(3) }} por dólar.
                            </p>
                            <p v-if="formCobro.errors.tipo_cambio_manual" :class="claseError">{{ formCobro.errors.tipo_cambio_manual }}</p>
                            <p v-if="tcCobro && Number(formCobro.monto) > 0" class="mt-1 text-xs text-neutral-500 dark:text-neutral-400" data-cobro-equivalente>
                                A caja entra {{ soles(formCobro.monto, 'USD') }} (≈ {{ soles(enSoles(formCobro.monto, tcCobro)) }}).
                            </p>
                        </div>
                    </div>

                    <div class="mt-4 space-y-4">
                        <div>
                            <label :class="claseLabel" for="cobro_monto">{{ cobroEnDolares ? 'Monto a cobrar *' : 'Monto a cobrar (S/) *' }}</label>
                            <!-- en dólares el símbolo va dentro del campo (como en el punto de venta); en soles queda como siempre -->
                            <div class="relative">
                                <span v-if="cobroEnDolares" class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-sm text-neutral-400" data-cobro-simbolo>US$</span>
                                <input
                                    id="cobro_monto"
                                    v-model="formCobro.monto"
                                    type="number"
                                    step="0.01"
                                    min="0.01"
                                    :max="saldoDe(cuentaCobrar)"
                                    :class="[claseInput, cobroEnDolares ? 'pl-12' : '']"
                                    autofocus
                                />
                            </div>
                            <p v-if="formCobro.errors.monto" :class="claseError">{{ formCobro.errors.monto }}</p>
                        </div>
                        <div>
                            <p v-if="formCobro.errors.medio_pago_codigo" :class="claseError">{{ formCobro.errors.medio_pago_codigo }}</p>
                            <MetodoPago
                                v-model="pagosCobro"
                                v-model:valido="pagosCobroValidos"
                                :medios="mediosCobro"
                                :total="formCobro.monto"
                                :simbolo="cobroEnDolares ? 'US$' : 'S/'"
                                :por-defecto="cobroEnDolares ? 'efectivo_usd' : 'efectivo'"
                            />
                        </div>
                        <!-- factura con retención del IGV: el comprobante de retención que entrega el cliente al pagar (opcional) -->
                        <!-- cerrado por defecto: ya anotado (con "Corregir") o un enlace para anotarlo -->
                        <p
                            v-if="cuentaCobrar.con_retencion && !retencionAbierta && cuentaCobrar.retencion_comprobante"
                            class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 text-sm text-neutral-600 dark:text-neutral-300"
                            data-cobro-retencion-anotado
                        >
                            <span class="min-w-0 break-words">Comprobante de retención: <span class="font-medium text-neutral-900 dark:text-neutral-100">{{ cuentaCobrar.retencion_comprobante }}</span> · {{ fechaCorta(cuentaCobrar.retencion_fecha) }}</span>
                            <button
                                type="button"
                                class="inline-flex min-h-10 items-center rounded-xl px-2 text-sm font-semibold text-emerald-700 hover:bg-emerald-50 dark:text-emerald-400 dark:hover:bg-emerald-950/40"
                                data-cobro-retencion-corregir
                                @click="abrirRetencionCobro"
                            >
                                Corregir
                            </button>
                        </p>
                        <button
                            v-else-if="cuentaCobrar.con_retencion && !retencionAbierta"
                            type="button"
                            class="inline-flex min-h-10 items-center gap-1.5 rounded-xl px-2 text-sm font-semibold text-emerald-700 hover:bg-emerald-50 dark:text-emerald-400 dark:hover:bg-emerald-950/40"
                            data-cobro-retencion-abrir
                            @click="abrirRetencionCobro"
                        >
                            <Plus class="size-4" />
                            Anotar comprobante de retención
                        </button>
                        <div v-if="cuentaCobrar.con_retencion && retencionAbierta" class="rounded-xl border border-stone-200 p-3 dark:border-neutral-800" data-cobro-retencion>
                            <p class="text-sm font-medium">Comprobante de retención <span class="font-normal text-neutral-400 dark:text-neutral-500">(opcional)</span></p>
                            <p class="mt-0.5 text-xs text-neutral-500 dark:text-neutral-400">
                                Este cliente retuvo {{ soles(cuentaCobrar.retencion_monto, cuentaCobrar.moneda) }} de esta factura. Si ya te dio su comprobante de retención (serie R…), anótalo aquí.
                            </p>
                            <div class="mt-2 grid grid-cols-2 gap-2">
                                <div>
                                    <label class="mb-1 block text-xs font-medium" for="cobro_ret_numero">Número</label>
                                    <input id="cobro_ret_numero" v-model="formCobro.retencion_comprobante" type="text" maxlength="20" autocomplete="off" placeholder="R001-123" :class="claseInput" data-cobro-retencion-numero />
                                </div>
                                <div>
                                    <label class="mb-1 block text-xs font-medium" for="cobro_ret_fecha">Fecha</label>
                                    <input id="cobro_ret_fecha" v-model="formCobro.retencion_fecha" type="date" :max="hoy()" :class="claseInput" data-cobro-retencion-fecha />
                                </div>
                            </div>
                            <p v-if="formCobro.errors.retencion_comprobante" :class="claseError">{{ formCobro.errors.retencion_comprobante }}</p>
                            <p v-if="formCobro.errors.retencion_fecha" :class="claseError">{{ formCobro.errors.retencion_fecha }}</p>
                        </div>
                    </div>

                    <div class="mt-5 flex justify-end gap-2">
                        <button
                            type="button"
                            class="rounded-xl border border-stone-300 px-4 py-2 text-sm font-medium hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800"
                            @click="cuentaCobrar = null"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="formCobro.processing || (cobroEnDolares && !tcCobro) || !pagosCobroValidos"
                            class="rounded-xl bg-emerald-600 px-5 py-2 text-sm font-semibold text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60"
                        >
                            {{ formCobro.processing ? 'Registrando...' : 'Registrar cobro' }}
                        </button>
                    </div>
                </form>
            </div>
        </Teleport>
        <!-- Lo que compró el cliente en esa venta -->
        <DetalleProductos
            v-if="cuentaVer"
            :titulo="`Venta ${numero(cuentaVer)} · ${cuentaVer.cliente?.nombre ?? ''}`"
            :detalles="cuentaVer.comprobante?.detalles ?? []"
            :total="cuentaVer.comprobante?.total ?? cuentaVer.monto_total"
            :unidades="unidades"
            :moneda="cuentaVer.moneda"
            @cerrar="cuentaVer = null"
        >
            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-[#E2E8F0] px-5 py-4 text-sm dark:border-neutral-800">
                <p class="text-[#475569] dark:text-neutral-300">
                    <span v-if="cuentaVer.con_detraccion" class="mb-1 block text-xs text-[#64748B] dark:text-neutral-400" data-detraccion-nota>
                        No incluye la detracción de S/ {{ Number(cuentaVer.detraccion_monto).toFixed(2) }}: la deposita el cliente en tu cuenta del Banco de la Nación. A ti te debe {{ soles(cuentaVer.monto_total, cuentaVer.moneda) }}.
                    </span>
                    <span v-if="cuentaVer.con_retencion" class="mb-1 block text-xs text-[#64748B] dark:text-neutral-400" data-retencion-nota>
                        No incluye la retención de {{ soles(cuentaVer.retencion_monto, cuentaVer.moneda) }}: tu cliente la paga a SUNAT a tu nombre. A ti te debe {{ soles(cuentaVer.monto_total, cuentaVer.moneda) }}.
                    </span>
                    Pagado {{ soles(cuentaVer.monto_pagado, cuentaVer.moneda) }} · <span class="font-semibold text-amber-600 dark:text-amber-400">Saldo {{ soles(saldoDe(cuentaVer), cuentaVer.moneda) }}</span>
                </p>
                <div class="flex flex-wrap gap-2">
                    <button
                        v-if="puede('comprobantes.ver')"
                        type="button"
                        class="inline-flex h-9 items-center gap-1.5 rounded-xl border border-stone-300 px-3 text-xs font-semibold hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800"
                        @click="imprimirTicket(`/comprobantes/${cuentaVer.comprobante.id}/ticket`)"
                    >
                        <Printer class="size-3.5" />
                        Ticket
                    </button>
                    <a
                        v-if="puede('comprobantes.ver')"
                        :href="`/comprobantes/${cuentaVer.comprobante.id}/a4`"
                        target="_blank"
                        rel="noopener"
                        class="inline-flex h-9 items-center gap-1.5 rounded-xl border border-stone-300 px-3 text-xs font-semibold hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800"
                    >
                        PDF A4
                    </a>
                    <button
                        v-if="puede('cuentas_cobrar.cobrar') && cuentaVer.estado !== 'pagado'"
                        type="button"
                        :disabled="!cajaAbierta"
                        :title="!cajaAbierta ? 'Abre caja para cobrar' : undefined"
                        class="inline-flex h-9 items-center gap-1.5 rounded-xl bg-emerald-600 px-3 text-xs font-semibold text-white hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-50"
                        @click="abrirCobro(cuentaVer); cuentaVer = null"
                    >
                        <Banknote class="size-3.5" />
                        Cobrar
                    </button>
                </div>
            </div>
        </DetalleProductos>
    </AppLayout>
</template>
