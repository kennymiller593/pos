<script setup>
import { computed, ref, watch } from 'vue'
import { useForm, usePage } from '@inertiajs/vue3'
import { Boxes, ImagePlus, LoaderCircle, Package, Plus, ScanBarcode, Sparkles, Trash2, X } from '@lucide/vue'
import { usePermisos } from '@/composables/permisos'
import { useSucursales } from '@/composables/sucursales'
import { optimizarImagenProducto } from '@/composables/imagenProducto'
import { puedeEscanear } from '@/composables/escaner'
import EscanerCamara from '@/Components/EscanerCamara.vue'
import SelectorBuscable from '@/Components/SelectorBuscable.vue'
import CorregirStock from './CorregirStock.vue'
import { etiquetaDetraccion, gruposDetraccion } from '@/utils/detraccion'
import { gananciaDePrecio, gananciaEnSoles, precioConGanancia } from '@/utils/ganancia'
import { limpiarNumero } from '@/utils/numeros'

const props = defineProps({
    abierto: { type: Boolean, default: false },
    producto: { type: Object, default: null },
    catalogos: { type: Object, required: true },
})

const emit = defineEmits(['cerrar'])

// Nuevo RUS: no discrimina IGV, sus productos van como exonerados (el servidor tambien lo fuerza)
const page = usePage()
const esRus = computed(() => page.props.auth?.user?.empresa?.regimen_tributario === 'RUS')

// al editar, los precios de las presentaciones existentes solo los cambia quien tiene productos.precios
const { puede } = usePermisos()
const preciosBloqueados = computed(() => !!props.producto && !puede('productos.precios'))
const precioBloqueado = (pres) => preciosBloqueados.value && pres.id !== null

const form = useForm({
    codigo_interno: '',
    nombre: '',
    categoria_id: '',
    marca_id: '',
    unidad_base_codigo: '',
    tipo_afectacion_codigo: '',
    permite_fraccion: false,
    controla_lote: false,
    controla_serie: false,
    controla_stock: true,
    stock_minimo: '',
    activo: true,
    imagen: null,
    imagen_eliminar: false,
    presentaciones: [],
    sucursal_id: '', // a qué sucursal entra el stock inicial (solo viendo "todas")
    detraccion_codigo: '', // '' = sin detracción (solo se usa y se envía con la opción de la empresa)
    detraccion_porcentaje: '',
    es_bolsa_plastica: false, // bolsa de plástico: suma el ICBPER al venderla (solo con la opción de la empresa)
})

// stock inicial: se escribe en cada presentación, como se compró ("2 cajas a S/ 30"), solo al crear,
// si controla stock y quien crea puede ajustar stock; con lote se carga por ajuste (ahí se pide el lote)
const { viendoTodas, accesibles } = useSucursales()
const muestraStockInicial = computed(() => !props.producto && form.controla_stock && puede('stock.ajustar'))
const stockInicialAplica = computed(() => muestraStockInicial.value && !form.controla_lote && !form.controla_serie)

// serie / IMEI por unidad: módulo opcional de la empresa (Configuración → Empresa)
const seriesActivo = computed(() => !!page.props.auth?.user?.empresa?.series_activo)

// detracción: opción de la empresa (Configuración → Empresa). Sin ella el bloque no existe y no viaja nada
// ICBPER (opción de la empresa): la casilla «Bolsa plástica» solo aparece y solo viaja con la opción activa
const icbperActivo = computed(() => !!page.props.auth?.user?.empresa?.icbper_activo)
const detraccionActiva = computed(() => !!page.props.auth?.user?.empresa?.detraccion_activo && Array.isArray(props.catalogos.detracciones))
// al elegir el tipo se propone su porcentaje habitual; se puede corregir
function elegirDetraccion() {
    const tipo = props.catalogos.detracciones?.find((d) => d.codigo === form.detraccion_codigo)
    form.detraccion_porcentaje = tipo ? Number(tipo.porcentaje) : ''
    form.clearErrors('detraccion_codigo', 'detraccion_porcentaje')
}

const factorDe = (pres) => Number(pres.factor_conversion) || 1
const tieneStockInicial = (pres) => Number(pres.stock_inicial) > 0
// lo que entra en unidades base: 2 cajas x12 = 24 unidades a S/ 2.50 c/u
const stockBaseDe = (pres) => Math.round(Number(pres.stock_inicial) * factorDe(pres) * 1000) / 1000
const costoBaseDe = (pres) => (Number(pres.precio_compra) / factorDe(pres)).toFixed(2)
// ---- costo, ganancia (% sobre el costo) y precio de venta ----
// manda lo último que se escribió: con un % puesto el precio sigue al costo; con un precio a mano, se recalcula el %
const gananciaDe = (pres) => gananciaEnSoles(pres.precio_compra, pres.precio_venta)
function recalcular(pres) {
    if (pres.ganancia_manual) {
        const precio = precioConGanancia(pres.precio_compra, pres.ganancia)
        if (precio !== null) pres.precio_venta = precio
    } else {
        pres.ganancia = gananciaDePrecio(pres.precio_compra, pres.precio_venta) ?? ''
    }
}
function cambiarGanancia(pres) {
    pres.ganancia = limpiarNumero(pres.ganancia, 2, true)
    pres.ganancia_manual = pres.ganancia !== ''
    if (pres.ganancia_manual) recalcular(pres)
}
function cambiarCosto(pres) {
    pres.precio_compra = limpiarNumero(pres.precio_compra, 6)
    recalcular(pres)
}
function cambiarPrecioVenta(pres) {
    pres.precio_venta = limpiarNumero(pres.precio_venta)
    pres.ganancia_manual = false
    recalcular(pres)
}
// "Corregir stock y costo" (lo que se registró mal): productos con stock simple, para quien ajusta stock y ve costos.
// Lote, serie y variantes se corrigen desde Stock, donde se elige qué lote o qué unidad
const puedeCorregirStock = computed(() => {
    const p = props.producto
    return !!p && p.controla_stock && !p.controla_lote && !p.controla_serie && !p.grupo_id && puede('stock.ajustar') && puede('stock.costos')
})
const corrigiendoStock = ref(false)
const correccionHecha = ref(null) // { stock, costo, sucursal } de la última corrección, para mostrarla en la tarjeta
// tras corregir, el "Último costo" de cada presentación pasa a ser el nuevo (por su equivalencia)
function stockCorregido(c) {
    correccionHecha.value = c
    for (const pres of form.presentaciones) {
        if (pres.id === null) continue
        pres.costo_unidad = Number(c.costo)
        pres.precio_compra = Number((Number(c.costo) * factorDe(pres)).toFixed(4))
        pres.ganancia = gananciaDePrecio(pres.precio_compra, pres.precio_venta) ?? ''
    }
}

// al editar, el costo es el último conocido (solo lectura: se cambia con compras) y solo lo ve quien ve costos
const muestraCosto = computed(() => !props.producto || puede('stock.costos'))
const costoFijo = (pres) => pres.costo_unidad !== null
const stockInicialTotal = computed(() =>
    stockInicialAplica.value
        ? Math.round(form.presentaciones.filter(tieneStockInicial).reduce((s, p) => s + stockBaseDe(p), 0) * 1000) / 1000
        : 0,
)
const unidadesBase = (n) => (n === 1 ? unidadBaseSingular.value : unidadBasePlural.value.toLowerCase())

// ---- código de barras con la cámara del celular ----
// la pistola lectora escribe directo en el campo; en el celular se abre la cámara
const escaneando = ref(null) // índice de la presentación que se está escaneando

function leerCodigoCamara(codigo) {
    const i = escaneando.value
    const repetida = form.presentaciones.findIndex((p, j) => j !== i && String(p.codigo_barras ?? '').trim() === codigo)
    if (repetida !== -1) {
        return { ok: false, mensaje: `Ese código (${codigo}) ya lo tiene otra presentación de este producto.` }
    }
    form.presentaciones[i].codigo_barras = codigo
    return { ok: true, mensaje: `Código leído: ${codigo}` }
}

// ---- código interno para productos sin código de fábrica ----
const generandoCodigo = ref(null) // índice de la presentación para la que se está pidiendo

async function generarCodigo(i) {
    if (generandoCodigo.value !== null) return
    generandoCodigo.value = i
    try {
        const r = await fetch('/productos/codigos-barras/generar', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-XSRF-TOKEN': decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? ''),
            },
            // que no repita uno recién generado para otra presentación de este mismo formulario
            body: JSON.stringify({ evitar: form.presentaciones.map((p) => String(p.codigo_barras ?? '').trim()).filter(Boolean) }),
        })
        if (r.ok) form.presentaciones[i].codigo_barras = (await r.json()).codigo
    } catch {
        // sin conexión: se puede escribir a mano
    } finally {
        generandoCodigo.value = null
    }
}

// ---- imagen ----
const inputImagen = ref(null)
const optimizando = ref(false)

const vistaPrevia = computed(() => {
    if (form.imagen) return URL.createObjectURL(form.imagen)
    if (props.producto?.imagen_url && !form.imagen_eliminar) return props.producto.imagen_url
    return null
})

// la foto se ajusta a 4:3 y máx. 800x600 antes de subirla, para que todas se vean parejas
async function seleccionarImagen(evento) {
    const archivo = evento.target.files?.[0]
    if (!archivo) return
    optimizando.value = true
    try {
        form.imagen = await optimizarImagenProducto(archivo)
        form.imagen_eliminar = false
        form.clearErrors('imagen')
    } finally {
        optimizando.value = false
    }
}

function quitarImagen() {
    form.imagen = null
    form.imagen_eliminar = !!props.producto?.imagen_url
    if (inputImagen.value) inputImagen.value.value = ''
}

function presentacionNueva(esDefault = false) {
    return {
        id: null,
        nombre: '',
        nombre_manual: false, // el nombre se arma solo con la unidad y el factor ("Caja x12")
        unidad_codigo: form.unidad_base_codigo || unidadPorDefecto(),
        factor_conversion: 1,
        precio_venta: '',
        precio_mayorista: '',
        cantidad_mayorista: '',
        codigo_barras: '',
        es_default: esDefault,
        stock_inicial: '',
        precio_compra: '',
        ganancia: '', // % sobre el costo: solo ayuda a poner el precio, no se guarda
        ganancia_manual: false,
        costo_unidad: null, // último costo por unidad base (solo al editar)
    }
}

// un producto nuevo arranca en "Unidad" (NIU, catalogo SUNAT); si no existiera, la primera de la lista
const unidadPorDefecto = () =>
    props.catalogos.unidades.find((u) => u.codigo === 'NIU')?.codigo ?? props.catalogos.unidades[0]?.codigo ?? ''

function cargar() {
    const p = props.producto
    form.clearErrors()
    correccionHecha.value = null
    form.codigo_interno = p?.codigo_interno ?? ''
    form.nombre = p?.nombre ?? ''
    form.categoria_id = p?.categoria_id ?? ''
    form.marca_id = p?.marca_id ?? ''
    form.unidad_base_codigo = p?.unidad_base_codigo ?? unidadPorDefecto()
    form.tipo_afectacion_codigo = p?.tipo_afectacion_codigo ?? (esRus.value ? '20' : props.catalogos.tiposAfectacion[0]?.codigo ?? '')
    form.permite_fraccion = p?.permite_fraccion ?? false
    form.controla_lote = p?.controla_lote ?? false
    form.controla_serie = p?.controla_serie ?? false
    form.controla_stock = p?.controla_stock ?? true
    form.stock_minimo = p?.stock_minimo ?? ''
    form.activo = p?.activo ?? true
    form.detraccion_codigo = p?.detraccion_codigo ? String(p.detraccion_codigo).trim() : ''
    form.detraccion_porcentaje = p?.detraccion_codigo && p?.detraccion_porcentaje != null ? Number(p.detraccion_porcentaje) : ''
    form.es_bolsa_plastica = !!p?.es_bolsa_plastica
    form.imagen = null
    form.imagen_eliminar = false
    if (inputImagen.value) inputImagen.value.value = ''
    form.sucursal_id = accesibles.value[0]?.id ?? ''
    form.presentaciones = p?.presentaciones?.length
        ? p.presentaciones.map((x) => ({
              id: x.id,
              nombre: x.nombre,
              // un nombre propio ("Six pack") se conserva y se muestra como manual
              nombre_manual: x.nombre !== nombreAuto({ unidad_codigo: x.unidad_codigo, factor_conversion: x.factor_conversion }),
              unidad_codigo: x.unidad_codigo,
              factor_conversion: Number(x.factor_conversion),
              precio_venta: Number(x.precio_venta),
              precio_mayorista: x.precio_mayorista === null ? '' : Number(x.precio_mayorista),
              cantidad_mayorista: x.cantidad_mayorista === null ? '' : Number(x.cantidad_mayorista),
              codigo_barras: x.codigo_barras ?? '',
              es_default: x.es_default,
              stock_inicial: '',
              precio_compra: !(Number(x.ultimo_costo) > 0) ? '' : Number(x.ultimo_costo),
              ganancia: gananciaDePrecio(x.ultimo_costo, x.precio_venta) ?? '',
              ganancia_manual: false,
              costo_unidad: !(Number(x.ultimo_costo) > 0) ? null : Number(x.ultimo_costo) / (Number(x.factor_conversion) || 1),
          }))
        : [presentacionNueva(true)]
    eraServicio = form.unidad_base_codigo === 'ZZ'
}

watch(() => props.abierto, (abierto) => abierto && cargar())
// serie / IMEI y lote no van juntos: al marcar serie el lote se apaga (su casilla se oculta)
watch(() => form.controla_serie, (conSerie) => { if (conSerie) form.controla_lote = false })

function agregarPresentacion() {
    form.presentaciones.push(presentacionNueva(form.presentaciones.length === 0))
}

function quitarPresentacion(indice) {
    const eraDefault = form.presentaciones[indice].es_default
    form.presentaciones.splice(indice, 1)
    if (eraDefault && form.presentaciones.length) {
        form.presentaciones[0].es_default = true
    }
}

function marcarDefault(indice) {
    form.presentaciones.forEach((p, i) => (p.es_default = i === indice))
}

// ---- nombre de la presentación: automático ("Unidad", "Caja x12"), editable solo a pedido ----
const nombreUnidad = (codigo) => props.catalogos.unidades.find((u) => u.codigo === codigo)?.nombre ?? 'Unidad'

// opciones del selector de unidades: "NIU · UNIDAD (BIENES)", buscables por código o nombre
const opcionesUnidad = computed(() => props.catalogos.unidades.map((u) => ({
    valor: u.codigo,
    texto: `${u.codigo} - ${u.descripcion_sunat ?? u.nombre.toUpperCase()}`,
    detalle: u.permite_decimales ? 'decimales' : '',
})))

function nombreAuto(pres) {
    const factor = Number(pres.factor_conversion)
    const unidad = nombreUnidad(pres.unidad_codigo)
    return factor > 0 && factor !== 1 ? `${unidad} x${Number(factor.toFixed(4))}` : unidad
}

const nombreDe = (pres) => (pres.nombre_manual ? pres.nombre : nombreAuto(pres))

// la unidad base en plural, para que el factor hable en sus términos ("Kilogramos que trae")
const pluralUnidad = (nombre) => (/[dn]$/i.test(nombre) ? `${nombre}es` : `${nombre}s`)
const unidadBasePlural = computed(() => pluralUnidad(nombreUnidad(form.unidad_base_codigo)))
const unidadBaseSingular = computed(() => nombreUnidad(form.unidad_base_codigo).toLowerCase())

// la presentación principal sigue a la unidad base (kilogramo → se vende por kilogramo),
// salvo que el usuario ya la haya cambiado a otra cosa por su cuenta
watch(() => form.unidad_base_codigo, (nueva, anterior) => {
    const principal = form.presentaciones.find((p) => p.es_default)
    if (principal && (principal.unidad_codigo === anterior || !principal.unidad_codigo)) {
        principal.unidad_codigo = nueva
    }
})

// servicio (unidad ZZ): no lleva stock, lote, serie, fracción, costo ni mayorista (sin stock el costo no tiene dónde guardarse); al elegirlo se apagan
// solos y esos campos se esconden. Solo reacciona a lo que elige el usuario, no al abrir un producto
const esServicio = computed(() => form.unidad_base_codigo === 'ZZ')
let eraServicio = false
function cambiarUnidadBase(codigo) {
    const servicio = codigo === 'ZZ'
    if (servicio === eraServicio) return
    eraServicio = servicio
    if (!servicio) {
        form.controla_stock = true
        return
    }
    form.controla_stock = false
    form.controla_lote = false
    form.controla_serie = false
    form.permite_fraccion = false
    form.stock_minimo = ''
    form.presentaciones.forEach((p) => {
        p.precio_mayorista = ''
        p.cantidad_mayorista = ''
        if (!costoFijo(p)) {
            p.precio_compra = ''
            p.ganancia = ''
            p.ganancia_manual = false
        }
    })
}
// el costo y la ganancia no aplican a un servicio
const conCosto = computed(() => muestraCosto.value && !esServicio.value)
// mayorista: oculto en servicios, salvo que un servicio ya guardado lo tenga puesto
const muestraMayorista = (pres) => !esServicio.value || pres.precio_mayorista !== '' || pres.cantidad_mayorista !== ''
// código de barras y equivalencia "1 servicio": no aportan en un servicio (el código se ve si ya tiene uno)
// servicio con una sola presentación suelta: solo se pide el precio (la tarjeta, "se vende por",
// otra presentación y "por defecto" sobran: la unidad ya dice Servicio)
const servicioSimple = computed(() => {
    const ps = form.presentaciones
    return esServicio.value && ps.length === 1 && esSuelta(ps[0]) && !ps[0].nombre_manual
})
const muestraBarras = (pres) => !esServicio.value || String(pres.codigo_barras ?? '').trim() !== ''

// si la presentación se vende en la misma unidad base es la "suelta": equivale a 1, sin preguntar
const esSuelta = (pres) => pres.unidad_codigo === form.unidad_base_codigo
watch(() => form.presentaciones.map((p) => p.unidad_codigo + '|' + form.unidad_base_codigo), () => {
    form.presentaciones.forEach((p) => { if (esSuelta(p)) p.factor_conversion = 1 })
})

// al corregir la equivalencia de una presentación con costo conocido, su costo de referencia la sigue
function cambiarFactor(pres) {
    if (!costoFijo(pres)) return
    pres.precio_compra = Number((pres.costo_unidad * factorDe(pres)).toFixed(4))
    pres.ganancia = gananciaDePrecio(pres.precio_compra, pres.precio_venta) ?? ''
    pres.ganancia_manual = false
}

// como se verá en el POS y en el ticket (la presentación "Unidad" no se agrega al nombre)
const comoSeVera = (pres) => {
    const producto = form.nombre.trim() || 'Nombre del producto'
    const nombre = nombreDe(pres).trim()
    return nombre && nombre !== 'Unidad' ? `${producto} (${nombre})` : producto
}

function editarNombre(pres) {
    pres.nombre = nombreDe(pres)
    pres.nombre_manual = true
}

function usarNombreAuto(pres) {
    pres.nombre_manual = false
    pres.nombre = ''
}

// aviso cuando el nombre manual repite el del producto (era la confusión de siempre)
const repiteNombreProducto = (pres) => {
    const producto = form.nombre.trim().toLowerCase()
    return pres.nombre_manual && producto.length > 2 && pres.nombre.trim().toLowerCase().includes(producto)
}

function enviar() {
    const transformar = ({ detraccion_codigo, detraccion_porcentaje, es_bolsa_plastica, ...data }) => ({
        ...data,
        ...(icbperActivo.value ? { es_bolsa_plastica: !!es_bolsa_plastica } : {}),
        // la detracción solo viaja con la opción de la empresa (si no, el servidor no la toca)
        ...(detraccionActiva.value
            ? {
                  detraccion_codigo: detraccion_codigo || null,
                  detraccion_porcentaje: detraccion_codigo && detraccion_porcentaje !== '' ? detraccion_porcentaje : null,
              }
            : {}),
        categoria_id: data.categoria_id || null,
        marca_id: data.marca_id || null,
        stock_minimo: data.stock_minimo === '' ? null : data.stock_minimo,
        sucursal_id: stockInicialAplica.value && viendoTodas.value ? data.sucursal_id || null : null,
        presentaciones: data.presentaciones.map(({ nombre_manual, ganancia, ganancia_manual, costo_unidad, ...p }) => ({
            ...p,
            nombre: nombreDe({ ...p, nombre_manual }),
            precio_mayorista: p.precio_mayorista === '' ? null : p.precio_mayorista,
            cantidad_mayorista: p.cantidad_mayorista === '' ? null : p.cantidad_mayorista,
            codigo_barras: p.codigo_barras || null,
            // el stock inicial solo viaja cuando aplica (lo escrito antes de marcar "lote" no cuenta)
            stock_inicial: stockInicialAplica.value && p.stock_inicial !== '' ? p.stock_inicial : null,
            precio_compra: stockInicialAplica.value && p.precio_compra !== '' ? p.precio_compra : null,
        })),
    })

    const opciones = {
        preserveScroll: true,
        onSuccess: () => emit('cerrar'),
    }

    if (props.producto) {
        // con archivos, Inertia debe enviar POST + _method para que llegue el multipart
        form.transform((data) => ({ ...transformar(data), _method: 'put' })).post(`/productos/${props.producto.id}`, opciones)
    } else {
        form.transform(transformar).post('/productos', opciones)
    }
}

const claseInput =
    'h-10 w-full rounded-xl border border-stone-300 bg-white px-3 text-sm placeholder-neutral-400 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/30 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:placeholder-neutral-500'
const claseBloqueado = 'cursor-not-allowed bg-stone-100 text-neutral-500 focus:border-stone-300 focus:ring-0 dark:bg-neutral-800 dark:text-neutral-400'
const claseLabel = 'mb-1 block text-sm font-medium'
const claseError = 'mt-1 text-xs text-red-600 dark:text-red-400'
</script>

<template>
    <Teleport to="body">
        <div v-if="abierto" class="fixed inset-0 z-50 overflow-y-auto">
            <div class="fixed inset-0 bg-neutral-950/60" @click="emit('cerrar')" />

            <div class="relative mx-auto my-8 w-full max-w-3xl px-4">
                <form
                    class="rounded-2xl border border-stone-200 bg-white text-neutral-900 shadow-xl dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-100"
                    @submit.prevent="enviar"
                >
                    <!-- Encabezado -->
                    <div class="flex items-center justify-between border-b border-stone-200 px-6 py-4 dark:border-neutral-800">
                        <h2 class="text-lg font-semibold tracking-tight">
                            {{ producto ? 'Editar producto' : 'Nuevo producto' }}
                        </h2>
                        <button
                            type="button"
                            class="rounded-lg p-1.5 text-neutral-400 hover:bg-stone-100 hover:text-neutral-700 dark:hover:bg-neutral-800 dark:hover:text-neutral-200"
                            @click="emit('cerrar')"
                        >
                            <X class="size-5" />
                        </button>
                    </div>

                    <div class="scroll-fino max-h-[70vh] overflow-y-auto px-6 py-5">
                        <!-- Imagen -->
                        <div class="mb-5 flex items-center gap-4">
                            <div class="grid aspect-[4/3] w-24 shrink-0 place-items-center overflow-hidden rounded-xl border border-stone-200 bg-stone-50 dark:border-neutral-700 dark:bg-neutral-950">
                                <LoaderCircle v-if="optimizando" class="size-6 animate-spin text-neutral-400" />
                                <img v-else-if="vistaPrevia" :src="vistaPrevia" alt="" class="size-full object-contain" />
                                <Package v-else class="size-8 text-neutral-300 dark:text-neutral-600" />
                            </div>
                            <div>
                                <div class="flex flex-wrap gap-2">
                                    <button
                                        type="button"
                                        class="inline-flex items-center gap-1.5 rounded-xl border border-stone-300 px-3 py-1.5 text-sm font-medium hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800"
                                        :disabled="optimizando"
                                        @click="inputImagen?.click()"
                                    >
                                        <ImagePlus class="size-4" />
                                        {{ optimizando ? 'Optimizando…' : vistaPrevia ? 'Cambiar imagen' : 'Subir imagen' }}
                                    </button>
                                    <button
                                        v-if="vistaPrevia"
                                        type="button"
                                        class="inline-flex items-center gap-1.5 rounded-xl px-3 py-1.5 text-sm text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-950/40"
                                        @click="quitarImagen"
                                    >
                                        <Trash2 class="size-4" />
                                        Quitar
                                    </button>
                                </div>
                                <p class="mt-1.5 text-xs text-neutral-400 dark:text-neutral-500">JPG, PNG o WEBP (opcional) · se ajusta sola para verse bien en el POS</p>
                                <p v-if="form.errors.imagen" :class="claseError">{{ form.errors.imagen }}</p>
                            </div>
                            <input ref="inputImagen" type="file" accept="image/jpeg,image/png,image/webp" class="hidden" @change="seleccionarImagen" />
                        </div>

                        <!-- Datos generales -->
                        <div class="grid gap-4 sm:grid-cols-2">
                            <div>
                                <label class="mb-1 block text-sm font-medium" for="codigo_interno">Código interno{{ producto ? ' *' : '' }}</label>
                                <input
                                    v-if="producto"
                                    id="codigo_interno"
                                    v-model="form.codigo_interno"
                                    type="text"
                                    :class="claseInput"
                                />
                                <input
                                    v-else
                                    id="codigo_interno"
                                    :value="catalogos.siguienteCodigo"
                                    type="text"
                                    readonly
                                    :class="[claseInput, 'cursor-not-allowed bg-stone-100 font-mono dark:bg-neutral-800']"
                                />
                                <p v-if="!producto" class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">Se asigna automáticamente al guardar.</p>
                                <p v-if="form.errors.codigo_interno" :class="claseError">{{ form.errors.codigo_interno }}</p>
                            </div>
                            <div>
                                <label :class="claseLabel" for="nombre">Nombre *</label>
                                <input id="nombre" v-model="form.nombre" type="text" :class="claseInput" placeholder="Coca Cola 500ml" />
                                <p v-if="form.errors.nombre" :class="claseError">{{ form.errors.nombre }}</p>
                            </div>
                            <div>
                                <label :class="claseLabel" for="categoria">Categoría</label>
                                <select id="categoria" v-model="form.categoria_id" :class="claseInput">
                                    <option value="">Sin categoría</option>
                                    <option v-for="c in catalogos.categorias" :key="c.id" :value="c.id">{{ c.nombre }}</option>
                                </select>
                            </div>
                            <div>
                                <label :class="claseLabel" for="marca">Marca</label>
                                <select id="marca" v-model="form.marca_id" :class="claseInput">
                                    <option value="">Sin marca</option>
                                    <option v-for="m in catalogos.marcas" :key="m.id" :value="m.id">{{ m.nombre }}</option>
                                </select>
                            </div>
                            <div>
                                <label :class="claseLabel" for="unidad_base">Unidad base *</label>
                                <SelectorBuscable id="unidad_base" v-model="form.unidad_base_codigo" :opciones="opcionesUnidad" :clase-input="claseInput" placeholder="Elige la unidad" @update:model-value="cambiarUnidadBase" />
                                <p v-if="esServicio" class="mt-1 text-xs text-neutral-500 dark:text-neutral-400" data-aviso-servicio>Servicio: sin stock ni costo, solo su precio de venta.</p>
                                <p v-if="form.errors.unidad_base_codigo" :class="claseError">{{ form.errors.unidad_base_codigo }}</p>
                            </div>
                            <div>
                                <label :class="claseLabel" for="afectacion">Afectación IGV *</label>
                                <select id="afectacion" v-model="form.tipo_afectacion_codigo" :class="claseInput">
                                    <option v-for="t in catalogos.tiposAfectacion" :key="t.codigo" :value="t.codigo">{{ t.nombre }}</option>
                                </select>
                                <p v-if="esRus" class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">Nuevo RUS: se vende sin IGV (exonerado).</p>
                                <p v-if="form.errors.tipo_afectacion_codigo" :class="claseError">{{ form.errors.tipo_afectacion_codigo }}</p>
                            </div>
                            <div v-if="!esServicio">
                                <label :class="claseLabel" for="stock_minimo">Stock mínimo</label>
                                <input id="stock_minimo" v-model="form.stock_minimo" type="number" step="0.001" min="0" :class="claseInput" placeholder="0" />
                            </div>
                            <div class="flex flex-wrap items-end gap-x-5 gap-y-2 pb-1">
                                <label v-if="!esServicio" class="flex items-center gap-2 text-sm">
                                    <input v-model="form.controla_stock" type="checkbox" class="size-4 rounded accent-emerald-600" />
                                    Controla stock
                                </label>
                                <!-- con serie / IMEI no hay lote: cada unidad ya va identificada -->
                                <label v-if="!esServicio && !(seriesActivo && form.controla_serie)" class="flex items-center gap-2 text-sm">
                                    <input v-model="form.controla_lote" type="checkbox" class="size-4 rounded accent-emerald-600" />
                                    Controla lote
                                </label>
                                <label v-if="seriesActivo && !esServicio" class="flex items-center gap-2 text-sm">
                                    <input v-model="form.controla_serie" type="checkbox" class="size-4 rounded accent-emerald-600" data-controla-serie />
                                    Controla serie / IMEI
                                </label>
                                <label v-if="!esServicio" class="flex items-center gap-2 text-sm">
                                    <input v-model="form.permite_fraccion" type="checkbox" class="size-4 rounded accent-emerald-600" />
                                    Permite fracción
                                </label>
                                <label class="flex items-center gap-2 text-sm">
                                    <input v-model="form.activo" type="checkbox" class="size-4 rounded accent-emerald-600" />
                                    Activo
                                </label>
                                <label v-if="icbperActivo && !esServicio" class="flex items-center gap-2 text-sm" data-bolsa-plastica>
                                    <input v-model="form.es_bolsa_plastica" type="checkbox" class="size-4 rounded accent-emerald-600" />
                                    Bolsa plástica (ICBPER)
                                </label>
                            </div>
                            <p v-if="icbperActivo && form.es_bolsa_plastica && !esServicio" class="mt-2 text-xs text-neutral-500 dark:text-neutral-400">
                                Al venderla, cada bolsa suma S/ 0.50 de ICBPER al total, aparte de su precio.
                            </p>
                        </div>

                        <!-- Corregir stock y costo (producto ya creado y registrado mal) -->
                        <div
                            v-if="puedeCorregirStock && !esServicio"
                            class="mt-5 flex flex-wrap items-center gap-3 rounded-xl border border-stone-200 bg-stone-50 px-4 py-3 dark:border-neutral-800 dark:bg-neutral-950"
                            data-tarjeta-corregir-stock
                        >
                            <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-white text-emerald-600 ring-1 ring-stone-200 dark:bg-neutral-900 dark:ring-neutral-800"><Boxes class="size-5" /></span>
                            <div class="min-w-[12rem] flex-1">
                                <p class="text-sm font-medium">Stock y costo</p>
                                <p v-if="correccionHecha" class="text-xs text-emerald-700 dark:text-emerald-400" data-corregir-hecho>
                                    Corregido: {{ Number(correccionHecha.stock).toLocaleString('es-PE', { maximumFractionDigits: 3 }) }} en stock a S/ {{ Number(correccionHecha.costo).toFixed(2) }} c/u{{ correccionHecha.sucursal ? ` · ${correccionHecha.sucursal}` : '' }}
                                </p>
                                <p v-else class="text-xs text-neutral-500 dark:text-neutral-400">¿Lo registraste mal? Pon la cantidad real y su costo.</p>
                            </div>
                            <button
                                type="button"
                                class="w-full rounded-xl border border-stone-300 bg-white px-3 py-2 text-sm font-medium hover:bg-stone-100 sm:w-auto dark:border-neutral-700 dark:bg-neutral-900 dark:hover:bg-neutral-800"
                                data-abrir-corregir-stock
                                @click="corrigiendoStock = true"
                            >
                                Corregir stock y costo
                            </button>
                        </div>

                        <!-- Presentaciones -->
                        <div class="mt-6">
                            <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <h3 class="text-sm font-semibold tracking-tight">{{ servicioSimple ? 'Precio del servicio' : '¿Cómo se vende? · Presentaciones y precios' }}</h3>
                                    <p v-if="!servicioSimple" class="text-xs text-neutral-500 dark:text-neutral-400">
                                        <template v-if="seriesActivo && form.controla_serie">Cada equipo se vende por unidad, con su serie / IMEI.</template>
                                        <template v-else>La primera es la unidad suelta. Si también vendes por caja, paquete o saco, agrégala como otra presentación.</template>
                                    </p>
                                </div>
                                <!-- con serie / IMEI cada presentación es una unidad: no hay cajas ni packs -->
                                <button
                                    v-if="!(seriesActivo && form.controla_serie) && !servicioSimple"
                                    type="button"
                                    class="inline-flex items-center gap-1.5 rounded-lg px-2.5 py-1.5 text-sm font-medium text-emerald-700 hover:bg-emerald-50 dark:text-emerald-400 dark:hover:bg-emerald-950/40"
                                    @click="agregarPresentacion"
                                >
                                    <Plus class="size-4" />
                                    Otra presentación (caja, pack…)
                                </button>
                            </div>
                            <p v-if="preciosBloqueados" class="mb-1 text-xs text-amber-700 dark:text-amber-400">
                                Solo un administrador puede cambiar precios.
                            </p>
                            <p v-if="muestraStockInicial && form.controla_lote" class="mb-1 text-xs text-neutral-500 dark:text-neutral-400" data-nota-lote>
                                Como controla lote, el stock inicial se carga después con un <strong>ajuste de stock</strong>, donde indicas el lote y su vencimiento.
                            </p>
                            <p v-if="seriesActivo && form.controla_serie" class="mb-1 text-xs text-neutral-500 dark:text-neutral-400" data-nota-serie>
                                Como controla serie / IMEI, cada unidad entra con su número: el stock se carga con una <strong>compra</strong> o un <strong>ajuste de stock</strong>. Se vende por unidades enteras, sin lote ni cajas.<template v-if="producto && !producto.controla_serie"> Si ya tiene stock, esas unidades quedan «sin serie» y las registras después en <strong>Stock → Registrar sus series</strong>.</template>
                            </p>
                            <p v-if="form.errors.controla_serie" :class="claseError" data-error-controla-serie>{{ form.errors.controla_serie }}</p>
                            <p v-if="form.errors.presentaciones" :class="claseError">{{ form.errors.presentaciones }}</p>

                            <div
                                v-for="(pres, i) in form.presentaciones"
                                :key="pres.id ?? `nueva-${i}`"
                                :class="servicioSimple ? 'mt-1' : 'mt-3 rounded-xl border border-stone-200 p-4 dark:border-neutral-800'"
                                :data-servicio-simple="servicioSimple || null"
                            >
                                <!-- nombre: se arma solo con la unidad y el factor; editable solo si lo piden -->
                                <div v-if="!servicioSimple" class="mb-3 flex flex-wrap items-start justify-between gap-2">
                                    <div class="min-w-0">
                                        <p class="font-semibold">
                                            {{ nombreDe(pres) || 'Presentación' }}
                                            <span v-if="pres.es_default" class="ml-1 rounded-full bg-emerald-100 px-2 py-0.5 text-[11px] font-semibold text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300">principal</span>
                                        </p>
                                        <p class="text-xs text-neutral-500 dark:text-neutral-400">
                                            En el POS y el ticket: <span class="font-medium text-neutral-700 dark:text-neutral-200">{{ comoSeVera(pres) }}</span>
                                        </p>
                                    </div>
                                    <button
                                        v-if="!pres.nombre_manual"
                                        type="button"
                                        class="text-xs font-medium text-neutral-500 underline underline-offset-2 hover:text-neutral-800 dark:text-neutral-400 dark:hover:text-neutral-100"
                                        @click="editarNombre(pres)"
                                    >
                                        Cambiar nombre
                                    </button>
                                </div>
                                <div v-if="pres.nombre_manual" class="mb-3">
                                    <label :class="claseLabel">Nombre de la presentación</label>
                                    <div class="flex gap-2">
                                        <input v-model="pres.nombre" type="text" :class="claseInput" placeholder="Ej. Six pack, Display x24" />
                                        <button
                                            type="button"
                                            class="shrink-0 rounded-xl border border-stone-300 px-3 text-xs font-medium hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800"
                                            @click="usarNombreAuto(pres)"
                                        >
                                            Automático
                                        </button>
                                    </div>
                                    <p v-if="repiteNombreProducto(pres)" class="mt-1 text-xs text-amber-700 dark:text-amber-400">
                                        Parece el nombre del producto. Aquí va cómo se vende: Unidad, Caja x12, Paquete x6…
                                    </p>
                                    <p v-if="form.errors[`presentaciones.${i}.nombre`]" :class="claseError">{{ form.errors[`presentaciones.${i}.nombre`] }}</p>
                                </div>
                                <p v-else-if="form.errors[`presentaciones.${i}.nombre`]" :class="[claseError, 'mb-3']">{{ form.errors[`presentaciones.${i}.nombre`] }}</p>

                                <div v-if="!servicioSimple" class="grid gap-3 sm:grid-cols-2">
                                    <div>
                                        <label :class="claseLabel">Se vende por *</label>
                                        <SelectorBuscable v-model="pres.unidad_codigo" :opciones="opcionesUnidad" :clase-input="claseInput" placeholder="Elige la unidad" />
                                    </div>
                                    <div v-if="!(esServicio && esSuelta(pres))">
                                        <label :class="claseLabel">Equivalencia *</label>
                                        <div v-if="esSuelta(pres)" class="flex h-10 items-center rounded-xl bg-stone-50 px-3 text-sm text-neutral-600 dark:bg-neutral-800 dark:text-neutral-300">
                                            Unidad suelta · 1 {{ unidadBaseSingular }}
                                        </div>
                                        <!-- un solo campo con el texto adentro: "1 saco = [50] kilogramos" (cabe en la columna) -->
                                        <div
                                            class="flex h-10 w-full min-w-0 items-center gap-1 rounded-xl border border-stone-300 bg-white px-2.5 text-sm focus-within:border-emerald-500 focus-within:ring-2 focus-within:ring-emerald-400/30 dark:border-neutral-700 dark:bg-neutral-950"
                                            v-else
                                        >
                                            <span class="shrink-0 text-xs text-neutral-500 dark:text-neutral-400">1 {{ nombreUnidad(pres.unidad_codigo).toLowerCase() }} =</span>
                                            <input
                                                v-model="pres.factor_conversion"
                                                @input="cambiarFactor(pres)"
                                                type="number"
                                                step="0.0001"
                                                min="0"
                                                class="w-full min-w-0 flex-1 bg-transparent text-center font-medium focus:outline-none"
                                            />
                                            <span class="min-w-0 shrink truncate text-xs text-neutral-500 dark:text-neutral-400">{{ unidadBasePlural.toLowerCase() }}</span>
                                        </div>
                                        <p v-if="!esSuelta(pres)" class="mt-1 text-[11px] text-neutral-400 dark:text-neutral-500">
                                            No es el stock: es cuántos {{ unidadBasePlural.toLowerCase() }} tiene cada {{ nombreUnidad(pres.unidad_codigo).toLowerCase() }}. El stock entra por compras{{ stockInicialAplica ? ' o como stock inicial, aquí abajo' : '' }}.
                                        </p>
                                        <p v-if="form.errors[`presentaciones.${i}.factor_conversion`]" :class="claseError">{{ form.errors[`presentaciones.${i}.factor_conversion`] }}</p>
                                    </div>
                                </div>

                                <!-- Costo → ganancia → precio de venta: se escribe el % o el precio y el otro se calcula -->
                                <div class="mt-3 grid grid-cols-2 gap-3" :class="stockInicialAplica && conCosto ? 'sm:grid-cols-4' : 'sm:grid-cols-3'" :data-precios="i">
                                    <div v-if="conCosto">
                                        <label :class="claseLabel" :for="`precio_compra_${i}`">{{ costoFijo(pres) ? 'Último costo' : 'Precio compra' }}</label>
                                        <div class="relative">
                                            <span class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-sm text-neutral-400">S/</span>
                                            <input
                                                :id="`precio_compra_${i}`"
                                                v-model="pres.precio_compra"
                                                type="text"
                                                inputmode="decimal"
                                                autocomplete="off"
                                                :readonly="costoFijo(pres)"
                                                :class="[claseInput, 'pl-9 tabular-nums', costoFijo(pres) && claseBloqueado]"
                                                placeholder="Opcional"
                                                :data-precio-compra="i"
                                                @input="cambiarCosto(pres)"
                                            />
                                        </div>
                                        <p v-if="form.errors[`presentaciones.${i}.precio_compra`]" :class="claseError">{{ form.errors[`presentaciones.${i}.precio_compra`] }}</p>
                                    </div>
                                    <div v-if="conCosto">
                                        <label :class="claseLabel" :for="`ganancia_${i}`">Ganancia</label>
                                        <div class="relative">
                                            <input
                                                :id="`ganancia_${i}`"
                                                v-model="pres.ganancia"
                                                type="text"
                                                inputmode="decimal"
                                                autocomplete="off"
                                                :readonly="precioBloqueado(pres)"
                                                :class="[claseInput, 'pr-9 tabular-nums', precioBloqueado(pres) && claseBloqueado]"
                                                placeholder="Ej. 25"
                                                :data-ganancia-pct="i"
                                                @input="cambiarGanancia(pres)"
                                            />
                                            <span class="pointer-events-none absolute inset-y-0 right-3 flex items-center text-sm text-neutral-400">%</span>
                                        </div>
                                    </div>
                                    <div :class="!stockInicialAplica && (conCosto ? 'col-span-2 sm:col-span-1' : 'col-span-2')">
                                        <label :class="claseLabel" :for="`precio_venta_${i}`">Precio venta *</label>
                                        <div class="relative">
                                            <span class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-sm text-neutral-400">S/</span>
                                            <input
                                                :id="`precio_venta_${i}`"
                                                v-model="pres.precio_venta"
                                                type="text"
                                                inputmode="decimal"
                                                autocomplete="off"
                                                :readonly="precioBloqueado(pres)"
                                                :class="[claseInput, 'pl-9 font-semibold tabular-nums', precioBloqueado(pres) && claseBloqueado]"
                                                placeholder="0.00"
                                                :data-precio-venta="i"
                                                @input="cambiarPrecioVenta(pres)"
                                            />
                                        </div>
                                        <p v-if="form.errors[`presentaciones.${i}.precio_venta`]" :class="claseError">{{ form.errors[`presentaciones.${i}.precio_venta`] }}</p>
                                    </div>
                                    <!-- solo al crear; entra con el precio de compra de esta misma fila -->
                                    <div v-if="stockInicialAplica" :data-stock-inicial="i">
                                        <label :class="claseLabel" :for="`stock_inicial_${i}`">Stock inicial</label>
                                        <input
                                            :id="`stock_inicial_${i}`"
                                            v-model="pres.stock_inicial"
                                            type="text"
                                            :inputmode="form.permite_fraccion || !esSuelta(pres) ? 'decimal' : 'numeric'"
                                            autocomplete="off"
                                            :class="[claseInput, 'tabular-nums']"
                                            placeholder="Ej. 10"
                                            :data-stock-inicial-cantidad="i"
                                            @input="pres.stock_inicial = limpiarNumero(pres.stock_inicial, 3)"
                                        />
                                        <p v-if="tieneStockInicial(pres) && !esSuelta(pres)" class="mt-1 text-[11px] text-neutral-400 dark:text-neutral-500" :data-equivalencia-stock="i">
                                            Entran {{ stockBaseDe(pres) }} {{ unidadesBase(stockBaseDe(pres)) }}<template v-if="Number(pres.precio_compra) > 0"> a S/ {{ costoBaseDe(pres) }} c/u</template>.
                                        </p>
                                        <p v-if="form.errors[`presentaciones.${i}.stock_inicial`]" :class="claseError">{{ form.errors[`presentaciones.${i}.stock_inicial`] }}</p>
                                    </div>
                                </div>
                                <p
                                    v-if="conCosto && Number(pres.precio_compra) > 0 && gananciaDe(pres) !== null"
                                    class="mt-1.5 text-xs"
                                    :class="gananciaDe(pres) < 0 ? 'text-amber-700 dark:text-amber-400' : 'text-emerald-700 dark:text-emerald-400'"
                                    :data-ganancia="i"
                                >
                                    <template v-if="gananciaDe(pres) < 0">Vendes por debajo del costo: pierdes S/ {{ Math.abs(gananciaDe(pres)).toFixed(2) }} por {{ nombreDe(pres).toLowerCase() || 'unidad' }}.</template>
                                    <template v-else>Ganas S/ {{ gananciaDe(pres).toFixed(2) }} por {{ nombreDe(pres).toLowerCase() || 'unidad' }}.</template>
                                </p>
                                <p v-else-if="conCosto && pres.ganancia_manual" class="mt-1.5 text-xs text-amber-700 dark:text-amber-400" :data-falta-costo="i">
                                    Escribe el precio de compra para calcular el precio de venta.
                                </p>
                                <p v-else-if="conCosto && !precioBloqueado(pres)" class="mt-1.5 text-xs text-neutral-500 dark:text-neutral-400">
                                    Escribe cuánto quieres ganar y el precio de venta se calcula solo. También puedes poner el precio directo.
                                </p>
                                <p v-if="stockInicialAplica" class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">
                                    Stock inicial: lo que ya tienes de este producto; entra al inventario con su precio de compra.
                                </p>

                                <div v-if="muestraMayorista(pres) || muestraBarras(pres)" class="mt-3 grid gap-3" :class="muestraMayorista(pres) ? 'sm:grid-cols-3' : 'sm:grid-cols-1'">
                                    <div v-if="muestraMayorista(pres)">
                                        <label :class="claseLabel">Precio mayorista (S/)</label>
                                        <input
                                            v-model="pres.precio_mayorista"
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            :readonly="precioBloqueado(pres)"
                                            :class="[claseInput, precioBloqueado(pres) && claseBloqueado]"
                                            placeholder="Opcional"
                                        />
                                        <p v-if="form.errors[`presentaciones.${i}.precio_mayorista`]" :class="claseError">{{ form.errors[`presentaciones.${i}.precio_mayorista`] }}</p>
                                    </div>
                                    <div v-if="muestraMayorista(pres)">
                                        <label :class="claseLabel">Mayorista desde (cant.)</label>
                                        <input
                                            v-model="pres.cantidad_mayorista"
                                            type="number"
                                            step="1"
                                            min="1"
                                            :class="claseInput"
                                            placeholder="Ej. 12"
                                        />
                                        <p class="mt-1 text-[11px] text-neutral-400 dark:text-neutral-500">
                                            Con esa cantidad o más, el POS cobra el precio mayorista solo.
                                        </p>
                                        <p v-if="form.errors[`presentaciones.${i}.cantidad_mayorista`]" :class="claseError">{{ form.errors[`presentaciones.${i}.cantidad_mayorista`] }}</p>
                                    </div>
                                    <div v-if="muestraBarras(pres)">
                                        <label :class="claseLabel">Código de barras</label>
                                        <div class="relative">
                                            <!-- Enter no guarda: las pistolas lectoras lo envían al terminar de leer -->
                                            <input
                                                v-model="pres.codigo_barras"
                                                type="text"
                                                autocomplete="off"
                                                :class="[claseInput, puedeEscanear && 'pr-11']"
                                                :placeholder="puedeEscanear ? 'Escanea o escribe' : 'Escanea con el lector o escribe'"
                                                @keydown.enter.prevent
                                            />
                                            <button
                                                v-if="puedeEscanear"
                                                type="button"
                                                class="absolute inset-y-0 right-0 grid w-11 place-items-center rounded-r-xl text-emerald-700 hover:bg-emerald-50 dark:text-emerald-400 dark:hover:bg-emerald-950/40"
                                                aria-label="Escanear código de barras con la cámara"
                                                @click="escaneando = i"
                                            >
                                                <ScanBarcode class="size-5" />
                                            </button>
                                        </div>
                                        <button
                                            v-if="!String(pres.codigo_barras ?? '').trim()"
                                            type="button"
                                            class="mt-1 inline-flex items-center gap-1 text-xs font-medium text-emerald-700 hover:underline disabled:opacity-60 dark:text-emerald-400"
                                            :disabled="generandoCodigo !== null"
                                            @click="generarCodigo(i)"
                                        >
                                            <LoaderCircle v-if="generandoCodigo === i" class="size-3.5 animate-spin" />
                                            <Sparkles v-else class="size-3.5" />
                                            ¿No tiene código? Generar uno
                                        </button>
                                    </div>
                                </div>
                                <div v-if="!servicioSimple" class="mt-3 flex items-center justify-between">
                                    <label class="flex items-center gap-2 text-sm">
                                        <input
                                            type="radio"
                                            name="presentacion_default"
                                            :checked="pres.es_default"
                                            class="size-4 accent-emerald-600"
                                            @change="marcarDefault(i)"
                                        />
                                        Presentación por defecto
                                    </label>
                                    <button
                                        v-if="form.presentaciones.length > 1"
                                        type="button"
                                        class="inline-flex items-center gap-1.5 rounded-lg px-2.5 py-1.5 text-sm text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-950/40"
                                        @click="quitarPresentacion(i)"
                                    >
                                        <Trash2 class="size-4" />
                                        Quitar
                                    </button>
                                </div>
                            </div>
                        </div>

                        <!-- resumen del stock inicial y a qué sucursal entra (solo cuando escribió alguno) -->
                        <div
                            v-if="stockInicialTotal > 0"
                            class="mt-3 flex flex-wrap items-center justify-between gap-x-4 gap-y-2 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900 dark:border-emerald-900/50 dark:bg-emerald-950/30 dark:text-emerald-100"
                            data-resumen-stock
                        >
                            <p>Al guardar entran <strong>{{ stockInicialTotal }} {{ unidadesBase(stockInicialTotal) }}</strong> al inventario.</p>
                            <label v-if="viendoTodas" class="flex items-center gap-2">
                                Entra a
                                <select v-model="form.sucursal_id" class="h-9 rounded-xl border border-stone-300 bg-white px-2 text-sm text-neutral-900 focus:border-emerald-500 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:text-neutral-100" data-sucursal-inicial>
                                    <option v-for="s in accesibles" :key="s.id" :value="s.id">{{ s.nombre }}</option>
                                </select>
                            </label>
                        </div>

                        <!-- Detracción: solo con la opción de la empresa. Va al final: casi ningún producto la lleva -->
                        <div v-if="detraccionActiva" class="mt-6 border-t border-stone-200 pt-5 dark:border-neutral-800" data-detraccion-bloque>
                            <h3 class="text-sm font-semibold tracking-tight">Detracción</h3>
                            <p class="text-xs text-neutral-500 dark:text-neutral-400">
                                Déjalo en «Sin detracción» salvo que tu contador te haya dicho que este producto o servicio la lleva (alquileres, servicios, construcción, arena, madera…). Si la lleva, en facturas de más de S/ 700 el cliente deposita ese porcentaje en tu cuenta del Banco de la Nación y a ti te paga el resto.
                            </p>
                            <div class="mt-3 grid gap-4 sm:grid-cols-3">
                                <div :class="form.detraccion_codigo ? 'sm:col-span-2' : 'sm:col-span-3'">
                                    <label :class="claseLabel" for="detraccion_codigo">Tipo de detracción</label>
                                    <select id="detraccion_codigo" v-model="form.detraccion_codigo" :class="claseInput" data-detraccion-codigo @change="elegirDetraccion">
                                        <option value="">Sin detracción</option>
                                        <optgroup v-for="g in gruposDetraccion(catalogos.detracciones)" :key="g.nombre" :label="g.nombre">
                                            <option v-for="d in g.opciones" :key="d.codigo" :value="d.codigo">{{ etiquetaDetraccion(d) }}</option>
                                        </optgroup>
                                    </select>
                                    <p v-if="form.errors.detraccion_codigo" :class="claseError">{{ form.errors.detraccion_codigo }}</p>
                                </div>
                                <div v-if="form.detraccion_codigo">
                                    <label :class="claseLabel" for="detraccion_porcentaje">Porcentaje</label>
                                    <div class="relative">
                                        <input
                                            id="detraccion_porcentaje"
                                            v-model="form.detraccion_porcentaje"
                                            type="number"
                                            step="0.01"
                                            min="0.01"
                                            max="100"
                                            inputmode="decimal"
                                            :class="[claseInput, 'pr-9']"
                                            data-detraccion-porcentaje
                                        />
                                        <span class="pointer-events-none absolute inset-y-0 right-3 flex items-center text-sm text-neutral-400">%</span>
                                    </div>
                                    <p v-if="form.errors.detraccion_porcentaje" :class="claseError">{{ form.errors.detraccion_porcentaje }}</p>
                                    <p v-else class="mt-1 text-xs text-neutral-500 dark:text-neutral-400" data-detraccion-porcentaje-ayuda>Es el habitual de este tipo. Cámbialo solo si tu contador te lo indica.</p>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Pie -->
                    <div class="flex justify-end gap-2 border-t border-stone-200 px-6 py-4 dark:border-neutral-800">
                        <button
                            type="button"
                            class="rounded-xl border border-stone-300 px-4 py-2 text-sm font-medium hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800"
                            @click="emit('cerrar')"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="form.processing || optimizando"
                            class="rounded-xl bg-emerald-600 px-5 py-2 text-sm font-semibold text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60"
                        >
                            {{ form.processing ? 'Guardando...' : 'Guardar' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
        <EscanerCamara
            v-if="puedeEscanear"
            :abierto="abierto && escaneando !== null"
            :al-leer="leerCodigoCamara"
            una-lectura
            titulo="Escanear código de barras"
            @cerrar="escaneando = null"
        />
    </Teleport>
    <CorregirStock v-if="puedeCorregirStock" :abierto="corrigiendoStock" :producto="producto" @cerrar="corrigiendoStock = false" @corregido="stockCorregido" />
</template>
