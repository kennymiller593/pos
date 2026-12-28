<script setup>
import { ref, watch } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import { watchDebounced } from '@vueuse/core'
import { Building2, CalendarDays, CalendarPlus, CheckCircle2, FileText, LogIn, MapPin, Package, Phone, ScrollText, Search, Users } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import { useConfirmar } from '@/composables/confirmar'

const props = defineProps({
    empresas: { type: Object, required: true },
    filtros: { type: Object, default: () => ({}) },
    totales: { type: Object, default: () => ({ empresas: 0, activas: 0, registradas_mes: 0 }) },
})

// documentos emitidos por tipo, en el orden en que se muestran en cada tarjeta
const TIPOS_EMITIDOS = [
    { clave: 'boletas', nombre: 'Boletas', corto: 'Boletas' },
    { clave: 'facturas', nombre: 'Facturas', corto: 'Facturas' },
    { clave: 'notas_venta', nombre: 'Notas de venta', corto: 'N. venta' },
    { clave: 'notas_credito', nombre: 'Notas de crédito', corto: 'N. crédito' },
    { clave: 'guias', nombre: 'Guías de remisión', corto: 'Guías' },
]
const emitidos = (e, clave) => e.emitidos?.[clave] ?? [0, 0]

// ---- filtros ----
const buscar = ref(props.filtros?.buscar ?? '')
const estado = ref(props.filtros?.estado ?? '')

function aplicarFiltros() {
    router.get('/admin/empresas', {
        buscar: buscar.value || undefined,
        estado: estado.value || undefined,
    }, { preserveState: true, preserveScroll: true, replace: true })
}

watchDebounced(buscar, aplicarFiltros, { debounce: 350 })
watch(estado, aplicarFiltros)

// ---- formato ----
// 'YYYY-MM-DD' como fecha local (evita el desfase de un dia por UTC)
function aFecha(iso) {
    if (!iso) return null
    const [a, m, d] = String(iso).slice(0, 10).split('-').map(Number)
    return new Date(a, m - 1, d)
}
function ddmm(iso) {
    const f = aFecha(iso)
    return f ? f.toLocaleDateString('es-PE', { day: '2-digit', month: '2-digit' }) : ''
}
function fechaCorta(iso) {
    const f = aFecha(iso)
    return f ? f.toLocaleDateString('es-PE', { day: '2-digit', month: 'short', year: 'numeric' }) : '—'
}
const numero = (n) => Number(n ?? 0).toLocaleString('es-PE')

const AMBAR = 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300'
const VERDE = 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300'
const ROJO = 'bg-red-100 text-red-700 dark:bg-red-500/15 dark:text-red-400'
const GRIS = 'bg-stone-100 text-neutral-600 dark:bg-neutral-800 dark:text-neutral-300'

function badgePlan(s) {
    if (!s || s.estado === 'sin_plan') return { texto: 'Sin plan', clase: ROJO }
    if (s.estado === 'vencida') return { texto: s.es_prueba ? 'Prueba vencida' : 'Vencida', clase: ROJO }
    if (s.estado === 'en_gracia') return { texto: `${s.plan ?? 'Plan'} · en gracia`, clase: AMBAR }
    if (s.es_prueba) return { texto: 'Prueba', clase: AMBAR }
    return { texto: s.plan ?? 'Plan', clase: VERDE }
}

function detallePlan(s) {
    if (!s?.fecha_fin) return ''
    const d = s.dias_restantes
    if (d !== null && d !== undefined && d < 0) {
        const n = Math.abs(d)
        return `venció hace ${n} día${n === 1 ? '' : 's'}`
    }
    if (s.estado === 'vencida') return `venció ${ddmm(s.fecha_fin)}`
    return `vence ${ddmm(s.fecha_fin)}`
}

function badgeSunat(e) {
    if (!e.facturacion_electronica) return { texto: '—', clase: '' }
    return e.entorno_sunat === 'produccion'
        ? { texto: 'producción', clase: VERDE }
        : { texto: 'beta', clase: AMBAR }
}

// celular para abrir WhatsApp: solo dígitos, con 51 delante si es un celular peruano de 9 dígitos
function enlaceWhatsapp(telefono) {
    const d = String(telefono ?? '').replace(/\D/g, '')
    if (d.length === 9 && d.startsWith('9')) return `https://wa.me/51${d}`
    if (d.length === 11 && d.startsWith('519')) return `https://wa.me/${d}`
    return null
}

const inicial = (e) => String(e.nombre_comercial || e.razon_social || '?').trim().charAt(0).toUpperCase()

function abrir(e) {
    router.visit(`/admin/empresas/${e.id}`)
}

// "entrar como": abre sesión como el dueño de la empresa para dar soporte (queda en auditoría)
const { confirmar } = useConfirmar()
const entrando = ref(null)
async function entrarComoDueno(e) {
    const ok = await confirmar({
        titulo: `Entrar a ${e.razon_social}`,
        mensaje: 'Verás el sistema como su administrador, sin su contraseña. Quedará registrado en la auditoría y podrás volver a la plataforma cuando quieras.',
        textoConfirmar: 'Entrar como dueño',
    })
    if (!ok) return
    entrando.value = e.id
    router.post(`/admin/empresas/${e.id}/entrar`, {}, { onFinish: () => { entrando.value = null } })
}

const tarjetas = [
    { clave: 'empresas', label: 'Empresas registradas', icon: Building2 },
    { clave: 'activas', label: 'Empresas activas', icon: CheckCircle2 },
    { clave: 'registradas_mes', label: 'Registradas este mes', icon: CalendarPlus },
]

const claseInput =
    'h-10 rounded-xl border border-stone-200 bg-white px-3 text-sm placeholder-neutral-400 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/30 focus:outline-none dark:border-neutral-800 dark:bg-neutral-900 dark:placeholder-neutral-500'
</script>

<template>
    <AppLayout titulo="Empresas">
        <!-- Totales -->
        <div class="mb-4 grid grid-cols-1 gap-4 sm:grid-cols-3">
            <div
                v-for="t in tarjetas"
                :key="t.clave"
                class="flex items-center gap-3 rounded-2xl border border-stone-200 bg-white p-5 dark:border-neutral-800 dark:bg-neutral-900"
            >
                <div class="grid size-11 shrink-0 place-items-center rounded-xl bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-400">
                    <component :is="t.icon" class="size-5" />
                </div>
                <div>
                    <p class="text-xs font-semibold tracking-wider text-neutral-400 uppercase dark:text-neutral-500">{{ t.label }}</p>
                    <p class="text-2xl font-semibold tracking-tight tabular-nums">{{ numero(totales?.[t.clave]) }}</p>
                </div>
            </div>
        </div>

        <!-- Documentos emitidos por todas las empresas juntas -->
        <div class="mb-6 rounded-2xl border border-stone-200 bg-white p-4 dark:border-neutral-800 dark:bg-neutral-900" data-emitidos-general>
            <p class="mb-3 text-xs font-semibold tracking-wider text-neutral-400 uppercase dark:text-neutral-500">Emitidos por todas las empresas</p>
            <dl class="grid grid-cols-2 gap-3 sm:grid-cols-5">
                <div
                    v-for="(t, i) in TIPOS_EMITIDOS"
                    :key="t.clave"
                    class="rounded-xl bg-stone-50 px-3 py-2.5 dark:bg-neutral-950"
                    :class="i === TIPOS_EMITIDOS.length - 1 ? 'col-span-2 sm:col-span-1' : ''"
                >
                    <dt class="text-xs text-neutral-500 dark:text-neutral-400">{{ t.nombre }}</dt>
                    <dd class="text-2xl font-semibold tracking-tight tabular-nums">{{ numero(emitidos(totales, t.clave)[0]) }}</dd>
                    <dd class="h-4 text-xs tabular-nums text-emerald-600 dark:text-emerald-400">{{ emitidos(totales, t.clave)[1] ? `+${numero(emitidos(totales, t.clave)[1])} este mes` : '' }}</dd>
                </div>
            </dl>
        </div>

        <!-- Filtros -->
        <div class="mb-4 flex flex-col gap-3 sm:flex-row">
            <div class="relative w-full sm:max-w-xs">
                <Search class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-neutral-400" />
                <input
                    v-model="buscar"
                    type="text"
                    placeholder="Buscar por razón social o RUC..."
                    :class="[claseInput, 'w-full pl-10']"
                />
            </div>
            <select v-model="estado" :class="claseInput">
                <option value="">Todas</option>
                <option value="prueba">En prueba</option>
                <option value="activa">Con plan</option>
                <option value="vencida">Vencidas</option>
                <option value="inactiva">Desactivadas</option>
            </select>
            <p class="text-sm text-neutral-500 sm:ml-auto sm:self-center dark:text-neutral-400">
                {{ numero(empresas.total) }} empresa{{ empresas.total === 1 ? '' : 's' }}
            </p>
        </div>

        <!-- Sin resultados -->
        <div
            v-if="!empresas.data.length"
            class="rounded-2xl border border-stone-200 bg-white px-4 py-12 text-center text-neutral-500 dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-400"
        >
            <Building2 class="mx-auto mb-2 size-8 text-neutral-300 dark:text-neutral-600" />
            No hay empresas que mostrar.
        </div>

        <!-- Empresas -->
        <div v-else class="grid grid-cols-1 gap-4 md:grid-cols-2 2xl:grid-cols-3" data-empresas>
            <article
                v-for="e in empresas.data"
                :key="e.id"
                class="group flex cursor-pointer flex-col rounded-2xl border border-stone-200 bg-white transition-colors hover:border-emerald-400 dark:border-neutral-800 dark:bg-neutral-900 dark:hover:border-emerald-600"
                :class="e.activo ? '' : 'opacity-75'"
                data-empresa
                @click="abrir(e)"
            >
                <!-- Cabecera: logo, nombre y estado -->
                <div class="flex items-start gap-3 p-4 pb-3">
                    <div class="grid size-11 shrink-0 place-items-center overflow-hidden rounded-xl bg-stone-100 text-base font-semibold text-neutral-500 dark:bg-neutral-800 dark:text-neutral-400">
                        <img v-if="e.logo_url" :src="e.logo_url" :alt="e.razon_social" class="size-full object-contain" loading="lazy" />
                        <span v-else>{{ inicial(e) }}</span>
                    </div>
                    <div class="min-w-0 flex-1">
                        <Link :href="`/admin/empresas/${e.id}`" class="block truncate font-semibold tracking-tight hover:underline" :title="e.razon_social" @click.stop>
                            {{ e.razon_social }}
                        </Link>
                        <p class="truncate text-xs text-neutral-500 dark:text-neutral-400">
                            <span class="tabular-nums">RUC {{ e.ruc }}</span>
                            <template v-if="e.nombre_comercial"> · {{ e.nombre_comercial }}</template>
                        </p>
                        <p v-if="e.rubro" class="truncate text-xs text-neutral-400 dark:text-neutral-500">{{ e.rubro }}</p>
                    </div>
                    <span class="inline-flex shrink-0 rounded-lg px-2 py-1 text-xs font-semibold" :class="e.activo ? VERDE : GRIS">
                        {{ e.activo ? 'Activa' : 'Desactivada' }}
                    </span>
                </div>

                <!-- Plan y SUNAT -->
                <div class="flex flex-wrap items-center gap-x-2 gap-y-1.5 px-4">
                    <span class="inline-flex rounded-lg px-2 py-1 text-xs font-semibold whitespace-nowrap" :class="badgePlan(e.suscripcion).clase">
                        {{ badgePlan(e.suscripcion).texto }}
                    </span>
                    <span v-if="detallePlan(e.suscripcion)" class="text-xs text-neutral-500 dark:text-neutral-400">{{ detallePlan(e.suscripcion) }}</span>
                    <span
                        v-if="e.facturacion_electronica"
                        class="ml-auto inline-flex rounded-lg px-2 py-1 text-xs font-semibold whitespace-nowrap"
                        :class="badgeSunat(e).clase"
                    >
                        SUNAT {{ badgeSunat(e).texto }}
                    </span>
                    <span v-else class="ml-auto text-xs text-neutral-400 dark:text-neutral-500">Sin SUNAT</span>
                </div>

                <!-- Uso -->
                <dl class="mx-4 mt-3 grid grid-cols-4 divide-x divide-stone-200 rounded-xl bg-stone-50 py-2.5 text-center dark:divide-neutral-800 dark:bg-neutral-950">
                    <div :title="`${e.usuarios} usuarios`">
                        <dd class="text-sm font-semibold tabular-nums">{{ numero(e.usuarios) }}</dd>
                        <dt class="flex items-center justify-center gap-1 text-[11px] text-neutral-500 dark:text-neutral-400"><Users class="size-3" /> Usuarios</dt>
                    </div>
                    <div :title="`${e.sucursales} sucursales`">
                        <dd class="text-sm font-semibold tabular-nums">{{ numero(e.sucursales) }}</dd>
                        <dt class="flex items-center justify-center gap-1 text-[11px] text-neutral-500 dark:text-neutral-400"><MapPin class="size-3" /> Sucurs.</dt>
                    </div>
                    <div :title="`${e.comprobantes_mes} comprobantes este mes`">
                        <dd class="text-sm font-semibold tabular-nums">{{ numero(e.comprobantes_mes) }}</dd>
                        <dt class="flex items-center justify-center gap-1 text-[11px] text-neutral-500 dark:text-neutral-400"><FileText class="size-3" /> Comp./mes</dt>
                    </div>
                    <div :title="`${e.productos} productos`">
                        <dd class="text-sm font-semibold tabular-nums" :class="e.productos ? '' : 'text-neutral-400'" data-productos-empresa>{{ numero(e.productos) }}</dd>
                        <dt class="flex items-center justify-center gap-1 text-[11px] text-neutral-500 dark:text-neutral-400"><Package class="size-3" /> Productos</dt>
                    </div>
                </dl>

                <!-- Documentos emitidos por tipo: total desde el alta y, debajo, los de este mes -->
                <div class="mx-4 mt-2" data-emitidos-empresa>
                    <p class="mb-1 text-[11px] font-medium uppercase tracking-wide text-neutral-400 dark:text-neutral-500">Emitidos desde el alta</p>
                    <dl class="grid grid-cols-5 divide-x divide-stone-200 rounded-xl bg-stone-50 py-2 text-center dark:divide-neutral-800 dark:bg-neutral-950">
                        <div v-for="t in TIPOS_EMITIDOS" :key="t.clave" :title="`${t.nombre}: ${emitidos(e, t.clave)[0]} en total, ${emitidos(e, t.clave)[1]} este mes`">
                            <dd class="text-sm font-semibold tabular-nums" :class="emitidos(e, t.clave)[0] ? '' : 'text-neutral-400'">{{ numero(emitidos(e, t.clave)[0]) }}</dd>
                            <dd class="h-3.5 text-[10px] leading-[14px] tabular-nums text-emerald-600 dark:text-emerald-400">{{ emitidos(e, t.clave)[1] ? `+${numero(emitidos(e, t.clave)[1])} este mes` : '' }}</dd>
                            <dt class="text-[11px] text-neutral-500 dark:text-neutral-400">{{ t.corto }}</dt>
                        </div>
                    </dl>
                </div>

                <!-- Contacto y alta -->
                <div class="mt-3 flex flex-wrap items-center justify-between gap-x-3 gap-y-1 px-4 text-xs text-neutral-500 dark:text-neutral-400">
                    <a
                        v-if="e.telefono && enlaceWhatsapp(e.telefono)"
                        :href="enlaceWhatsapp(e.telefono)"
                        target="_blank"
                        rel="noopener"
                        class="inline-flex items-center gap-1.5 font-medium text-emerald-700 tabular-nums hover:underline dark:text-emerald-400"
                        title="Escribir por WhatsApp"
                        data-empresa-telefono
                        @click.stop
                    >
                        <Phone class="size-3.5" />
                        {{ e.telefono }}
                    </a>
                    <span v-else-if="e.telefono" class="inline-flex items-center gap-1.5 font-medium text-neutral-700 tabular-nums dark:text-neutral-200" data-empresa-telefono>
                        <Phone class="size-3.5" />
                        {{ e.telefono }}
                    </span>
                    <span v-else class="inline-flex items-center gap-1.5 text-neutral-400 dark:text-neutral-500">
                        <Phone class="size-3.5" />
                        Sin celular
                    </span>
                    <span class="inline-flex items-center gap-1.5" title="Fecha de alta">
                        <CalendarDays class="size-3.5" />
                        Alta {{ fechaCorta(e.creado_en) }}
                    </span>
                </div>

                <!-- Acciones -->
                <div class="mt-3 flex gap-2 border-t border-stone-200 p-3 dark:border-neutral-800">
                    <Link
                        :href="`/admin/auditoria/${e.id}`"
                        class="inline-flex h-9 flex-1 items-center justify-center gap-1.5 rounded-xl border border-stone-300 px-3 text-xs font-semibold text-neutral-700 hover:bg-stone-50 dark:border-neutral-700 dark:text-neutral-200 dark:hover:bg-neutral-800"
                        title="Ver la auditoría de esta empresa"
                        @click.stop
                    >
                        <ScrollText class="size-3.5" />
                        Auditoría
                    </Link>
                    <button
                        type="button"
                        :disabled="entrando === e.id"
                        class="inline-flex h-9 flex-1 items-center justify-center gap-1.5 rounded-xl border border-indigo-200 px-3 text-xs font-semibold whitespace-nowrap text-indigo-700 hover:bg-indigo-50 disabled:opacity-60 dark:border-indigo-500/40 dark:text-indigo-300 dark:hover:bg-indigo-500/10"
                        title="Abrir sesión como el administrador de la empresa"
                        @click.stop="entrarComoDueno(e)"
                    >
                        <LogIn class="size-3.5" />
                        Entrar
                    </button>
                </div>
            </article>
        </div>

        <!-- Paginación -->
        <div
            v-if="empresas.data.length && empresas.links?.length > 3"
            class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-stone-200 bg-white px-4 py-3 dark:border-neutral-800 dark:bg-neutral-900"
        >
            <p class="text-sm text-neutral-500 dark:text-neutral-400">
                {{ empresas.from }}–{{ empresas.to }} de {{ empresas.total }}
            </p>
            <div class="flex flex-wrap gap-1.5">
                <template v-for="(link, i) in empresas.links" :key="i">
                    <Link
                        v-if="link.url"
                        :href="link.url"
                        preserve-scroll
                        class="rounded-lg border px-3.5 py-1.5 text-sm"
                        :class="link.active
                            ? 'border-emerald-600 bg-emerald-600 font-semibold text-white'
                            : 'border-stone-200 hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800'"
                        v-html="link.label"
                    />
                </template>
            </div>
        </div>
    </AppLayout>
</template>
