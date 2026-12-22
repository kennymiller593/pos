<script setup>
import { computed } from 'vue'
import { router, useForm } from '@inertiajs/vue3'
import { ExternalLink, MessageCircle, Trash2 } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'

const props = defineProps({
    // widget guardado: { proveedor, widget, color, activo } o null si no hay
    chat: { type: Object, default: null },
    colorPorDefecto: { type: String, default: '#244beb' },
    portada: { type: String, default: '/' },
})

const form = useForm({
    codigo: props.chat?.widget ?? '',
    color: props.chat?.color ?? '',
    activo: props.chat?.activo ?? true,
})

// el color del código pegado se toma solo, para no tener que copiarlo aparte
function alPegar() {
    const m = String(form.codigo).match(/data-color\s*=\s*['"](#[0-9a-fA-F]{6})['"]/)
    if (m) form.color = m[1].toLowerCase()
}

// se arma por partes: la etiqueta de cierre escrita entera cortaría este bloque del componente
const EJEMPLO = '<script src="https://vendeizi.com/widget.js" data-widget="wk_..." data-color="#244beb" async></' + 'script>'

const colorVisible = computed(() => (/^#[0-9a-fA-F]{6}$/.test(form.color) ? form.color : props.colorPorDefecto))

function guardar() {
    form.transform((d) => ({ ...d, codigo: String(d.codigo).trim(), color: d.color || null })).put('/admin/portada/chat', {
        preserveScroll: true,
        onSuccess: () => {
            form.codigo = props.chat?.widget ?? ''
            form.color = props.chat?.color ?? ''
        },
    })
}

function quitar() {
    if (!confirm('¿Quitar el chat de la portada?')) return
    router.delete('/admin/portada/chat', {
        preserveScroll: true,
        onSuccess: () => {
            form.codigo = ''
            form.color = ''
            form.activo = true
        },
    })
}

const claseInput =
    'w-full rounded-xl border border-stone-300 bg-white px-3 text-sm placeholder-neutral-400 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/30 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:placeholder-neutral-500'
const claseLabel = 'mb-1 block text-sm font-medium'
const claseError = 'mt-1 text-xs text-red-600 dark:text-red-400'
</script>

<template>
    <AppLayout titulo="Portada">
        <form class="max-w-3xl rounded-2xl border border-stone-200 bg-white p-5 dark:border-neutral-800 dark:bg-neutral-900" data-chat-portada @submit.prevent="guardar">
            <div class="flex items-start gap-3">
                <div class="grid size-10 shrink-0 place-items-center rounded-xl bg-emerald-100 text-emerald-600 dark:bg-emerald-500/15 dark:text-emerald-400">
                    <MessageCircle class="size-5" />
                </div>
                <div class="min-w-0 flex-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <h2 class="font-semibold tracking-tight">Chat de la portada</h2>
                        <span
                            v-if="chat"
                            class="rounded-lg px-2 py-0.5 text-xs font-medium"
                            :class="chat.activo
                                ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-400'
                                : 'bg-stone-100 text-neutral-600 dark:bg-neutral-800 dark:text-neutral-400'"
                            data-chat-estado
                        >
                            {{ chat.activo ? 'Visible en la portada' : 'Apagado' }}
                        </span>
                    </div>
                    <p class="text-sm text-neutral-500 dark:text-neutral-400">
                        Widget de chat de Vendeizi en la página pública de InkaPos. Las tiendas en línea y el panel de los clientes no cambian.
                    </p>
                </div>
            </div>

            <div class="mt-5 space-y-4">
                <div>
                    <label for="chat_codigo" :class="claseLabel">Código del widget</label>
                    <textarea
                        id="chat_codigo"
                        v-model="form.codigo"
                        rows="3"
                        spellcheck="false"
                        :placeholder="EJEMPLO"
                        :class="[claseInput, 'py-2 font-mono text-xs leading-relaxed']"
                        @input="alPegar"
                    />
                    <p v-if="form.errors.codigo" :class="claseError">{{ form.errors.codigo }}</p>
                    <p v-else class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">Pega el código completo que te da Vendeizi o solo la clave que empieza con "wk_". Se guarda solo la clave.</p>
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label for="chat_color" :class="claseLabel">Color del botón</label>
                        <div class="flex items-center gap-2">
                            <input
                                type="color"
                                :value="colorVisible"
                                class="size-10 shrink-0 cursor-pointer rounded-xl border border-stone-300 bg-white p-1 dark:border-neutral-700 dark:bg-neutral-950"
                                aria-label="Elegir color"
                                @input="form.color = $event.target.value"
                            />
                            <input id="chat_color" v-model="form.color" type="text" maxlength="7" :placeholder="colorPorDefecto" :class="[claseInput, 'h-10 font-mono']" />
                        </div>
                        <p v-if="form.errors.color" :class="claseError">{{ form.errors.color }}</p>
                    </div>

                    <label class="flex cursor-pointer items-center justify-between gap-3 self-end rounded-xl border border-stone-200 px-3.5 py-2.5 dark:border-neutral-700">
                        <span class="min-w-0">
                            <span class="block text-sm font-medium">Mostrar en la portada</span>
                            <span class="block text-xs text-neutral-500 dark:text-neutral-400">Apágalo para ocultarlo sin borrarlo.</span>
                        </span>
                        <span class="relative inline-flex h-6 w-11 shrink-0 items-center">
                            <input v-model="form.activo" type="checkbox" role="switch" class="peer absolute inset-0 z-10 m-0 size-full cursor-pointer opacity-0" aria-label="Mostrar el chat en la portada" />
                            <span class="absolute inset-0 rounded-full bg-slate-300 transition-colors peer-checked:bg-emerald-600 peer-focus-visible:ring-2 peer-focus-visible:ring-emerald-400 peer-focus-visible:ring-offset-2 dark:bg-neutral-700 dark:peer-checked:bg-emerald-600 dark:peer-focus-visible:ring-offset-neutral-900" />
                            <span class="pointer-events-none absolute left-0.5 size-5 rounded-full bg-white shadow transition-transform peer-checked:translate-x-5" />
                        </span>
                    </label>
                </div>
            </div>

            <div class="mt-5 flex flex-col-reverse gap-2 border-t border-stone-200 pt-4 sm:flex-row sm:items-center sm:justify-between dark:border-neutral-800">
                <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
                    <a :href="portada" target="_blank" rel="noopener" class="inline-flex items-center gap-1.5 text-sm font-medium text-emerald-700 hover:underline dark:text-emerald-400">
                        <ExternalLink class="size-4" />
                        Ver la portada
                    </a>
                    <button
                        v-if="chat"
                        type="button"
                        class="inline-flex items-center gap-1.5 text-sm font-medium text-red-600 hover:underline dark:text-red-400"
                        data-chat-quitar
                        @click="quitar"
                    >
                        <Trash2 class="size-4" />
                        Quitar
                    </button>
                </div>
                <button
                    type="submit"
                    :disabled="form.processing || !String(form.codigo).trim()"
                    class="inline-flex h-10 items-center justify-center rounded-xl bg-emerald-600 px-5 text-sm font-semibold text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60"
                >
                    {{ form.processing ? 'Guardando...' : 'Guardar' }}
                </button>
            </div>
            <p class="mt-3 text-xs text-neutral-500 dark:text-neutral-400">La portada se ve solo sin iniciar sesión: ábrela en una ventana de incógnito.</p>
        </form>
    </AppLayout>
</template>
