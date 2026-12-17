<script setup>
import { computed, ref } from 'vue'
import { router, useForm } from '@inertiajs/vue3'
import { Check, ExternalLink, IdCard, KeyRound, Pencil, Plus, TestTube, Trash2, TriangleAlert, X } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import { useConfirmar } from '@/composables/confirmar'

const props = defineProps({
    // [{ id, proveedor, nombre, final, en_uso, en_pausa, pausada_hasta, consultas_mes, ultimo_ok_en, ultimo_error, ultimo_error_en }]
    cuentas: { type: Array, default: () => [] },
    // últimos 4 caracteres del token del .env del servidor (solo se usa si no hay cuentas), o null
    token_servidor: { type: String, default: null },
    // [{ codigo, nombre, web }]
    proveedores: { type: Array, default: () => [] },
    minutos_pausa: { type: Number, default: 30 },
})

const { confirmar } = useConfirmar()

// alta y edición comparten el mismo formulario (en un modal)
const modal = ref(false)
const editando = ref(null)
const verToken = ref(false)
const form = useForm({ proveedor: 'decolecta', nombre: '', token: '' })
const proveedorDe = (codigo) => props.proveedores.find((p) => p.codigo === codigo)

function abrir(cuenta = null) {
    editando.value = cuenta
    form.clearErrors()
    form.proveedor = cuenta?.proveedor ?? 'decolecta'
    form.nombre = cuenta?.nombre ?? (props.cuentas.length ? `Cuenta ${props.cuentas.length + 1}` : 'Cuenta 1')
    form.token = ''
    verToken.value = false
    modal.value = true
}

function guardar() {
    const opciones = { preserveScroll: true, onSuccess: () => (modal.value = false) }
    // el proveedor solo se elige al agregar: el token es de ese proveedor
    const datos = (d) => ({ ...(editando.value ? {} : { proveedor: d.proveedor }), nombre: d.nombre.trim(), token: d.token.trim() || null })
    if (editando.value) form.transform(datos).put(`/admin/consultas/${editando.value.id}`, opciones)
    else form.transform(datos).post('/admin/consultas', opciones)
}

const ocupada = ref(null)
function accion(cuenta, ruta) {
    ocupada.value = `${ruta}-${cuenta.id}`
    router.post(`/admin/consultas/${cuenta.id}/${ruta}`, {}, { preserveScroll: true, onFinish: () => (ocupada.value = null) })
}

async function eliminar(cuenta) {
    const ok = await confirmar({
        titulo: `Eliminar "${cuenta.nombre}"`,
        mensaje: cuenta.en_uso
            ? (props.cuentas.length > 1
                ? 'Es la que está en uso: al eliminarla pasará a usarse la siguiente cuenta.'
                : props.token_servidor
                    ? 'Es la única cuenta: las consultas volverán a usar el token del servidor.'
                    : 'Es la única cuenta: la búsqueda por DNI y RUC dejará de funcionar en todos los negocios.')
            : 'Dejará de servir como respaldo.',
        textoConfirmar: 'Eliminar',
        peligro: true,
    })
    if (ok) router.delete(`/admin/consultas/${cuenta.id}`, { preserveScroll: true })
}

function fechaHora(iso) {
    if (!iso) return '—'
    const f = new Date(String(iso).replace(' ', 'T'))
    return f.toLocaleDateString('es-PE', { day: '2-digit', month: 'short' }) + ' ' + f.toLocaleTimeString('es-PE', { hour: '2-digit', minute: '2-digit' })
}

// solo la hora ("8:48 p. m."), para decir hasta cuándo dura una pausa
function hora(iso) {
    return iso ? new Date(String(iso).replace(' ', 'T')).toLocaleTimeString('es-PE', { hour: 'numeric', minute: '2-digit' }).replace(/\.$/, '') : ''
}

// el motivo siempre termina en punto, venga como venga de la API
const conPunto = (texto) => (/[.!?]$/.test(String(texto ?? '').trim()) ? String(texto).trim() : `${String(texto ?? '').trim()}.`)

function estado(c) {
    if (c.en_pausa) return { texto: 'Sin cuota o sin acceso', clase: 'bg-red-100 text-red-800 dark:bg-red-500/15 dark:text-red-300' }
    if (c.en_uso) return { texto: 'En uso', clase: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300' }
    return { texto: 'Respaldo', clase: 'bg-stone-100 text-neutral-600 dark:bg-neutral-800 dark:text-neutral-300' }
}

const enUso = computed(() => props.cuentas.find((c) => c.en_uso) ?? null)
const consultasMes = computed(() => props.cuentas.reduce((s, c) => s + c.consultas_mes, 0))
const disponibles = computed(() => props.cuentas.filter((c) => !c.en_pausa).length)

const claseInput =
    'h-10 w-full rounded-xl border border-stone-300 bg-white px-3 text-sm placeholder-neutral-400 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/30 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:placeholder-neutral-500'
const claseLabel = 'mb-1 block text-sm font-medium'
const claseError = 'mt-1 text-xs text-red-600 dark:text-red-400'
const claseTarjeta = 'rounded-2xl border border-stone-200 bg-white p-5 dark:border-neutral-800 dark:bg-neutral-900'
const claseBoton = 'inline-flex h-10 items-center justify-center gap-1.5 rounded-xl border border-stone-300 px-3 text-sm font-medium transition-colors hover:bg-stone-50 disabled:cursor-wait disabled:opacity-60 dark:border-neutral-700 dark:hover:bg-neutral-800'
</script>

<template>
    <AppLayout titulo="Consultas DNI / RUC">
        <div class="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-3">
            <div :class="claseTarjeta">
                <p class="text-xs font-semibold tracking-wider text-neutral-400 uppercase">Cuenta en uso</p>
                <p class="mt-1 truncate text-2xl font-bold tracking-tight" data-en-uso>{{ enUso?.nombre ?? (token_servidor ? 'Token del servidor' : 'Ninguna') }}</p>
                <p class="text-xs text-neutral-400">
                    <template v-if="enUso">{{ proveedorDe(enUso.proveedor)?.nombre }} · token termina en …{{ enUso.final }}</template>
                    <template v-else-if="token_servidor">el del archivo .env, termina en …{{ token_servidor }}</template>
                    <template v-else>la búsqueda por DNI y RUC no funciona</template>
                </p>
            </div>
            <div :class="claseTarjeta">
                <p class="text-xs font-semibold tracking-wider text-neutral-400 uppercase">Consultas este mes</p>
                <p class="mt-1 text-2xl font-bold tracking-tight">{{ consultasMes.toLocaleString('es-PE') }}</p>
                <p class="text-xs text-neutral-400">las que llegaron a la API (lo ya consultado se recuerda 24 h)</p>
            </div>
            <div :class="claseTarjeta">
                <p class="text-xs font-semibold tracking-wider text-neutral-400 uppercase">Cuentas disponibles</p>
                <p class="mt-1 text-2xl font-bold tracking-tight">{{ disponibles }} <span class="text-base font-normal text-neutral-400">de {{ cuentas.length }}</span></p>
            </div>
        </div>

        <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
            <p class="max-w-3xl text-sm text-neutral-500 dark:text-neutral-400">
                Las consultas de DNI y RUC de todos los negocios salen por la cuenta marcada <span class="font-medium text-neutral-700 dark:text-neutral-200">En uso</span>.
                Si esa cuenta se queda sin cuota, se pausa {{ minutos_pausa }} minutos y las consultas pasan solas a las de respaldo. Los tokens se guardan cifrados y no se vuelven a mostrar.
                El tipo de cambio para vender en dólares solo lo da Decolecta.
                <a v-for="p in proveedores" :key="p.codigo" :href="p.web" target="_blank" rel="noopener" class="mr-3 inline-flex items-center gap-1 font-medium text-emerald-700 hover:underline dark:text-emerald-400">Ir a {{ p.nombre }} <ExternalLink class="size-3.5" /></a>
            </p>
            <button type="button" class="inline-flex h-10 shrink-0 items-center justify-center gap-2 rounded-xl bg-emerald-600 px-4 text-sm font-semibold text-white transition-colors hover:bg-emerald-700" data-agregar @click="abrir()">
                <Plus class="size-4" />
                Agregar cuenta
            </button>
        </div>

        <!-- sin cuentas: qué se está usando -->
        <div v-if="!cuentas.length" :class="[claseTarjeta, 'text-center']">
            <div class="mx-auto grid size-12 place-items-center rounded-2xl bg-emerald-100 text-emerald-600 dark:bg-emerald-950/60 dark:text-emerald-400">
                <IdCard class="size-6" />
            </div>
            <h2 class="mt-3 font-semibold tracking-tight">Todavía no hay cuentas registradas</h2>
            <p class="mx-auto mt-1 max-w-md text-sm text-neutral-500 dark:text-neutral-400">
                <template v-if="token_servidor">Por ahora se consulta con el token del servidor (termina en …{{ token_servidor }}). Agrega tus cuentas aquí para poder cambiar de una a otra sin tocar el servidor.</template>
                <template v-else>No hay ningún token configurado: la búsqueda por DNI y RUC no funciona. Agrega una cuenta para activarla.</template>
            </p>
        </div>

        <div v-else class="grid items-start gap-4 xl:grid-cols-2">
            <section v-for="c in cuentas" :key="c.id" :class="[claseTarjeta, c.en_uso ? 'border-emerald-500 dark:border-emerald-600' : '']" :data-cuenta="c.nombre">
                <div class="flex flex-wrap items-center gap-3">
                    <div class="grid size-10 place-items-center rounded-xl bg-emerald-100 text-emerald-600 dark:bg-emerald-950/60 dark:text-emerald-400">
                        <IdCard class="size-5" />
                    </div>
                    <div class="min-w-0 flex-1">
                        <h2 class="truncate font-semibold tracking-tight">{{ c.nombre }}</h2>
                        <p class="text-xs text-neutral-500 dark:text-neutral-400" data-proveedor>{{ proveedorDe(c.proveedor)?.nombre }} · token termina en …{{ c.final }}</p>
                    </div>
                    <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold" :class="estado(c).clase" data-estado>{{ estado(c).texto }}</span>
                </div>

                <dl class="mt-4 grid grid-cols-3 gap-x-4 gap-y-1.5 text-xs">
                    <div><dt class="text-neutral-400">Consultas del mes</dt><dd class="font-medium">{{ c.consultas_mes.toLocaleString('es-PE') }}</dd></div>
                    <div><dt class="text-neutral-400">Última respuesta</dt><dd class="font-medium">{{ fechaHora(c.ultimo_ok_en) }}</dd></div>
                    <div><dt class="text-neutral-400">Último error</dt><dd class="font-medium">{{ fechaHora(c.ultimo_error_en) }}</dd></div>
                </dl>

                <p v-if="c.en_pausa" class="mt-3 flex items-start gap-1.5 rounded-xl bg-red-50 px-3 py-2 text-xs text-red-800 dark:bg-red-500/10 dark:text-red-300">
                    <TriangleAlert class="mt-0.5 size-3.5 shrink-0" />
                    <span class="min-w-0 break-words">{{ conPunto(c.ultimo_error) }} No se intenta con ella hasta las {{ hora(c.pausada_hasta) }}{{ c.en_uso && cuentas.length > 1 ? '; mientras tanto se usan las de respaldo' : '' }}.</span>
                </p>
                <p v-else-if="c.ultimo_error && (!c.ultimo_ok_en || c.ultimo_error_en > c.ultimo_ok_en)" class="mt-3 flex items-start gap-1.5 rounded-xl bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:bg-amber-500/10 dark:text-amber-300">
                    <TriangleAlert class="mt-0.5 size-3.5 shrink-0" />
                    <span class="min-w-0 break-words">{{ conPunto(c.ultimo_error) }}</span>
                </p>

                <div class="mt-4 flex flex-wrap gap-2">
                    <button v-if="!c.en_uso" type="button" :disabled="ocupada !== null" class="inline-flex h-10 items-center justify-center gap-1.5 rounded-xl bg-emerald-600 px-4 text-sm font-semibold text-white transition-colors hover:bg-emerald-700 disabled:cursor-wait disabled:opacity-60" data-usar @click="accion(c, 'usar')">
                        <Check class="size-4" />
                        Usar esta
                    </button>
                    <button type="button" :disabled="ocupada !== null" :class="claseBoton" title="Hace una consulta real de RUC con esta cuenta (gasta una de su cuota)" data-probar @click="accion(c, 'probar')">
                        <TestTube class="size-4" />
                        {{ ocupada === `probar-${c.id}` ? 'Probando…' : 'Probar' }}
                    </button>
                    <button type="button" :class="claseBoton" data-editar @click="abrir(c)">
                        <Pencil class="size-4" />
                        Editar
                    </button>
                    <button type="button" class="inline-flex h-10 items-center justify-center gap-1.5 rounded-xl border border-red-200 px-3 text-sm font-medium text-red-600 transition-colors hover:bg-red-50 dark:border-red-500/30 dark:text-red-400 dark:hover:bg-red-950/30" data-eliminar @click="eliminar(c)">
                        <Trash2 class="size-4" />
                        Eliminar
                    </button>
                </div>
            </section>
        </div>

        <!-- Modal: agregar o editar una cuenta -->
        <Teleport to="body">
            <div v-if="modal" class="fixed inset-0 z-50 grid place-items-center overflow-y-auto p-4">
                <div class="fixed inset-0 bg-neutral-950/60" @click="modal = false" />
                <form class="relative w-full max-w-md rounded-2xl border border-stone-200 bg-white p-6 text-neutral-900 shadow-xl dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-100" @submit.prevent="guardar">
                    <div class="mb-4 flex items-start justify-between gap-3">
                        <div>
                            <h3 class="font-semibold tracking-tight">{{ editando ? 'Editar cuenta' : 'Agregar cuenta' }}</h3>
                            <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ editando ? `${proveedorDe(editando.proveedor)?.nombre} · token actual termina en …${editando.final}` : 'Cuenta de la API de consultas de DNI y RUC' }}</p>
                        </div>
                        <button type="button" class="rounded-lg p-1.5 text-neutral-400 hover:bg-stone-100 hover:text-neutral-700 dark:hover:bg-neutral-800 dark:hover:text-neutral-200" aria-label="Cerrar" @click="modal = false">
                            <X class="size-5" />
                        </button>
                    </div>

                    <div class="grid gap-3">
                        <div v-if="!editando">
                            <p :class="claseLabel">Proveedor</p>
                            <div class="grid grid-cols-2 gap-2">
                                <button
                                    v-for="p in proveedores"
                                    :key="p.codigo"
                                    type="button"
                                    class="h-10 rounded-xl border text-sm font-medium transition-colors"
                                    :class="form.proveedor === p.codigo
                                        ? 'border-emerald-600 bg-emerald-600 text-white'
                                        : 'border-stone-300 hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800'"
                                    :aria-pressed="form.proveedor === p.codigo"
                                    :data-elegir-proveedor="p.codigo"
                                    @click="form.proveedor = p.codigo"
                                >
                                    {{ p.nombre }}
                                </button>
                            </div>
                            <p v-if="form.errors.proveedor" :class="claseError">{{ form.errors.proveedor }}</p>
                        </div>
                        <div>
                            <label :class="claseLabel" for="cuenta_nombre">Nombre</label>
                            <input id="cuenta_nombre" v-model="form.nombre" type="text" maxlength="60" autocomplete="off" placeholder="Cuenta 1, o el correo con que la creaste" :class="claseInput" />
                            <p v-if="form.errors.nombre" :class="claseError">{{ form.errors.nombre }}</p>
                        </div>
                        <div>
                            <label :class="claseLabel" for="cuenta_token">{{ editando ? 'Nuevo token (deja vacío para conservar el actual)' : 'Token' }}</label>
                            <div class="flex gap-2">
                                <div class="relative min-w-0 flex-1">
                                    <KeyRound class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-neutral-400" />
                                    <input id="cuenta_token" v-model="form.token" :type="verToken ? 'text' : 'password'" autocomplete="off" spellcheck="false" :placeholder="editando ? '••••••••' : 'Pega aquí el token'" :class="[claseInput, 'pl-9']" />
                                </div>
                                <button type="button" class="h-10 shrink-0 rounded-xl border border-stone-300 px-3 text-xs font-medium hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800" @click="verToken = !verToken">
                                    {{ verToken ? 'Ocultar' : 'Ver' }}
                                </button>
                            </div>
                            <p v-if="form.errors.token" :class="claseError">{{ form.errors.token }}</p>
                            <p v-else-if="!editando && !cuentas.length" class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">Al ser la primera, quedará en uso de inmediato.</p>
                        </div>
                    </div>

                    <div class="mt-5 flex justify-end gap-2">
                        <button type="button" class="rounded-xl border border-stone-300 px-4 py-2 text-sm font-medium hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800" @click="modal = false">Cancelar</button>
                        <button type="submit" :disabled="form.processing" class="rounded-xl bg-emerald-600 px-5 py-2 text-sm font-semibold text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60" data-guardar>
                            {{ form.processing ? 'Guardando...' : (editando ? 'Guardar' : 'Agregar') }}
                        </button>
                    </div>
                </form>
            </div>
        </Teleport>
    </AppLayout>
</template>
