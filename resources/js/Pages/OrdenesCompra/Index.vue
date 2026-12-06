<script setup>
import { reactive, ref } from 'vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import { watchDebounced } from '@vueuse/core'
import { Ban, ClipboardCheck, Eye, FileDown, Mail, MessageCircle, Pencil, Plus, Search, Send, Truck, Wrench, X } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import { useConfirmar } from '@/composables/confirmar'
import { usePermisos } from '@/composables/permisos'
import { useSucursales } from '@/composables/sucursales'
import { formatoMoneda } from '@/utils/moneda'

const props = defineProps({
    ordenes: { type: Object, required: true },
    filtros: { type: Object, required: true },
    empresaNombre: { type: String, default: '' },
})

const { puede } = usePermisos()
const { multisucursal } = useSucursales()
const { confirmar } = useConfirmar()

const dinero = (n, moneda) => formatoMoneda(n, moneda, { miles: true })
const fecha = (f) => (f ? new Date(`${String(f).slice(0, 10)}T00:00:00`).toLocaleDateString('es-PE', { day: '2-digit', month: 'short', year: 'numeric' }) : '—')
const cantidad = (n) => Number(n ?? 0).toLocaleString('es-PE', { maximumFractionDigits: 3 })

// etiquetas de estado: rectángulos suaves (sin píldoras)
const ESTADOS = {
    emitida: { texto: 'Emitida', clase: 'bg-sky-100 text-sky-800 dark:bg-sky-500/15 dark:text-sky-300' },
    convertida: { texto: 'Convertida en compra', clase: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300' },
    anulada: { texto: 'Anulada', clase: 'bg-red-100 text-red-700 dark:bg-red-500/15 dark:text-red-400' },
}
const MODOS_IGV = { mas_igv: 'Más IGV', incluido: 'IGV incluido', sin_igv: 'Sin IGV' }

const puedeConvertir = () => puede('compras.gestionar') && puede('ordenes_compra.gestionar')

// ---- filtros ----
const filtro = reactive({ ...props.filtros })

watchDebounced(filtro, () => {
    const parametros = Object.fromEntries(Object.entries(filtro).filter(([, v]) => v !== '' && v !== null))
    router.get('/ordenes-compra', parametros, { preserveState: true, preserveScroll: true, replace: true })
}, { debounce: 350, deep: true })

const hayFiltros = () => Object.values(filtro).some((v) => v !== '' && v !== null)
function limpiarFiltros() {
    Object.assign(filtro, { buscar: '', estado: '', tipo: '', desde: '', hasta: '' })
}

// ---- detalle ----
const ver = ref(null)

// ---- anular ----
async function anular(o) {
    const ok = await confirmar({
        titulo: `Anular ${o.codigo}`,
        mensaje: 'La orden quedará anulada: ya no se podrá editar, enviar ni convertir en compra. Avísale a tu proveedor si ya se la enviaste.',
        textoConfirmar: 'Anular orden',
        peligro: true,
    })
    if (!ok) return
    router.post(`/ordenes-compra/${o.id}/anular`, {}, { preserveScroll: true, onSuccess: () => (ver.value = null) })
}

// ---- enviar al proveedor ----
const enviar = ref(null)
const telefono = ref('')
const errorTelefono = ref('')
const formCorreo = useForm({ email: '', guardar_en_proveedor: false })
const correoEnviado = ref(false)

function limpiarTelefono(t) {
    let d = String(t ?? '').replace(/\D/g, '')
    if (d.length === 11 && d.startsWith('51')) d = d.slice(2)
    return d
}

function abrirEnvio(o) {
    enviar.value = o
    telefono.value = limpiarTelefono(o.proveedor_telefono)
    errorTelefono.value = ''
    formCorreo.clearErrors()
    formCorreo.email = o.proveedor_email ?? ''
    formCorreo.guardar_en_proveedor = false
    correoEnviado.value = false
}

function enviarWhatsapp() {
    errorTelefono.value = ''
    const numero = limpiarTelefono(telefono.value)
    if (!/^9\d{8}$/.test(numero)) {
        errorTelefono.value = 'Número de celular no válido'
        return
    }
    const o = enviar.value
    const titulo = o.tipo === 'servicio' ? 'orden de servicio' : 'orden de compra'
    const texto = `Hola${o.atencion ? ` ${o.atencion}` : ''}, te enviamos la ${titulo} ${o.codigo} de ${props.empresaNombre} por ${dinero(o.total, o.moneda)}${o.fecha_entrega ? `, con entrega el ${fecha(o.fecha_entrega)}` : ''}: ${o.enlace_publico}`
    window.open(`https://wa.me/51${numero}?text=${encodeURIComponent(texto)}`, '_blank', 'noopener')
}

function enviarCorreo() {
    formCorreo.post(`/ordenes-compra/${enviar.value.id}/correo`, {
        preserveScroll: true,
        onSuccess: () => (correoEnviado.value = true),
    })
}

const claseInput =
    'h-10 w-full rounded-xl border border-stone-300 bg-white px-3 text-sm placeholder-neutral-400 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/30 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:placeholder-neutral-500'
const claseIcono = 'rounded-lg p-2 text-neutral-500 hover:bg-stone-100 hover:text-neutral-800 dark:text-neutral-400 dark:hover:bg-neutral-800 dark:hover:text-neutral-100'
const claseEstado = 'inline-flex rounded-md px-2 py-0.5 text-xs font-semibold whitespace-nowrap'
</script>

<template>
    <AppLayout titulo="Órdenes de compra">
        <!-- Filtros y acciones principales -->
        <div class="mb-4 flex flex-col gap-3 xl:flex-row xl:items-center">
            <div class="grid flex-1 grid-cols-2 gap-2 lg:grid-cols-[minmax(0,1fr)_10rem_10rem_9.5rem_9.5rem_auto]">
                <div class="relative col-span-2 lg:col-span-1">
                    <Search class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-neutral-400" />
                    <input v-model="filtro.buscar" type="text" placeholder="Buscar por proveedor, RUC o número..." :class="[claseInput, 'pl-9']" data-ordenes-buscar />
                </div>
                <select v-model="filtro.estado" :class="claseInput" aria-label="Estado" data-ordenes-estado>
                    <option value="">Todos los estados</option>
                    <option value="emitida">Emitidas</option>
                    <option value="convertida">Convertidas</option>
                    <option value="anulada">Anuladas</option>
                </select>
                <select v-model="filtro.tipo" :class="claseInput" aria-label="Tipo" data-ordenes-tipo>
                    <option value="">Compra y servicio</option>
                    <option value="compra">De compra (OC)</option>
                    <option value="servicio">De servicio (OS)</option>
                </select>
                <input v-model="filtro.desde" type="date" :class="claseInput" aria-label="Desde" title="Desde" />
                <input v-model="filtro.hasta" type="date" :class="claseInput" aria-label="Hasta" title="Hasta" />
                <button
                    v-if="hayFiltros()"
                    type="button"
                    class="inline-flex h-10 items-center justify-center gap-1.5 rounded-xl px-3 text-sm font-medium text-neutral-500 hover:bg-stone-100 dark:text-neutral-400 dark:hover:bg-neutral-800"
                    @click="limpiarFiltros"
                >
                    <X class="size-4" />
                    Limpiar
                </button>
            </div>
            <div v-if="puede('ordenes_compra.gestionar')" class="grid shrink-0 grid-cols-2 gap-2 sm:flex">
                <Link
                    href="/ordenes-compra/crear?tipo=servicio"
                    class="inline-flex h-10 items-center justify-center gap-2 rounded-xl border border-stone-300 px-4 text-sm font-medium hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800"
                    data-ordenes-nueva-os
                >
                    <Wrench class="size-4" />
                    <span class="truncate">Orden de servicio</span>
                </Link>
                <Link
                    href="/ordenes-compra/crear"
                    class="inline-flex h-10 items-center justify-center gap-2 rounded-xl bg-emerald-600 px-4 text-sm font-semibold text-white transition-colors hover:bg-emerald-700"
                    data-ordenes-nueva-oc
                >
                    <Plus class="size-4" />
                    <span class="truncate">Orden de compra</span>
                </Link>
            </div>
        </div>

        <div class="overflow-hidden rounded-2xl border border-stone-200 bg-white dark:border-neutral-800 dark:bg-neutral-900">
            <div class="@container relative overflow-x-auto scroll-fino">
                <table class="w-full text-left text-sm">
                    <thead class="border-b border-stone-200 text-xs text-neutral-400 uppercase dark:border-neutral-800 dark:text-neutral-500">
                        <tr>
                            <th class="px-4 py-3.5 font-semibold tracking-wider">Número</th>
                            <th class="px-4 py-3.5 font-semibold tracking-wider">Fecha</th>
                            <th v-if="multisucursal" class="px-4 py-3.5 font-semibold tracking-wider">Sucursal</th>
                            <th class="px-4 py-3.5 font-semibold tracking-wider">Proveedor</th>
                            <th class="px-4 py-3.5 text-right font-semibold tracking-wider">Total</th>
                            <th class="px-4 py-3.5 font-semibold tracking-wider">Entrega</th>
                            <th class="px-4 py-3.5 text-center font-semibold tracking-wider">Estado</th>
                            <th class="px-4 py-3.5 text-right font-semibold tracking-wider">Acciones</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-stone-100 dark:divide-neutral-800">
                        <tr v-if="!ordenes.data.length">
                            <td :colspan="multisucursal ? 8 : 7" class="px-4 py-12 text-center text-neutral-500 dark:text-neutral-400">
                                <div class="sticky left-4 max-w-[calc(100cqw-2rem)]">
                                    <ClipboardCheck class="mx-auto mb-2 size-8 text-neutral-300 dark:text-neutral-600" />
                                    <template v-if="hayFiltros()">No hay órdenes con esos filtros.</template>
                                    <template v-else>
                                        Aún no emites órdenes a tus proveedores.
                                        <Link v-if="puede('ordenes_compra.gestionar')" href="/ordenes-compra/crear" class="ml-1 font-medium text-emerald-600 hover:underline dark:text-emerald-400">
                                            Emite la primera
                                        </Link>
                                    </template>
                                </div>
                            </td>
                        </tr>
                        <tr
                            v-for="o in ordenes.data"
                            :key="o.id"
                            class="cursor-pointer transition-colors hover:bg-stone-50 dark:hover:bg-neutral-800/50"
                            :class="o.estado === 'anulada' ? 'opacity-60' : ''"
                            :data-orden-fila="o.codigo"
                            @click="ver = o"
                        >
                            <td class="px-4 py-3 whitespace-nowrap">
                                <p class="font-mono text-xs font-semibold">{{ o.codigo }}</p>
                                <p class="text-[11px] text-neutral-500 dark:text-neutral-400">{{ o.tipo === 'servicio' ? 'Servicio' : 'Compra' }}</p>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap">{{ fecha(o.fecha_emision) }}</td>
                            <td v-if="multisucursal" class="px-4 py-3 whitespace-nowrap text-neutral-600 dark:text-neutral-300">{{ o.sucursal ?? '—' }}</td>
                            <td class="px-4 py-3">
                                <p class="max-w-64 truncate font-medium">{{ o.proveedor_razon_social }}</p>
                                <p v-if="o.proveedor_ruc" class="text-xs text-neutral-500 dark:text-neutral-400">{{ o.proveedor_ruc }}</p>
                            </td>
                            <td class="px-4 py-3 text-right font-semibold whitespace-nowrap tabular-nums" data-orden-fila-total>{{ dinero(o.total, o.moneda) }}</td>
                            <td class="px-4 py-3 whitespace-nowrap text-neutral-600 dark:text-neutral-300">{{ fecha(o.fecha_entrega) }}</td>
                            <td class="px-4 py-3 text-center">
                                <span :class="[claseEstado, ESTADOS[o.estado].clase]" :data-orden-estado="o.estado">{{ ESTADOS[o.estado].texto }}</span>
                                <p v-if="o.compra?.documento" class="mt-0.5 font-mono text-[11px] text-neutral-500 dark:text-neutral-400">{{ o.compra.documento }}</p>
                            </td>
                            <td class="px-4 py-3">
                                <div class="flex items-center justify-end gap-0.5">
                                    <Link
                                        v-if="o.estado === 'emitida' && puedeConvertir()"
                                        :href="`/compras/crear?orden=${o.id}`"
                                        class="mr-1 inline-flex h-8 items-center gap-1.5 rounded-lg bg-emerald-600 px-3 text-xs font-semibold whitespace-nowrap text-white hover:bg-emerald-700"
                                        title="Registrar la compra con lo que llegó"
                                        data-orden-convertir
                                        @click.stop
                                    >
                                        <Truck class="size-3.5" />
                                        Convertir en compra
                                    </Link>
                                    <button :class="claseIcono" title="Ver detalle" aria-label="Ver detalle" @click.stop="ver = o"><Eye class="size-4" /></button>
                                    <a :href="`/ordenes-compra/${o.id}/pdf`" target="_blank" rel="noopener" :class="claseIcono" title="Ver PDF" aria-label="Ver PDF" data-orden-pdf @click.stop><FileDown class="size-4" /></a>
                                    <button v-if="o.estado !== 'anulada' && puede('ordenes_compra.gestionar')" :class="claseIcono" title="Enviar al proveedor" aria-label="Enviar al proveedor" data-orden-enviar @click.stop="abrirEnvio(o)">
                                        <Send class="size-4" />
                                    </button>
                                    <Link v-if="o.estado === 'emitida' && puede('ordenes_compra.gestionar')" :href="`/ordenes-compra/${o.id}/editar`" :class="claseIcono" title="Editar" aria-label="Editar" data-orden-editar @click.stop>
                                        <Pencil class="size-4" />
                                    </Link>
                                    <button
                                        v-if="o.estado === 'emitida' && puede('ordenes_compra.anular')"
                                        class="rounded-lg p-2 text-red-500 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-950/40"
                                        title="Anular"
                                        aria-label="Anular"
                                        data-orden-anular
                                        @click.stop="anular(o)"
                                    >
                                        <Ban class="size-4" />
                                    </button>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div
                v-if="ordenes.data.length"
                class="flex flex-col items-center justify-between gap-3 border-t border-stone-200 px-4 py-3 text-sm text-neutral-500 sm:flex-row dark:border-neutral-800 dark:text-neutral-400"
            >
                <span>Mostrando {{ ordenes.from }}–{{ ordenes.to }} de {{ ordenes.total }} órdenes</span>
                <div class="flex flex-wrap gap-1.5">
                    <template v-for="(link, i) in ordenes.links" :key="i">
                        <Link
                            v-if="link.url"
                            :href="link.url"
                            preserve-scroll
                            class="rounded-lg border px-3.5 py-1.5"
                            :class="link.active
                                ? 'border-emerald-600 bg-emerald-600 font-semibold text-white'
                                : 'border-stone-200 hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800'"
                            v-html="link.label"
                        />
                        <span v-else class="rounded-lg border border-stone-200 px-3.5 py-1.5 opacity-50 dark:border-neutral-700" v-html="link.label" />
                    </template>
                </div>
            </div>
        </div>

        <!-- Modal detalle -->
        <Teleport to="body">
            <div v-if="ver" class="fixed inset-0 z-50 grid place-items-center overflow-y-auto p-4">
                <div class="fixed inset-0 bg-neutral-950/60" @click="ver = null" />
                <div class="relative w-full max-w-2xl rounded-2xl border border-stone-200 bg-white text-neutral-900 shadow-xl dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-100" data-orden-detalle>
                    <div class="flex items-start justify-between gap-3 border-b border-stone-200 px-5 py-4 sm:px-6 dark:border-neutral-800">
                        <div class="min-w-0">
                            <h3 class="flex flex-wrap items-center gap-2 font-semibold tracking-tight">
                                {{ ver.tipo === 'servicio' ? 'Orden de servicio' : 'Orden de compra' }} {{ ver.codigo }}
                                <span :class="[claseEstado, ESTADOS[ver.estado].clase]">{{ ESTADOS[ver.estado].texto }}</span>
                            </h3>
                            <p class="truncate text-xs text-neutral-500 dark:text-neutral-400">
                                {{ ver.proveedor_razon_social }} · {{ fecha(ver.fecha_emision) }}
                            </p>
                        </div>
                        <button class="rounded-lg p-1.5 text-neutral-400 hover:bg-stone-100 hover:text-neutral-700 dark:hover:bg-neutral-800 dark:hover:text-neutral-200" aria-label="Cerrar" @click="ver = null">
                            <X class="size-5" />
                        </button>
                    </div>

                    <div class="scroll-fino max-h-[60vh] overflow-y-auto px-5 py-4 sm:px-6">
                        <dl class="mb-4 grid grid-cols-2 gap-x-4 gap-y-2 text-sm">
                            <div>
                                <dt class="text-xs text-neutral-500 dark:text-neutral-400">{{ ver.tipo === 'servicio' ? 'Fecha del servicio' : 'Entrega' }}</dt>
                                <dd class="font-medium">{{ fecha(ver.fecha_entrega) }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs text-neutral-500 dark:text-neutral-400">Condición de pago</dt>
                                <dd class="font-medium">{{ ver.condicion_pago ?? '—' }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs text-neutral-500 dark:text-neutral-400">Atención</dt>
                                <dd class="font-medium">{{ ver.atencion ?? '—' }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs text-neutral-500 dark:text-neutral-400">Cotización del proveedor</dt>
                                <dd class="font-medium break-all">{{ ver.referencia_proveedor ?? '—' }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs text-neutral-500 dark:text-neutral-400">Precios</dt>
                                <dd class="font-medium">{{ MODOS_IGV[ver.igv_modo] }}<template v-if="ver.moneda === 'USD'"> · T.C. {{ Number(ver.tipo_cambio).toFixed(3) }}</template></dd>
                            </div>
                            <div>
                                <dt class="text-xs text-neutral-500 dark:text-neutral-400">Emitida por</dt>
                                <dd class="font-medium">{{ ver.usuario ?? '—' }}</dd>
                            </div>
                            <div v-if="ver.compra" class="col-span-2">
                                <dt class="text-xs text-neutral-500 dark:text-neutral-400">Se registró la compra</dt>
                                <dd class="font-medium">{{ ver.compra.documento ?? 'Sin documento' }} · {{ fecha(ver.compra.fecha) }}</dd>
                            </div>
                            <div v-if="ver.observaciones" class="col-span-2">
                                <dt class="text-xs text-neutral-500 dark:text-neutral-400">Observaciones</dt>
                                <dd class="whitespace-pre-line">{{ ver.observaciones }}</dd>
                            </div>
                        </dl>

                        <div class="overflow-x-auto scroll-fino">
                            <table class="w-full min-w-[30rem] text-left text-sm">
                                <thead class="text-xs text-neutral-400 uppercase dark:text-neutral-500">
                                    <tr>
                                        <th class="pb-2 font-semibold tracking-wider">Descripción</th>
                                        <th class="pb-2 text-center font-semibold tracking-wider">Cant.</th>
                                        <th class="pb-2 text-right font-semibold tracking-wider">P. unit.</th>
                                        <th class="pb-2 text-right font-semibold tracking-wider">Total</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-stone-100 dark:divide-neutral-800">
                                    <tr v-for="d in ver.detalles" :key="d.id">
                                        <td class="py-2.5 pr-2">
                                            {{ d.descripcion }}
                                            <span v-if="d.codigo_proveedor" class="block font-mono text-[11px] text-neutral-500 dark:text-neutral-400">Cód. proveedor: {{ d.codigo_proveedor }}</span>
                                        </td>
                                        <td class="py-2.5 text-center whitespace-nowrap">{{ cantidad(d.cantidad) }} <span class="text-xs text-neutral-400">{{ d.unidad }}</span></td>
                                        <td class="py-2.5 text-right whitespace-nowrap text-neutral-600 dark:text-neutral-300">{{ dinero(d.precio_unitario, ver.moneda) }}</td>
                                        <td class="py-2.5 text-right font-medium whitespace-nowrap">{{ dinero(d.total, ver.moneda) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                        <dl v-if="ver.igv_modo !== 'sin_igv'" class="mt-3 ml-auto max-w-56 space-y-1 text-sm">
                            <div class="flex justify-between"><dt class="text-neutral-500 dark:text-neutral-400">Sub total</dt><dd class="tabular-nums">{{ dinero(ver.subtotal, ver.moneda) }}</dd></div>
                            <div class="flex justify-between"><dt class="text-neutral-500 dark:text-neutral-400">IGV 18 %</dt><dd class="tabular-nums">{{ dinero(ver.igv, ver.moneda) }}</dd></div>
                        </dl>
                    </div>

                    <div class="flex flex-col gap-3 border-t border-stone-200 px-5 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-6 dark:border-neutral-800">
                        <div>
                            <p class="text-xs text-neutral-500 dark:text-neutral-400">Total de la orden</p>
                            <p class="text-xl font-bold tracking-tight tabular-nums">{{ dinero(ver.total, ver.moneda) }}</p>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <a
                                :href="`/ordenes-compra/${ver.id}/pdf`"
                                target="_blank"
                                rel="noopener"
                                class="inline-flex h-10 items-center gap-2 rounded-xl border border-stone-300 px-4 text-sm font-medium hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800"
                            >
                                <FileDown class="size-4" />
                                PDF
                            </a>
                            <button
                                v-if="ver.estado !== 'anulada' && puede('ordenes_compra.gestionar')"
                                class="inline-flex h-10 items-center gap-2 rounded-xl border border-stone-300 px-4 text-sm font-medium hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800"
                                @click="abrirEnvio(ver)"
                            >
                                <Send class="size-4" />
                                Enviar
                            </button>
                            <Link
                                v-if="ver.estado === 'emitida' && puedeConvertir()"
                                :href="`/compras/crear?orden=${ver.id}`"
                                class="inline-flex h-10 items-center gap-2 rounded-xl bg-emerald-600 px-4 text-sm font-semibold text-white transition-colors hover:bg-emerald-700"
                            >
                                <Truck class="size-4" />
                                Convertir en compra
                            </Link>
                        </div>
                    </div>
                </div>
            </div>
        </Teleport>

        <!-- Modal enviar al proveedor -->
        <Teleport to="body">
            <div v-if="enviar" class="fixed inset-0 z-50 grid place-items-center overflow-y-auto p-4">
                <div class="fixed inset-0 bg-neutral-950/60" @click="enviar = null" />
                <div class="relative w-full max-w-sm rounded-2xl border border-stone-200 bg-white p-6 text-neutral-900 shadow-xl dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-100" data-orden-envio>
                    <div class="mb-4 flex items-center justify-between">
                        <h3 class="font-semibold tracking-tight">Enviar {{ enviar.codigo }}</h3>
                        <button class="rounded-lg p-1.5 text-neutral-400 hover:bg-stone-100 hover:text-neutral-700 dark:hover:bg-neutral-800 dark:hover:text-neutral-200" aria-label="Cerrar" @click="enviar = null">
                            <X class="size-5" />
                        </button>
                    </div>

                    <!-- WhatsApp -->
                    <label class="mb-1 block text-sm font-medium" for="oc-telefono">WhatsApp del proveedor</label>
                    <div class="flex gap-2">
                        <div class="relative min-w-0 flex-1">
                            <span class="pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-sm text-neutral-400">+51</span>
                            <input id="oc-telefono" v-model="telefono" type="tel" inputmode="numeric" maxlength="11" placeholder="999 999 999" :class="[claseInput, 'pl-11']" @keydown.enter.prevent="enviarWhatsapp" />
                        </div>
                        <button type="button" class="inline-flex h-10 shrink-0 items-center gap-2 rounded-xl bg-emerald-600 px-4 text-sm font-semibold text-white hover:bg-emerald-700" data-orden-whatsapp @click="enviarWhatsapp">
                            <MessageCircle class="size-4" />
                            Enviar
                        </button>
                    </div>
                    <p v-if="errorTelefono" class="mt-1 text-xs text-red-600 dark:text-red-400">{{ errorTelefono }}</p>
                    <p v-else class="mt-1 text-xs text-neutral-400 dark:text-neutral-500">Se abre WhatsApp con el mensaje y el enlace al PDF (vale 30 días).</p>

                    <!-- Correo -->
                    <form class="mt-5 border-t border-stone-200 pt-4 dark:border-neutral-800" @submit.prevent="enviarCorreo">
                        <label class="mb-1 block text-sm font-medium" for="oc-email">Correo del proveedor</label>
                        <div class="flex gap-2">
                            <input id="oc-email" v-model="formCorreo.email" type="email" placeholder="ventas@proveedor.com" :class="claseInput" data-orden-correo />
                            <button
                                type="submit"
                                :disabled="formCorreo.processing || !formCorreo.email.trim()"
                                class="inline-flex h-10 shrink-0 items-center gap-2 rounded-xl border border-stone-300 px-4 text-sm font-medium hover:bg-stone-50 disabled:cursor-not-allowed disabled:opacity-50 dark:border-neutral-700 dark:hover:bg-neutral-800"
                            >
                                <Mail class="size-4" />
                                {{ formCorreo.processing ? 'Enviando...' : 'Enviar' }}
                            </button>
                        </div>
                        <p v-if="formCorreo.errors.email" class="mt-1 text-xs text-red-600 dark:text-red-400">{{ formCorreo.errors.email }}</p>
                        <p v-else-if="correoEnviado" class="mt-1 text-xs font-medium text-emerald-700 dark:text-emerald-400">Listo: la orden va en camino con el PDF adjunto.</p>
                        <label v-if="!enviar.proveedor_email" class="mt-2 flex items-center gap-2 text-xs text-neutral-500 dark:text-neutral-400">
                            <input v-model="formCorreo.guardar_en_proveedor" type="checkbox" class="size-4 accent-emerald-600" />
                            Guardar este correo en la ficha del proveedor
                        </label>
                    </form>
                </div>
            </div>
        </Teleport>
    </AppLayout>
</template>
