<script setup>
import { computed, ref, watch } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import { ArrowLeft, Check, Copy, KeyRound, Plug, RefreshCw, ShieldCheck, Trash2, TriangleAlert } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import { useConfirmar } from '@/composables/confirmar'

const props = defineProps({
    // el token vigente, sin el secreto: { final, creado_en, creado_por, ultimo_uso_en } | null
    token: { type: Object, default: null },
    url_base: { type: String, required: true },
    por_pagina_maximo: { type: Number, default: 200 },
})

const { confirmar } = useConfirmar()
const ocupado = ref(false)
const fallo = ref('')

// El token completo solo vive aquí, en la memoria de esta pantalla. No llega como dato de la página
// (Inertia guarda esos datos en el historial del navegador y volvería a verse con el botón "atrás").
const tokenNuevo = ref(null)

// El estado del token (final, fecha, quién): llega con la página y "Generar" lo trae actualizado en su
// respuesta. No se recarga la página para refrescarlo: eso volvía a mostrar el aviso verde anterior.
const actual = ref(props.token)
watch(() => props.token, (valor) => (actual.value = valor))

function xsrf() {
    const m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/)
    return m ? decodeURIComponent(m[1]) : ''
}

async function generar() {
    if (ocupado.value) return

    if (actual.value) {
        const ok = await confirmar({
            titulo: 'Reemplazar el token',
            mensaje: 'El token actual dejará de funcionar en el acto. VentaBot no podrá sincronizar hasta que pegues ahí el nuevo.',
            textoConfirmar: 'Reemplazar',
            peligro: true,
        })
        if (!ok) return
    }

    ocupado.value = true
    fallo.value = ''
    try {
        const r = await fetch('/empresa/api/token', {
            method: 'POST',
            headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf(), 'X-Requested-With': 'XMLHttpRequest' },
        })
        const datos = await r.json().catch(() => ({}))
        if (!r.ok || !datos.token) {
            throw new Error(r.status === 419 ? 'Tu sesión expiró. Recarga la página y vuelve a intentarlo.' : (datos.message ?? 'No se pudo generar el token. Intenta de nuevo.'))
        }
        tokenNuevo.value = datos.token
        actual.value = datos.resumen ?? actual.value
    } catch (e) {
        fallo.value = e.message || 'No se pudo generar el token. Intenta de nuevo.'
    } finally {
        ocupado.value = false
    }
}

async function revocar() {
    const ok = await confirmar({
        titulo: 'Revocar el token',
        mensaje: 'VentaBot dejará de leer tu catálogo. Los productos que ya importó se quedan allá, pero no se actualizarán.',
        textoConfirmar: 'Revocar',
        peligro: true,
    })
    if (!ok) return

    ocupado.value = true
    tokenNuevo.value = null
    router.delete('/empresa/api/token', { preserveScroll: true, onFinish: () => (ocupado.value = false) })
}

const copiado = ref('')
async function copiar(texto) {
    try {
        await navigator.clipboard.writeText(texto)
        copiado.value = texto
        setTimeout(() => (copiado.value = ''), 1800)
    } catch {
        // sin permiso de portapapeles: el valor sigue visible para copiarlo a mano
    }
}

const fecha = (valor) =>
    valor
        ? new Date(valor.replace(' ', 'T')).toLocaleString('es-PE', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' })
        : null

const ejemplo = computed(() => `curl -H "Authorization: Bearer ${tokenNuevo.value ?? 'TU_TOKEN'}" ${props.url_base}/ping`)

const PASOS = [
    { icono: KeyRound, titulo: 'Genera el token', texto: 'Es la llave con que VentaBot lee tu catálogo. Se muestra una sola vez.' },
    { icono: Plug, titulo: 'Pégalo en VentaBot', texto: 'En la conexión con InkaPos, junto con la dirección de abajo, y prueba la conexión.' },
    { icono: RefreshCw, titulo: 'Se sincroniza solo', texto: 'VentaBot trae tus productos al conectar y luego cada hora, o cuando pulses "Sincronizar ahora".' },
]
</script>

<template>
    <AppLayout titulo="Conexión con VentaBot">
        <div class="space-y-4">
            <Link href="/empresa" class="inline-flex items-center gap-1.5 text-sm font-medium text-neutral-500 hover:text-emerald-600 dark:text-neutral-400 dark:hover:text-emerald-400">
                <ArrowLeft class="size-4" />
                Volver a Empresa
            </Link>

            <!-- presentación -->
            <div class="rounded-2xl border border-stone-200 bg-white p-5 sm:p-6 dark:border-neutral-800 dark:bg-neutral-900">
                <div class="flex items-start gap-3">
                    <div class="grid size-10 shrink-0 place-items-center rounded-xl bg-emerald-100 text-emerald-600 dark:bg-emerald-950/60 dark:text-emerald-400">
                        <Plug class="size-5" />
                    </div>
                    <div>
                        <h1 class="font-semibold tracking-tight">Lleva tu catálogo a tu bot de ventas por WhatsApp</h1>
                        <p class="mt-0.5 text-sm text-neutral-500 dark:text-neutral-400">
                            VentaBot lee tus productos y precios desde aquí y los mantiene al día. Solo puede leer: no cambia nada en tu sistema.
                        </p>
                    </div>
                </div>
                <ol class="mt-5 grid gap-3 sm:grid-cols-3">
                    <li v-for="(paso, i) in PASOS" :key="paso.titulo" class="flex gap-3 rounded-xl bg-stone-50 p-3 dark:bg-neutral-950">
                        <span class="grid size-8 shrink-0 place-items-center rounded-lg bg-white text-emerald-600 ring-1 ring-stone-200 dark:bg-neutral-900 dark:text-emerald-400 dark:ring-neutral-800">
                            <component :is="paso.icono" class="size-4" />
                        </span>
                        <div>
                            <p class="text-sm font-semibold">{{ i + 1 }}. {{ paso.titulo }}</p>
                            <p class="mt-0.5 text-xs text-neutral-500 dark:text-neutral-400">{{ paso.texto }}</p>
                        </div>
                    </li>
                </ol>
            </div>

            <p v-if="fallo" class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700 dark:border-red-500/30 dark:bg-red-950/30 dark:text-red-300" role="alert">
                {{ fallo }}
            </p>

            <!-- token recién generado: única vez que se ve -->
            <div
                v-if="tokenNuevo"
                class="rounded-2xl border border-amber-300 bg-amber-50 p-5 sm:p-6 dark:border-amber-500/40 dark:bg-amber-950/30"
                data-token-nuevo
            >
                <div class="flex items-start gap-3">
                    <TriangleAlert class="mt-0.5 size-5 shrink-0 text-amber-600 dark:text-amber-400" />
                    <div class="min-w-0 flex-1">
                        <h2 class="font-semibold tracking-tight text-amber-900 dark:text-amber-200">Copia tu token ahora</h2>
                        <p class="mt-0.5 text-sm text-amber-800 dark:text-amber-300/90">
                            No lo guardamos en claro: al salir o recargar esta pantalla ya no se podrá ver. Si lo pierdes, genera otro.
                        </p>
                        <div class="mt-3 flex flex-col gap-2 sm:flex-row">
                            <code class="min-w-0 flex-1 rounded-xl border border-amber-300 bg-white px-3 py-2.5 font-mono text-sm break-all text-neutral-900 select-all dark:border-amber-500/40 dark:bg-neutral-950 dark:text-neutral-100">{{ tokenNuevo }}</code>
                            <button
                                type="button"
                                class="inline-flex h-11 shrink-0 items-center justify-center gap-2 rounded-xl bg-emerald-600 px-4 text-sm font-semibold text-white transition-colors hover:bg-emerald-700"
                                @click="copiar(tokenNuevo)"
                            >
                                <component :is="copiado === tokenNuevo ? Check : Copy" class="size-4" />
                                {{ copiado === tokenNuevo ? 'Copiado' : 'Copiar token' }}
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <div class="grid items-start gap-4 xl:grid-cols-2">
                <!-- estado del token -->
                <div class="min-w-0 rounded-2xl border border-stone-200 bg-white p-5 sm:p-6 dark:border-neutral-800 dark:bg-neutral-900">
                    <div class="flex items-center justify-between gap-3">
                        <h2 class="font-semibold tracking-tight">Token de la API</h2>
                        <span
                            class="shrink-0 rounded-full px-2.5 py-1 text-xs font-semibold"
                            :class="actual
                                ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300'
                                : 'bg-stone-100 text-neutral-500 dark:bg-neutral-800 dark:text-neutral-400'"
                            data-estado-token
                        >
                            {{ actual ? 'Activo' : 'Sin token' }}
                        </span>
                    </div>

                    <template v-if="actual">
                        <dl class="mt-4 space-y-2.5 text-sm">
                            <div class="flex items-center justify-between gap-3">
                                <dt class="text-neutral-500 dark:text-neutral-400">Token</dt>
                                <dd class="font-mono">ipos_••••••••{{ actual.final }}</dd>
                            </div>
                            <div class="flex items-center justify-between gap-3">
                                <dt class="text-neutral-500 dark:text-neutral-400">Generado</dt>
                                <dd class="text-right">{{ fecha(actual.creado_en) }}<span v-if="actual.creado_por" class="text-neutral-500 dark:text-neutral-400"> · {{ actual.creado_por }}</span></dd>
                            </div>
                            <div class="flex items-center justify-between gap-3">
                                <dt class="text-neutral-500 dark:text-neutral-400">Último uso</dt>
                                <dd>{{ fecha(actual.ultimo_uso_en) ?? 'Todavía no se usó' }}</dd>
                            </div>
                        </dl>
                        <div class="mt-5 flex flex-col gap-2 sm:flex-row">
                            <button
                                type="button"
                                :disabled="ocupado"
                                class="inline-flex h-11 shrink-0 items-center sm:flex-1 justify-center gap-2 rounded-xl border border-stone-300 px-4 text-sm font-semibold transition-colors hover:bg-stone-50 disabled:cursor-not-allowed disabled:opacity-60 dark:border-neutral-700 dark:hover:bg-neutral-800"
                                data-generar
                                @click="generar"
                            >
                                <RefreshCw class="size-4" />
                                Reemplazar token
                            </button>
                            <button
                                type="button"
                                :disabled="ocupado"
                                class="inline-flex h-11 shrink-0 items-center sm:flex-1 justify-center gap-2 rounded-xl border border-red-200 px-4 text-sm font-semibold text-red-600 transition-colors hover:bg-red-50 disabled:cursor-not-allowed disabled:opacity-60 dark:border-red-500/30 dark:text-red-400 dark:hover:bg-red-950/30"
                                data-revocar
                                @click="revocar"
                            >
                                <Trash2 class="size-4" />
                                Revocar
                            </button>
                        </div>
                    </template>

                    <template v-else>
                        <p class="mt-3 text-sm text-neutral-500 dark:text-neutral-400">
                            Aún no has conectado VentaBot. Genera un token para darle acceso de lectura a tu catálogo.
                        </p>
                        <button
                            type="button"
                            :disabled="ocupado"
                            class="mt-4 inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-emerald-600 px-4 text-sm font-semibold text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60 sm:w-auto"
                            data-generar
                            @click="generar"
                        >
                            <KeyRound class="size-4" />
                            Generar token
                        </button>
                    </template>
                </div>

                <!-- datos para pegar en VentaBot -->
                <div class="min-w-0 rounded-2xl border border-stone-200 bg-white p-5 sm:p-6 dark:border-neutral-800 dark:bg-neutral-900">
                    <h2 class="font-semibold tracking-tight">Datos para VentaBot</h2>
                    <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">Dirección de la API (se pega junto con el token):</p>
                    <div class="mt-2 flex gap-2">
                        <code class="min-w-0 flex-1 rounded-xl border border-stone-200 bg-stone-50 px-3 py-2.5 font-mono text-sm break-all dark:border-neutral-800 dark:bg-neutral-950">{{ url_base }}</code>
                        <button
                            type="button"
                            class="grid size-11 shrink-0 place-items-center rounded-xl border border-stone-300 transition-colors hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800"
                            :aria-label="copiado === url_base ? 'Copiado' : 'Copiar dirección'"
                            :title="copiado === url_base ? 'Copiado' : 'Copiar dirección'"
                            @click="copiar(url_base)"
                        >
                            <component :is="copiado === url_base ? Check : Copy" class="size-4" :class="copiado === url_base ? 'text-emerald-600' : ''" />
                        </button>
                    </div>

                    <p class="mt-4 text-sm text-neutral-500 dark:text-neutral-400">Para probarla desde una terminal:</p>
                    <pre class="scroll-fino mt-2 overflow-x-auto rounded-xl border border-stone-200 bg-stone-50 px-3 py-2.5 font-mono text-xs dark:border-neutral-800 dark:bg-neutral-950">{{ ejemplo }}</pre>

                    <ul class="mt-4 space-y-2 text-sm text-neutral-600 dark:text-neutral-300">
                        <li class="flex gap-2">
                            <ShieldCheck class="mt-0.5 size-4 shrink-0 text-emerald-600 dark:text-emerald-400" />
                            <span>Comparte nombre, descripción, foto, categoría, marca, presentaciones y precios de venta de todos tus productos.</span>
                        </li>
                        <li class="flex gap-2">
                            <ShieldCheck class="mt-0.5 size-4 shrink-0 text-emerald-600 dark:text-emerald-400" />
                            <span>No comparte costos, proveedores, stock, ventas ni clientes.</span>
                        </li>
                        <li class="flex gap-2">
                            <ShieldCheck class="mt-0.5 size-4 shrink-0 text-emerald-600 dark:text-emerald-400" />
                            <span>Hasta 60 consultas por minuto y {{ por_pagina_maximo }} productos por página.</span>
                        </li>
                    </ul>
                </div>
            </div>

            <p class="px-1 text-xs text-neutral-400 dark:text-neutral-500">
                Trata el token como una contraseña: quien lo tenga puede leer tu catálogo. Si crees que se filtró, reemplázalo.
            </p>
        </div>
    </AppLayout>
</template>
