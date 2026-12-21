<script setup>
// Firma con PSE: la cuenta de la plataforma en cada proveedor (su token) y las empresas que ya están registradas.
// El alta, el paso a producción y el modo de firma de cada empresa se manejan en su ficha (Empresas → la empresa).
import { ref } from 'vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import { FileSignature, KeyRound, PlugZap } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'

defineProps({
    proveedores: { type: Array, default: () => [] },
    empresas: { type: Array, default: () => [] },
    firmas_mes: { type: Number, default: 0 },
})

const form = useForm({ token: '' })
const editando = ref(null) // código del proveedor cuyo token se está escribiendo
const probando = ref(null)

function guardarToken(p) {
    form.put(`/admin/firma-pse/${p.codigo}/token`, {
        preserveScroll: true,
        onSuccess: () => {
            form.reset()
            editando.value = null
        },
    })
}
function probar(p) {
    probando.value = p.codigo
    router.post(`/admin/firma-pse/${p.codigo}/probar`, {}, { preserveScroll: true, onFinish: () => (probando.value = null) })
}

const VERDE = 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300'
const AMBAR = 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300'
const GRIS = 'bg-stone-100 text-neutral-600 dark:bg-neutral-800 dark:text-neutral-300'
const claseInput =
    'h-10 w-full rounded-xl border border-stone-300 bg-white px-3 text-sm placeholder-neutral-400 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/30 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:placeholder-neutral-500'
const claseTarjeta = 'rounded-2xl border border-stone-200 bg-white p-5 dark:border-neutral-800 dark:bg-neutral-900'
const claseBoton =
    'inline-flex h-10 items-center justify-center gap-1.5 rounded-xl border border-stone-300 px-3 text-sm font-medium transition-colors hover:bg-stone-50 disabled:cursor-wait disabled:opacity-60 dark:border-neutral-700 dark:hover:bg-neutral-800'
</script>

<template>
    <AppLayout titulo="Firma PSE">
        <div class="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-3">
            <div :class="claseTarjeta">
                <p class="text-xs font-semibold tracking-wider text-neutral-400 uppercase">Empresas con PSE</p>
                <p class="mt-1 text-2xl font-bold tracking-tight tabular-nums" data-pse-empresas>{{ empresas.filter((e) => e.firma_modo === 'pse').length }}</p>
                <p class="text-xs text-neutral-400">firman con el certificado del proveedor</p>
            </div>
            <div :class="claseTarjeta">
                <p class="text-xs font-semibold tracking-wider text-neutral-400 uppercase">Registradas</p>
                <p class="mt-1 text-2xl font-bold tracking-tight tabular-nums">{{ empresas.length }}</p>
                <p class="text-xs text-neutral-400">dadas de alta en la cuenta del proveedor</p>
            </div>
            <div :class="claseTarjeta">
                <p class="text-xs font-semibold tracking-wider text-neutral-400 uppercase">Firmas este mes</p>
                <p class="mt-1 text-2xl font-bold tracking-tight tabular-nums">{{ firmas_mes }}</p>
                <p class="text-xs text-neutral-400">cada una consume una del paquete</p>
            </div>
        </div>

        <!-- Cuenta de la plataforma en cada proveedor -->
        <section v-for="p in proveedores" :key="p.codigo" :class="[claseTarjeta, 'mb-4']" :data-proveedor="p.codigo">
            <div class="flex flex-wrap items-center gap-3">
                <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-stone-100 text-neutral-600 dark:bg-neutral-800 dark:text-neutral-300"><FileSignature class="size-5" /></span>
                <div class="min-w-0 flex-1">
                    <h3 class="font-semibold tracking-tight">{{ p.nombre }}</h3>
                    <p class="text-sm text-neutral-500 dark:text-neutral-400">
                        <template v-if="!p.configurado">Falta el token de la cuenta: sin él no se pueden registrar empresas ni firmar.</template>
                        <template v-else-if="p.final">Token guardado, termina en …{{ p.final }}</template>
                        <template v-else>Usando el token del archivo .env del servidor.</template>
                    </p>
                </div>
                <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold" :class="p.configurado ? VERDE : AMBAR">{{ p.configurado ? 'Conectado' : 'Sin token' }}</span>
            </div>

            <form v-if="editando === p.codigo" class="mt-4 flex flex-col gap-2 sm:flex-row" @submit.prevent="guardarToken(p)">
                <input v-model="form.token" type="password" autocomplete="off" :class="claseInput" placeholder="Pega el API token de la cuenta" data-pse-token />
                <button type="submit" class="inline-flex h-10 shrink-0 items-center justify-center rounded-xl bg-emerald-600 px-5 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-60" :disabled="form.processing || !form.token">
                    {{ form.processing ? 'Comprobando...' : 'Guardar y probar' }}
                </button>
                <button type="button" :class="claseBoton" @click="editando = null; form.reset(); form.clearErrors()">Cancelar</button>
            </form>
            <p v-if="editando === p.codigo && form.errors.token" class="mt-1 text-xs text-red-600 dark:text-red-400">{{ form.errors.token }}</p>

            <div v-else-if="editando !== p.codigo" class="mt-4 flex flex-wrap gap-2">
                <button type="button" :class="claseBoton" data-pse-cambiar-token @click="editando = p.codigo"><KeyRound class="size-4" />{{ p.configurado ? 'Cambiar token' : 'Cargar token' }}</button>
                <button v-if="p.configurado" type="button" :class="claseBoton" :disabled="probando === p.codigo" data-pse-probar @click="probar(p)">
                    <PlugZap class="size-4" />{{ probando === p.codigo ? 'Probando...' : 'Probar conexión' }}
                </button>
            </div>

            <p class="mt-4 rounded-xl bg-stone-50 px-4 py-3 text-sm text-neutral-600 dark:bg-neutral-950 dark:text-neutral-300">
                Para firmar en producción, cada empresa debe autorizar en SUNAT SOL (Altas/Bajas de PSE) a
                <b>{{ p.alta.razon_social }}</b>, RUC <b class="tabular-nums">{{ p.alta.ruc }}</b>. SUNAT puede tardar hasta 72 horas.
            </p>
        </section>

        <!-- Empresas registradas -->
        <section class="overflow-hidden rounded-2xl border border-stone-200 bg-white dark:border-neutral-800 dark:bg-neutral-900">
            <h3 class="border-b border-stone-200 px-5 py-4 font-semibold tracking-tight dark:border-neutral-800">Empresas registradas en el PSE</h3>
            <p v-if="!empresas.length" class="px-5 py-8 text-center text-sm text-neutral-500 dark:text-neutral-400">
                Todavía ninguna. Entra a una empresa (Empresas → la empresa) y en "Firma de comprobantes" pulsa "Registrar en el PSE".
            </p>
            <div v-else class="overflow-x-auto">
                <table class="w-full min-w-[640px] text-sm">
                    <thead class="text-left text-xs font-semibold tracking-wider text-neutral-400 uppercase">
                        <tr>
                            <th class="px-5 py-3">Empresa</th>
                            <th class="px-3 py-3">Firma con</th>
                            <th class="px-3 py-3">En el PSE</th>
                            <th class="px-3 py-3">SUNAT</th>
                            <th class="px-5 py-3 text-right">Firmas del mes</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-stone-100 dark:divide-neutral-800">
                        <tr v-for="e in empresas" :key="e.id" :data-pse-empresa="e.ruc">
                            <td class="px-5 py-3">
                                <Link :href="`/admin/empresas/${e.id}`" class="font-medium hover:text-emerald-700 dark:hover:text-emerald-400">{{ e.razon_social }}</Link>
                                <p class="text-xs text-neutral-400 tabular-nums">{{ e.ruc }}</p>
                            </td>
                            <td class="px-3 py-3"><span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold" :class="e.firma_modo === 'pse' ? VERDE : GRIS">{{ e.firma_modo === 'pse' ? 'PSE' : 'Certificado propio' }}</span></td>
                            <td class="px-3 py-3"><span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold" :class="e.pse_entorno === 'produccion' ? VERDE : AMBAR">{{ e.pse_entorno === 'produccion' ? 'Producción' : 'Pruebas' }}</span></td>
                            <td class="px-3 py-3 text-neutral-600 dark:text-neutral-300">{{ e.entorno_sunat === 'produccion' ? 'Producción' : 'Beta' }}</td>
                            <td class="px-5 py-3 text-right font-medium tabular-nums">{{ e.firmas_mes }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </AppLayout>
</template>
