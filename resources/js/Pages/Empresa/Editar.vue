<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { Link, useForm } from '@inertiajs/vue3'
import { BadgePercent, Building2, Calculator, ChevronRight, CircleDollarSign, ClipboardCheck, ClipboardList, FileKey, FlaskConical, ImageIcon, Landmark, Palette, Plug, QrCode, ScanBarcode, Shirt, SlidersHorizontal, Store, Trash2, Upload } from '@lucide/vue'
import { claseInterruptor } from '@/Components/Tienda/clases'
import AppLayout from '@/Layouts/AppLayout.vue'
import { COLORES_MENU, ZONAS_MENU, previaColorMenu, previaZonaMenu } from '@/composables/colorMenu'

const props = defineProps({
    empresa: { type: Object, required: true },
    rubros: { type: Array, required: true },
})

const form = useForm({
    _method: 'put', // los archivos deben viajar por POST (limitacion de PHP con multipart)
    razon_social: props.empresa.razon_social,
    nombre_comercial: props.empresa.nombre_comercial ?? '',
    regimen_tributario: props.empresa.regimen_tributario,
    rubro_codigo: props.empresa.rubro_codigo,
    logo: null,
    logo_eliminar: false,
    cuentas_bancarias: props.empresa.cuentas_bancarias ?? '',
    pie_cotizacion: props.empresa.pie_cotizacion ?? '',
    // color del menú izquierdo y la barra superior: null = el diseño de siempre
    color_menu: props.empresa.color_menu ?? null,
    color_menu_zona: props.empresa.color_menu_zona ?? 'ambos',
    mezclas_activo: !!props.empresa.mezclas_activo,
    variantes_activo: !!props.empresa.variantes_activo,
    series_activo: !!props.empresa.series_activo,
    canal_venta_activo: !!props.empresa.canal_venta_activo,
    moneda_usd_activo: !!props.empresa.moneda_usd_activo,
    detraccion_activo: !!props.empresa.detraccion_activo,
    detraccion_cuenta_bn: props.empresa.detraccion_cuenta_bn ?? '',
    retencion_activo: !!props.empresa.retencion_activo,
    compras_contable_activo: !!props.empresa.compras_contable_activo,
    orden_cliente_activo: !!props.empresa.orden_cliente_activo,
    // órdenes de compra y de servicio a proveedores: el interruptor y quién las firma (la imagen es opcional)
    ordenes_compra_activo: !!props.empresa.ordenes_compra_activo,
    orden_firma_nombre: props.empresa.orden_firma_nombre ?? '',
    orden_firma_cargo: props.empresa.orden_firma_cargo ?? '',
    orden_firma: null,
    orden_firma_eliminar: false,
})

const inputLogo = ref(null)

// la pantalla va en pestañas; un solo "Guardar cambios" guarda las tres
const PESTANAS = [
    { id: 'datos', nombre: 'Datos de la empresa', icono: Building2 },
    { id: 'opciones', nombre: 'Módulos y opciones', icono: SlidersHorizontal },
    { id: 'apariencia', nombre: 'Colores', icono: Palette },
]
const pestana = ref('datos')
// si al guardar hay un error en otra pestaña, se abre esa para que se vea
const CAMPOS_PESTANA = {
    opciones: ['detraccion_cuenta_bn', 'detraccion_activo', 'orden_firma', 'orden_firma_nombre', 'orden_firma_cargo', 'ordenes_compra_activo'],
    apariencia: ['color_menu', 'color_menu_zona'],
}
function abrirPestanaConError(errores) {
    const campos = Object.keys(errores)
    if (!campos.length) return
    const enPestana = (id) => campos.some((c) => (CAMPOS_PESTANA[id] ?? []).includes(c))
    const enDatos = campos.some((c) => !Object.values(CAMPOS_PESTANA).flat().includes(c))
    if (pestana.value === 'datos' ? enDatos : enPestana(pestana.value)) return
    pestana.value = enDatos ? 'datos' : enPestana('opciones') ? 'opciones' : 'apariencia'
}

// el color elegido se ve en vivo en el menú; si se sale sin guardar, vuelve el guardado
watch(() => form.color_menu, (color) => (previaColorMenu.value = color ?? null))
watch(() => form.color_menu_zona, (zona) => (previaZonaMenu.value = zona))
onBeforeUnmount(() => {
    previaColorMenu.value = undefined
    previaZonaMenu.value = undefined
})
const colorPropio = computed(() => !!form.color_menu && !COLORES_MENU.some((c) => c.valor.toLowerCase() === form.color_menu.toLowerCase()))
const inputFirma = ref(null)

function seleccionarFirma(evento) {
    const archivo = evento.target.files?.[0]
    if (!archivo) return
    form.orden_firma = archivo
    form.orden_firma_eliminar = false
}

function quitarFirma() {
    form.orden_firma = null
    form.orden_firma_eliminar = true
    if (inputFirma.value) inputFirma.value.value = ''
}

const vistaFirma = computed(() => {
    if (form.orden_firma) return URL.createObjectURL(form.orden_firma)
    if (!form.orden_firma_eliminar && props.empresa.orden_firma_url) return props.empresa.orden_firma_url
    return null
})

function seleccionarLogo(evento) {
    const archivo = evento.target.files?.[0]
    if (!archivo) return
    form.logo = archivo
    form.logo_eliminar = false
}

function quitarLogo() {
    form.logo = null
    form.logo_eliminar = true
    if (inputLogo.value) inputLogo.value.value = ''
}

// vista previa: archivo recien elegido > logo guardado > nada
const vistaPrevia = computed(() => {
    if (form.logo) return URL.createObjectURL(form.logo)
    if (!form.logo_eliminar && props.empresa.logo_url) return props.empresa.logo_url
    return null
})

function enviar() {
    form.transform((data) => ({
        ...data,
        nombre_comercial: data.nombre_comercial || null,
        cuentas_bancarias: data.cuentas_bancarias.trim() || null,
        pie_cotizacion: data.pie_cotizacion.trim() || null,
        detraccion_cuenta_bn: (data.detraccion_cuenta_bn ?? '').trim() || null,
    })).post('/empresa', {
        preserveScroll: true,
        onError: abrirPestanaConError,
        onSuccess: () => {
            form.reset('logo', 'logo_eliminar', 'orden_firma', 'orden_firma_eliminar')
            if (inputLogo.value) inputLogo.value.value = ''
            if (inputFirma.value) inputFirma.value.value = ''
        },
    })
}

const claseInput =
    'h-10 w-full rounded-xl border border-stone-300 bg-white px-3 text-sm placeholder-neutral-400 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/30 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:placeholder-neutral-500'
const claseLabel = 'mb-1 block text-sm font-medium'
const claseError = 'mt-1 text-xs text-red-600 dark:text-red-400'

</script>

<template>
    <AppLayout titulo="Empresa">
        <form @submit.prevent="enviar">
            <!-- Datos generales -->
            <div class="rounded-2xl border border-stone-200 bg-white p-6 dark:border-neutral-800 dark:bg-neutral-900">
                <div class="mb-5 flex items-center gap-3">
                    <div class="grid size-10 place-items-center rounded-xl bg-emerald-100 text-emerald-600 dark:bg-emerald-950/60 dark:text-emerald-400">
                        <Building2 class="size-5" />
                    </div>
                    <div>
                        <h2 class="font-semibold tracking-tight">Datos generales</h2>
                        <p class="text-sm text-neutral-500 dark:text-neutral-400">Información fiscal y comercial de tu negocio.</p>
                    </div>
                </div>

                <!-- pestañas: todo se guarda con el mismo botón, esté en la pestaña que esté -->
                <div class="mb-5 flex gap-1 overflow-x-auto border-b border-stone-200 dark:border-neutral-800" role="tablist" data-pestanas>
                    <button
                        v-for="t in PESTANAS" :key="t.id" type="button" role="tab" :aria-selected="pestana === t.id"
                        class="-mb-px inline-flex shrink-0 items-center gap-2 border-b-2 px-3.5 py-2.5 text-sm font-medium whitespace-nowrap transition-colors"
                        :class="pestana === t.id
                            ? 'border-emerald-600 text-emerald-700 dark:border-emerald-500 dark:text-emerald-400'
                            : 'border-transparent text-neutral-500 hover:text-neutral-800 dark:text-neutral-400 dark:hover:text-neutral-100'"
                        :data-pestana="t.id"
                        @click="pestana = t.id"
                    >
                        <component :is="t.icono" class="size-4" />
                        {{ t.nombre }}
                    </button>
                </div>

                <div v-show="pestana === 'datos'" class="grid items-start gap-6 lg:grid-cols-2" data-panel="datos">
                    <!-- primera columna: datos fiscales y comerciales -->
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label :class="claseLabel" for="ruc">RUC</label>
                            <input
                                id="ruc"
                                :value="empresa.ruc"
                                type="text"
                                disabled
                                class="h-10 w-full cursor-not-allowed rounded-xl border border-stone-200 bg-stone-100 px-3 text-sm text-neutral-500 dark:border-neutral-800 dark:bg-neutral-800 dark:text-neutral-400"
                            />
                            <p class="mt-1 text-xs text-neutral-400 dark:text-neutral-500">El RUC no se puede modificar.</p>
                        </div>
                        <div>
                            <label :class="claseLabel" for="rubro">Rubro *</label>
                            <select id="rubro" v-model="form.rubro_codigo" :class="claseInput">
                                <option v-for="r in rubros" :key="r.codigo" :value="r.codigo">{{ r.nombre }}</option>
                            </select>
                            <p v-if="form.errors.rubro_codigo" :class="claseError">{{ form.errors.rubro_codigo }}</p>
                        </div>
                        <div class="sm:col-span-2">
                            <label :class="claseLabel" for="razon_social">Razón social *</label>
                            <input id="razon_social" v-model="form.razon_social" type="text" :class="claseInput" />
                            <p v-if="form.errors.razon_social" :class="claseError">{{ form.errors.razon_social }}</p>
                        </div>
                        <div>
                            <label :class="claseLabel" for="nombre_comercial">Nombre comercial</label>
                            <input id="nombre_comercial" v-model="form.nombre_comercial" type="text" :class="claseInput" />
                        </div>
                        <div>
                            <label :class="claseLabel" for="regimen">Régimen tributario *</label>
                            <select id="regimen" v-model="form.regimen_tributario" :class="claseInput">
                                <option value="RUS">Nuevo RUS (solo boletas, sin IGV)</option>
                                <option value="RER">RER</option>
                                <option value="MYPE">MYPE Tributario</option>
                                <option value="GENERAL">Régimen General</option>
                            </select>
                        </div>
                        <div class="sm:col-span-2">
                            <label :class="claseLabel" for="cuentas_bancarias">Cuentas para el pago <span class="font-normal text-neutral-400">(opcional)</span></label>
                            <textarea
                                id="cuentas_bancarias"
                                v-model="form.cuentas_bancarias"
                                rows="3"
                                maxlength="500"
                                :class="[claseInput, 'h-auto py-2']"
                                placeholder="BCP Soles 191-1234567-0-12 · CCI 002-191-001234567012-55&#10;Yape / Plin 999 999 999"
                            />
                            <p class="mt-1 text-xs text-neutral-400 dark:text-neutral-500">Se imprimen al pie de tus cotizaciones para que el cliente sepa dónde pagar. Una cuenta por línea.</p>
                            <p v-if="form.errors.cuentas_bancarias" :class="claseError">{{ form.errors.cuentas_bancarias }}</p>
                        </div>
                        <div class="sm:col-span-2">
                            <label :class="claseLabel" for="pie_cotizacion">Texto al pie de la cotización <span class="font-normal text-neutral-400">(opcional)</span></label>
                            <textarea
                                id="pie_cotizacion"
                                v-model="form.pie_cotizacion"
                                rows="4"
                                maxlength="1000"
                                :class="[claseInput, 'h-auto py-2']"
                                placeholder="GRACIAS POR SU PREFERENCIA&#10;UNA VEZ SALIDA LA MERCADERÍA NO SE ACEPTAN CAMBIOS NI DEVOLUCIONES&#10;Sin otro particular y a la espera de sus gratas órdenes, quedamos de usted.&#10;Atentamente,"
                                data-pie-cotizacion
                            />
                            <p class="mt-1 text-xs text-neutral-400 dark:text-neutral-500">Se imprime al final de tus cotizaciones. Las líneas escritas en MAYÚSCULAS salen centradas y en negrita.</p>
                            <p v-if="form.errors.pie_cotizacion" :class="claseError">{{ form.errors.pie_cotizacion }}</p>
                        </div>
                    </div>

                    <!-- segunda columna: logo y lo que se configura en su propia pantalla -->
                    <div class="space-y-4">
                        <div>
                            <label :class="claseLabel">Logo</label>
                            <div class="flex items-center gap-4">
                                <div class="grid size-20 shrink-0 place-items-center overflow-hidden rounded-xl border border-stone-200 bg-stone-50 dark:border-neutral-800 dark:bg-neutral-950">
                                    <img v-if="vistaPrevia" :src="vistaPrevia" alt="Logo de la empresa" class="size-full object-contain" />
                                    <ImageIcon v-else class="size-7 text-neutral-300 dark:text-neutral-600" />
                                </div>
                                <div class="flex flex-col items-start gap-1.5">
                                    <div class="flex gap-2">
                                        <button
                                            type="button"
                                            class="inline-flex items-center gap-1.5 rounded-xl border border-stone-300 px-3.5 py-2 text-sm font-medium hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800"
                                            @click="inputLogo.click()"
                                        >
                                            <Upload class="size-4" />
                                            {{ vistaPrevia ? 'Cambiar logo' : 'Subir logo' }}
                                        </button>
                                        <button
                                            v-if="vistaPrevia"
                                            type="button"
                                            class="inline-flex items-center gap-1.5 rounded-xl px-3 py-2 text-sm text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-950/40"
                                            @click="quitarLogo"
                                        >
                                            <Trash2 class="size-4" />
                                            Quitar
                                        </button>
                                    </div>
                                    <p class="text-xs text-neutral-400 dark:text-neutral-500">JPG, PNG o WEBP · máximo 2 MB</p>
                                </div>
                                <input
                                    ref="inputLogo"
                                    type="file"
                                    accept="image/jpeg,image/png,image/webp"
                                    class="hidden"
                                    @change="seleccionarLogo"
                                />
                            </div>
                            <p v-if="form.errors.logo" :class="claseError">{{ form.errors.logo }}</p>
                        </div>
                        <div>
                            <Link
                                href="/empresa/facturacion-electronica"
                                class="group flex items-center gap-3 rounded-xl border border-stone-200 p-3 transition-colors hover:border-emerald-500 hover:bg-emerald-50/50 dark:border-neutral-800 dark:hover:border-emerald-600 dark:hover:bg-emerald-950/20"
                                data-ir-facturacion
                            >
                                <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-emerald-100 text-emerald-600 dark:bg-emerald-950/60 dark:text-emerald-400">
                                    <FileKey class="size-5" />
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block text-sm font-semibold">Facturación electrónica (SUNAT)</span>
                                    <span class="block text-xs text-neutral-500 dark:text-neutral-400">Clave SOL, certificado digital y guías de remisión. Se configura aparte.</span>
                                </span>
                                <span
                                    class="shrink-0 rounded-full px-2.5 py-1 text-xs font-semibold"
                                    :class="empresa.facturacion_electronica
                                        ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300'
                                        : 'bg-stone-100 text-neutral-500 dark:bg-neutral-800 dark:text-neutral-400'"
                                >
                                    {{ empresa.facturacion_electronica ? (empresa.entorno_sunat === 'produccion' ? 'Activa' : 'Activa · Beta') : 'Desactivada' }}
                                </span>
                                <ChevronRight class="size-5 shrink-0 text-neutral-400 transition-transform group-hover:translate-x-0.5 group-hover:text-emerald-600" />
                            </Link>
                        </div>
                        <div>
                            <Link
                                href="/empresa/cobros-qr"
                                class="group flex items-center gap-3 rounded-xl border border-stone-200 p-3 transition-colors hover:border-emerald-500 hover:bg-emerald-50/50 dark:border-neutral-800 dark:hover:border-emerald-600 dark:hover:bg-emerald-950/20"
                            >
                                <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-emerald-100 text-emerald-600 dark:bg-emerald-950/60 dark:text-emerald-400">
                                    <QrCode class="size-5" />
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block text-sm font-semibold">Cobros con QR · Yape y Plin</span>
                                    <span class="block text-xs text-neutral-500 dark:text-neutral-400">Sube tu QR para mostrarlo al cliente cuando cobras en el punto de venta.</span>
                                </span>
                                <ChevronRight class="size-5 shrink-0 text-neutral-400 transition-transform group-hover:translate-x-0.5 group-hover:text-emerald-600" />
                            </Link>
                        </div>
                    </div>
                </div>

                <!-- pestaña 2: módulos y opciones que se encienden según el negocio -->
                <div v-show="pestana === 'opciones'" class="grid items-start gap-4 lg:grid-cols-2" data-panel="opciones">
                        <div>
                            <Link
                                href="/empresa/api"
                                class="group flex items-center gap-3 rounded-xl border border-stone-200 p-3 transition-colors hover:border-emerald-500 hover:bg-emerald-50/50 dark:border-neutral-800 dark:hover:border-emerald-600 dark:hover:bg-emerald-950/20"
                                data-ir-api
                            >
                                <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-emerald-100 text-emerald-600 dark:bg-emerald-950/60 dark:text-emerald-400">
                                    <Plug class="size-5" />
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block text-sm font-semibold">Conexión con VentaBot · WhatsApp</span>
                                    <span class="block text-xs text-neutral-500 dark:text-neutral-400">Token para que tu bot de ventas lea tu catálogo y lo mantenga al día.</span>
                                </span>
                                <ChevronRight class="size-5 shrink-0 text-neutral-400 transition-transform group-hover:translate-x-0.5 group-hover:text-emerald-600" />
                            </Link>
                        </div>
                        <!-- módulo opcional: mezclas y preparados -->
                        <div>
                            <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-stone-200 p-3 transition-colors has-[:checked]:border-emerald-500 has-[:checked]:bg-emerald-50/50 dark:border-neutral-800 dark:has-[:checked]:border-emerald-600 dark:has-[:checked]:bg-emerald-950/20">
                                <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-emerald-100 text-emerald-600 dark:bg-emerald-950/60 dark:text-emerald-400">
                                    <FlaskConical class="size-5" />
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block text-sm font-semibold">Mezclas y preparados</span>
                                    <span class="block text-xs text-neutral-500 dark:text-neutral-400">Actívalo si combinas productos del stock para obtener otro que vendes (mezclas de fertilizantes, packs, kits). Los insumos salen del stock a su costo real y lo obtenido entra con el costo calculado, sin registrar ventas ni compras.</span>
                                </span>
                                <input v-model="form.mezclas_activo" type="checkbox" class="peer sr-only" data-mezclas-activo />
                                <span :class="[claseInterruptor, 'mt-2']" />
                            </label>
                        </div>
                        <!-- módulo opcional: productos con variantes -->
                        <div>
                            <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-stone-200 p-3 transition-colors has-[:checked]:border-emerald-500 has-[:checked]:bg-emerald-50/50 dark:border-neutral-800 dark:has-[:checked]:border-emerald-600 dark:has-[:checked]:bg-emerald-950/20">
                                <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-emerald-100 text-emerald-600 dark:bg-emerald-950/60 dark:text-emerald-400">
                                    <Shirt class="size-5" />
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block text-sm font-semibold">Variantes (tallas y colores)</span>
                                    <span class="block text-xs text-neutral-500 dark:text-neutral-400">Actívalo si vendes un mismo modelo en varias tallas, colores o capacidades (ropa, calzado, celulares). Creas el modelo una vez y el sistema arma un producto por cada combinación, cada uno con su precio, código de barras y stock.</span>
                                </span>
                                <input v-model="form.variantes_activo" type="checkbox" class="peer sr-only" data-variantes-activo />
                                <span :class="[claseInterruptor, 'mt-2']" />
                            </label>
                        </div>
                        <!-- módulo opcional: series / IMEI por unidad -->
                        <div>
                            <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-stone-200 p-3 transition-colors has-[:checked]:border-emerald-500 has-[:checked]:bg-emerald-50/50 dark:border-neutral-800 dark:has-[:checked]:border-emerald-600 dark:has-[:checked]:bg-emerald-950/20">
                                <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-emerald-100 text-emerald-600 dark:bg-emerald-950/60 dark:text-emerald-400">
                                    <ScanBarcode class="size-5" />
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block text-sm font-semibold">Series / IMEI</span>
                                    <span class="block text-xs text-neutral-500 dark:text-neutral-400">Actívalo si vendes equipos que se identifican uno por uno (celulares, laptops, electrodomésticos). Registras el IMEI o la serie de cada unidad al comprar, lo eliges al vender, sale en el comprobante y puedes buscar a quién se vendió cada equipo. Si lo apagas se ocultan el menú y la opción en productos, pero los productos que ya controlan serie la siguen pidiendo al comprar y al vender.</span>
                                </span>
                                <input v-model="form.series_activo" type="checkbox" class="peer sr-only" data-series-activo />
                                <span :class="[claseInterruptor, 'mt-2']" />
                            </label>
                        </div>
                        <!-- opción: medir de dónde vienen las ventas -->
                        <div>
                            <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-stone-200 p-3 transition-colors has-[:checked]:border-emerald-500 has-[:checked]:bg-emerald-50/50 dark:border-neutral-800 dark:has-[:checked]:border-emerald-600 dark:has-[:checked]:bg-emerald-950/20">
                                <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-emerald-100 text-emerald-600 dark:bg-emerald-950/60 dark:text-emerald-400">
                                    <Store class="size-5" />
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block text-sm font-semibold">Canal de venta (tienda u online)</span>
                                    <span class="block text-xs text-neutral-500 dark:text-neutral-400">Actívalo para indicar al cobrar si la venta fue en tienda u online, y medirlo en Reportes → Por canal. No sale en el comprobante ni va a SUNAT.</span>
                                </span>
                                <input v-model="form.canal_venta_activo" type="checkbox" class="peer sr-only" data-canal-venta-activo />
                                <span :class="[claseInterruptor, 'mt-2']" />
                            </label>
                        </div>
                        <!-- opción: cotizar y vender también en dólares -->
                        <div>
                            <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-stone-200 p-3 transition-colors has-[:checked]:border-emerald-500 has-[:checked]:bg-emerald-50/50 dark:border-neutral-800 dark:has-[:checked]:border-emerald-600 dark:has-[:checked]:bg-emerald-950/20">
                                <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-emerald-100 text-emerald-600 dark:bg-emerald-950/60 dark:text-emerald-400">
                                    <CircleDollarSign class="size-5" />
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block text-sm font-semibold">Vender en dólares</span>
                                    <span class="block text-xs text-neutral-500 dark:text-neutral-400">Actívalo si también cotizas o facturas en dólares. En Cotizaciones y en el Punto de venta aparece el selector S/ | US$, con el tipo de cambio del día. Tus precios de lista, la caja y los reportes siguen en soles.</span>
                                </span>
                                <input v-model="form.moneda_usd_activo" type="checkbox" class="peer sr-only" data-moneda-usd-activo />
                                <span :class="[claseInterruptor, 'mt-2']" />
                            </label>
                        </div>
                        <!-- opción: detracciones en facturas (la cuenta del Banco de la Nación se pide solo al activarla) -->
                        <div
                            class="rounded-xl border transition-colors"
                            :class="form.detraccion_activo
                                ? 'border-emerald-500 bg-emerald-50/50 dark:border-emerald-600 dark:bg-emerald-950/20'
                                : 'border-stone-200 dark:border-neutral-800'"
                        >
                            <label class="flex cursor-pointer items-start gap-3 p-3">
                                <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-emerald-100 text-emerald-600 dark:bg-emerald-950/60 dark:text-emerald-400">
                                    <Landmark class="size-5" />
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block text-sm font-semibold">Detracciones</span>
                                    <span class="block text-xs text-neutral-500 dark:text-neutral-400">Actívalo si facturas alquileres, servicios, construcción, arena, madera u otros sujetos a detracción. En esas facturas (de más de S/ 700) tu cliente te paga una parte a ti y el resto lo deposita en tu cuenta del Banco de la Nación. El sistema calcula cuánto es cada parte. En cada producto indicas qué tipo de detracción lleva.</span>
                                </span>
                                <input v-model="form.detraccion_activo" type="checkbox" class="peer sr-only" data-detraccion-activo />
                                <span :class="[claseInterruptor, 'mt-2']" />
                            </label>
                            <div v-if="form.detraccion_activo || form.errors.detraccion_cuenta_bn" class="px-3 pb-3 sm:pl-16">
                                <label :class="claseLabel" for="detraccion_cuenta_bn">Cuenta de detracciones (Banco de la Nación)</label>
                                <input
                                    id="detraccion_cuenta_bn"
                                    v-model="form.detraccion_cuenta_bn"
                                    type="text"
                                    inputmode="numeric"
                                    maxlength="20"
                                    autocomplete="off"
                                    placeholder="00-000-000000"
                                    :class="claseInput"
                                    data-detraccion-cuenta
                                    @input="form.clearErrors('detraccion_cuenta_bn')"
                                />
                                <p v-if="form.errors.detraccion_cuenta_bn" :class="claseError" data-detraccion-cuenta-error>{{ form.errors.detraccion_cuenta_bn }}</p>
                                <p v-else class="mt-1 text-xs text-neutral-400 dark:text-neutral-500">Solo números y guiones. Sale impresa en cada factura con detracción para que tu cliente sepa dónde depositar.</p>
                            </div>
                        </div>
                        <!-- opción: retenciones del IGV en facturas a clientes que son agentes de retención -->
                        <div>
                            <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-stone-200 p-3 transition-colors has-[:checked]:border-emerald-500 has-[:checked]:bg-emerald-50/50 dark:border-neutral-800 dark:has-[:checked]:border-emerald-600 dark:has-[:checked]:bg-emerald-950/20">
                                <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-emerald-100 text-emerald-600 dark:bg-emerald-950/60 dark:text-emerald-400">
                                    <BadgePercent class="size-5" />
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block text-sm font-semibold">Retenciones</span>
                                    <span class="block text-xs text-neutral-500 dark:text-neutral-400">Actívalo si algunos de tus clientes son agentes de retención. En las facturas de más de S/ 700 a esos clientes, te pagan el 97 % y el 3 % lo pagan a SUNAT a tu nombre. Márcalos en Clientes, al editar el cliente: casilla «Es agente de retención».</span>
                                </span>
                                <input v-model="form.retencion_activo" type="checkbox" class="peer sr-only" data-retencion-activo />
                                <span :class="[claseInterruptor, 'mt-2']" />
                            </label>
                        </div>
                        <!-- opción: base, IGV y no gravado al registrar una compra (para el Registro de compras) -->
                        <div>
                            <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-stone-200 p-3 transition-colors has-[:checked]:border-emerald-500 has-[:checked]:bg-emerald-50/50 dark:border-neutral-800 dark:has-[:checked]:border-emerald-600 dark:has-[:checked]:bg-emerald-950/20">
                                <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-emerald-100 text-emerald-600 dark:bg-emerald-950/60 dark:text-emerald-400">
                                    <Calculator class="size-5" />
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block text-sm font-semibold">Datos para el contador en compras</span>
                                    <span class="block text-xs text-neutral-500 dark:text-neutral-400">Actívalo si tu contador te pide el Registro de compras con base e IGV. Al registrar una compra, el sistema calcula la base, el IGV y lo no gravado; tú solo los revisas contra la factura. No cambia tus costos ni lo que debes.</span>
                                </span>
                                <input v-model="form.compras_contable_activo" type="checkbox" class="peer sr-only" data-compras-contable-activo />
                                <span :class="[claseInterruptor, 'mt-2']" />
                            </label>
                        </div>
                        <!-- opción: n.º de orden de compra del cliente al cotizar y al vender -->
                        <div>
                            <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-stone-200 p-3 transition-colors has-[:checked]:border-emerald-500 has-[:checked]:bg-emerald-50/50 dark:border-neutral-800 dark:has-[:checked]:border-emerald-600 dark:has-[:checked]:bg-emerald-950/20">
                                <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-emerald-100 text-emerald-600 dark:bg-emerald-950/60 dark:text-emerald-400">
                                    <ClipboardList class="size-5" />
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block text-sm font-semibold">N.º de orden de compra del cliente</span>
                                    <span class="block text-xs text-neutral-500 dark:text-neutral-400">Actívalo si tus clientes te piden poner el número de su orden de compra o de servicio en la factura. Aparece un campo para escribirlo al cotizar y al vender.</span>
                                </span>
                                <input v-model="form.orden_cliente_activo" type="checkbox" class="peer sr-only" data-orden-cliente-activo />
                                <span :class="[claseInterruptor, 'mt-2']" />
                            </label>
                        </div>
                        <!-- opción: órdenes de compra y de servicio a proveedores (quién firma se pide solo al activarla) -->
                        <div
                            class="rounded-xl border transition-colors"
                            :class="form.ordenes_compra_activo
                                ? 'border-emerald-500 bg-emerald-50/50 dark:border-emerald-600 dark:bg-emerald-950/20'
                                : 'border-stone-200 dark:border-neutral-800'"
                        >
                            <label class="flex cursor-pointer items-start gap-3 p-3">
                                <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-emerald-100 text-emerald-600 dark:bg-emerald-950/60 dark:text-emerald-400">
                                    <ClipboardCheck class="size-5" />
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block text-sm font-semibold">Órdenes de compra y de servicio</span>
                                    <span class="block text-xs text-neutral-500 dark:text-neutral-400">Actívalo si pides mercadería o servicios a tus proveedores por escrito. Emites la orden con su número (OC-2026-0001), la envías en PDF por WhatsApp o correo y, cuando llega, la conviertes en compra con un clic. En Proveedores podrás guardar su dirección y su correo.</span>
                                </span>
                                <input v-model="form.ordenes_compra_activo" type="checkbox" class="peer sr-only" data-ordenes-compra-activo />
                                <span :class="[claseInterruptor, 'mt-2']" />
                            </label>
                            <div v-if="form.ordenes_compra_activo" class="grid gap-3 px-3 pb-3 sm:grid-cols-2 sm:pl-16" data-orden-firma>
                                <div class="min-w-0">
                                    <label :class="claseLabel" for="orden_firma_nombre">Quién firma las órdenes</label>
                                    <input id="orden_firma_nombre" v-model="form.orden_firma_nombre" type="text" maxlength="120" :class="claseInput" placeholder="Ej. Juan Pérez" data-orden-firma-nombre />
                                    <p v-if="form.errors.orden_firma_nombre" :class="claseError">{{ form.errors.orden_firma_nombre }}</p>
                                </div>
                                <div class="min-w-0">
                                    <label :class="claseLabel" for="orden_firma_cargo">Cargo</label>
                                    <input id="orden_firma_cargo" v-model="form.orden_firma_cargo" type="text" maxlength="80" :class="claseInput" placeholder="Ej. Gerente general" data-orden-firma-cargo />
                                    <p v-if="form.errors.orden_firma_cargo" :class="claseError">{{ form.errors.orden_firma_cargo }}</p>
                                </div>
                                <div class="sm:col-span-2">
                                    <span :class="claseLabel">Imagen de la firma <span class="font-normal text-neutral-400">(opcional)</span></span>
                                    <div class="flex items-center gap-3">
                                        <div class="grid h-14 w-28 shrink-0 place-items-center overflow-hidden rounded-xl border border-stone-200 bg-white dark:border-neutral-800 dark:bg-neutral-950">
                                            <img v-if="vistaFirma" :src="vistaFirma" alt="Firma" class="max-h-full max-w-full object-contain" />
                                            <ImageIcon v-else class="size-6 text-neutral-300 dark:text-neutral-600" />
                                        </div>
                                        <div class="flex flex-wrap gap-2">
                                            <button type="button" class="inline-flex items-center gap-1.5 rounded-xl border border-stone-300 px-3 py-2 text-sm font-medium hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800" data-orden-firma-subir @click="inputFirma.click()">
                                                <Upload class="size-4" />
                                                {{ vistaFirma ? 'Cambiar' : 'Subir' }}
                                            </button>
                                            <button v-if="vistaFirma" type="button" class="inline-flex items-center gap-1.5 rounded-xl px-3 py-2 text-sm text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-950/40" @click="quitarFirma">
                                                <Trash2 class="size-4" />
                                                Quitar
                                            </button>
                                        </div>
                                        <input ref="inputFirma" type="file" accept="image/jpeg,image/png,image/webp" class="hidden" @change="seleccionarFirma" />
                                    </div>
                                    <p v-if="form.errors.orden_firma" :class="claseError">{{ form.errors.orden_firma }}</p>
                                    <p v-else class="mt-1 text-xs text-neutral-400 dark:text-neutral-500">Sale sobre la línea de firma del PDF. Mejor en PNG con fondo blanco o transparente · máximo 1 MB.</p>
                                </div>
                            </div>
                        </div>
                </div>

                <!-- pestaña 3: colores del menú -->
                <div v-show="pestana === 'apariencia'" class="max-w-2xl" data-panel="apariencia">
                        <div data-color-menu>
                            <label :class="claseLabel">Color del menú <span class="font-normal text-neutral-400">(opcional)</span></label>
                            <div class="flex flex-wrap items-center gap-2">
                                <button
                                    type="button"
                                    class="inline-flex h-9 items-center rounded-xl border px-3 text-sm font-medium transition-colors"
                                    :class="!form.color_menu
                                        ? 'border-emerald-600 text-emerald-700 ring-1 ring-emerald-600 dark:border-emerald-500 dark:text-emerald-400 dark:ring-emerald-500'
                                        : 'border-stone-300 hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800'"
                                    :aria-pressed="!form.color_menu"
                                    data-color-original
                                    @click="form.color_menu = null"
                                >
                                    Original
                                </button>
                                <button
                                    v-for="c in COLORES_MENU" :key="c.valor" type="button"
                                    class="size-9 rounded-xl border border-black/10 transition-transform hover:scale-110 dark:border-white/15"
                                    :class="form.color_menu?.toLowerCase() === c.valor.toLowerCase() ? 'ring-2 ring-emerald-500 ring-offset-2 ring-offset-white dark:ring-offset-neutral-900' : ''"
                                    :style="{ backgroundColor: c.valor }"
                                    :title="c.nombre" :aria-label="`Color ${c.nombre}`" :aria-pressed="form.color_menu?.toLowerCase() === c.valor.toLowerCase()"
                                    :data-color="c.valor"
                                    @click="form.color_menu = c.valor"
                                />
                                <label
                                    class="relative inline-flex h-9 cursor-pointer items-center gap-2 rounded-xl border px-3 text-sm font-medium transition-colors"
                                    :class="colorPropio
                                        ? 'border-emerald-600 ring-1 ring-emerald-600 dark:border-emerald-500 dark:ring-emerald-500'
                                        : 'border-stone-300 hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800'"
                                    title="Elegir otro color"
                                >
                                    <span class="size-4 rounded-full border border-black/10 dark:border-white/20" :style="{ background: colorPropio ? form.color_menu : 'conic-gradient(#ef4444, #eab308, #22c55e, #06b6d4, #6366f1, #ec4899, #ef4444)' }" />
                                    Otro
                                    <input type="color" class="absolute inset-0 size-full cursor-pointer opacity-0" :value="form.color_menu ?? '#0B3D91'" aria-label="Elegir otro color" data-color-propio @input="form.color_menu = $event.target.value" />
                                </label>
                            </div>
                            <div v-if="form.color_menu" class="mt-2.5 flex flex-wrap items-center gap-2" data-zona-menu>
                                <span class="text-sm text-neutral-600 dark:text-neutral-300">Aplicar en:</span>
                                <button
                                    v-for="z in ZONAS_MENU" :key="z.valor" type="button"
                                    class="inline-flex h-8 items-center rounded-lg border px-2.5 text-sm transition-colors"
                                    :class="form.color_menu_zona === z.valor
                                        ? 'border-emerald-600 font-medium text-emerald-700 ring-1 ring-emerald-600 dark:border-emerald-500 dark:text-emerald-400 dark:ring-emerald-500'
                                        : 'border-stone-300 hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800'"
                                    :aria-pressed="form.color_menu_zona === z.valor" :data-zona="z.valor"
                                    @click="form.color_menu_zona = z.valor"
                                >
                                    {{ z.nombre }}
                                </button>
                            </div>
                            <p class="mt-1.5 text-xs text-neutral-400 dark:text-neutral-500">
                                Pinta el menú izquierdo y la barra de arriba (o solo uno de los dos) para todos los usuarios de tu empresa, en modo claro y oscuro. Lo ves al instante; queda al guardar.
                            </p>
                            <p v-if="form.errors.color_menu || form.errors.color_menu_zona" :class="claseError">{{ form.errors.color_menu || form.errors.color_menu_zona }}</p>
                        </div>
                </div>

                <div class="mt-6 flex justify-end border-t border-stone-200 pt-5 dark:border-neutral-800">
                    <button
                        type="submit"
                        :disabled="form.processing"
                        class="rounded-xl bg-emerald-600 px-6 py-2.5 text-sm font-semibold text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60"
                        data-guardar-empresa
                    >
                        {{ form.processing ? 'Guardando...' : 'Guardar cambios' }}
                    </button>
                </div>
            </div>

        </form>
    </AppLayout>
</template>
