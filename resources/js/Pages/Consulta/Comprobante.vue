<script setup>
import { nextTick, ref, watch } from 'vue'
import { Head, useForm } from '@inertiajs/vue3'
import { BadgeCheck, Download, FileCode2, FileText, Search, SearchX, ShieldCheck } from '@lucide/vue'
import LogoInkaPos from '@/Components/LogoInkaPos.vue'

// Consulta pública de comprobantes electrónicos: sin cuenta. Solo responde si coinciden todos los datos.
const props = defineProps({
    tipos: { type: Array, required: true },
    resultado: { type: Object, default: null },
    noEncontrado: { type: Boolean, default: false },
})

const form = useForm({ ruc: '', tipo: '01', serie: '', numero: '', fecha: '', total: '' })
const zonaResultado = ref(null)

function buscar() {
    form.transform((d) => ({ ...d, ruc: d.ruc.trim(), serie: d.serie.trim().toUpperCase(), numero: String(d.numero).trim(), total: String(d.total).trim().replace(',', '.') }))
        .post('/consulta', { preserveScroll: true, preserveState: true })
}
// al llegar la respuesta, se baja hasta ella (en el celular queda debajo del formulario)
watch(() => [props.resultado, props.noEncontrado], async () => {
    await nextTick()
    zonaResultado.value?.scrollIntoView({ behavior: 'smooth', block: 'nearest' })
})

const claseInput = (campo) => [
    'h-11 w-full rounded-xl border bg-white px-3 text-sm placeholder-neutral-400 shadow-sm focus:border-emerald-500 focus:ring-4 focus:ring-emerald-400/20 focus:outline-none',
    form.errors[campo] ? 'border-red-400' : 'border-neutral-200',
]
const claseLabel = 'mb-1.5 block text-sm font-medium'
const claseError = 'mt-1 text-xs text-red-600'
const TONOS = {
    verde: 'border-emerald-200 bg-emerald-50 text-emerald-800',
    ambar: 'border-amber-200 bg-amber-50 text-amber-800',
    rojo: 'border-red-200 bg-red-50 text-red-700',
}
const claseDescarga = 'inline-flex h-11 items-center justify-center gap-2 rounded-xl border border-neutral-200 bg-white px-4 text-sm font-semibold text-neutral-800 shadow-sm transition-colors hover:border-emerald-500 hover:text-emerald-700'
</script>

<template>
    <Head title="Consulta tu comprobante" />
    <div class="min-h-screen bg-[#F4F6FA] px-4 py-8 text-neutral-900 sm:py-12">
        <div class="mx-auto w-full max-w-xl">
            <div class="mb-6 flex justify-center">
                <!-- la página es siempre clara: el logo va en azul aunque el equipo esté en modo oscuro -->
                <LogoInkaPos azul class="h-10 w-auto" />
            </div>

            <div class="rounded-2xl border border-neutral-200 bg-white p-5 shadow-sm sm:p-7">
                <h1 class="text-xl font-bold tracking-tight sm:text-2xl">Consulta tu comprobante</h1>
                <p class="mt-1 text-sm text-neutral-500">
                    Escribe los datos de tu boleta, factura o nota de crédito tal como figuran en ella y descárgala en PDF y XML.
                </p>

                <form class="mt-5 grid gap-4 sm:grid-cols-2" data-consulta-form @submit.prevent="buscar">
                    <div class="sm:col-span-2">
                        <label :class="claseLabel" for="c_ruc">RUC del negocio que lo emitió</label>
                        <input id="c_ruc" v-model="form.ruc" type="text" inputmode="numeric" maxlength="11" autocomplete="off" placeholder="11 números" :class="claseInput('ruc')" data-consulta-ruc />
                        <p v-if="form.errors.ruc" :class="claseError">{{ form.errors.ruc }}</p>
                    </div>
                    <div class="sm:col-span-2">
                        <span :class="claseLabel">Tipo de comprobante</span>
                        <div class="grid grid-cols-3 gap-2">
                            <button
                                v-for="t in tipos" :key="t.codigo" type="button"
                                class="h-11 rounded-xl border px-2 text-sm font-medium transition-colors"
                                :class="form.tipo === t.codigo ? 'border-emerald-600 bg-emerald-50 text-emerald-700 ring-1 ring-emerald-600' : 'border-neutral-200 bg-white hover:bg-neutral-50'"
                                :aria-pressed="form.tipo === t.codigo" :data-consulta-tipo="t.codigo"
                                @click="form.tipo = t.codigo"
                            >
                                {{ t.codigo === '01' ? 'Factura' : t.codigo === '03' ? 'Boleta' : 'Nota de crédito' }}
                            </button>
                        </div>
                    </div>
                    <div>
                        <label :class="claseLabel" for="c_serie">Serie</label>
                        <input id="c_serie" v-model="form.serie" type="text" maxlength="4" autocomplete="off" autocapitalize="characters" placeholder="Ej. F001" :class="[claseInput('serie'), 'uppercase']" data-consulta-serie />
                        <p v-if="form.errors.serie" :class="claseError">{{ form.errors.serie }}</p>
                    </div>
                    <div>
                        <label :class="claseLabel" for="c_numero">Número</label>
                        <input id="c_numero" v-model="form.numero" type="text" inputmode="numeric" maxlength="8" autocomplete="off" placeholder="Ej. 25" :class="claseInput('numero')" data-consulta-numero />
                        <p v-if="form.errors.numero" :class="claseError">{{ form.errors.numero }}</p>
                    </div>
                    <div>
                        <label :class="claseLabel" for="c_fecha">Fecha de emisión</label>
                        <input id="c_fecha" v-model="form.fecha" type="date" :class="claseInput('fecha')" data-consulta-fecha />
                        <p v-if="form.errors.fecha" :class="claseError">{{ form.errors.fecha }}</p>
                    </div>
                    <div>
                        <label :class="claseLabel" for="c_total">Importe total</label>
                        <input id="c_total" v-model="form.total" type="text" inputmode="decimal" maxlength="14" autocomplete="off" placeholder="Ej. 320.00" :class="claseInput('total')" data-consulta-total />
                        <p v-if="form.errors.total" :class="claseError">{{ form.errors.total }}</p>
                    </div>
                    <div class="sm:col-span-2">
                        <button
                            type="submit" :disabled="form.processing"
                            class="inline-flex h-12 w-full items-center justify-center gap-2 rounded-xl bg-emerald-600 text-sm font-semibold text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60"
                            data-consulta-buscar
                        >
                            <Search class="size-4" />
                            {{ form.processing ? 'Buscando…' : 'Buscar comprobante' }}
                        </button>
                    </div>
                </form>
            </div>

            <div ref="zonaResultado">
                <!-- no encontrado: el mismo aviso sea cual sea el dato que no coincide -->
                <div v-if="noEncontrado" class="mt-5 flex items-start gap-3 rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900" role="status" data-consulta-no-encontrado>
                    <SearchX class="mt-0.5 size-5 shrink-0" />
                    <div>
                        <p class="font-semibold">No encontramos un comprobante con esos datos.</p>
                        <p class="mt-0.5">Revisa el RUC, la serie, el número, la fecha y el importe total: deben ser exactamente los del comprobante.</p>
                    </div>
                </div>

                <div v-else-if="resultado" class="mt-5 rounded-2xl border border-neutral-200 bg-white p-5 shadow-sm sm:p-7" data-consulta-resultado>
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0">
                            <p class="text-xs font-medium tracking-wide text-neutral-500 uppercase">{{ resultado.tipo }}</p>
                            <p class="text-2xl font-bold tracking-tight tabular-nums">{{ resultado.numero }}</p>
                        </div>
                        <span class="inline-flex items-center gap-1.5 rounded-xl border px-3 py-1.5 text-sm font-semibold" :class="TONOS[resultado.tono]" data-consulta-estado>
                            <BadgeCheck v-if="resultado.tono === 'verde'" class="size-4" />
                            {{ resultado.estado }}
                        </span>
                    </div>

                    <dl class="mt-4 grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                        <div class="sm:col-span-2">
                            <dt class="text-xs text-neutral-500">Emitido por</dt>
                            <dd class="font-medium">{{ resultado.emisor }}</dd>
                            <dd class="text-neutral-500">{{ resultado.razon_social }} · RUC {{ resultado.ruc }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs text-neutral-500">Cliente</dt>
                            <dd class="font-medium">{{ resultado.cliente || 'Público general' }}</dd>
                            <dd v-if="resultado.cliente_doc" class="text-neutral-500">{{ resultado.cliente_doc }}</dd>
                        </div>
                        <div class="grid grid-cols-2 gap-4">
                            <div>
                                <dt class="text-xs text-neutral-500">Fecha</dt>
                                <dd class="font-medium">{{ resultado.fecha }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs text-neutral-500">Total</dt>
                                <dd class="font-bold tabular-nums">{{ resultado.total }}</dd>
                            </div>
                        </div>
                    </dl>

                    <div class="mt-5 grid gap-2 border-t border-neutral-200 pt-5 sm:grid-cols-3">
                        <a :href="resultado.pdf" target="_blank" rel="noopener" class="inline-flex h-11 items-center justify-center gap-2 rounded-xl bg-emerald-600 px-4 text-sm font-semibold text-white shadow-sm transition-colors hover:bg-emerald-700" data-consulta-pdf>
                            <FileText class="size-4" /> Ver PDF
                        </a>
                        <a v-if="resultado.xml" :href="resultado.xml" :class="claseDescarga" data-consulta-xml>
                            <FileCode2 class="size-4" /> XML
                        </a>
                        <a v-if="resultado.cdr" :href="resultado.cdr" :class="claseDescarga" data-consulta-cdr>
                            <Download class="size-4" /> CDR de SUNAT
                        </a>
                    </div>
                    <p class="mt-3 text-xs text-neutral-400">Los enlaces de descarga valen {{ resultado.minutos }} minutos. Si vencen, vuelve a buscar.</p>
                </div>
            </div>

            <p class="mt-6 flex items-center justify-center gap-1.5 text-center text-xs text-neutral-400">
                <ShieldCheck class="size-3.5 shrink-0" />
                Solo se muestra el comprobante cuando todos los datos coinciden.
            </p>
        </div>
    </div>
</template>
