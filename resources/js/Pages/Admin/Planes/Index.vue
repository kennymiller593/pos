<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { Building2, CreditCard, Hourglass, Plus } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'

const props = defineProps({
    planes: { type: Array, default: () => [] },
    // horas que una empresa sigue operando después de que termina su plan: { horas, maximo }
    gracia: { type: Object, default: () => ({ horas: 1, maximo: 720 }) },
})

const formGracia = useForm({ horas: props.gracia.horas })
const ATAJOS_GRACIA = [0, 1, 6, 24, 72]
const etiquetaHoras = (h) => (h === 0 ? 'Sin gracia' : h % 24 === 0 && h >= 24 ? `${h / 24} día${h === 24 ? '' : 's'}` : `${h} h`)
// qué significa en la práctica, con un plan que termina el 30 de noviembre
const ejemploGracia = computed(() => {
    const h = Number(formGracia.horas)
    if (!Number.isInteger(h) || h < 0) return ''
    if (h === 0) return 'Un plan que vence el 30 de noviembre se bloquea apenas termina ese día.'
    const momento = new Date(2026, 11, 1, 0, 0)
    momento.setHours(momento.getHours() + h)
    if (momento.getHours() === 0) {
        momento.setDate(momento.getDate() - 1)
        return `Un plan que vence el 30 de noviembre sigue funcionando hasta que termine el ${momento.toLocaleDateString('es-PE', { day: 'numeric', month: 'long' })}.`
    }
    const hora = momento.toLocaleTimeString('es-PE', { hour: 'numeric', minute: '2-digit' })
    const dia = momento.toLocaleDateString('es-PE', { day: 'numeric', month: 'long' })
    return `Un plan que vence el 30 de noviembre sigue funcionando hasta ${hora.startsWith('1:') ? 'la' : 'las'} ${hora} del ${dia}.`
})

function guardarGracia() {
    formGracia.transform((d) => ({ horas: Number(d.horas) })).put('/admin/planes/gracia', { preserveScroll: true })
}

const LIMITES = [
    { clave: 'max_sucursales', label: 'Máx. sucursales' },
    { clave: 'max_usuarios', label: 'Máx. usuarios' },
    { clave: 'max_comprobantes_mes', label: 'Máx. comprobantes/mes' },
]

// un formulario por plan; "ilimitado" vive aparte y al enviar manda null
function crearEditor(p) {
    const ilimitado = reactive({})
    const valores = {}
    for (const l of LIMITES) {
        ilimitado[l.clave] = p[l.clave] === null || p[l.clave] === undefined
        valores[l.clave] = ilimitado[l.clave] ? '' : p[l.clave]
    }
    const form = useForm({
        nombre: p.nombre ?? '',
        descripcion: p.descripcion ?? '',
        precio_mensual: p.precio_mensual ?? 0,
        ...valores,
        activo: p.codigo === 'prueba' ? true : !!p.activo,
        publico: p.publico ?? true,
        orden: p.orden ?? 0,
    })
    return { plan: p, form, ilimitado }
}

// al crear o guardar llegan planes nuevos: se conserva el editor de los que ya estaban
const editores = ref(props.planes.map(crearEditor))
watch(() => props.planes, (lista) => {
    const previos = new Map(editores.value.map((ed) => [ed.plan.id, ed]))
    editores.value = lista.map((p) => {
        const ed = previos.get(p.id)
        if (!ed) return crearEditor(p)
        ed.plan = p
        return ed
    })
})

// plan nuevo: mismo formulario, sin id hasta guardarlo
const nuevo = ref(null)
const tarjetas = computed(() => (nuevo.value ? [nuevo.value, ...editores.value] : editores.value))

function nuevoPlan() {
    const orden = Math.max(0, ...props.planes.map((p) => p.orden ?? 0)) + 1
    nuevo.value = crearEditor({
        id: null, codigo: null, nombre: '', descripcion: '', precio_mensual: '',
        max_sucursales: 1, max_usuarios: 3, max_comprobantes_mes: null, activo: true, publico: true, orden,
    })
}

function guardar(ed) {
    ed.form.transform((d) => {
        const datos = { ...d, descripcion: d.descripcion?.trim() || null }
        for (const l of LIMITES) {
            datos[l.clave] = ed.ilimitado[l.clave] || d[l.clave] === '' ? null : Number(d[l.clave])
        }
        if (ed.plan.codigo === 'prueba') datos.activo = true
        return datos
    })

    if (!ed.plan.id) {
        ed.form.post('/admin/planes', { preserveScroll: true, onSuccess: () => (nuevo.value = null) })
    } else {
        ed.form.put(`/admin/planes/${ed.plan.id}`, { preserveScroll: true })
    }
}

function marcarIlimitado(ed, clave) {
    if (!ed.ilimitado[clave] && ed.form[clave] === '') ed.form[clave] = 1
}

const claseInput =
    'h-10 w-full rounded-xl border border-stone-300 bg-white px-3 text-sm placeholder-neutral-400 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/30 focus:outline-none disabled:cursor-not-allowed disabled:opacity-50 dark:border-neutral-700 dark:bg-neutral-950 dark:placeholder-neutral-500'
const claseLabel = 'mb-1 block text-sm font-medium'
const claseError = 'mt-1 text-xs text-red-600 dark:text-red-400'
</script>

<template>
    <AppLayout titulo="Planes">
        <div>
            <!-- periodo de gracia: vale para todas las empresas -->
            <form class="mb-6 rounded-2xl border border-stone-200 bg-white p-5 dark:border-neutral-800 dark:bg-neutral-900" data-gracia @submit.prevent="guardarGracia">
                <div class="flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between">
                    <div class="flex min-w-0 items-start gap-3">
                        <div class="grid size-10 shrink-0 place-items-center rounded-xl bg-amber-100 text-amber-600 dark:bg-amber-500/15 dark:text-amber-400">
                            <Hourglass class="size-5" />
                        </div>
                        <div class="min-w-0">
                            <h2 class="font-semibold tracking-tight">Periodo de gracia</h2>
                            <p class="text-sm text-neutral-500 dark:text-neutral-400">
                                Horas que una empresa sigue operando después de que termina el último día de su plan. Pasado ese tiempo solo ve la pantalla de Suscripción y su tienda en línea deja de mostrarse. Vale para todas las empresas.
                            </p>
                            <p class="mt-1 text-xs text-neutral-400 dark:text-neutral-500" data-gracia-ejemplo>{{ ejemploGracia }}</p>
                        </div>
                    </div>
                    <div class="flex shrink-0 flex-col gap-2 sm:flex-row sm:items-end">
                        <div>
                            <label for="gracia_horas" :class="claseLabel">Horas</label>
                            <input id="gracia_horas" v-model="formGracia.horas" type="number" inputmode="numeric" min="0" :max="gracia.maximo" step="1" :class="[claseInput, 'sm:w-28']" />
                        </div>
                        <button
                            type="submit"
                            :disabled="formGracia.processing || Number(formGracia.horas) === gracia.horas"
                            class="inline-flex h-10 items-center justify-center rounded-xl bg-emerald-600 px-4 text-sm font-semibold text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60"
                        >
                            {{ formGracia.processing ? 'Guardando...' : 'Guardar' }}
                        </button>
                    </div>
                </div>
                <div class="mt-3 flex flex-wrap gap-2">
                    <button
                        v-for="h in ATAJOS_GRACIA"
                        :key="h"
                        type="button"
                        class="h-8 rounded-xl border px-3 text-xs font-medium transition-colors"
                        :class="Number(formGracia.horas) === h
                            ? 'border-emerald-600 bg-emerald-600 text-white'
                            : 'border-stone-300 hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800'"
                        @click="formGracia.horas = h"
                    >
                        {{ etiquetaHoras(h) }}
                    </button>
                </div>
                <p v-if="formGracia.errors.horas" :class="claseError">{{ formGracia.errors.horas }}</p>
            </form>

            <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <p class="text-sm text-neutral-500 dark:text-neutral-400">
                    Edita nombre, precio y límites de cada plan. Los cambios aplican a todas las empresas con ese plan.
                    Los planes <strong class="font-semibold">públicos</strong> se muestran en la landing y en Suscripción;
                    los privados solo los asignas tú desde Empresas.
                </p>
                <button
                    type="button"
                    :disabled="!!nuevo"
                    class="inline-flex h-10 shrink-0 items-center justify-center gap-2 rounded-xl bg-emerald-600 px-4 text-sm font-semibold text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60"
                    @click="nuevoPlan"
                >
                    <Plus class="size-4" />
                    Nuevo plan
                </button>
            </div>

            <div v-if="!tarjetas.length" class="rounded-2xl border border-stone-200 bg-white px-4 py-12 text-center text-neutral-500 dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-400">
                <CreditCard class="mx-auto mb-2 size-8 text-neutral-300 dark:text-neutral-600" />
                No hay planes registrados.
            </div>

            <div class="grid gap-6 lg:grid-cols-2 2xl:grid-cols-3">
                <form
                    v-for="ed in tarjetas"
                    :key="ed.plan.id ?? 'nuevo'"
                    class="rounded-2xl border bg-white p-5 dark:bg-neutral-900"
                    :class="ed.plan.id ? 'border-stone-200 dark:border-neutral-800' : 'border-emerald-500 ring-2 ring-emerald-500/20'"
                    @submit.prevent="guardar(ed)"
                >
                    <div class="mb-4 flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <p class="text-xs font-semibold tracking-wider text-neutral-400 uppercase dark:text-neutral-500">
                                {{ ed.plan.codigo ?? 'Nuevo plan' }}
                            </p>
                            <p class="truncate text-lg font-semibold tracking-tight">{{ ed.form.nombre || ed.plan.nombre || 'Sin nombre' }}</p>
                            <p v-if="ed.plan.id" class="flex items-center gap-1.5 text-sm text-neutral-500 dark:text-neutral-400">
                                <Building2 class="size-4" />
                                {{ ed.plan.empresas_activas ?? 0 }} empresa{{ (ed.plan.empresas_activas ?? 0) === 1 ? '' : 's' }} con este plan
                            </p>
                        </div>
                        <div v-if="ed.plan.id" class="flex shrink-0 flex-wrap justify-end gap-1.5">
                            <span
                                v-if="ed.plan.codigo !== 'prueba'"
                                class="rounded-full px-2.5 py-1 text-xs font-semibold"
                                :class="ed.plan.publico
                                    ? 'bg-indigo-100 text-indigo-700 dark:bg-indigo-500/15 dark:text-indigo-300'
                                    : 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300'"
                            >
                                {{ ed.plan.publico ? 'Público' : 'Privado' }}
                            </span>
                            <span
                                class="rounded-full px-2.5 py-1 text-xs font-semibold"
                                :class="ed.plan.activo
                                    ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300'
                                    : 'bg-stone-100 text-neutral-600 dark:bg-neutral-800 dark:text-neutral-300'"
                            >
                                {{ ed.plan.activo ? 'Activo' : 'Inactivo' }}
                            </span>
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label :class="claseLabel" :for="`p_nombre_${ed.plan.id}`">Nombre *</label>
                            <input :id="`p_nombre_${ed.plan.id}`" v-model="ed.form.nombre" type="text" :class="claseInput" />
                            <p v-if="ed.form.errors.nombre" :class="claseError">{{ ed.form.errors.nombre }}</p>
                        </div>
                        <div>
                            <label :class="claseLabel" :for="`p_precio_${ed.plan.id}`">Precio mensual (S/) *</label>
                            <input :id="`p_precio_${ed.plan.id}`" v-model="ed.form.precio_mensual" type="number" min="0" step="0.01" :class="claseInput" />
                            <p v-if="ed.form.errors.precio_mensual" :class="claseError">{{ ed.form.errors.precio_mensual }}</p>
                        </div>
                        <div class="sm:col-span-2">
                            <label :class="claseLabel" :for="`p_desc_${ed.plan.id}`">Descripción</label>
                            <textarea
                                :id="`p_desc_${ed.plan.id}`"
                                v-model="ed.form.descripcion"
                                rows="2"
                                :class="[claseInput, 'h-auto py-2']"
                            />
                            <p v-if="ed.form.errors.descripcion" :class="claseError">{{ ed.form.errors.descripcion }}</p>
                        </div>

                        <div v-for="l in LIMITES" :key="l.clave">
                            <label :class="claseLabel" :for="`p_${l.clave}_${ed.plan.id}`">{{ l.label }}</label>
                            <input
                                :id="`p_${l.clave}_${ed.plan.id}`"
                                v-model="ed.form[l.clave]"
                                type="number"
                                min="1"
                                step="1"
                                :disabled="ed.ilimitado[l.clave]"
                                :placeholder="ed.ilimitado[l.clave] ? 'Ilimitado' : ''"
                                :class="claseInput"
                            />
                            <label class="mt-1.5 flex items-center gap-2 text-xs text-neutral-600 dark:text-neutral-300">
                                <input
                                    v-model="ed.ilimitado[l.clave]"
                                    type="checkbox"
                                    class="size-4 rounded accent-emerald-600"
                                    @change="marcarIlimitado(ed, l.clave)"
                                />
                                Ilimitado
                            </label>
                            <p v-if="ed.form.errors[l.clave]" :class="claseError">{{ ed.form.errors[l.clave] }}</p>
                        </div>

                        <div>
                            <label :class="claseLabel" :for="`p_orden_${ed.plan.id}`">Orden</label>
                            <input :id="`p_orden_${ed.plan.id}`" v-model.number="ed.form.orden" type="number" min="0" step="1" :class="claseInput" />
                            <p v-if="ed.form.errors.orden" :class="claseError">{{ ed.form.errors.orden }}</p>
                        </div>

                        <div v-if="ed.plan.codigo !== 'prueba'">
                            <span :class="claseLabel">Visibilidad</span>
                            <div class="flex h-10 items-center gap-2.5">
                                <button
                                    type="button"
                                    role="switch"
                                    :aria-checked="ed.form.publico"
                                    aria-label="Plan público"
                                    class="relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors"
                                    :class="ed.form.publico ? 'bg-indigo-600 dark:bg-emerald-600' : 'bg-slate-300 dark:bg-neutral-700'"
                                    @click="ed.form.publico = !ed.form.publico"
                                >
                                    <span
                                        class="inline-block size-5 rounded-full bg-white shadow transition-transform"
                                        :class="ed.form.publico ? 'translate-x-5' : 'translate-x-0.5'"
                                    />
                                </button>
                                <span class="cursor-pointer text-sm leading-tight select-none" @click="ed.form.publico = !ed.form.publico">
                                    <span class="font-medium">{{ ed.form.publico ? 'Público' : 'Privado' }}</span>
                                    <span class="block text-xs text-neutral-500 dark:text-neutral-400">
                                        {{ ed.form.publico ? 'Se muestra en la landing' : 'Solo lo asignas tú' }}
                                    </span>
                                </span>
                            </div>
                            <p v-if="ed.form.errors.publico" :class="claseError">{{ ed.form.errors.publico }}</p>
                        </div>
                    </div>

                    <div class="mt-5 flex flex-wrap items-center justify-between gap-3 border-t border-stone-100 pt-4 dark:border-neutral-800">
                        <div>
                            <label class="flex items-center gap-2 text-sm">
                                <input
                                    v-model="ed.form.activo"
                                    type="checkbox"
                                    class="size-4 rounded accent-emerald-600"
                                    :disabled="ed.plan.codigo === 'prueba'"
                                />
                                Plan activo
                            </label>
                            <p v-if="ed.plan.codigo === 'prueba'" class="mt-0.5 text-xs text-neutral-400 dark:text-neutral-500">
                                La prueba siempre está activa
                            </p>
                            <p v-if="ed.form.errors.activo" :class="claseError">{{ ed.form.errors.activo }}</p>
                        </div>
                        <div class="flex gap-2">
                            <button
                                v-if="!ed.plan.id"
                                type="button"
                                class="rounded-xl border border-stone-300 px-4 py-2 text-sm font-medium hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800"
                                @click="nuevo = null"
                            >
                                Cancelar
                            </button>
                            <button
                                type="submit"
                                :disabled="ed.form.processing"
                                class="inline-flex h-10 items-center justify-center rounded-xl bg-emerald-600 px-5 text-sm font-semibold text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60"
                            >
                                {{ ed.form.processing ? 'Guardando...' : ed.plan.id ? 'Guardar' : 'Crear plan' }}
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </AppLayout>
</template>
