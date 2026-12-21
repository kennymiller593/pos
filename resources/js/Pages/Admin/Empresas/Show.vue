<script setup>
import { computed, ref, watch } from 'vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import {
    ArrowLeft,
    Bot,
    Boxes,
    CalendarClock,
    CalendarPlus,
    CreditCard,
    FileSignature,
    FileText,
    Pencil,
    Globe,
    LogIn,
    Package,
    Power,
    Receipt,
    ScrollText,
    ShoppingCart,
    Store,
    Users,
    UserRound,
    Wallet,
    X,
} from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import { useConfirmar } from '@/composables/confirmar'

const props = defineProps({
    empresa: { type: Object, required: true },
    suscripcion: { type: Object, default: () => ({ estado: 'sin_plan' }) },
    historial: { type: Array, default: () => [] },
    pagos: { type: Array, default: () => [] },
    usuarios: { type: Array, default: () => [] },
    planes: { type: Array, default: () => [] },
    agentes: { type: Array, default: () => [] },
})

// adicional "Agente de IA": activar o quitar cada agente de la plataforma en esta empresa
const formAgente = useForm({ limite_mensual: null })
const agenteEnCurso = ref(null)
async function alternarAgente(a) {
    if (a.activo) {
        const ok = await confirmar({
            titulo: `Quitar "${a.nombre}"`,
            mensaje: `${props.empresa.razon_social} dejará de ver este asistente. Sus conversaciones se conservan por si lo reactivas.`,
            textoConfirmar: 'Quitar',
            peligro: true,
        })
        if (!ok) return
    }
    agenteEnCurso.value = a.id
    formAgente.post(`/admin/empresas/${props.empresa.id}/agentes/${a.id}`, { preserveScroll: true, onFinish: () => (agenteEnCurso.value = null) })
}

const { confirmar } = useConfirmar()

// "entrar como": abre sesión como ese usuario para dar soporte (queda en auditoría)
async function entrarComo(u) {
    const ok = await confirmar({
        titulo: `Entrar como ${u.nombre_completo}`,
        mensaje: `Verás ${props.empresa.razon_social} tal como la ve ${u.nombre_completo}, sin su contraseña. Quedará registrado en la auditoría y podrás volver a la plataforma cuando quieras.`,
        textoConfirmar: 'Entrar como',
    })
    if (ok) router.post(`/admin/empresas/${props.empresa.id}/entrar`, { usuario_id: u.id })
}

// ---- formato ----
// 'YYYY-MM-DD' como fecha local (evita el desfase de un dia por UTC)
function aFecha(iso) {
    if (!iso) return null
    const [a, m, d] = String(iso).slice(0, 10).split('-').map(Number)
    return new Date(a, m - 1, d)
}
function fechaCorta(iso) {
    const f = aFecha(iso)
    return f ? f.toLocaleDateString('es-PE', { day: '2-digit', month: 'short', year: 'numeric' }) : '—'
}
function fechaLarga(iso) {
    const f = aFecha(iso)
    return f ? f.toLocaleDateString('es-PE', { day: '2-digit', month: 'long', year: 'numeric' }) : '—'
}
function fechaHora(iso) {
    if (!iso) return '—'
    const f = new Date(String(iso).replace(' ', 'T'))
    if (Number.isNaN(f.getTime())) return fechaCorta(iso)
    return f.toLocaleDateString('es-PE', { day: '2-digit', month: 'short', year: 'numeric' }) + ' ' +
        f.toLocaleTimeString('es-PE', { hour: '2-digit', minute: '2-digit' })
}
const numero = (n) => Number(n ?? 0).toLocaleString('es-PE')
function soles(n) {
    const v = Number(n ?? 0)
    return `S/ ${Number.isInteger(v) ? v : v.toFixed(2)}`
}

const AMBAR = 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300'
const VERDE = 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300'
const ROJO = 'bg-red-100 text-red-700 dark:bg-red-500/15 dark:text-red-400'
const GRIS = 'bg-stone-100 text-neutral-600 dark:bg-neutral-800 dark:text-neutral-300'

// ---- suscripcion ----
const ESTADOS = {
    activa: { texto: 'Activa', clase: VERDE },
    en_gracia: { texto: 'En periodo de gracia', clase: AMBAR },
    vencida: { texto: 'Vencida', clase: ROJO },
    sin_plan: { texto: 'Sin plan', clase: ROJO },
}
const estadoSus = computed(() => ESTADOS[props.suscripcion?.estado] ?? ESTADOS.sin_plan)
const nombrePlan = computed(() => {
    const s = props.suscripcion ?? {}
    if (s.estado === 'sin_plan') return 'Sin plan'
    return s.es_prueba ? 'Prueba gratuita' : (s.plan || 'Sin plan')
})
const badgePlan = computed(() => {
    const s = props.suscripcion ?? {}
    if (s.estado === 'sin_plan') return null
    if (s.es_prueba) return { texto: 'Prueba', clase: AMBAR }
    return { texto: s.plan ?? 'Plan', clase: ['vencida'].includes(s.estado) ? ROJO : VERDE }
})
const textoDias = computed(() => {
    const s = props.suscripcion ?? {}
    const d = s.dias_restantes
    if (d === null || d === undefined || !s.fecha_fin) return null
    if (d < 0) {
        const n = Math.abs(d)
        return `Venció hace ${n} día${n === 1 ? '' : 's'}`
    }
    if (d === 0) return 'Vence hoy'
    return d === 1 ? 'Queda 1 día' : `Quedan ${d} días`
})

const ESTADOS_HISTORIAL = {
    activa: VERDE,
    en_gracia: AMBAR,
    vencida: GRIS,
    cancelada: ROJO,
}
const etiquetaEstado = (e) => (e ? e.charAt(0).toUpperCase() + e.slice(1).replace('_', ' ') : '—')

// ---- acciones ----
const planInicial = (() => {
    const s = props.suscripcion ?? {}
    if (s.plan_codigo && !s.es_prueba && props.planes.some((p) => p.codigo === s.plan_codigo)) return s.plan_codigo
    return props.planes.find((p) => p.codigo !== 'prueba')?.codigo ?? props.planes[0]?.codigo ?? ''
})()

// hoy en la hora local (no en UTC): por la noche en Perú toISOString ya sería mañana
function hoyIso() {
    const d = new Date()
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
}

const MEDIOS = ['Yape', 'Plin', 'Transferencia', 'Depósito', 'Efectivo']

const formPlan = useForm({ plan: planInicial, meses: 1, nota: '', monto: null, fecha_pago: hoyIso(), medio: '' })
const formExtender = useForm({ dias: 7 })
const formVencimiento = useForm({ fecha_fin: props.suscripcion?.fecha_fin ? String(props.suscripcion.fecha_fin).slice(0, 10) : '' })
// tras guardar llegan props nuevos: el campo muestra la fecha vigente
watch(() => props.suscripcion?.fecha_fin, (f) => { formVencimiento.fecha_fin = f ? String(f).slice(0, 10) : '' })
const formActivo = useForm({})
const formTienda = useForm({})
const formDominio = useForm({})

// adicional "Dominio propio": al quitarlo, el dominio deja de atender y la tienda vuelve a su dirección gratuita
async function alternarDominio() {
    if (props.empresa.dominio.habilitado && props.empresa.dominio.dominio) {
        const ok = await confirmar({
            titulo: 'Quitar el dominio propio',
            mensaje: `${props.empresa.dominio.dominio} dejará de atender la tienda de ${props.empresa.razon_social}. Su configuración se conserva por si lo reactivas.`,
            textoConfirmar: 'Quitar',
            peligro: true,
        })
        if (!ok) return
    }
    formDominio.post(`/admin/empresas/${props.empresa.id}/dominio`, { preserveScroll: true })
}

// firma de comprobantes: certificado propio (por defecto) o PSE. Registrar y pasar a producción hablan con el proveedor
const firmaEnCurso = ref(null)
const firma = computed(() => props.empresa.firma)
const entornoPseEsperado = computed(() => (props.empresa.entorno_sunat === 'produccion' ? 'produccion' : 'demo'))
const pseListo = computed(() => firma.value.registrada && firma.value.pse_entorno === entornoPseEsperado.value)
function accionFirma(ruta, datos = {}) {
    firmaEnCurso.value = ruta
    router.post(`/admin/empresas/${props.empresa.id}/${ruta}`, datos, { preserveScroll: true, onFinish: () => (firmaEnCurso.value = null) })
}
async function pasarPseAProduccion() {
    const ok = await confirmar({
        titulo: `Pasar a producción en ${firma.value.proveedor}`,
        mensaje: `No tiene vuelta atrás: ${props.empresa.razon_social} dejará el entorno de pruebas del PSE y cada firma consumirá una del paquete. Hazlo cuando SUNAT ya aceptó el alta de ${firma.value.alta.razon_social} como su PSE.`,
        textoConfirmar: 'Pasar a producción',
        peligro: true,
    })
    if (ok) accionFirma('pse/produccion')
}
async function cambiarModoFirma(modo) {
    const ok = await confirmar({
        titulo: modo === 'pse' ? `Firmar con ${firma.value.proveedor}` : 'Volver al certificado propio',
        mensaje: modo === 'pse'
            ? `Desde ahora los comprobantes de ${props.empresa.razon_social} los firma el PSE y ya no se usa su certificado. El envío a SUNAT sigue igual.`
            : `${props.empresa.razon_social} volverá a firmar con su propio certificado digital.`,
        textoConfirmar: modo === 'pse' ? 'Firmar con PSE' : 'Usar certificado propio',
    })
    if (ok) accionFirma('firma', { modo })
}

// adicional "Tienda en línea": al quitarlo, la tienda publicada deja de verse
async function alternarTienda() {
    const quitar = props.empresa.tienda.habilitada
    if (quitar && props.empresa.tienda.publicada) {
        const ok = await confirmar({
            titulo: 'Quitar la tienda en línea',
            mensaje: `La tienda de ${props.empresa.razon_social} dejará de mostrarse a sus clientes. Su configuración se conserva por si la reactivas.`,
            textoConfirmar: 'Quitar',
            peligro: true,
        })
        if (!ok) return
    }
    formTienda.post(`/admin/empresas/${props.empresa.id}/tienda`, { preserveScroll: true })
}

const planElegido = computed(() => props.planes.find((p) => p.codigo === formPlan.plan) ?? null)
const totalPlan = computed(() => Number(planElegido.value?.precio_mensual ?? 0) * Number(formPlan.meses || 0))
// el monto cobrado se propone con el precio del plan × meses; si se escribe otro (descuento), se respeta
const montoEditado = ref(false)
watch(totalPlan, (t) => { if (!montoEditado.value) formPlan.monto = t }, { immediate: true })
function editarMonto(v) {
    montoEditado.value = true
    formPlan.monto = v === '' ? null : Number(v)
}

function activarPlan() {
    formPlan
        .transform((d) => ({ ...d, nota: d.nota?.trim() || null, medio: d.medio?.trim() || null }))
        .post(`/admin/empresas/${props.empresa.id}/plan`, {
            preserveScroll: true,
            onSuccess: () => {
                formPlan.reset('nota', 'medio')
                formPlan.fecha_pago = hoyIso()
                montoEditado.value = false
                formPlan.monto = totalPlan.value
            },
        })
}

function cambiarVencimiento() {
    formVencimiento.post(`/admin/empresas/${props.empresa.id}/vencimiento`, { preserveScroll: true })
}

// ---- pagos ----
const pagoEditar = ref(null)
const formPago = useForm({ monto: 0, fecha_pago: '', medio: '', nota: '' })
function abrirPago(p) {
    pagoEditar.value = p
    formPago.clearErrors()
    formPago.monto = p.monto
    formPago.fecha_pago = p.fecha_pago
    formPago.medio = p.medio ?? ''
    formPago.nota = p.nota ?? ''
}
function guardarPago() {
    formPago
        .transform((d) => ({ ...d, medio: d.medio?.trim() || null, nota: d.nota?.trim() || null }))
        .put(`/admin/empresas/${props.empresa.id}/pagos/${pagoEditar.value.id}`, {
            preserveScroll: true,
            onSuccess: () => (pagoEditar.value = null),
        })
}
const reciboUrl = (p) => `/admin/empresas/${props.empresa.id}/pagos/${p.id}/recibo`

function extender() {
    formExtender.post(`/admin/empresas/${props.empresa.id}/extender`, { preserveScroll: true })
}

async function alternarActivo() {
    const desactivar = props.empresa.activo
    const ok = await confirmar({
        titulo: desactivar ? 'Desactivar empresa' : 'Reactivar empresa',
        mensaje: desactivar
            ? `${props.empresa.razon_social} y sus usuarios no podrán ingresar al sistema hasta que la reactives.`
            : `${props.empresa.razon_social} volverá a tener acceso al sistema.`,
        textoConfirmar: desactivar ? 'Desactivar' : 'Reactivar',
        peligro: desactivar,
    })
    if (!ok) return
    formActivo.post(`/admin/empresas/${props.empresa.id}/activo`, { preserveScroll: true })
}

// ---- uso ----
const tarjetasUso = computed(() => [
    { label: 'Usuarios', valor: numero(props.empresa.usuarios), icon: Users },
    { label: 'Sucursales', valor: numero(props.empresa.sucursales), icon: Store },
    { label: 'Productos', valor: numero(props.empresa.productos), icon: Package },
    { label: 'Clientes', valor: numero(props.empresa.clientes), icon: UserRound },
    {
        label: 'Comprobantes',
        valor: numero(props.empresa.comprobantes_mes),
        extra: `este mes · ${numero(props.empresa.comprobantes_total)} en total`,
        icon: Receipt,
    },
    {
        label: 'Última venta',
        valor: props.empresa.ultima_venta ? fechaCorta(props.empresa.ultima_venta) : 'Sin ventas',
        icon: ShoppingCart,
    },
])

const claseInput =
    'h-10 w-full rounded-xl border border-stone-300 bg-white px-3 text-sm placeholder-neutral-400 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/30 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:placeholder-neutral-500'
const claseLabel = 'mb-1 block text-sm font-medium'
const claseError = 'mt-1 text-xs text-red-600 dark:text-red-400'
const claseTarjeta = 'rounded-2xl border border-stone-200 bg-white p-5 dark:border-neutral-800 dark:bg-neutral-900'
const claseBoton =
    'inline-flex h-10 items-center justify-center gap-2 rounded-xl bg-emerald-600 px-5 text-sm font-semibold text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60'
</script>

<template>
    <AppLayout :titulo="empresa.razon_social">
        <div class="space-y-6">
            <!-- Cabecera -->
            <div>
                <Link
                    href="/admin/empresas"
                    class="mb-3 inline-flex items-center gap-1.5 text-sm font-medium text-neutral-500 hover:text-neutral-900 dark:text-neutral-400 dark:hover:text-neutral-100"
                >
                    <ArrowLeft class="size-4" />
                    Empresas
                </Link>
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                        <h2 class="text-2xl font-semibold tracking-tight">{{ empresa.razon_social }}</h2>
                        <p class="text-sm text-neutral-500 dark:text-neutral-400">
                            <span class="tabular-nums">RUC {{ empresa.ruc }}</span>
                            <template v-if="empresa.nombre_comercial"> · {{ empresa.nombre_comercial }}</template>
                            <template v-if="empresa.rubro"> · {{ empresa.rubro }}</template>
                            <template v-if="empresa.regimen_tributario"> · {{ empresa.regimen_tributario }}</template>
                        </p>
                        <p class="mt-0.5 text-xs text-neutral-400 dark:text-neutral-500">Alta: {{ fechaLarga(empresa.creado_en) }}</p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <Link
                            :href="`/admin/empresas/${empresa.id}/auditoria`"
                            class="inline-flex h-8 items-center gap-1.5 rounded-lg border border-stone-300 px-3 text-xs font-semibold hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800"
                        >
                            <ScrollText class="size-3.5" />
                            Ver auditoría
                        </Link>
                        <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold" :class="empresa.activo ? VERDE : GRIS">
                            {{ empresa.activo ? 'Activa' : 'Desactivada' }}
                        </span>
                        <span v-if="badgePlan" class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold" :class="badgePlan.clase">
                            {{ badgePlan.texto }}
                        </span>
                        <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold" :class="estadoSus.clase">
                            {{ estadoSus.texto }}
                        </span>
                        <span
                            v-if="empresa.facturacion_electronica"
                            class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold"
                            :class="empresa.entorno_sunat === 'produccion' ? VERDE : AMBAR"
                        >
                            SUNAT {{ empresa.entorno_sunat === 'produccion' ? 'producción' : 'beta' }}
                        </span>
                    </div>
                </div>
            </div>

            <!-- tres columnas que crecen por separado: la larga (agentes de IA) ya no estira a las otras -->
            <div class="grid grid-cols-1 gap-6 lg:grid-cols-3 lg:items-start">
                <!-- Plan y acceso -->
                <div class="space-y-6">
                    <!-- Suscripción -->
                    <section :class="claseTarjeta">
                        <div class="flex items-start gap-3">
                            <div class="grid size-11 shrink-0 place-items-center rounded-xl bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-400">
                                <CreditCard class="size-5" />
                            </div>
                            <div class="min-w-0 flex-1">
                                <p class="text-xs font-semibold tracking-wider text-neutral-400 uppercase dark:text-neutral-500">Suscripción</p>
                                <p class="truncate text-xl font-semibold tracking-tight">{{ nombrePlan }}</p>
                            </div>
                        </div>
                        <dl class="mt-5 space-y-2.5 text-sm">
                            <div class="flex justify-between gap-3">
                                <dt class="text-neutral-500 dark:text-neutral-400">Estado</dt>
                                <dd>
                                    <span class="rounded-lg px-2 py-0.5 text-xs font-semibold" :class="estadoSus.clase">{{ estadoSus.texto }}</span>
                                </dd>
                            </div>
                            <div class="flex justify-between gap-3">
                                <dt class="text-neutral-500 dark:text-neutral-400">
                                    {{ (suscripcion?.dias_restantes ?? 0) < 0 ? 'Venció el' : 'Vence el' }}
                                </dt>
                                <dd class="font-medium">{{ fechaLarga(suscripcion?.fecha_fin) }}</dd>
                            </div>
                            <div v-if="textoDias" class="flex justify-between gap-3">
                                <dt class="text-neutral-500 dark:text-neutral-400">Tiempo</dt>
                                <dd
                                    class="font-medium"
                                    :class="(suscripcion?.dias_restantes ?? 0) <= 3 ? 'text-amber-600 dark:text-amber-400' : ''"
                                >
                                    {{ textoDias }}
                                </dd>
                            </div>
                            <div v-if="empresa.certificado_vence_en" class="flex justify-between gap-3">
                                <dt class="text-neutral-500 dark:text-neutral-400">Certificado vence</dt>
                                <dd class="font-medium">{{ fechaLarga(empresa.certificado_vence_en) }}</dd>
                            </div>
                        </dl>
                    </section>

                    <!-- Extender -->
                    <form :class="claseTarjeta" @submit.prevent="extender">
                        <h3 class="flex items-center gap-2 font-semibold tracking-tight">
                            <CalendarPlus class="size-4 text-emerald-600 dark:text-emerald-400" />
                            Extender vigencia
                        </h3>
                        <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">Suma días a la suscripción actual.</p>
                        <div class="mt-3 flex items-start gap-2">
                            <div class="flex-1">
                                <label class="sr-only" for="a_dias">Días</label>
                                <input id="a_dias" v-model.number="formExtender.dias" type="number" min="1" max="90" :class="claseInput" />
                                <p v-if="formExtender.errors.dias" :class="claseError">{{ formExtender.errors.dias }}</p>
                            </div>
                            <button type="submit" :disabled="formExtender.processing" :class="claseBoton">
                                {{ formExtender.processing ? 'Extendiendo...' : 'Extender' }}
                            </button>
                        </div>
                    </form>

                    <!-- Cambiar vencimiento -->
                    <form :class="claseTarjeta" data-cambiar-vencimiento @submit.prevent="cambiarVencimiento">
                        <h3 class="flex items-center gap-2 font-semibold tracking-tight">
                            <CalendarClock class="size-4 text-emerald-600 dark:text-emerald-400" />
                            Cambiar vencimiento
                        </h3>
                        <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">Pon el día exacto en que vence, p. ej. para que pague siempre el mismo día del mes.</p>
                        <div class="mt-3 flex items-start gap-2">
                            <div class="flex-1">
                                <label class="sr-only" for="a_vence">Nueva fecha de vencimiento</label>
                                <input id="a_vence" v-model="formVencimiento.fecha_fin" type="date" :class="claseInput" />
                                <p v-if="formVencimiento.errors.fecha_fin" :class="claseError">{{ formVencimiento.errors.fecha_fin }}</p>
                            </div>
                            <button
                                type="submit"
                                :disabled="formVencimiento.processing || !formVencimiento.fecha_fin || formVencimiento.fecha_fin === String(suscripcion?.fecha_fin ?? '').slice(0, 10)"
                                :class="claseBoton"
                            >
                                {{ formVencimiento.processing ? 'Guardando...' : 'Guardar' }}
                            </button>
                        </div>
                    </form>

                    <!-- Activar / desactivar -->
                    <section :class="claseTarjeta">
                        <h3 class="flex items-center gap-2 font-semibold tracking-tight">
                            <Power class="size-4" :class="empresa.activo ? 'text-red-600 dark:text-red-400' : 'text-emerald-600 dark:text-emerald-400'" />
                            Acceso de la empresa
                        </h3>
                        <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
                            {{ empresa.activo ? 'Desactivarla bloquea el ingreso de todos sus usuarios.' : 'La empresa está desactivada; sus usuarios no pueden ingresar.' }}
                        </p>
                        <button
                            type="button"
                            :disabled="formActivo.processing"
                            class="mt-3 inline-flex h-10 w-full items-center justify-center gap-2 rounded-xl px-5 text-sm font-semibold transition-colors disabled:cursor-not-allowed disabled:opacity-60"
                            :class="empresa.activo
                                ? 'border border-red-200 text-red-600 hover:bg-red-50 dark:border-red-500/30 dark:text-red-400 dark:hover:bg-red-950/40'
                                : 'bg-emerald-600 text-white hover:bg-emerald-700'"
                            @click="alternarActivo"
                        >
                            {{ formActivo.processing ? 'Procesando...' : (empresa.activo ? 'Desactivar empresa' : 'Reactivar') }}
                        </button>
                    </section>
                </div>

                <!-- Cobro y adicionales de la tienda -->
                <div class="space-y-6">
                    <!-- Activar / renovar plan -->
                    <form :class="claseTarjeta" @submit.prevent="activarPlan">
                        <h3 class="flex items-center gap-2 font-semibold tracking-tight">
                            <CalendarClock class="size-4 text-emerald-600 dark:text-emerald-400" />
                            Activar / renovar plan
                        </h3>
                        <div class="mt-4 space-y-3">
                            <div>
                                <label :class="claseLabel" for="a_plan">Plan</label>
                                <select id="a_plan" v-model="formPlan.plan" :class="claseInput">
                                    <option v-for="p in planes" :key="p.codigo" :value="p.codigo">
                                        {{ p.nombre }} — {{ soles(p.precio_mensual) }}/mes
                                    </option>
                                </select>
                                <p v-if="formPlan.errors.plan" :class="claseError">{{ formPlan.errors.plan }}</p>
                            </div>
                            <div>
                                <label :class="claseLabel" for="a_meses">Meses</label>
                                <input id="a_meses" v-model.number="formPlan.meses" type="number" min="1" max="36" :class="claseInput" />
                                <p v-if="formPlan.errors.meses" :class="claseError">{{ formPlan.errors.meses }}</p>
                            </div>
                            <div class="grid grid-cols-2 gap-3">
                                <div>
                                    <label :class="claseLabel" for="a_monto">Monto cobrado</label>
                                    <div class="relative">
                                        <span class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-sm text-neutral-400">S/</span>
                                        <input
                                            id="a_monto"
                                            :value="formPlan.monto"
                                            type="number"
                                            min="0"
                                            step="0.01"
                                            inputmode="decimal"
                                            :class="[claseInput, 'pl-9 tabular-nums']"
                                            @input="editarMonto($event.target.value)"
                                        />
                                    </div>
                                    <p v-if="formPlan.errors.monto" :class="claseError">{{ formPlan.errors.monto }}</p>
                                </div>
                                <div>
                                    <label :class="claseLabel" for="a_fecha_pago">Fecha de pago</label>
                                    <input id="a_fecha_pago" v-model="formPlan.fecha_pago" type="date" :max="hoyIso()" :class="claseInput" />
                                    <p v-if="formPlan.errors.fecha_pago" :class="claseError">{{ formPlan.errors.fecha_pago }}</p>
                                </div>
                            </div>
                            <div>
                                <label :class="claseLabel" for="a_medio">Medio de pago <span class="font-normal text-neutral-400">(opcional)</span></label>
                                <input id="a_medio" v-model="formPlan.medio" type="text" maxlength="40" list="medios-pago" placeholder="Yape, transferencia..." :class="claseInput" />
                                <datalist id="medios-pago"><option v-for="m in MEDIOS" :key="m" :value="m" /></datalist>
                                <p v-if="formPlan.errors.medio" :class="claseError">{{ formPlan.errors.medio }}</p>
                            </div>
                            <div>
                                <label :class="claseLabel" for="a_nota">Nota <span class="font-normal text-neutral-400">(opcional)</span></label>
                                <input id="a_nota" v-model="formPlan.nota" type="text" maxlength="255" placeholder="Ej. Yape 24/09, op. 123456" :class="claseInput" />
                                <p v-if="formPlan.errors.nota" :class="claseError">{{ formPlan.errors.nota }}</p>
                            </div>
                        </div>
                        <div class="mt-4 flex items-center justify-between gap-3">
                            <p v-if="planElegido" class="text-sm text-neutral-500 dark:text-neutral-400">
                                Precio: <span class="font-semibold text-neutral-900 tabular-nums dark:text-neutral-100">{{ soles(totalPlan) }}</span>
                            </p>
                            <button type="submit" :disabled="formPlan.processing || !formPlan.plan" :class="[claseBoton, 'ml-auto']">
                                {{ formPlan.processing ? 'Guardando...' : 'Activar plan' }}
                            </button>
                        </div>
                    </form>

                    <!-- Adicional: tienda en línea -->
                    <section :class="claseTarjeta" data-adicional-tienda>
                        <h3 class="flex items-center gap-2 font-semibold tracking-tight">
                            <Globe class="size-4" :class="empresa.tienda.habilitada ? 'text-emerald-600 dark:text-emerald-400' : 'text-neutral-400'" />
                            Tienda en línea
                            <span class="ml-auto inline-flex rounded-full px-2.5 py-1 text-xs font-semibold" :class="empresa.tienda.habilitada ? VERDE : GRIS">
                                {{ empresa.tienda.habilitada ? 'Activa' : 'No contratada' }}
                            </span>
                        </h3>
                        <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
                            <template v-if="!empresa.tienda.habilitada">Adicional de pago. Al activarlo, el dueño ve "Tienda en línea" en su menú y puede publicar su catálogo.</template>
                            <template v-else-if="empresa.tienda.publicada">
                                Publicada en
                                <a :href="empresa.tienda.url" target="_blank" rel="noopener" class="font-medium text-emerald-700 underline underline-offset-2 dark:text-emerald-400">{{ empresa.tienda.url }}</a>
                            </template>
                            <template v-else>El dueño ya la ve en su menú, pero aún no la publica.</template>
                        </p>
                        <button
                            type="button"
                            :disabled="formTienda.processing"
                            class="mt-3 inline-flex h-10 w-full items-center justify-center gap-2 rounded-xl px-5 text-sm font-semibold transition-colors disabled:cursor-not-allowed disabled:opacity-60"
                            :class="empresa.tienda.habilitada
                                ? 'border border-stone-300 hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800'
                                : 'bg-emerald-600 text-white hover:bg-emerald-700'"
                            @click="alternarTienda"
                        >
                            {{ formTienda.processing ? 'Procesando...' : (empresa.tienda.habilitada ? 'Quitar el adicional' : 'Activar tienda en línea') }}
                        </button>
                    </section>

                    <!-- Adicional: dominio propio -->
                    <section :class="claseTarjeta" data-adicional-dominio>
                        <h3 class="flex items-center gap-2 font-semibold tracking-tight">
                            <Globe class="size-4" :class="empresa.dominio.habilitado ? 'text-emerald-600 dark:text-emerald-400' : 'text-neutral-400'" />
                            Dominio propio
                            <span class="ml-auto inline-flex rounded-full px-2.5 py-1 text-xs font-semibold" :class="empresa.dominio.habilitado ? VERDE : GRIS">
                                {{ empresa.dominio.habilitado ? 'Activo' : 'No contratado' }}
                            </span>
                        </h3>
                        <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
                            <template v-if="!empresa.dominio.disponible">El servicio de dominios propios no está configurado en este entorno.</template>
                            <template v-else-if="!empresa.dominio.habilitado">Adicional de pago. Al activarlo, el dueño puede registrar su dominio (www.sunegocio.com) en "Tienda en línea".</template>
                            <template v-else-if="empresa.dominio.dominio">
                                {{ empresa.dominio.dominio }} ·
                                <span :class="empresa.dominio.estado === 'activo' ? 'font-medium text-emerald-700 dark:text-emerald-400' : 'text-amber-700 dark:text-amber-400'">
                                    {{ { pendiente: 'falta el CNAME', verificando: 'emitiendo certificado', activo: 'activo', error: 'con error' }[empresa.dominio.estado] ?? empresa.dominio.estado }}
                                </span>
                            </template>
                            <template v-else>El dueño ya puede registrar su dominio, pero aún no lo hace.</template>
                        </p>
                        <button
                            v-if="empresa.dominio.disponible"
                            type="button"
                            :disabled="formDominio.processing || !empresa.tienda.habilitada"
                            class="mt-3 inline-flex h-10 w-full items-center justify-center gap-2 rounded-xl px-5 text-sm font-semibold transition-colors disabled:cursor-not-allowed disabled:opacity-60"
                            :class="empresa.dominio.habilitado
                                ? 'border border-stone-300 hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800'
                                : 'bg-emerald-600 text-white hover:bg-emerald-700'"
                            :title="empresa.tienda.habilitada ? '' : 'Primero activa la tienda en línea'"
                            @click="alternarDominio"
                        >
                            {{ formDominio.processing ? 'Procesando...' : (empresa.dominio.habilitado ? 'Quitar el adicional' : 'Activar dominio propio') }}
                        </button>
                    </section>

                    <!-- Firma de comprobantes: certificado propio o PSE -->
                    <section :class="claseTarjeta" data-firma>
                        <h3 class="flex items-center gap-2 font-semibold tracking-tight">
                            <FileSignature class="size-4" :class="firma.modo === 'pse' ? 'text-emerald-600 dark:text-emerald-400' : 'text-neutral-400'" />
                            Firma de comprobantes
                            <span class="ml-auto inline-flex rounded-full px-2.5 py-1 text-xs font-semibold" :class="firma.modo === 'pse' ? VERDE : GRIS" data-firma-modo>
                                {{ firma.modo === 'pse' ? `PSE · ${firma.proveedor}` : 'Certificado propio' }}
                            </span>
                        </h3>
                        <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
                            <template v-if="firma.modo === 'pse'">Sus XML los firma {{ firma.proveedor }} con el certificado del PSE; inkaPos los envía a SUNAT como siempre. {{ firma.firmas_mes }} firma(s) este mes.</template>
                            <template v-else-if="empresa.tiene_certificado">Firma con su propio certificado digital. El PSE es para empresas que no pueden tener uno (Nuevo RUS o sin certificado gratuito).</template>
                            <template v-else>No tiene certificado propio cargado. Si no puede conseguir uno, puede firmar con el PSE.</template>
                        </p>

                        <p v-if="!firma.configurado" class="mt-3 rounded-xl bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:bg-amber-500/10 dark:text-amber-300">
                            Falta el token de la cuenta en <Link href="/admin/firma-pse" class="font-semibold underline underline-offset-2">Firma PSE</Link>.
                        </p>

                        <ol v-else class="mt-3 space-y-2 text-sm">
                            <li class="flex items-center gap-3 rounded-xl bg-stone-50 px-3 py-2.5 dark:bg-neutral-950">
                                <span class="grid size-6 shrink-0 place-items-center rounded-full text-xs font-bold" :class="firma.registrada ? VERDE : GRIS">1</span>
                                <span class="min-w-0 flex-1">
                                    <span class="font-medium">Registrar en {{ firma.proveedor }}</span>
                                    <span class="block text-xs text-neutral-500 dark:text-neutral-400">{{ firma.registrada ? `Registrada · en ${firma.pse_entorno === 'produccion' ? 'producción' : 'pruebas'}` : 'Da de alta el RUC en la cuenta del proveedor.' }}</span>
                                </span>
                                <button v-if="!firma.registrada" type="button" class="inline-flex h-9 shrink-0 items-center rounded-xl bg-emerald-600 px-3 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-60" :disabled="!!firmaEnCurso" data-pse-registrar @click="accionFirma('pse/registrar')">
                                    {{ firmaEnCurso === 'pse/registrar' ? 'Registrando...' : 'Registrar' }}
                                </button>
                            </li>
                            <li class="flex items-start gap-3 rounded-xl bg-stone-50 px-3 py-2.5 dark:bg-neutral-950">
                                <span class="grid size-6 shrink-0 place-items-center rounded-full text-xs font-bold" :class="GRIS">2</span>
                                <span class="min-w-0 flex-1">
                                    <span class="font-medium">Alta del PSE en SUNAT SOL</span>
                                    <span class="block text-xs text-neutral-500 dark:text-neutral-400">Con la clave SOL del cliente: Altas/Bajas de PSE → autorizar a {{ firma.alta.razon_social }}, RUC <b class="tabular-nums">{{ firma.alta.ruc }}</b>. Hasta 72 h. Solo hace falta para producción.</span>
                                </span>
                            </li>
                            <li class="flex items-center gap-3 rounded-xl bg-stone-50 px-3 py-2.5 dark:bg-neutral-950">
                                <span class="grid size-6 shrink-0 place-items-center rounded-full text-xs font-bold" :class="firma.pse_entorno === 'produccion' ? VERDE : GRIS">3</span>
                                <span class="min-w-0 flex-1">
                                    <span class="font-medium">Pasar a producción en el PSE</span>
                                    <span class="block text-xs text-neutral-500 dark:text-neutral-400">{{ firma.pse_entorno === 'produccion' ? 'Ya está en producción.' : 'Cuando SUNAT aceptó el alta. No tiene vuelta atrás.' }}</span>
                                </span>
                                <button v-if="firma.registrada && firma.pse_entorno !== 'produccion'" type="button" class="inline-flex h-9 shrink-0 items-center rounded-xl border border-stone-300 px-3 text-sm font-medium hover:bg-stone-100 disabled:opacity-60 dark:border-neutral-700 dark:hover:bg-neutral-800" :disabled="!!firmaEnCurso" data-pse-produccion @click="pasarPseAProduccion">
                                    {{ firmaEnCurso === 'pse/produccion' ? 'Pasando...' : 'Pasar' }}
                                </button>
                            </li>
                        </ol>

                        <p v-if="firma.configurado && firma.registrada && !pseListo && firma.modo !== 'pse'" class="mt-3 text-xs text-amber-700 dark:text-amber-400" data-firma-aviso-entorno>
                            {{ entornoPseEsperado === 'produccion'
                                ? 'La empresa está en SUNAT producción: para firmar con el PSE falta el paso 3.'
                                : 'La empresa está en SUNAT Beta y en el PSE ya está en producción: cambia su entorno SUNAT a producción para firmar con el PSE.' }}
                        </p>

                        <button
                            v-if="firma.modo === 'pse'"
                            type="button"
                            class="mt-3 inline-flex h-10 w-full items-center justify-center rounded-xl border border-stone-300 px-5 text-sm font-semibold hover:bg-stone-50 disabled:opacity-60 dark:border-neutral-700 dark:hover:bg-neutral-800"
                            :disabled="!!firmaEnCurso"
                            data-firma-propio
                            @click="cambiarModoFirma('propio')"
                        >
                            Volver al certificado propio
                        </button>
                        <button
                            v-else-if="firma.configurado"
                            type="button"
                            class="mt-3 inline-flex h-10 w-full items-center justify-center rounded-xl bg-emerald-600 px-5 text-sm font-semibold text-white hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-50"
                            :disabled="!!firmaEnCurso || !pseListo"
                            :title="pseListo ? '' : 'Completa los pasos de arriba'"
                            data-firma-pse
                            @click="cambiarModoFirma('pse')"
                        >
                            Firmar con {{ firma.proveedor }}
                        </button>
                    </section>
                </div>

                <!-- Inteligencia artificial -->
                <div class="space-y-6">
                    <!-- Adicional: agentes de IA -->
                    <section :class="claseTarjeta" data-adicional-agentes>
                        <h3 class="flex items-center gap-2 font-semibold tracking-tight">
                            <Bot class="size-4" :class="agentes.some((a) => a.activo) ? 'text-emerald-600 dark:text-emerald-400' : 'text-neutral-400'" />
                            Asistente de IA
                            <span class="ml-auto inline-flex rounded-full px-2.5 py-1 text-xs font-semibold" :class="agentes.some((a) => a.activo) ? VERDE : GRIS">
                                {{ agentes.some((a) => a.activo) ? `${agentes.filter((a) => a.activo).length} activo(s)` : 'No contratado' }}
                            </span>
                        </h3>
                        <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
                            Adicional de pago. Cada agente responde con el catálogo de esta empresa; al activarlo, el dueño ve "Asistente" en su menú. El de tipo <span class="font-medium">Foto</span> no conversa: agrega "Diagnóstico con IA" a su tienda en línea.
                        </p>
                        <p v-if="!agentes.length" class="mt-3 text-sm text-neutral-400 dark:text-neutral-500">
                            Aún no hay agentes creados. Créalos en <Link href="/admin/ia/agentes" class="font-medium text-emerald-700 underline underline-offset-2 dark:text-emerald-400">Agentes de IA</Link>.
                        </p>
                        <ul v-else class="mt-3 divide-y divide-stone-100 dark:divide-neutral-800">
                            <li v-for="a in agentes" :key="a.id" class="flex items-center gap-3 py-2.5" :data-agente="a.id">
                                <div class="min-w-0 flex-1">
                                    <p class="truncate text-sm font-medium">
                                        {{ a.nombre }}
                                        <span v-if="a.tipo === 'diagnostico'" class="ml-1 inline-flex rounded-full bg-sky-100 px-1.5 py-0.5 align-middle text-[10px] font-semibold text-sky-800 dark:bg-sky-500/15 dark:text-sky-300">Foto</span>
                                        <span v-if="a.tipo === 'descripcion'" class="ml-1 inline-flex rounded-full bg-amber-100 px-1.5 py-0.5 align-middle text-[10px] font-semibold text-amber-800 dark:bg-amber-500/15 dark:text-amber-300">Texto</span>
                                        <span v-if="a.rubro" class="ml-1 text-xs font-normal text-neutral-400" :class="a.rubro_codigo && a.rubro_codigo === empresa.rubro_codigo ? 'text-emerald-600 dark:text-emerald-400' : ''">· {{ a.rubro }}</span>
                                    </p>
                                    <p class="truncate text-xs text-neutral-500 dark:text-neutral-400">
                                        <template v-if="a.activo">{{ a.consultas_mes }} de {{ a.limite_mensual }} consultas este mes · desde {{ fechaCorta(a.activado_en) }}</template>
                                        <template v-else>{{ a.descripcion || 'Sin descripción' }}</template>
                                    </p>
                                </div>
                                <button
                                    type="button"
                                    :disabled="formAgente.processing"
                                    class="inline-flex h-9 shrink-0 items-center justify-center rounded-xl px-3 text-xs font-semibold transition-colors disabled:cursor-not-allowed disabled:opacity-60"
                                    :class="a.activo
                                        ? 'border border-stone-300 hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800'
                                        : 'bg-emerald-600 text-white hover:bg-emerald-700'"
                                    @click="alternarAgente(a)"
                                >
                                    {{ agenteEnCurso === a.id ? 'Procesando...' : (a.activo ? 'Quitar' : 'Activar') }}
                                </button>
                            </li>
                        </ul>
                    </section>
                </div>
            </div>

            <!-- Uso -->
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6">
                <div v-for="t in tarjetasUso" :key="t.label" :class="claseTarjeta">
                    <div class="flex items-center gap-2 text-xs font-semibold tracking-wider text-neutral-400 uppercase dark:text-neutral-500">
                        <component :is="t.icon" class="size-4" />
                        {{ t.label }}
                    </div>
                    <p class="mt-2 text-xl font-semibold tracking-tight tabular-nums">{{ t.valor }}</p>
                    <p v-if="t.extra" class="text-xs text-neutral-500 dark:text-neutral-400">{{ t.extra }}</p>
                </div>
            </div>

            <!-- Historial -->
            <section class="overflow-hidden rounded-2xl border border-stone-200 bg-white dark:border-neutral-800 dark:bg-neutral-900">
                <h3 class="border-b border-stone-200 px-5 py-4 font-semibold tracking-tight dark:border-neutral-800">Historial de suscripciones</h3>
                <div class="@container relative overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="border-b border-stone-200 text-xs text-neutral-400 uppercase dark:border-neutral-800 dark:text-neutral-500">
                            <tr>
                                <th class="px-4 py-3.5 font-semibold tracking-wider">Plan</th>
                                <th class="px-4 py-3.5 font-semibold tracking-wider">Desde</th>
                                <th class="px-4 py-3.5 font-semibold tracking-wider">Hasta</th>
                                <th class="px-4 py-3.5 font-semibold tracking-wider">Estado</th>
                                <th class="px-4 py-3.5 font-semibold tracking-wider">Nota</th>
                                <th class="px-4 py-3.5 font-semibold tracking-wider">Registrado</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-stone-100 dark:divide-neutral-800">
                            <tr v-if="!historial.length">
                                <td colspan="6" class="px-4 py-10 text-center text-neutral-500 dark:text-neutral-400">
                                    <div class="sticky left-4 max-w-[calc(100cqw-2rem)]">
                                        <Boxes class="mx-auto mb-2 size-7 text-neutral-300 dark:text-neutral-600" />
                                        Sin suscripciones registradas.
                                    </div>
                                </td>
                            </tr>
                            <tr v-for="h in historial" :key="h.id">
                                <td class="px-4 py-3">
                                    <span class="font-medium">{{ h.plan?.nombre ?? '—' }}</span>
                                    <span v-if="h.es_prueba" class="ml-1.5 rounded-full px-2 py-0.5 text-[11px] font-semibold" :class="AMBAR">Prueba</span>
                                    <p v-else-if="h.plan" class="text-xs text-neutral-500 dark:text-neutral-400">{{ soles(h.plan.precio_mensual) }}/mes</p>
                                </td>
                                <td class="px-4 py-3 whitespace-nowrap">{{ fechaCorta(h.fecha_inicio) }}</td>
                                <td class="px-4 py-3 whitespace-nowrap">{{ fechaCorta(h.fecha_fin) }}</td>
                                <td class="px-4 py-3">
                                    <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold" :class="ESTADOS_HISTORIAL[h.estado] ?? GRIS">
                                        {{ etiquetaEstado(h.estado) }}
                                    </span>
                                </td>
                                <td class="px-4 py-3 text-neutral-600 dark:text-neutral-300">{{ h.nota || '—' }}</td>
                                <td class="px-4 py-3 whitespace-nowrap text-neutral-500 dark:text-neutral-400">{{ fechaHora(h.creado_en) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- Pagos -->
            <section class="overflow-hidden rounded-2xl border border-stone-200 bg-white dark:border-neutral-800 dark:bg-neutral-900" data-pagos>
                <h3 class="flex items-center gap-2 border-b border-stone-200 px-5 py-4 font-semibold tracking-tight dark:border-neutral-800">
                    <Wallet class="size-4 text-emerald-600 dark:text-emerald-400" />
                    Pagos <span class="font-normal text-neutral-400">({{ pagos.length }})</span>
                </h3>
                <div class="@container relative overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="border-b border-stone-200 text-xs text-neutral-400 uppercase dark:border-neutral-800 dark:text-neutral-500">
                            <tr>
                                <th class="px-4 py-3.5 font-semibold tracking-wider">Recibo</th>
                                <th class="px-4 py-3.5 font-semibold tracking-wider">Fecha de pago</th>
                                <th class="px-4 py-3.5 font-semibold tracking-wider">Plan</th>
                                <th class="px-4 py-3.5 font-semibold tracking-wider">Periodo</th>
                                <th class="px-4 py-3.5 font-semibold tracking-wider">Medio</th>
                                <th class="px-4 py-3.5 text-right font-semibold tracking-wider">Monto</th>
                                <th class="px-4 py-3.5"><span class="sr-only">Acciones</span></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-stone-100 dark:divide-neutral-800">
                            <tr v-if="!pagos.length">
                                <td colspan="7" class="px-4 py-10 text-center text-neutral-500 dark:text-neutral-400">
                                    <div class="sticky left-4 max-w-[calc(100cqw-2rem)]">Sin pagos registrados.</div>
                                </td>
                            </tr>
                            <tr v-for="p in pagos" :key="p.id" :data-pago="p.numero">
                                <td class="px-4 py-3 font-mono text-xs font-semibold whitespace-nowrap">N.° {{ p.numero }}</td>
                                <td class="px-4 py-3 whitespace-nowrap">{{ fechaCorta(p.fecha_pago) }}</td>
                                <td class="px-4 py-3">
                                    <span class="font-medium">{{ p.plan ?? '—' }}</span>
                                    <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ p.meses === 1 ? '1 mes' : `${p.meses} meses` }}</p>
                                </td>
                                <td class="px-4 py-3 whitespace-nowrap text-neutral-600 dark:text-neutral-300">{{ fechaCorta(p.periodo_desde) }} – {{ fechaCorta(p.periodo_hasta) }}</td>
                                <td class="px-4 py-3 text-neutral-600 dark:text-neutral-300">
                                    {{ p.medio || '—' }}
                                    <p v-if="p.historial" class="text-xs text-amber-600 dark:text-amber-400" title="Copiado del historial con el precio actual del plan: revisa el monto">Del historial</p>
                                </td>
                                <td class="px-4 py-3 text-right font-semibold whitespace-nowrap tabular-nums">S/ {{ Number(p.monto).toFixed(2) }}</td>
                                <td class="px-4 py-3">
                                    <div class="flex justify-end gap-1.5">
                                        <a
                                            :href="reciboUrl(p)"
                                            target="_blank"
                                            rel="noopener"
                                            class="inline-flex h-8 items-center gap-1.5 rounded-lg border border-stone-200 px-2.5 text-xs font-semibold whitespace-nowrap text-neutral-700 hover:bg-stone-50 dark:border-neutral-700 dark:text-neutral-200 dark:hover:bg-neutral-800"
                                            title="Recibo en PDF"
                                            data-recibo-pdf
                                        >
                                            <FileText class="size-3.5" />
                                            PDF
                                        </a>
                                        <button
                                            type="button"
                                            class="inline-flex size-8 items-center justify-center rounded-lg border border-stone-200 text-neutral-600 hover:bg-stone-50 dark:border-neutral-700 dark:text-neutral-300 dark:hover:bg-neutral-800"
                                            title="Corregir el pago"
                                            data-editar-pago
                                            @click="abrirPago(p)"
                                        >
                                            <Pencil class="size-3.5" />
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- Usuarios -->
            <section class="overflow-hidden rounded-2xl border border-stone-200 bg-white dark:border-neutral-800 dark:bg-neutral-900">
                <h3 class="border-b border-stone-200 px-5 py-4 font-semibold tracking-tight dark:border-neutral-800">
                    Usuarios <span class="font-normal text-neutral-400">({{ usuarios.length }})</span>
                </h3>
                <div class="@container relative overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="border-b border-stone-200 text-xs text-neutral-400 uppercase dark:border-neutral-800 dark:text-neutral-500">
                            <tr>
                                <th class="px-4 py-3.5 font-semibold tracking-wider">Nombre</th>
                                <th class="px-4 py-3.5 font-semibold tracking-wider">Correo</th>
                                <th class="px-4 py-3.5 font-semibold tracking-wider">Rol</th>
                                <th class="px-4 py-3.5 text-center font-semibold tracking-wider">Estado</th>
                                <th class="px-4 py-3.5 text-center font-semibold tracking-wider">Correo confirmado</th>
                                <th class="px-4 py-3.5 font-semibold tracking-wider">Alta</th>
                                <th class="px-4 py-3.5"><span class="sr-only">Acciones</span></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-stone-100 dark:divide-neutral-800">
                            <tr v-if="!usuarios.length">
                                <td colspan="7" class="px-4 py-10 text-center text-neutral-500 dark:text-neutral-400"><div class="sticky left-4 max-w-[calc(100cqw-2rem)]">Sin usuarios.</div></td>
                            </tr>
                            <tr v-for="u in usuarios" :key="u.id">
                                <td class="px-4 py-3 font-medium">{{ u.nombre_completo }}</td>
                                <td class="px-4 py-3 text-neutral-600 dark:text-neutral-300">{{ u.email }}</td>
                                <td class="px-4 py-3">{{ u.rol?.nombre ?? '—' }}</td>
                                <td class="px-4 py-3 text-center">
                                    <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold" :class="u.activo ? VERDE : ROJO">
                                        {{ u.activo ? 'Activo' : 'Desactivado' }}
                                    </span>
                                </td>
                                <td class="px-4 py-3 text-center">
                                    <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold" :class="u.email_verificado_en ? VERDE : AMBAR">
                                        {{ u.email_verificado_en ? 'Sí' : 'No' }}
                                    </span>
                                </td>
                                <td class="px-4 py-3 whitespace-nowrap text-neutral-500 dark:text-neutral-400">{{ fechaCorta(u.creado_en) }}</td>
                                <td class="px-4 py-3 text-right">
                                    <button
                                        v-if="u.activo"
                                        type="button"
                                        class="inline-flex h-8 items-center gap-1.5 rounded-lg border border-indigo-200 px-2.5 text-xs font-semibold whitespace-nowrap text-indigo-700 hover:bg-indigo-50 dark:border-indigo-500/40 dark:text-indigo-300 dark:hover:bg-indigo-500/10"
                                        :title="`Abrir sesión como ${u.nombre_completo}`"
                                        @click="entrarComo(u)"
                                    >
                                        <LogIn class="size-3.5" />
                                        Entrar como
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>

        <!-- Corregir un pago -->
        <Teleport to="body">
            <div v-if="pagoEditar" class="fixed inset-0 z-50 grid place-items-center overflow-y-auto p-4">
                <div class="fixed inset-0 bg-neutral-950/60" @click="pagoEditar = null" />
                <form
                    class="relative w-full max-w-sm rounded-2xl border border-stone-200 bg-white p-6 text-neutral-900 shadow-xl dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-100"
                    data-modal-pago
                    @submit.prevent="guardarPago"
                >
                    <div class="mb-4 flex items-center justify-between">
                        <h3 class="font-semibold tracking-tight">Pago N.° {{ pagoEditar.numero }}</h3>
                        <button
                            type="button"
                            class="rounded-lg p-1.5 text-neutral-400 hover:bg-stone-100 hover:text-neutral-700 dark:hover:bg-neutral-800 dark:hover:text-neutral-200"
                            @click="pagoEditar = null"
                        >
                            <X class="size-5" />
                        </button>
                    </div>
                    <p class="mb-4 text-sm text-neutral-500 dark:text-neutral-400">
                        {{ pagoEditar.plan }} · {{ fechaCorta(pagoEditar.periodo_desde) }} – {{ fechaCorta(pagoEditar.periodo_hasta) }}
                    </p>
                    <div class="space-y-3">
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label :class="claseLabel" for="p_monto">Monto</label>
                                <div class="relative">
                                    <span class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-sm text-neutral-400">S/</span>
                                    <input id="p_monto" v-model.number="formPago.monto" type="number" min="0" step="0.01" inputmode="decimal" :class="[claseInput, 'pl-9 tabular-nums']" />
                                </div>
                                <p v-if="formPago.errors.monto" :class="claseError">{{ formPago.errors.monto }}</p>
                            </div>
                            <div>
                                <label :class="claseLabel" for="p_fecha">Fecha de pago</label>
                                <input id="p_fecha" v-model="formPago.fecha_pago" type="date" :max="hoyIso()" :class="claseInput" />
                                <p v-if="formPago.errors.fecha_pago" :class="claseError">{{ formPago.errors.fecha_pago }}</p>
                            </div>
                        </div>
                        <div>
                            <label :class="claseLabel" for="p_medio">Medio de pago <span class="font-normal text-neutral-400">(opcional)</span></label>
                            <input id="p_medio" v-model="formPago.medio" type="text" maxlength="40" list="medios-pago" :class="claseInput" />
                            <p v-if="formPago.errors.medio" :class="claseError">{{ formPago.errors.medio }}</p>
                        </div>
                        <div>
                            <label :class="claseLabel" for="p_nota">Nota <span class="font-normal text-neutral-400">(opcional)</span></label>
                            <input id="p_nota" v-model="formPago.nota" type="text" maxlength="250" placeholder="Ej. op. 123456" :class="claseInput" />
                            <p v-if="formPago.errors.nota" :class="claseError">{{ formPago.errors.nota }}</p>
                        </div>
                    </div>
                    <div class="mt-5 flex justify-end gap-2">
                        <button
                            type="button"
                            class="inline-flex h-10 items-center rounded-xl border border-stone-300 px-4 text-sm font-semibold hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800"
                            @click="pagoEditar = null"
                        >
                            Cancelar
                        </button>
                        <button type="submit" :disabled="formPago.processing" :class="claseBoton">
                            {{ formPago.processing ? 'Guardando...' : 'Guardar' }}
                        </button>
                    </div>
                </form>
            </div>
        </Teleport>
    </AppLayout>
</template>
