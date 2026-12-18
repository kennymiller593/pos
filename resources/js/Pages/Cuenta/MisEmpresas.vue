<script setup>
import { ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { ArrowRightLeft, Building2, Check, CheckCircle2, LoaderCircle, LogOut, MailPlus, ShieldCheck, X } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'

defineProps({
    // { empresa, ruc, logo_url, cuenta }
    actual: { type: Object, required: true },
    // [{ usuario_id, empresa, ruc, logo_url, cuenta, invitado, disponible, motivo }]
    vinculadas: { type: Array, default: () => [] },
    // empresas que invitaron a este correo: [{ id, empresa, ruc, logo_url, rol, invitado_por, fecha }]
    invitaciones: { type: Array, default: () => [] },
    // el soporte dentro de la cuenta solo mira
    soloLectura: { type: Boolean, default: false },
})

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

// invitación que se está respondiendo
const respondiendo = ref(null)

function aceptar(id) {
    respondiendo.value = id
    router.post(`/mis-empresas/invitaciones/${id}/aceptar`, {}, { preserveScroll: true, onFinish: () => (respondiendo.value = null) })
}

function rechazar(id) {
    respondiendo.value = id
    router.delete(`/mis-empresas/invitaciones/${id}`, { preserveScroll: true, onFinish: () => (respondiendo.value = null) })
}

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
                            Cuando otra empresa te da acceso, aparece aquí para que la aceptes. Después pasas de una a otra desde el menú, sin cerrar sesión ni usar otro correo.
                        </p>
                    </div>
                </div>
            </div>

            <div v-if="soloLectura" class="flex items-start gap-2.5 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-900/60 dark:bg-amber-950/30 dark:text-amber-300" data-solo-lectura>
                <ShieldCheck class="mt-0.5 size-4 shrink-0" />
                <span>Estás en una sesión de soporte: las empresas y las invitaciones solo las ve y las responde el dueño de la cuenta.</span>
            </div>

            <!-- invitaciones por responder -->
            <div v-if="invitaciones.length" class="rounded-2xl border border-emerald-300 bg-emerald-50/60 p-5 sm:p-6 dark:border-emerald-900 dark:bg-emerald-950/20" data-invitaciones>
                <h2 class="flex items-center gap-2 text-sm font-semibold">
                    <MailPlus class="size-4 text-emerald-600 dark:text-emerald-400" />
                    {{ invitaciones.length === 1 ? 'Te invitaron a una empresa' : `Te invitaron a ${invitaciones.length} empresas` }}
                </h2>
                <ul class="mt-3 space-y-3">
                    <li v-for="i in invitaciones" :key="i.id" class="flex flex-wrap items-center gap-3 rounded-xl border border-stone-200 bg-white p-3 dark:border-neutral-800 dark:bg-neutral-900" data-invitacion>
                        <div class="grid size-11 shrink-0 place-items-center overflow-hidden rounded-xl border border-stone-200 bg-white text-neutral-400 dark:border-neutral-700 dark:bg-neutral-950">
                            <img v-if="i.logo_url" :src="i.logo_url" alt="" class="size-full object-contain" />
                            <Building2 v-else class="size-5" />
                        </div>
                        <div class="min-w-0 flex-1 basis-48">
                            <p class="truncate font-medium">{{ i.empresa }}</p>
                            <p class="text-xs text-neutral-500 dark:text-neutral-400">
                                RUC {{ i.ruc }} · entrarías como <span class="font-medium text-neutral-700 dark:text-neutral-200">{{ i.rol }}</span>
                                <template v-if="i.invitado_por"> · te invitó {{ i.invitado_por }}</template>
                            </p>
                        </div>
                        <div class="flex w-full items-center justify-end gap-2 sm:w-auto">
                            <button type="button" :disabled="respondiendo !== null"
                                class="inline-flex h-9 items-center gap-1.5 rounded-xl border border-stone-200 bg-white px-3 text-sm font-medium hover:bg-stone-50 disabled:opacity-60 dark:border-neutral-700 dark:bg-neutral-900 dark:hover:bg-neutral-800"
                                data-rechazar @click="rechazar(i.id)">
                                <X class="size-4" />
                                Rechazar
                            </button>
                            <button type="button" :disabled="respondiendo !== null"
                                class="inline-flex h-9 items-center gap-1.5 rounded-xl bg-emerald-600 px-3.5 text-sm font-semibold text-white hover:bg-emerald-500 disabled:opacity-60"
                                data-aceptar @click="aceptar(i.id)">
                                <LoaderCircle v-if="respondiendo === i.id" class="size-4 animate-spin" />
                                <Check v-else class="size-4" />
                                Aceptar
                            </button>
                        </div>
                    </li>
                </ul>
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
                            <span class="text-sm text-neutral-600 dark:text-neutral-300">¿Salir de esta empresa?</span>
                            <button type="button" class="h-9 rounded-xl border border-stone-200 px-3 text-sm font-medium hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800" @click="porQuitar = null">No</button>
                            <button type="button" :disabled="quitando === e.usuario_id"
                                class="inline-flex h-9 items-center gap-1.5 rounded-xl bg-red-600 px-3 text-sm font-semibold text-white hover:bg-red-500 disabled:opacity-60"
                                data-confirmar-quitar @click="quitar(e.usuario_id)">
                                <LoaderCircle v-if="quitando === e.usuario_id" class="size-4 animate-spin" />
                                Sí, salir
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
                            <button v-if="e.invitado" type="button" title="Salir de esta empresa" aria-label="Salir de esta empresa"
                                class="grid size-9 place-items-center rounded-xl border border-stone-200 text-neutral-500 hover:border-red-200 hover:bg-red-50 hover:text-red-600 dark:border-neutral-700 dark:hover:border-red-900 dark:hover:bg-red-950/40 dark:hover:text-red-400"
                                data-quitar @click="porQuitar = e.usuario_id">
                                <LogOut class="size-4" />
                            </button>
                        </div>
                    </li>
                </ul>
            </div>

            <!-- cómo se consigue acceso a otra empresa -->
            <div v-if="!soloLectura" :class="claseTarjeta" data-como-funciona>
                <h2 class="flex items-center gap-2 text-sm font-semibold">
                    <ShieldCheck class="size-4 text-emerald-600 dark:text-emerald-400" />
                    ¿Cómo entro a otra empresa?
                </h2>
                <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
                    Pídele a su administrador que te invite con tu correo
                    <span class="font-medium text-neutral-700 dark:text-neutral-200">{{ actual.cuenta }}</span>
                    desde <span class="font-medium text-neutral-700 dark:text-neutral-200">Usuarios → Nuevo usuario → Enviar invitación</span>.
                    La invitación te aparece aquí y, al aceptarla, la empresa queda en el menú. En cada empresa tienes el rol que te dio su administrador.
                </p>
            </div>
        </div>
    </AppLayout>
</template>
