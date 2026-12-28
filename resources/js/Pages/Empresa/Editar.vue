<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { Link, useForm } from '@inertiajs/vue3'
import { BadgePercent, Building2, Calculator, ChevronRight, CircleDollarSign, ClipboardCheck, ClipboardList, ExternalLink, FileKey, FileText, FlaskConical, ImageIcon, Landmark, Palette, PencilLine, Plug, QrCode, ScanBarcode, Shirt, ShoppingBag, SlidersHorizontal, Store, Tag, Trash2, Upload } from '@lucide/vue'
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
    // diseño del PDF de boletas y facturas (pestaña "Comprobante PDF")
    pdf_config: {
        plantilla: props.empresa.pdf_config?.plantilla ?? 'clasica',
        color: props.empresa.pdf_config?.color ?? null,
        lema: props.empresa.pdf_config?.lema ?? '',
        telefono: props.empresa.pdf_config?.telefono ?? '',
        correo: props.empresa.pdf_config?.correo ?? '',
        mostrar_codigo: !!props.empresa.pdf_config?.mostrar_codigo,
        pie: props.empresa.pdf_config?.pie ?? '',
        tamano: props.empresa.pdf_config?.tamano ?? 100,
        margen_superior: props.empresa.pdf_config?.margen_superior ?? 12,
        margen_lateral: props.empresa.pdf_config?.margen_lateral ?? 14,
        descripcion_mayusculas: !!props.empresa.pdf_config?.descripcion_mayusculas,
        borde: props.empresa.pdf_config?.borde ?? 'fino',
        reportes: !!props.empresa.pdf_config?.reportes,
    },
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
    // dato adicional de la venta con nombre propio ("Placa", "Mesa"…)
    dato_extra_activo: !!props.empresa.dato_extra_activo,
    descripcion_venta_activo: !!props.empresa.descripcion_venta_activo,
    icbper_activo: !!props.empresa.icbper_activo,
    dato_extra_nombre: props.empresa.dato_extra_nombre ?? '',
    // órdenes de compra y de servicio a proveedores: el interruptor y quién las firma (la imagen es opcional)
    ordenes_compra_activo: !!props.empresa.ordenes_compra_activo,
    orden_firma_nombre: props.empresa.orden_firma_nombre ?? '',
    orden_firma_cargo: props.empresa.orden_firma_cargo ?? '',
    orden_firma: null,
    orden_firma_eliminar: false,
})

const inputLogo = ref(null)

// la pantalla va en pestañas; un solo "Guardar cambios" guarda todas
const PESTANAS = [
    { id: 'datos', nombre: 'Datos de la empresa', icono: Building2 },
    { id: 'opciones', nombre: 'Módulos y opciones', icono: SlidersHorizontal },
    { id: 'apariencia', nombre: 'Colores', icono: Palette },
    { id: 'pdf', nombre: 'Comprobante PDF', icono: FileText },
]
const pestana = ref('datos')
// si al guardar hay un error en otra pestaña, se abre esa para que se vea
const CAMPOS_PESTANA = {
    opciones: ['dato_extra_nombre', 'dato_extra_activo', 'detraccion_cuenta_bn', 'detraccion_activo', 'orden_firma', 'orden_firma_nombre', 'orden_firma_cargo', 'ordenes_compra_activo'],
    apariencia: ['color_menu', 'color_menu_zona'],
}
const pestanaDe = (campo) =>
    campo.startsWith('pdf_config') ? 'pdf' : (Object.keys(CAMPOS_PESTANA).find((id) => CAMPOS_PESTANA[id].includes(campo)) ?? 'datos')
function abrirPestanaConError(errores) {
    const conError = Object.keys(errores).map(pestanaDe)
    if (!conError.length || conError.includes(pestana.value)) return
    pestana.value = PESTANAS.map((t) => t.id).find((id) => conError.includes(id))
}

// el color elegido se ve en vivo en el menú; si se sale sin guardar, vuelve el guardado
watch(() => form.color_menu, (color) => (previaColorMenu.value = color ?? null))
watch(() => form.color_menu_zona, (zona) => (previaZonaMenu.value = zona))
onBeforeUnmount(() => {
    previaColorMenu.value = undefined
    previaZonaMenu.value = undefined
})
const colorPropio = computed(() => !!form.color_menu && !COLORES_MENU.some((c) => c.valor.toLowerCase() === form.color_menu.toLowerCase()))

// ---- pestaña "Comprobante PDF": diseño de boletas y facturas, con un ejemplo que cambia mientras se elige ----
const PLANTILLAS_PDF = [
    { valor: 'clasica', nombre: 'Clásico', ayuda: 'Limpio, con el logo arriba.' },
    { valor: 'recuadros', nombre: 'Recuadros', ayuda: 'Todo en recuadros con borde.' },
]
// tamaño de letra en % del de siempre: se escribe o se cambia de 5 en 5 con − y +
const TAMANO_PDF = { minimo: 80, maximo: 150, paso: 5 }
const ajustarTamanoPdf = (valor) => {
    const numero = Math.round(Number(valor))
    form.pdf_config.tamano = Number.isFinite(numero) && numero > 0 ? Math.min(TAMANO_PDF.maximo, Math.max(TAMANO_PDF.minimo, numero)) : 100
}
const BORDES_PDF = [
    { valor: 'fino', nombre: 'Fino' },
    { valor: 'medio', nombre: 'Medio' },
    { valor: 'grueso', nombre: 'Grueso' },
]
// márgenes de la hoja en milímetros (los de siempre: 12 arriba y 14 a los lados)
const MARGEN_PDF = { minimo: 3, maximo: 25 }
const MARGENES_PDF = [
    { campo: 'margen_superior', nombre: 'Margen de arriba', siempre: 12 },
    { campo: 'margen_lateral', nombre: 'Margen de los lados', siempre: 14 },
]
const ajustarMargenPdf = (campo, valor, siempre) => {
    const numero = Math.round(Number(valor))
    form.pdf_config[campo] = Number.isFinite(numero) && String(valor).trim() !== '' ? Math.min(MARGEN_PDF.maximo, Math.max(MARGEN_PDF.minimo, numero)) : siempre
}
const colorPdfPropio = computed(() => !!form.pdf_config.color && !COLORES_MENU.some((c) => c.valor.toLowerCase() === form.pdf_config.color.toLowerCase()))
const consultaPrevia = () => {
    const consulta = new URLSearchParams()
    for (const [campo, valor] of Object.entries(form.pdf_config)) {
        if (typeof valor === 'boolean') valor && consulta.set(campo, '1')
        else if (typeof valor === 'number') consulta.set(campo, String(valor))
        else if (valor !== null && String(valor).trim() !== '') consulta.set(campo, String(valor).trim())
    }
    return consulta.toString()
}
// la hoja A4 del PDF mide 991 px de ancho (así reparte wkhtmltopdf); el ejemplo se dibuja a ese ancho y se
// encoge hasta entrar en la pantalla, así se ve igual que el PDF en la PC y en el celular
const ANCHO_HOJA = 991
const ALTO_HOJA = 840
const urlPrevia = ref('')
const cajaPrevia = ref(null)
const escalaPrevia = ref(0)
const cargandoPrevia = ref(false)
let esperaPrevia = null
let observadorPrevia = null
let cuadroPrevia = null
function refrescarPrevia() {
    const url = `/empresa/comprobante-previa?${consultaPrevia()}`
    if (url === urlPrevia.value) return
    cargandoPrevia.value = true
    urlPrevia.value = url
}
// el ejemplo se pide recién al abrir la pestaña, y al escribir espera a que se termine la palabra
watch(pestana, (id) => id === 'pdf' && refrescarPrevia())
// mientras se guarda no se pide el ejemplo: una petición en medio se llevaría el aviso de "guardado" o los errores
watch(() => form.pdf_config, () => {
    clearTimeout(esperaPrevia)
    esperaPrevia = setTimeout(() => !form.processing && refrescarPrevia(), 450)
}, { deep: true })
onMounted(() => {
    // la escala se aplica en el siguiente cuadro: cambiarla dentro del aviso de tamaño hace que el navegador se queje
    observadorPrevia = new ResizeObserver(([caja]) => {
        const ancho = caja.contentRect.width
        cancelAnimationFrame(cuadroPrevia)
        cuadroPrevia = requestAnimationFrame(() => (escalaPrevia.value = ancho / ANCHO_HOJA))
    })
    if (cajaPrevia.value) observadorPrevia.observe(cajaPrevia.value)
})
onBeforeUnmount(() => {
    clearTimeout(esperaPrevia)
    cancelAnimationFrame(cuadroPrevia)
    observadorPrevia?.disconnect()
})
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
    clearTimeout(esperaPrevia)
    form.transform((data) => ({
        ...data,
        nombre_comercial: data.nombre_comercial || null,
        cuentas_bancarias: data.cuentas_bancarias.trim() || null,
        pie_cotizacion: data.pie_cotizacion.trim() || null,
        detraccion_cuenta_bn: (data.detraccion_cuenta_bn ?? '').trim() || null,
        pdf_config: {
            ...data.pdf_config,
            lema: data.pdf_config.lema.trim() || null,
            telefono: data.pdf_config.telefono.trim() || null,
            correo: data.pdf_config.correo.trim() || null,
            pie: data.pdf_config.pie.trim() || null,
        },
    })).post('/empresa', {
        preserveScroll: true,
        onError: abrirPestanaConError,
        // el ejemplo que quedó sin pedir mientras se guardaba
        onFinish: () => pestana.value === 'pdf' && refrescarPrevia(),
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
                        <!-- opción: dato adicional de la venta, con el nombre que elige la empresa (se pide al activarla) -->
                        <div
                            class="rounded-xl border transition-colors"
                            :class="form.dato_extra_activo ? 'border-emerald-500 bg-emerald-50/50 dark:border-emerald-600 dark:bg-emerald-950/20' : 'border-stone-200 dark:border-neutral-800'"
                            data-dato-extra
                        >
                            <label class="flex cursor-pointer items-start gap-3 p-3">
                                <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-emerald-100 text-emerald-600 dark:bg-emerald-950/60 dark:text-emerald-400">
                                    <Tag class="size-5" />
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block text-sm font-semibold">Dato adicional en la venta</span>
                                    <span class="block text-xs text-neutral-500 dark:text-neutral-400">Un dato propio de tu negocio que a veces te piden en el comprobante: la placa del vehículo, la mesa, el paciente… Tú le pones el nombre; al cobrar aparece un campo para escribirlo y sale impreso en el ticket y en el PDF.</span>
                                </span>
                                <input v-model="form.dato_extra_activo" type="checkbox" class="peer sr-only" data-dato-extra-activo />
                                <span :class="[claseInterruptor, 'mt-2']" />
                            </label>
                            <div v-if="form.dato_extra_activo" class="border-t border-emerald-200 p-3 dark:border-emerald-900/60">
                                <label :class="claseLabel" for="dato_extra_nombre">¿Cómo se llama el dato?</label>
                                <input id="dato_extra_nombre" v-model="form.dato_extra_nombre" type="text" maxlength="30" :class="[claseInput, 'max-w-xs']" placeholder="Ej.: Placa" data-dato-extra-nombre />
                                <p v-if="form.errors.dato_extra_nombre" :class="claseError">{{ form.errors.dato_extra_nombre }}</p>
                                <p v-else class="mt-1 text-xs text-neutral-400 dark:text-neutral-500">Así lo verá el cajero y así saldrá impreso: "Placa: ABC-123".</p>
                            </div>
                        </div>
                        <!-- opción: editar la descripción de una línea al vender -->
                        <div>
                            <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-stone-200 p-3 transition-colors has-[:checked]:border-emerald-500 has-[:checked]:bg-emerald-50/50 dark:border-neutral-800 dark:has-[:checked]:border-emerald-600 dark:has-[:checked]:bg-emerald-950/20">
                                <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-emerald-100 text-emerald-600 dark:bg-emerald-950/60 dark:text-emerald-400">
                                    <PencilLine class="size-5" />
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block text-sm font-semibold">Editar la descripción al vender</span>
                                    <span class="block text-xs text-neutral-500 dark:text-neutral-400">Para negocios que venden servicios o trabajos a medida. En el carrito aparece un lápiz en cada producto: el cajero cambia el nombre y el precio solo para esa venta ("SERVICIO" pasa a "SERVICIO DE ESCAPE") y así sale en el ticket, en el PDF y en SUNAT. Tu lista de productos no cambia, salvo que marque "Guardar también en el producto".</span>
                                </span>
                                <input v-model="form.descripcion_venta_activo" type="checkbox" class="peer sr-only" data-descripcion-venta-activo />
                                <span :class="[claseInterruptor, 'mt-2']" />
                            </label>
                        </div>
                        <!-- opción: ICBPER, el impuesto a las bolsas de plástico -->
                        <div>
                            <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-stone-200 p-3 transition-colors has-[:checked]:border-emerald-500 has-[:checked]:bg-emerald-50/50 dark:border-neutral-800 dark:has-[:checked]:border-emerald-600 dark:has-[:checked]:bg-emerald-950/20">
                                <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-emerald-100 text-emerald-600 dark:bg-emerald-950/60 dark:text-emerald-400">
                                    <ShoppingBag class="size-5" />
                                </span>
                                <span class="min-w-0 flex-1">
                                    <span class="block text-sm font-semibold">Bolsas de plástico (ICBPER)</span>
                                    <span class="block text-xs text-neutral-500 dark:text-neutral-400">Para negocios que entregan bolsas plásticas. Marca el producto «bolsa» en su ficha y, al venderla, cada bolsa suma S/ 0.50 de impuesto al total. Sale en el ticket y se informa a SUNAT.</span>
                                </span>
                                <input v-model="form.icbper_activo" type="checkbox" class="peer sr-only" data-icbper-activo />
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

                <!-- pestaña 4: diseño del PDF de boletas y facturas, con su ejemplo al lado -->
                <div v-show="pestana === 'pdf'" class="grid grid-cols-1 items-start gap-6 lg:grid-cols-[minmax(0,24rem)_minmax(0,1fr)]" data-panel="pdf">
                    <div class="min-w-0 space-y-5">
                        <p class="text-sm text-neutral-500 dark:text-neutral-400">
                            Así salen tus boletas, facturas, notas de venta y notas de crédito en hoja A4 y A5. Tus cotizaciones y órdenes de compra o servicio en A4 usan este mismo diseño. El ticket no cambia.
                        </p>

                        <div data-pdf-plantilla>
                            <span :class="claseLabel">Diseño</span>
                            <div class="grid grid-cols-2 gap-3">
                                <button
                                    v-for="p in PLANTILLAS_PDF" :key="p.valor" type="button"
                                    class="rounded-xl border p-3 text-left transition-colors"
                                    :class="form.pdf_config.plantilla === p.valor
                                        ? 'border-emerald-600 bg-emerald-50/50 ring-1 ring-emerald-600 dark:border-emerald-500 dark:bg-emerald-950/20 dark:ring-emerald-500'
                                        : 'border-stone-300 hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800'"
                                    :aria-pressed="form.pdf_config.plantilla === p.valor" :data-plantilla="p.valor"
                                    @click="form.pdf_config.plantilla = p.valor"
                                >
                                    <!-- miniatura del diseño -->
                                    <span class="mb-2.5 block rounded-lg bg-white p-2 ring-1 ring-stone-200 dark:ring-neutral-700" aria-hidden="true">
                                        <span v-if="p.valor === 'clasica'" class="block space-y-1.5">
                                            <span class="flex items-start justify-between gap-2">
                                                <span class="block space-y-1">
                                                    <span class="block size-3 rounded-full bg-stone-300" />
                                                    <span class="block h-1 w-12 rounded-full bg-stone-400" />
                                                    <span class="block h-1 w-9 rounded-full bg-stone-200" />
                                                </span>
                                                <span class="block w-11 space-y-0.5 rounded-sm border border-stone-500 p-0.5">
                                                    <span class="block h-0.5 rounded-full bg-stone-300" />
                                                    <span class="block h-1.5 rounded-[2px] bg-stone-600" />
                                                    <span class="block h-0.5 rounded-full bg-stone-300" />
                                                </span>
                                            </span>
                                            <span class="block h-3 rounded-sm border border-stone-200" />
                                            <span class="block h-1.5 rounded-[2px] bg-stone-200" />
                                            <span class="block h-1 rounded-full bg-stone-100" />
                                            <span class="block h-1 rounded-full bg-stone-100" />
                                        </span>
                                        <span v-else class="block space-y-1.5">
                                            <span class="flex items-stretch gap-1">
                                                <span class="flex flex-1 items-center gap-1 rounded-[4px] border border-stone-500 p-1">
                                                    <span class="block size-3 shrink-0 rounded-full bg-stone-300" />
                                                    <span class="block flex-1 space-y-1">
                                                        <span class="block h-1 rounded-full bg-stone-400" />
                                                        <span class="block h-1 w-2/3 rounded-full bg-stone-200" />
                                                    </span>
                                                </span>
                                                <span class="block w-10 space-y-1 rounded-[4px] border border-stone-500 p-1">
                                                    <span class="block h-1 rounded-full bg-stone-400" />
                                                    <span class="block h-1 rounded-full bg-stone-400" />
                                                </span>
                                            </span>
                                            <span class="block h-3 rounded-[4px] border border-stone-500 bg-stone-100" />
                                            <span class="block h-1.5 border border-stone-500 bg-stone-100" />
                                            <span class="block h-1.5 border border-t-0 border-stone-500" />
                                        </span>
                                    </span>
                                    <span class="block text-sm font-semibold">{{ p.nombre }}</span>
                                    <span class="block text-xs text-neutral-500 dark:text-neutral-400">{{ p.ayuda }}</span>
                                </button>
                            </div>
                        </div>

                        <div data-pdf-color>
                            <span :class="claseLabel">Color <span class="font-normal text-neutral-400">(opcional)</span></span>
                            <div class="flex flex-wrap items-center gap-2">
                                <button
                                    type="button"
                                    class="inline-flex h-9 items-center rounded-xl border px-3 text-sm font-medium transition-colors"
                                    :class="!form.pdf_config.color
                                        ? 'border-emerald-600 text-emerald-700 ring-1 ring-emerald-600 dark:border-emerald-500 dark:text-emerald-400 dark:ring-emerald-500'
                                        : 'border-stone-300 hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800'"
                                    :aria-pressed="!form.pdf_config.color" data-pdf-color-original
                                    @click="form.pdf_config.color = null"
                                >
                                    Negro
                                </button>
                                <button
                                    v-for="c in COLORES_MENU.filter((c) => c.nombre !== 'Negro')" :key="c.valor" type="button"
                                    class="size-9 rounded-xl border border-black/10 transition-transform hover:scale-110 dark:border-white/15"
                                    :class="form.pdf_config.color?.toLowerCase() === c.valor.toLowerCase() ? 'ring-2 ring-emerald-500 ring-offset-2 ring-offset-white dark:ring-offset-neutral-900' : ''"
                                    :style="{ backgroundColor: c.valor }"
                                    :title="c.nombre" :aria-label="`Color ${c.nombre}`" :aria-pressed="form.pdf_config.color?.toLowerCase() === c.valor.toLowerCase()"
                                    :data-pdf-color-valor="c.valor"
                                    @click="form.pdf_config.color = c.valor"
                                />
                                <label
                                    class="relative inline-flex h-9 cursor-pointer items-center gap-2 rounded-xl border px-3 text-sm font-medium transition-colors"
                                    :class="colorPdfPropio
                                        ? 'border-emerald-600 ring-1 ring-emerald-600 dark:border-emerald-500 dark:ring-emerald-500'
                                        : 'border-stone-300 hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800'"
                                    title="Elegir otro color"
                                >
                                    <span class="size-4 rounded-full border border-black/10 dark:border-white/20" :style="{ background: colorPdfPropio ? form.pdf_config.color : 'conic-gradient(#ef4444, #eab308, #22c55e, #06b6d4, #6366f1, #ec4899, #ef4444)' }" />
                                    Otro
                                    <input type="color" class="absolute inset-0 size-full cursor-pointer opacity-0" :value="form.pdf_config.color ?? '#0B3D91'" aria-label="Elegir otro color" @input="form.pdf_config.color = $event.target.value" />
                                </label>
                            </div>
                            <p v-if="form.errors['pdf_config.color']" :class="claseError">{{ form.errors['pdf_config.color'] }}</p>
                            <p v-else class="mt-1.5 text-xs text-neutral-400 dark:text-neutral-500">Pinta el recuadro del número, los títulos de la tabla y el total.</p>
                        </div>

                        <div data-pdf-tamano>
                            <label :class="claseLabel" for="pdf_tamano">Tamaño de letra</label>
                            <div class="flex flex-wrap items-center gap-3">
                                <div class="inline-flex h-10 items-stretch overflow-hidden rounded-xl border border-stone-300 bg-white dark:border-neutral-700 dark:bg-neutral-950">
                                    <button
                                        type="button" class="grid w-10 place-items-center text-lg font-medium hover:bg-stone-100 disabled:cursor-not-allowed disabled:opacity-40 dark:hover:bg-neutral-800"
                                        :disabled="form.pdf_config.tamano <= TAMANO_PDF.minimo" aria-label="Letra más chica" data-pdf-tamano-menos
                                        @click="ajustarTamanoPdf(Number(form.pdf_config.tamano) - TAMANO_PDF.paso)"
                                    >−</button>
                                    <div class="flex items-center border-x border-stone-300 px-2 dark:border-neutral-700">
                                        <input
                                            id="pdf_tamano" :value="form.pdf_config.tamano" type="number" inputmode="numeric"
                                            :min="TAMANO_PDF.minimo" :max="TAMANO_PDF.maximo" :step="TAMANO_PDF.paso"
                                            class="w-12 [appearance:textfield] border-0 bg-transparent p-0 text-center text-sm font-semibold tabular-nums focus:ring-0 focus:outline-none [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none"
                                            data-pdf-tamano-valor
                                            @change="ajustarTamanoPdf($event.target.value); $event.target.value = form.pdf_config.tamano"
                                        />
                                        <span class="text-sm text-neutral-500">%</span>
                                    </div>
                                    <button
                                        type="button" class="grid w-10 place-items-center text-lg font-medium hover:bg-stone-100 disabled:cursor-not-allowed disabled:opacity-40 dark:hover:bg-neutral-800"
                                        :disabled="form.pdf_config.tamano >= TAMANO_PDF.maximo" aria-label="Letra más grande" data-pdf-tamano-mas
                                        @click="ajustarTamanoPdf(Number(form.pdf_config.tamano) + TAMANO_PDF.paso)"
                                    >+</button>
                                </div>
                                <button
                                    v-if="form.pdf_config.tamano !== 100" type="button"
                                    class="text-sm font-medium text-emerald-700 hover:underline dark:text-emerald-400" data-pdf-tamano-normal
                                    @click="form.pdf_config.tamano = 100"
                                >
                                    Volver a 100 %
                                </button>
                            </div>
                            <p v-if="form.errors['pdf_config.tamano']" :class="claseError">{{ form.errors['pdf_config.tamano'] }}</p>
                            <p v-else class="mt-1.5 text-xs text-neutral-400 dark:text-neutral-500">100 % es el tamaño de siempre. De {{ TAMANO_PDF.minimo }} a {{ TAMANO_PDF.maximo }} %.</p>
                        </div>

                        <div data-pdf-borde>
                            <span :class="claseLabel">Grosor de los bordes</span>
                            <div class="grid grid-cols-3 gap-2">
                                <button
                                    v-for="b in BORDES_PDF" :key="b.valor" type="button"
                                    class="inline-flex h-10 items-center justify-center rounded-xl border px-2 text-sm font-medium transition-colors"
                                    :class="form.pdf_config.borde === b.valor
                                        ? 'border-emerald-600 text-emerald-700 ring-1 ring-emerald-600 dark:border-emerald-500 dark:text-emerald-400 dark:ring-emerald-500'
                                        : 'border-stone-300 hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800'"
                                    :aria-pressed="form.pdf_config.borde === b.valor" :data-pdf-borde-valor="b.valor"
                                    @click="form.pdf_config.borde = b.valor"
                                >
                                    {{ b.nombre }}
                                </button>
                            </div>
                            <p class="mt-1.5 text-xs text-neutral-400 dark:text-neutral-500">De los recuadros y de la tabla de productos.</p>
                        </div>

                        <div class="grid grid-cols-2 gap-4" data-pdf-margenes>
                            <div v-for="m in MARGENES_PDF" :key="m.campo">
                                <label :class="claseLabel" :for="`pdf_${m.campo}`">{{ m.nombre }}</label>
                                <div class="inline-flex h-10 items-stretch overflow-hidden rounded-xl border border-stone-300 bg-white dark:border-neutral-700 dark:bg-neutral-950">
                                    <button
                                        type="button" class="grid w-9 place-items-center text-lg font-medium hover:bg-stone-100 disabled:cursor-not-allowed disabled:opacity-40 dark:hover:bg-neutral-800"
                                        :disabled="form.pdf_config[m.campo] <= MARGEN_PDF.minimo" :aria-label="`${m.nombre}: menos`" :data-pdf-margen-menos="m.campo"
                                        @click="ajustarMargenPdf(m.campo, Number(form.pdf_config[m.campo]) - 1, m.siempre)"
                                    >−</button>
                                    <div class="flex items-center border-x border-stone-300 px-2 dark:border-neutral-700">
                                        <input
                                            :id="`pdf_${m.campo}`" :value="form.pdf_config[m.campo]" type="number" inputmode="numeric" :min="MARGEN_PDF.minimo" :max="MARGEN_PDF.maximo"
                                            class="w-8 [appearance:textfield] border-0 bg-transparent p-0 text-center text-sm font-semibold tabular-nums focus:ring-0 focus:outline-none [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none"
                                            :data-pdf-margen="m.campo"
                                            @change="ajustarMargenPdf(m.campo, $event.target.value, m.siempre); $event.target.value = form.pdf_config[m.campo]"
                                        />
                                        <span class="text-sm text-neutral-500">mm</span>
                                    </div>
                                    <button
                                        type="button" class="grid w-9 place-items-center text-lg font-medium hover:bg-stone-100 disabled:cursor-not-allowed disabled:opacity-40 dark:hover:bg-neutral-800"
                                        :disabled="form.pdf_config[m.campo] >= MARGEN_PDF.maximo" :aria-label="`${m.nombre}: más`" :data-pdf-margen-mas="m.campo"
                                        @click="ajustarMargenPdf(m.campo, Number(form.pdf_config[m.campo]) + 1, m.siempre)"
                                    >+</button>
                                </div>
                                <p v-if="form.errors[`pdf_config.${m.campo}`]" :class="claseError">{{ form.errors[`pdf_config.${m.campo}`] }}</p>
                            </div>
                            <p class="col-span-2 -mt-2 text-xs text-neutral-400 dark:text-neutral-500">Espacio en blanco al borde de la hoja. Los de siempre: 12 y 14 mm.</p>
                        </div>

                        <div>
                            <label :class="claseLabel" for="pdf_lema">Frase bajo el nombre <span class="font-normal text-neutral-400">(opcional)</span></label>
                            <input id="pdf_lema" v-model="form.pdf_config.lema" type="text" maxlength="160" :class="claseInput" placeholder="Ej.: Venta de aceites, filtros y lubricantes" data-pdf-lema />
                            <p v-if="form.errors['pdf_config.lema']" :class="claseError">{{ form.errors['pdf_config.lema'] }}</p>
                        </div>

                        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-1 xl:grid-cols-2">
                            <div>
                                <label :class="claseLabel" for="pdf_telefono">Teléfono <span class="font-normal text-neutral-400">(opcional)</span></label>
                                <input id="pdf_telefono" v-model="form.pdf_config.telefono" type="text" inputmode="tel" maxlength="60" :class="claseInput" placeholder="999 605 013" data-pdf-telefono />
                                <p v-if="form.errors['pdf_config.telefono']" :class="claseError">{{ form.errors['pdf_config.telefono'] }}</p>
                            </div>
                            <div>
                                <label :class="claseLabel" for="pdf_correo">Correo <span class="font-normal text-neutral-400">(opcional)</span></label>
                                <input id="pdf_correo" v-model="form.pdf_config.correo" type="text" inputmode="email" autocapitalize="off" maxlength="120" :class="claseInput" placeholder="ventas@tunegocio.pe" data-pdf-correo />
                                <p v-if="form.errors['pdf_config.correo']" :class="claseError">{{ form.errors['pdf_config.correo'] }}</p>
                            </div>
                        </div>

                        <label class="flex cursor-pointer items-center gap-3 rounded-xl border border-stone-200 p-3 transition-colors has-[:checked]:border-emerald-500 has-[:checked]:bg-emerald-50/50 dark:border-neutral-800 dark:has-[:checked]:border-emerald-600 dark:has-[:checked]:bg-emerald-950/20">
                            <span class="min-w-0 flex-1">
                                <span class="block text-sm font-semibold">Mostrar el código del producto</span>
                                <span class="block text-xs text-neutral-500 dark:text-neutral-400">Agrega la columna "Código" a la tabla.</span>
                            </span>
                            <input v-model="form.pdf_config.mostrar_codigo" type="checkbox" class="peer sr-only" data-pdf-codigo />
                            <span :class="claseInterruptor" />
                        </label>

                        <label class="flex cursor-pointer items-center gap-3 rounded-xl border border-stone-200 p-3 transition-colors has-[:checked]:border-emerald-500 has-[:checked]:bg-emerald-50/50 dark:border-neutral-800 dark:has-[:checked]:border-emerald-600 dark:has-[:checked]:bg-emerald-950/20">
                            <span class="min-w-0 flex-1">
                                <span class="block text-sm font-semibold">Nombre del producto en MAYÚSCULAS</span>
                                <span class="block text-xs text-neutral-500 dark:text-neutral-400">La descripción de cada producto sale toda en mayúsculas.</span>
                            </span>
                            <input v-model="form.pdf_config.descripcion_mayusculas" type="checkbox" class="peer sr-only" data-pdf-mayusculas />
                            <span :class="claseInterruptor" />
                        </label>

                        <div>
                            <label :class="claseLabel" for="pdf_pie">Texto al pie <span class="font-normal text-neutral-400">(opcional)</span></label>
                            <textarea
                                id="pdf_pie" v-model="form.pdf_config.pie" rows="3" maxlength="500"
                                class="w-full rounded-xl border border-stone-300 bg-white px-3 py-2 text-sm placeholder-neutral-400 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/30 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:placeholder-neutral-500"
                                placeholder="Ej.: Gracias por su preferencia." data-pdf-pie
                            />
                            <p v-if="form.errors['pdf_config.pie']" :class="claseError">{{ form.errors['pdf_config.pie'] }}</p>
                            <p v-else class="mt-1 text-xs text-neutral-400 dark:text-neutral-500">Sale centrado al final del comprobante: agradecimiento, garantía, horario…</p>
                        </div>

                        <label class="flex cursor-pointer items-center gap-3 rounded-xl border border-stone-200 p-3 transition-colors has-[:checked]:border-emerald-500 has-[:checked]:bg-emerald-50/50 dark:border-neutral-800 dark:has-[:checked]:border-emerald-600 dark:has-[:checked]:bg-emerald-950/20">
                            <span class="min-w-0 flex-1">
                                <span class="block text-sm font-semibold">Usar también en los reportes</span>
                                <span class="block text-xs text-neutral-500 dark:text-neutral-400">Los reportes en PDF salen con tu logo, este color y este tamaño de letra.</span>
                            </span>
                            <input v-model="form.pdf_config.reportes" type="checkbox" class="peer sr-only" data-pdf-reportes />
                            <span :class="claseInterruptor" />
                        </label>
                    </div>

                    <!-- ejemplo: una factura inventada con el diseño elegido; cambia sola, sin guardar -->
                    <div class="min-w-0 lg:sticky lg:top-4" data-pdf-previa>
                        <div class="mb-2 flex items-center justify-between gap-3">
                            <span class="text-sm font-medium">
                                Vista previa
                                <span v-if="cargandoPrevia" class="ml-1 text-xs font-normal text-neutral-400">actualizando…</span>
                            </span>
                            <a
                                :href="`/empresa/comprobante-previa?${consultaPrevia()}&pdf=1`" target="_blank" rel="noopener"
                                class="inline-flex items-center gap-1.5 rounded-xl border border-stone-300 px-3 py-1.5 text-sm font-medium hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800"
                                data-pdf-abrir
                            >
                                <ExternalLink class="size-4" />
                                Abrir en PDF
                            </a>
                        </div>
                        <div
                            ref="cajaPrevia"
                            class="overflow-hidden rounded-xl border border-stone-200 bg-white shadow-sm dark:border-neutral-700"
                            :style="{ height: `${Math.round(ALTO_HOJA * escalaPrevia)}px` }"
                        >
                            <iframe
                                v-if="urlPrevia" :src="urlPrevia" title="Ejemplo del comprobante" tabindex="-1"
                                class="pointer-events-none origin-top-left border-0 bg-white"
                                :style="{ width: `${ANCHO_HOJA}px`, height: `${ALTO_HOJA}px`, transform: `scale(${escalaPrevia})` }"
                                @load="cargandoPrevia = false"
                            />
                        </div>
                        <p class="mt-2 text-xs text-neutral-400 dark:text-neutral-500">
                            Es un ejemplo con datos inventados. El logo, el nombre y la razón social salen de "Datos de la empresa"; la dirección, de tu sucursal. Los cambios quedan al guardar.
                        </p>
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
