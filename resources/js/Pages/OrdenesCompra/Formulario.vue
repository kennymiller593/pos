<script setup>
import { computed, nextTick, ref } from 'vue'
import { Link, useForm } from '@inertiajs/vue3'
import { Building2, ChevronRight, ClipboardCheck, Info, LoaderCircle, Minus, Package, PenLine, Plus, Search, Trash2, X } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import { useBuscadorRemoto } from '@/composables/buscadorRemoto'
import { usePermisos } from '@/composables/permisos'
import { fechaLocal } from '@/utils/fechas'
import { formatoMoneda } from '@/utils/moneda'

const props = defineProps({
    productos: { type: Array, required: true },
    // tipo de cambio de hoy (null = no se pudo traer: se escribe a mano). En la orden es solo referencial
    tipoCambio: { type: Number, default: null },
    tasaIgv: { type: Number, default: 18 },
    // lo que se propone en "Facturar a" y "Enviar a" (datos de la empresa y de la sucursal)
    propuestas: { type: Object, default: () => ({ facturar_a: '', enviar_a: '' }) },
    // al editar: { id, codigo, tipo }
    orden: { type: Object, default: null },
    // al editar, el contenido de la orden; al crear, solo { tipo }
    inicial: { type: Object, default: () => ({ tipo: 'compra' }) },
})

const { puede } = usePermisos()
const esEdicion = computed(() => !!props.orden)
const tasa = computed(() => Number(props.tasaIgv) / 100)

// mismo redondeo que el servidor: round(round(x, 6), 2)
const centimos = (n) => {
    const x = Number(n ?? 0)
    if (!Number.isFinite(x)) return 0
    return (x < 0 ? -1 : 1) * Math.round(Number(`${Math.abs(x).toFixed(6)}e2`)) / 100
}

// ================= cabecera =================
const ini = props.inicial ?? {}
const form = useForm({
    tipo: ini.tipo ?? 'compra',
    proveedor_id: ini.proveedor?.id ?? null,
    fecha_emision: ini.fecha_emision ?? fechaLocal(),
    fecha_entrega: ini.fecha_entrega ?? '',
    moneda: ini.moneda ?? 'PEN',
    tipo_cambio: ini.moneda === 'USD' ? String(ini.tipo_cambio ?? '') : (props.tipoCambio ? String(props.tipoCambio) : ''),
    igv_modo: ini.igv_modo ?? 'mas_igv',
    atencion: ini.atencion ?? '',
    referencia_proveedor: ini.referencia_proveedor ?? '',
    facturar_a: esEdicion.value ? (ini.facturar_a ?? '') : (props.propuestas.facturar_a ?? ''),
    enviar_a: esEdicion.value ? (ini.enviar_a ?? '') : (props.propuestas.enviar_a ?? ''),
    contacto_recepcion: ini.contacto_recepcion ?? '',
    condicion_pago: ini.condicion_pago ?? '',
    observaciones: ini.observaciones ?? '',
    items: [],
})

const esServicio = computed(() => form.tipo === 'servicio')
const enDolares = computed(() => form.moneda === 'USD')
const simbolo = computed(() => (enDolares.value ? 'US$' : 'S/'))
const dinero = (n) => formatoMoneda(n, form.moneda, { miles: true })
const tcValido = computed(() => {
    const n = Number(String(form.tipo_cambio ?? '').replace(',', '.'))
    return n >= 1 && n <= 20 ? n : null
})

const MODOS_IGV = [
    { v: 'mas_igv', t: 'Más IGV', ayuda: 'Escribes los precios sin IGV y se suma el 18 % al final (lo más común).' },
    { v: 'incluido', t: 'IGV incluido', ayuda: 'Escribes los precios con IGV: el total es la suma y el IGV se separa.' },
    { v: 'sin_igv', t: 'Sin IGV', ayuda: 'El proveedor no cobra IGV (exonerado, Nuevo RUS o del extranjero).' },
]
const modoElegido = computed(() => MODOS_IGV.find((m) => m.v === form.igv_modo))
const CONDICIONES = ['Contado', 'Crédito 15 días', 'Crédito 30 días', 'Contra entrega', '50 % adelanto']

// ================= proveedor =================
const proveedor = ref(ini.proveedor ?? null)
const buscarProveedor = ref('')
const resultadosProveedor = ref([])
const buscandoProveedor = ref(false)

// al hacer clic, sin escribir, trae los recientes; al escribir, filtra
const { abrir: abrirProveedor, cerrar: cerrarProveedor, mostrandoRecientes: recientesProveedor } = useBuscadorRemoto('/ordenes-compra/proveedores', buscarProveedor, resultadosProveedor, { buscando: buscandoProveedor })

function elegirProveedor(p) {
    proveedor.value = p
    form.proveedor_id = p.id
    form.clearErrors('proveedor_id')
    buscarProveedor.value = ''
    resultadosProveedor.value = []
    // la persona de contacto del proveedor se propone como "Atención"
    if (!form.atencion.trim() && p.contacto) form.atencion = p.contacto
}

function quitarProveedor() {
    proveedor.value = null
    form.proveedor_id = null
}

// --- proveedor nuevo sin salir de la orden ---
const modalProveedor = ref(false)
const nuevoProveedor = ref({ ruc: '', razon_social: '', contacto: '', telefono: '', email: '', direccion: '' })
const erroresProveedor = ref({})
const guardandoProveedor = ref(false)
const consultandoRuc = ref(false)

function abrirModalProveedor() {
    const texto = buscarProveedor.value.trim()
    nuevoProveedor.value = { ruc: /^\d{11}$/.test(texto) ? texto : '', razon_social: /^\d+$/.test(texto) ? '' : texto, contacto: '', telefono: '', email: '', direccion: '' }
    erroresProveedor.value = {}
    resultadosProveedor.value = []
    modalProveedor.value = true
    consultarRuc()
}

async function consultarRuc() {
    const ruc = nuevoProveedor.value.ruc.trim()
    if (!/^\d{11}$/.test(ruc) || consultandoRuc.value) return
    consultandoRuc.value = true
    try {
        const r = await fetch(`/consultas/ruc/${ruc}`, { headers: { Accept: 'application/json' } })
        const datos = await r.json()
        if (r.ok) {
            if (datos.razon_social) nuevoProveedor.value.razon_social = datos.razon_social
            if (datos.direccion && !nuevoProveedor.value.direccion) {
                nuevoProveedor.value.direccion = [datos.direccion, datos.distrito, datos.provincia, datos.departamento].filter(Boolean).join(' - ').slice(0, 250)
            }
        }
    } catch {
        // consulta opcional: se completa a mano
    } finally {
        consultandoRuc.value = false
    }
}

async function guardarProveedor() {
    guardandoProveedor.value = true
    erroresProveedor.value = {}
    const datosProveedor = Object.fromEntries(Object.entries(nuevoProveedor.value).map(([k, v]) => [k, String(v ?? '').trim() || null]))
    try {
        const r = await fetch('/proveedores', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-XSRF-TOKEN': decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? ''),
            },
            body: JSON.stringify(datosProveedor),
        })
        const datos = await r.json()
        if (!r.ok) {
            erroresProveedor.value = datos.errors ?? { razon_social: [datos.message ?? 'No se pudo guardar.'] }
            return
        }
        elegirProveedor({ ...datosProveedor, ...datos })
        modalProveedor.value = false
    } finally {
        guardandoProveedor.value = false
    }
}

// ================= líneas =================
// { clave, producto (o null = texto libre), presentacion_id, descripcion, codigo_proveedor, unidad, cantidad, precio }
let siguienteClave = 0
const lineas = ref([])
const buscarProducto = ref('')

const resultadosProducto = computed(() => {
    const texto = buscarProducto.value.trim().toLowerCase()
    if (!texto) return []
    return props.productos
        .filter((p) => p.nombre.toLowerCase().includes(texto)
            || String(p.codigo_interno ?? '').toLowerCase().includes(texto)
            || p.presentaciones.some((pres) => pres.codigo_barras === texto))
        .slice(0, 8)
})

const presentacionDe = (linea) => linea.producto?.presentaciones.find((p) => p.id === linea.presentacion_id) ?? null
const nombreConPresentacion = (producto, pres) => (!pres || ['', 'unidad'].includes(String(pres.nombre ?? '').trim().toLowerCase()) || pres.nombre.trim().toLowerCase() === producto.nombre.trim().toLowerCase()
    ? producto.nombre
    : `${producto.nombre} - ${pres.nombre}`)

// el último costo pagado (con IGV, en soles) llevado a cómo se escriben los precios de esta orden
function precioSugerido(pres) {
    const costo = Number(pres?.ultimo_costo)
    if (!(costo > 0)) return ''
    let precio = form.igv_modo === 'mas_igv' ? costo / (1 + tasa.value) : costo
    if (enDolares.value) {
        if (!tcValido.value) return ''
        precio /= tcValido.value
    }
    return String(Math.round(precio * 100) / 100)
}

function agregarProducto(producto) {
    const pres = producto.presentaciones.find((p) => p.es_default) ?? producto.presentaciones[0]
    lineas.value.push({
        clave: ++siguienteClave,
        producto,
        presentacion_id: pres.id,
        descripcion: nombreConPresentacion(producto, pres),
        codigo_proveedor: '',
        unidad: pres.unidad ?? '',
        cantidad: 1,
        precio: precioSugerido(pres),
    })
    buscarProducto.value = ''
}

function agregarLibre() {
    const clave = ++siguienteClave
    lineas.value.push({ clave, producto: null, presentacion_id: null, descripcion: '', codigo_proveedor: '', unidad: esServicio.value ? 'SERV' : 'UND', cantidad: 1, precio: '' })
    nextTick(() => document.querySelector(`[data-orden-linea-descripcion="${clave}"]`)?.focus())
}

function alCambiarPresentacion(linea) {
    const pres = presentacionDe(linea)
    if (!pres) return
    linea.descripcion = nombreConPresentacion(linea.producto, pres)
    linea.unidad = pres.unidad ?? linea.unidad
}

function cambiarCantidad(linea, delta) {
    const nueva = Math.round((Number(linea.cantidad || 0) + delta) * 1000) / 1000
    if (nueva > 0) linea.cantidad = nueva
}

const numero = (v) => Number(String(v ?? '').replace(',', '.'))
const totalLinea = (l) => centimos(numero(l.cantidad) * numero(l.precio || 0))

// mismo cálculo que el servidor (OrdenCompraService::calcular)
const totales = computed(() => {
    const suma = centimos(lineas.value.reduce((s, l) => s + totalLinea(l), 0))
    if (form.igv_modo === 'incluido') {
        const base = centimos(suma / (1 + tasa.value))
        return { subtotal: base, igv: centimos(suma - base), total: suma }
    }
    if (form.igv_modo === 'sin_igv') return { subtotal: suma, igv: 0, total: suma }
    const igv = centimos(suma * tasa.value)
    return { subtotal: suma, igv, total: centimos(suma + igv) }
})

// ---- contenido al editar ----
for (const item of ini.items ?? []) {
    const producto = item.presentacion_id ? props.productos.find((p) => p.presentaciones.some((pres) => pres.id === item.presentacion_id)) : null
    lineas.value.push({
        clave: ++siguienteClave,
        // (si el producto ya no está activo, la línea queda como texto libre con su descripción)
        producto: producto ?? null,
        presentacion_id: producto ? item.presentacion_id : null,
        descripcion: item.descripcion ?? '',
        codigo_proveedor: item.codigo_proveedor ?? '',
        unidad: item.unidad ?? '',
        cantidad: item.cantidad,
        precio: String(item.precio_unitario),
    })
}

// ================= guardar =================
const motivoNoGuardar = computed(() => {
    if (!form.proveedor_id) return 'Elige el proveedor.'
    if (!lineas.value.length) return 'Agrega al menos una línea.'
    if (lineas.value.some((l) => !l.descripcion.trim())) return 'Escribe la descripción de cada línea.'
    if (lineas.value.some((l) => !(numero(l.cantidad) > 0))) return 'Hay líneas con cantidad 0.'
    if (lineas.value.some((l) => l.producto && !l.producto.permite_fraccion && !Number.isInteger(numero(l.cantidad)))) return 'Hay productos que no se compran por fracción.'
    if (lineas.value.some((l) => l.precio === '' || !(numero(l.precio) >= 0))) return 'Falta el precio de alguna línea.'
    if (enDolares.value && !tcValido.value) return 'Escribe el tipo de cambio (por ejemplo 3.75).'
    if (form.fecha_entrega && form.fecha_entrega < form.fecha_emision) return 'La entrega no puede ser antes de la fecha de la orden.'
    return ''
})

const errorLinea = (i) => Object.entries(form.errors).find(([campo]) => campo.startsWith(`items.${i}.`))?.[1] ?? ''

function guardar() {
    form.items = lineas.value.map((l) => ({
        presentacion_id: l.presentacion_id,
        descripcion: l.descripcion.trim() || null,
        codigo_proveedor: l.codigo_proveedor.trim() || null,
        unidad: String(l.unidad ?? '').trim() || null,
        cantidad: numero(l.cantidad),
        precio_unitario: numero(l.precio),
    }))

    const limpio = (v) => String(v ?? '').trim() || null
    form.transform((data) => ({
        ...data,
        fecha_entrega: data.fecha_entrega || null,
        tipo_cambio: enDolares.value ? tcValido.value : null,
        atencion: limpio(data.atencion),
        referencia_proveedor: limpio(data.referencia_proveedor),
        facturar_a: limpio(data.facturar_a),
        enviar_a: limpio(data.enviar_a),
        contacto_recepcion: limpio(data.contacto_recepcion),
        condicion_pago: limpio(data.condicion_pago),
        observaciones: limpio(data.observaciones),
    }))

    if (esEdicion.value) form.put(`/ordenes-compra/${props.orden.id}`, { preserveScroll: true })
    else form.post('/ordenes-compra', { preserveScroll: true })
}

const claseInput =
    'h-10 w-full rounded-xl border border-stone-300 bg-white px-3 text-sm placeholder-neutral-400 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/30 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:placeholder-neutral-500'
const claseLabel = 'mb-1 block text-sm font-medium'
const claseError = 'mt-1 text-xs text-red-600 dark:text-red-400'
const claseCelda =
    'h-10 w-full rounded-xl border border-stone-200 bg-white px-2.5 text-sm placeholder-neutral-400 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/20 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:placeholder-neutral-500'
const claseGrupo =
    'flex items-center overflow-hidden rounded-xl border border-stone-200 bg-white transition-colors focus-within:border-emerald-500 focus-within:ring-2 focus-within:ring-emerald-400/20 dark:border-neutral-700 dark:bg-neutral-950'
const claseBotonPaso =
    'grid h-full shrink-0 place-items-center text-[#64748B] transition-colors hover:bg-slate-100 hover:text-[#0F172A] active:bg-slate-200 disabled:pointer-events-none disabled:opacity-30 dark:text-neutral-400 dark:hover:bg-neutral-800 dark:hover:text-neutral-100'
const claseNumeroGrupo =
    'h-full w-full min-w-0 flex-1 bg-transparent text-center text-sm font-medium tabular-nums [appearance:textfield] placeholder:font-normal placeholder:text-neutral-400 focus:outline-none [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none'
const claseTarjeta = 'rounded-2xl border border-[#E2E8F0] bg-white p-5 sm:p-6 dark:border-neutral-800 dark:bg-neutral-900'
const claseTituloSeccion = 'mb-5 flex items-center gap-2.5 font-semibold tracking-tight'
const claseNumero = 'grid size-6 place-items-center rounded-lg bg-emerald-100 text-xs font-bold text-emerald-700 dark:bg-emerald-950/60 dark:text-emerald-400'
const claseSegmento = (activo) => (activo
    ? 'bg-white text-[#0F172A] shadow-sm dark:bg-neutral-950 dark:text-neutral-100'
    : 'text-[#64748B] hover:text-[#0F172A] dark:text-neutral-400 dark:hover:text-neutral-100')
</script>

<template>
    <AppLayout :titulo="esEdicion ? `Editar ${orden.codigo}` : (esServicio ? 'Nueva orden de servicio' : 'Nueva orden de compra')">
        <div>
            <!-- ============ Encabezado ============ -->
            <div class="mb-6 flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between">
                <div class="min-w-0">
                    <nav class="mb-2 flex flex-wrap items-center gap-1.5 text-xs text-[#64748B] dark:text-neutral-400">
                        <Link href="/dashboard" class="hover:text-[#0F172A] dark:hover:text-neutral-100">Inicio</Link>
                        <ChevronRight class="size-3.5" />
                        <Link href="/ordenes-compra" class="hover:text-[#0F172A] dark:hover:text-neutral-100">Órdenes de compra</Link>
                        <ChevronRight class="size-3.5" />
                        <span class="text-[#0F172A] dark:text-neutral-200">{{ esEdicion ? orden.codigo : 'Nueva' }}</span>
                    </nav>
                    <div class="flex items-center gap-3">
                        <div class="grid size-11 shrink-0 place-items-center rounded-xl bg-emerald-100 text-emerald-600 dark:bg-emerald-950/60 dark:text-emerald-400">
                            <ClipboardCheck class="size-6" />
                        </div>
                        <div class="min-w-0">
                            <h1 class="text-2xl font-bold tracking-tight">
                                {{ esEdicion ? `Editar ${esServicio ? 'orden de servicio' : 'orden de compra'} ${orden.codigo}` : (esServicio ? 'Nueva orden de servicio' : 'Nueva orden de compra') }}
                            </h1>
                            <p class="text-sm text-[#64748B] dark:text-neutral-400">
                                Pide a tu proveedor lo que necesitas por escrito. No mueve stock, caja ni deudas: cuando llegue, la conviertes en compra.
                            </p>
                        </div>
                    </div>
                </div>
                <div class="hidden shrink-0 gap-2 lg:flex">
                    <Link
                        href="/ordenes-compra"
                        class="inline-flex h-11 items-center gap-2 rounded-xl border border-[#E2E8F0] bg-white px-4 text-sm font-medium hover:bg-slate-50 dark:border-neutral-700 dark:bg-neutral-900 dark:hover:bg-neutral-800"
                    >
                        <X class="size-4" />
                        Cancelar
                    </Link>
                </div>
            </div>

            <div class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_340px]">
                <div class="min-w-0 space-y-6">
                    <!-- ============ 1. Proveedor y condiciones ============ -->
                    <section :class="claseTarjeta">
                        <h2 :class="claseTituloSeccion"><span :class="claseNumero">1</span> Proveedor y condiciones</h2>

                        <div class="grid gap-4 md:grid-cols-2 [&>*]:min-w-0">
                            <!-- Tipo (solo al crear: la numeración es por tipo) -->
                            <div class="md:col-span-2" data-orden-tipo>
                                <label :class="claseLabel">¿Qué le pides?</label>
                                <div class="grid grid-cols-2 gap-1 rounded-xl bg-stone-100 p-1 dark:bg-neutral-800">
                                    <button
                                        v-for="t in [{ v: 'compra', t: 'Bienes · Orden de compra', c: 'Bienes (OC)' }, { v: 'servicio', t: 'Un servicio · Orden de servicio', c: 'Servicio (OS)' }]"
                                        :key="t.v"
                                        type="button"
                                        class="h-9 min-w-0 truncate rounded-lg px-2 text-sm font-medium transition-colors disabled:cursor-not-allowed"
                                        :class="[claseSegmento(form.tipo === t.v), esEdicion && form.tipo !== t.v ? 'opacity-40' : '']"
                                        :disabled="esEdicion"
                                        :aria-pressed="form.tipo === t.v"
                                        :data-orden-tipo-opcion="t.v"
                                        @click="form.tipo = t.v"
                                    >
                                        <span class="hidden sm:inline">{{ t.t }}</span>
                                        <span class="sm:hidden">{{ t.c }}</span>
                                    </button>
                                </div>
                                <p v-if="esEdicion" class="mt-1 text-xs text-[#94A3B8]">El tipo no se cambia al editar: cada tipo lleva su propia numeración.</p>
                            </div>

                            <!-- Proveedor -->
                            <div class="md:col-span-2" data-orden-proveedor>
                                <label :class="claseLabel">Proveedor *</label>
                                <div v-if="proveedor" class="flex items-center gap-3 rounded-xl border border-emerald-200 bg-emerald-50/60 p-3 dark:border-emerald-900/60 dark:bg-emerald-950/20" data-orden-proveedor-elegido>
                                    <div class="grid size-10 shrink-0 place-items-center rounded-xl bg-white text-emerald-600 dark:bg-neutral-900 dark:text-emerald-400">
                                        <Building2 class="size-5" />
                                    </div>
                                    <div class="min-w-0 flex-1">
                                        <p class="truncate text-sm font-semibold">{{ proveedor.razon_social }}</p>
                                        <p class="truncate text-xs text-[#64748B] dark:text-neutral-400">
                                            {{ proveedor.ruc ? `RUC ${proveedor.ruc}` : 'Sin RUC' }}
                                            <template v-if="proveedor.direccion"> · {{ proveedor.direccion }}</template>
                                        </p>
                                    </div>
                                    <button
                                        type="button"
                                        class="rounded-lg p-1.5 text-[#64748B] hover:bg-white hover:text-red-600 dark:hover:bg-neutral-900 dark:hover:text-red-400"
                                        title="Cambiar proveedor"
                                        aria-label="Cambiar proveedor"
                                        @click="quitarProveedor"
                                    >
                                        <X class="size-4" />
                                    </button>
                                </div>
                                <div v-else class="flex gap-2">
                                    <div class="relative min-w-0 flex-1">
                                        <Search class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-neutral-400" />
                                        <input
                                            v-model="buscarProveedor"
                                            autocomplete="off"
                                            @focus="abrirProveedor" @blur="cerrarProveedor" @keydown.esc="cerrarProveedor"
                                            type="text"
                                            placeholder="Buscar por RUC o razón social..."
                                            :class="[claseInput, 'pl-9', form.errors.proveedor_id && '!border-red-400']"
                                            data-orden-buscar-proveedor
                                            @keydown.enter.prevent
                                        />
                                        <LoaderCircle v-if="buscandoProveedor" class="absolute top-1/2 right-3 size-4 -translate-y-1/2 animate-spin text-neutral-400" />
                                        <div
                                            v-if="resultadosProveedor.length"
                                            @mousedown.prevent
                                            class="absolute top-11 right-0 left-0 scroll-fino z-20 max-h-72 overflow-y-auto rounded-xl border border-stone-200 bg-white shadow-lg dark:border-neutral-700 dark:bg-neutral-800"
                                        >
                                            <p v-if="recientesProveedor" class="px-3.5 pt-2.5 pb-1 text-[11px] font-semibold tracking-wide text-neutral-400 uppercase dark:text-neutral-500" data-recientes>Proveedores recientes</p>
                                            <button
                                                v-for="p in resultadosProveedor"
                                                :key="p.id"
                                                type="button"
                                                class="block w-full px-3.5 py-2.5 text-left text-sm hover:bg-stone-50 dark:hover:bg-neutral-700"
                                                :data-orden-proveedor-opcion="p.razon_social"
                                                @click="elegirProveedor(p)"
                                            >
                                                <span class="font-medium">{{ p.razon_social }}</span>
                                                <span v-if="p.ruc" class="ml-2 text-xs text-neutral-500 dark:text-neutral-400">{{ p.ruc }}</span>
                                            </button>
                                        </div>
                                    </div>
                                    <button
                                        v-if="puede('proveedores.gestionar')"
                                        type="button"
                                        class="inline-flex h-10 shrink-0 items-center gap-1.5 rounded-xl border border-stone-300 px-3 text-sm font-medium hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800"
                                        data-orden-nuevo-proveedor
                                        @click="abrirModalProveedor"
                                    >
                                        <Plus class="size-4" />
                                        <span class="hidden sm:inline">Nuevo proveedor</span>
                                        <span class="sm:hidden">Nuevo</span>
                                    </button>
                                </div>
                                <p v-if="form.errors.proveedor_id" :class="claseError">{{ form.errors.proveedor_id }}</p>
                            </div>

                            <div class="grid grid-cols-2 gap-3 md:col-span-2 lg:col-span-1">
                                <div class="min-w-0">
                                    <label :class="claseLabel" for="oc_fecha">Fecha *</label>
                                    <input id="oc_fecha" v-model="form.fecha_emision" type="date" :class="claseInput" />
                                    <p v-if="form.errors.fecha_emision" :class="claseError">{{ form.errors.fecha_emision }}</p>
                                </div>
                                <div class="min-w-0">
                                    <label :class="claseLabel" for="oc_entrega">{{ esServicio ? 'Fecha del servicio' : 'Entrega' }}</label>
                                    <input id="oc_entrega" v-model="form.fecha_entrega" type="date" :min="form.fecha_emision" :class="claseInput" data-orden-entrega />
                                    <p v-if="form.errors.fecha_entrega" :class="claseError">{{ form.errors.fecha_entrega }}</p>
                                </div>
                            </div>

                            <!-- Moneda y tipo de cambio referencial -->
                            <div class="md:col-span-2 lg:col-span-1" data-orden-moneda>
                                <label :class="claseLabel">Moneda</label>
                                <div class="grid grid-cols-2 gap-1 rounded-xl bg-stone-100 p-1 dark:bg-neutral-800">
                                    <button
                                        v-for="m in [{ v: 'PEN', t: 'Soles (S/)' }, { v: 'USD', t: 'Dólares (US$)' }]"
                                        :key="m.v"
                                        type="button"
                                        class="h-8 rounded-lg text-sm font-medium transition-colors"
                                        :class="claseSegmento(form.moneda === m.v)"
                                        :aria-pressed="form.moneda === m.v"
                                        :data-moneda="m.v"
                                        @click="form.moneda = m.v"
                                    >
                                        {{ m.t }}
                                    </button>
                                </div>
                            </div>

                            <div v-if="enDolares" class="md:col-span-2" data-orden-tc>
                                <div class="flex flex-wrap items-center gap-x-3 gap-y-2 rounded-xl bg-slate-50 p-3 dark:bg-neutral-950/60">
                                    <label class="text-sm font-medium" for="oc_tc">Tipo de cambio</label>
                                    <div :class="[claseGrupo, 'h-10 w-32 px-2.5', !tcValido && '!border-amber-400']">
                                        <span class="text-xs text-[#94A3B8]">S/</span>
                                        <input
                                            id="oc_tc"
                                            v-model="form.tipo_cambio"
                                            type="text"
                                            inputmode="decimal"
                                            autocomplete="off"
                                            placeholder="3.75"
                                            :class="[claseNumeroGrupo, 'text-right']"
                                            data-orden-tc-input
                                            @focus="$event.target.select()"
                                        />
                                    </div>
                                    <p class="min-w-0 flex-1 text-xs text-[#64748B] dark:text-neutral-400">
                                        <template v-if="tipoCambio">De referencia; hoy SUNAT publica S/ {{ Number(tipoCambio).toFixed(3) }}.</template>
                                        <template v-else>Hoy no se pudo traer el de SUNAT: escríbelo.</template>
                                        Al convertir la orden en compra, todo se pasa a soles.
                                    </p>
                                </div>
                                <p v-if="form.errors.tipo_cambio" :class="claseError">{{ form.errors.tipo_cambio }}</p>
                            </div>

                            <!-- Cómo van los precios -->
                            <div class="md:col-span-2" data-orden-igv>
                                <label :class="claseLabel">Los precios de la orden van</label>
                                <div class="grid grid-cols-3 gap-1 rounded-xl bg-stone-100 p-1 dark:bg-neutral-800">
                                    <button
                                        v-for="m in MODOS_IGV"
                                        :key="m.v"
                                        type="button"
                                        class="h-8 min-w-0 truncate rounded-lg px-1 text-sm font-medium transition-colors"
                                        :class="claseSegmento(form.igv_modo === m.v)"
                                        :aria-pressed="form.igv_modo === m.v"
                                        :data-igv-modo="m.v"
                                        @click="form.igv_modo = m.v"
                                    >
                                        {{ m.t }}
                                    </button>
                                </div>
                                <p class="mt-1 text-xs text-[#64748B] dark:text-neutral-400">{{ modoElegido?.ayuda }}</p>
                            </div>

                            <div class="min-w-0">
                                <label :class="claseLabel" for="oc_atencion">Atención <span class="font-normal text-[#94A3B8]">(persona del proveedor)</span></label>
                                <input id="oc_atencion" v-model="form.atencion" type="text" maxlength="150" :class="claseInput" placeholder="Ej. César Oliveros" data-orden-atencion />
                                <p v-if="form.errors.atencion" :class="claseError">{{ form.errors.atencion }}</p>
                            </div>
                            <div class="min-w-0">
                                <label :class="claseLabel" for="oc_ref">N.º de cotización del proveedor</label>
                                <input id="oc_ref" v-model="form.referencia_proveedor" type="text" maxlength="50" :class="claseInput" placeholder="Opcional" data-orden-referencia />
                                <p v-if="form.errors.referencia_proveedor" :class="claseError">{{ form.errors.referencia_proveedor }}</p>
                            </div>
                            <div class="min-w-0 md:col-span-2">
                                <label :class="claseLabel" for="oc_condicion">Condición de pago</label>
                                <input id="oc_condicion" v-model="form.condicion_pago" type="text" maxlength="100" :class="claseInput" placeholder="Ej. Crédito 30 días" data-orden-condicion />
                                <div class="mt-1.5 flex flex-wrap gap-1.5">
                                    <button
                                        v-for="c in CONDICIONES"
                                        :key="c"
                                        type="button"
                                        class="h-8 rounded-lg border px-2.5 text-xs font-medium transition-colors"
                                        :class="form.condicion_pago === c
                                            ? 'border-emerald-600 bg-emerald-600 text-white'
                                            : 'border-stone-300 hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800'"
                                        @click="form.condicion_pago = c"
                                    >
                                        {{ c }}
                                    </button>
                                </div>
                                <p v-if="form.errors.condicion_pago" :class="claseError">{{ form.errors.condicion_pago }}</p>
                            </div>
                        </div>
                    </section>

                    <!-- ============ 2. Líneas ============ -->
                    <section :class="claseTarjeta">
                        <h2 :class="claseTituloSeccion"><span :class="claseNumero">2</span> {{ esServicio ? 'Servicios y materiales' : 'Productos' }} a pedir</h2>

                        <!-- celular: una tarjeta por línea -->
                        <div v-if="lineas.length" class="space-y-3 md:hidden">
                            <div
                                v-for="(linea, i) in lineas"
                                :key="linea.clave"
                                class="rounded-2xl border border-[#E2E8F0] p-3 dark:border-neutral-800"
                                :data-orden-linea="i"
                            >
                                <div class="flex items-start gap-2">
                                    <div class="grid size-9 shrink-0 place-items-center overflow-hidden rounded-xl bg-[#F8FAFC] text-[#CBD5E1] dark:bg-neutral-800 dark:text-neutral-600">
                                        <img v-if="linea.producto?.imagen_url" :src="linea.producto.imagen_url" :alt="linea.producto.nombre" class="size-full bg-white object-contain" />
                                        <Package v-else-if="linea.producto" class="size-4" />
                                        <PenLine v-else class="size-4" />
                                    </div>
                                    <div class="min-w-0 flex-1">
                                        <input
                                            v-model="linea.descripcion"
                                            type="text"
                                            maxlength="250"
                                            :placeholder="esServicio ? 'Describe el servicio' : 'Describe el producto'"
                                            :class="[claseCelda, 'text-base', !linea.descripcion.trim() && '!border-amber-300']"
                                            :data-orden-linea-descripcion="linea.clave"
                                        />
                                        <p class="mt-1 truncate text-[11px] text-[#94A3B8]">{{ linea.producto ? `De tu catálogo · ${linea.producto.codigo_interno ?? ''}` : 'Sin producto: lo enlazas al convertir en compra' }}</p>
                                    </div>
                                    <button
                                        type="button"
                                        class="grid size-9 shrink-0 place-items-center rounded-lg text-neutral-400 hover:bg-red-50 hover:text-red-600 dark:hover:bg-red-950/40 dark:hover:text-red-400"
                                        :aria-label="`Quitar línea ${i + 1}`"
                                        @click="lineas.splice(i, 1)"
                                    >
                                        <Trash2 class="size-4" />
                                    </button>
                                </div>

                                <select
                                    v-if="linea.producto && linea.producto.presentaciones.length > 1"
                                    v-model="linea.presentacion_id"
                                    aria-label="Presentación"
                                    :class="[claseCelda, 'mt-2 text-base']"
                                    @change="alCambiarPresentacion(linea)"
                                >
                                    <option v-for="pres in linea.producto.presentaciones" :key="pres.id" :value="pres.id">{{ pres.nombre }}</option>
                                </select>

                                <div class="mt-2 grid grid-cols-2 gap-2">
                                    <label class="block min-w-0">
                                        <span class="mb-1 block text-xs text-[#64748B] dark:text-neutral-400">Código del proveedor</span>
                                        <input v-model="linea.codigo_proveedor" type="text" maxlength="60" placeholder="Part #" :class="[claseCelda, 'font-mono text-base']" :data-orden-linea-codigo="linea.clave" />
                                    </label>
                                    <label class="block min-w-0">
                                        <span class="mb-1 block text-xs text-[#64748B] dark:text-neutral-400">Unidad</span>
                                        <input v-model="linea.unidad" type="text" maxlength="20" placeholder="UND" :class="[claseCelda, 'text-base uppercase']" />
                                    </label>
                                </div>

                                <div class="mt-2 grid grid-cols-2 gap-2">
                                    <div class="min-w-0">
                                        <span class="mb-1 block text-xs text-[#64748B] dark:text-neutral-400">Cantidad</span>
                                        <div :class="[claseGrupo, 'h-11']">
                                            <button type="button" :class="[claseBotonPaso, 'w-10']" aria-label="Restar" :disabled="numero(linea.cantidad) <= 1" @click="cambiarCantidad(linea, -1)">
                                                <Minus class="size-4" />
                                            </button>
                                            <input v-model="linea.cantidad" type="number" inputmode="decimal" step="any" min="0" aria-label="Cantidad" :class="[claseNumeroGrupo, 'text-base']" @focus="$event.target.select()" />
                                            <button type="button" :class="[claseBotonPaso, 'w-10']" aria-label="Sumar" @click="cambiarCantidad(linea, 1)">
                                                <Plus class="size-4" />
                                            </button>
                                        </div>
                                    </div>
                                    <div class="min-w-0">
                                        <span class="mb-1 block text-xs text-[#64748B] dark:text-neutral-400">Precio unit.</span>
                                        <div :class="[claseGrupo, 'h-11 px-3', linea.precio === '' && '!border-amber-300']">
                                            <span class="text-sm text-[#94A3B8]">{{ simbolo }}</span>
                                            <input v-model="linea.precio" type="text" inputmode="decimal" autocomplete="off" placeholder="0.00" aria-label="Precio unitario" :class="[claseNumeroGrupo, 'text-right text-base']" :data-orden-linea-precio="linea.clave" @focus="$event.target.select()" />
                                        </div>
                                    </div>
                                </div>
                                <div class="mt-3 flex items-center justify-between border-t border-[#F1F5F9] pt-3 text-sm dark:border-neutral-800">
                                    <span class="text-[#64748B] dark:text-neutral-400">Total de la línea</span>
                                    <span class="text-base font-bold tabular-nums">{{ dinero(totalLinea(linea)) }}</span>
                                </div>
                                <p v-if="errorLinea(i)" :class="claseError">{{ errorLinea(i) }}</p>
                            </div>
                        </div>

                        <!-- PC y tablet: tabla -->
                        <div v-if="lineas.length" class="-mx-5 hidden overflow-x-auto sm:-mx-6 md:block scroll-fino">
                            <table class="w-full min-w-[44rem] text-left text-sm">
                                <thead class="border-y border-[#E2E8F0] bg-slate-50 text-xs text-[#64748B] dark:border-neutral-800 dark:bg-neutral-950/50 dark:text-neutral-400">
                                    <tr>
                                        <th class="py-2.5 pl-5 font-semibold sm:pl-6">Descripción y código del proveedor</th>
                                        <th class="w-20 px-2 py-2.5 font-semibold">Unid.</th>
                                        <th class="w-32 px-2 py-2.5 text-center font-semibold">Cantidad</th>
                                        <th class="w-32 px-2 py-2.5 text-right font-semibold">Precio unit.</th>
                                        <th class="w-28 px-2 py-2.5 text-right font-semibold">Total</th>
                                        <th class="w-12 py-2.5 pr-5 sm:pr-6" />
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-[#F1F5F9] dark:divide-neutral-800">
                                    <tr v-for="(linea, i) in lineas" :key="linea.clave" class="align-top" :data-orden-linea="i">
                                        <td class="py-3 pl-5 sm:pl-6">
                                            <div class="flex min-w-56 items-start gap-2.5">
                                                <div class="mt-0.5 grid size-9 shrink-0 place-items-center overflow-hidden rounded-xl bg-[#F8FAFC] text-[#CBD5E1] dark:bg-neutral-800 dark:text-neutral-600" :title="linea.producto ? 'De tu catálogo' : 'Texto libre: lo enlazas a un producto al convertir en compra'">
                                                    <img v-if="linea.producto?.imagen_url" :src="linea.producto.imagen_url" :alt="linea.producto.nombre" class="size-full bg-white object-contain" />
                                                    <Package v-else-if="linea.producto" class="size-4" />
                                                    <PenLine v-else class="size-4" />
                                                </div>
                                                <div class="min-w-0 flex-1">
                                                    <input
                                                        v-model="linea.descripcion"
                                                        type="text"
                                                        maxlength="250"
                                                        :placeholder="esServicio ? 'Describe el servicio' : 'Describe el producto'"
                                                        :class="[claseCelda, !linea.descripcion.trim() && '!border-amber-300']"
                                                        :data-orden-linea-descripcion="linea.clave"
                                                    />
                                                    <div class="mt-1.5 flex flex-wrap items-center gap-2">
                                                        <input
                                                            v-model="linea.codigo_proveedor"
                                                            type="text"
                                                            maxlength="60"
                                                            placeholder="Cód. proveedor (Part #)"
                                                            aria-label="Código del proveedor"
                                                            class="h-8 w-44 rounded-lg border border-stone-200 bg-white px-2 font-mono text-xs placeholder:font-sans placeholder-neutral-400 focus:border-emerald-500 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950"
                                                            :data-orden-linea-codigo="linea.clave"
                                                        />
                                                        <select
                                                            v-if="linea.producto && linea.producto.presentaciones.length > 1"
                                                            v-model="linea.presentacion_id"
                                                            aria-label="Presentación"
                                                            class="h-8 max-w-full rounded-lg border border-stone-200 bg-white pr-6 pl-2 text-xs font-medium focus:border-emerald-500 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950"
                                                            @change="alCambiarPresentacion(linea)"
                                                        >
                                                            <option v-for="pres in linea.producto.presentaciones" :key="pres.id" :value="pres.id">{{ pres.nombre }}</option>
                                                        </select>
                                                        <span class="truncate text-[11px] text-[#94A3B8]">{{ linea.producto ? 'De tu catálogo' : 'Sin producto' }}</span>
                                                    </div>
                                                    <p v-if="errorLinea(i)" :class="claseError">{{ errorLinea(i) }}</p>
                                                </div>
                                            </div>
                                        </td>
                                        <td class="px-2 py-3">
                                            <input v-model="linea.unidad" type="text" maxlength="20" placeholder="UND" :class="[claseCelda, 'uppercase']" />
                                        </td>
                                        <td class="px-2 py-3">
                                            <div :class="[claseGrupo, 'h-10']">
                                                <button type="button" :class="[claseBotonPaso, 'w-8']" aria-label="Restar" title="Restar" :disabled="numero(linea.cantidad) <= 1" @click="cambiarCantidad(linea, -1)">
                                                    <Minus class="size-3.5" />
                                                </button>
                                                <input v-model="linea.cantidad" type="number" step="any" min="0" aria-label="Cantidad" :class="claseNumeroGrupo" @focus="$event.target.select()" />
                                                <button type="button" :class="[claseBotonPaso, 'w-8']" aria-label="Sumar" title="Sumar" @click="cambiarCantidad(linea, 1)">
                                                    <Plus class="size-3.5" />
                                                </button>
                                            </div>
                                        </td>
                                        <td class="px-2 py-3">
                                            <div :class="[claseGrupo, 'h-10 px-2.5', linea.precio === '' && '!border-amber-300']">
                                                <span class="text-xs text-[#94A3B8]">{{ simbolo }}</span>
                                                <input v-model="linea.precio" type="text" inputmode="decimal" autocomplete="off" placeholder="0.00" aria-label="Precio unitario" :class="[claseNumeroGrupo, 'text-right']" :data-orden-linea-precio="linea.clave" @focus="$event.target.select()" />
                                            </div>
                                        </td>
                                        <td class="px-2 py-3 pt-5 text-right font-bold whitespace-nowrap tabular-nums">{{ dinero(totalLinea(linea)) }}</td>
                                        <td class="py-3 pr-5 text-right sm:pr-6">
                                            <button
                                                type="button"
                                                class="inline-grid size-9 place-items-center rounded-lg text-neutral-400 transition-colors hover:bg-red-50 hover:text-red-600 dark:hover:bg-red-950/40 dark:hover:text-red-400"
                                                title="Quitar"
                                                :aria-label="`Quitar línea ${i + 1}`"
                                                @click="lineas.splice(i, 1)"
                                            >
                                                <Trash2 class="size-4" />
                                            </button>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <!-- Agregar: del catálogo o una línea libre -->
                        <div :class="lineas.length ? 'mt-4' : ''">
                            <div v-if="!lineas.length" class="mb-3 rounded-xl border border-dashed border-[#CBD5E1] px-4 py-8 text-center dark:border-neutral-700">
                                <Package class="mx-auto mb-2 size-8 text-[#CBD5E1] dark:text-neutral-600" />
                                <p class="text-sm font-medium">Aún no agregas líneas</p>
                                <p class="text-xs text-[#64748B] dark:text-neutral-400">Busca en tu catálogo o escribe lo que necesitas, aunque no lo tengas registrado.</p>
                            </div>
                            <div class="flex flex-col gap-2 sm:flex-row">
                                <div class="relative min-w-0 flex-1">
                                    <Plus class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-emerald-600" />
                                    <input
                                        v-model="buscarProducto"
                                        type="text"
                                        placeholder="Agregar de tu catálogo: nombre, código o código de barras..."
                                        :class="[claseInput, 'h-11 border-emerald-300 pl-10 dark:border-emerald-900']"
                                        data-orden-buscar-producto
                                        @keydown.enter.prevent="resultadosProducto.length === 1 && agregarProducto(resultadosProducto[0])"
                                    />
                                    <div
                                        v-if="resultadosProducto.length"
                                        class="absolute top-full right-0 left-0 z-20 mt-1 overflow-hidden rounded-xl border border-stone-200 bg-white shadow-lg dark:border-neutral-700 dark:bg-neutral-800"
                                    >
                                        <button
                                            v-for="p in resultadosProducto"
                                            :key="p.id"
                                            type="button"
                                            class="flex w-full items-center gap-3 px-3.5 py-2.5 text-left text-sm hover:bg-stone-50 dark:hover:bg-neutral-700"
                                            :data-orden-producto-opcion="p.nombre"
                                            @click="agregarProducto(p)"
                                        >
                                            <span class="grid size-9 shrink-0 place-items-center overflow-hidden rounded-lg bg-[#F8FAFC] text-neutral-400 dark:bg-neutral-900">
                                                <img v-if="p.imagen_url" :src="p.imagen_url" :alt="p.nombre" loading="lazy" class="size-full bg-white object-contain" />
                                                <Package v-else class="size-4" />
                                            </span>
                                            <span class="min-w-0 flex-1 truncate font-medium">{{ p.nombre }}</span>
                                            <span class="shrink-0 font-mono text-xs text-neutral-500 dark:text-neutral-400">{{ p.codigo_interno }}</span>
                                        </button>
                                    </div>
                                </div>
                                <button
                                    type="button"
                                    class="inline-flex h-11 shrink-0 items-center justify-center gap-2 rounded-xl border border-stone-300 px-4 text-sm font-medium hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800"
                                    data-orden-agregar-libre
                                    @click="agregarLibre"
                                >
                                    <PenLine class="size-4" />
                                    Escribir una línea
                                </button>
                            </div>
                        </div>

                        <p v-if="form.errors.items" :class="claseError">{{ form.errors.items }}</p>

                        <p class="mt-4 flex items-start gap-2 rounded-xl bg-indigo-50 px-3 py-2.5 text-xs text-indigo-800 dark:bg-indigo-500/10 dark:text-indigo-300">
                            <Info class="mt-0.5 size-4 shrink-0" />
                            <span>
                                Precios {{ form.igv_modo === 'mas_igv' ? 'sin IGV (se suma al final)' : form.igv_modo === 'incluido' ? 'con IGV incluido' : 'sin IGV' }}, en {{ enDolares ? 'dólares' : 'soles' }}.
                                Las líneas escritas a mano no necesitan estar en tu catálogo: al convertir la orden en compra eliges a qué producto corresponde cada una
                                <template v-if="esServicio"> (un servicio es un producto que no controla stock)</template>.
                            </span>
                        </p>
                    </section>

                    <!-- ============ 3. Facturación y entrega ============ -->
                    <section :class="claseTarjeta">
                        <h2 :class="claseTituloSeccion"><span :class="claseNumero">3</span> Facturación y entrega</h2>
                        <div class="grid gap-4 md:grid-cols-2 [&>*]:min-w-0">
                            <div class="min-w-0">
                                <label :class="claseLabel" for="oc_facturar">Facturar a</label>
                                <textarea id="oc_facturar" v-model="form.facturar_a" rows="2" maxlength="300" :class="[claseInput, 'h-auto py-2']" placeholder="Razón social, RUC y dirección" data-orden-facturar />
                                <p v-if="form.errors.facturar_a" :class="claseError">{{ form.errors.facturar_a }}</p>
                            </div>
                            <div class="min-w-0">
                                <label :class="claseLabel" for="oc_enviar">{{ esServicio ? 'Lugar del servicio' : 'Enviar a' }}</label>
                                <textarea id="oc_enviar" v-model="form.enviar_a" rows="2" maxlength="300" :class="[claseInput, 'h-auto py-2']" placeholder="Dirección de entrega y teléfono" data-orden-enviar />
                                <p v-if="form.errors.enviar_a" :class="claseError">{{ form.errors.enviar_a }}</p>
                            </div>
                            <div class="min-w-0">
                                <label :class="claseLabel" for="oc_recibe">Quién recibe</label>
                                <input id="oc_recibe" v-model="form.contacto_recepcion" type="text" maxlength="100" :class="claseInput" placeholder="Nombre y celular" />
                                <p v-if="form.errors.contacto_recepcion" :class="claseError">{{ form.errors.contacto_recepcion }}</p>
                            </div>
                            <div class="min-w-0 md:col-span-2">
                                <label :class="claseLabel" for="oc_obs">Observaciones <span class="font-normal text-[#94A3B8]">(salen en el PDF)</span></label>
                                <textarea id="oc_obs" v-model="form.observaciones" rows="3" maxlength="1000" :class="[claseInput, 'h-auto py-2']" placeholder="Ej. Entregar con guía de remisión. Horario de recepción de 8 a. m. a 5 p. m." />
                                <p v-if="form.errors.observaciones" :class="claseError">{{ form.errors.observaciones }}</p>
                            </div>
                        </div>
                    </section>
                </div>

                <!-- ============ Resumen ============ -->
                <aside class="space-y-4 lg:sticky lg:top-20">
                    <section :class="claseTarjeta">
                        <h2 class="mb-4 font-semibold tracking-tight">Resumen</h2>
                        <dl class="space-y-2.5 text-sm">
                            <div class="flex justify-between gap-3">
                                <dt class="text-[#64748B] dark:text-neutral-400">Líneas</dt>
                                <dd class="font-medium tabular-nums">{{ lineas.length }}</dd>
                            </div>
                            <template v-if="form.igv_modo !== 'sin_igv'">
                                <div class="flex justify-between gap-3">
                                    <dt class="text-[#64748B] dark:text-neutral-400">Sub total</dt>
                                    <dd class="font-medium tabular-nums" data-orden-subtotal>{{ dinero(totales.subtotal) }}</dd>
                                </div>
                                <div class="flex justify-between gap-3">
                                    <dt class="text-[#64748B] dark:text-neutral-400">IGV {{ tasaIgv }} %</dt>
                                    <dd class="font-medium tabular-nums" data-orden-igv-monto>{{ dinero(totales.igv) }}</dd>
                                </div>
                            </template>
                        </dl>
                        <div class="mt-4 flex items-baseline justify-between gap-3 border-t border-[#E2E8F0] pt-4 dark:border-neutral-800">
                            <span class="text-base font-semibold">Total</span>
                            <span class="text-2xl font-bold tracking-tight tabular-nums" data-orden-total>{{ dinero(totales.total) }}</span>
                        </div>
                        <p v-if="enDolares && tcValido" class="mt-1 text-right text-xs text-[#64748B] dark:text-neutral-400">
                            ≈ {{ formatoMoneda(centimos(totales.total * tcValido), 'PEN', { miles: true }) }} al tipo de cambio {{ tcValido.toFixed(3) }}
                        </p>

                        <div class="mt-4 rounded-xl bg-slate-50 p-3 text-xs text-[#475569] dark:bg-neutral-950/60 dark:text-neutral-300">
                            <p class="flex items-start gap-2">
                                <Info class="mt-0.5 size-4 shrink-0 text-emerald-600 dark:text-emerald-400" />
                                No mueve stock, caja ni deudas. Al guardar podrás descargarla en PDF y enviarla por WhatsApp o correo.
                            </p>
                        </div>

                        <p v-if="motivoNoGuardar" class="mt-3 text-xs font-medium text-amber-700 dark:text-amber-400" data-orden-motivo>{{ motivoNoGuardar }}</p>

                        <button
                            type="button"
                            :disabled="!!motivoNoGuardar || form.processing"
                            class="mt-4 inline-flex h-12 w-full items-center justify-center gap-2 rounded-xl bg-emerald-600 px-6 text-base font-semibold text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-50"
                            data-orden-guardar
                            @click="guardar"
                        >
                            {{ form.processing ? 'Guardando...' : esEdicion ? 'Guardar cambios' : 'Emitir orden' }}
                        </button>
                        <Link
                            href="/ordenes-compra"
                            class="mt-2 flex h-10 items-center justify-center rounded-xl text-sm font-medium text-[#64748B] hover:bg-slate-50 lg:hidden dark:text-neutral-400 dark:hover:bg-neutral-800"
                        >
                            Cancelar
                        </Link>
                    </section>
                </aside>
            </div>
        </div>

        <!-- Modal nuevo proveedor -->
        <Teleport to="body">
            <div v-if="modalProveedor" class="fixed inset-0 z-50 grid place-items-center overflow-y-auto p-4">
                <div class="fixed inset-0 bg-neutral-950/60" @click="modalProveedor = false" />
                <form
                    class="relative w-full max-w-md rounded-2xl border border-stone-200 bg-white p-6 text-neutral-900 shadow-xl dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-100"
                    data-orden-modal-proveedor
                    @submit.prevent="guardarProveedor"
                >
                    <div class="mb-4 flex items-center justify-between">
                        <h3 class="font-semibold tracking-tight">Nuevo proveedor</h3>
                        <button type="button" class="rounded-lg p-1.5 text-neutral-400 hover:bg-stone-100 hover:text-neutral-700 dark:hover:bg-neutral-800 dark:hover:text-neutral-200" aria-label="Cerrar" @click="modalProveedor = false">
                            <X class="size-5" />
                        </button>
                    </div>
                    <div class="space-y-4">
                        <div>
                            <label :class="claseLabel" for="np_ruc">RUC</label>
                            <div class="relative">
                                <input id="np_ruc" v-model="nuevoProveedor.ruc" type="text" maxlength="11" inputmode="numeric" :class="[claseInput, 'pr-11']" placeholder="20123456789" @blur="consultarRuc" />
                                <button type="button" class="absolute top-1/2 right-2 grid size-8 -translate-y-1/2 place-items-center rounded-lg text-neutral-400 hover:bg-stone-100 hover:text-emerald-600 dark:hover:bg-neutral-800 dark:hover:text-emerald-400" title="Buscar en SUNAT" :disabled="consultandoRuc" @click="consultarRuc">
                                    <LoaderCircle v-if="consultandoRuc" class="size-4 animate-spin" />
                                    <Search v-else class="size-4" />
                                </button>
                            </div>
                            <p v-if="erroresProveedor.ruc" :class="claseError">{{ erroresProveedor.ruc[0] }}</p>
                        </div>
                        <div>
                            <label :class="claseLabel" for="np_razon">Razón social *</label>
                            <input id="np_razon" v-model="nuevoProveedor.razon_social" type="text" :class="claseInput" />
                            <p v-if="erroresProveedor.razon_social" :class="claseError">{{ erroresProveedor.razon_social[0] }}</p>
                        </div>
                        <div>
                            <label :class="claseLabel" for="np_direccion">Dirección</label>
                            <input id="np_direccion" v-model="nuevoProveedor.direccion" type="text" maxlength="250" :class="claseInput" />
                            <p v-if="erroresProveedor.direccion" :class="claseError">{{ erroresProveedor.direccion[0] }}</p>
                        </div>
                        <div class="grid grid-cols-2 gap-3">
                            <div class="min-w-0">
                                <label :class="claseLabel" for="np_contacto">Contacto</label>
                                <input id="np_contacto" v-model="nuevoProveedor.contacto" type="text" maxlength="150" :class="claseInput" />
                            </div>
                            <div class="min-w-0">
                                <label :class="claseLabel" for="np_telefono">Teléfono</label>
                                <input id="np_telefono" v-model="nuevoProveedor.telefono" type="text" maxlength="20" :class="claseInput" />
                            </div>
                        </div>
                        <div>
                            <label :class="claseLabel" for="np_email">Correo</label>
                            <input id="np_email" v-model="nuevoProveedor.email" type="email" maxlength="150" :class="claseInput" placeholder="ventas@proveedor.com" />
                            <p v-if="erroresProveedor.email" :class="claseError">{{ erroresProveedor.email[0] }}</p>
                        </div>
                    </div>
                    <div class="mt-5 flex justify-end gap-2">
                        <button type="button" class="rounded-xl border border-stone-300 px-4 py-2 text-sm font-medium hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800" @click="modalProveedor = false">Cancelar</button>
                        <button type="submit" :disabled="guardandoProveedor" class="rounded-xl bg-emerald-600 px-5 py-2 text-sm font-semibold text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60">
                            {{ guardandoProveedor ? 'Guardando...' : 'Guardar y usar' }}
                        </button>
                    </div>
                </form>
            </div>
        </Teleport>
    </AppLayout>
</template>
