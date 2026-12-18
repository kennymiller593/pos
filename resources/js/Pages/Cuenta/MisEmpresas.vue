<script setup>
import { ref } from 'vue'
import { router, useForm } from '@inertiajs/vue3'
import { ArrowRightLeft, Building2, CheckCircle2, Eye, EyeOff, KeyRound, LoaderCircle, Lock, Mail, Plus, ShieldCheck, Trash2 } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'

defineProps({
    // { empresa, ruc, logo_url, cuenta, password_propia }
    actual: { type: Object, required: true },
    // [{ usuario_id, empresa, ruc, logo_url, cuenta, disponible, motivo }]
    vinculadas: { type: Array, default: () => [] },
    // el soporte dentro de la cuenta solo mira
    soloLectura: { type: Boolean, default: false },
})

const form = useForm({ email: '', password: '' })
const verPassword = ref(false)

function vincular() {
    form.post('/mis-empresas', {
        preserveScroll: true,
        onSuccess: () => form.reset(),
        onError: () => form.reset('password'),
    })
}

// contraseña propia: la que puso el administrador no sirve para vincular (él la conoce)
const formPassword = useForm({ password_actual: '', password: '', password_confirmation: '' })
const verPasswordPropia = ref(false)

function crearPassword() {
    formPassword.post('/mis-empresas/password', {
        preserveScroll: true,
        onSuccess: () => formPassword.reset(),
        onError: () => formPassword.reset('password_actual'),
    })
}

// id de la cuenta a la que se está entrando o que se está quitando (bloquea los botones mientras tanto)
const entrandoA = ref(null)
const porQuitar = ref(null)
const quitando = ref(null)

function entrar(id) {
    entrandoA.value = id
    router.post(`/mis-empresas/${id}/entrar`, {}, { onFinish: () => (entrandoA.value = null) })
}

function quitar(id) {
    quitando.value = id
    router.delete(`/mis-empresas/${id}`, {
        preserveScroll: true,
        onFinish: () => {
            quitando.value = null
            porQuitar.value = null
        },
    })
}

const claseInput =
    'h-11 w-full rounded-xl border border-stone-200 bg-white pr-3 pl-10 text-sm placeholder-neutral-400 focus:border-emerald-500 focus:ring-4 focus:ring-emerald-400/20 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:placeholder-neutral-500'
const claseTarjeta = 'rounded-2xl border border-stone-200 bg-white p-5 sm:p-6 dark:border-neutral-800 dark:bg-neutral-900'
</script>

<template>
    <AppLayout titulo="Mis empresas">
        <div class="mx-auto max-w-3xl space-y-4">
            <!-- presentación -->
            <div :class="claseTarjeta">
                <div class="flex items-start gap-3">
                    <div class="grid size-10 shrink-0 place-items-center rounded-xl bg-emerald-100 text-emerald-600 dark:bg-emerald-950/60 dark:text-emerald-400">
                        <ArrowRightLeft class="size-5" />
                    </div>
                    <div>
                        <h1 class="font-semibold tracking-tight">Trabaja en varias empresas con una sola sesión</h1>
                        <p class="mt-0.5 text-sm text-neutral-500 dark:text-neutral-400">
                            Si también tienes cuenta en otra empresa, agrégala aquí. Después pasas de una a otra desde el menú, sin cerrar sesión ni volver a escribir tu contraseña.
                        </p>
                    </div>
                </div>
            </div>

            <div v-if="soloLectura" class="flex items-start gap-2.5 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-900/60 dark:bg-amber-950/30 dark:text-amber-300" data-solo-lectura>
                <ShieldCheck class="mt-0.5 size-4 shrink-0" />
                <span>Estás en una sesión de soporte: las empresas vinculadas solo las ve y las cambia el dueño de la cuenta.</span>
            </div>

            <!-- lista -->
            <div :class="claseTarjeta">
                <h2 class="text-sm font-semibold">Tus empresas</h2>
                <ul class="mt-3 divide-y divide-stone-100 dark:divide-neutral-800" data-lista-empresas>
                    <li class="flex items-center gap-3 py-3">
                        <div class="grid size-11 shrink-0 place-items-center overflow-hidden rounded-xl border border-stone-200 bg-white text-neutral-400 dark:border-neutral-700 dark:bg-neutral-950">
                            <img v-if="actual.logo_url" :src="actual.logo_url" alt="" class="size-full object-contain" />
                            <Building2 v-else class="size-5" />
                        </div>
                        <div class="min-w-0 flex-1">
                            <p class="truncate font-medium">{{ actual.empresa }}</p>
                            <p class="truncate text-xs text-neutral-500 dark:text-neutral-400">RUC {{ actual.ruc }} · {{ actual.cuenta }}</p>
                        </div>
                        <span class="inline-flex shrink-0 items-center gap-1 rounded-full bg-emerald-100 px-2.5 py-1 text-xs font-semibold text-emerald-700 dark:bg-emerald-950/60 dark:text-emerald-400">
                            <CheckCircle2 class="size-3.5" />
                            Estás aquí
                        </span>
                    </li>

                    <li v-for="e in vinculadas" :key="e.usuario_id" class="flex flex-wrap items-center gap-3 py-3" data-empresa-vinculada>
                        <div class="grid size-11 shrink-0 place-items-center overflow-hidden rounded-xl border border-stone-200 bg-white text-neutral-400 dark:border-neutral-700 dark:bg-neutral-950">
                            <img v-if="e.logo_url" :src="e.logo_url" alt="" class="size-full object-contain" />
                            <Building2 v-else class="size-5" />
                        </div>
                        <div class="min-w-0 flex-1">
                            <p class="truncate font-medium">{{ e.empresa }}</p>
                            <p class="truncate text-xs text-neutral-500 dark:text-neutral-400">RUC {{ e.ruc }} · {{ e.cuenta }}</p>
                            <p v-if="!e.disponible" class="mt-0.5 text-xs font-medium text-amber-700 dark:text-amber-400">{{ e.motivo }}</p>
                        </div>

                        <div v-if="porQuitar === e.usuario_id" class="flex w-full items-center justify-end gap-2 sm:w-auto">
                            <span class="text-sm text-neutral-600 dark:text-neutral-300">¿Quitarla de tu lista?</span>
                            <button type="button" class="h-9 rounded-xl border border-stone-200 px-3 text-sm font-medium hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800" @click="porQuitar = null">No</button>
                            <button type="button" :disabled="quitando === e.usuario_id"
                                class="inline-flex h-9 items-center gap-1.5 rounded-xl bg-red-600 px-3 text-sm font-semibold text-white hover:bg-red-500 disabled:opacity-60"
                                data-confirmar-quitar @click="quitar(e.usuario_id)">
                                <LoaderCircle v-if="quitando === e.usuario_id" class="size-4 animate-spin" />
                                Sí, quitar
                            </button>
                        </div>
                        <div v-else class="flex shrink-0 items-center gap-2">
                            <button v-if="e.disponible" type="button" :disabled="entrandoA !== null"
                                class="inline-flex h-9 items-center gap-1.5 rounded-xl bg-emerald-600 px-3.5 text-sm font-semibold text-white hover:bg-emerald-500 disabled:opacity-60"
                                data-entrar @click="entrar(e.usuario_id)">
                                <LoaderCircle v-if="entrandoA === e.usuario_id" class="size-4 animate-spin" />
                                <ArrowRightLeft v-else class="size-4" />
                                Entrar
                            </button>
                            <button type="button" title="Quitar de mi lista" aria-label="Quitar de mi lista"
                                class="grid size-9 place-items-center rounded-xl border border-stone-200 text-neutral-500 hover:border-red-200 hover:bg-red-50 hover:text-red-600 dark:border-neutral-700 dark:hover:border-red-900 dark:hover:bg-red-950/40 dark:hover:text-red-400"
                                data-quitar @click="porQuitar = e.usuario_id">
                                <Trash2 class="size-4" />
                            </button>
                        </div>
                    </li>
                </ul>
                <p v-if="!vinculadas.length && !soloLectura" class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
                    Todavía no agregaste otra empresa.
                </p>
            </div>

            <!-- antes de agregar: una contraseña que solo conozca el usuario -->
            <form v-if="!soloLectura && !actual.password_propia" :class="claseTarjeta" data-password-propia @submit.prevent="crearPassword">
                <h2 class="flex items-center gap-2 text-sm font-semibold">
                    <KeyRound class="size-4 text-emerald-600 dark:text-emerald-400" />
                    Primero crea tu contraseña
                </h2>
                <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
                    Para unir tus empresas, la contraseña de <span class="font-medium text-neutral-700 dark:text-neutral-200">{{ actual.cuenta }}</span> debe conocerla solo tú. Cámbiala una vez aquí y después agregas la otra empresa.
                </p>

                <div class="mt-4 grid gap-3 sm:grid-cols-3">
                    <div>
                        <label for="password_actual" class="mb-1.5 block text-sm font-medium">Contraseña actual</label>
                        <div class="relative">
                            <Lock class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-neutral-400" />
                            <input id="password_actual" v-model="formPassword.password_actual" :type="verPasswordPropia ? 'text' : 'password'" autocomplete="current-password" required :class="claseInput" />
                        </div>
                    </div>
                    <div>
                        <label for="password_nueva" class="mb-1.5 block text-sm font-medium">Contraseña nueva</label>
                        <div class="relative">
                            <KeyRound class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-neutral-400" />
                            <input id="password_nueva" v-model="formPassword.password" :type="verPasswordPropia ? 'text' : 'password'" autocomplete="new-password" required minlength="8" :class="claseInput" />
                        </div>
                    </div>
                    <div>
                        <label for="password_confirmation" class="mb-1.5 block text-sm font-medium">Repítela</label>
                        <div class="relative">
                            <KeyRound class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-neutral-400" />
                            <input id="password_confirmation" v-model="formPassword.password_confirmation" :type="verPasswordPropia ? 'text' : 'password'" autocomplete="new-password" required minlength="8" :class="claseInput" />
                        </div>
                    </div>
                </div>
                <p v-if="formPassword.errors.password_actual || formPassword.errors.password" class="mt-2 text-sm text-red-600 dark:text-red-400" data-error-password>
                    {{ formPassword.errors.password_actual || formPassword.errors.password }}
                </p>

                <div class="mt-4 flex flex-wrap items-center justify-between gap-3">
                    <label class="flex cursor-pointer items-center gap-2 text-sm text-neutral-600 dark:text-neutral-300">
                        <input v-model="verPasswordPropia" type="checkbox" class="size-4 rounded border-stone-300 text-emerald-600 focus:ring-emerald-500" />
                        Mostrar contraseñas
                    </label>
                    <button type="submit" :disabled="formPassword.processing"
                        class="inline-flex h-11 items-center gap-2 rounded-xl bg-emerald-600 px-5 text-sm font-semibold text-white shadow-sm hover:bg-emerald-500 disabled:cursor-not-allowed disabled:opacity-60">
                        <LoaderCircle v-if="formPassword.processing" class="size-4 animate-spin" />
                        <KeyRound v-else class="size-4" />
                        {{ formPassword.processing ? 'Guardando…' : 'Crear mi contraseña' }}
                    </button>
                </div>
            </form>

            <!-- agregar -->
            <form v-else-if="!soloLectura" :class="claseTarjeta" data-agregar-empresa @submit.prevent="vincular">
                <h2 class="flex items-center gap-2 text-sm font-semibold">
                    <Plus class="size-4 text-emerald-600 dark:text-emerald-400" />
                    Agregar otra empresa
                </h2>
                <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
                    Escribe el correo y la contraseña con los que entras a esa empresa. Se piden solo esta vez, para confirmar que la cuenta es tuya.
                </p>

                <div class="mt-4 grid gap-3 sm:grid-cols-2">
                    <div>
                        <label for="vinculo_email" class="mb-1.5 block text-sm font-medium">Correo de la otra empresa</label>
                        <div class="relative">
                            <Mail class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-neutral-400" />
                            <input id="vinculo_email" v-model="form.email" type="email" autocomplete="off" required placeholder="correo@otraempresa.com" :class="claseInput" />
                        </div>
                    </div>
                    <div>
                        <label for="vinculo_password" class="mb-1.5 block text-sm font-medium">Su contraseña</label>
                        <div class="relative">
                            <Lock class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-neutral-400" />
                            <input id="vinculo_password" v-model="form.password" :type="verPassword ? 'text' : 'password'" autocomplete="new-password" required placeholder="••••••••" :class="[claseInput, 'pr-11']" />
                            <button type="button" class="absolute top-1/2 right-3 -translate-y-1/2 rounded-md p-1 text-neutral-400 hover:text-neutral-600 dark:hover:text-neutral-300"
                                :title="verPassword ? 'Ocultar contraseña' : 'Mostrar contraseña'" @click="verPassword = !verPassword">
                                <EyeOff v-if="verPassword" class="size-4" />
                                <Eye v-else class="size-4" />
                            </button>
                        </div>
                    </div>
                </div>
                <p v-if="form.errors.email || form.errors.password" class="mt-2 text-sm text-red-600 dark:text-red-400" data-error-vinculo>
                    {{ form.errors.email || form.errors.password }}
                </p>

                <div class="mt-4 flex flex-wrap items-center justify-between gap-3">
                    <p class="flex items-center gap-1.5 text-xs text-neutral-500 dark:text-neutral-400">
                        <ShieldCheck class="size-4 shrink-0 text-emerald-600 dark:text-emerald-400" />
                        En cada empresa conservas tus permisos, tu sucursal y tu caja.
                    </p>
                    <button type="submit" :disabled="form.processing"
                        class="inline-flex h-11 items-center gap-2 rounded-xl bg-emerald-600 px-5 text-sm font-semibold text-white shadow-sm hover:bg-emerald-500 disabled:cursor-not-allowed disabled:opacity-60">
                        <LoaderCircle v-if="form.processing" class="size-4 animate-spin" />
                        <Plus v-else class="size-4" />
                        {{ form.processing ? 'Comprobando…' : 'Agregar empresa' }}
                    </button>
                </div>
            </form>
        </div>
    </AppLayout>
</template>
