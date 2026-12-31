<script setup>
import { computed, ref, watch } from 'vue'
import { Link, router, useForm, usePage } from '@inertiajs/vue3'
import { watchDebounced } from '@vueuse/core'
import { onClickOutside, useEventListener } from '@vueuse/core'
import {
    BadgePercent,
    Ban,
    CalendarDays,
    CheckCircle2,
    ChevronDown,
    ChevronsUpDown,
    ChevronUp,
    Clock3,
    CloudUpload,
    EllipsisVertical,
    FileSpreadsheet,
    Eye,
    FileCode2,
    FileText,
    Landmark,
    LoaderCircle,
    Mail,
    Navigation,
    Printer,
    ReceiptText,
    RefreshCw,
    Search,
    ShieldCheck,
    Undo2,
    UserRound,
    Users,
    X,
} from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import { useBuscadorRemoto } from '@/composables/buscadorRemoto'
import {
    AYUDA_REEMITIR,
    MOTIVOS_NC,
    SUNAT_BADGES,
    TIPOS,
    badgeSunat,
    bajaPendiente,
    esElectronico,
    nombreMotivo,
    numero,
    puedeReemitir,
    puedeReenviar,
    soles,
} from './comun'
import { usePermisos } from '@/composables/permisos'
import { esDolares } from '@/utils/moneda'
import { useSucursales } from '@/composables/sucursales'
import { fechaLocal } from '@/utils/fechas'
import { useImpresion } from '@/composables/impresion'
import DetalleProductos from '@/Components/Comprobantes/DetalleProductos.vue'

const { imprimirTicket } = useImpresion()

const props = defineProps({
    comprobantes: { type: Object, required: true },
    filtros: { type: Object, default: () => ({}) },
    usaCanalVenta: { type: Boolean, default: false },
    orden: { type: Object, default: () => ({ columna: 'fecha', dir: 'desc' }) },
    mediosPago: { type: Array, default: () => [] },
    // medios en dólares: para devolver por nota de crédito un comprobante en dólares
    mediosPagoUsd: { type: Array, default: () => [] },
    unidades: { type: Object, default: () => ({}) },
})

const { puede } = usePermisos()
const page = usePage()
const esRus = computed(() => page.props.auth?.user?.empresa?.regimen_tributario === 'RUS')
const facturacionElectronica = computed(() => !!page.props.auth?.user?.empresa?.facturacion_electronica)

const momento = (c) => new Date(`${c.fecha_emision.slice(0, 10)}T${c.hora_emision}`)
const fecha = (c) => momento(c).toLocaleDateString('es-PE', { day: '2-digit', month: 'short', year: 'numeric' })
const hora = (c) => momento(c).toLocaleTimeString('es-PE', { hour: '2-digit', minute: '2-digit' })

// ---- presentación ----
const ESTILO_OK = 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300'
const ESTILO_ERROR = 'bg-red-50 text-red-700 dark:bg-red-500/15 dark:text-red-400'
const ESTILOS_TIPO = {
    '00': 'bg-violet-50 text-violet-700 dark:bg-violet-500/15 dark:text-violet-300',
    '01': 'bg-indigo-50 text-indigo-700 dark:bg-indigo-500/15 dark:text-indigo-300',
    '03': 'bg-sky-50 text-sky-700 dark:bg-sky-500/15 dark:text-sky-300',
}
const estiloTipo = (c) => ({
    texto: TIPOS[c.tipo_comprobante_codigo] ?? c.tipo_comprobante_codigo,
    clase: ESTILOS_TIPO[c.tipo_comprobante_codigo] ?? 'bg-slate-100 text-slate-700 dark:bg-neutral-800 dark:text-neutral-300',
})
const inicial = (nombre) => (nombre ?? '?').trim().charAt(0).toUpperCase() || '?'

// cada cliente con un color fijo (derivado de su nombre), para reconocerlo de un vistazo
const COLORES_AVATAR = [
    'bg-orange-100 text-orange-700 dark:bg-orange-500/20 dark:text-orange-300',
    'bg-sky-100 text-sky-700 dark:bg-sky-500/20 dark:text-sky-300',
    'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/20 dark:text-emerald-300',
    'bg-violet-100 text-violet-700 dark:bg-violet-500/20 dark:text-violet-300',
    'bg-rose-100 text-rose-700 dark:bg-rose-500/20 dark:text-rose-300',
    'bg-amber-100 text-amber-700 dark:bg-amber-500/20 dark:text-amber-300',
]
const colorAvatar = (nombre) => COLORES_AVATAR[[...nombre].reduce((h, ch) => (h * 31 + ch.charCodeAt(0)) % 997, 7) % COLORES_AVATAR.length]
const claseAccion =
    'grid size-10 place-items-center rounded-xl border border-[#E2E8F0] bg-white text-[#475569] transition-colors hover:border-emerald-300 hover:bg-emerald-50 hover:text-emerald-700 dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-300 dark:hover:border-emerald-700 dark:hover:bg-emerald-950/40 dark:hover:text-emerald-400'

// ---- orden por columna ----
const { multisucursal } = useSucursales()
const COLUMNAS = computed(() => [
    { id: 'numero', titulo: 'Número' },
    { id: 'tipo', titulo: 'Tipo' },
    { id: 'fecha', titulo: 'Fecha' },
    // con más de una sucursal se ve de cuál salió cada venta (no se ordena por ella)
    ...(multisucursal.value ? [{ id: 'sucursal', titulo: 'Sucursal', sinOrden: true }] : []),
    { id: 'cliente', titulo: 'Cliente' },
    { id: 'total', titulo: 'Total', clase: 'text-right' },
    { id: 'condicion', titulo: 'Condición' },
    ...(props.usaCanalVenta ? [{ id: 'canal', titulo: 'Canal', sinOrden: true }] : []),
    { id: 'estado', titulo: 'Estado' },
    { id: 'sunat', titulo: 'SUNAT' },
    { id: 'vendedor', titulo: 'Vendedor' },
])
// en laptop la tabla debe entrar sin barra horizontal: con columnas extra (sucursal, canal) el vendedor se
// oculta antes; se sigue viendo en el detalle del comprobante
const claseVendedor = computed(() => (multisucursal.value || props.usaCanalVenta ? '@max-7xl:hidden' : '@max-5xl:hidden'))
const orden = ref({ ...props.orden })

function ordenarPor(columna) {
    // la primera vez, montos y fechas de mayor a menor; textos de la A a la Z
    const dir = orden.value.columna === columna
        ? (orden.value.dir === 'asc' ? 'desc' : 'asc')
        : (['fecha', 'total'].includes(columna) ? 'desc' : 'asc')
    orden.value = { columna, dir }
    aplicarFiltros()
}

// ---- filtros ----
const buscar = ref(props.filtros.buscar ?? '')
const desde = ref(props.filtros.desde ?? '')
const hasta = ref(props.filtros.hasta ?? '')
const tipo = ref(props.filtros.tipo ?? '')
const estado = ref(props.filtros.estado ?? '')
const sunat = ref(props.filtros.sunat ?? '')
const condicion = ref(props.filtros.condicion ?? '')
const canal = ref(props.filtros.canal ?? '')
const NOMBRE_CANAL = { tienda: 'Tienda', online: 'Online' }

function aplicarFiltros() {
    router.get('/comprobantes', {
        buscar: buscar.value || undefined,
        tipo: tipo.value || undefined,
        estado: estado.value || undefined,
        sunat: sunat.value || undefined,
        condicion: condicion.value || undefined,
        canal: canal.value || undefined,
        desde: desde.value || undefined,
        hasta: hasta.value || undefined,
        orden: orden.value.columna !== 'fecha' || orden.value.dir !== 'desc' ? orden.value.columna : undefined,
        dir: orden.value.columna !== 'fecha' || orden.value.dir !== 'desc' ? orden.value.dir : undefined,
    }, { preserveState: true, preserveScroll: true, replace: true })
}

// Excel con lo que se ve en la lista (mismos filtros y orden), sin paginar
const urlExportar = computed(() => {
    const parametros = new URLSearchParams()
    for (const [clave, valor] of Object.entries({ buscar: buscar.value, tipo: tipo.value, estado: estado.value, sunat: sunat.value, condicion: condicion.value, canal: canal.value, desde: desde.value, hasta: hasta.value })) {
        if (valor) parametros.set(clave, valor)
    }
    if (orden.value.columna !== 'fecha' || orden.value.dir !== 'desc') {
        parametros.set('orden', orden.value.columna)
        parametros.set('dir', orden.value.dir)
    }
    const q = parametros.toString()
    return '/comprobantes/exportar' + (q ? `?${q}` : '')
})

const hayFiltros = computed(() => !!(buscar.value || tipo.value || estado.value || sunat.value || condicion.value || canal.value || desde.value || hasta.value))
function limpiarFiltros() {
    desde.value = ''
    hasta.value = ''
    buscar.value = ''
    tipo.value = ''
    estado.value = ''
    sunat.value = ''
    condicion.value = ''
    canal.value = ''
}

watchDebounced(buscar, aplicarFiltros, { debounce: 350 })
watch([tipo, estado, sunat, condicion, canal, desde, hasta], aplicarFiltros)

// ---- detalle expandible ----

// ---- detalle de productos en un modal ----
const verId = ref(null)
const ver = computed(() => props.comprobantes.data.find((c) => c.id === verId.value) ?? null)
const verDetalle = (c) => (verId.value = c.id)
// el vendedor se muestra solo por su primer nombre (el completo sale al pasar el mouse)
const primerNombre = (nombre) => (nombre ?? '').trim().split(/\s+/)[0] || '—'

const puedeGuia = (c) => puede('guias.gestionar') && c.estado === 'emitido' && ['00', '01', '03'].includes(c.tipo_comprobante_codigo)
const puedeAnular = (c) => puede('comprobantes.anular') && c.estado === 'emitido' && c.tipo_comprobante_codigo !== '07' && !bajaPendiente(c)

// algo espera una acción del usuario (se marca con un punto en el botón de más acciones)
const requiereAtencion = (c) => puede('comprobantes.sunat') && (puedeReenviar(c) || puedeReemitir(c) || bajaPendiente(c))

// ---- menú de más acciones (fuera de la tabla, para que el desplazamiento horizontal no lo corte) ----
const menu = ref(null) // { c, top, left, arriba }
const panelMenu = ref(null)

function abrirMenu(c, evento) {
    if (menu.value?.c.id === c.id) return (menu.value = null)
    const r = evento.currentTarget.getBoundingClientRect()
    const arriba = r.bottom + 320 > window.innerHeight && r.top > 320
    abiertoEn = Date.now()
    menu.value = { c, left: Math.max(8, r.right - 256), top: arriba ? r.top - 6 : r.bottom + 6, arriba }
}

function accion(fn) {
    const c = menu.value?.c
    menu.value = null
    if (c) fn(c)
}

onClickOutside(panelMenu, () => (menu.value = null))
// al desplazar la página el menú quedaría flotando fuera de su fila: se cierra (salvo el
// desplazamiento que el propio navegador hace justo al tocar el botón)
let abiertoEn = 0
useEventListener(window, 'scroll', () => Date.now() - abiertoEn > 400 && (menu.value = null), { capture: true, passive: true })
useEventListener(window, 'resize', () => (menu.value = null))
// Esc cierra primero el menú y, si no hay menú abierto, el detalle
useEventListener(document, 'keydown', (e) => {
    if (e.key !== 'Escape') return
    if (menu.value) menu.value = null
    else verId.value = null
})

// ---- envio a SUNAT ----

const enviandoSunat = ref(null)

function enviarSunat(c) {
    enviandoSunat.value = c.id
    router.post(`/comprobantes/${c.id}/sunat`, {}, {
        preserveScroll: true,
        onFinish: () => (enviandoSunat.value = null),
    })
}

function reemitir(c) {
    enviandoSunat.value = c.id
    router.post(`/comprobantes/${c.id}/reemitir`, {}, {
        preserveScroll: true,
        onFinish: () => (enviandoSunat.value = null),
    })
}

// ---- convertir nota de venta en boleta/factura ----
const puedeConvertir = (c) =>
    facturacionElectronica.value && puede('comprobantes.convertir') && c.tipo_comprobante_codigo === '00' && c.estado === 'emitido'

const comprobanteConvertir = ref(null)
const tipoConversion = ref('03')
const clienteConversion = ref(null)
const buscarClienteConv = ref('')
const resultadosClienteConv = ref([])
const buscandoClienteConv = ref(false)
const erroresConversion = ref({})
const convirtiendo = ref(false)
const ticketConversion = ref(null) // { mensaje, ticket }

function abrirConversion(c) {
    comprobanteConvertir.value = c
    tipoConversion.value = !esRus.value && c.cliente_tipo_doc?.trim() === '6' ? '01' : '03'
    clienteConversion.value = c.cliente_id
        ? {
            id: c.cliente_id,
            nombre: c.cliente_nombre,
            tipo_documento_codigo: c.cliente_tipo_doc ?? null,
            numero_documento: c.cliente_numero_doc ?? null,
        }
        : null
    buscarClienteConv.value = ''
    resultadosClienteConv.value = []
    erroresConversion.value = {}
}

// al hacer clic, sin escribir, trae los recientes; al escribir, filtra
const { abrir: abrirClienteConv, cerrar: cerrarClienteConv, mostrandoRecientes: recientesClienteConv } = useBuscadorRemoto('/pos/clientes', buscarClienteConv, resultadosClienteConv, { buscando: buscandoClienteConv })

function elegirClienteConversion(cliente) {
    clienteConversion.value = cliente
    buscarClienteConv.value = ''
    resultadosClienteConv.value = []
}

function convertir() {
    const c = comprobanteConvertir.value
    if (!c) return
    convirtiendo.value = true
    erroresConversion.value = {}
    router.post(`/comprobantes/${c.id}/convertir`, {
        tipo: tipoConversion.value,
        cliente_id: clienteConversion.value?.id ?? null,
    }, {
        preserveScroll: true,
        onSuccess: () => {
            // un flash error tambien llega como "success" de Inertia: solo cerramos si hubo exito
            if (page.props.flash?.error) return
            comprobanteConvertir.value = null
            if (page.props.flash?.ticket) {
                ticketConversion.value = {
                    mensaje: page.props.flash.success ?? 'Comprobante emitido.',
                    ticket: page.props.flash.ticket,
                }
            }
        },
        onError: (errores) => (erroresConversion.value = errores),
        onFinish: () => (convirtiendo.value = false),
    })
}

// ---- nota de credito ----
const comprobanteNota = ref(null)
const formNota = useForm({ motivo: '06', items: [], medio_pago_codigo: 'efectivo', referencia: '' })
const cantidadesNota = ref({}) // detalle_id -> cantidad a devolver
// equipos con serie / IMEI: detalle_id -> ids de las unidades que vuelven (la cantidad son las elegidas)
const seriesNota = ref({})
const conSeriesNota = (d) => (d.series_vendidas?.length ?? 0) > 0
function alternarSerieNota(d, serieId) {
    const elegidas = seriesNota.value[d.id] ?? []
    seriesNota.value[d.id] = elegidas.includes(serieId) ? elegidas.filter((x) => x !== serieId) : [...elegidas, serieId]
    cantidadesNota.value[d.id] = seriesNota.value[d.id].length || ''
}

const puedeNotaCredito = (c) =>
    puede('comprobantes.nota_credito') && esElectronico(c) && c.estado === 'emitido' && ['aceptado', 'observado'].includes(c.sunat?.estado)

function medioPagoPorDefecto(c) {
    if (!c.pagos?.length) return esDolares(c.moneda) ? 'efectivo_usd' : 'efectivo'
    return c.pagos.reduce((mayor, p) => (Number(p.monto) > Number(mayor.monto) ? p : mayor), c.pagos[0]).medio_pago_codigo
}

// la devolución sale por un medio de la moneda del comprobante
const mediosNota = computed(() => (esDolares(comprobanteNota.value?.moneda) ? props.mediosPagoUsd : props.mediosPago))
const medioSeleccionadoNota = computed(() => mediosNota.value.find((m) => m.codigo === formNota.medio_pago_codigo))

function abrirNotaCredito(c) {
    comprobanteNota.value = c
    formNota.clearErrors()
    formNota.motivo = '06'
    formNota.referencia = ''
    formNota.medio_pago_codigo = medioPagoPorDefecto(c)
    cantidadesNota.value = Object.fromEntries(c.detalles.map((d) => [d.id, '']))
    seriesNota.value = {}
}

const totalNota = computed(() => {
    const c = comprobanteNota.value
    if (!c) return 0
    if (formNota.motivo !== '07') return Number(c.total)
    return c.detalles.reduce((suma, d) => {
        const cant = Number(cantidadesNota.value[d.id])
        if (!(cant > 0)) return suma
        // con el ICBPER de las bolsas que se devuelven (0 en cualquier otra línea)
        return suma + ((Number(d.total) + Number(d.icbper ?? 0)) * Math.min(cant, Number(d.cantidad))) / Number(d.cantidad)
    }, 0)
})

function emitirNota() {
    formNota.items = formNota.motivo === '07'
        ? Object.entries(cantidadesNota.value)
            .filter(([, cant]) => Number(cant) > 0)
            .map(([detalle_id, cantidad]) => ({
                detalle_id,
                cantidad: Number(cantidad),
                ...(seriesNota.value[detalle_id]?.length ? { series: seriesNota.value[detalle_id] } : {}),
            }))
        : []

    formNota.post(`/comprobantes/${comprobanteNota.value.id}/nota-credito`, {
        preserveScroll: true,
        onSuccess: () => (comprobanteNota.value = null),
    })
}

// ---- envio por correo ----
const comprobanteCorreo = ref(null)
const formCorreo = useForm({ email: '', guardar_en_cliente: true })

function abrirCorreo(c) {
    comprobanteCorreo.value = c
    formCorreo.clearErrors()
    formCorreo.email = c.cliente?.email ?? ''
    formCorreo.guardar_en_cliente = !!(c.cliente_id && !c.cliente?.email)
}

function enviarCorreo() {
    formCorreo.post(`/comprobantes/${comprobanteCorreo.value.id}/correo`, {
        preserveScroll: true,
        onSuccess: () => {
            if (page.props.flash?.error) return
            comprobanteCorreo.value = null
        },
    })
}

// ---- anulacion ----
const comprobanteAnular = ref(null)
const formAnular = useForm({ motivo: '' })

function abrirAnulacion(c) {
    comprobanteAnular.value = c
    formAnular.clearErrors()
    formAnular.motivo = ''
}

function anular() {
    formAnular.post(`/comprobantes/${comprobanteAnular.value.id}/anular`, {
        preserveScroll: true,
        onSuccess: () => (comprobanteAnular.value = null),
    })
}

// ---- detracción: constancia del depósito que hizo el cliente en el Banco de la Nación ----
// (solo llega en facturas con detracción: empresas con la opción)
const ETIQUETA_DETRACCION = {
    por_depositar: ['Detracción pendiente', 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300', 'Tu cliente aún no deposita la detracción en el Banco de la Nación'],
    depositada: ['Detracción depositada', ESTILO_OK, undefined],
}
const etiquetaDetraccion = (c) => (c.estado === 'emitido' ? ETIQUETA_DETRACCION[c.detraccion_estado] ?? null : null)
const puedeConstancia = (c) => !!c.detraccion_estado && c.estado === 'emitido' && puede('cuentas_cobrar.cobrar')
const fechaCorta = (iso) => (iso ? String(iso).slice(0, 10).split('-').reverse().join('/') : '')
const porcentajeDetraccion = (c) => `${Number(Number(c.detraccion_porcentaje).toFixed(2))} %`

const comprobanteConstancia = ref(null)
const formConstancia = useForm({ constancia: '', fecha_pago: '' })
const hoy = fechaLocal()

function abrirConstancia(c) {
    comprobanteConstancia.value = c
    formConstancia.clearErrors()
    formConstancia.constancia = c.detraccion_constancia ?? ''
    formConstancia.fecha_pago = c.detraccion_fecha_pago ? String(c.detraccion_fecha_pago).slice(0, 10) : hoy
}

function guardarConstancia() {
    formConstancia.post(`/comprobantes/${comprobanteConstancia.value.id}/detraccion`, {
        preserveScroll: true,
        onSuccess: () => {
            // un flash error también llega como "success" de Inertia: solo se cierra si se guardó
            if (page.props.flash?.error) return
            comprobanteConstancia.value = null
        },
    })
}

// ---- retención del IGV: comprobante de retención que entrega el cliente al pagar ----
// (solo llega en facturas con retención: empresas con la opción)
const ETIQUETA_RETENCION = {
    sin_comprobante: ['Retención sin comprobante', 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300', 'Tu cliente aún no te entrega su comprobante de retención'],
    con_comprobante: ['Retención con comprobante', ESTILO_OK, undefined],
}
const etiquetaRetencion = (c) => (c.estado === 'emitido' ? ETIQUETA_RETENCION[c.retencion_estado] ?? null : null)
const puedeComprobanteRetencion = (c) => !!c.retencion_estado && c.estado === 'emitido' && puede('cuentas_cobrar.cobrar')
const porcentajeRetencion = (c) => `${Number(Number(c.retencion_porcentaje).toFixed(2))} %`

const comprobanteRetencion = ref(null)
const formRetencion = useForm({ comprobante: '', fecha: '' })

function abrirRetencion(c) {
    comprobanteRetencion.value = c
    formRetencion.clearErrors()
    formRetencion.comprobante = c.retencion_comprobante ?? ''
    formRetencion.fecha = c.retencion_fecha ? String(c.retencion_fecha).slice(0, 10) : hoy
}

function guardarRetencion() {
    formRetencion.post(`/comprobantes/${comprobanteRetencion.value.id}/retencion`, {
        preserveScroll: true,
        onSuccess: () => {
            // un flash error también llega como "success" de Inertia: solo se cierra si se guardó
            if (page.props.flash?.error) return
            comprobanteRetencion.value = null
        },
    })
}

const claseDescarga =
    'inline-flex items-center gap-1.5 rounded-lg border border-[#E2E8F0] bg-white px-2.5 py-1.5 text-xs font-medium text-[#475569] hover:bg-slate-50 dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-300 dark:hover:bg-neutral-800'
const claseItemMenu =
    'flex w-full items-center gap-2.5 rounded-xl px-2.5 py-2 text-left font-medium transition-colors hover:bg-slate-50 dark:hover:bg-neutral-800'
const claseInput =
    'h-10 rounded-xl border border-[#E2E8F0] bg-white px-3 text-sm placeholder-neutral-400 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/30 focus:outline-none dark:border-neutral-800 dark:bg-neutral-900 dark:placeholder-neutral-500'
</script>

<template>
    <AppLayout titulo="Comprobantes">
        <!-- Filtros: arriba el buscador y Excel; abajo los filtros en una grilla que se acomoda al ancho -->
        <div class="mb-4 space-y-2" data-filtros-comprobantes>
            <div class="flex gap-2">
                <div class="relative min-w-0 flex-1">
                    <Search class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-neutral-400" />
                    <input v-model="buscar" type="text" placeholder="Buscar por número, cliente o documento..." :class="[claseInput, 'w-full pl-10']" />
                </div>
                <a
                    :href="urlExportar"
                    class="grid size-10 shrink-0 place-items-center rounded-xl border border-[#E2E8F0] bg-white text-emerald-600 transition-colors hover:border-emerald-300 hover:bg-emerald-50 dark:border-neutral-700 dark:bg-neutral-900 dark:text-emerald-400 dark:hover:border-emerald-700 dark:hover:bg-emerald-950/40"
                    title="Exportar a Excel los comprobantes de la lista"
                    aria-label="Exportar a Excel"
                    data-exportar
                >
                    <FileSpreadsheet class="size-5" />
                </a>
            </div>
            <div class="grid grid-cols-2 gap-2 md:grid-cols-3 2xl:grid-cols-[minmax(19rem,1.4fr)_repeat(4,minmax(0,1fr))_auto]">
                <!-- rango de fechas de emision -->
                <div class="col-span-2 flex min-w-0 items-center gap-1.5 rounded-xl border border-[#E2E8F0] bg-white pr-1.5 pl-3 md:col-span-3 xl:col-span-1 2xl:col-span-1 dark:border-neutral-800 dark:bg-neutral-900">
                    <CalendarDays class="size-4 shrink-0 text-[#94A3B8]" />
                    <input v-model="desde" type="date" :max="hasta || undefined" aria-label="Desde" title="Desde" class="h-10 min-w-0 flex-1 bg-transparent text-sm focus:outline-none" />
                    <span class="text-xs text-[#94A3B8]">a</span>
                    <input v-model="hasta" type="date" :min="desde || undefined" aria-label="Hasta" title="Hasta" class="h-10 min-w-0 flex-1 bg-transparent text-sm focus:outline-none" />
                </div>
                <select v-model="tipo" :class="[claseInput, 'w-full min-w-0']" aria-label="Tipo">
                    <option value="">Todos los tipos</option>
                    <option value="00">Notas de venta</option>
                    <option value="03">Boletas</option>
                    <option value="01">Facturas</option>
                </select>
                <select v-model="condicion" :class="[claseInput, 'w-full min-w-0']" aria-label="Condición de pago" data-filtro-condicion>
                    <option value="">Contado y crédito</option>
                    <option value="contado">Al contado</option>
                    <option value="credito">Al crédito</option>
                </select>
                <select v-if="usaCanalVenta" v-model="canal" :class="[claseInput, 'w-full min-w-0']" aria-label="Canal de venta" data-filtro-canal>
                    <option value="">Tienda y online</option>
                    <option value="tienda">Tienda</option>
                    <option value="online">Online</option>
                </select>
                <select v-model="estado" :class="[claseInput, 'w-full min-w-0']" aria-label="Estado">
                    <option value="">Todos los estados</option>
                    <option value="emitido">Emitidos</option>
                    <option value="anulado">Anulados</option>
                </select>
                <select v-model="sunat" :class="[claseInput, 'w-full min-w-0']" aria-label="Estado en SUNAT">
                    <option value="">SUNAT: todos</option>
                    <option value="pendiente">Sin aceptar (pendientes y rechazados)</option>
                    <option value="aceptado">Aceptados</option>
                    <option value="observado">Observados</option>
                    <option value="rechazado">Rechazados</option>
                    <option value="baja_pendiente">Baja en proceso</option>
                    <option value="baja">Dados de baja</option>
                </select>
                <button
                    v-if="hayFiltros"
                    type="button"
                    class="col-span-2 inline-flex h-10 items-center justify-center gap-1.5 rounded-xl px-3 text-sm font-medium text-[#64748B] hover:bg-slate-100 md:col-span-1 dark:text-neutral-400 dark:hover:bg-neutral-800"
                    @click="limpiarFiltros"
                >
                    <X class="size-4" />
                    Limpiar
                </button>
            </div>
        </div>

        <!-- Aviso tras convertir una nota de venta -->
        <div
            v-if="ticketConversion"
            class="mb-4 flex flex-col gap-3 rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm sm:flex-row sm:items-center sm:justify-between dark:border-emerald-500/20 dark:bg-emerald-500/10"
        >
            <div class="flex items-center gap-2 text-emerald-800 dark:text-emerald-300">
                <CheckCircle2 class="size-5 shrink-0" />
                <span>{{ ticketConversion.mensaje }}</span>
            </div>
            <div class="flex items-center gap-2">
                <button
                    type="button"
                    class="inline-flex h-9 items-center gap-2 rounded-xl bg-emerald-600 px-4 text-sm font-semibold text-white transition-colors hover:bg-emerald-700"
                    @click="imprimirTicket(ticketConversion.ticket)"
                >
                    <Printer class="size-4" />
                    Imprimir ticket
                </button>
                <button
                    class="rounded-lg p-1.5 text-emerald-700 hover:bg-emerald-100 dark:text-emerald-400 dark:hover:bg-emerald-950/40"
                    title="Cerrar"
                    @click="ticketConversion = null"
                >
                    <X class="size-4" />
                </button>
            </div>
        </div>

        <!-- Tabla (PC) y tarjetas (celular) -->
        <div class="overflow-hidden rounded-2xl border border-[#E2E8F0] bg-white dark:border-neutral-800 dark:bg-neutral-900">
            <div class="@container relative hidden overflow-x-auto md:block">
                <table class="w-full min-w-[44rem] text-left text-sm">
                    <thead class="border-b border-[#E2E8F0] bg-slate-50/70 text-[11px] text-[#64748B] uppercase dark:border-neutral-800 dark:bg-neutral-950/40 dark:text-neutral-400">
                        <tr>
                            <th v-for="col in COLUMNAS" :key="col.id" class="px-3 py-3 @max-7xl:px-2" :class="[col.clase, col.id === 'vendedor' ? claseVendedor : '']">
                                <span v-if="col.sinOrden" class="font-semibold tracking-wider uppercase">{{ col.titulo }}</span>
                                <button
                                    v-else
                                    type="button"
                                    class="inline-flex items-center gap-1 font-semibold tracking-wider uppercase transition-colors hover:text-[#0F172A] dark:hover:text-neutral-100"
                                    :class="orden.columna === col.id ? 'text-[#0F172A] dark:text-neutral-100' : ''"
                                    :aria-label="`Ordenar por ${col.titulo}`"
                                    @click="ordenarPor(col.id)"
                                >
                                    {{ col.titulo }}
                                    <ChevronUp v-if="orden.columna === col.id && orden.dir === 'asc'" class="size-3.5" />
                                    <ChevronDown v-else-if="orden.columna === col.id" class="size-3.5" />
                                    <ChevronsUpDown v-else class="size-3.5 opacity-60" />
                                </button>
                            </th>
                            <th class="py-3 pr-4 text-right font-semibold tracking-wider">Acciones</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-[#F1F5F9] dark:divide-neutral-800">
                        <tr v-if="!comprobantes.data.length">
                            <td :colspan="COLUMNAS.length + 1" class="px-4 py-14 text-center text-neutral-500 dark:text-neutral-400">
                                <div class="sticky left-4 max-w-[calc(100cqw-2rem)]">
                                    <ReceiptText class="mx-auto mb-2 size-8 text-neutral-300 dark:text-neutral-600" />
                                    No hay comprobantes que mostrar.
                                </div>
                            </td>
                        </tr>
                        <template v-for="c in comprobantes.data" :key="c.id">
                            <tr
                                class="cursor-pointer transition-colors hover:bg-slate-50/80 dark:hover:bg-neutral-800/40"
                                :class="c.estado === 'anulado' ? 'opacity-70' : ''"
                                title="Ver detalle"
                                @click="verDetalle(c)"
                            >
                                <td class="py-4 pr-3 pl-5">
                                    <p class="font-semibold whitespace-nowrap text-[#0F172A] dark:text-neutral-100">{{ numero(c) }}</p>
                                    <p v-if="c.notas?.length" class="text-xs whitespace-nowrap text-amber-600 dark:text-amber-400">
                                        {{ c.notas.length }} nota{{ c.notas.length > 1 ? 's' : '' }} de crédito
                                    </p>
                                </td>
                                <td class="px-3 py-4 @max-7xl:px-2">
                                    <span class="inline-flex items-center gap-1.5 rounded-lg px-2.5 py-1 text-xs font-semibold whitespace-nowrap" :class="estiloTipo(c).clase">
                                        <FileText class="size-3.5 @max-7xl:hidden" />
                                        {{ estiloTipo(c).texto }}
                                    </span>
                                </td>
                                <td class="px-3 py-4 @max-7xl:px-2 whitespace-nowrap">
                                    <p class="flex items-center gap-2 text-[#0F172A] dark:text-neutral-100"><CalendarDays class="size-4 text-[#94A3B8] @max-7xl:hidden" />{{ fecha(c) }}</p>
                                    <p class="mt-0.5 flex items-center gap-2 text-xs text-[#64748B] dark:text-neutral-400"><Clock3 class="size-4 text-[#94A3B8] @max-7xl:hidden" />{{ hora(c) }}</p>
                                </td>
                                <td v-if="multisucursal" class="px-3 py-4 @max-7xl:px-2 whitespace-nowrap text-[#475569] dark:text-neutral-300">{{ c.sucursal?.nombre ?? '—' }}</td>
                                <td class="w-full max-w-0 min-w-36 px-3 py-4 @max-7xl:px-2">
                                    <div class="flex items-center gap-3 @max-7xl:gap-2">
                                        <span class="grid size-9 shrink-0 place-items-center rounded-full text-sm font-semibold" :class="c.cliente_nombre ? colorAvatar(c.cliente_nombre) : 'bg-slate-100 text-[#64748B] dark:bg-neutral-800 dark:text-neutral-400'">
                                            <template v-if="c.cliente_nombre">{{ inicial(c.cliente_nombre) }}</template>
                                            <Users v-else class="size-4" />
                                        </span>
                                        <div class="min-w-0">
                                            <p class="truncate font-medium text-[#0F172A] dark:text-neutral-100" :title="c.cliente_nombre ?? ''">{{ c.cliente_nombre ?? 'Público general' }}</p>
                                            <p class="truncate text-xs text-[#94A3B8]">{{ c.cliente_numero_doc || '—' }}</p>
                                        </div>
                                    </div>
                                </td>
                                <td class="px-3 py-4 @max-7xl:px-2 text-right text-base font-bold whitespace-nowrap text-[#0F172A] tabular-nums dark:text-neutral-100">{{ soles(c.total, c.moneda) }}</td>
                                <td class="px-3 py-4 @max-7xl:px-2"><span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold whitespace-nowrap" :class="c.es_credito ? 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300' : 'bg-slate-100 text-[#475569] dark:bg-neutral-800 dark:text-neutral-300'" data-condicion>{{ c.es_credito ? 'Crédito' : 'Contado' }}</span><span v-if="etiquetaDetraccion(c)" class="mt-1 flex w-fit rounded-full px-2.5 py-1 text-xs font-semibold whitespace-nowrap" :class="etiquetaDetraccion(c)[1]" :title="etiquetaDetraccion(c)[2]" :data-detraccion-estado="c.detraccion_estado">{{ etiquetaDetraccion(c)[0] }}</span><span v-if="etiquetaRetencion(c)" class="mt-1 flex w-fit rounded-full px-2.5 py-1 text-xs font-semibold whitespace-nowrap" :class="etiquetaRetencion(c)[1]" :title="etiquetaRetencion(c)[2]" :data-retencion-estado="c.retencion_estado">{{ etiquetaRetencion(c)[0] }}</span></td>
                                <td v-if="usaCanalVenta" class="px-3 py-4 @max-7xl:px-2 whitespace-nowrap text-[#475569] dark:text-neutral-300" data-canal>{{ NOMBRE_CANAL[c.canal_venta] ?? '—' }}</td>
                                <td class="px-3 py-4 @max-7xl:px-2">
                                    <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold" :class="c.estado === 'emitido' ? ESTILO_OK : ESTILO_ERROR">
                                        {{ c.estado === 'emitido' ? 'Emitido' : 'Anulado' }}
                                    </span>
                                </td>
                                <td class="px-3 py-4 @max-7xl:px-2">
                                    <button
                                        v-if="esElectronico(c) && puede('comprobantes.sunat') && (puedeReenviar(c) || bajaPendiente(c))"
                                        type="button"
                                        class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold whitespace-nowrap ring-1 ring-transparent transition hover:ring-current disabled:opacity-60"
                                        :class="badgeSunat(c)[1]"
                                        :disabled="enviandoSunat === c.id"
                                        :title="(bajaPendiente(c) ? 'Consultar la baja en SUNAT' : 'Enviar a SUNAT') + (c.sunat?.mensaje_sunat ? ` · ${c.sunat.mensaje_sunat}` : '')"
                                        @click.stop="enviarSunat(c)"
                                    >
                                        <LoaderCircle v-if="enviandoSunat === c.id" class="size-3 animate-spin" />
                                        <CloudUpload v-else class="size-3" />
                                        {{ badgeSunat(c)[0] }}
                                    </button>
                                    <span
                                        v-else-if="esElectronico(c)"
                                        class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold whitespace-nowrap"
                                        :class="badgeSunat(c)[1]"
                                        :title="c.sunat?.mensaje_sunat ?? ''"
                                    >
                                        {{ badgeSunat(c)[0] }}
                                    </span>
                                    <span v-else class="inline-flex rounded-full bg-slate-100 px-3 py-1 text-xs font-semibold whitespace-nowrap text-[#94A3B8] dark:bg-neutral-800 dark:text-neutral-500" title="Las notas de venta no van a SUNAT">No aplica</span>
                                </td>
                                <td class="px-3 py-4 @max-7xl:px-2" :class="claseVendedor">
                                    <span class="block max-w-40 truncate text-[#475569] dark:text-neutral-300" :title="c.usuario?.nombre_completo ?? ''" data-vendedor>{{ primerNombre(c.usuario?.nombre_completo) }}</span>
                                </td>
                                <td class="py-4 pr-4">
                                    <div class="flex items-center justify-end gap-1.5 @max-7xl:gap-1">
                                        <button type="button" :class="claseAccion" title="Imprimir ticket" aria-label="Imprimir ticket" @click.stop="imprimirTicket(`/comprobantes/${c.id}/ticket`)">
                                            <Printer class="size-4" />
                                        </button>
                                        <a :href="`/comprobantes/${c.id}/a4`" target="_blank" rel="noopener" :class="claseAccion" title="PDF en A4" aria-label="PDF en A4" @click.stop>
                                            <FileText class="size-4" />
                                        </a>
                                        <button
                                            v-if="puedeAnular(c)"
                                            type="button"
                                            class="grid size-10 place-items-center rounded-xl border border-red-200 bg-white text-red-600 transition-colors hover:bg-red-50 dark:border-red-500/30 dark:bg-neutral-900 dark:text-red-400 dark:hover:bg-red-950/40"
                                            title="Anular"
                                            aria-label="Anular"
                                            data-anular
                                            @click.stop="abrirAnulacion(c)"
                                        >
                                            <Ban class="size-4" />
                                        </button>
                                        <span v-else class="size-10" aria-hidden="true" />
                                        <span class="mx-1 h-7 w-px bg-[#E2E8F0] @max-7xl:mx-0 dark:bg-neutral-700" />
                                        <button
                                            type="button"
                                            class="relative grid size-9 place-items-center rounded-xl text-[#475569] transition-colors hover:bg-slate-100 dark:text-neutral-300 dark:hover:bg-neutral-800"
                                            :class="menu?.c.id === c.id ? 'bg-slate-100 dark:bg-neutral-800' : ''"
                                            title="Más acciones"
                                            aria-label="Más acciones"
                                            @click.stop="abrirMenu(c, $event)"
                                        >
                                            <EllipsisVertical class="size-5" />
                                            <span v-if="requiereAtencion(c)" class="absolute top-1.5 right-1.5 size-2 rounded-full bg-amber-500 ring-2 ring-white dark:ring-neutral-900" />
                                        </button>
                                    </div>
                                </td>
                            </tr>

                        </template>
                    </tbody>
                </table>
            </div>

            <!-- Celular: tarjetas -->
            <div class="divide-y divide-[#F1F5F9] md:hidden dark:divide-neutral-800">
                <p v-if="!comprobantes.data.length" class="px-4 py-12 text-center text-sm text-neutral-500 dark:text-neutral-400">
                    <ReceiptText class="mx-auto mb-2 size-8 text-neutral-300 dark:text-neutral-600" />
                    No hay comprobantes que mostrar.
                </p>
                <div v-for="c in comprobantes.data" :key="c.id" class="p-4" :class="c.estado === 'anulado' ? 'opacity-70' : ''">
                    <div class="flex items-start justify-between gap-3" @click="verDetalle(c)">
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-semibold text-[#0F172A] dark:text-neutral-100">{{ numero(c) }}</span>
                                <span class="inline-flex items-center gap-1 rounded-lg px-2 py-0.5 text-[11px] font-semibold" :class="estiloTipo(c).clase">{{ estiloTipo(c).texto }}</span>
                            </div>
                            <p class="mt-1 truncate text-sm text-[#475569] dark:text-neutral-300">{{ c.cliente_nombre ?? 'Público general' }}</p>
                            <p class="text-xs text-[#94A3B8]">{{ fecha(c) }} · {{ hora(c) }} · {{ primerNombre(c.usuario?.nombre_completo) }}</p>
                        </div>
                        <p class="shrink-0 text-lg font-bold text-[#0F172A] tabular-nums dark:text-neutral-100">{{ soles(c.total, c.moneda) }}</p>
                    </div>
                    <div class="mt-2.5 flex flex-wrap items-center gap-1.5">
                        <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold" :class="c.estado === 'emitido' ? ESTILO_OK : ESTILO_ERROR">{{ c.estado === 'emitido' ? 'Emitido' : 'Anulado' }}
                        </span>
                        <span v-if="esElectronico(c)" class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold" :class="badgeSunat(c)[1]">SUNAT: {{ badgeSunat(c)[0] }}
                        </span>
                        <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold whitespace-nowrap" :class="c.es_credito ? 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300' : 'bg-slate-100 text-[#475569] dark:bg-neutral-800 dark:text-neutral-300'" data-condicion>{{ c.es_credito ? 'Crédito' : 'Contado' }}</span>
                        <span v-if="usaCanalVenta && c.canal_venta" class="inline-flex rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold whitespace-nowrap text-[#475569] dark:bg-neutral-800 dark:text-neutral-300" data-canal>{{ NOMBRE_CANAL[c.canal_venta] }}</span>
                        <span v-if="etiquetaDetraccion(c)" class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold whitespace-nowrap" :class="etiquetaDetraccion(c)[1]" :title="etiquetaDetraccion(c)[2]" :data-detraccion-estado="c.detraccion_estado">{{ etiquetaDetraccion(c)[0] }}</span>
                        <span v-if="etiquetaRetencion(c)" class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold whitespace-nowrap" :class="etiquetaRetencion(c)[1]" :title="etiquetaRetencion(c)[2]" :data-retencion-estado="c.retencion_estado">{{ etiquetaRetencion(c)[0] }}</span>
                        <span v-if="c.notas?.length" class="text-xs font-medium text-amber-600 dark:text-amber-400">{{ c.notas.length }} N. crédito</span>
                    </div>
                    <div class="mt-3 flex items-center gap-1.5">
                        <button type="button" :class="claseAccion" aria-label="Imprimir ticket" @click="imprimirTicket(`/comprobantes/${c.id}/ticket`)"><Printer class="size-4" /></button>
                        <a :href="`/comprobantes/${c.id}/a4`" target="_blank" rel="noopener" :class="claseAccion" aria-label="PDF en A4"><FileText class="size-4" /></a>
                        <button v-if="puedeAnular(c)" type="button" class="grid size-10 place-items-center rounded-xl border border-red-200 bg-white text-red-600 hover:bg-red-50 dark:border-red-500/30 dark:bg-neutral-900 dark:text-red-400" aria-label="Anular" data-anular @click="abrirAnulacion(c)"><Ban class="size-4" /></button>
                        <button type="button" class="relative ml-auto grid size-10 place-items-center rounded-xl text-[#475569] hover:bg-slate-100 dark:text-neutral-300 dark:hover:bg-neutral-800" aria-label="Más acciones" @click.stop="abrirMenu(c, $event)">
                            <EllipsisVertical class="size-5" />
                            <span v-if="requiereAtencion(c)" class="absolute top-2 right-2 size-2 rounded-full bg-amber-500" />
                        </button>
                    </div>
                </div>
            </div>

            <!-- Paginación -->
            <div
                v-if="comprobantes.data.length"
                class="flex flex-col items-center justify-between gap-3 border-t border-stone-200 px-4 py-3 text-sm text-neutral-500 sm:flex-row dark:border-neutral-800 dark:text-neutral-400"
            >
                <span>Mostrando {{ comprobantes.from }}–{{ comprobantes.to }} de {{ comprobantes.total }} comprobantes</span>
                <div class="flex flex-wrap gap-1.5">
                    <template v-for="(link, i) in comprobantes.links" :key="i">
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

        <!-- Modal de detalle: productos y, si es electrónico, la respuesta de SUNAT -->
        <DetalleProductos v-if="ver" :titulo="`Detalle de ${numero(ver)}`" :detalles="ver.detalles" :total="ver.total" :unidades="unidades" :moneda="ver.moneda" @cerrar="verId = null">
                    <!-- pie: pago, SUNAT y notas de crédito (antes estaba en la fila desplegable) -->
                    <div
                        v-if="ver.orden_compra_cliente || ver.detraccion_estado || ver.retencion_estado || ver.pagos?.length || ver.estado === 'anulado' || ver.sunat_respuesta?.convertido_de || (esElectronico(ver) && (ver.sunat?.mensaje_sunat || ver.sunat?.xml_url || ver.sunat?.cdr_url)) || ver.notas?.length"
                        class="space-y-3 border-t border-[#E2E8F0] px-5 py-4 text-sm dark:border-neutral-800"
                    >
                        <p v-if="ver.pagos?.length" class="text-[#475569] dark:text-neutral-300">
                            <span class="text-[#94A3B8]">Pago:</span>
                            {{ ver.pagos.map((p) => `${p.medio_pago?.nombre ?? p.medio_pago_codigo} ${soles(p.monto_origen ?? p.monto, ver.moneda)}${p.referencia ? ` (${p.referencia})` : ''}`).join(' · ') }}
                        </p>
                        <!-- n.º de orden de compra del cliente (solo si la venta lo trae) -->
                        <p v-if="ver.orden_compra_cliente" class="text-[#475569] dark:text-neutral-300" data-orden-cliente-detalle>
                            <span class="text-[#94A3B8]">Orden de compra del cliente:</span> <span class="font-medium break-all text-[#0F172A] dark:text-neutral-100">{{ ver.orden_compra_cliente }}</span>
                        </p>
                        <!-- factura con detracción: lo que deposita el cliente en el banco, lo que paga al negocio y la constancia -->
                        <div v-if="ver.detraccion_estado" class="rounded-xl bg-slate-50 px-3 py-2.5 ring-1 ring-[#E2E8F0] dark:bg-neutral-950/60 dark:ring-neutral-800" data-detraccion-detalle>
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <p class="flex items-center gap-1.5 text-[11px] font-semibold tracking-wider text-[#94A3B8] uppercase">
                                    <Landmark class="size-4 shrink-0" />
                                    Detracción
                                </p>
                                <span v-if="etiquetaDetraccion(ver)" class="inline-flex rounded-full px-2 py-0.5 text-xs font-semibold" :class="etiquetaDetraccion(ver)[1]" :title="etiquetaDetraccion(ver)[2]">{{ etiquetaDetraccion(ver)[0] }}</span>
                            </div>
                            <p class="mt-1 font-medium text-[#0F172A] dark:text-neutral-100">{{ ver.detraccion_nombre }} · {{ porcentajeDetraccion(ver) }}</p>
                            <dl class="mt-1.5 space-y-1 text-[#475569] dark:text-neutral-300">
                                <div class="flex justify-between gap-3" data-detraccion-detalle-neto>
                                    <dt>El cliente te paga a ti</dt>
                                    <dd class="shrink-0 font-semibold tabular-nums text-[#0F172A] dark:text-neutral-100">{{ soles(ver.a_cobrar, ver.moneda) }}</dd>
                                </div>
                                <div class="flex justify-between gap-3" data-detraccion-detalle-deposito>
                                    <dt>{{ ver.detraccion_estado === 'depositada' ? 'Depositado en el Banco de la Nación' : 'Detracción (la deposita el cliente)' }}</dt>
                                    <dd class="shrink-0 font-semibold tabular-nums">S/ {{ Number(ver.detraccion_monto).toFixed(2) }}</dd>
                                </div>
                                <div v-if="ver.detraccion_cuenta" class="flex justify-between gap-3">
                                    <dt>Cuenta de detracciones</dt>
                                    <dd class="shrink-0 tabular-nums">{{ ver.detraccion_cuenta }}</dd>
                                </div>
                                <div v-if="ver.detraccion_constancia" class="flex justify-between gap-3" data-detraccion-constancia-dato>
                                    <dt>Constancia de depósito</dt>
                                    <dd class="min-w-0 text-right break-all">{{ ver.detraccion_constancia }} · {{ fechaCorta(ver.detraccion_fecha_pago) }}</dd>
                                </div>
                            </dl>
                            <button
                                v-if="puedeConstancia(ver)"
                                type="button"
                                class="mt-2.5 inline-flex h-10 w-full items-center justify-center gap-1.5 rounded-xl border border-stone-300 bg-white px-3 text-sm font-medium text-[#0F172A] hover:bg-stone-50 sm:w-auto dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-100 dark:hover:bg-neutral-800"
                                data-detraccion-constancia
                                @click="abrirConstancia(ver)"
                            >
                                <Landmark class="size-4" />
                                {{ ver.detraccion_constancia ? 'Corregir constancia' : 'Registrar constancia' }}
                            </button>
                        </div>
                        <!-- factura con retención del IGV: lo que retiene el cliente, lo que paga al negocio y su comprobante de retención -->
                        <div v-if="ver.retencion_estado" class="rounded-xl bg-slate-50 px-3 py-2.5 ring-1 ring-[#E2E8F0] dark:bg-neutral-950/60 dark:ring-neutral-800" data-retencion-detalle>
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <p class="flex items-center gap-1.5 text-[11px] font-semibold tracking-wider text-[#94A3B8] uppercase">
                                    <BadgePercent class="size-4 shrink-0" />
                                    Retención
                                </p>
                                <span v-if="etiquetaRetencion(ver)" class="inline-flex rounded-full px-2 py-0.5 text-xs font-semibold" :class="etiquetaRetencion(ver)[1]" :title="etiquetaRetencion(ver)[2]">{{ etiquetaRetencion(ver)[0] }}</span>
                            </div>
                            <p class="mt-1 font-medium text-[#0F172A] dark:text-neutral-100">Retención del IGV · {{ porcentajeRetencion(ver) }}</p>
                            <dl class="mt-1.5 space-y-1 text-[#475569] dark:text-neutral-300">
                                <div class="flex justify-between gap-3" data-retencion-detalle-neto>
                                    <dt>El cliente te paga a ti</dt>
                                    <dd class="shrink-0 font-semibold tabular-nums text-[#0F172A] dark:text-neutral-100">{{ soles(ver.a_cobrar, ver.moneda) }}</dd>
                                </div>
                                <div class="flex justify-between gap-3" data-retencion-detalle-monto>
                                    <dt>Retención (tu cliente la paga a SUNAT)</dt>
                                    <dd class="shrink-0 font-semibold tabular-nums">{{ soles(ver.retencion_monto, ver.moneda) }}</dd>
                                </div>
                                <div v-if="ver.retencion_comprobante" class="flex justify-between gap-3" data-retencion-comprobante-dato>
                                    <dt>Comprobante de retención</dt>
                                    <dd class="min-w-0 text-right break-all">{{ ver.retencion_comprobante }} · {{ fechaCorta(ver.retencion_fecha) }}</dd>
                                </div>
                            </dl>
                            <button
                                v-if="puedeComprobanteRetencion(ver)"
                                type="button"
                                class="mt-2.5 inline-flex h-10 w-full items-center justify-center gap-1.5 rounded-xl border border-stone-300 bg-white px-3 text-sm font-medium text-[#0F172A] hover:bg-stone-50 sm:w-auto dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-100 dark:hover:bg-neutral-800"
                                data-retencion-comprobante
                                @click="abrirRetencion(ver)"
                            >
                                <ReceiptText class="size-4" />
                                {{ ver.retencion_comprobante ? 'Corregir comprobante de retención' : 'Registrar comprobante de retención' }}
                            </button>
                        </div>
                        <p v-if="ver.sunat_respuesta?.convertido_de" class="text-xs text-[#64748B] dark:text-neutral-400">
                            Emitido a partir de la nota de venta <span class="font-semibold">{{ ver.sunat_respuesta.convertido_de }}</span>
                        </p>
                        <p v-if="ver.estado === 'anulado'" class="rounded-xl bg-red-50 px-3 py-2 text-xs text-red-800 dark:bg-red-500/15 dark:text-red-300">
                            Anulado: {{ ver.motivo_anulacion }}
                        </p>

                        <template v-if="esElectronico(ver)">
                            <div v-if="ver.sunat?.mensaje_sunat" class="flex items-start gap-2 rounded-xl bg-slate-50 px-3 py-2 text-xs text-[#475569] ring-1 ring-[#E2E8F0] dark:bg-neutral-950/60 dark:text-neutral-300 dark:ring-neutral-800">
                                <ShieldCheck class="mt-0.5 size-4 shrink-0 text-[#94A3B8]" />
                                <span class="break-words">
                                    {{ ver.sunat.mensaje_sunat }}
                                    <span v-if="ver.sunat.intentos > 1" class="text-[#94A3B8]">({{ ver.sunat.intentos }} intentos)</span>
                                </span>
                            </div>
                            <div v-if="ver.sunat?.xml_url || ver.sunat?.cdr_url" class="flex flex-wrap gap-2">
                                <a v-if="ver.sunat?.xml_url" :href="`/comprobantes/${ver.id}/xml`" :class="claseDescarga">
                                    <FileCode2 class="size-3.5" />
                                    Descargar XML
                                </a>
                                <a v-if="ver.sunat?.cdr_url" :href="`/comprobantes/${ver.id}/cdr`" :class="claseDescarga">
                                    <ShieldCheck class="size-3.5" />
                                    Descargar CDR
                                </a>
                            </div>
                        </template>

                        <div v-if="ver.notas?.length">
                            <p class="mb-1.5 text-[11px] font-semibold tracking-wider text-[#94A3B8] uppercase">Notas de crédito</p>
                            <div
                                v-for="n in ver.notas"
                                :key="n.id"
                                class="mb-1.5 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-xs dark:border-amber-500/20 dark:bg-amber-500/10"
                            >
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <span class="font-semibold">{{ numero(n) }}</span>
                                    <span class="text-[#64748B] dark:text-neutral-400">{{ nombreMotivo(n.motivo_nota) }}</span>
                                    <span class="inline-flex rounded-full px-2 py-0.5 font-semibold" :class="SUNAT_BADGES[n.sunat?.estado ?? 'pendiente']?.[1]" :title="n.sunat?.mensaje_sunat ?? ''">
                                        {{ SUNAT_BADGES[n.sunat?.estado ?? 'pendiente']?.[0] }}
                                    </span>
                                    <span class="ml-auto font-semibold text-amber-700 dark:text-amber-400">-{{ soles(n.total, ver.moneda) }}</span>
                                </div>
                                <div class="mt-1.5 flex items-center gap-1">
                                    <button
                                        v-if="puede('comprobantes.sunat') && puedeReemitir(n)"
                                        type="button"
                                        :disabled="enviandoSunat === n.id"
                                        class="inline-flex items-center gap-1 rounded-lg px-2 py-1 font-medium text-emerald-700 hover:bg-emerald-100 disabled:opacity-60 dark:text-emerald-400 dark:hover:bg-emerald-950/40"
                                        :title="AYUDA_REEMITIR"
                                        @click="reemitir(n)"
                                    >
                                        <RefreshCw class="size-3.5" :class="enviandoSunat === n.id ? 'animate-spin' : ''" />
                                        {{ enviandoSunat === n.id ? 'Reenviando...' : 'Corregir y reenviar' }}
                                    </button>
                                    <button
                                        v-else-if="puede('comprobantes.sunat') && ['pendiente', undefined].includes(n.sunat?.estado)"
                                        type="button"
                                        :disabled="enviandoSunat === n.id"
                                        class="inline-flex items-center gap-1 rounded-lg px-2 py-1 font-medium text-emerald-700 hover:bg-emerald-100 disabled:opacity-60 dark:text-emerald-400 dark:hover:bg-emerald-950/40"
                                        title="Reenviar la nota de crédito a SUNAT"
                                        @click="enviarSunat(n)"
                                    >
                                        <CloudUpload class="size-3.5" />
                                        {{ enviandoSunat === n.id ? 'Enviando...' : 'Enviar a SUNAT' }}
                                    </button>
                                    <span class="ml-auto flex items-center gap-0.5">
                                        <button type="button" title="Imprimir ticket" class="rounded-lg p-1.5 text-[#64748B] hover:bg-amber-100 dark:text-neutral-400 dark:hover:bg-amber-500/20" @click="imprimirTicket(`/comprobantes/${n.id}/ticket`)">
                                            <Printer class="size-3.5" />
                                        </button>
                                        <a :href="`/comprobantes/${n.id}/a4`" target="_blank" rel="noopener" title="PDF A4" class="rounded-lg p-1.5 text-[#64748B] hover:bg-amber-100 dark:text-neutral-400 dark:hover:bg-amber-500/20">
                                            <FileText class="size-3.5" />
                                        </a>
                                        <button type="button" title="Enviar por correo" class="rounded-lg p-1.5 text-[#64748B] hover:bg-amber-100 dark:text-neutral-400 dark:hover:bg-amber-500/20" @click="abrirCorreo(n)">
                                            <Mail class="size-3.5" />
                                        </button>
                                    </span>
                                </div>
                            </div>
                        </div>
                    </div>
        </DetalleProductos>

        <!-- Menú de más acciones -->
        <Teleport to="body">
            <div
                v-if="menu"
                ref="panelMenu"
                class="fixed z-40 w-64 overflow-hidden rounded-2xl border border-[#E2E8F0] bg-white p-1.5 text-sm text-[#0F172A] shadow-xl shadow-slate-900/10 dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-100"
                :style="{ left: `${menu.left}px`, top: `${menu.top}px`, transform: menu.arriba ? 'translateY(-100%)' : undefined }"
                role="menu"
            >
                <p class="px-2.5 pt-1.5 pb-1 text-[11px] font-semibold tracking-wider text-[#94A3B8] uppercase">{{ numero(menu.c) }}</p>
                <button type="button" :class="claseItemMenu" role="menuitem" @click="accion(verDetalle)">
                    <Eye class="size-4 text-[#64748B]" />
                    Ver detalle
                </button>
                <button type="button" :class="claseItemMenu" role="menuitem" data-menu-correo @click="accion(abrirCorreo)">
                    <Mail class="size-4 text-[#64748B]" />
                    Enviar por correo
                </button>
                <Link v-if="puedeGuia(menu.c)" :href="`/guias/crear?comprobante=${menu.c.id}`" :class="claseItemMenu" role="menuitem" data-menu-guia @click="menu = null">
                    <Navigation class="size-4 text-[#64748B]" />
                    Generar guía de remisión
                </Link>
                <button v-if="puedeConvertir(menu.c)" type="button" :class="claseItemMenu" role="menuitem" @click="accion(abrirConversion)">
                    <ReceiptText class="size-4 text-emerald-600" />
                    Emitir boleta o factura
                </button>
                <button v-if="puede('comprobantes.sunat') && puedeReemitir(menu.c)" type="button" :class="claseItemMenu" role="menuitem" :title="AYUDA_REEMITIR" @click="accion(reemitir)">
                    <RefreshCw class="size-4 text-emerald-600" />
                    Corregir y reenviar a SUNAT
                </button>
                <button v-if="puede('comprobantes.sunat') && (puedeReenviar(menu.c) || bajaPendiente(menu.c))" type="button" :class="claseItemMenu" role="menuitem" @click="accion(enviarSunat)">
                    <CloudUpload class="size-4 text-emerald-600" />
                    {{ bajaPendiente(menu.c) ? 'Consultar la baja en SUNAT' : 'Enviar a SUNAT' }}
                </button>
                <button v-if="puedeConstancia(menu.c)" type="button" :class="claseItemMenu" role="menuitem" data-menu-detraccion @click="accion(abrirConstancia)">
                    <Landmark class="size-4 text-emerald-600" />
                    {{ menu.c.detraccion_constancia ? 'Corregir constancia de detracción' : 'Registrar constancia de detracción' }}
                </button>
                <button v-if="puedeComprobanteRetencion(menu.c)" type="button" :class="claseItemMenu" role="menuitem" data-menu-retencion @click="accion(abrirRetencion)">
                    <ReceiptText class="size-4 text-emerald-600" />
                    {{ menu.c.retencion_comprobante ? 'Corregir comprobante de retención' : 'Registrar comprobante de retención' }}
                </button>
                <button v-if="puedeNotaCredito(menu.c)" type="button" :class="claseItemMenu" role="menuitem" @click="accion(abrirNotaCredito)">
                    <Undo2 class="size-4 text-amber-600" />
                    Emitir nota de crédito
                </button>
                <a v-if="menu.c.sunat?.xml_url" :href="`/comprobantes/${menu.c.id}/xml`" :class="claseItemMenu" role="menuitem" @click="menu = null">
                    <FileCode2 class="size-4 text-[#64748B]" />
                    Descargar XML
                </a>
                <a v-if="menu.c.sunat?.cdr_url" :href="`/comprobantes/${menu.c.id}/cdr`" :class="claseItemMenu" role="menuitem" @click="menu = null">
                    <ShieldCheck class="size-4 text-[#64748B]" />
                    Descargar CDR
                </a>
            </div>
        </Teleport>

        <!-- Modal nota de crédito -->
        <Teleport to="body">
            <div v-if="comprobanteNota" class="fixed inset-0 z-50 grid place-items-center p-4">
                <div class="fixed inset-0 bg-neutral-950/60" @click="comprobanteNota = null" />
                <form
                    class="relative w-full max-w-md rounded-2xl border border-stone-200 bg-white p-6 text-neutral-900 shadow-xl dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-100"
                    @submit.prevent="emitirNota"
                >
                    <div class="mb-4 flex items-center justify-between">
                        <h3 class="font-semibold tracking-tight">Nota de crédito sobre {{ numero(comprobanteNota) }}</h3>
                        <button
                            type="button"
                            class="rounded-lg p-1.5 text-neutral-400 hover:bg-stone-100 hover:text-neutral-700 dark:hover:bg-neutral-800 dark:hover:text-neutral-200"
                            @click="comprobanteNota = null"
                        >
                            <X class="size-5" />
                        </button>
                    </div>

                    <label class="mb-1 block text-sm font-medium" for="motivo-nc">Motivo *</label>
                    <select
                        id="motivo-nc"
                        v-model="formNota.motivo"
                        class="h-10 w-full rounded-xl border border-stone-300 bg-white px-3 text-sm focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/30 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950"
                    >
                        <option v-for="m in MOTIVOS_NC" :key="m.codigo" :value="m.codigo">{{ m.nombre }}</option>
                    </select>
                    <p v-if="formNota.errors.motivo" class="mt-1 text-xs text-red-600 dark:text-red-400">{{ formNota.errors.motivo }}</p>

                    <!-- items para devolucion parcial -->
                    <div v-if="formNota.motivo === '07'" class="mt-4">
                        <p class="mb-2 text-sm font-medium">Productos a devolver</p>
                        <div class="scroll-fino max-h-48 space-y-2 overflow-y-auto pr-1">
                            <div
                                v-for="d in comprobanteNota.detalles"
                                :key="d.id"
                                class="flex flex-wrap items-center justify-between gap-x-3 gap-y-2 rounded-xl border border-stone-200 px-3 py-2 text-sm dark:border-neutral-800"
                            >
                                <div class="min-w-0 flex-1">
                                    <p class="truncate">{{ d.descripcion }}</p>
                                    <p class="text-xs text-neutral-500 dark:text-neutral-400">
                                        Vendido: {{ Number(d.cantidad) }} × {{ soles(d.precio_unitario, comprobanteNota.moneda) }}
                                    </p>
                                </div>
                                <!-- equipo con serie / IMEI: se elige qué unidad vuelve y la cantidad sale sola -->
                                <template v-if="conSeriesNota(d)">
                                    <span class="shrink-0 rounded-lg bg-stone-100 px-2 py-1 text-xs font-semibold tabular-nums dark:bg-neutral-800" data-nc-series-contador>{{ (seriesNota[d.id] ?? []).length }} de {{ d.series_vendidas.length }}</span>
                                    <div class="flex w-full flex-wrap gap-1.5" data-nc-series>
                                        <label
                                            v-for="s in d.series_vendidas"
                                            :key="s.id"
                                            class="flex min-h-9 cursor-pointer items-center gap-2 rounded-lg border border-stone-200 px-2.5 py-1 font-mono text-xs transition-colors has-[:checked]:border-emerald-500 has-[:checked]:bg-emerald-50 dark:border-neutral-700 dark:has-[:checked]:border-emerald-600 dark:has-[:checked]:bg-emerald-950/30"
                                            :title="s.serie_alterna ? `2.º IMEI: ${s.serie_alterna}` : undefined"
                                        >
                                            <input type="checkbox" class="size-4 rounded accent-emerald-600" :checked="(seriesNota[d.id] ?? []).includes(s.id)" :data-nc-serie="s.numero_serie" @change="alternarSerieNota(d, s.id)" />
                                            {{ s.numero_serie }}
                                        </label>
                                    </div>
                                </template>
                                <input
                                    v-else
                                    v-model="cantidadesNota[d.id]"
                                    type="number"
                                    min="0"
                                    :max="Number(d.cantidad)"
                                    step="any"
                                    placeholder="0"
                                    class="h-9 w-20 rounded-lg border border-stone-300 bg-white px-2 text-right text-sm focus:border-emerald-500 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950"
                                />
                            </div>
                        </div>
                        <p v-if="formNota.errors.items" class="mt-1 text-xs text-red-600 dark:text-red-400">{{ formNota.errors.items }}</p>
                    </div>

                    <div class="mt-4">
                        <label class="mb-1 block text-sm font-medium" for="medio-nc">Devolver por *</label>
                        <select
                            id="medio-nc"
                            v-model="formNota.medio_pago_codigo"
                            class="h-10 w-full rounded-xl border border-stone-300 bg-white px-3 text-sm focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/30 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950"
                        >
                            <option v-for="mp in mediosNota" :key="mp.codigo" :value="mp.codigo">{{ mp.nombre }}</option>
                        </select>
                        <p v-if="formNota.errors.medio_pago_codigo" class="mt-1 text-xs text-red-600 dark:text-red-400">{{ formNota.errors.medio_pago_codigo }}</p>
                    </div>

                    <div v-if="medioSeleccionadoNota?.requiere_referencia" class="mt-4">
                        <label class="mb-1 block text-sm font-medium" for="referencia-nc">Referencia</label>
                        <input
                            id="referencia-nc"
                            v-model="formNota.referencia"
                            type="text"
                            placeholder="Nº de operación"
                            class="h-10 w-full rounded-xl border border-stone-300 bg-white px-3 text-sm placeholder-neutral-400 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/30 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:placeholder-neutral-500"
                        />
                        <p v-if="formNota.errors.referencia" class="mt-1 text-xs text-red-600 dark:text-red-400">{{ formNota.errors.referencia }}</p>
                    </div>

                    <div class="mt-4 flex items-center justify-between rounded-xl bg-stone-100 px-4 py-2.5 text-sm dark:bg-neutral-800">
                        <span class="text-neutral-500 dark:text-neutral-400">Total a acreditar</span>
                        <span class="font-semibold">{{ soles(totalNota, comprobanteNota.moneda) }}</span>
                    </div>

                    <p class="mt-3 text-xs text-neutral-500 dark:text-neutral-400">
                        Se repone el stock de lo devuelto. Si la venta fue al crédito, se descuenta primero de la deuda del cliente;
                        el resto se devuelve por el medio elegido (solo el efectivo sale de tu caja abierta).
                        La nota se envía a SUNAT automáticamente.
                    </p>

                    <div class="mt-5 flex justify-end gap-2">
                        <button
                            type="button"
                            class="rounded-xl border border-stone-300 px-4 py-2 text-sm font-medium hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800"
                            @click="comprobanteNota = null"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="formNota.processing || totalNota <= 0"
                            class="rounded-xl bg-emerald-600 px-5 py-2 text-sm font-semibold text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60"
                        >
                            {{ formNota.processing ? 'Emitiendo...' : 'Emitir nota de crédito' }}
                        </button>
                    </div>
                </form>
            </div>
        </Teleport>

        <!-- Modal convertir nota de venta -->
        <Teleport to="body">
            <div v-if="comprobanteConvertir" class="fixed inset-0 z-50 grid place-items-center overflow-y-auto p-4">
                <div class="fixed inset-0 bg-neutral-950/60" @click="comprobanteConvertir = null" />
                <form
                    class="relative w-full max-w-md rounded-2xl border border-stone-200 bg-white p-6 text-neutral-900 shadow-xl dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-100"
                    @submit.prevent="convertir"
                >
                    <div class="mb-4 flex items-center justify-between">
                        <div>
                            <h3 class="font-semibold tracking-tight">Emitir comprobante electrónico</h3>
                            <p class="text-xs text-neutral-500 dark:text-neutral-400">
                                A partir de la nota de venta {{ numero(comprobanteConvertir) }} · {{ soles(comprobanteConvertir.total, comprobanteConvertir.moneda) }}
                            </p>
                        </div>
                        <button
                            type="button"
                            class="rounded-lg p-1.5 text-neutral-400 hover:bg-stone-100 hover:text-neutral-700 dark:hover:bg-neutral-800 dark:hover:text-neutral-200"
                            @click="comprobanteConvertir = null"
                        >
                            <X class="size-5" />
                        </button>
                    </div>

                    <!-- Tipo -->
                    <p class="mb-1 text-sm font-medium">Tipo *</p>
                    <div class="grid gap-2" :class="esRus ? 'grid-cols-1' : 'grid-cols-2'">
                        <button
                            v-for="t in esRus ? [{ codigo: '03', nombre: 'Boleta' }] : [{ codigo: '03', nombre: 'Boleta' }, { codigo: '01', nombre: 'Factura' }]"
                            :key="t.codigo"
                            type="button"
                            class="h-10 rounded-xl border text-sm font-medium transition-colors"
                            :class="tipoConversion === t.codigo
                                ? 'border-emerald-600 bg-emerald-600 text-white'
                                : 'border-stone-300 hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800'"
                            @click="tipoConversion = t.codigo"
                        >
                            {{ t.nombre }}
                        </button>
                    </div>
                    <p v-if="erroresConversion.tipo" class="mt-1 text-xs text-red-600 dark:text-red-400">{{ erroresConversion.tipo }}</p>

                    <!-- Cliente -->
                    <p class="mt-4 mb-1 text-sm font-medium">Cliente</p>
                    <div
                        v-if="clienteConversion"
                        class="flex items-center justify-between gap-3 rounded-xl border border-emerald-200 bg-emerald-50 px-3 py-2 dark:border-emerald-500/20 dark:bg-emerald-500/10"
                    >
                        <div class="flex min-w-0 items-center gap-2">
                            <UserRound class="size-4 shrink-0 text-emerald-600 dark:text-emerald-400" />
                            <div class="min-w-0">
                                <p class="truncate text-sm font-medium">{{ clienteConversion.nombre }}</p>
                                <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ clienteConversion.numero_documento ?? 'Sin documento' }}</p>
                            </div>
                        </div>
                        <button
                            type="button"
                            class="rounded-lg p-1.5 text-neutral-400 hover:bg-emerald-100 hover:text-neutral-700 dark:hover:bg-emerald-950/40 dark:hover:text-neutral-200"
                            title="Quitar cliente"
                            @click="clienteConversion = null"
                        >
                            <X class="size-4" />
                        </button>
                    </div>
                    <div v-else>
                        <div class="relative">
                            <Search class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-neutral-400" />
                            <input
                                v-model="buscarClienteConv"
                                autocomplete="off"
                                @focus="abrirClienteConv" @blur="cerrarClienteConv" @keydown.esc="cerrarClienteConv"
                                type="text"
                                placeholder="Buscar por nombre, DNI o RUC..."
                                class="h-10 w-full rounded-xl border border-stone-300 bg-white pr-9 pl-9 text-sm placeholder-neutral-400 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/30 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:placeholder-neutral-500"
                            />
                            <LoaderCircle v-if="buscandoClienteConv" class="absolute top-1/2 right-3 size-4 -translate-y-1/2 animate-spin text-neutral-400" />
                        </div>
                        <div
                            v-if="resultadosClienteConv.length"
                            @mousedown.prevent
                            class="scroll-fino mt-1 max-h-48 divide-y divide-stone-100 overflow-y-auto rounded-xl border border-stone-200 dark:divide-neutral-800 dark:border-neutral-800"
                        >
                            <p v-if="recientesClienteConv" class="px-3.5 pt-2.5 pb-1 text-[11px] font-semibold tracking-wide text-neutral-400 uppercase dark:text-neutral-500" data-recientes>Clientes recientes</p>
                            <button
                                v-for="cli in resultadosClienteConv"
                                :key="cli.id"
                                type="button"
                                class="block w-full px-3 py-2 text-left text-sm hover:bg-stone-50 dark:hover:bg-neutral-800"
                                @click="elegirClienteConversion(cli)"
                            >
                                {{ cli.nombre }}
                                <span v-if="cli.numero_documento" class="ml-2 text-xs text-neutral-500 dark:text-neutral-400">{{ cli.numero_documento }}</span>
                            </button>
                        </div>
                        <p
                            v-else-if="buscarClienteConv.trim() && !buscandoClienteConv"
                            class="mt-1 text-xs text-neutral-500 dark:text-neutral-400"
                        >
                            Sin resultados. Registra al cliente desde Clientes.
                        </p>
                        <p v-if="tipoConversion === '03'" class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">
                            Sin cliente: la boleta se emite a público general.
                        </p>
                    </div>
                    <p v-if="erroresConversion.cliente_id" class="mt-1 text-xs text-red-600 dark:text-red-400">{{ erroresConversion.cliente_id }}</p>

                    <!-- Ayuda -->
                    <p
                        v-if="tipoConversion === '01'"
                        class="mt-4 rounded-xl bg-stone-100 px-3 py-2 text-xs text-neutral-600 dark:bg-neutral-800 dark:text-neutral-300"
                    >
                        La factura necesita un cliente con RUC.
                    </p>
                    <p
                        v-else-if="Number(comprobanteConvertir.total) >= 700"
                        class="mt-4 rounded-xl bg-amber-100 px-3 py-2 text-xs text-amber-800 dark:bg-amber-500/15 dark:text-amber-300"
                    >
                        Las boletas desde S/ 700 deben identificar al cliente con su documento.
                    </p>

                    <div class="mt-5 flex justify-end gap-2">
                        <button
                            type="button"
                            class="rounded-xl border border-stone-300 px-4 py-2 text-sm font-medium hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800"
                            @click="comprobanteConvertir = null"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="convirtiendo || (tipoConversion === '01' && !clienteConversion)"
                            class="rounded-xl bg-emerald-600 px-5 py-2 text-sm font-semibold text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60"
                        >
                            {{ convirtiendo ? 'Emitiendo...' : 'Emitir' }}
                        </button>
                    </div>
                </form>
            </div>
        </Teleport>

        <!-- Modal constancia de detracción -->
        <Teleport to="body">
            <div v-if="comprobanteConstancia" class="fixed inset-0 z-[60] grid place-items-center p-4">
                <div class="fixed inset-0 bg-neutral-950/60" @click="comprobanteConstancia = null" />
                <form
                    class="relative w-full max-w-sm rounded-2xl border border-stone-200 bg-white p-6 text-neutral-900 shadow-xl dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-100"
                    data-detraccion-constancia-modal
                    @submit.prevent="guardarConstancia"
                >
                    <div class="mb-4 flex items-center justify-between gap-3">
                        <h3 class="font-semibold tracking-tight">Constancia de detracción · {{ numero(comprobanteConstancia) }}</h3>
                        <button
                            type="button"
                            class="rounded-lg p-1.5 text-neutral-400 hover:bg-stone-100 hover:text-neutral-700 dark:hover:bg-neutral-800 dark:hover:text-neutral-200"
                            @click="comprobanteConstancia = null"
                        >
                            <X class="size-5" />
                        </button>
                    </div>

                    <p class="text-sm text-neutral-500 dark:text-neutral-400">
                        Cuando tu cliente deposite los <span class="font-semibold whitespace-nowrap text-neutral-800 dark:text-neutral-100">S/ {{ Number(comprobanteConstancia.detraccion_monto).toFixed(2) }}</span> en tu cuenta del Banco de la Nación te dará una constancia. Anota aquí su número y la fecha. Es solo para tu control: no mueve tu caja.
                    </p>

                    <div class="mt-4">
                        <label class="mb-1 block text-sm font-medium" for="constancia_numero">Número de constancia *</label>
                        <input
                            id="constancia_numero"
                            v-model="formConstancia.constancia"
                            type="text"
                            inputmode="numeric"
                            maxlength="30"
                            autocomplete="off"
                            :class="[claseInput, 'w-full']"
                            placeholder="Ej. 123456789"
                            data-constancia-numero
                        />
                        <p v-if="formConstancia.errors.constancia" class="mt-1 text-xs text-red-600 dark:text-red-400">{{ formConstancia.errors.constancia }}</p>
                    </div>
                    <div class="mt-3">
                        <label class="mb-1 block text-sm font-medium" for="constancia_fecha">Fecha del depósito *</label>
                        <input
                            id="constancia_fecha"
                            v-model="formConstancia.fecha_pago"
                            type="date"
                            :max="hoy"
                            :class="[claseInput, 'w-full']"
                            data-constancia-fecha
                        />
                        <p v-if="formConstancia.errors.fecha_pago" class="mt-1 text-xs text-red-600 dark:text-red-400">{{ formConstancia.errors.fecha_pago }}</p>
                    </div>

                    <div class="mt-5 flex gap-2 sm:justify-end">
                        <button
                            type="button"
                            class="h-10 flex-1 rounded-xl border border-stone-300 px-4 text-sm font-medium hover:bg-stone-50 sm:flex-none dark:border-neutral-700 dark:hover:bg-neutral-800"
                            @click="comprobanteConstancia = null"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="formConstancia.processing || !formConstancia.constancia.trim() || !formConstancia.fecha_pago"
                            class="h-10 flex-1 rounded-xl bg-emerald-600 px-5 text-sm font-semibold text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60 sm:flex-none"
                            data-constancia-guardar
                        >
                            {{ formConstancia.processing ? 'Guardando...' : 'Guardar constancia' }}
                        </button>
                    </div>
                </form>
            </div>
        </Teleport>

        <!-- Modal comprobante de retención -->
        <Teleport to="body">
            <div v-if="comprobanteRetencion" class="fixed inset-0 z-[60] grid place-items-center p-4">
                <div class="fixed inset-0 bg-neutral-950/60" @click="comprobanteRetencion = null" />
                <form
                    class="relative w-full max-w-sm rounded-2xl border border-stone-200 bg-white p-6 text-neutral-900 shadow-xl dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-100"
                    data-retencion-comprobante-modal
                    @submit.prevent="guardarRetencion"
                >
                    <div class="mb-4 flex items-center justify-between gap-3">
                        <h3 class="font-semibold tracking-tight">Comprobante de retención · {{ numero(comprobanteRetencion) }}</h3>
                        <button
                            type="button"
                            class="rounded-lg p-1.5 text-neutral-400 hover:bg-stone-100 hover:text-neutral-700 dark:hover:bg-neutral-800 dark:hover:text-neutral-200"
                            @click="comprobanteRetencion = null"
                        >
                            <X class="size-5" />
                        </button>
                    </div>

                    <p class="text-sm text-neutral-500 dark:text-neutral-400">
                        Cuando tu cliente te pague, te dará un comprobante de retención (serie R…) por los <span class="font-semibold whitespace-nowrap text-neutral-800 dark:text-neutral-100">{{ soles(comprobanteRetencion.retencion_monto, comprobanteRetencion.moneda) }}</span> que retuvo. Anota aquí su número y la fecha. Es solo para tu control y el de tu contador: no mueve tu caja.
                    </p>

                    <div class="mt-4">
                        <label class="mb-1 block text-sm font-medium" for="retencion_numero">Número del comprobante de retención *</label>
                        <input
                            id="retencion_numero"
                            v-model="formRetencion.comprobante"
                            type="text"
                            maxlength="20"
                            autocomplete="off"
                            :class="[claseInput, 'w-full']"
                            placeholder="Ej. R001-123"
                            data-retencion-numero
                        />
                        <p v-if="formRetencion.errors.comprobante" class="mt-1 text-xs text-red-600 dark:text-red-400">{{ formRetencion.errors.comprobante }}</p>
                    </div>
                    <div class="mt-3">
                        <label class="mb-1 block text-sm font-medium" for="retencion_fecha">Fecha del comprobante *</label>
                        <input
                            id="retencion_fecha"
                            v-model="formRetencion.fecha"
                            type="date"
                            :max="hoy"
                            :class="[claseInput, 'w-full']"
                            data-retencion-fecha
                        />
                        <p v-if="formRetencion.errors.fecha" class="mt-1 text-xs text-red-600 dark:text-red-400">{{ formRetencion.errors.fecha }}</p>
                    </div>

                    <div class="mt-5 flex gap-2 sm:justify-end">
                        <button
                            type="button"
                            class="h-10 flex-1 rounded-xl border border-stone-300 px-4 text-sm font-medium hover:bg-stone-50 sm:flex-none dark:border-neutral-700 dark:hover:bg-neutral-800"
                            @click="comprobanteRetencion = null"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="formRetencion.processing || !formRetencion.comprobante.trim() || !formRetencion.fecha"
                            class="h-10 flex-1 rounded-xl bg-emerald-600 px-5 text-sm font-semibold text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60 sm:flex-none"
                            data-retencion-guardar
                        >
                            {{ formRetencion.processing ? 'Guardando...' : 'Guardar comprobante' }}
                        </button>
                    </div>
                </form>
            </div>
        </Teleport>

        <!-- Modal anulación -->
        <Teleport to="body">
            <div v-if="comprobanteAnular" class="fixed inset-0 z-50 grid place-items-center p-4">
                <div class="fixed inset-0 bg-neutral-950/60" @click="comprobanteAnular = null" />
                <form
                    class="relative w-full max-w-sm rounded-2xl border border-stone-200 bg-white p-6 text-neutral-900 shadow-xl dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-100"
                    @submit.prevent="anular"
                >
                    <div class="mb-4 flex items-center justify-between">
                        <h3 class="font-semibold tracking-tight">Anular {{ numero(comprobanteAnular) }}</h3>
                        <button
                            type="button"
                            class="rounded-lg p-1.5 text-neutral-400 hover:bg-stone-100 hover:text-neutral-700 dark:hover:bg-neutral-800 dark:hover:text-neutral-200"
                            @click="comprobanteAnular = null"
                        >
                            <X class="size-5" />
                        </button>
                    </div>

                    <p class="text-sm text-neutral-500 dark:text-neutral-400">
                        Se repondrá el stock vendido y los pagos dejarán de contar en caja. Esta acción no se puede deshacer.
                    </p>

                    <div class="mt-4">
                        <label class="mb-1 block text-sm font-medium" for="motivo">Motivo *</label>
                        <input
                            id="motivo"
                            v-model="formAnular.motivo"
                            type="text"
                            class="h-10 w-full rounded-xl border border-stone-300 bg-white px-3 text-sm placeholder-neutral-400 focus:border-red-500 focus:ring-2 focus:ring-red-400/30 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:placeholder-neutral-500"
                            placeholder="Ej. error de digitación"
                            autofocus
                        />
                        <p v-if="formAnular.errors.motivo" class="mt-1 text-xs text-red-600 dark:text-red-400">{{ formAnular.errors.motivo }}</p>
                    </div>

                    <div class="mt-5 flex justify-end gap-2">
                        <button
                            type="button"
                            class="rounded-xl border border-stone-300 px-4 py-2 text-sm font-medium hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800"
                            @click="comprobanteAnular = null"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="formAnular.processing"
                            class="rounded-xl bg-red-600 px-5 py-2 text-sm font-semibold text-white transition-colors hover:bg-red-700 disabled:cursor-not-allowed disabled:opacity-60"
                        >
                            {{ formAnular.processing ? 'Anulando...' : 'Anular comprobante' }}
                        </button>
                    </div>
                </form>
            </div>
        </Teleport>

        <!-- Modal enviar por correo -->
        <Teleport to="body">
            <div v-if="comprobanteCorreo" class="fixed inset-0 z-50 grid place-items-center p-4">
                <div class="fixed inset-0 bg-neutral-950/60" @click="comprobanteCorreo = null" />
                <form
                    class="relative w-full max-w-sm rounded-2xl border border-stone-200 bg-white p-6 text-neutral-900 shadow-xl dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-100"
                    @submit.prevent="enviarCorreo"
                >
                    <div class="mb-4 flex items-center justify-between">
                        <h3 class="font-semibold tracking-tight">Enviar {{ numero(comprobanteCorreo) }} por correo</h3>
                        <button
                            type="button"
                            class="rounded-lg p-1.5 text-neutral-400 hover:bg-stone-100 hover:text-neutral-700 dark:hover:bg-neutral-800 dark:hover:text-neutral-200"
                            @click="comprobanteCorreo = null"
                        >
                            <X class="size-5" />
                        </button>
                    </div>

                    <label class="mb-1 block text-sm font-medium" for="email-correo">Correo *</label>
                    <input
                        id="email-correo"
                        v-model="formCorreo.email"
                        type="email"
                        placeholder="cliente@correo.com"
                        autofocus
                        class="h-10 w-full rounded-xl border border-stone-300 bg-white px-3 text-sm placeholder-neutral-400 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/30 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:placeholder-neutral-500"
                    />
                    <p v-if="formCorreo.errors.email" class="mt-1 text-xs text-red-600 dark:text-red-400">{{ formCorreo.errors.email }}</p>

                    <label
                        v-if="comprobanteCorreo.cliente_id && !comprobanteCorreo.cliente?.email"
                        class="mt-3 flex items-center gap-2 text-sm"
                    >
                        <input
                            v-model="formCorreo.guardar_en_cliente"
                            type="checkbox"
                            class="size-4 rounded border-stone-300 text-emerald-600 focus:ring-emerald-500 dark:border-neutral-700"
                        />
                        Guardar este correo en la ficha del cliente
                    </label>

                    <p class="mt-3 text-xs text-neutral-500 dark:text-neutral-400">
                        Se adjunta el PDF y, si fue enviado a SUNAT, el XML firmado.
                    </p>

                    <div class="mt-5 flex justify-end gap-2">
                        <button
                            type="button"
                            class="rounded-xl border border-stone-300 px-4 py-2 text-sm font-medium hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800"
                            @click="comprobanteCorreo = null"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="formCorreo.processing"
                            class="rounded-xl bg-emerald-600 px-5 py-2 text-sm font-semibold text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60"
                        >
                            {{ formCorreo.processing ? 'Enviando...' : 'Enviar' }}
                        </button>
                    </div>
                </form>
            </div>
        </Teleport>
    </AppLayout>
</template>
