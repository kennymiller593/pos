<script setup>
import { ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { Check, LoaderCircle, MailPlus, X } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'

defineProps({
    // [{ id, email, empresa, ruc, rol, invitado_por, fecha, cuenta: { nombre, empresa } | null }]
    invitaciones: { type: Array, default: () => [] },
})

const respondiendo = ref(null)

function aceptar(id) {
    respondiendo.value = id
    router.post(`/admin/invitaciones/${id}/aceptar`, {}, { preserveScroll: true, onFinish: () => (respondiendo.value = null) })
}

function rechazar(id) {
    respondiendo.value = id
    router.delete(`/admin/invitaciones/${id}`, { preserveScroll: true, onFinish: () => (respondiendo.value = null) })
}
</script>

<template>
    <AppLayout titulo="Invitaciones entre empresas">
        <p class="mb-4 max-w-3xl text-sm text-neutral-500 dark:text-neutral-400">
            Un administrador invitó, por correo, a alguien de otra empresa. La persona acepta en su panel (Mis empresas); desde aquí puedes aceptar por ella.
        </p>

        <div class="overflow-hidden rounded-2xl border border-stone-200 bg-white dark:border-neutral-800 dark:bg-neutral-900">
            <div v-if="!invitaciones.length" class="px-4 py-12 text-center text-sm text-neutral-500 dark:text-neutral-400">
                <MailPlus class="mx-auto mb-2 size-8 text-neutral-300 dark:text-neutral-600" />
                No hay invitaciones pendientes.
            </div>
            <ul v-else class="divide-y divide-stone-100 dark:divide-neutral-800">
                <li v-for="i in invitaciones" :key="i.id" class="flex flex-wrap items-center gap-3 px-4 py-3.5" data-invitacion>
                    <div class="min-w-0 flex-1 basis-64">
                        <p class="font-medium">
                            <span class="break-all">{{ i.email }}</span>
                            <span class="font-normal text-neutral-500 dark:text-neutral-400"> → </span>{{ i.empresa }}
                        </p>
                        <p class="mt-0.5 text-xs text-neutral-500 dark:text-neutral-400">
                            Rol {{ i.rol }} · RUC {{ i.ruc }}<template v-if="i.invitado_por"> · invitó {{ i.invitado_por }}</template> · {{ i.fecha }}
                        </p>
                        <p v-if="i.cuenta" class="mt-0.5 text-xs text-emerald-700 dark:text-emerald-400">Ese correo es de {{ i.cuenta.nombre }}, de {{ i.cuenta.empresa }}.</p>
                        <p v-else class="mt-0.5 text-xs font-medium text-amber-700 dark:text-amber-400">Nadie usa inkaPos con ese correo todavía: no se puede aceptar.</p>
                    </div>
                    <div class="flex w-full items-center justify-end gap-2 sm:w-auto">
                        <button type="button" :disabled="respondiendo !== null"
                            class="inline-flex h-9 items-center gap-1.5 rounded-xl border border-stone-200 px-3 text-sm font-medium hover:bg-stone-50 disabled:opacity-60 dark:border-neutral-700 dark:hover:bg-neutral-800"
                            data-rechazar @click="rechazar(i.id)">
                            <X class="size-4" />
                            Rechazar
                        </button>
                        <button type="button" :disabled="respondiendo !== null || !i.cuenta"
                            class="inline-flex h-9 items-center gap-1.5 rounded-xl bg-emerald-600 px-3.5 text-sm font-semibold text-white hover:bg-emerald-500 disabled:cursor-not-allowed disabled:opacity-50"
                            data-aceptar @click="aceptar(i.id)">
                            <LoaderCircle v-if="respondiendo === i.id" class="size-4 animate-spin" />
                            <Check v-else class="size-4" />
                            Aceptar
                        </button>
                    </div>
                </li>
            </ul>
        </div>
    </AppLayout>
</template>
