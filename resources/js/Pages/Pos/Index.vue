<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { Link, router, useForm, usePage } from '@inertiajs/vue3'
import { StorageSerializers, useIntersectionObserver, useMediaQuery, useResizeObserver, useStorage } from '@vueuse/core'
import {
    BadgePercent,
    Check,
    PencilLine,
    Banknote,
    CheckCircle2,
    ClipboardList,
    FileText,
    ChevronLeft,
    ChevronRight,
    CircleHelp,
    CreditCard,
    ExternalLink,
    History,
    Landmark,
    Layers,
    LoaderCircle,
    LockOpen,
    Mail,
    MessageCircle,
    Minus,
    Package,
    Plus,
    Printer,
    Search,
    ShoppingCart,
    Smartphone,
    Split,
    Tag,
    RotateCcw,
    ScanBarcode,
    Star,
    Trash2,
    Volume2,
    VolumeX,
    X,
} from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import { useBuscadorRemoto } from '@/composables/buscadorRemoto'
import EscanerCamara from '@/Components/EscanerCamara.vue'
import { useConfirmar } from '@/composables/confirmar'
import { puedeEscanear } from '@/composables/escaner'
import { usePermisos } from '@/composables/permisos'
import PanelBilletera from '@/Components/Pos/PanelBilletera.vue'
import SelectorCliente from '@/Components/Pos/SelectorCliente.vue'
import { limpiarNumero } from '@/utils/numeros'
import { fechaLocal } from '@/utils/fechas'
import ElegirSeries from '@/Components/Pos/ElegirSeries.vue'
import SeriesDeLinea from '@/Components/Pos/SeriesDeLinea.vue'
import SelectorVariante from '@/Components/Pos/SelectorVariante.vue'
import { agruparPorModelo, coincidePalabras, normalizar } from '@/utils/variantes'
import HistorialProducto from '@/Components/Productos/HistorialProducto.vue'
import { useImpresion } from '@/composables/impresion'
import { useSonido } from '@/composables/sonido'
import { ayudaDocumento, esSinDocumento } from '@/composables/documentoIdentidad'
import { enSoles, formatoMoneda } from '@/utils/moneda'
import { etiquetaDetraccion, gruposDetraccion } from '@/utils/detraccion'

const props = defineProps({
    apertura: { type: Object, default: null },
    productos: { type: Array, default: () => [] },
    categorias: { type: Array, default: () => [] },
    mediosPago: { type: Array, default: () => [] },
    // QR de cobro por billetera: { yape: { qr_url, numero, titular } | null, plin: ... }
    cobrosQr: { type: Object, default: () => ({}) },
    tiposDocumento: { type: Array, default: () => [] },
    facturacionElectronica: { type: Boolean, default: false },
    // /pos?cotizacion={id}: cotización aceptada por el cliente, lista para cargar en el carrito
    cotizacion: { type: Object, default: null },
    // /pos?pedido={id}: pedido abierto que se entrega (precios fijados, cliente y adelanto ya recibido)
    pedido: { type: Object, default: null },
    // programa de puntos: { soles_por_punto, valor, minimo_canje }, o null si la empresa no lo usa
    puntos: { type: Object, default: null },
    // variantes (tallas y colores): modelos de los productos con `grupo_id` [{ id, nombre, atributos }]; vacío si no hay
    modelos: { type: Array, default: () => [] },
    // vender en dólares (opción de la empresa): selector S/ | US$, tipo de cambio de hoy (null = hay que escribirlo)
    // y medios de pago en dólares
    monedaUsd: { type: Boolean, default: false },
    tipoCambio: { type: Number, default: null },
    mediosPagoUsd: { type: Array, default: () => [] },
    // detracciones en facturas (opción de la empresa): { activo: false } o { activo, cuenta, catalogo, puedeAjustar }
    detraccion: { type: Object, default: () => ({ activo: false }) },
    // retenciones del IGV en facturas a agentes de retención (opción de la empresa): { activo: false } o
    // { activo, porcentaje, minimo, puedeAjustar }
    retencion: { type: Object, default: () => ({ activo: false }) },
    // n.º de orden de compra del cliente (opción de la empresa): muestra el campo al cobrar
    ordenCliente: { type: Boolean, default: false },
    // dato adicional de la venta (opción de la empresa): su nombre ("Placa"), o null si no la usa
    datoExtra: { type: String, default: null },
    // opción de la empresa: cada línea del carrito tiene un lápiz para cambiar su descripción en esa venta
    descripcionVenta: { type: Boolean, default: false },
    // ICBPER (opción de la empresa): soles por cada bolsa de plástico vendida; 0 = sin la opción
    icbper: { type: Number, default: 0 },
})

const page = usePage()
const usaCanalVenta = computed(() => !!page.props.auth?.user?.empresa?.canal_venta_activo)
// el Nuevo RUS solo emite boletas (nunca facturas)
const esRus = computed(() => page.props.auth?.user?.empresa?.regimen_tributario === 'RUS')
const { puede } = usePermisos()
const { modo: modoImpresion, imprimirTicket } = useImpresion()
// pitido al agregar un producto al carrito (se puede silenciar)
const { activo: sonidoActivo, pitido } = useSonido()
const ayudaImpresion = ref(false)
const soles = (n) => `S/ ${Number(n ?? 0).toFixed(2)}`

// ================= catálogo =================
const buscar = ref('')
const categoriaActiva = ref(null)

const productosFiltrados = computed(() => {
    const texto = buscar.value.trim().toLowerCase()
    // solo para variantes de un modelo: "polo rojo m" encuentra "Polo básico M Rojo" (palabras en cualquier orden)
    const palabras = texto && modelosPos.value.size ? normalizar(texto).split(/\s+/) : null
    return props.productos.filter((p) => {
        if (categoriaActiva.value && p.categoria_id !== categoriaActiva.value) return false
        if (!texto) return true
        return (
            p.nombre.toLowerCase().includes(texto) ||
            p.codigo_interno.toLowerCase().includes(texto) ||
            p.presentaciones.some((pres) => pres.codigo_barras === texto) ||
            (palabras !== null && modelosPos.value.has(p.grupo_id) && coincidePalabras(normalizar(p.nombre), palabras))
        )
    })
})

// ---- variantes (tallas y colores): las de un mismo modelo se juntan en UNA tarjeta que abre su cuadro ----
// Map grupo_id → { esModelo, id, nombre, modelo, variantes, precioMin, precioIgual, stock, ... }; vacío sin variantes
const modelosPos = computed(() => {
    const grupos = agruparPorModelo(props.productos, props.modelos)
    for (const grupo of grupos.values()) {
        const precios = grupo.variantes.map((v) => Number(presentacionDefault(v)?.precio_venta ?? 0))
        const conStock = grupo.variantes.filter((v) => v.controla_stock)
        grupo.precioMin = Math.min(...precios)
        grupo.precioIgual = Math.max(...precios) - grupo.precioMin < 0.005
        grupo.imagen_url = grupo.variantes.find((v) => v.imagen_url)?.imagen_url ?? null
        grupo.controla_stock = conStock.length > 0
        grupo.stock = Math.round(conStock.reduce((n, v) => n + Math.max(0, Number(v.stock)), 0) * 1000) / 1000
        // agotado: ninguna variante se puede vender
        grupo.agotado = conStock.length === grupo.variantes.length && grupo.stock <= 0
    }
    return grupos
})

// lo que se dibuja en la grilla: productos sueltos y, por cada modelo, una sola tarjeta (en el lugar de su
// primera variante). Sin modelos es la misma lista de productos de siempre.
const tarjetas = computed(() => {
    const filtrados = productosFiltrados.value
    const modelos = modelosPos.value
    if (!modelos.size) return filtrados

    const texto = normalizar(buscar.value)
    const palabras = texto ? texto.split(/\s+/) : []
    // con texto: cuántas variantes de cada modelo coinciden con lo escrito
    const coinciden = new Map()
    if (texto) {
        for (const p of filtrados) {
            if (modelos.has(p.grupo_id)) coinciden.set(p.grupo_id, (coinciden.get(p.grupo_id) ?? 0) + 1)
        }
    }

    const puestos = new Set()
    const lista = []
    for (const p of filtrados) {
        const modelo = p.grupo_id ? modelos.get(p.grupo_id) : null
        if (!modelo) {
            lista.push(p)
            continue
        }
        // lo escrito apunta a UNA variante concreta (y no es solo el nombre del modelo): esa variante, directa
        if (texto && coinciden.get(p.grupo_id) === 1 && !coincidePalabras(modelo.nombreNormalizado, palabras)) {
            lista.push(p)
            continue
        }
        if (!puestos.has(p.grupo_id)) {
            puestos.add(p.grupo_id)
            lista.push(modelo)
        }
    }
    return lista
})

// cuadro talla × color abierto (el id del modelo: su tarjeta se recalcula cuando cambia el stock)
const selectorGrupo = ref(null)
const tarjetaSelector = computed(() => (selectorGrupo.value ? modelosPos.value.get(selectorGrupo.value) ?? null : null))
const abrirSelector = (tarjeta) => (selectorGrupo.value = tarjeta.grupoId)

// Con miles de productos no se dibujan todas las tarjetas (el POS se volvía lento, sobre todo
// en celulares): se muestran de a 60 y se cargan más al acercarse al final. Buscar, escanear
// y filtrar por categoría siguen trabajando sobre el catálogo completo.
const POR_TANDA = 60
const limiteVisible = ref(POR_TANDA)
const productosVisibles = computed(() => tarjetas.value.slice(0, limiteVisible.value))
const hayMasProductos = computed(() => tarjetas.value.length > limiteVisible.value)
const centinela = ref(null)

watch([buscar, categoriaActiva], () => (limiteVisible.value = POR_TANDA))

let saltandoAlCarrito = false // mientras se baja al carrito no se cargan más productos (lo alejarían)

function cargarMasProductos() {
    if (!hayMasProductos.value || saltandoAlCarrito) return
    limiteVisible.value += POR_TANDA
    // en pantallas grandes la tanda nueva puede no alcanzar a empujar el final fuera de la vista
    nextTick(() => {
        const r = centinela.value?.getBoundingClientRect()
        if (r && r.top < window.innerHeight + 600) cargarMasProductos()
    })
}

useIntersectionObserver(centinela, ([entrada]) => entrada?.isIntersecting && cargarMasProductos(), { rootMargin: '600px' })

function presentacionDefault(producto) {
    return producto.presentaciones.find((p) => p.es_default) ?? producto.presentaciones[0]
}

// producto y presentación con ese código de barras exacto (o null)
function buscarPorCodigo(codigo) {
    for (const producto of props.productos) {
        const presentacion = producto.presentaciones.find((p) => p.codigo_barras === codigo)
        if (presentacion) return { producto, presentacion }
    }
    return null
}

// escaneo de código de barras: Enter en el buscador (pistola lectora o teclado)
function alPresionarEnter() {
    const texto = buscar.value.trim()
    if (!texto) return
    const encontrado = buscarPorCodigo(texto)
    if (encontrado) {
        agregar(encontrado.producto, encontrado.presentacion)
        buscar.value = ''
        return
    }
    // sin código exacto: si el filtro deja un solo producto, agrégalo (si es un modelo, se abre su cuadro de variantes)
    if (tarjetas.value.length === 1) {
        const unica = tarjetas.value[0]
        if (unica.esModelo) abrirSelector(unica)
        else agregar(unica)
        buscar.value = ''
        return
    }
    // no es un código de barras de producto: puede ser la serie / IMEI de un equipo (se consulta al servidor)
    if (vendePorSerie.value && texto.length >= 4) {
        agregarPorSerie(texto).then((r) => {
            if (r.ok || r.elegir) {
                if (buscar.value.trim() === texto) buscar.value = ''
                if (r.ok) pitido('ok')
                return
            }
            // que se vea por qué no entró: vendida, de baja, en otra sucursal o no existe
            avisarSinStock(r.mensaje || `No hay ningún producto ni equipo con "${texto}".`, 4500)
            pitido('error')
        })
        return
    }
    // un código de barras que no es de ningún producto (quien usa la pistola lectora no mira la pantalla): que se oiga
    if (/^\d{6,}$/.test(texto)) pitido('error')
}

// ================= carrito =================
const carrito = ref([]) // { producto, presentacion, cantidad, precio, precioCotizado, descuento, conDescuento, series? }

// persistencia: el carrito y el cliente sobreviven recargas y navegacion
const empresaId = page.props.auth?.user?.empresa?.id ?? 'sin-empresa'
const carritoGuardado = useStorage(`pos-carrito-${empresaId}`, [])
const clienteGuardado = useStorage(`pos-cliente-${empresaId}`, null, localStorage, { serializer: StorageSerializers.object })
// cotización que se está vendiendo: { id, codigo, vigente } (al cobrar queda enlazada a la venta)
const cotizacionEnVenta = useStorage(`pos-cotizacion-${empresaId}`, null, localStorage, { serializer: StorageSerializers.object })
// pedido que se está entregando: { id, codigo, adelanto, saldo, total } (el adelanto se descuenta de lo que se cobra)
const pedidoEnVenta = useStorage(`pos-pedido-${empresaId}`, null, localStorage, { serializer: StorageSerializers.object })
// clave única de cada carrito: si la venta se envía dos veces (doble clic, recarga, respuesta que no llegó),
// el servidor devuelve la venta ya hecha en vez de repetirla. Cambia cada vez que el carrito queda vacío.
const nuevaClave = () => crypto.randomUUID?.() ?? '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, (c) => (c ^ (crypto.getRandomValues(new Uint8Array(1))[0] & (15 >> (c / 4)))).toString(16))
const claveVenta = useStorage(`pos-clave-${empresaId}`, nuevaClave())
// n.º de orden de compra del cliente (opción de la empresa): es de la venta en curso, como el carrito. Sin la
// opción no se guarda nada en el navegador ni viaja nada al cobrar
const ordenCompraCliente = props.ordenCliente ? useStorage(`pos-orden-cliente-${empresaId}`, '') : ref('')
// sin la opción, un número que quedó guardado de cuando estaba activa no debe reaparecer si se vuelve a activar
if (!props.ordenCliente) {
    try { localStorage.removeItem(`pos-orden-cliente-${empresaId}`) } catch {}
}
// dato adicional de la venta ("Placa"…): también es de la venta en curso; sin la opción no se guarda ni viaja
const datoExtraValor = props.datoExtra ? useStorage(`pos-dato-extra-${empresaId}`, '') : ref('')
if (!props.datoExtra) {
    try { localStorage.removeItem(`pos-dato-extra-${empresaId}`) } catch {}
}
const datoExtraLimpio = computed(() => (props.datoExtra ? String(datoExtraValor.value ?? '').trim() : ''))
// mismo formato que valida el servidor: hasta 20 caracteres, empezando por letra o número
const ordenClienteLimpia = computed(() => (props.ordenCliente ? String(ordenCompraCliente.value ?? '').trim() : ''))
const ordenClienteInvalida = computed(() => ordenClienteLimpia.value !== '' && !/^[A-Za-z0-9][A-Za-z0-9 ._/-]{1,19}$/.test(ordenClienteLimpia.value))
watch(() => carrito.value.length, (n) => {
    if (n !== 0) return
    claveVenta.value = nuevaClave()
    // el n.º de orden era de la venta que se cobró (o del carrito que se vació): la siguiente empieza sin él
    if (ordenCompraCliente.value !== '') ordenCompraCliente.value = ''
    if (datoExtraValor.value !== '') datoExtraValor.value = ''
    // un carrito nuevo empieza en soles: vaciarlo (o quitar su último producto) no deja marcada la venta siguiente en dólares
    moneda.value = 'PEN'
})

// ================= moneda de la venta (soles o dólares) =================
// Solo si la empresa activó "Vender en dólares". Los precios de lista están en soles: en dólares cada línea
// propone lista ÷ tipo de cambio (editable) y la venta se paga con medios en dólares.
const moneda = useStorage(`pos-moneda-${empresaId}`, 'PEN')
// tipo de cambio escrito a mano: solo se usa (y se envía) cuando hoy no hay uno oficial
const tcManual = useStorage(`pos-tc-manual-${empresaId}`, '')
// ...y vale solo el día en que se escribió: se guarda con su fecha y al día siguiente (o si ya hay oficial) se descarta
const hoyLocal = () => new Date().toLocaleDateString('en-CA')
const tcManualFecha = useStorage(`pos-tc-manual-fecha-${empresaId}`, '')
if (tcManual.value !== '' && (tcManualFecha.value !== hoyLocal() || props.tipoCambio)) tcManual.value = ''
watch(tcManual, (valor) => { tcManualFecha.value = valor === '' ? '' : hoyLocal() })
// quedó un carrito en dólares guardado y la empresa ya apagó la opción: vuelve a soles con precios de lista
const monedaCaducada = !!props.apertura && !props.monedaUsd && moneda.value !== 'PEN'
if (monedaCaducada || !['PEN', 'USD'].includes(moneda.value)) moneda.value = 'PEN'

const enDolares = computed(() => props.monedaUsd && moneda.value === 'USD')
const simbolo = computed(() => (enDolares.value ? 'US$' : 'S/'))
const tcManualValido = computed(() => {
    const n = Number(String(tcManual.value ?? '').replace(',', '.'))
    return n >= 1 && n <= 20 ? n : null
})
const tcVenta = computed(() => props.tipoCambio ?? tcManualValido.value)
const faltaTipoCambio = computed(() => enDolares.value && !tcVenta.value)
// importe en la moneda de la venta (en soles es el formato de siempre). En dólares y todavía sin tipo de cambio
// no hay precio que mostrar: una raya, no un "US$ 0.00" que parece un precio
const dinero = (n) => (faltaTipoCambio.value ? '—' : formatoMoneda(n, enDolares.value ? 'USD' : 'PEN'))
// precio de una tarjeta del catálogo (la lista está en soles): en dólares se muestra ya convertido; sin tipo de cambio, en soles
const precioCatalogo = (enSoles) => (enDolares.value && tcVenta.value ? formatoMoneda(aDolares(enSoles), 'USD') : soles(enSoles))
// un importe de lista (en soles) llevado a la moneda de la venta
const aDolares = (enSoles) => (tcVenta.value ? Math.round((Number(enSoles ?? 0) / tcVenta.value) * 100) / 100 : 0)
const deLista = (enSoles) => (enDolares.value ? aDolares(enSoles) : Number(enSoles ?? 0))
// un importe de la venta llevado a soles (la línea de crédito y los puntos van en soles)
// misma regla de redondeo que el servidor (enSoles); sin tipo de cambio todavía no hay equivalente
const aSoles = (n) => (enDolares.value ? (tcVenta.value ? enSoles(n, tcVenta.value) : 0) : n)

// una cotización o un pedido cargados fijan la moneda; en dólares cada precio se escribe a mano (hace falta el permiso)
const monedaBloqueada = computed(() => {
    if (cotizacionEnVenta.value && carrito.value.length) return `La cotización ${cotizacionEnVenta.value.codigo} fija la moneda: desvincúlala para cambiarla.`
    if (pedidoEnVenta.value && carrito.value.length) return 'Un pedido con adelanto se entrega en soles.'
    if (!enDolares.value && !puede('pos.precio_manual')) return 'Tu rol no puede fijar precios: en dólares solo puedes vender una cotización en dólares.'
    return null
})

function cambiarMoneda(nueva) {
    if (nueva === moneda.value || monedaBloqueada.value) return
    moneda.value = nueva
    // precios y descuentos escritos a mano eran de la otra moneda: cada línea vuelve a su precio de lista
    for (const item of carrito.value) {
        item.precio = ''
        item.precioCotizado = null
        item.descuento = ''
        item.conDescuento = false
    }
    canjeActivo.value = false
}

// aviso flotante cuando se intenta vender sin stock
const avisoSinStock = ref(null)
let avisoTimer = null
// al activarlo suena una vez, para que se sepa cómo es
function alternarSonido() {
    sonidoActivo.value = !sonidoActivo.value
    pitido('ok')
}

function avisarSinStock(mensaje, duracion = 2500) {
    avisoSinStock.value = mensaje
    clearTimeout(avisoTimer)
    avisoTimer = setTimeout(() => (avisoSinStock.value = null), duracion)
}

// conSonido = false cuando quien llama ya hace su propio pitido (el escáner con la cámara)
function agregar(producto, presentacion = null, conSonido = true) {
    // con serie / IMEI no se suma "uno más": se elige qué unidad sale
    if (producto.controla_serie) {
        if (producto.controla_stock && Number(producto.stock) <= 0) {
            avisarSinStock(`"${producto.nombre}" no tiene stock.`)
            if (conSonido) pitido('error')
            return false
        }
        abrirSeries(producto, presentacion)
        return true
    }

    presentacion = presentacion ?? presentacionDefault(producto)

    // cuánto se agrega con un clic: 1 presentación; si el producto se vende por fracción y queda menos
    // que eso (0.5 kg), se agrega lo que queda en vez de rechazarlo
    let cantidad = 1

    // no dejar pasar al carrito mas de lo que hay en stock (en unidades base)
    if (producto.controla_stock) {
        const enCarrito = carrito.value
            .filter((i) => i.producto.id === producto.id)
            .reduce((suma, i) => suma + Number(i.cantidad || 0) * Number(i.presentacion.factor_conversion), 0)
        const factor = Number(presentacion.factor_conversion)
        const restante = Number(producto.stock) - enCarrito

        if (restante > 0 && restante < factor && producto.permite_fraccion) {
            cantidad = Math.round((restante / factor) * 1000) / 1000
        } else if (enCarrito + factor > producto.stock) {
            avisarSinStock(producto.stock <= 0
                ? `"${producto.nombre}" no tiene stock.`
                : `No hay más stock de "${producto.nombre}" (${producto.stock} disp. y ya tienes ${enCarrito} en el carrito).`)
            if (conSonido) pitido('error')
            return false
        }
    }

    // una línea con descripción propia ("SERVICIO DE ESCAPE") no se junta: el mismo producto entra como otra línea
    const existente = carrito.value.find((i) => i.presentacion.id === presentacion.id && !i.descripcion)
    if (existente) {
        existente.cantidad = Math.round((Number(existente.cantidad) + cantidad) * 1000) / 1000
    } else {
        // (si ya hay una línea de este producto con descripción propia, la nueva lleva su propia clave de lista)
        const repetida = carrito.value.some((i) => i.presentacion.id === presentacion.id)
        carrito.value.push({ producto, presentacion, cantidad, precio: '', precioCotizado: null, descuento: '', conDescuento: false, ...(repetida ? { uid: nuevaClave() } : {}) })
    }
    if (conSonido) pitido('ok')
    return true
}

// unidades base de cada producto que ya están en el carrito ({ [producto.id]: n }): el contador de cada
// celda del cuadro de variantes. Solo se calcula con el cuadro abierto.
const enCarritoPorProducto = computed(() => {
    const mapa = {}
    if (!tarjetaSelector.value) return mapa
    for (const item of carrito.value) {
        mapa[item.producto.id] = Math.round(((mapa[item.producto.id] ?? 0) + Number(item.cantidad || 0) * Number(item.presentacion.factor_conversion)) * 1000) / 1000
    }
    return mapa
})

// ================= series / IMEI (productos que controlan serie) =================
// La línea lleva `series` ([{ id, numero_serie, serie_alterna }]) y su cantidad es cuántas unidades se eligieron.
const conSerie = (item) => !!item.producto.controla_serie
const vendePorSerie = computed(() => (props.productos ?? []).some((p) => p.controla_serie))
const faltaSerie = (item) => conSerie(item) && (!(item.series?.length > 0) || item.series.length !== Number(item.cantidad))
const hayFaltaSeries = computed(() => carrito.value.some(faltaSerie))

// modal para elegir las unidades de una línea: { producto, presentacion }
const seriesDe = ref(null)
const lineaDeSeries = computed(() => (seriesDe.value ? carrito.value.find((i) => i.presentacion.id === seriesDe.value.presentacion.id) : null))
// unidades del mismo producto ya puestas en otra línea (otra presentación): no se ofrecen dos veces
const seriesEnOtrasLineas = computed(() => (seriesDe.value
    ? carrito.value
        .filter((i) => i.producto.id === seriesDe.value.producto.id && i.presentacion.id !== seriesDe.value.presentacion.id)
        .flatMap((i) => (i.series ?? []).map((s) => s.id))
    : []))

function abrirSeries(producto, presentacion = null) {
    presentacion = presentacion
        ?? carrito.value.find((i) => i.producto.id === producto.id)?.presentacion
        ?? presentacionDefault(producto)
    seriesDe.value = { producto, presentacion }
}

// deja la línea con esas unidades (la crea si no existe; sin unidades, la quita)
function ponerSeries(producto, presentacion, series) {
    const indice = carrito.value.findIndex((i) => i.presentacion.id === presentacion.id)
    if (!series.length) {
        if (indice >= 0) quitar(indice)
        return
    }
    if (indice >= 0) {
        carrito.value[indice].series = series
        carrito.value[indice].cantidad = series.length
    } else {
        carrito.value.push({ producto, presentacion, cantidad: series.length, precio: '', precioCotizado: null, descuento: '', conDescuento: false, series })
    }
}

function confirmarSeries(series) {
    const { producto, presentacion } = seriesDe.value
    seriesDe.value = null
    ponerSeries(producto, presentacion, series)
    if (series.length) pitido('ok')
}

// serie / IMEI escaneada o escrita: busca la unidad en la sucursal de la caja y la pone en el carrito
async function agregarPorSerie(numero) {
    try {
        const r = await fetch(`/pos/series?numero=${encodeURIComponent(numero)}`, { headers: { Accept: 'application/json' } })
        const datos = r.ok ? await r.json() : {}
        const encontradas = datos.encontradas ?? []
        if (!encontradas.length) return { ok: false, mensaje: datos.aviso || `No hay ningún producto ni equipo con "${numero}".` }

        // la misma serie en dos productos distintos: el cajero elige cuál es, no se elige sola
        if (encontradas.length > 1) {
            seriesAmbiguas.value = encontradas
            return { ok: false, elegir: true, mensaje: 'Esa serie está en más de un producto: elige cuál entregas.' }
        }

        return ponerUnidad(encontradas[0])
    } catch {
        return { ok: false, mensaje: 'No se pudo consultar la serie. Revisa tu conexión.' }
    }
}

// pone en el carrito una unidad hallada por su serie ({ id, producto_id, numero_serie, serie_alterna })
function ponerUnidad(unidad) {
    const producto = props.productos.find((p) => p.id === unidad.producto_id)
    if (!producto) return { ok: false, mensaje: `La serie ${unidad.numero_serie} es de un producto que no está activo.` }
    if (carrito.value.some((i) => i.series?.some((s) => s.id === unidad.id))) {
        return { ok: false, mensaje: `La serie ${unidad.numero_serie} ya está en el carrito.` }
    }

    const linea = carrito.value.find((i) => i.producto.id === producto.id)
    if ((linea?.series?.length ?? 0) >= 50) return { ok: false, mensaje: 'Máximo 50 equipos con serie por línea: haz otra venta para los demás.' }
    const presentacion = linea?.presentacion ?? presentacionDefault(producto)
    ponerSeries(producto, presentacion, [...(linea?.series ?? []), { id: unidad.id, numero_serie: unidad.numero_serie, serie_alterna: unidad.serie_alterna }])
    ultimoEscaneado.value = presentacion.id

    return { ok: true, mensaje: `${producto.nombre} agregado`, detalle: unidad.numero_serie }
}

// la serie escaneada existe en más de un producto: opciones para elegir ([{ id, producto_id, producto, numero_serie }])
const seriesAmbiguas = ref(null)
function elegirAmbigua(unidad) {
    seriesAmbiguas.value = null
    const r = ponerUnidad(unidad)
    if (r.ok) pitido('ok')
    else {
        avisarSinStock(r.mensaje, 4500)
        pitido('error')
    }
}

// el servidor rechazó la venta porque otra caja vendió antes una unidad del carrito: se quita esa unidad de su
// línea (queda marcada "falta elegir") y se cierra el cobro para elegir otra
function quitarSerieVendida(numero) {
    let quitada = false
    for (const item of carrito.value) {
        if (!item.series?.some((s) => s.numero_serie === numero)) continue
        item.series = item.series.filter((s) => s.numero_serie !== numero)
        item.cantidad = Math.max(1, item.series.length)
        quitada = true
    }
    return quitada
}

// ================= escáner con la cámara (celulares y tablets) =================
const escanerAbierto = ref(false)

const unidadesCarrito = computed(() => carrito.value.reduce((n, i) => n + Number(i.cantidad || 0), 0))
const ultimoEscaneado = ref(null) // id de la presentación recién leída (se resalta en la lista)

function cobrarDesdeEscaner() {
    escanerAbierto.value = false
    abrirCobro()
}

// ================= barra del carrito (celulares y tablets) =================
// Debajo de xl el carrito va después de la lista de productos y, como los productos se cargan
// al bajar, nunca se llegaba a él: una barra fija lleva al carrito o abre el cobro directo.
const seccionCarrito = ref(null)
const carritoALaVista = ref(false)
useIntersectionObserver(seccionCarrito, ([entrada]) => (carritoALaVista.value = !!entrada?.isIntersecting))

// ---- lista del carrito (PC): degradados que avisan que hay más arriba/abajo ----
const listaCarrito = ref(null)
const sombraArriba = ref(false)
const sombraAbajo = ref(false)

function actualizarSombras() {
    const el = listaCarrito.value
    if (!el) return
    sombraArriba.value = el.scrollTop > 4
    sombraAbajo.value = el.scrollTop + el.clientHeight < el.scrollHeight - 4
}

useResizeObserver(listaCarrito, actualizarSombras)

// al agregar un producto nuevo, la lista baja para mostrarlo
watch(
    () => carrito.value.length,
    (ahora, antes) => nextTick(() => {
        if (ahora > antes && listaCarrito.value) listaCarrito.value.scrollTo({ top: listaCarrito.value.scrollHeight, behavior: 'smooth' })
        actualizarSombras()
    }),
)

const { confirmar } = useConfirmar()

async function vaciarCarrito() {
    const ok = await confirmar({
        titulo: 'Vaciar el carrito',
        mensaje: `Se quitarán los ${carrito.value.length} productos del carrito.`,
        textoConfirmar: 'Vaciar',
        peligro: true,
    })
    if (ok) carrito.value = []
}

function irAlCarrito() {
    saltandoAlCarrito = true
    seccionCarrito.value?.scrollIntoView({ behavior: 'smooth', block: 'start' })
    setTimeout(() => (saltandoAlCarrito = false), 1200)
}

function leerCodigoCamara(codigo) {
    const encontrado = buscarPorCodigo(codigo)
    if (!encontrado) {
        // puede ser la serie / IMEI de un equipo: se consulta al servidor y el aviso sale al responder
        if (vendePorSerie.value) {
            return agregarPorSerie(codigo).then((r) => (r.ok || r.mensaje ? r : { ok: false, mensaje: `Código ${codigo} no está registrado en tus productos.` }))
        }
        return { ok: false, mensaje: `Código ${codigo} no está registrado en tus productos.` }
    }

    const { producto, presentacion } = encontrado
    // con serie / IMEI se escanea la unidad, no el código de barras del modelo
    if (producto.controla_serie) return { ok: false, mensaje: `"${producto.nombre}" se vende por serie: escanea el IMEI o la serie del equipo.` }
    if (!agregar(producto, presentacion, false)) return { ok: false, mensaje: avisoSinStock.value }

    const item = carrito.value.find((i) => i.presentacion.id === presentacion.id)
    ultimoEscaneado.value = presentacion.id
    nextTick(() => document.getElementById(`escaner-item-${presentacion.id}`)?.scrollIntoView({ block: 'center', behavior: 'smooth' }))

    return { ok: true, mensaje: `${producto.nombre} agregado`, detalle: dinero(precioUnitario(item)) }
}

// ---- editar una línea (opción de la empresa): descripción, precio y cantidad solo para esta venta ----
const claveLinea = (item) => item.uid ?? item.presentacion.id
// el nombre con que sale la línea si nadie lo cambia: el producto y, si la presentación tiene nombre propio, entre paréntesis
function descripcionBase(item) {
    const presentacion = String(item.presentacion.nombre ?? '').trim()
    const producto = String(item.producto.nombre ?? '').trim()
    return !presentacion || presentacion === 'Unidad' || presentacion.toLowerCase() === producto.toLowerCase() ? producto : `${producto} (${presentacion})`
}
const nombreLinea = (item) => item.descripcion || item.producto.nombre
const puedeEditarLinea = computed(() => props.descripcionVenta && puede('pos.precio_manual'))
// "guardar también en el producto": con permiso de editar productos y solo si la línea sale con el nombre del producto tal cual
const puedeGuardarEnProducto = (item) => puede('productos.gestionar') && descripcionBase(item) === String(item.producto.nombre ?? '').trim()
const edicionLinea = ref(null) // { item, descripcion, precio, cantidad, guardar }

// importe de la línea con lo que hay escrito en la ventana (precio × cantidad)
const importeEdicionLinea = computed(() => {
    const e = edicionLinea.value
    if (!e) return 0
    const precio = Number(String(e.precio ?? '').replace(',', '.'))
    const cantidad = Number(e.cantidad)
    return precio > 0 && cantidad > 0 ? Math.round(precio * cantidad * 100) / 100 : 0
})

function abrirEdicionLinea(item) {
    edicionLinea.value = { item, descripcion: item.descripcion || descripcionBase(item), precio: textoPrecio(item), cantidad: Number(item.cantidad), guardar: !!item.guardar }
    nextTick(() => document.getElementById('pos_linea_descripcion')?.select())
}

function aplicarEdicionLinea() {
    const edicion = edicionLinea.value
    if (!edicion) return
    const item = edicion.item
    const texto = String(edicion.descripcion ?? '').replace(/\s+/g, ' ').trim()
    item.descripcion = texto && texto !== descripcionBase(item) ? texto : ''
    if (item.descripcion && !item.uid) item.uid = nuevaClave()

    const precio = Number(String(edicion.precio ?? '').replace(',', '.'))
    if (precio > 0) {
        item.precio = String(Math.round(precio * 100) / 100)
        normalizarPrecio(item)
    }
    const cantidad = Number(edicion.cantidad)
    if (!conSerie(item) && cantidad > 0) {
        item.cantidad = item.producto.permite_fraccion ? Math.round(cantidad * 1000) / 1000 : Math.max(1, Math.round(cantidad))
    }
    // guardar en el producto solo tiene sentido si algo cambió: el nombre o el precio
    item.guardar = !!edicion.guardar && puedeGuardarEnProducto(item) && (!!item.descripcion || precioManual(item) !== null)
    edicionLinea.value = null
}

function quitar(indice) {
    carrito.value.splice(indice, 1)
}

function cambiarPresentacion(item, presentacionId) {
    const nueva = item.producto.presentaciones.find((p) => p.id === presentacionId)
    if (!nueva) return
    const existente = item.descripcion ? null : carrito.value.find((i) => i !== item && i.presentacion.id === nueva.id && !i.descripcion)
    if (existente) {
        if (conSerie(item)) {
            existente.series = [...(existente.series ?? []), ...(item.series ?? [])]
            existente.cantidad = existente.series.length || Number(existente.cantidad) + Number(item.cantidad)
        } else {
            existente.cantidad = Number(existente.cantidad) + Number(item.cantidad)
        }
        quitar(carrito.value.indexOf(item))
    } else {
        item.presentacion = nueva
    }
}

// precio mayorista automatico: al llegar a la cantidad minima, la linea completa usa ese precio
const esMayorista = (item) => {
    const p = item.presentacion
    return Number(p.cantidad_mayorista) > 0
        && p.precio_mayorista !== null
        && Number(item.cantidad || 0) >= Number(p.cantidad_mayorista)
}
// precio de lista segun cantidad (normal o mayorista); en dólares, la lista (en soles) entre el tipo de cambio
const precioListaSoles = (item) => (esMayorista(item) ? Number(item.presentacion.precio_mayorista) : Number(item.presentacion.precio_venta))
const precioLista = (item) => deLista(precioListaSoles(item))
// el cajero puede escribir un precio distinto en la linea; vacio = precio de lista
const precioManual = (item) => {
    // sin permiso de precio manual se cobra el precio de lista, salvo el pactado en una cotización vigente
    if (!puede('pos.precio_manual')) return item.precioCotizado ?? null
    const valor = Number(item.precio)
    return item.precio !== '' && item.precio !== null && !Number.isNaN(valor) && valor > 0 ? valor : null
}
const precioUnitario = (item) => precioManual(item) ?? precioLista(item)

// el input muestra siempre el precio vigente; si el cajero escribe el mismo
// precio de lista, se vuelve automatico de nuevo (sigue al mayorista, etc.)
function normalizarPrecio(item) {
    const manual = precioManual(item)
    if (manual !== null && Math.abs(manual - precioLista(item)) < 0.005) {
        item.precio = ''
    }
}

// Mientras el cajero escribe, el input muestra lo que teclea tal cual: si no, al borrar
// o escribir "0" (para llegar a 0.30) volvia de golpe al precio de lista y no se podia editar.
const precioEnEdicion = ref({ item: null, texto: '' })
// (en dólares y todavía sin tipo de cambio no hay precio que proponer: el campo queda vacío, no en 0.00)
const textoPrecio = (item) => (precioManual(item) !== null ? String(item.precio) : (faltaTipoCambio.value ? '' : precioLista(item).toFixed(2)))

function empezarEdicionPrecio(item, evento) {
    precioEnEdicion.value = { item, texto: textoPrecio(item) }
    evento.target.select() // tocar el campo selecciona el precio: se escribe el nuevo directo
}

function escribirPrecio(item, texto) {
    precioEnEdicion.value.texto = texto
    item.precio = texto.replace(',', '.').trim() // teclados de celular con coma decimal
}

function terminarEdicionPrecio(item) {
    precioEnEdicion.value = { item: null, texto: '' }
    normalizarPrecio(item)
}

const brutoItem = (item) => precioUnitario(item) * Number(item.cantidad || 0)
// descuento que escribe el cajero en la linea (el de puntos se suma aparte, mas abajo)
const descuentoItem = (item) => Number(item.descuento || 0)
const descuentoInvalido = (item) => descuentoItem(item) > 0 && descuentoItem(item) >= brutoItem(item)

// el cliente se declara aqui porque el canje de sus puntos entra en los totales del carrito
const clienteSeleccionado = ref(null)

// ================= puntos =================
// Canjear puntos es dar un descuento: su valor se reparte entre las lineas en proporcion a su
// importe, y cada linea conserva al menos un centimo (una linea no puede quedar en cero).
const canjeActivo = ref(false)
const centimos = (n) => Math.round(Number(n || 0) * 100)
const puntosCliente = computed(() => (props.puntos ? Math.max(0, Math.floor(Number(clienteSeleccionado.value?.puntos ?? 0))) : 0))

// cuanto descuento mas admite cada linea, en centimos
const capacidadPuntos = computed(() => carrito.value.map((item) => (
    descuentoInvalido(item) ? 0 : Math.max(0, centimos(brutoItem(item)) - centimos(descuentoItem(item)) - 1)
)))

// lo maximo que se puede canjear en esta venta: lo que tiene el cliente o lo que aguanta el carrito
const puntosCanjeables = computed(() => {
    const valor = centimos(props.puntos?.valor)
    // los puntos valen soles: en una venta en dólares no se canjean
    if (enDolares.value) return 0
    if (!puntosCliente.value || valor <= 0) return 0
    const tope = Math.floor(capacidadPuntos.value.reduce((a, b) => a + b, 0) / valor)
    const puntos = Math.min(puntosCliente.value, tope)
    return puntos >= Math.max(1, props.puntos.minimo_canje ?? 0) ? puntos : 0
})
const puntosCanjeados = computed(() => (canjeActivo.value ? puntosCanjeables.value : 0))
const descuentoPuntos = computed(() => (puntosCanjeados.value * centimos(props.puntos?.valor)) / 100)

// centimos de descuento por puntos que le tocan a cada linea
const repartoPuntos = computed(() => {
    const capacidad = capacidadPuntos.value
    const reparto = capacidad.map(() => 0)
    const aRepartir = centimos(descuentoPuntos.value)
    const capacidadTotal = capacidad.reduce((a, b) => a + b, 0)
    if (!aRepartir || !capacidadTotal) return reparto

    let asignado = 0
    capacidad.forEach((libre, i) => {
        reparto[i] = Math.floor((aRepartir * libre) / capacidadTotal)
        asignado += reparto[i]
    })
    // los centimos que sobran del redondeo van a las lineas que aun tienen espacio
    for (let i = 0; asignado < aRepartir && i < capacidad.length; i++) {
        const extra = Math.min(capacidad[i] - reparto[i], aRepartir - asignado)
        reparto[i] += extra
        asignado += extra
    }
    return reparto
})
const descuentoPuntosItem = (item) => (repartoPuntos.value[carrito.value.indexOf(item)] ?? 0) / 100
// lo que realmente se descuenta en la linea: lo del cajero mas su parte del canje
const descuentoTotalItem = (item) => descuentoItem(item) + descuentoPuntosItem(item)

const subtotalItem = (item) => Math.max(0, brutoItem(item) - descuentoTotalItem(item))
const hayDescuentosInvalidos = computed(() => carrito.value.some(descuentoInvalido))
// en dólares una línea no puede quedar sin precio (lista muy baja o tipo de cambio sin escribir)
const hayPreciosEnCero = computed(() => enDolares.value && carrito.value.some((i) => !(precioUnitario(i) > 0)))

const totalDescuentos = computed(() => carrito.value.reduce((suma, i) => suma + (descuentoInvalido(i) ? 0 : descuentoTotalItem(i)), 0))
// ---- ICBPER (opción de la empresa): cada bolsa de plástico suma un monto fijo, sin IGV, aparte de su precio ----
// igual que el servidor: primero el monto por unidad vendida (una presentación con varias bolsas paga por todas)
// en la moneda de la venta, y luego por la cantidad. Sin la opción o sin bolsas en el carrito es 0
const dosDecimales = (n) => Math.round(Number(`${Number(n).toFixed(6)}e2`)) / 100
// qué productos son bolsas sale del catálogo recién cargado (el carrito guardado puede ser de antes)
const bolsasPlasticas = computed(() => new Set(props.icbper > 0 ? props.productos.filter((p) => p.bolsa_plastica).map((p) => p.id) : []))
const esBolsa = (item) => bolsasPlasticas.value.has(item.producto?.id)
function icbperItem(item) {
    if (!esBolsa(item)) return 0
    const factor = Number(item.presentacion?.factor_conversion) > 0 ? Number(item.presentacion.factor_conversion) : 1
    const enSolesPorUnidad = props.icbper * factor
    const porUnidad = dosDecimales(enDolares.value ? (tcVenta.value > 0 ? enSolesPorUnidad / tcVenta.value : 0) : enSolesPorUnidad)
    return dosDecimales((Number(item.cantidad) || 0) * porUnidad)
}
const totalIcbper = computed(() => dosDecimales(carrito.value.reduce((suma, i) => suma + icbperItem(i), 0)))
const bolsasEnCarrito = computed(() => carrito.value.reduce((suma, i) => suma + (esBolsa(i) ? (Number(i.cantidad) || 0) * (Number(i.presentacion?.factor_conversion) || 1) : 0), 0))

// redondeado al centimo: sumar decimales en JS deja restos (573.6500000001) que hacian
// aparecer "Falta: S/ 0.00" en rojo al pagar el monto exacto
// (incluye el ICBPER de las bolsas, que también se cobra)
const total = computed(() => Math.round((carrito.value.reduce((suma, i) => suma + subtotalItem(i), 0) + totalIcbper.value) * 100) / 100)

// puntos que dara esta venta (se gana sobre lo que paga, ya con descuentos)
const puntosPorGanar = computed(() => (props.puntos && clienteSeleccionado.value
    ? Math.floor(aSoles(total.value) / props.puntos.soles_por_punto + 1e-9)
    : 0))

// unidades base requeridas por producto (para validar stock en cliente)
function faltaStock(item) {
    if (!item.producto.controla_stock) return false
    const requerido = carrito.value
        .filter((i) => i.producto.id === item.producto.id)
        .reduce((suma, i) => suma + Number(i.cantidad || 0) * Number(i.presentacion.factor_conversion), 0)
    return requerido > item.producto.stock
}

const hayFaltantes = computed(() => carrito.value.some(faltaStock))

// ================= historial de producto (compras y ventas, componente compartido con Productos) =================
const historialProducto = ref(null)
const verHistorial = (producto) => (historialProducto.value = producto)

function fechaCorta(valor) {
    const iso = String(valor)
    const fecha = iso.length === 10 ? new Date(`${iso}T00:00:00`) : new Date(iso)
    return fecha.toLocaleDateString('es-PE', { day: '2-digit', month: 'short' })
}

// rehidratar el carrito guardado con los datos frescos de productos
// (si un producto/presentacion ya no existe o esta inactivo, se descarta)
if (props.productos.length && carritoGuardado.value.length) {
    for (const guardado of carritoGuardado.value) {
        for (const producto of props.productos) {
            const presentacion = producto.presentaciones.find((p) => p.id === guardado.presentacion_id)
            if (presentacion) {
                carrito.value.push({
                    producto,
                    presentacion,
                    cantidad: guardado.cantidad,
                    // (un carrito que quedó en dólares con la opción ya apagada vuelve a los precios de lista)
                    precio: monedaCaducada ? '' : (guardado.precio ?? ''),
                    precioCotizado: monedaCaducada ? null : (guardado.precioCotizado ?? null),
                    descuento: monedaCaducada ? '' : (guardado.descuento ?? ''),
                    conDescuento: !monedaCaducada && !!guardado.conDescuento,
                    // descripción escrita para esta venta (solo con la opción de la empresa)
                    ...(props.descripcionVenta && guardado.descripcion ? { descripcion: String(guardado.descripcion), guardar: !!guardado.guardar } : {}),
                    ...(guardado.uid ? { uid: guardado.uid } : {}),
                    // unidades elegidas (si ya se vendieron en otra caja, el servidor lo dice al cobrar)
                    ...(producto.controla_serie ? { series: Array.isArray(guardado.series) ? guardado.series : [] } : {}),
                })
                break
            }
        }
    }
}

// guardar cada cambio del carrito (solo lo minimo: ids y cantidades)
watch(carrito, (items) => {
    carritoGuardado.value = items.map((i) => ({
        presentacion_id: i.presentacion.id,
        cantidad: i.cantidad,
        precio: i.precio,
        precioCotizado: i.precioCotizado ?? null,
        descuento: i.descuento,
        conDescuento: i.conDescuento,
        series: i.series,
        descripcion: i.descripcion || undefined,
        guardar: i.guardar || undefined,
        uid: i.uid,
    }))
    // carrito vacío: ya no se está vendiendo ninguna cotización ni entregando un pedido
    if (!items.length) {
        cotizacionEnVenta.value = null
        pedidoEnVenta.value = null
    }
}, { deep: true })

// ================= cliente =================
const buscarCliente = ref('')
const resultadosCliente = ref([])

// al hacer clic, sin escribir, trae los recientes; al escribir, filtra
const { abrir: abrirCliente, cerrar: cerrarCliente, mostrandoRecientes: recientesCliente } = useBuscadorRemoto('/pos/clientes', buscarCliente, resultadosCliente)

function elegirCliente(cliente) {
    clienteSeleccionado.value = cliente
    buscarCliente.value = ''
    resultadosCliente.value = []
}

// el cliente elegido tambien sobrevive recargas
if (clienteGuardado.value && props.productos.length) {
    clienteSeleccionado.value = clienteGuardado.value
}

// lo guardado puede estar viejo (le subieron la línea de crédito, pagó una deuda, canjeó puntos):
// se vuelve a pedir al servidor; si ya no existe, se quita del carrito
async function refrescarCliente() {
    const id = clienteSeleccionado.value?.id
    if (!id) return
    try {
        const r = await fetch(`/pos/clientes?id=${encodeURIComponent(id)}`, { headers: { Accept: 'application/json' } })
        if (!r.ok) return
        const [actual] = await r.json()
        if (clienteSeleccionado.value?.id !== id) return
        clienteSeleccionado.value = actual ?? null
    } catch {
        // sin red se sigue con lo guardado
    }
}
refrescarCliente()

watch(clienteSeleccionado, (cliente) => {
    clienteGuardado.value = cliente
    // el canje es de un cliente: al cambiarlo o quitarlo se deshace
    canjeActivo.value = false
})

// ================= venta de una cotización =================
// El carrito se reemplaza por lo cotizado. Vigente: se respetan sus precios (aunque el cajero no
// pueda cambiar precios). Vencida: entran los precios de lista de hoy.
const avisoCotizacion = ref('')

if (props.cotizacion && props.productos.length) {
    const cot = props.cotizacion
    const faltantes = []
    carrito.value = []
    // la venta entra en la moneda de la cotización (sus precios están en esa moneda)
    moneda.value = props.monedaUsd && cot.moneda === 'USD' ? 'USD' : 'PEN'
    // cotizada en dólares y la empresa ya no vende en dólares: esos precios no valen como soles
    const cotizadaEnOtraMoneda = cot.moneda === 'USD' && !props.monedaUsd

    for (const item of cot.items) {
        const producto = props.productos.find((p) => p.presentaciones.some((pres) => pres.id === item.presentacion_id))
        if (!producto) {
            faltantes.push(item.descripcion)
            continue
        }
        const linea = {
            producto,
            presentacion: producto.presentaciones.find((pres) => pres.id === item.presentacion_id),
            cantidad: item.cantidad,
            precio: '',
            precioCotizado: null,
            descuento: item.descuento > 0 && !cotizadaEnOtraMoneda ? item.descuento : '',
            conDescuento: item.descuento > 0 && !cotizadaEnOtraMoneda,
            // con serie / IMEI: las unidades se eligen ahora, al vender
            ...(producto.controla_serie ? { series: [] } : {}),
        }
        if (cot.vigente && !cotizadaEnOtraMoneda) {
            linea.precioCotizado = item.precio_unitario
            if (Math.abs(item.precio_unitario - precioLista(linea)) >= 0.005) linea.precio = String(item.precio_unitario)
        }
        carrito.value.push(linea)
    }

    clienteSeleccionado.value = cot.cliente
    // el n.º de orden de compra del cliente llega con la cotización (y se puede cambiar al cobrar)
    if (props.ordenCliente) ordenCompraCliente.value = cot.orden_compra_cliente ?? ''
    cotizacionEnVenta.value = { id: cot.id, codigo: cot.codigo, vigente: cot.vigente, moneda: moneda.value, ...(cotizadaEnOtraMoneda ? { otraMoneda: true } : {}) }
    if (faltantes.length) {
        avisoCotizacion.value = `No se cargó: ${faltantes.join(', ')} (ya no está activo en tu catálogo).`
    }

    // la dirección vuelve a /pos: recargar la página no debe pisar los cambios hechos al carrito
    if (typeof window !== 'undefined') window.history.replaceState(window.history.state, '', '/pos')
}

// un n.º de orden guardado sin carrito (quedó de otra sesión) no es de ninguna venta: se descarta
if (props.productos.length && !carrito.value.length && ordenCompraCliente.value !== '') ordenCompraCliente.value = ''
if (props.productos.length && !carrito.value.length && datoExtraValor.value !== '') datoExtraValor.value = ''

function soltarCotizacion() {
    cotizacionEnVenta.value = null
    avisoCotizacion.value = ''
    for (const item of carrito.value) {
        // quien no puede cambiar precios vuelve al de lista; quien sí, conserva el que ve
        item.precioCotizado = null
    }
}

// ================= entrega de un pedido =================
// El carrito se reemplaza por lo pedido con los precios fijados al pedir (siempre, aunque el cajero no
// pueda cambiar precios). Al cobrar solo entra el saldo: el adelanto ya está en la caja del día que lo dejaron.
const avisoPedido = ref('')

if (props.pedido && props.productos.length) {
    const ped = props.pedido
    const faltantes = []
    carrito.value = []
    cotizacionEnVenta.value = null
    // el n.º de orden que hubiera quedado de otro carrito no es de este pedido
    ordenCompraCliente.value = ''
    datoExtraValor.value = ''
    // un pedido con adelanto se entrega en soles
    moneda.value = 'PEN'

    for (const item of ped.items) {
        const producto = props.productos.find((p) => p.presentaciones.some((pres) => pres.id === item.presentacion_id))
        if (!producto) {
            faltantes.push(item.descripcion)
            continue
        }
        const linea = {
            producto,
            presentacion: producto.presentaciones.find((pres) => pres.id === item.presentacion_id),
            cantidad: item.cantidad,
            precio: '',
            precioCotizado: item.precio_unitario,
            descuento: item.descuento > 0 ? item.descuento : '',
            conDescuento: item.descuento > 0,
            // con serie / IMEI: las unidades se eligen ahora, al vender
            ...(producto.controla_serie ? { series: [] } : {}),
        }
        if (Math.abs(item.precio_unitario - precioLista(linea)) >= 0.005) linea.precio = String(item.precio_unitario)
        carrito.value.push(linea)
    }

    clienteSeleccionado.value = ped.cliente
    pedidoEnVenta.value = { id: ped.id, codigo: ped.codigo, adelanto: Number(ped.adelanto ?? 0), saldo: Number(ped.saldo ?? 0), total: Number(ped.total ?? 0) }
    if (faltantes.length) {
        avisoPedido.value = `No se cargó: ${faltantes.join(', ')} (ya no está activo en tu catálogo).`
    }

    // la dirección vuelve a /pos: recargar la página no debe pisar los cambios hechos al carrito
    if (typeof window !== 'undefined') window.history.replaceState(window.history.state, '', '/pos')
}

function soltarPedido() {
    pedidoEnVenta.value = null
    avisoPedido.value = ''
    for (const item of carrito.value) {
        item.precioCotizado = null
    }
}

// --- creacion rapida de cliente ---
const modalCliente = ref(false)
const nuevoCliente = ref({ tipo_documento_codigo: '1', numero_documento: '', nombre: '', telefono: '', limite_credito: '' })
const erroresCliente = ref({})
const guardandoCliente = ref(false)
const consultandoDoc = ref(false)

function abrirModalCliente() {
    nuevoCliente.value = {
        tipo_documento_codigo: '1',
        numero_documento: buscarCliente.value.trim().match(/^\d+$/) ? buscarCliente.value.trim() : '',
        nombre: '',
        telefono: '',
        limite_credito: '',
        agente_retencion: false,
    }
    erroresCliente.value = {}
    resultadosCliente.value = []
    modalCliente.value = true
}

// "Sin documento" no lleva numero
watch(() => nuevoCliente.value.tipo_documento_codigo, (tipo) => {
    if (esSinDocumento(tipo)) nuevoCliente.value.numero_documento = ''
})

async function consultarDocumentoCliente() {
    const numero = nuevoCliente.value.numero_documento.trim()
    const tipo = nuevoCliente.value.tipo_documento_codigo
    const esDni = tipo === '1' && /^\d{8}$/.test(numero)
    const esRuc = tipo === '6' && /^\d{11}$/.test(numero)
    if ((!esDni && !esRuc) || consultandoDoc.value) return

    consultandoDoc.value = true
    try {
        const url = esDni ? `/consultas/dni/${numero}` : `/consultas/ruc/${numero}`
        const r = await fetch(url, { headers: { Accept: 'application/json' } })
        const datos = await r.json()
        if (r.ok) {
            if (esDni && datos.nombre_completo) nuevoCliente.value.nombre = datos.nombre_completo
            if (esRuc && datos.razon_social) nuevoCliente.value.nombre = datos.razon_social
        }
    } catch {
        // consulta opcional
    } finally {
        consultandoDoc.value = false
    }
}

async function guardarCliente() {
    guardandoCliente.value = true
    erroresCliente.value = {}
    try {
        const r = await fetch('/pos/clientes', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-XSRF-TOKEN': decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? ''),
            },
            body: JSON.stringify({
                tipo_documento_codigo: nuevoCliente.value.tipo_documento_codigo,
                numero_documento: nuevoCliente.value.numero_documento || null,
                nombre: nuevoCliente.value.nombre,
                telefono: nuevoCliente.value.telefono || null,
                limite_credito: nuevoCliente.value.limite_credito === '' ? 0 : Number(nuevoCliente.value.limite_credito),
                // solo con la opción de retenciones; un agente de retención siempre tiene RUC
                ...(retencionActiva.value ? { agente_retencion: nuevoCliente.value.tipo_documento_codigo === '6' && !!nuevoCliente.value.agente_retencion } : {}),
            }),
        })
        const datos = await r.json()
        if (!r.ok) {
            erroresCliente.value = datos.errors ?? { nombre: [datos.message ?? 'No se pudo guardar.'] }
            return
        }
        elegirCliente(datos)
        modalCliente.value = false
    } finally {
        guardandoCliente.value = false
    }
}

// ================= cobro =================
const modalCobro = ref(false)
const tipoComprobante = ref('00')
const canalVenta = ref('tienda')
const condicion = ref('contado') // contado | credito
const recibido = ref('')
const inputRecibido = ref(null)
const procesando = ref(false)

// lineas de pago: permite mixtos ("20 en efectivo y 15 por Yape")
const pagos = ref([])

// una venta en dólares se paga solo con medios en dólares; una en soles, con los de siempre
const mediosVenta = computed(() => (enDolares.value ? props.mediosPagoUsd : props.mediosPago))
const medioEfectivo = computed(() => (enDolares.value ? 'efectivo_usd' : 'efectivo'))
const medioDe = (codigo) => mediosVenta.value.find((m) => m.codigo === codigo)

// fichas de método de pago, en el orden en que más se usan
const ORDEN_MEDIOS = ['efectivo', 'yape', 'plin', 'tarjeta', 'transferencia', 'efectivo_usd', 'transferencia_usd', 'deposito_usd']
const ICONO_MEDIO = { efectivo: Banknote, yape: Smartphone, plin: Smartphone, tarjeta: CreditCard, transferencia: Landmark, efectivo_usd: Banknote, transferencia_usd: Landmark, deposito_usd: Landmark }
const NOMBRE_CORTO = { transferencia: 'Transferencia', transferencia_usd: 'Transf. US$' }
// en la rejilla de cinco fichas del abono no entra "Transferencia"
const NOMBRE_ABONO = { transferencia: 'Transf.', transferencia_usd: 'Transf. US$' }
const BILLETERAS = ['yape', 'plin']
const mediosOrdenados = computed(() =>
    [...mediosVenta.value].sort((a, b) => {
        const [ia, ib] = [ORDEN_MEDIOS.indexOf(a.codigo), ORDEN_MEDIOS.indexOf(b.codigo)]
        return (ia < 0 ? 99 : ia) - (ib < 0 ? 99 : ib)
    }),
)

// entrega de un pedido: el adelanto ya recibido se descuenta y hoy solo se cobra el saldo
const adelantoAplicado = computed(() => (pedidoEnVenta.value ? Math.min(Number(pedidoEnVenta.value.adelanto ?? 0), total.value) : 0))
// lo que se cobra según el carrito, antes de elegir comprobante (la detracción se decide en el cobro)
const aCobrarCarrito = computed(() => Math.round((total.value - adelantoAplicado.value) * 100) / 100)

// ---- detracción (opción de la empresa; solo en facturas) ----
// En una factura sujeta a detracción el cliente deposita una parte en el Banco de la Nación (siempre en soles y
// sin céntimos) y al negocio le paga el resto: pagos, vuelto, abono y deuda trabajan con ese neto.
// Aquí solo se calcula la vista previa, con la misma regla que el servidor, que es quien decide los importes.
const detraccionActiva = computed(() => !!props.detraccion?.activo)
const puedeAjustarDetraccion = computed(() => detraccionActiva.value && !!props.detraccion?.puedeAjustar)
const catalogoDetraccion = computed(() => (detraccionActiva.value ? props.detraccion.catalogo ?? [] : []))
const tipoDetraccion = (codigo) => catalogoDetraccion.value.find((d) => d.codigo === codigo)
const nombreDetraccion = (codigo) => `${codigo} ${tipoDetraccion(codigo)?.nombre ?? ''}`.trim()
const minimoDetraccion = (codigo) => Number(tipoDetraccion(codigo)?.minimo ?? 700)
const porcentajeTexto = (n) => `${Number(Number(n).toFixed(2))} %`
// redondeos como los del servidor: se limpia el ruido del punto flotante para que un .5 exacto suba
const redondeoEntero = (n) => Math.round(Number(Number(n).toFixed(6)))
const redondeoCentimos = (n) => Math.round(Number(`${Number(n).toFixed(6)}e2`)) / 100

// el código y el porcentaje salen del catálogo recién cargado (el carrito guardado puede ser de antes)
const detraccionPorProducto = computed(() => {
    const mapa = new Map()
    if (!detraccionActiva.value) return mapa
    for (const p of props.productos) {
        if (p.detraccion_codigo) mapa.set(p.id, { codigo: p.detraccion_codigo, porcentaje: Number(p.detraccion_porcentaje) })
    }
    return mapa
})
// tipos de detracción presentes en el carrito, cada uno con su porcentaje más alto
const codigosDetraccion = computed(() => {
    const porCodigo = new Map()
    if (!detraccionPorProducto.value.size) return []
    for (const item of carrito.value) {
        const d = detraccionPorProducto.value.get(item.producto.id)
        if (d) porCodigo.set(d.codigo, Math.max(porCodigo.get(d.codigo) ?? 0, d.porcentaje))
    }
    return [...porCodigo].map(([codigo, porcentaje]) => ({ codigo, porcentaje })).sort((a, b) => a.codigo.localeCompare(b.codigo))
})
const esFacturaConDetraccion = computed(() => detraccionActiva.value && tipoComprobante.value === '01' && !faltaTipoCambio.value)
const totalEnSoles = computed(() => aSoles(total.value))
// lo que el cajero decidió en este cobro: null = lo que salga solo · { aplicar: false } · { aplicar: true, codigo, porcentaje }
const ajusteDetraccion = ref(null)
// solo cuentan los tipos cuyo mínimo supera esta factura: por debajo no hay detracción ni nada que elegir
const codigosSobreMinimo = computed(() => codigosDetraccion.value.filter((c) => totalEnSoles.value > minimoDetraccion(c.codigo)))
// dos tipos en la misma factura: SUNAT admite uno solo, hay que elegir (o separar la venta)
const mezclaDetraccion = computed(() => (esFacturaConDetraccion.value && codigosSobreMinimo.value.length > 1 ? codigosSobreMinimo.value : null))
const mezclaPendiente = computed(() => !!mezclaDetraccion.value && ajusteDetraccion.value === null)
const detraccionAutomatica = computed(() => {
    if (!esFacturaConDetraccion.value || codigosSobreMinimo.value.length !== 1) return null
    return codigosSobreMinimo.value[0]
})
// importes de una detracción con la regla del servidor: lo que se deposita (en soles y sin céntimos), lo que se
// descuenta del cobro en la moneda de la venta (en soles es el mismo entero) y lo que el cliente paga al negocio
function importesDetraccion(porcentaje) {
    const monto = redondeoEntero((totalEnSoles.value * porcentaje) / 100)
    const montoMoneda = enDolares.value ? redondeoCentimos((total.value * porcentaje) / 100) : monto
    return { monto, montoMoneda, neto: Math.round((total.value - montoMoneda) * 100) / 100 }
}
// la detracción de esta venta, con sus importes; null si no lleva
const detraccionVenta = computed(() => {
    if (!esFacturaConDetraccion.value) return null
    const ajuste = ajusteDetraccion.value
    const elegida = ajuste ? (ajuste.aplicar ? ajuste : null) : detraccionAutomatica.value
    if (!elegida || !(totalEnSoles.value > minimoDetraccion(elegida.codigo))) return null
    const porcentaje = Number(elegida.porcentaje)
    return {
        codigo: elegida.codigo,
        nombre: nombreDetraccion(elegida.codigo),
        porcentaje,
        ...importesDetraccion(porcentaje),
    }
})
// se puede agregar a mano si es factura, supera el mínimo y no lleva ninguna
const superaMinimoDetraccion = computed(() => totalEnSoles.value > Math.min(...catalogoDetraccion.value.map((d) => Number(d.minimo)), 700))
const detraccionQuitada = computed(() => esFacturaConDetraccion.value && ajusteDetraccion.value?.aplicar === false && (!!detraccionAutomatica.value || !!mezclaDetraccion.value))
const puedeAgregarDetraccion = computed(() =>
    esFacturaConDetraccion.value && puedeAjustarDetraccion.value && !detraccionVenta.value && !mezclaDetraccion.value && !detraccionQuitada.value && superaMinimoDetraccion.value)
// falta la cuenta del Banco de la Nación: el servidor no emite la factura con detracción
const detraccionSinCuenta = computed(() => !!detraccionVenta.value && !props.detraccion?.cuenta)

// formulario pequeño para elegir tipo y porcentaje (Cambiar / Agregar / elegir entre dos tipos)
const editorDetraccion = ref(null) // { codigo, porcentaje } mientras está abierto
function abrirEditorDetraccion() {
    const actual = detraccionVenta.value ?? mezclaDetraccion.value?.[0] ?? null
    editorDetraccion.value = { codigo: actual?.codigo ?? '', porcentaje: actual ? Number(actual.porcentaje) : '' }
}
// al elegir el tipo se propone su porcentaje: el del producto del carrito o el habitual
function alElegirTipoDetraccion() {
    const e = editorDetraccion.value
    const delCarrito = codigosDetraccion.value.find((c) => c.codigo === e.codigo)
    e.porcentaje = delCarrito?.porcentaje ?? tipoDetraccion(e.codigo)?.porcentaje ?? ''
}
// el editor está a la vista (al pasar a Boleta o Nota de venta se esconde aunque no se haya cerrado)
const editorDetraccionAbierto = computed(() => !!editorDetraccion.value && esFacturaConDetraccion.value && puedeAjustarDetraccion.value && !mezclaPendiente.value)
const gruposCatalogoDetraccion = computed(() => gruposDetraccion(catalogoDetraccion.value))
// vista previa de lo que se está eligiendo en el editor: cuánto paga el cliente y cuánto deposita
const vistaEditorDetraccion = computed(() => {
    const e = editorDetraccion.value
    if (!e || !tipoDetraccion(e.codigo) || !(Number(e.porcentaje) >= 0.01 && Number(e.porcentaje) <= 100)) return null
    return importesDetraccion(Number(e.porcentaje))
})
// un porcentaje tan alto que no deja nada por cobrar no se acepta (el servidor también lo rechaza)
const editorDetraccionValido = computed(() => !!vistaEditorDetraccion.value && vistaEditorDetraccion.value.neto > 0)
function aplicarEditorDetraccion() {
    if (!editorDetraccionValido.value) return
    const e = editorDetraccion.value
    ajusteDetraccion.value = { aplicar: true, codigo: e.codigo, porcentaje: Math.round(Number(e.porcentaje) * 100) / 100 }
    editorDetraccion.value = null
}
function elegirDetraccionDeMezcla(opcion) {
    ajusteDetraccion.value = { aplicar: true, codigo: opcion.codigo, porcentaje: opcion.porcentaje }
    editorDetraccion.value = null
}
function quitarDetraccion() {
    ajusteDetraccion.value = { aplicar: false }
    editorDetraccion.value = null
}
function restablecerDetraccion() {
    ajusteDetraccion.value = null
    editorDetraccion.value = null
}
// lo que viaja al servidor: solo si el cajero ajustó algo en una factura (si no, el servidor la aplica sola)
const detraccionParaEnviar = computed(() => {
    const ajuste = ajusteDetraccion.value
    if (!esFacturaConDetraccion.value || !ajuste) return null
    return ajuste.aplicar ? { aplicar: true, codigo: ajuste.codigo, porcentaje: ajuste.porcentaje } : { aplicar: false }
})

// ---- retención del IGV (opción de la empresa; solo en facturas a un cliente que es agente de retención) ----
// El cliente se queda con el 3 % del importe gravado para pagarlo a SUNAT a nombre del negocio, y al negocio le paga
// el resto: pagos, vuelto, abono y deuda trabajan con ese neto. Nunca va junto con la detracción (que se mira primero).
// Aquí solo se calcula la vista previa, con la misma regla que el servidor, que es quien decide los importes.
const retencionActiva = computed(() => !!props.retencion?.activo)
const puedeAjustarRetencion = computed(() => retencionActiva.value && !!props.retencion?.puedeAjustar)
const clienteEsAgente = computed(() => retencionActiva.value && !!clienteSeleccionado.value?.agente_retencion)
// lo que el cajero decidió en este cobro: null = lo que salga sola · { aplicar: false } = no aplicarla
const ajusteRetencion = ref(null)
// si el producto está gravado sale del catálogo recién cargado (el carrito guardado puede ser de antes)
const productosGravados = computed(() => new Set(retencionActiva.value ? props.productos.filter((p) => p.gravado).map((p) => p.id) : []))
// base de la retención: el importe (con IGV) de las líneas gravadas; lo exonerado o inafecto no entra
const baseRetencion = computed(() => carrito.value.reduce(
    (suma, i) => suma + (productosGravados.value.has(i.producto.id) ? Math.round(subtotalItem(i) * 100) : 0), 0) / 100)
// la retención que sale sola, con sus importes en la moneda de la venta; null si esta venta no la lleva
const retencionAutomatica = computed(() => {
    if (!clienteEsAgente.value || tipoComprobante.value !== '01' || faltaTipoCambio.value) return null
    // con detracción (o mientras se elige entre dos tipos) no hay retención
    if (detraccionVenta.value || mezclaPendiente.value || editorDetraccionAbierto.value) return null
    if (!(baseRetencion.value > 0) || !(totalEnSoles.value > Number(props.retencion.minimo ?? 700))) return null
    const porcentaje = Number(props.retencion.porcentaje ?? 3)
    const monto = redondeoCentimos((baseRetencion.value * porcentaje) / 100)
    return { porcentaje, base: baseRetencion.value, monto, neto: Math.round((total.value - monto) * 100) / 100 }
})
const retencionQuitada = computed(() => !!retencionAutomatica.value && ajusteRetencion.value?.aplicar === false)
const retencionVenta = computed(() => (retencionQuitada.value ? null : retencionAutomatica.value))
function quitarRetencion() {
    ajusteRetencion.value = { aplicar: false }
}
function restablecerRetencion() {
    ajusteRetencion.value = null
}
// lo que viaja al servidor: solo si el cajero decidió no aplicarla (si no, el servidor la aplica sola)
const retencionParaEnviar = computed(() => (retencionQuitada.value ? { aplicar: false } : null))

// total que el cliente paga al negocio: el de la venta menos lo que deposita por detracción (sin ella, el total)
// (o menos lo que retiene, si la factura lleva retención del IGV)
const totalNeto = computed(() => Math.round((total.value - (detraccionVenta.value?.montoMoneda ?? 0) - (retencionVenta.value?.monto ?? 0)) * 100) / 100)
const aCobrar = computed(() => Math.round((totalNeto.value - adelantoAplicado.value) * 100) / 100)
// pedido cuyo adelanto cabe en el total pero no en lo que el cliente paga con la detracción: el negocio ya recibió
// de más y así no se puede entregar (hay que emitir boleta o no aplicar la detracción). Sin detracción nunca ocurre
// (con retención del IGV pasa lo mismo, con su propio aviso)
const adelantoExcedeNeto = computed(() => (!!detraccionVenta.value || !!retencionVenta.value) && adelantoAplicado.value > totalNeto.value + 0.005)
const avisoAdelantoExcedeNeto = computed(() => (adelantoExcedeNeto.value
    ? (retencionVenta.value
        ? `El adelanto de este pedido (${dinero(adelantoAplicado.value)}) es mayor que lo que el cliente te paga con la retención (${dinero(totalNeto.value)}). Para entregarlo, emite una boleta o no apliques la retención en esta factura.`
        : `El adelanto de este pedido (${dinero(adelantoAplicado.value)}) es mayor que lo que el cliente te paga con la detracción (${dinero(totalNeto.value)}). Para entregarlo, emite una boleta o quita la detracción de esta factura.`)
    : null))
// el adelanto cubre todo: se entrega sin pedir ningún pago
const sinSaldo = computed(() => !!pedidoEnVenta.value && carrito.value.length > 0 && aCobrar.value <= 0.005 && !adelantoExcedeNeto.value)
// no hay pago que pedir: o el adelanto lo cubre todo, o el pedido no se puede entregar así
const sinPagos = computed(() => sinSaldo.value || adelantoExcedeNeto.value)

// pago mixto: varias líneas ("20 en efectivo y 15 por Yape"); si no, un solo medio por el total
const modoMixto = ref(false)
const medioUnico = computed(() => (!modoMixto.value && pagos.value.length === 1 ? pagos.value[0].medio_pago_codigo : null))
const esBilletera = computed(() => BILLETERAS.includes(medioUnico.value))
// con billetera el cliente paga escaneando el QR: el número de operación es opcional
const referenciaObligatoria = (codigo) => !!medioDe(codigo)?.requiere_referencia && !BILLETERAS.includes(codigo)

function elegirMedio(codigo) {
    modoMixto.value = false
    pagos.value = [{ medio_pago_codigo: codigo, monto: Number(aCobrar.value.toFixed(2)), referencia: '' }]
    if (codigo === medioEfectivo.value) {
        recibido.value = aCobrar.value.toFixed(2)
        if (window.matchMedia('(pointer: fine)').matches) {
            nextTick(() => {
                inputRecibido.value?.focus()
                inputRecibido.value?.select()
            })
        }
    }
}

function activarMixto() {
    if (modoMixto.value) return
    modoMixto.value = true
    if (pagos.value.length < 2) agregarPago()
}

// con dos medios, al escribir el monto de uno el otro se completa solo con lo que falta
function completarResto(indice) {
    if (pagos.value.length !== 2) return
    const escrito = Number(pagos.value[indice].monto || 0)
    const resto = Math.round((aCobrar.value - escrito) * 100) / 100
    pagos.value[1 - indice].monto = resto > 0 ? resto : ''
}
const totalPagado = computed(() => pagos.value.reduce((suma, p) => suma + Number(p.monto || 0), 0))
const restante = computed(() => Math.round((aCobrar.value - totalPagado.value) * 100) / 100)

// modo rapido: un solo pago en efectivo -> recibido + vuelto
const esEfectivoSimple = computed(() => !modoMixto.value && pagos.value.length === 1 && pagos.value[0].medio_pago_codigo === medioEfectivo.value)

const vuelto = computed(() => {
    if (!esEfectivoSimple.value || recibido.value === '') return null
    return Math.round((Number(recibido.value) - aCobrar.value) * 100) / 100
})

function agregarPago() {
    const usados = pagos.value.map((p) => p.medio_pago_codigo)
    const libre = mediosVenta.value.find((m) => !usados.includes(m.codigo))
    pagos.value.push({
        medio_pago_codigo: libre?.codigo ?? medioEfectivo.value,
        monto: restante.value > 0 ? restante.value : '',
        referencia: '',
    })
}

function quitarPago(indice) {
    pagos.value.splice(indice, 1)
    // con una sola línea deja de ser mixto: ese medio cobra el total
    if (pagos.value.length === 1) elegirMedio(pagos.value[0].medio_pago_codigo)
}

function lineaValida(pago) {
    if (!(Number(pago.monto) > 0)) return false
    if (referenciaObligatoria(pago.medio_pago_codigo) && !pago.referencia.trim()) return false
    return true
}

// credito disponible del cliente seleccionado
const creditoDisponible = computed(() => {
    const c = clienteSeleccionado.value
    if (!c) return null
    return Math.max(0, Number(c.limite_credito ?? 0) - Number(c.deuda ?? 0))
})

const puedeFiar = computed(() =>
    clienteSeleccionado.value && Number(clienteSeleccionado.value.limite_credito ?? 0) > 0,
)

// crédito con abono: el cliente paga una parte ahora (un solo medio) y solo el saldo queda fiado
const ABONO_VACIO = () => ({ activo: false, monto: '', medio_pago_codigo: medioEfectivo.value, referencia: '' })
const abono = ref(ABONO_VACIO())

// fecha de pago acordada al fiar (opcional): vacía = sin fecha, como siempre
const PLAZOS_CREDITO = [7, 15, 30, 60, 90, 120]
const fechaPago = ref('')
const fechaEnDias = (dias) => fechaLocal(dias)
// pulsar el plazo ya elegido lo quita
const elegirPlazo = (dias) => { fechaPago.value = fechaPago.value === fechaEnDias(dias) ? '' : fechaEnDias(dias) }
// posterior a hoy: SUNAT no acepta una cuota que venza el mismo día de la emisión
const fechaPagoInvalida = computed(() => fechaPago.value !== '' && fechaPago.value <= hoyLocal())
const fechaPagoTexto = computed(() => (fechaPago.value
    ? new Date(`${fechaPago.value}T00:00:00`).toLocaleDateString('es-PE', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })
    : ''))
const inputAbono = ref(null)
const montoAbono = computed(() => (abono.value.activo ? Math.round(Number(abono.value.monto || 0) * 100) / 100 : 0))
const saldoCredito = computed(() => Math.round((totalNeto.value - montoAbono.value) * 100) / 100)
// la línea de crédito del cliente está en soles: una deuda en dólares se compara por su equivalente
const saldoCreditoSoles = computed(() => aSoles(saldoCredito.value))
const abonoCubreTotal = computed(() => abono.value.activo && montoAbono.value >= totalNeto.value - 0.005)
const abonoEsBilletera = computed(() => abono.value.activo && BILLETERAS.includes(abono.value.medio_pago_codigo))
const abonoValido = computed(() => {
    if (!abono.value.activo) return true
    if (!(montoAbono.value > 0) || abonoCubreTotal.value) return false
    return !referenciaObligatoria(abono.value.medio_pago_codigo) || !!abono.value.referencia.trim()
})
// lo que falta escribir no es un error: se muestra como ayuda neutra; el rojo es para montos imposibles
const abonoAyuda = computed(() => {
    if (!abono.value.activo) return null
    if (!(montoAbono.value > 0)) return 'Ingresa cuánto paga ahora.'
    if (!abonoCubreTotal.value && referenciaObligatoria(abono.value.medio_pago_codigo) && !abono.value.referencia.trim()) return 'Ingresa el número de operación del abono.'
    return null
})
const abonoErrorMensaje = computed(() =>
    abono.value.activo && abonoCubreTotal.value ? 'El abono cubre el total: registra la venta al contado.' : null,
)

// al salir del campo queda con dos decimales, como los demás montos del modal
function normalizarMontoAbono() {
    if (abono.value.monto !== '' && Number(abono.value.monto) > 0) abono.value.monto = Number(abono.value.monto).toFixed(2)
}

// la referencia es de un medio concreto: al cambiar de medio no debe quedar pegada al nuevo
function elegirMedioAbono(codigo) {
    if (abono.value.medio_pago_codigo !== codigo) abono.value.referencia = ''
    abono.value.medio_pago_codigo = codigo
}

function alternarAbono() {
    abono.value.activo = !abono.value.activo
    if (abono.value.activo && window.matchMedia('(pointer: fine)').matches) nextTick(() => inputAbono.value?.focus())
}

// la factura solo puede emitirse a un cliente con RUC
const facturaSinRuc = computed(() =>
    tipoComprobante.value === '01' && clienteSeleccionado.value?.tipo_documento_codigo !== '6',
)

const puedeCobrar = computed(() => {
    if (procesando.value || !carrito.value.length || hayDescuentosInvalidos.value || hayFaltaSeries.value) return false
    if (facturaSinRuc.value) return false
    // n.º de orden de compra del cliente mal escrito (solo con la opción): primero se corrige o se borra
    if (ordenClienteInvalida.value) return false
    if (faltaTipoCambio.value || hayPreciosEnCero.value) return false
    // detracción: con dos tipos hay que elegir uno, y sin la cuenta del banco la factura no se emite
    if (mezclaPendiente.value || detraccionSinCuenta.value) return false
    // con el editor de detracción abierto todavía no se sabe qué se va a aplicar: primero Aplicar o Cancelar
    if (editorDetraccionAbierto.value) return false
    // pedido con más adelanto que lo que el cliente paga con la detracción: no se entrega así
    if (adelantoExcedeNeto.value) return false
    if (condicion.value === 'credito') {
        // un pedido con adelanto se entrega al contado (el servidor también lo rechaza)
        if (adelantoAplicado.value > 0) return false
        if (fechaPagoInvalida.value) return false
        return puedeFiar.value && abonoValido.value && saldoCreditoSoles.value <= creditoDisponible.value + 0.001
    }
    // el adelanto del pedido ya cubre el total: se entrega sin pagos
    if (sinSaldo.value) return true
    if (esEfectivoSimple.value) return recibido.value !== '' && Number(recibido.value) >= aCobrar.value - 0.001
    return pagos.value.length > 0 && pagos.value.every(lineaValida) && Math.abs(restante.value) < 0.005
})

function abrirCobro() {
    if (!carrito.value.length || hayFaltantes.value || hayDescuentosInvalidos.value) return
    // en dólares sin tipo de cambio oficial: primero hay que escribirlo (de él salen los precios)
    if (faltaTipoCambio.value) {
        avisarSinStock('Escribe el tipo de cambio de hoy para vender en dólares.', 4000)
        nextTick(() => document.querySelector('[data-tipo-cambio-manual]')?.focus())
        return
    }
    if (hayPreciosEnCero.value) {
        avisarSinStock('Hay productos sin precio en dólares: escríbelo en la línea.', 4000)
        return
    }
    // falta elegir la serie / IMEI de alguna línea: se abre ese selector en vez del cobro
    const sinSerie = carrito.value.find(faltaSerie)
    if (sinSerie) {
        abrirSeries(sinSerie.producto, sinSerie.presentacion)
        return
    }
    // lo normal es que paguen exacto: el recibido ya viene con lo que hay que cobrar y basta confirmar.
    // Queda seleccionado, asi que si pagan con mas se escribe encima sin borrar nada.
    recibido.value = aCobrar.value.toFixed(2)
    condicion.value = 'contado'
    fechaPago.value = ''
    // cada cobro vuelve a Tienda: una venta online no deja marcada la siguiente
    canalVenta.value = 'tienda'
    modoMixto.value = false
    pagos.value = sinPagos.value ? [] : [{ medio_pago_codigo: medioEfectivo.value, monto: Number(aCobrar.value.toFixed(2)), referencia: '' }]
    abono.value = ABONO_VACIO()
    // cada cobro empieza con la detracción que salga sola
    ajusteDetraccion.value = null
    editorDetraccion.value = null
    // y con la retención que salga sola
    ajusteRetencion.value = null
    modalCobro.value = true
    // en el celular no se enfoca: abriria el teclado y taparia el boton de confirmar
    if (!sinSaldo.value && window.matchMedia('(pointer: fine)').matches) {
        nextTick(() => {
            inputRecibido.value?.focus()
            inputRecibido.value?.select()
        })
    }
}

// vuelve a un solo medio por lo que hay que cobrar ahora (con el cobro abierto)
function reiniciarPago() {
    if (!modalCobro.value) return
    recibido.value = aCobrar.value.toFixed(2)
    modoMixto.value = false
    const anterior = pagos.value[0]
    pagos.value = sinPagos.value
        ? []
        : [{ medio_pago_codigo: anterior?.medio_pago_codigo ?? medioEfectivo.value, monto: Number(aCobrar.value.toFixed(2)), referencia: anterior?.referencia ?? '' }]
}

// al aparecer, cambiar o quitarse la detracción (o pasar de Factura a Boleta) cambia lo que se cobra:
// el pago vuelve a un solo medio por el importe nuevo. Sin detracciones este valor es siempre 0 y no pasa nada.
watch(() => detraccionVenta.value?.montoMoneda ?? 0, reiniciarPago)

// lo mismo al aparecer o quitarse la retención del IGV. Sin retenciones este valor es siempre 0 y no pasa nada.
watch(() => retencionVenta.value?.monto ?? 0, reiniciarPago)

// el cliente también se elige dentro del cobro: lo que dependía del anterior se deshace
watch(() => clienteSeleccionado.value?.id, () => {
    if (!modalCobro.value) return
    if (condicion.value === 'credito' && !puedeFiar.value) condicion.value = 'contado'
    ajusteRetencion.value = null
})
// al cambiar de cliente se quita el canje de puntos del anterior y sube lo que hay que cobrar
watch(descuentoPuntos, reiniciarPago)

const ventaExitosa = ref(null) // { mensaje, ticket, venta }
// los navegadores de celular no muestran un PDF dentro de la página (solo un botón "Abrir"):
// ahí no se carga la vista previa y se ofrece abrirlo en otra pestaña
const pantallaChica = useMediaQuery('(max-width: 767px)')
const formCorreoVenta = useForm({ email: '', guardar_en_cliente: false })
const correoVentaEnviado = ref(false)
const inputBuscar = ref(null)

// ---- datos de la venta para el modal ----
const datosVenta = computed(() => ventaExitosa.value?.venta ?? null)
// importes de la venta recién hecha, en la moneda de su comprobante
const dineroVenta = (n) => formatoMoneda(n, datosVenta.value?.moneda)
const idVenta = computed(() => datosVenta.value?.id ?? idComprobanteVenta())

// ---- vista previa PDF ----
const formatosPdf = [
    { v: 'ticket', label: 'Ticket' },
    { v: 'a4', label: 'A4' },
    { v: 'a5', label: 'A5' },
]
const formatoPdf = ref('ticket')
const cargandoPdf = ref(true)
const urlPdf = computed(() => (idVenta.value ? `/comprobantes/${idVenta.value}/${formatoPdf.value}` : null))
watch(urlPdf, () => (cargandoPdf.value = true))

function abrirPdfEnPestana() {
    if (urlPdf.value) window.open(urlPdf.value, '_blank', 'noopener')
}

// ---- estado SUNAT (sondeo cada 2 s, máx ~30 s) ----
const ESTADOS_FINALES = ['aceptado', 'observado', 'rechazado', 'baja_pendiente', 'baja']
const estadoSunat = ref({ estado: null, mensaje: null })
const sondeoTerminado = ref(false)
let timerSondeo = null
let sondeoToken = 0

function detenerSondeo() {
    sondeoToken++
    if (timerSondeo) clearTimeout(timerSondeo)
    timerSondeo = null
}

function iniciarSondeo(id) {
    detenerSondeo()
    const token = sondeoToken
    const inicio = Date.now()
    estadoSunat.value = { estado: null, mensaje: null }
    sondeoTerminado.value = false

    const consultar = async () => {
        try {
            const r = await fetch(`/comprobantes/${id}/estado-sunat`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            })
            if (token !== sondeoToken) return
            if (r.ok) {
                const data = await r.json()
                if (token !== sondeoToken) return
                estadoSunat.value = { estado: data.estado ?? null, mensaje: data.mensaje ?? null }
                if (ESTADOS_FINALES.includes(data.estado)) {
                    sondeoTerminado.value = true
                    return
                }
            }
        } catch {
            if (token !== sondeoToken) return
        }
        if (Date.now() - inicio >= 30000) {
            sondeoTerminado.value = true
            return
        }
        timerSondeo = setTimeout(consultar, 2000)
    }
    consultar()
}

const badgeSunat = computed(() => {
    const { estado, mensaje } = estadoSunat.value
    if (estado === 'aceptado') return { texto: 'Aceptado', clase: 'bg-[#10B981]/10 text-[#047857] ring-[#10B981]/30 dark:text-emerald-400' }
    if (estado === 'observado') return { texto: 'Observado', clase: 'bg-amber-50 text-amber-700 ring-amber-200 dark:bg-amber-950/40 dark:text-amber-400 dark:ring-amber-900' }
    if (estado === 'rechazado') return { texto: 'Rechazado', clase: 'bg-red-50 text-red-700 ring-red-200 dark:bg-red-950/40 dark:text-red-400 dark:ring-red-900', detalle: mensaje }
    if (estado === 'baja_pendiente') return { texto: 'Baja pendiente', clase: 'bg-amber-50 text-amber-700 ring-amber-200 dark:bg-amber-950/40 dark:text-amber-400 dark:ring-amber-900' }
    if (estado === 'baja') return { texto: 'De baja', clase: 'bg-red-50 text-red-700 ring-red-200 dark:bg-red-950/40 dark:text-red-400 dark:ring-red-900' }
    if (!sondeoTerminado.value) return { texto: 'Enviando…', clase: 'bg-slate-100 text-[#64748B] ring-[#E2E8F0] dark:bg-neutral-800 dark:text-neutral-400 dark:ring-neutral-700', spinner: true }
    return {
        texto: 'Pendiente',
        clase: 'bg-amber-50 text-amber-700 ring-amber-200 dark:bg-amber-950/40 dark:text-amber-400 dark:ring-amber-900',
        detalle: 'Se reintentará automáticamente.',
    }
})

// ---- WhatsApp ----
const telefonoVenta = ref('')
const errorTelefono = ref('')

function limpiarTelefono(t) {
    let d = String(t ?? '').replace(/\D/g, '')
    if (d.length === 11 && d.startsWith('51')) d = d.slice(2)
    return d
}

function enviarWhatsapp() {
    errorTelefono.value = ''
    const numero = limpiarTelefono(telefonoVenta.value)
    if (!/^9\d{8}$/.test(numero)) {
        errorTelefono.value = 'Número de celular no válido'
        return
    }
    const v = datosVenta.value ?? {}
    const tipo = String(v.tipo ?? 'comprobante').toLowerCase()
    const texto = `Hola, gracias por tu compra en ${v.empresa ?? ''}. Aquí está tu ${tipo} ${v.numero ?? ''} por ${formatoMoneda(v.total, v.moneda)}: ${v.enlace_publico ?? ''}`
    window.open(`https://wa.me/51${numero}?text=${encodeURIComponent(texto)}`, '_blank', 'noopener')
}

// al abrir / cerrar el modal
watch(ventaExitosa, (v) => {
    detenerSondeo()
    if (!v) return
    formatoPdf.value = 'ticket'
    cargandoPdf.value = true
    errorTelefono.value = ''
    telefonoVenta.value = limpiarTelefono(v.venta?.cliente_telefono)
    const id = v.venta?.id ?? idComprobanteVenta()
    if (v.venta?.electronico && id) iniciarSondeo(id)
})
onBeforeUnmount(detenerSondeo)

function nuevaVenta() {
    ventaExitosa.value = null
    nextTick(() => inputBuscar.value?.focus())
}

// En modo directa el ticket sale solo al registrar la venta (una vez por venta)
let ticketAutoImpreso = null
watch(ventaExitosa, (v) => {
    if (!v?.ticket || modoImpresion.value !== 'directa') return
    if (ticketAutoImpreso === v.ticket) return
    ticketAutoImpreso = v.ticket
    imprimirTicket(v.ticket)
})

function idComprobanteVenta() {
    // los ids son UUID
    return ventaExitosa.value?.ticket?.match(/\/comprobantes\/([^/]+)\/ticket/)?.[1] ?? null
}

function enviarCorreoVenta() {
    const id = idComprobanteVenta()
    if (!id) return
    formCorreoVenta.post(`/comprobantes/${id}/correo`, {
        preserveScroll: true,
        onSuccess: () => {
            if (page.props.flash?.error) return
            correoVentaEnviado.value = true
        },
    })
}

function cobrar() {
    if (!puedeCobrar.value) return
    procesando.value = true

    const esCredito = condicion.value === 'credito'

    router.post('/pos/ventas', {
        clave: claveVenta.value,
        canal_venta: usaCanalVenta.value ? canalVenta.value : null,
        tipo_comprobante_codigo: tipoComprobante.value,
        // venta en dólares: precios y pagos van en dólares (en soles no se envía nada nuevo)
        // tipo_cambio_visto: el que usó esta pantalla para los precios; si el del servidor ya es otro, avisa en vez de registrar
        ...(enDolares.value ? { moneda: 'USD', tipo_cambio_manual: props.tipoCambio ? null : tcManualValido.value, tipo_cambio_visto: tcVenta.value } : {}),
        cliente_id: clienteSeleccionado.value?.id ?? null,
        // entrega de un pedido: el servidor suma el adelanto por su cuenta; aquí solo van los pagos del saldo
        pedido_id: pedidoEnVenta.value?.id ?? null,
        // (una cotización en dólares cargada en soles porque la empresa ya no vende en dólares no queda como vendida)
        cotizacion_id: pedidoEnVenta.value || cotizacionEnVenta.value?.otraMoneda ? null : (cotizacionEnVenta.value?.id ?? null),
        puntos_canjeados: puntosCanjeados.value,
        es_credito: esCredito,
        // fecha de pago acordada: solo al crédito y solo si se eligió
        ...(esCredito && fechaPago.value ? { fecha_vencimiento: fechaPago.value } : {}),
        // fiado con abono: lo que paga ahora se registra como cobro y solo el saldo queda de deuda
        abono: esCredito && abono.value.activo
            ? {
                medio_pago_codigo: abono.value.medio_pago_codigo,
                monto: Number(montoAbono.value.toFixed(2)),
                referencia: abono.value.referencia.trim() || null,
            }
            : null,
        // detracción: solo viaja si el cajero la cambió, la quitó o la agregó en una factura
        ...(detraccionParaEnviar.value ? { detraccion: detraccionParaEnviar.value } : {}),
        // retención del IGV: solo viaja si el cajero decidió no aplicarla
        ...(retencionParaEnviar.value ? { retencion: retencionParaEnviar.value } : {}),
        // n.º de orden de compra del cliente: solo viaja si la empresa tiene la opción y se escribió
        ...(ordenClienteLimpia.value ? { orden_compra_cliente: ordenClienteLimpia.value } : {}),
        ...(datoExtraLimpio.value ? { dato_extra: datoExtraLimpio.value } : {}),
        items: carrito.value.map((i) => ({
            presentacion_id: i.presentacion.id,
            cantidad: Number(i.cantidad),
            // en dólares el precio va siempre (la lista está en soles); en soles, solo si se cambió
            precio_unitario: enDolares.value ? precioUnitario(i) : precioManual(i),
            // incluye la parte del canje de puntos que le toca a la linea
            descuento: descuentoTotalItem(i) > 0 ? Number(descuentoTotalItem(i).toFixed(2)) : 0,
            // solo en productos que controlan serie / IMEI: el id de cada unidad que se entrega
            ...(conSerie(i) ? { series: (i.series ?? []).map((s) => s.id) } : {}),
            // descripción escrita para esta venta y "guardar también en el producto" (solo con la opción)
            ...(props.descripcionVenta && i.descripcion ? { descripcion: i.descripcion } : {}),
            ...(props.descripcionVenta && i.guardar ? { guardar: true } : {}),
        })),
        pagos: esCredito || sinSaldo.value
            ? []
            : esEfectivoSimple.value
                ? [{ medio_pago_codigo: medioEfectivo.value, monto: Number(aCobrar.value.toFixed(2)), referencia: null }]
                : pagos.value.map((p) => ({
                    medio_pago_codigo: p.medio_pago_codigo,
                    monto: Number(Number(p.monto).toFixed(2)),
                    referencia: p.referencia.trim() || null,
                })),
    }, {
        preserveScroll: true,
        onSuccess: () => {
            // solo limpiamos si la venta fue aceptada (flash success)
            if (page.props.flash?.success) {
                const venta = page.props.flash.venta ?? null
                const emailCliente = venta?.cliente_email ?? clienteSeleccionado.value?.email ?? ''
                carrito.value = []
                clienteSeleccionado.value = null
                cotizacionEnVenta.value = null
                pedidoEnVenta.value = null
                // el n.º de orden de compra del cliente era de esta venta: la siguiente empieza sin él
                ordenCompraCliente.value = ''
                datoExtraValor.value = ''
                avisoPedido.value = ''
                // cada venta empieza en soles: una venta en dólares no deja marcada la siguiente
                moneda.value = 'PEN'
                // el tipo de cambio escrito a mano fue para esta venta
                tcManual.value = ''
                modalCobro.value = false
                formCorreoVenta.clearErrors()
                formCorreoVenta.email = emailCliente
                formCorreoVenta.guardar_en_cliente = false
                correoVentaEnviado.value = false
                ventaExitosa.value = {
                    mensaje: page.props.flash.success,
                    ticket: page.props.flash.ticket ?? null,
                    venta,
                }
                return
            }
            // doble venta: otra caja se llevó una de las unidades. Se cierra el cobro y se pide elegir otra
            const serieVendida = page.props.flash?.error?.match(/La serie (\S+) ya no está disponible/)?.[1]
            if (serieVendida && quitarSerieVendida(serieVendida)) {
                // el aviso del servidor ya dice qué serie fue: aquí solo se cierra el cobro y suena
                modalCobro.value = false
                pitido('error')
            }
        },
        onFinish: () => (procesando.value = false),
    })
}

// ---- fila de categorias: flechas en vez de barra de desplazamiento ----
const filaCategorias = ref(null)
const puedeIzquierda = ref(false)
const puedeDerecha = ref(false)

function actualizarFlechas() {
    const el = filaCategorias.value
    if (!el) return
    puedeIzquierda.value = el.scrollLeft > 4
    puedeDerecha.value = el.scrollLeft + el.clientWidth < el.scrollWidth - 4
}

function desplazarCategorias(direccion) {
    const el = filaCategorias.value
    if (!el) return
    el.scrollBy({ left: direccion * Math.max(200, el.clientWidth * 0.7), behavior: 'smooth' })
}

useResizeObserver(filaCategorias, actualizarFlechas)

const claseInput =
    'h-10 w-full rounded-xl border border-stone-300 bg-white px-3 text-sm placeholder-neutral-400 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/30 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:placeholder-neutral-500'
</script>

<template>
    <AppLayout titulo="Punto de venta">
        <div class="-m-4 min-h-[calc(100vh-4rem)] bg-[#F8FAFC] p-4 sm:-m-6 sm:p-6 dark:bg-transparent">
        <!-- Sin caja abierta -->
        <div v-if="!apertura" class="mx-auto max-w-md rounded-2xl border border-stone-200 bg-white p-8 text-center dark:border-neutral-800 dark:bg-neutral-900">
            <div class="mx-auto mb-4 grid size-12 place-items-center rounded-xl bg-amber-100 text-amber-600 dark:bg-amber-950/60 dark:text-amber-400">
                <LockOpen class="size-6" />
            </div>
            <h2 class="text-lg font-semibold tracking-tight">Necesitas abrir caja</h2>
            <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
                Para registrar ventas primero abre tu turno de caja con el efectivo inicial.
            </p>
            <Link
                href="/caja"
                class="mt-5 inline-flex h-10 items-center justify-center gap-2 rounded-xl bg-emerald-600 px-5 text-sm font-semibold text-white transition-colors hover:bg-emerald-700"
            >
                Ir a caja
            </Link>
        </div>

        <!-- POS -->
        <div v-else class="grid items-start gap-4 xl:grid-cols-[minmax(0,1fr)_400px]" :class="carrito.length ? 'pb-24 xl:pb-0' : ''">
            <!-- ============ Catálogo ============ -->
            <!-- min-w-0: la fila de categorias hace scroll propio en vez de ensanchar la pagina -->
            <div class="min-w-0">
                <div class="relative">
                    <Search class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-neutral-400" />
                    <input
                        ref="inputBuscar"
                        v-model="buscar"
                        type="text"
                        placeholder="Buscar o escanear código de barras... (Enter agrega)"
                        :class="puedeEscanear ? 'pr-12' : 'pr-4'"
                        class="h-11 w-full rounded-xl border border-stone-200 bg-white pl-10 text-sm placeholder-neutral-400 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/30 focus:outline-none dark:border-neutral-800 dark:bg-neutral-900 dark:placeholder-neutral-500"
                        autofocus
                        @keyup.enter="alPresionarEnter"
                    />
                    <button
                        v-if="puedeEscanear"
                        type="button"
                        class="absolute top-1/2 right-1.5 grid size-9 -translate-y-1/2 place-items-center rounded-lg bg-indigo-600 text-white hover:bg-indigo-700 dark:bg-emerald-600 dark:hover:bg-emerald-700"
                        aria-label="Escanear con la cámara"
                        title="Escanear con la cámara"
                        @click="escanerAbierto = true"
                    >
                        <ScanBarcode class="size-5" />
                    </button>
                </div>
                <EscanerCamara
                    v-if="puedeEscanear"
                    :abierto="escanerAbierto"
                    :al-leer="leerCodigoCamara"
                    @cerrar="escanerAbierto = false"
                >
                    <!-- el carrito queda a la vista bajo la cámara mientras se escanea -->
                    <div class="mb-2 flex items-center justify-between gap-2 px-1">
                        <p class="flex items-center gap-2 text-base font-semibold">
                            Carrito actual
                            <span class="rounded-full bg-stone-200 px-2 py-0.5 text-xs font-medium text-neutral-600 dark:bg-neutral-800 dark:text-neutral-300">
                                {{ carrito.length }} {{ carrito.length === 1 ? 'item' : 'items' }}
                            </span>
                        </p>
                        <button
                            v-if="carrito.length"
                            type="button"
                            class="inline-flex items-center gap-1 rounded-lg px-2 py-1 text-sm font-medium text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-950/40"
                            @click="vaciarCarrito"
                        >
                            <Trash2 class="size-4" />
                            Vaciar
                        </button>
                    </div>
                    <p v-if="!carrito.length" class="rounded-2xl border border-dashed border-stone-300 px-4 py-8 text-center text-sm text-neutral-500 dark:border-neutral-700 dark:text-neutral-400">
                        Aún no hay productos.<br />Apunta la cámara a un código de barras.
                    </p>
                    <div class="space-y-2">
                        <div
                            v-for="(item, i) in carrito"
                            :id="`escaner-item-${item.presentacion.id}`"
                            :key="claveLinea(item)"
                            class="flex items-center gap-3 rounded-2xl border bg-white p-2.5 transition-colors dark:bg-neutral-900"
                            :class="ultimoEscaneado === item.presentacion.id
                                ? 'border-emerald-400 ring-2 ring-emerald-400/25'
                                : 'border-stone-200 dark:border-neutral-800'"
                        >
                            <div class="grid size-12 shrink-0 place-items-center overflow-hidden rounded-xl bg-[#F8FAFC] text-[#CBD5E1] dark:bg-neutral-800 dark:text-neutral-600">
                                <img v-if="item.producto.imagen_url" :src="item.producto.imagen_url" :alt="item.producto.nombre" class="size-full bg-white object-contain" />
                                <Package v-else class="size-5" />
                            </div>
                            <div class="min-w-0 flex-1">
                                <p class="truncate text-sm font-semibold">{{ nombreLinea(item) }}</p>
                                <p class="truncate text-xs text-neutral-500 dark:text-neutral-400">
                                    {{ dinero(precioUnitario(item)) }} c/u<template v-if="item.producto.presentaciones.length > 1"> · {{ item.presentacion.nombre }}</template>
                                </p>
                                <SeriesDeLinea v-if="conSerie(item)" class="mt-1" :series="item.series ?? []" :cantidad="Number(item.cantidad)" @elegir="abrirSeries(item.producto, item.presentacion)" />
                                <div v-else class="mt-1 flex items-center gap-1">
                                    <button
                                        type="button"
                                        class="grid size-8 place-items-center rounded-lg border border-stone-200 dark:border-neutral-700"
                                        aria-label="Restar uno"
                                        @click="Number(item.cantidad) <= 1 ? quitar(i) : (item.cantidad = Number(item.cantidad) - 1)"
                                    >
                                        <Minus class="size-3.5" />
                                    </button>
                                    <span class="min-w-8 text-center text-sm font-semibold">{{ item.cantidad }}</span>
                                    <button
                                        type="button"
                                        class="grid size-8 place-items-center rounded-lg border border-stone-200 dark:border-neutral-700"
                                        aria-label="Sumar uno"
                                        @click="item.cantidad = Number(item.cantidad) + 1"
                                    >
                                        <Plus class="size-3.5" />
                                    </button>
                                </div>
                                <p v-if="faltaStock(item)" class="mt-1 text-xs font-medium text-red-600 dark:text-red-400">
                                    Stock insuficiente ({{ item.producto.stock }} disp.)
                                </p>
                            </div>
                            <div class="flex shrink-0 flex-col items-end gap-1.5 self-stretch">
                                <button
                                    type="button"
                                    class="grid size-8 place-items-center rounded-lg text-red-500 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-950/40"
                                    :aria-label="`Quitar ${item.producto.nombre} del carrito`"
                                    @click="quitar(i)"
                                >
                                    <Trash2 class="size-4" />
                                </button>
                                <p class="mt-auto text-base font-bold">{{ dinero(subtotalItem(item)) }}</p>
                            </div>
                        </div>
                    </div>

                    <template #pie="{ cerrar }">
                        <div class="flex items-center gap-2">
                            <div class="min-w-0 flex-1 px-1">
                                <p class="text-xs text-neutral-500 dark:text-neutral-400">Total · {{ unidadesCarrito }} {{ unidadesCarrito === 1 ? 'unidad' : 'unidades' }}</p>
                                <p class="text-lg leading-tight font-bold tracking-tight">{{ dinero(total) }}</p>
                            </div>
                            <button
                                type="button"
                                class="h-11 shrink-0 rounded-xl border border-stone-300 px-4 text-sm font-medium dark:border-neutral-700"
                                @click="cerrar"
                            >
                                Listo
                            </button>
                            <button
                                type="button"
                                class="inline-flex h-11 shrink-0 items-center gap-2 rounded-xl bg-emerald-600 px-5 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50"
                                :disabled="!carrito.length || hayFaltantes || hayDescuentosInvalidos"
                                @click="cobrarDesdeEscaner"
                            >
                                <Banknote class="size-4" />
                                Cobrar
                            </button>
                        </div>
                    </template>
                </EscanerCamara>

                <!-- Chips de categorías -->
                <div class="relative mt-3">
                    <button
                        v-show="puedeIzquierda"
                        type="button"
                        class="absolute top-1/2 left-0 z-10 grid size-8 -translate-y-1/2 place-items-center rounded-full border border-[#E2E8F0] bg-white text-[#64748B] shadow-md hover:text-[#4F46E5] dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-300 dark:hover:text-emerald-400"
                        title="Ver categorías anteriores"
                        @click="desplazarCategorias(-1)"
                    >
                        <ChevronLeft class="size-4" />
                    </button>
                    <!-- degradados para indicar que hay mas categorias a los lados -->
                    <div v-show="puedeIzquierda" class="pointer-events-none absolute inset-y-0 left-0 z-[5] w-12 bg-gradient-to-r from-[#F8FAFC] to-transparent dark:from-neutral-950" />
                    <div v-show="puedeDerecha" class="pointer-events-none absolute inset-y-0 right-0 z-[5] w-12 bg-gradient-to-l from-[#F8FAFC] to-transparent dark:from-neutral-950" />
                    <button
                        v-show="puedeDerecha"
                        type="button"
                        class="absolute top-1/2 right-0 z-10 grid size-8 -translate-y-1/2 place-items-center rounded-full border border-[#E2E8F0] bg-white text-[#64748B] shadow-md hover:text-[#4F46E5] dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-300 dark:hover:text-emerald-400"
                        title="Ver más categorías"
                        @click="desplazarCategorias(1)"
                    >
                        <ChevronRight class="size-4" />
                    </button>
                <div
                    ref="filaCategorias"
                    class="flex gap-2 overflow-x-auto scroll-smooth [scrollbar-width:none] [&::-webkit-scrollbar]:hidden"
                    @scroll.passive="actualizarFlechas"
                >
                    <button
                        class="shrink-0 rounded-xl px-3.5 py-1.5 text-sm font-medium transition-colors"
                        :class="categoriaActiva === null
                            ? 'bg-[#4F46E5] text-white dark:bg-emerald-500'
                            : 'border border-[#E2E8F0] bg-white text-[#64748B] hover:bg-[#F1F5F9] hover:text-[#0F172A] dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-300 dark:hover:bg-neutral-800 dark:hover:text-white'"
                        @click="categoriaActiva = null"
                    >
                        Todos
                    </button>
                    <button
                        v-for="c in categorias"
                        :key="c.id"
                        class="shrink-0 rounded-xl px-3.5 py-1.5 text-sm font-medium transition-colors"
                        :class="categoriaActiva === c.id
                            ? 'bg-[#4F46E5] text-white dark:bg-emerald-500'
                            : 'border border-[#E2E8F0] bg-white text-[#64748B] hover:bg-[#F1F5F9] hover:text-[#0F172A] dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-300 dark:hover:bg-neutral-800 dark:hover:text-white'"
                        @click="categoriaActiva = categoriaActiva === c.id ? null : c.id"
                    >
                        {{ c.nombre }}
                    </button>
                </div>
                </div>

                <!-- Grilla de productos -->
                <div v-if="productosFiltrados.length" class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-3 2xl:grid-cols-4">
                    <template v-for="p in productosVisibles" :key="p.id">
                    <!-- modelo con variantes (tallas y colores): una sola tarjeta que abre su cuadro -->
                    <div
                        v-if="p.esModelo"
                        role="button"
                        tabindex="0"
                        class="group cursor-pointer overflow-hidden rounded-2xl border border-[#E2E8F0] bg-white text-left shadow-sm shadow-slate-900/[0.03] transition-all hover:border-[#4F46E5] hover:shadow-md dark:border-neutral-800 dark:bg-neutral-900 dark:shadow-none dark:hover:border-emerald-600"
                        :class="p.agotado ? 'opacity-60' : ''"
                        :data-tarjeta-modelo="p.nombre"
                        :data-modelo-id="p.grupoId"
                        :aria-label="`${p.nombre}: elegir entre ${p.variantes.length} variantes`"
                        @click="abrirSelector(p)"
                        @keyup.enter="abrirSelector(p)"
                    >
                        <div class="relative aspect-[4/3] w-full overflow-hidden bg-[#F8FAFC] dark:bg-neutral-800">
                            <img
                                v-if="p.imagen_url"
                                :src="p.imagen_url"
                                :alt="p.nombre"
                                loading="lazy"
                                class="size-full bg-white object-contain transition-transform duration-200 group-hover:scale-105"
                            />
                            <div v-else class="grid size-full place-items-center text-[#CBD5E1] dark:text-neutral-600">
                                <Layers class="size-10" />
                            </div>
                            <span
                                v-if="p.controla_stock"
                                class="absolute top-2 right-2 rounded-full px-2 py-0.5 text-[11px] font-semibold shadow-sm"
                                :class="p.agotado
                                    ? 'bg-red-600 text-white'
                                    : 'bg-white/90 text-neutral-600 backdrop-blur-sm dark:bg-neutral-900/80 dark:text-neutral-300'"
                                data-modelo-stock
                            >
                                {{ p.stock }} disp.
                            </span>
                            <span
                                class="absolute bottom-2 left-2 inline-flex items-center gap-1 rounded-lg bg-white/90 px-1.5 py-0.5 text-[11px] font-medium text-neutral-600 shadow-sm backdrop-blur-sm dark:bg-neutral-900/80 dark:text-neutral-300"
                                data-distintivo-variantes
                            >
                                <Layers class="size-3" />
                                {{ p.variantes.length }} variantes
                            </span>
                        </div>
                        <div class="p-3">
                            <p class="line-clamp-2 min-h-10 text-sm font-medium text-[#0F172A] dark:text-neutral-100">{{ p.nombre }}</p>
                            <p class="mt-1 flex min-h-7 items-baseline gap-1 pt-0.5 text-base font-bold tracking-tight text-emerald-700 dark:text-emerald-400" data-modelo-precio>
                                <span v-if="!p.precioIgual" class="text-xs font-medium text-neutral-500 dark:text-neutral-400">desde</span>{{ precioCatalogo(p.precioMin) }}
                            </p>
                        </div>
                    </div>
                    <div
                        v-else
                        role="button"
                        tabindex="0"
                        class="group overflow-hidden rounded-2xl border border-[#E2E8F0] bg-white text-left shadow-sm shadow-slate-900/[0.03] transition-all dark:border-neutral-800 dark:bg-neutral-900 dark:shadow-none"
                        :class="p.controla_stock && p.stock <= 0
                            ? 'cursor-not-allowed opacity-60'
                            : 'cursor-pointer hover:border-[#4F46E5] hover:shadow-md dark:hover:border-emerald-600'"
                        @click="agregar(p)"
                        @keyup.enter="agregar(p)"
                    >
                        <!-- Imagen -->
                        <div class="relative aspect-[4/3] w-full overflow-hidden bg-[#F8FAFC] dark:bg-neutral-800">
                            <img
                                v-if="p.imagen_url"
                                :src="p.imagen_url"
                                :alt="p.nombre"
                                loading="lazy"
                                class="size-full bg-white object-contain transition-transform duration-200 group-hover:scale-105"
                            />
                            <div v-else class="grid size-full place-items-center text-[#CBD5E1] dark:text-neutral-600">
                                <Package class="size-10" />
                            </div>
                            <span
                                v-if="p.controla_stock"
                                class="absolute top-2 right-2 rounded-full px-2 py-0.5 text-[11px] font-semibold shadow-sm"
                                :class="p.stock <= 0
                                    ? 'bg-red-600 text-white'
                                    : 'bg-white/90 text-neutral-600 backdrop-blur-sm dark:bg-neutral-900/80 dark:text-neutral-300'"
                            >
                                {{ p.stock }} disp.
                            </span>
                        </div>
                        <!-- Datos -->
                        <div class="p-3">
                            <p class="line-clamp-2 min-h-10 text-sm font-medium text-[#0F172A] dark:text-neutral-100">{{ p.nombre }}</p>
                            <div class="mt-1 flex items-center justify-between gap-2">
                                <p class="text-base font-bold tracking-tight text-emerald-700 dark:text-emerald-400">
                                    {{ precioCatalogo(presentacionDefault(p)?.precio_venta) }}
                                </p>
                                <button
                                    v-if="puede('stock.costos')"
                                    class="grid size-7 shrink-0 place-items-center rounded-lg text-neutral-400 hover:bg-stone-100 hover:text-emerald-600 dark:hover:bg-neutral-800 dark:hover:text-emerald-400"
                                    title="Últimas compras y ventas"
                                    @click.stop="verHistorial(p)"
                                >
                                    <History class="size-4" />
                                </button>
                            </div>
                        </div>
                    </div>
                    </template>
                </div>
                <div v-else class="mt-10 text-center text-sm text-neutral-500 dark:text-neutral-400">
                    No se encontraron productos.
                </div>
                <div v-if="hayMasProductos" ref="centinela" class="flex justify-center py-5">
                    <button
                        type="button"
                        class="rounded-xl border border-[#E2E8F0] bg-white px-4 py-2 text-xs font-medium text-[#64748B] hover:bg-[#F1F5F9] dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-400"
                        @click="cargarMasProductos"
                    >
                        Mostrando {{ productosVisibles.length }} de {{ tarjetas.length }} · ver más
                    </button>
                </div>

                <!-- Aviso de stock agotado -->
                <Teleport to="body">
                    <Transition
                        enter-active-class="transition duration-150"
                        enter-from-class="translate-y-2 opacity-0"
                        leave-active-class="transition duration-150"
                        leave-to-class="translate-y-2 opacity-0"
                    >
                        <div
                            v-if="avisoSinStock"
                            class="fixed bottom-6 left-1/2 z-50 -translate-x-1/2 rounded-xl bg-red-600 px-4 py-2.5 text-sm font-medium text-white shadow-lg"
                        >
                            {{ avisoSinStock }}
                        </div>
                    </Transition>
                </Teleport>
            </div>

            <!-- ============ Carrito ============ -->
            <div ref="seccionCarrito" class="scroll-mt-20 rounded-2xl border border-stone-200 bg-white xl:sticky xl:top-20 dark:border-neutral-800 dark:bg-neutral-900">
                <!-- Cliente -->
                <div class="border-b border-stone-200 p-4 dark:border-neutral-800">
                    <SelectorCliente
                        v-model:busqueda="buscarCliente"
                        :cliente="clienteSeleccionado"
                        :resultados="modalCobro ? [] : resultadosCliente"
                        :es-agente="clienteEsAgente"
                        :puede-crear="puede('clientes.gestionar')"
                        @elegir="elegirCliente"
                        @quitar="clienteSeleccionado = null"
                        @nuevo="abrirModalCliente"
                        :recientes="recientesCliente"
                        @abrir="abrirCliente"
                        @cerrar="cerrarCliente"
                    />

                    <!-- Puntos del cliente: cuántos tiene, cuántos gana y el canje como descuento -->
                    <div
                        v-if="clienteSeleccionado && puntos"
                        class="mt-3 flex items-center justify-between gap-3 rounded-xl border px-3 py-2"
                        :class="puntosCanjeados > 0
                            ? 'border-amber-300 bg-amber-50 dark:border-amber-500/40 dark:bg-amber-500/10'
                            : 'border-stone-200 bg-stone-50 dark:border-neutral-800 dark:bg-neutral-950'"
                        data-puntos
                    >
                        <div class="min-w-0 text-xs">
                            <p class="flex items-center gap-1.5 text-sm font-semibold">
                                <Star class="size-3.5 shrink-0 fill-amber-400 text-amber-400" />
                                {{ puntosCliente }} punto{{ puntosCliente === 1 ? '' : 's' }}
                                <span v-if="puntosCliente > 0" class="text-xs font-normal text-neutral-500 dark:text-neutral-400">· valen {{ soles(puntosCliente * puntos.valor) }}</span>
                            </p>
                            <p v-if="puntosCanjeados > 0" class="font-medium text-amber-700 dark:text-amber-300">
                                Usa {{ puntosCanjeados }} punto{{ puntosCanjeados === 1 ? '' : 's' }}: −{{ dinero(descuentoPuntos) }}
                            </p>
                            <p v-else-if="puntosCliente > 0 && puntosCliente < puntos.minimo_canje" class="text-neutral-500 dark:text-neutral-400">
                                Canjea desde {{ puntos.minimo_canje }} puntos
                            </p>
                            <p v-else-if="carrito.length" class="text-neutral-500 dark:text-neutral-400">
                                Con esta compra gana {{ puntosPorGanar }} punto{{ puntosPorGanar === 1 ? '' : 's' }}
                            </p>
                        </div>
                        <button
                            v-if="puntosCanjeables > 0"
                            type="button"
                            class="h-8 shrink-0 rounded-lg px-3 text-xs font-semibold transition-colors"
                            :class="canjeActivo
                                ? 'border border-amber-400 text-amber-800 hover:bg-amber-100 dark:border-amber-500/50 dark:text-amber-200 dark:hover:bg-amber-500/10'
                                : 'bg-amber-500 text-white hover:bg-amber-600'"
                            @click="canjeActivo = !canjeActivo"
                        >
                            {{ canjeActivo ? 'No canjear' : 'Canjear' }}
                        </button>
                    </div>
                </div>

                <!-- Moneda de la venta (solo si la empresa vende también en dólares) -->
                <div
                    v-if="monedaUsd"
                    class="flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-stone-200 px-4 py-2.5 dark:border-neutral-800"
                    data-moneda-venta
                >
                    <div class="inline-flex rounded-xl border border-stone-200 bg-stone-50 p-0.5 dark:border-neutral-700 dark:bg-neutral-950" role="group" aria-label="Moneda de la venta">
                        <button
                            v-for="m in [{ v: 'PEN', nombre: 'Soles' }, { v: 'USD', nombre: 'Dólares' }]"
                            :key="m.v"
                            type="button"
                            class="h-10 min-w-12 rounded-lg px-3 text-sm font-semibold transition-colors disabled:cursor-not-allowed sm:h-8"
                            :class="moneda === m.v
                                ? 'bg-emerald-600 text-white'
                                : 'text-neutral-600 hover:bg-white disabled:opacity-50 disabled:hover:bg-transparent dark:text-neutral-300 dark:hover:bg-neutral-800'"
                            :aria-pressed="moneda === m.v"
                            :disabled="moneda !== m.v && !!monedaBloqueada"
                            :title="moneda !== m.v && monedaBloqueada ? monedaBloqueada : `Vender en ${m.nombre.toLowerCase()}`"
                            :data-moneda="m.v"
                            @click="cambiarMoneda(m.v)"
                        >
                            {{ m.nombre }}
                        </button>
                    </div>
                    <template v-if="enDolares">
                        <span
                            v-if="tipoCambio"
                            class="ml-auto rounded-lg bg-stone-100 px-2.5 py-1.5 text-xs font-medium text-neutral-700 dark:bg-neutral-800 dark:text-neutral-200"
                            title="Tipo de cambio de venta de SUNAT de hoy"
                            data-tipo-cambio
                        >
                            Dólar hoy: <span class="font-semibold tabular-nums">S/ {{ Number(tipoCambio).toFixed(3) }}</span>
                        </span>
                        <label v-else class="ml-auto flex items-center gap-2 text-xs font-medium text-neutral-600 dark:text-neutral-300" data-tipo-cambio>
                            Tipo de cambio
                            <input
                                v-model="tcManual"
                                type="text"
                                inputmode="decimal"
                                autocomplete="off"
                                placeholder="Ej. 3.75"
                                class="h-10 w-24 rounded-xl border bg-white px-2 text-right text-base tabular-nums placeholder:text-neutral-400 focus:outline-none sm:h-9 sm:text-sm dark:bg-neutral-950"
                                :class="tcManualValido
                                    ? 'border-stone-300 focus:border-emerald-500 dark:border-neutral-700'
                                    : 'border-amber-400 focus:border-amber-500 dark:border-amber-500'"
                                aria-label="Tipo de cambio de hoy"
                                data-tipo-cambio-manual
                                @focus="$event.target.select()"
                            />
                        </label>
                        <p v-if="!tcVenta" class="w-full text-xs text-amber-700 dark:text-amber-300" data-tipo-cambio-aviso>
                            Hoy no se pudo traer el tipo de cambio. Escribe cuántos soles vale un dólar (ej. 3.75) para calcular los precios.
                        </p>
                        <p v-else-if="!tipoCambio" class="w-full text-xs text-neutral-500 dark:text-neutral-400" data-tipo-cambio-escrito>
                            Tipo de cambio escrito por ti: S/ {{ Number(tcVenta).toFixed(3) }} por dólar.
                        </p>
                        <p v-if="tcVenta && carrito.length" class="w-full text-xs text-neutral-500 dark:text-neutral-400" data-moneda-ayuda>
                            Precio en dólares = tu precio en soles ÷ tipo de cambio. Puedes cambiar cada uno. Al cambiar de moneda, los precios vuelven a los de lista.
                        </p>
                    </template>
                    <p v-else-if="monedaBloqueada && cotizacionEnVenta && carrito.length" class="w-full text-xs text-neutral-500 dark:text-neutral-400">{{ monedaBloqueada }}</p>
                </div>

                <!-- Venta de una cotización -->
                <div
                    v-if="cotizacionEnVenta && carrito.length"
                    class="flex items-start gap-2.5 border-b border-stone-100 bg-sky-50 px-4 py-2.5 text-xs text-sky-900 dark:border-neutral-800 dark:bg-sky-500/10 dark:text-sky-200"
                >
                    <FileText class="mt-0.5 size-4 shrink-0" />
                    <div class="min-w-0 flex-1">
                        <p class="font-semibold">Vendiendo la cotización {{ cotizacionEnVenta.codigo }}</p>
                        <p v-if="cotizacionEnVenta.otraMoneda" class="text-amber-700 dark:text-amber-300" data-cotizacion-otra-moneda>Se cotizó en dólares y tu empresa ya no vende en dólares: se cargó con los precios de lista en soles.</p>
                        <p v-else-if="cotizacionEnVenta.vigente">Se respetan los precios cotizados{{ enDolares ? ' en dólares' : '' }}. Al cobrar quedará como vendida.</p>
                        <p v-else class="text-amber-700 dark:text-amber-300">Ya venció: se cargó con los precios de lista de hoy.</p>
                        <p v-if="avisoCotizacion" class="mt-0.5 font-medium text-amber-700 dark:text-amber-300">{{ avisoCotizacion }}</p>
                    </div>
                    <button
                        type="button"
                        class="shrink-0 rounded-lg p-1 hover:bg-sky-100 dark:hover:bg-sky-500/20"
                        title="Desvincular: vender como una venta normal"
                        aria-label="Desvincular la cotización"
                        @click="soltarCotizacion"
                    >
                        <X class="size-4" />
                    </button>
                </div>

                <!-- Entrega de un pedido -->
                <div
                    v-if="pedidoEnVenta && carrito.length"
                    class="flex items-start gap-2.5 border-b border-stone-100 bg-emerald-50 px-4 py-2.5 text-xs text-emerald-900 dark:border-neutral-800 dark:bg-emerald-500/10 dark:text-emerald-200"
                    data-pos-pedido
                >
                    <ClipboardList class="mt-0.5 size-4 shrink-0" />
                    <div class="min-w-0 flex-1">
                        <p class="font-semibold">Entregando el pedido {{ pedidoEnVenta.codigo }}</p>
                        <p>
                            <template v-if="adelantoAplicado > 0">Adelanto <span class="font-semibold">{{ dinero(adelantoAplicado) }}</span> · saldo <span class="font-semibold">{{ dinero(aCobrarCarrito) }}</span>. </template>
                            Se respetan los precios del pedido; al cobrar quedará como entregado.
                        </p>
                        <p v-if="avisoPedido" class="mt-0.5 font-medium text-amber-700 dark:text-amber-300">{{ avisoPedido }}</p>
                    </div>
                    <button
                        type="button"
                        class="shrink-0 rounded-lg p-1 hover:bg-emerald-100 dark:hover:bg-emerald-500/20"
                        title="Soltar: vender como una venta normal (el pedido sigue abierto)"
                        aria-label="Soltar el pedido"
                        data-pos-pedido-soltar
                        @click="soltarPedido"
                    >
                        <X class="size-4" />
                    </button>
                </div>

                <!-- Items -->
                <div v-if="carrito.length" class="flex items-center justify-between border-b border-stone-100 px-4 py-2.5 dark:border-neutral-800">
                    <p class="text-xs font-semibold tracking-wider text-[#64748B] uppercase dark:text-neutral-400">
                        Carrito · {{ carrito.length }} {{ carrito.length === 1 ? 'producto' : 'productos' }}
                    </p>
                    <button
                        type="button"
                        class="inline-flex items-center gap-1 rounded-lg px-2 py-1 text-xs font-medium text-[#64748B] transition-colors hover:bg-red-50 hover:text-red-600 dark:text-neutral-400 dark:hover:bg-red-950/40 dark:hover:text-red-400"
                        @click="vaciarCarrito"
                    >
                        <Trash2 class="size-3.5" />
                        Vaciar
                    </button>
                </div>
                <div class="relative">
                    <!-- en PC la lista usa el alto disponible de la pantalla; en celular crece con la página -->
                    <div
                        ref="listaCarrito"
                        class="scroll-fino xl:max-h-[max(12rem,calc(100dvh-24rem))] xl:overflow-y-auto xl:overscroll-contain"
                        @scroll.passive="actualizarSombras"
                    >
                        <div v-if="!carrito.length" class="px-4 py-12 text-center text-sm text-neutral-500 dark:text-neutral-400">
                            <ShoppingCart class="mx-auto mb-2 size-8 text-neutral-300 dark:text-neutral-600" />
                            El carrito está vacío.<br />Haz clic en un producto para agregarlo.
                        </div>
                        <div
                            v-for="(item, i) in carrito"
                            :key="claveLinea(item)"
                            class="border-b border-stone-100 p-3.5 last:border-0 dark:border-neutral-800"
                            data-pos-linea
                        >
                            <div class="flex items-start justify-between gap-2">
                                <div class="min-w-0 flex-1">
                                    <p class="text-sm leading-tight font-medium break-words" data-pos-linea-nombre>{{ nombreLinea(item) }}</p>
                                    <!-- descripción cambiada para esta venta: debajo, el producto del que sale -->
                                    <p v-if="item.descripcion" class="mt-0.5 text-[11px] leading-tight text-neutral-500 dark:text-neutral-400">
                                        {{ item.producto.nombre }}<template v-if="item.guardar"> · se guardará en el producto</template>
                                    </p>
                                </div>
                                <div class="shrink-0 text-right">
                                    <p class="text-sm font-semibold">{{ dinero(subtotalItem(item)) }}</p>
                                    <p v-if="descuentoTotalItem(item) > 0 && !descuentoInvalido(item)" class="text-[11px] text-amber-600 dark:text-amber-400">
                                        −{{ dinero(descuentoTotalItem(item)) }}
                                    </p>
                                </div>
                                <button
                                    v-if="puedeEditarLinea"
                                    type="button"
                                    class="shrink-0 rounded-lg p-1 transition-colors"
                                    :class="item.descripcion
                                        ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-950/60 dark:text-emerald-400'
                                        : 'text-neutral-400 hover:bg-emerald-50 hover:text-emerald-700 dark:hover:bg-emerald-950/40 dark:hover:text-emerald-400'"
                                    title="Editar descripción y precio para esta venta"
                                    :aria-label="`Editar ${nombreLinea(item)}`"
                                    data-pos-linea-editar
                                    @click="abrirEdicionLinea(item)"
                                >
                                    <PencilLine class="size-4" />
                                </button>
                                <button
                                    class="shrink-0 rounded-lg p-1 text-neutral-400 hover:bg-red-50 hover:text-red-600 dark:hover:bg-red-950/40 dark:hover:text-red-400"
                                    @click="quitar(i)"
                                >
                                    <Trash2 class="size-4" />
                                </button>
                            </div>
                            <div class="mt-2 flex flex-wrap items-center gap-x-2 gap-y-1.5">
                                <select
                                    v-if="item.producto.presentaciones.length > 1"
                                    :value="item.presentacion.id"
                                    class="h-8 rounded-lg border border-stone-200 bg-white px-2 text-xs focus:outline-none dark:border-neutral-700 dark:bg-neutral-950"
                                    @change="cambiarPresentacion(item, $event.target.value)"
                                >
                                    <option v-for="pres in item.producto.presentaciones" :key="pres.id" :value="pres.id">
                                        {{ pres.nombre }} · {{ dinero(deLista(pres.precio_venta)) }}
                                    </option>
                                </select>
                                <span v-else class="text-xs text-neutral-500 dark:text-neutral-400">
                                    {{ item.presentacion.nombre }}
                                </span>

                                <!-- Precio unitario editable (solo con permiso de precio manual) -->
                                <span v-if="!puede('pos.precio_manual')" class="text-xs text-neutral-500 dark:text-neutral-400">
                                    {{ dinero(enDolares ? precioUnitario(item) : precioLista(item)) }} c/u
                                </span>
                                <div v-else class="flex items-center gap-1 text-xs text-neutral-500 dark:text-neutral-400">
                                    <span>{{ simbolo }}</span>
                                    <input
                                        :value="precioEnEdicion.item === item ? precioEnEdicion.texto : textoPrecio(item)"
                                        type="text"
                                        inputmode="decimal"
                                        autocomplete="off"
                                        class="h-9 w-20 rounded-lg border bg-white px-2 text-base focus:outline-none sm:h-7 sm:w-16 sm:px-1.5 sm:text-xs dark:bg-neutral-950"
                                        :class="precioManual(item)
                                            ? 'border-amber-400 font-semibold text-amber-700 dark:border-amber-500 dark:text-amber-400'
                                            : 'border-stone-200 focus:border-emerald-500 dark:border-neutral-700'"
                                        title="Precio unitario: escribe otro para cambiarlo en esta venta"
                                        @focus="empezarEdicionPrecio(item, $event)"
                                        @input="escribirPrecio(item, $event.target.value)"
                                        @blur="terminarEdicionPrecio(item)"
                                        @keyup.enter="$event.target.blur()"
                                    />
                                    <button
                                        v-if="precioManual(item)"
                                        class="grid size-6 place-items-center rounded-lg text-amber-600 hover:bg-amber-50 dark:text-amber-400 dark:hover:bg-amber-950/40"
                                        :title="`Volver al precio de lista (${dinero(precioLista(item))})`"
                                        @click="item.precio = ''"
                                    >
                                        <RotateCcw class="size-3.5" />
                                    </button>
                                </div>

                                <span
                                    v-if="esMayorista(item) && !precioManual(item)"
                                    class="rounded-full bg-emerald-100 px-2 py-0.5 text-[11px] font-semibold text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300"
                                    :title="`Desde ${item.presentacion.cantidad_mayorista} unid. paga ${dinero(deLista(item.presentacion.precio_mayorista))} c/u`"
                                >
                                    Mayorista
                                </span>

                                <div class="ml-auto flex items-center gap-1">
                                    <!-- con serie / IMEI la cantidad es cuántas unidades se eligieron: se cambia eligiendo -->
                                    <button
                                        class="grid size-7 place-items-center rounded-lg border border-stone-200 hover:bg-stone-50 disabled:pointer-events-none disabled:opacity-40 dark:border-neutral-700 dark:hover:bg-neutral-800"
                                        :disabled="conSerie(item)"
                                        @click="item.cantidad = Math.max(0.001, Number(item.cantidad) - 1)"
                                    >
                                        <Minus class="size-3.5" />
                                    </button>
                                    <input
                                        v-model="item.cantidad"
                                        type="number"
                                        :step="item.producto.permite_fraccion ? '0.001' : '1'"
                                        min="0"
                                        :disabled="conSerie(item)"
                                        :title="conSerie(item) ? 'Se vende por serie / IMEI: la cantidad son las unidades elegidas' : undefined"
                                        class="h-7 w-16 rounded-lg border border-stone-200 bg-white text-center text-sm focus:border-emerald-500 focus:outline-none disabled:bg-stone-50 disabled:text-neutral-500 dark:border-neutral-700 dark:bg-neutral-950 dark:disabled:bg-neutral-900"
                                    />
                                    <button
                                        class="grid size-7 place-items-center rounded-lg border border-stone-200 hover:bg-stone-50 disabled:pointer-events-none disabled:opacity-40 dark:border-neutral-700 dark:hover:bg-neutral-800"
                                        :disabled="conSerie(item)"
                                        @click="item.cantidad = Number(item.cantidad) + 1"
                                    >
                                        <Plus class="size-3.5" />
                                    </button>
                                    <button
                                        class="grid size-7 place-items-center rounded-lg transition-colors"
                                        :class="item.conDescuento || descuentoItem(item) > 0
                                            ? 'bg-amber-100 text-amber-600 dark:bg-amber-950/60 dark:text-amber-400'
                                            : 'text-neutral-400 hover:bg-stone-100 hover:text-amber-600 dark:hover:bg-neutral-800 dark:hover:text-amber-400'"
                                        title="Descuento"
                                        @click="item.conDescuento = !item.conDescuento"
                                    >
                                        <Tag class="size-3.5" />
                                    </button>
                                </div>
                            </div>
                            <div v-if="item.conDescuento || descuentoItem(item) > 0" class="mt-2 flex items-center gap-2">
                                <label class="text-xs text-neutral-500 dark:text-neutral-400">Descuento {{ simbolo }}</label>
                                <input
                                    v-model="item.descuento"
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    placeholder="0.00"
                                    class="sin-flechas h-7 w-24 rounded-lg border bg-white px-2 text-right text-sm focus:outline-none dark:bg-neutral-950"
                                    :class="descuentoInvalido(item)
                                        ? 'border-red-400 focus:border-red-500 dark:border-red-600'
                                        : 'border-stone-200 focus:border-emerald-500 dark:border-neutral-700'"
                                />
                                <span v-if="descuentoInvalido(item)" class="text-xs font-medium text-red-600 dark:text-red-400">
                                    No puede igualar o superar {{ dinero(brutoItem(item)) }}
                                </span>
                            </div>
                            <!-- unidades elegidas (productos que controlan serie / IMEI) -->
                            <SeriesDeLinea v-if="conSerie(item)" class="mt-2" :series="item.series ?? []" :cantidad="Number(item.cantidad)" @elegir="abrirSeries(item.producto, item.presentacion)" />
                            <p v-if="faltaStock(item)" class="mt-1.5 text-xs font-medium text-red-600 dark:text-red-400">
                                Stock insuficiente ({{ item.producto.stock }} disponibles en unidades base)
                            </p>
                        </div>
                    </div>
                    <!-- degradados: indican que hay más productos al desplazar (solo PC) -->
                    <div
                        class="pointer-events-none absolute inset-x-0 top-0 hidden h-8 bg-gradient-to-b from-white to-transparent transition-opacity duration-200 xl:block dark:from-neutral-900"
                        :class="sombraArriba ? 'opacity-100' : 'opacity-0'"
                    />
                    <div
                        class="pointer-events-none absolute inset-x-0 bottom-0 hidden h-10 bg-gradient-to-t from-white to-transparent transition-opacity duration-200 xl:block dark:from-neutral-900"
                        :class="sombraAbajo ? 'opacity-100' : 'opacity-0'"
                    />
                </div>

                <!-- Total y cobrar -->
                <div class="border-t border-stone-200 p-4 dark:border-neutral-800">
                    <div v-if="totalDescuentos - descuentoPuntos > 0.004" class="mb-1 flex items-baseline justify-between text-sm">
                        <span class="text-neutral-500 dark:text-neutral-400">Descuentos</span>
                        <span class="font-medium text-amber-600 dark:text-amber-400">−{{ dinero(totalDescuentos - descuentoPuntos) }}</span>
                    </div>
                    <div v-if="descuentoPuntos > 0" class="mb-1 flex items-baseline justify-between text-sm">
                        <span class="flex items-center gap-1.5 text-neutral-500 dark:text-neutral-400">
                            <Star class="size-3.5 fill-amber-400 text-amber-400" />
                            Canje de {{ puntosCanjeados }} punto{{ puntosCanjeados === 1 ? '' : 's' }}
                        </span>
                        <span class="font-medium text-amber-600 dark:text-amber-400">−{{ dinero(descuentoPuntos) }}</span>
                    </div>
                    <!-- ICBPER: el impuesto de las bolsas de plástico, aparte de su precio -->
                    <div v-if="totalIcbper > 0" class="mb-1 flex items-baseline justify-between text-sm" data-pos-icbper>
                        <span class="text-neutral-500 dark:text-neutral-400">ICBPER · {{ bolsasEnCarrito }} bolsa{{ bolsasEnCarrito === 1 ? '' : 's' }}</span>
                        <span class="font-medium tabular-nums">{{ dinero(totalIcbper) }}</span>
                    </div>
                    <div class="flex items-baseline justify-between">
                        <span class="text-sm text-neutral-500 dark:text-neutral-400" data-pos-total-etiqueta>{{ enDolares ? 'Total en dólares' : 'Total' }}</span>
                        <span class="text-2xl font-bold tracking-tight" data-pos-total>{{ dinero(total) }}</span>
                    </div>
                    <p class="mt-0.5 text-right text-xs text-neutral-400 dark:text-neutral-500">IGV incluido</p>
                    <!-- pedido con adelanto: lo que de verdad entra hoy -->
                    <div v-if="adelantoAplicado > 0" class="mt-1 flex items-baseline justify-between text-sm" data-pos-carrito-saldo>
                        <span class="text-neutral-500 dark:text-neutral-400">Adelanto del pedido −{{ dinero(adelantoAplicado) }} · a cobrar</span>
                        <span class="font-semibold text-emerald-700 dark:text-emerald-400">{{ dinero(aCobrarCarrito) }}</span>
                    </div>
                    <button
                        class="mt-3 inline-flex h-12 w-full items-center justify-center gap-2 rounded-xl bg-emerald-600 text-base font-semibold text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-50"
                        :disabled="!carrito.length || hayFaltantes || hayDescuentosInvalidos"
                        data-pos-cobrar
                        @click="abrirCobro"
                    >
                        <Banknote class="size-5" />
                        <!-- en dólares el botón dice cuánto y en qué moneda se va a cobrar; en soles, como siempre -->
                        {{ enDolares && carrito.length && !faltaTipoCambio ? `Cobrar ${dinero(aCobrarCarrito)}` : 'Cobrar' }}
                    </button>

                    <!-- Modo de impresión del ticket -->
                    <div class="mt-3 flex items-center justify-between gap-2 text-xs text-neutral-500 dark:text-neutral-400">
                        <div
                            class="flex items-center gap-2"
                            title="Directa: imprime al instante en la impresora predeterminada (abre Chrome con --kiosk-printing para que no pida confirmación)"
                        >
                            <Printer class="size-3.5" />
                            <span>Impresión</span>
                            <div class="inline-flex rounded-lg border border-stone-200 p-0.5 dark:border-neutral-700">
                                <button
                                    v-for="op in [{ v: 'pdf', t: 'PDF' }, { v: 'directa', t: 'Directa' }]"
                                    :key="op.v"
                                    type="button"
                                    class="rounded-md px-2 py-0.5 font-medium transition-colors"
                                    :class="modoImpresion === op.v
                                        ? 'bg-emerald-600 text-white'
                                        : 'text-neutral-600 hover:bg-stone-100 dark:text-neutral-300 dark:hover:bg-neutral-800 dark:hover:text-white'"
                                    @click="modoImpresion = op.v"
                                >
                                    {{ op.t }}
                                </button>
                            </div>
                        </div>
                        <div class="flex items-center gap-0.5">
                            <button
                                type="button"
                                class="grid size-7 place-items-center rounded-lg hover:bg-stone-100 dark:hover:bg-neutral-800"
                                :class="sonidoActivo ? 'text-emerald-600 dark:text-emerald-400' : ''"
                                :aria-pressed="sonidoActivo"
                                :aria-label="sonidoActivo ? 'Silenciar el pitido al agregar productos' : 'Activar el pitido al agregar productos'"
                                :title="sonidoActivo ? 'Pitido al agregar productos: activado' : 'Pitido al agregar productos: silenciado'"
                                data-sonido
                                @click="alternarSonido"
                            >
                                <Volume2 v-if="sonidoActivo" class="size-4" />
                                <VolumeX v-else class="size-4" />
                            </button>
                            <button
                                type="button"
                                class="inline-flex items-center gap-1 rounded-lg px-1.5 py-1 hover:bg-stone-100 hover:text-emerald-600 dark:hover:bg-neutral-800 dark:hover:text-emerald-400"
                                @click="ayudaImpresion = true"
                            >
                                <CircleHelp class="size-3.5" />
                                ¿Cómo configurar?
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- ============ Barra del carrito (celulares y tablets) ============ -->
        <Transition
            enter-active-class="transition duration-200"
            enter-from-class="translate-y-full opacity-0"
            leave-active-class="transition duration-150"
            leave-to-class="translate-y-full opacity-0"
        >
            <div
                v-if="apertura && carrito.length && !carritoALaVista && !modalCobro && !ventaExitosa"
                class="fixed inset-x-3 bottom-[max(0.75rem,env(safe-area-inset-bottom))] z-30 flex items-center gap-2 rounded-2xl border border-[#E2E8F0] bg-white p-2 shadow-xl xl:hidden dark:border-neutral-800 dark:bg-neutral-900"
            >
                <button
                    type="button"
                    class="flex min-w-0 flex-1 items-center gap-3 rounded-xl px-2 py-1.5 text-left hover:bg-slate-50 dark:hover:bg-neutral-800"
                    @click="irAlCarrito"
                >
                    <span class="relative grid size-10 shrink-0 place-items-center rounded-xl bg-indigo-50 text-indigo-600 dark:bg-emerald-950/60 dark:text-emerald-400">
                        <ShoppingCart class="size-5" />
                        <span class="absolute -top-1.5 -right-1.5 grid h-5 min-w-5 place-items-center rounded-full bg-indigo-600 px-1 text-[11px] font-bold text-white dark:bg-emerald-600">
                            {{ unidadesCarrito }}
                        </span>
                    </span>
                    <span class="min-w-0">
                        <span class="block text-base font-bold tracking-tight">{{ dinero(total) }}</span>
                        <span class="block text-xs text-[#64748B] dark:text-neutral-400">Ver carrito</span>
                    </span>
                </button>
                <button
                    type="button"
                    class="inline-flex h-11 shrink-0 items-center gap-2 rounded-xl bg-emerald-600 px-5 text-sm font-semibold text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-50"
                    :disabled="hayFaltantes || hayDescuentosInvalidos"
                    @click="abrirCobro"
                >
                    <Banknote class="size-4" />
                    Cobrar
                </button>
            </div>
        </Transition>

        <!-- ============ Cuadro talla × color de un modelo con variantes ============ -->
        <SelectorVariante
            v-if="tarjetaSelector"
            :key="tarjetaSelector.id"
            :tarjeta="tarjetaSelector"
            :en-carrito="enCarritoPorProducto"
            :aviso="avisoSinStock"
            :en-pausa="!!seriesDe"
            @agregar="agregar($event)"
            @cerrar="selectorGrupo = null"
        />

        <!-- ============ Elegir unidades con serie / IMEI ============ -->
        <ElegirSeries
            v-if="seriesDe"
            :key="seriesDe.presentacion.id"
            :producto="seriesDe.producto"
            :elegidas="lineaDeSeries?.series ?? []"
            :excluidas="seriesEnOtrasLineas"
            :pedidas="lineaDeSeries && !(lineaDeSeries.series?.length > 0) ? Number(lineaDeSeries.cantidad) : 0"
            :maximo="50"
            :sin-linea="!lineaDeSeries"
            @confirmar="confirmarSeries"
            @cerrar="seriesDe = null"
        />

        <!-- ============ Editar una línea: descripción, precio y cantidad solo para esta venta ============ -->
        <Teleport to="body">
            <div v-if="edicionLinea" class="fixed inset-0 z-[60] flex items-end justify-center sm:items-center sm:p-4" data-pos-linea-modal @keydown.esc="edicionLinea = null">
                <div class="fixed inset-0 bg-neutral-950/60" @click="edicionLinea = null" />
                <form
                    class="relative flex max-h-[92dvh] w-full flex-col overflow-hidden rounded-t-2xl border border-stone-200 bg-white text-neutral-900 shadow-2xl sm:max-w-md sm:rounded-2xl dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-100"
                    @submit.prevent="aplicarEdicionLinea"
                >
                    <!-- cabecera: el producto del que sale la línea -->
                    <div class="flex items-center gap-3 border-b border-stone-100 px-4 py-3 sm:px-5 dark:border-neutral-800">
                        <div class="grid size-11 shrink-0 place-items-center overflow-hidden rounded-xl bg-stone-100 text-neutral-400 dark:bg-neutral-800 dark:text-neutral-500">
                            <img v-if="edicionLinea.item.producto.imagen_url" :src="edicionLinea.item.producto.imagen_url" alt="" class="size-full bg-white object-contain" />
                            <Package v-else class="size-5" />
                        </div>
                        <div class="min-w-0 flex-1">
                            <p class="text-[11px] font-semibold tracking-wider text-neutral-500 uppercase dark:text-neutral-400">Editar línea</p>
                            <p class="truncate text-sm font-semibold">{{ edicionLinea.item.producto.nombre }}</p>
                        </div>
                        <span class="shrink-0 text-right text-xs text-neutral-500 dark:text-neutral-400">
                            Lista<br /><span class="font-semibold text-neutral-800 tabular-nums dark:text-neutral-200">{{ dinero(precioLista(edicionLinea.item)) }}</span>
                        </span>
                        <button type="button" class="-mr-1.5 grid size-9 shrink-0 place-items-center rounded-lg text-neutral-400 hover:bg-stone-100 hover:text-neutral-700 dark:hover:bg-neutral-800 dark:hover:text-neutral-200" title="Cerrar" @click="edicionLinea = null">
                            <X class="size-5" />
                        </button>
                    </div>

                    <div class="scroll-fino min-h-0 flex-1 overflow-y-auto px-4 py-4 sm:px-5">
                        <div class="flex items-baseline justify-between gap-3">
                            <label class="text-sm font-medium" for="pos_linea_descripcion">Descripción en el comprobante</label>
                            <button
                                v-if="edicionLinea.descripcion !== descripcionBase(edicionLinea.item)"
                                type="button" class="inline-flex shrink-0 items-center gap-1 text-xs font-medium text-neutral-500 hover:text-emerald-700 dark:text-neutral-400 dark:hover:text-emerald-400"
                                @click="edicionLinea.descripcion = descripcionBase(edicionLinea.item)"
                            >
                                <RotateCcw class="size-3" />
                                Original
                            </button>
                        </div>
                        <textarea
                            id="pos_linea_descripcion" v-model="edicionLinea.descripcion" rows="2" maxlength="200" autocomplete="off"
                            class="mt-1.5 w-full resize-none rounded-xl border border-stone-300 bg-white px-3 py-2.5 text-base leading-snug font-medium placeholder-neutral-400 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/30 focus:outline-none sm:text-sm dark:border-neutral-700 dark:bg-neutral-950"
                            data-pos-linea-descripcion
                            @keydown.enter.prevent="aplicarEdicionLinea"
                        />

                        <div class="mt-4 flex items-end gap-3">
                            <div class="min-w-0 flex-1">
                                <label class="mb-1.5 block text-sm font-medium" for="pos_linea_precio">Precio unitario</label>
                                <div class="relative">
                                    <span class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-sm font-medium text-neutral-500 dark:text-neutral-400">{{ simbolo }}</span>
                                    <input
                                        id="pos_linea_precio" v-model="edicionLinea.precio" type="text" inputmode="decimal" autocomplete="off"
                                        class="h-12 w-full rounded-xl border border-stone-300 bg-white pr-3 pl-10 text-lg font-semibold tabular-nums focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/30 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950"
                                        data-pos-linea-precio
                                        @focus="$event.target.select()"
                                    />
                                </div>
                            </div>
                            <div class="shrink-0">
                                <label class="mb-1.5 block text-sm font-medium" for="pos_linea_cantidad">Cantidad</label>
                                <div class="flex h-12 items-stretch overflow-hidden rounded-xl border border-stone-300 dark:border-neutral-700">
                                    <button
                                        type="button" class="grid w-11 place-items-center text-neutral-600 hover:bg-stone-100 disabled:pointer-events-none disabled:opacity-30 dark:text-neutral-300 dark:hover:bg-neutral-800"
                                        :disabled="conSerie(edicionLinea.item) || Number(edicionLinea.cantidad) <= 1" aria-label="Menos"
                                        @click="edicionLinea.cantidad = Math.max(1, Number(edicionLinea.cantidad) - 1)"
                                    >
                                        <Minus class="size-4" />
                                    </button>
                                    <input
                                        id="pos_linea_cantidad" v-model="edicionLinea.cantidad" type="number" min="0"
                                        :step="edicionLinea.item.producto.permite_fraccion ? '0.001' : '1'" :disabled="conSerie(edicionLinea.item)"
                                        class="sin-flechas w-14 border-x border-stone-200 bg-white text-center text-lg font-semibold tabular-nums focus:outline-none disabled:text-neutral-500 dark:border-neutral-700 dark:bg-neutral-950"
                                        data-pos-linea-cantidad
                                    />
                                    <button
                                        type="button" class="grid w-11 place-items-center text-neutral-600 hover:bg-stone-100 disabled:pointer-events-none disabled:opacity-30 dark:text-neutral-300 dark:hover:bg-neutral-800"
                                        :disabled="conSerie(edicionLinea.item)" aria-label="Más"
                                        @click="edicionLinea.cantidad = Number(edicionLinea.cantidad || 0) + 1"
                                    >
                                        <Plus class="size-4" />
                                    </button>
                                </div>
                            </div>
                        </div>

                        <!-- guardar también en el catálogo: interruptor, apagado por defecto -->
                        <label v-if="puedeGuardarEnProducto(edicionLinea.item)" class="mt-4 flex cursor-pointer items-center gap-3 border-t border-dashed border-stone-200 pt-4 dark:border-neutral-800">
                            <span class="min-w-0 flex-1">
                                <span class="block text-sm font-medium">Guardar en el producto</span>
                                <span class="block text-xs text-neutral-500 dark:text-neutral-400">
                                    {{ edicionLinea.guardar ? 'Al cobrar, el producto queda con este nombre y precio.' : 'Solo cambia esta venta.' }}
                                </span>
                            </span>
                            <input v-model="edicionLinea.guardar" type="checkbox" class="peer sr-only" data-pos-linea-guardar />
                            <span class="relative h-6 w-11 shrink-0 rounded-full bg-stone-300 transition-colors after:absolute after:top-0.5 after:left-0.5 after:size-5 after:rounded-full after:bg-white after:shadow-sm after:transition-transform peer-checked:bg-amber-500 peer-checked:after:translate-x-5 peer-focus-visible:ring-2 peer-focus-visible:ring-emerald-400/50 dark:bg-neutral-700" />
                        </label>
                    </div>

                    <!-- pie: importe de la línea y aplicar -->
                    <div class="flex items-center gap-3 border-t border-stone-200 bg-stone-50 px-4 py-3 sm:px-5 dark:border-neutral-800 dark:bg-neutral-950/60">
                        <div class="min-w-0 flex-1">
                            <p class="text-[11px] font-semibold tracking-wider text-neutral-500 uppercase dark:text-neutral-400">Importe</p>
                            <p class="truncate text-xl leading-tight font-bold tabular-nums" data-pos-linea-importe>{{ dinero(importeEdicionLinea) }}</p>
                        </div>
                        <button type="submit" class="inline-flex h-12 shrink-0 items-center gap-2 rounded-xl bg-emerald-600 px-6 text-sm font-semibold text-white hover:bg-emerald-700" data-pos-linea-listo>
                            <Check class="size-4" />
                            Aplicar
                        </button>
                    </div>
                </form>
            </div>
        </Teleport>

        <!-- ============ La serie escaneada está en más de un producto: elegir cuál ============ -->
        <Teleport to="body">
            <div v-if="seriesAmbiguas" class="fixed inset-0 z-[60] flex items-end justify-center sm:items-center sm:p-4" data-serie-ambigua>
                <div class="fixed inset-0 bg-neutral-950/60" @click="seriesAmbiguas = null" />
                <div class="relative w-full rounded-t-2xl border border-stone-200 bg-white p-4 text-neutral-900 shadow-xl sm:max-w-sm sm:rounded-2xl sm:p-5 dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-100">
                    <h3 class="text-base font-semibold tracking-tight">Esa serie está en más de un producto</h3>
                    <p class="mt-0.5 text-sm text-neutral-500 dark:text-neutral-400">Elige el equipo que entregas.</p>
                    <div class="mt-3 space-y-1.5">
                        <button
                            v-for="u in seriesAmbiguas"
                            :key="u.id"
                            type="button"
                            class="flex min-h-12 w-full flex-col items-start rounded-xl border border-stone-200 px-3 py-2 text-left hover:border-emerald-400 hover:bg-emerald-50 dark:border-neutral-700 dark:hover:bg-emerald-950/30"
                            :data-serie-ambigua-opcion="u.producto_id"
                            @click="elegirAmbigua(u)"
                        >
                            <span class="text-sm font-medium">{{ u.producto ?? 'Producto' }}</span>
                            <span class="font-mono text-xs text-neutral-500 dark:text-neutral-400">{{ u.numero_serie }}</span>
                        </button>
                    </div>
                    <button type="button" class="mt-3 h-10 w-full rounded-xl border border-stone-300 text-sm font-medium hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800" @click="seriesAmbiguas = null">Cancelar</button>
                </div>
            </div>
        </Teleport>

        <!-- ============ Modal venta exitosa ============ -->
        <Teleport to="body">
            <div v-if="ventaExitosa" class="fixed inset-0 z-50 flex items-center justify-center p-2 sm:p-4">
                <div class="fixed inset-0 bg-neutral-950/60" @click="nuevaVenta" />
                <div class="relative flex max-h-[96vh] w-full max-w-5xl flex-col overflow-hidden rounded-2xl supports-[height:100dvh]:max-h-[96dvh] border border-[#E2E8F0] bg-white text-[#0F172A] shadow-xl dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-100">
                    <button
                        type="button"
                        class="absolute top-3 right-3 grid size-8 place-items-center rounded-xl text-[#64748B] hover:bg-slate-100 dark:text-neutral-400 dark:hover:bg-neutral-800"
                        title="Cerrar"
                        @click="nuevaVenta"
                    >
                        <X class="size-4" />
                    </button>

                    <div class="scroll-fino min-h-0 flex-1 overflow-y-auto">
                        <!-- Cabecera -->
                        <div class="grid gap-4 border-b border-[#E2E8F0] px-5 py-4 pr-12 sm:pr-14 sm:pl-6 md:grid-cols-2 dark:border-neutral-800">
                            <div class="flex items-start gap-3">
                                <div class="grid size-11 shrink-0 place-items-center rounded-full bg-[#10B981]/10 text-[#10B981] dark:bg-emerald-950/60 dark:text-emerald-400">
                                    <CheckCircle2 class="size-6" />
                                </div>
                                <div class="min-w-0">
                                    <h3 class="text-lg font-semibold tracking-tight sm:text-xl">
                                        <template v-if="datosVenta">Venta exitosa: {{ datosVenta.tipo }} {{ datosVenta.numero }}</template>
                                        <template v-else>¡Venta registrada!</template>
                                    </h3>
                                    <p v-if="datosVenta" class="mt-0.5 text-2xl font-bold tracking-tight text-[#10B981] dark:text-emerald-400">{{ dineroVenta(datosVenta.total) }}</p>
                                    <p v-if="datosVenta?.pedido" class="mt-1 text-sm text-[#64748B] dark:text-neutral-400" data-venta-pedido>
                                        <span class="whitespace-nowrap">Pedido <span class="font-semibold text-[#0F172A] dark:text-neutral-100">{{ datosVenta.pedido.codigo }}</span> entregado</span>
                                        <template v-if="datosVenta.pedido.adelanto > 0">
                                            · <span class="whitespace-nowrap">adelanto <span class="font-semibold text-[#0F172A] dark:text-neutral-100">{{ dineroVenta(datosVenta.pedido.adelanto) }}</span></span>
                                            · <span class="whitespace-nowrap">cobrado hoy <span class="font-semibold text-emerald-700 dark:text-emerald-300">{{ dineroVenta(Math.max(0, (datosVenta.a_cobrar ?? datosVenta.total) - datosVenta.pedido.adelanto)) }}</span></span>
                                        </template>
                                    </p>
                                    <!-- factura con detracción: lo que deposita el cliente en el banco y lo que paga al negocio -->
                                    <div v-if="datosVenta?.detraccion" class="mt-1 text-sm" data-venta-detraccion>
                                        <!-- con abono o pedido, sus líneas ya dicen lo cobrado y el saldo -->
                                        <p v-if="!(datosVenta.abono > 0) && !datosVenta.pedido" class="font-semibold text-[#0F172A] dark:text-neutral-100">
                                            {{ datosVenta.saldo !== null && datosVenta.saldo !== undefined ? 'Queda por cobrar' : 'El cliente te paga' }}
                                            <span class="whitespace-nowrap" data-venta-neto>{{ dineroVenta(datosVenta.saldo ?? datosVenta.a_cobrar) }}</span>
                                        </p>
                                        <p class="text-[#64748B] dark:text-neutral-400" data-venta-detraccion-deposito>
                                            Detracción <span class="whitespace-nowrap">{{ soles(datosVenta.detraccion.monto) }}</span>: la deposita el cliente en tu cuenta del Banco de la Nación
                                        </p>
                                    </div>
                                    <!-- factura con retención del IGV: lo que retiene el cliente y lo que paga al negocio -->
                                    <div v-if="datosVenta?.retencion" class="mt-1 text-sm" data-venta-retencion>
                                        <!-- con abono o pedido, sus líneas ya dicen lo cobrado y el saldo -->
                                        <p v-if="!(datosVenta.abono > 0) && !datosVenta.pedido" class="font-semibold text-[#0F172A] dark:text-neutral-100">
                                            {{ datosVenta.saldo !== null && datosVenta.saldo !== undefined ? 'Queda por cobrar' : 'El cliente te paga' }}
                                            <span class="whitespace-nowrap" data-venta-neto>{{ dineroVenta(datosVenta.saldo ?? datosVenta.a_cobrar) }}</span>
                                        </p>
                                        <p class="text-[#64748B] dark:text-neutral-400" data-venta-retencion-monto>
                                            Retención <span class="whitespace-nowrap">{{ dineroVenta(datosVenta.retencion.monto) }}</span>: tu cliente la paga a SUNAT a tu nombre
                                        </p>
                                    </div>
                                    <p v-if="datosVenta?.abono > 0" class="mt-1 text-sm text-[#64748B] dark:text-neutral-400" data-venta-abono>
                                        <span class="whitespace-nowrap">A cuenta <span class="font-semibold text-[#0F172A] dark:text-neutral-100">{{ dineroVenta(datosVenta.abono) }}</span><template v-if="datosVenta.abono_medio"> ({{ datosVenta.abono_medio }})</template></span>
                                        · <span class="whitespace-nowrap">Saldo fiado <span class="font-semibold text-amber-700 dark:text-amber-300">{{ dineroVenta(datosVenta.saldo) }}</span></span>
                                    </p>
                                    <p v-if="datosVenta?.puntos" class="mt-1 flex flex-wrap items-center gap-x-1.5 text-sm text-[#64748B] dark:text-neutral-400" data-puntos-venta>
                                        <Star class="size-3.5 fill-amber-400 text-amber-400" />
                                        <span v-if="datosVenta.puntos.canjeados > 0">Canjeó {{ datosVenta.puntos.canjeados }}</span>
                                        <span v-if="datosVenta.puntos.canjeados > 0" aria-hidden="true">·</span>
                                        <span v-if="datosVenta.puntos.ganados > 0">Ganó {{ datosVenta.puntos.ganados }}</span>
                                        <span v-if="datosVenta.puntos.ganados > 0" aria-hidden="true">·</span>
                                        <span class="font-semibold text-[#0F172A] dark:text-neutral-100">Tiene {{ datosVenta.puntos.saldo }} puntos</span>
                                    </p>
                                    <!-- con abono o pedido la línea de arriba ya lo dice todo: no se repite el mensaje -->
                                    <p v-else-if="!(datosVenta?.abono > 0) && !datosVenta?.pedido && !datosVenta?.detraccion && !datosVenta?.retencion" class="mt-0.5 text-sm text-[#64748B] dark:text-neutral-400">{{ ventaExitosa.mensaje }}</p>
                                </div>
                            </div>
                            <div v-if="datosVenta" class="space-y-1.5 text-sm md:justify-self-end md:text-right">
                                <template v-if="datosVenta.electronico">
                                    <div class="flex flex-wrap items-center gap-2 md:justify-end">
                                        <span class="text-[#64748B] dark:text-neutral-400">Estado SUNAT:</span>
                                        <span class="inline-flex items-center gap-1.5 rounded-lg px-2 py-0.5 text-xs font-semibold ring-1" :class="badgeSunat.clase">
                                            <LoaderCircle v-if="badgeSunat.spinner" class="size-3.5 animate-spin" />
                                            {{ badgeSunat.texto }}
                                        </span>
                                    </div>
                                    <p v-if="badgeSunat.detalle" class="text-xs text-[#64748B] dark:text-neutral-400">{{ badgeSunat.detalle }}</p>
                                    <p>
                                        <span class="text-[#64748B] dark:text-neutral-400">Envío automático:</span>
                                        <span class="font-medium" :class="datosVenta.envio_automatico ? 'text-[#10B981] dark:text-emerald-400' : 'text-[#64748B] dark:text-neutral-400'">
                                            {{ datosVenta.envio_automatico ? 'Activado' : 'Desactivado' }}
                                        </span>
                                    </p>
                                </template>
                                
                            </div>
                        </div>

                        <!-- Vista previa -->
                        <div v-if="urlPdf" class="px-5 pt-3 sm:px-6">
                            <div class="flex flex-wrap items-end justify-between gap-2 border-b border-[#E2E8F0] dark:border-neutral-800">
                                <div class="flex gap-1">
                                    <button
                                        v-for="f in formatosPdf"
                                        :key="f.v"
                                        type="button"
                                        class="-mb-px border-b-2 px-4 py-2 text-sm font-medium transition-colors"
                                        :class="formatoPdf === f.v
                                            ? 'border-[#4F46E5] text-[#4F46E5] dark:border-indigo-400 dark:text-indigo-300'
                                            : 'border-transparent text-[#64748B] hover:text-[#0F172A] dark:text-neutral-400 dark:hover:text-neutral-100'"
                                        @click="formatoPdf = f.v"
                                    >
                                        {{ f.label }}
                                    </button>
                                </div>
                                <div class="flex items-center gap-2 pb-1.5">
                                    <button
                                        v-if="modoImpresion === 'directa' && ventaExitosa.ticket"
                                        type="button"
                                        class="inline-flex h-8 items-center gap-1.5 rounded-xl border border-[#E2E8F0] px-3 text-xs font-medium text-[#0F172A] hover:bg-slate-50 dark:border-neutral-700 dark:text-neutral-200 dark:hover:bg-neutral-800"
                                        @click="imprimirTicket(ventaExitosa.ticket)"
                                    >
                                        <Printer class="size-3.5" />
                                        Reimprimir ticket
                                    </button>
                                    <button
                                        v-if="!pantallaChica"
                                        type="button"
                                        class="inline-flex h-8 items-center gap-1.5 rounded-xl border border-[#E2E8F0] px-3 text-xs font-medium text-[#0F172A] hover:bg-slate-50 dark:border-neutral-700 dark:text-neutral-200 dark:hover:bg-neutral-800"
                                        @click="abrirPdfEnPestana"
                                    >
                                        <ExternalLink class="size-3.5" />
                                        Abrir en pestaña
                                    </button>
                                </div>
                            </div>
                            <button
                                v-if="pantallaChica"
                                type="button"
                                class="mt-3 flex w-full items-center justify-center gap-2 rounded-xl border border-[#E2E8F0] bg-slate-50 px-4 py-4 text-sm font-semibold text-[#4F46E5] hover:bg-slate-100 dark:border-neutral-800 dark:bg-neutral-950 dark:text-indigo-300"
                                @click="abrirPdfEnPestana"
                            >
                                <ExternalLink class="size-4" />
                                Ver {{ formatosPdf.find((f) => f.v === formatoPdf)?.label ?? 'comprobante' }} en PDF
                            </button>
                            <div v-else class="relative mt-3 h-[60vh] overflow-hidden rounded-xl border border-[#E2E8F0] bg-slate-50 dark:border-neutral-800 dark:bg-neutral-950">
                                <div v-if="cargandoPdf" class="absolute inset-0 grid place-items-center text-sm text-[#64748B] dark:text-neutral-400">
                                    <span class="inline-flex items-center gap-2">
                                        <LoaderCircle class="size-4 animate-spin" />
                                        Cargando vista previa…
                                    </span>
                                </div>
                                <iframe
                                    :key="urlPdf"
                                    :src="urlPdf"
                                    title="Vista previa del comprobante"
                                    class="relative size-full"
                                    :class="cargandoPdf ? 'opacity-0' : 'opacity-100'"
                                    @load="cargandoPdf = false"
                                />
                            </div>
                        </div>

                        <!-- Correo / WhatsApp -->
                        <div v-if="idVenta" class="grid gap-4 px-5 py-4 sm:px-6 md:grid-cols-2">
                            <form @submit.prevent="enviarCorreoVenta">
                                <label class="mb-1 block text-xs font-medium text-[#64748B] dark:text-neutral-400">Enviar por correo</label>
                                <div class="flex">
                                    <input
                                        v-model="formCorreoVenta.email"
                                        type="email"
                                        placeholder="cliente@correo.com"
                                        class="h-10 min-w-0 flex-1 rounded-l-xl border border-r-0 border-[#E2E8F0] bg-white px-3 text-sm placeholder-neutral-400 focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/20 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:placeholder-neutral-500"
                                        @input="correoVentaEnviado = false"
                                    />
                                    <button
                                        type="submit"
                                        :disabled="formCorreoVenta.processing"
                                        class="inline-flex h-10 shrink-0 items-center gap-1.5 rounded-r-xl bg-[#4F46E5] px-4 text-sm font-semibold text-white transition-colors hover:bg-[#4338CA] disabled:cursor-not-allowed disabled:opacity-60"
                                    >
                                        <LoaderCircle v-if="formCorreoVenta.processing" class="size-4 animate-spin" />
                                        <Mail v-else class="size-4" />
                                        Enviar
                                    </button>
                                </div>
                                <p v-if="formCorreoVenta.errors.email" class="mt-1 text-xs text-red-600 dark:text-red-400">{{ formCorreoVenta.errors.email }}</p>
                                <p v-else-if="correoVentaEnviado" class="mt-1 text-xs font-medium text-[#10B981] dark:text-emerald-400">Enviado ✓</p>
                            </form>
                            <form v-if="datosVenta" @submit.prevent="enviarWhatsapp">
                                <label class="mb-1 block text-xs font-medium text-[#64748B] dark:text-neutral-400">Enviar por WhatsApp</label>
                                <div class="flex">
                                    <span class="inline-flex h-10 shrink-0 items-center rounded-l-xl border border-r-0 border-[#E2E8F0] bg-slate-50 px-3 text-sm text-[#64748B] dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-400">+51</span>
                                    <input
                                        v-model="telefonoVenta"
                                        type="tel"
                                        inputmode="numeric"
                                        maxlength="11"
                                        placeholder="987654321"
                                        class="h-10 min-w-0 flex-1 border border-r-0 border-[#E2E8F0] bg-white px-3 text-sm placeholder-neutral-400 focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/20 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:placeholder-neutral-500"
                                        @input="errorTelefono = ''"
                                    />
                                    <button
                                        type="submit"
                                        class="inline-flex h-10 shrink-0 items-center gap-1.5 rounded-r-xl bg-[#10B981] px-4 text-sm font-semibold text-white transition-colors hover:bg-emerald-600"
                                    >
                                        <MessageCircle class="size-4" />
                                        Enviar
                                    </button>
                                </div>
                                <p v-if="errorTelefono" class="mt-1 text-xs text-red-600 dark:text-red-400">{{ errorTelefono }}</p>
                            </form>
                        </div>
                    </div>

                    <div class="flex shrink-0 justify-center border-t border-[#E2E8F0] px-5 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] dark:border-neutral-800">
                        <button
                            type="button"
                            class="inline-flex h-11 w-full items-center justify-center rounded-xl bg-[#4F46E5] px-6 sm:w-auto sm:min-w-48 text-sm font-semibold text-white transition-colors hover:bg-[#4338CA]"
                            @click="nuevaVenta"
                        >
                            Nueva venta
                        </button>
                    </div>
                </div>
            </div>
        </Teleport>

        <!-- ============ Modal ayuda impresión directa ============ -->
        <Teleport to="body">
            <div v-if="ayudaImpresion" class="fixed inset-0 z-50 grid place-items-center p-4">
                <div class="fixed inset-0 bg-neutral-950/60" @click="ayudaImpresion = false" />
                <div class="relative w-full max-w-lg rounded-2xl border border-stone-200 bg-white text-neutral-900 shadow-xl dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-100">
                    <div class="flex items-center justify-between border-b border-stone-200 px-6 py-4 dark:border-neutral-800">
                        <div class="flex items-center gap-2">
                            <Printer class="size-5 text-emerald-600 dark:text-emerald-400" />
                            <h3 class="font-semibold tracking-tight">Impresión directa</h3>
                        </div>
                        <button
                            class="rounded-lg p-1.5 text-neutral-400 hover:bg-stone-100 hover:text-neutral-700 dark:hover:bg-neutral-800 dark:hover:text-neutral-200"
                            @click="ayudaImpresion = false"
                        >
                            <X class="size-5" />
                        </button>
                    </div>
                    <ol class="list-decimal space-y-3 px-6 py-5 pl-11 text-sm text-neutral-700 dark:text-neutral-300">
                        <li>Instala el driver de tu impresora térmica y márcala como predeterminada en Windows.</li>
                        <li>
                            Crea un acceso directo de Google Chrome y agrega al final del destino:
                            <code class="rounded bg-stone-100 px-1 py-0.5 text-xs dark:bg-neutral-800">--kiosk-printing</code>
                            (ejemplo:
                            <code class="rounded bg-stone-100 px-1 py-0.5 text-xs break-all dark:bg-neutral-800">"C:\Program Files\Google\Chrome\Application\chrome.exe" --kiosk-printing</code>).
                        </li>
                        <li>Abre el POS desde ese acceso directo y elige "Directa": cada venta se imprime sin preguntar.</li>
                        <li>En Sucursales → Cajas puedes elegir el ancho del papel (58 u 80 mm).</li>
                    </ol>
                    <div class="flex justify-end border-t border-stone-200 px-6 py-4 dark:border-neutral-800">
                        <button
                            class="inline-flex h-10 items-center justify-center rounded-xl bg-emerald-600 px-5 text-sm font-semibold text-white transition-colors hover:bg-emerald-700"
                            @click="ayudaImpresion = false"
                        >
                            Entendido
                        </button>
                    </div>
                </div>
            </div>
        </Teleport>

        <!-- ============ Historial del producto (compras y ventas) ============ -->
        <HistorialProducto v-if="historialProducto" :producto="historialProducto" @cerrar="historialProducto = null" />

        <!-- ============ Modal cliente rápido ============ -->
        <Teleport to="body">
            <!-- por encima del cobro: también se abre desde ahí -->
            <div v-if="modalCliente" class="fixed inset-0 z-[60] grid place-items-center p-4">
                <div class="fixed inset-0 bg-neutral-950/60" @click="modalCliente = false" />
                <form
                    class="relative w-full max-w-sm rounded-2xl border border-stone-200 bg-white p-6 text-neutral-900 shadow-xl dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-100"
                    @submit.prevent="guardarCliente"
                >
                    <div class="mb-4 flex items-center justify-between">
                        <h3 class="font-semibold tracking-tight">Nuevo cliente</h3>
                        <button
                            type="button"
                            class="rounded-lg p-1.5 text-neutral-400 hover:bg-stone-100 hover:text-neutral-700 dark:hover:bg-neutral-800 dark:hover:text-neutral-200"
                            @click="modalCliente = false"
                        >
                            <X class="size-5" />
                        </button>
                    </div>

                    <div class="space-y-4">
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label class="mb-1 block text-sm font-medium" for="nc_tipo">Documento</label>
                                <select id="nc_tipo" v-model="nuevoCliente.tipo_documento_codigo" :class="claseInput">
                                    <option v-for="t in tiposDocumento" :key="t.codigo" :value="t.codigo">{{ t.nombre }}</option>
                                </select>
                            </div>
                            <div>
                                <label class="mb-1 block text-sm font-medium" for="nc_numero">Número</label>
                                <div class="relative">
                                    <input
                                        id="nc_numero"
                                        v-model="nuevoCliente.numero_documento"
                                        type="text"
                                        maxlength="15"
                                        :disabled="esSinDocumento(nuevoCliente.tipo_documento_codigo)"
                                        :class="[claseInput, 'pr-10 disabled:cursor-not-allowed disabled:bg-stone-100 dark:disabled:bg-neutral-800']"
                                        :placeholder="esSinDocumento(nuevoCliente.tipo_documento_codigo) ? '' : '12345678'"
                                        @blur="consultarDocumentoCliente"
                                    />
                                    <button
                                        type="button"
                                        class="absolute top-1/2 right-1.5 grid size-7 -translate-y-1/2 place-items-center rounded-lg text-neutral-400 hover:bg-stone-100 hover:text-emerald-600 dark:hover:bg-neutral-800 dark:hover:text-emerald-400"
                                        title="Buscar en RENIEC / SUNAT"
                                        :disabled="consultandoDoc || esSinDocumento(nuevoCliente.tipo_documento_codigo)"
                                        @click="consultarDocumentoCliente"
                                    >
                                        <LoaderCircle v-if="consultandoDoc" class="size-4 animate-spin" />
                                        <Search v-else class="size-4" />
                                    </button>
                                </div>
                                <p v-if="ayudaDocumento(nuevoCliente.tipo_documento_codigo)" class="mt-1 text-xs text-neutral-400 dark:text-neutral-500">
                                    {{ ayudaDocumento(nuevoCliente.tipo_documento_codigo) }}
                                </p>
                                <p v-if="erroresCliente.numero_documento" class="mt-1 text-xs text-red-600 dark:text-red-400">
                                    {{ erroresCliente.numero_documento[0] }}
                                </p>
                            </div>
                        </div>
                        <div>
                            <label class="mb-1 block text-sm font-medium" for="nc_nombre">Nombre / Razón social *</label>
                            <input id="nc_nombre" v-model="nuevoCliente.nombre" type="text" :class="claseInput" placeholder="Juan Pérez" />
                            <p v-if="erroresCliente.nombre" class="mt-1 text-xs text-red-600 dark:text-red-400">{{ erroresCliente.nombre[0] }}</p>
                        </div>
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label class="mb-1 block text-sm font-medium" for="nc_telefono">Teléfono</label>
                                <input id="nc_telefono" v-model="nuevoCliente.telefono" type="text" :class="claseInput" placeholder="999 999 999" />
                            </div>
                            <div v-if="puede('clientes.credito')">
                                <label class="mb-1 block text-sm font-medium" for="nc_limite">Límite crédito (S/)</label>
                                <input id="nc_limite" v-model="nuevoCliente.limite_credito" type="number" step="0.01" min="0" :class="claseInput" placeholder="0" />
                            </div>
                        </div>
                        <!-- solo con la opción de retenciones y en clientes con RUC -->
                        <label
                            v-if="retencionActiva && nuevoCliente.tipo_documento_codigo === '6'"
                            class="flex cursor-pointer items-start gap-3 rounded-xl border border-stone-200 p-3 transition-colors has-[:checked]:border-emerald-500 has-[:checked]:bg-emerald-50/50 dark:border-neutral-800 dark:has-[:checked]:border-emerald-600 dark:has-[:checked]:bg-emerald-950/20"
                        >
                            <input v-model="nuevoCliente.agente_retencion" type="checkbox" class="mt-0.5 size-4 shrink-0 rounded accent-emerald-600" data-agente-retencion />
                            <span class="min-w-0">
                                <span class="block text-sm font-medium">Es agente de retención</span>
                                <span class="block text-xs text-neutral-500 dark:text-neutral-400">Márcalo solo si SUNAT lo nombró agente de retención (suelen ser empresas grandes; te lo dice tu contador o el cliente). En facturas de más de S/ 700 te paga el 97 % y el 3 % lo paga a SUNAT a tu nombre.</span>
                            </span>
                        </label>
                    </div>

                    <div class="mt-5 flex justify-end gap-2">
                        <button
                            type="button"
                            class="rounded-xl border border-stone-300 px-4 py-2 text-sm font-medium hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800"
                            @click="modalCliente = false"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="guardandoCliente"
                            class="rounded-xl bg-emerald-600 px-5 py-2 text-sm font-semibold text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60"
                        >
                            {{ guardandoCliente ? 'Guardando...' : 'Guardar y usar' }}
                        </button>
                    </div>
                </form>
            </div>
        </Teleport>

        <!-- ============ Modal de cobro ============ -->
        <Teleport to="body">
            <div v-if="modalCobro" class="fixed inset-0 z-50 grid place-items-center p-3 sm:p-4">
                <div class="fixed inset-0 bg-neutral-950/60" @click="modalCobro = false" />
                <div class="scroll-fino relative max-h-[94vh] w-full max-w-md min-w-0 overflow-y-auto md:max-w-[860px] rounded-2xl border border-stone-200 bg-white p-5 supports-[height:100dvh]:max-h-[94dvh] sm:p-6 text-neutral-900 shadow-xl dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-100">
                    <div class="mb-4 flex items-center justify-between" :class="(detraccionVenta || retencionVenta) && !pedidoEnVenta ? 'gap-3' : ''">
                        <!-- con detracción se cobra el neto: la cabecera lo dice y explica de dónde sale -->
                        <div v-if="detraccionVenta && !pedidoEnVenta" class="min-w-0" data-cobro-cabecera-detraccion>
                            <h3 class="text-lg font-semibold tracking-tight">Cobrar {{ dinero(detraccionVenta.neto) }}</h3>
                            <p class="mt-0.5 text-xs text-neutral-500 dark:text-neutral-400">
                                Factura por {{ dinero(total) }} · {{ soles(detraccionVenta.monto) }} los deposita el cliente en el banco
                            </p>
                        </div>
                        <!-- con retención del IGV también se cobra el neto -->
                        <div v-else-if="retencionVenta && !pedidoEnVenta" class="min-w-0" data-cobro-cabecera-retencion>
                            <h3 class="text-lg font-semibold tracking-tight">Cobrar {{ dinero(retencionVenta.neto) }}</h3>
                            <p class="mt-0.5 text-xs text-neutral-500 dark:text-neutral-400">
                                Factura por {{ dinero(total) }} · {{ dinero(retencionVenta.monto) }} los paga el cliente a SUNAT
                            </p>
                        </div>
                        <h3 v-else class="text-lg font-semibold tracking-tight">
                            <template v-if="pedidoEnVenta">Entregar {{ pedidoEnVenta.codigo }}</template>
                            <template v-else>Cobrar {{ dinero(total) }}</template>
                        </h3>
                        <button
                            :class="(detraccionVenta || retencionVenta) && !pedidoEnVenta ? 'shrink-0 self-start' : ''"
                            class="rounded-lg p-1.5 text-neutral-400 hover:bg-stone-100 hover:text-neutral-700 dark:hover:bg-neutral-800 dark:hover:text-neutral-200"
                            @click="modalCobro = false"
                        >
                            <X class="size-5" />
                        </button>
                    </div>

                    <!-- en PC, dos columnas para no hacerlo tan alto: la venta a la izquierda y el pago a la derecha -->
                    <div :class="condicion === 'credito' || sinSaldo || !sinPagos ? 'md:grid md:grid-cols-[minmax(0,5fr)_minmax(0,7fr)]' : ''" data-cobro-columnas>
                        <div class="min-w-0 md:pr-6">
                            <!-- Pedido: total, adelanto ya recibido y saldo que entra hoy -->
                            <div v-if="pedidoEnVenta" class="mb-4 rounded-xl bg-emerald-50 p-4 text-sm dark:bg-emerald-950/40" data-pos-pedido-resumen>
                                <div class="flex justify-between gap-3 text-neutral-600 dark:text-neutral-300">
                                    <span>Total</span>
                                    <span class="tabular-nums">{{ dinero(total) }}</span>
                                </div>
                                <div v-if="adelantoAplicado > 0" class="mt-1 flex justify-between gap-3 text-neutral-600 dark:text-neutral-300" data-pos-adelanto>
                                    <span>Adelanto ya recibido</span>
                                    <span class="tabular-nums">− {{ dinero(adelantoAplicado) }}</span>
                                </div>
                                <div v-if="detraccionVenta" class="mt-1 flex justify-between gap-3 text-neutral-600 dark:text-neutral-300" data-pos-pedido-detraccion>
                                    <span>Detracción (la deposita el cliente)</span>
                                    <span class="tabular-nums">− {{ dinero(detraccionVenta.montoMoneda) }}</span>
                                </div>
                                <div v-if="retencionVenta" class="mt-1 flex justify-between gap-3 text-neutral-600 dark:text-neutral-300" data-pos-pedido-retencion>
                                    <span>Retención (tu cliente la paga a SUNAT)</span>
                                    <span class="tabular-nums">− {{ dinero(retencionVenta.monto) }}</span>
                                </div>
                                <div v-if="!adelantoExcedeNeto" class="mt-2 flex justify-between gap-3 border-t border-emerald-200 pt-2 text-base font-semibold dark:border-emerald-900/60" data-pos-saldo>
                                    <span>Saldo a cobrar</span>
                                    <!-- nunca un saldo negativo: con más adelanto que neto el aviso de abajo explica qué hacer -->
                                    <span class="tabular-nums text-emerald-800 dark:text-emerald-300">{{ dinero(Math.max(0, aCobrar)) }}</span>
                                </div>
                                <!-- más adelanto que lo que el cliente paga con la detracción: así no se puede entregar -->
                                <p
                                    v-if="avisoAdelantoExcedeNeto"
                                    class="mt-2 rounded-xl bg-amber-100 px-3 py-2 text-sm font-medium text-amber-900 dark:bg-amber-500/15 dark:text-amber-200"
                                    data-pos-adelanto-excede
                                >
                                    {{ avisoAdelantoExcedeNeto }}
                                </p>
                                <p v-else-if="adelantoAplicado > 0" class="mt-2 text-xs text-neutral-500 dark:text-neutral-400">
                                    El adelanto ya entró a caja el día que lo dejaron; hoy solo entra el saldo.
                                </p>
                            </div>

                            <!-- Cliente: se puede elegir, cambiar o crear sin cerrar el cobro -->
                            <p class="mb-1.5 text-sm font-medium">Cliente <span v-if="tipoComprobante !== '01'" class="font-normal text-neutral-400">(opcional)</span></p>
                            <div class="mb-3" data-cobro-cliente>
                                <SelectorCliente
                                    en-cobro
                                    v-model:busqueda="buscarCliente"
                                    :cliente="clienteSeleccionado"
                                    :resultados="resultadosCliente"
                                    :es-agente="clienteEsAgente"
                                    :puede-crear="puede('clientes.gestionar')"
                                    @elegir="elegirCliente"
                                    @quitar="clienteSeleccionado = null"
                                    @nuevo="abrirModalCliente"
                                    :recientes="recientesCliente"
                                    @abrir="abrirCliente"
                                    @cerrar="cerrarCliente"
                                />
                            </div>

                            <!-- Canal de venta (opción de la empresa) -->
                            <template v-if="usaCanalVenta">
                                <p class="mb-1.5 text-sm font-medium">Canal de venta</p>
                                <div class="mb-3 grid grid-cols-2 gap-2" data-canal-venta>
                                    <button
                                        v-for="c in [{ valor: 'tienda', texto: 'Tienda' }, { valor: 'online', texto: 'Online' }]"
                                        :key="c.valor"
                                        type="button"
                                        class="h-10 rounded-xl border text-sm font-medium transition-colors"
                                        :class="canalVenta === c.valor
                                            ? 'border-emerald-600 bg-emerald-600 text-white'
                                            : 'border-stone-300 hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800'"
                                        :aria-pressed="canalVenta === c.valor"
                                        @click="canalVenta = c.valor"
                                    >
                                        {{ c.texto }}
                                    </button>
                                </div>
                            </template>

                            <!-- Tipo de comprobante -->
                            <p class="mb-1.5 text-sm font-medium">Comprobante</p>
                            <div class="grid gap-2" :class="!facturacionElectronica ? 'grid-cols-1' : esRus ? 'grid-cols-2' : 'grid-cols-3'">
                                <button
                                    class="h-10 rounded-xl border text-sm font-medium transition-colors"
                                    :class="tipoComprobante === '00'
                                        ? 'border-emerald-600 bg-emerald-600 text-white'
                                        : 'border-stone-300 hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800'"
                                    @click="tipoComprobante = '00'"
                                >
                                    Nota de venta
                                </button>
                                <button
                                    v-if="facturacionElectronica"
                                    class="h-10 rounded-xl border text-sm font-medium transition-colors"
                                    :class="tipoComprobante === '03'
                                        ? 'border-emerald-600 bg-emerald-600 text-white'
                                        : 'border-stone-300 hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800'"
                                    @click="tipoComprobante = '03'"
                                >
                                    Boleta
                                </button>
                                <button
                                    v-if="facturacionElectronica && !esRus"
                                    class="h-10 rounded-xl border text-sm font-medium transition-colors"
                                    :class="tipoComprobante === '01'
                                        ? 'border-emerald-600 bg-emerald-600 text-white'
                                        : 'border-stone-300 hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800'"
                                    @click="tipoComprobante = '01'"
                                >
                                    Factura
                                </button>
                            </div>
                            <p
                                v-if="facturaSinRuc"
                                class="mt-1.5 rounded-lg bg-amber-50 px-2.5 py-1.5 text-xs text-amber-700 dark:bg-amber-500/10 dark:text-amber-400"
                            >
                                La factura necesita un cliente con RUC. Búscalo o créalo antes de cobrar.
                            </p>

                            <!-- N.º de orden de compra del cliente (opción de la empresa): sale impreso y, en factura y boleta, va a SUNAT -->
                            <div v-if="ordenCliente" class="mt-3" data-pos-orden-cliente-campo>
                                <label class="mb-1 block text-sm font-medium" for="pos_orden_compra_cliente">
                                    N.º de orden de compra del cliente
                                    <span class="font-normal text-neutral-400">(opcional)</span>
                                </label>
                                <input
                                    id="pos_orden_compra_cliente"
                                    v-model="ordenCompraCliente"
                                    type="text"
                                    maxlength="20"
                                    autocomplete="off"
                                    :class="[claseInput, ordenClienteInvalida ? 'border-red-400 focus:border-red-500 focus:ring-red-400/30 dark:border-red-500/60' : '']"
                                    placeholder="Ej. 5100000889"
                                    :aria-invalid="ordenClienteInvalida"
                                    data-pos-orden-cliente
                                />
                                <p v-if="ordenClienteInvalida" class="mt-1 text-xs text-red-600 dark:text-red-400" data-pos-orden-cliente-error>
                                    Usa solo letras, números, espacio, punto, guion, guion bajo o barra, y empieza por una letra o un número.
                                </p>
                            </div>

                            <!-- Dato adicional de la venta (opción de la empresa, con el nombre que eligió): solo sale impreso -->
                            <div v-if="datoExtra" class="mt-3" data-pos-dato-extra-campo>
                                <label class="mb-1 block text-sm font-medium" for="pos_dato_extra">
                                    {{ datoExtra }}
                                    <span class="font-normal text-neutral-400">(opcional)</span>
                                </label>
                                <input
                                    id="pos_dato_extra" v-model="datoExtraValor" type="text" maxlength="60" autocomplete="off"
                                    :class="claseInput" placeholder="Sale impreso en el comprobante" data-pos-dato-extra
                                />
                            </div>

                            <!-- Detracción (opción de la empresa; solo en facturas): cuánto deposita el cliente en el banco y cuánto paga al negocio -->
                            <template v-if="esFacturaConDetraccion">
                                <!-- dos tipos en la misma factura: hay que elegir uno -->
                                <div
                                    v-if="mezclaPendiente"
                                    class="mt-3 rounded-xl bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-500/10 dark:text-amber-200"
                                    data-detraccion-mezcla
                                >
                                    <!-- quien no puede ajustar no tiene nada que elegir: se le dice qué hacer -->
                                    <p v-if="!puedeAjustarDetraccion" class="font-medium">
                                        Esta factura mezcla dos tipos de detracción. Haz dos facturas, o pide a un administrador que elija cuál aplicar.
                                    </p>
                                    <template v-else>
                                        <p class="font-semibold">Esta factura mezcla dos tipos de detracción</p>
                                        <p class="mt-0.5 text-xs">SUNAT acepta solo uno por factura. Toca el que corresponde, o cierra y haz dos facturas.</p>
                                        <div class="mt-2 grid gap-2">
                                            <button
                                                v-for="opcion in mezclaDetraccion"
                                                :key="opcion.codigo"
                                                type="button"
                                                class="flex min-h-10 w-full items-center justify-between gap-2 rounded-xl border border-amber-300 bg-white px-3 py-2 text-left text-sm font-medium text-neutral-800 hover:border-emerald-500 dark:border-amber-900/60 dark:bg-neutral-900 dark:text-neutral-100"
                                                :data-detraccion-elegir="opcion.codigo"
                                                @click="elegirDetraccionDeMezcla(opcion)"
                                            >
                                                <span class="min-w-0">{{ nombreDetraccion(opcion.codigo) }}</span>
                                                <span class="flex shrink-0 items-center gap-1 tabular-nums">
                                                    {{ porcentajeTexto(opcion.porcentaje) }}
                                                    <ChevronRight class="size-4 text-neutral-400" />
                                                </span>
                                            </button>
                                            <button
                                                type="button"
                                                class="inline-flex min-h-10 items-center justify-self-start rounded-xl px-2 text-sm font-semibold text-amber-800 underline hover:text-amber-950 dark:text-amber-300 dark:hover:text-amber-100"
                                                data-detraccion-quitar
                                                @click="quitarDetraccion"
                                            >
                                                Cobrar sin detracción
                                            </button>
                                        </div>
                                    </template>
                                </div>

                                <!-- la venta lleva detracción -->
                                <div
                                    v-else-if="detraccionVenta"
                                    class="mt-3 rounded-xl border border-stone-200 bg-stone-50 p-3 text-sm dark:border-neutral-700 dark:bg-neutral-950/60"
                                    data-detraccion-resumen
                                >
                                    <div class="flex min-h-10 items-center justify-between gap-2">
                                        <p class="flex items-center gap-1.5 text-xs font-semibold tracking-wide text-neutral-500 uppercase dark:text-neutral-400">
                                            <Landmark class="size-4 shrink-0 text-neutral-400 dark:text-neutral-500" />
                                            Detracción
                                        </p>
                                        <div v-if="puedeAjustarDetraccion && !editorDetraccion" class="flex shrink-0 gap-2">
                                            <button
                                                type="button"
                                                class="inline-flex min-h-10 items-center rounded-xl px-3 text-sm font-semibold text-emerald-700 hover:bg-emerald-50 dark:text-emerald-400 dark:hover:bg-emerald-950/40"
                                                data-detraccion-cambiar
                                                @click="abrirEditorDetraccion"
                                            >
                                                Cambiar
                                            </button>
                                            <button
                                                type="button"
                                                class="inline-flex min-h-10 items-center rounded-xl px-3 text-sm font-semibold text-neutral-600 hover:bg-stone-100 dark:text-neutral-300 dark:hover:bg-neutral-800"
                                                data-detraccion-quitar
                                                @click="quitarDetraccion"
                                            >
                                                No aplicar
                                            </button>
                                        </div>
                                    </div>
                                    <p class="truncate font-medium" :title="detraccionVenta.nombre" data-detraccion-tipo>{{ detraccionVenta.nombre }}</p>
                                    <!-- la cuenta, como una resta: total − lo que deposita el cliente = lo que paga al negocio -->
                                    <div class="mt-2 space-y-1.5 border-t border-stone-200 pt-2 dark:border-neutral-700">
                                        <div class="flex justify-between gap-3 text-neutral-600 dark:text-neutral-300" data-detraccion-total>
                                            <span>Total de la factura</span>
                                            <span class="shrink-0 tabular-nums">{{ dinero(total) }}</span>
                                        </div>
                                        <div class="text-neutral-600 dark:text-neutral-300" data-detraccion-deposito>
                                            <div class="flex justify-between gap-3">
                                                <span class="min-w-0">Detracción {{ porcentajeTexto(detraccionVenta.porcentaje) }} · la deposita el cliente en tu cuenta del Banco de la Nación</span>
                                                <span class="shrink-0 tabular-nums">− {{ dinero(detraccionVenta.montoMoneda) }}</span>
                                            </div>
                                            <!-- en dólares: el depósito se hace siempre en soles -->
                                            <p v-if="enDolares" class="mt-0.5 text-xs text-neutral-500 dark:text-neutral-400" data-detraccion-deposito-soles>
                                                El cliente deposita {{ soles(detraccionVenta.monto) }} en soles (cambio S/ {{ Number(tcVenta).toFixed(3) }})
                                            </p>
                                        </div>
                                        <div class="flex items-baseline justify-between gap-3 border-t border-stone-200 pt-1.5 dark:border-neutral-700" data-detraccion-neto>
                                            <span class="font-semibold">{{ condicion === 'credito' ? 'El cliente te queda debiendo' : 'El cliente te paga a ti' }}</span>
                                            <span class="shrink-0 text-lg font-bold tabular-nums text-emerald-700 dark:text-emerald-400">{{ dinero(detraccionVenta.neto) }}</span>
                                        </div>
                                    </div>
                                    <p class="mt-1.5 text-xs text-neutral-500 dark:text-neutral-400" data-detraccion-nota>
                                        No es un descuento: esos {{ soles(detraccionVenta.monto) }} también son tuyos, llegan a tu cuenta del Banco de la Nación.
                                    </p>
                                    <p
                                        v-if="detraccionSinCuenta"
                                        class="mt-2 rounded-lg bg-amber-50 px-2.5 py-1.5 text-xs text-amber-700 dark:bg-amber-500/10 dark:text-amber-400"
                                        data-detraccion-sin-cuenta
                                    >
                                        Falta tu cuenta de detracciones del Banco de la Nación: sin ella no se puede emitir esta factura.
                                        <Link v-if="puede('empresa.gestionar')" href="/empresa" class="font-semibold underline">Regístrala en Configuración → Empresa</Link>
                                        <template v-else>Pide al administrador que la registre en Configuración → Empresa.</template>
                                    </p>
                                </div>

                                <!-- el cajero la quitó -->
                                <p
                                    v-else-if="detraccionQuitada"
                                    class="mt-3 flex flex-wrap items-center justify-between gap-x-3 gap-y-1 rounded-xl border border-stone-200 py-1 pr-1 pl-3 text-sm text-neutral-500 dark:border-neutral-700 dark:text-neutral-400"
                                    data-detraccion-quitada
                                >
                                    <!-- (si al quitarla la factura queda con retención del IGV, ya no se cobra el total: lo explica su bloque) -->
                                    <span>{{ retencionVenta ? 'Sin detracción: ahora aplica la retención.' : 'Sin detracción: se cobra el total.' }}</span>
                                    <button
                                        type="button"
                                        class="inline-flex min-h-10 items-center rounded-xl px-2 text-sm font-semibold text-emerald-700 hover:bg-emerald-50 dark:text-emerald-400 dark:hover:bg-emerald-950/40"
                                        data-detraccion-restablecer
                                        @click="restablecerDetraccion"
                                    >
                                        Volver a aplicarla
                                    </button>
                                </p>

                                <!-- ningún producto la lleva: se puede agregar a mano (con retención, el enlace va dentro de su bloque) -->
                                <button
                                    v-else-if="puedeAgregarDetraccion && !editorDetraccion && !retencionVenta"
                                    type="button"
                                    class="mt-2 inline-flex min-h-10 items-center gap-1.5 rounded-xl px-2 text-sm font-semibold text-emerald-700 hover:bg-emerald-50 dark:text-emerald-400 dark:hover:bg-emerald-950/40"
                                    data-detraccion-agregar
                                    @click="abrirEditorDetraccion"
                                >
                                    <Plus class="size-4" />
                                    Agregar detracción a esta factura
                                </button>

                                <!-- elegir tipo y porcentaje -->
                                <div
                                    v-if="editorDetraccionAbierto"
                                    class="mt-2 rounded-xl border border-stone-200 p-3 dark:border-neutral-700"
                                    data-detraccion-editor
                                >
                                    <label class="mb-1 block text-sm font-medium" for="detraccion_tipo">Tipo de detracción</label>
                                    <select
                                        id="detraccion_tipo"
                                        v-model="editorDetraccion.codigo"
                                        :class="claseInput"
                                        data-detraccion-editor-codigo
                                        @change="alElegirTipoDetraccion"
                                    >
                                        <option value="" disabled>Elige el tipo</option>
                                        <optgroup v-for="g in gruposCatalogoDetraccion" :key="g.nombre" :label="g.nombre">
                                            <option v-for="d in g.opciones" :key="d.codigo" :value="d.codigo">{{ etiquetaDetraccion(d) }}</option>
                                        </optgroup>
                                    </select>
                                    <div class="mt-2 flex items-end gap-2">
                                        <div class="w-28 shrink-0">
                                            <label class="mb-1 block text-sm font-medium" for="detraccion_pct">Porcentaje</label>
                                            <div class="relative">
                                                <input
                                                    id="detraccion_pct"
                                                    v-model="editorDetraccion.porcentaje"
                                                    type="number"
                                                    inputmode="decimal"
                                                    step="0.01"
                                                    min="0.01"
                                                    max="100"
                                                    :class="[claseInput, 'sin-flechas pr-8 text-right']"
                                                    data-detraccion-editor-porcentaje
                                                />
                                                <span class="pointer-events-none absolute inset-y-0 right-3 flex items-center text-sm text-neutral-400">%</span>
                                            </div>
                                        </div>
                                        <button
                                            type="button"
                                            class="h-10 min-w-0 flex-1 rounded-xl border border-emerald-600 bg-white px-3 text-sm font-semibold text-emerald-700 hover:bg-emerald-50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-transparent dark:text-emerald-400 dark:hover:bg-emerald-950/40"
                                            :disabled="!editorDetraccionValido"
                                            data-detraccion-editor-aplicar
                                            @click="aplicarEditorDetraccion"
                                        >
                                            Aplicar
                                        </button>
                                        <button
                                            type="button"
                                            class="h-10 shrink-0 rounded-xl border border-stone-300 px-3 text-sm font-medium hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800"
                                            data-detraccion-editor-cancelar
                                            @click="editorDetraccion = null"
                                        >
                                            Cancelar
                                        </button>
                                    </div>
                                    <!-- lo que resultaría con lo elegido, antes de aplicarlo -->
                                    <p v-if="vistaEditorDetraccion && vistaEditorDetraccion.neto > 0" class="mt-2 text-xs text-neutral-500 dark:text-neutral-400" data-detraccion-editor-vista>
                                        Con este tipo el cliente te paga {{ dinero(vistaEditorDetraccion.neto) }} y deposita {{ soles(vistaEditorDetraccion.monto) }}
                                    </p>
                                    <p v-else-if="vistaEditorDetraccion" class="mt-2 text-xs text-red-600 dark:text-red-400" data-detraccion-editor-vista>
                                        Con ese porcentaje la detracción iguala o supera el total de la factura.
                                    </p>
                                </div>
                            </template>

                            <!-- Retención del IGV (opción de la empresa; solo en facturas a un agente de retención y nunca junto a la
                                 detracción): cuánto retiene el cliente y cuánto paga al negocio -->
                            <div
                                v-if="retencionVenta"
                                class="mt-3 rounded-xl border border-stone-200 bg-stone-50 p-3 text-sm dark:border-neutral-700 dark:bg-neutral-950/60"
                                data-retencion-resumen
                            >
                                <div class="flex min-h-10 items-center justify-between gap-2">
                                    <p class="flex items-center gap-1.5 text-xs font-semibold tracking-wide text-neutral-500 uppercase dark:text-neutral-400">
                                        <BadgePercent class="size-4 shrink-0 text-neutral-400 dark:text-neutral-500" />
                                        Retención
                                    </p>
                                    <button
                                        v-if="puedeAjustarRetencion"
                                        type="button"
                                        class="inline-flex min-h-10 shrink-0 items-center rounded-xl px-3 text-sm font-semibold text-neutral-600 hover:bg-stone-100 dark:text-neutral-300 dark:hover:bg-neutral-800"
                                        data-retencion-quitar
                                        @click="quitarRetencion"
                                    >
                                        No aplicar
                                    </button>
                                </div>
                                <p class="truncate font-medium" data-retencion-tipo>Tu cliente es agente de retención</p>
                                <!-- la cuenta, como una resta: total − lo que retiene el cliente = lo que paga al negocio -->
                                <div class="mt-2 space-y-1.5 border-t border-stone-200 pt-2 dark:border-neutral-700">
                                    <div class="flex justify-between gap-3 text-neutral-600 dark:text-neutral-300" data-retencion-total>
                                        <span>Total de la factura</span>
                                        <span class="shrink-0 tabular-nums">{{ dinero(total) }}</span>
                                    </div>
                                    <div class="flex justify-between gap-3 text-neutral-600 dark:text-neutral-300" data-retencion-monto>
                                        <span class="min-w-0">Retención {{ porcentajeTexto(retencionVenta.porcentaje) }} · tu cliente la paga a SUNAT a tu nombre</span>
                                        <span class="shrink-0 tabular-nums">− {{ dinero(retencionVenta.monto) }}</span>
                                    </div>
                                    <div class="flex items-baseline justify-between gap-3 border-t border-stone-200 pt-1.5 dark:border-neutral-700" data-retencion-neto>
                                        <span class="font-semibold">{{ condicion === 'credito' ? 'El cliente te queda debiendo' : 'El cliente te paga a ti' }}</span>
                                        <span class="shrink-0 text-lg font-bold tabular-nums text-emerald-700 dark:text-emerald-400">{{ dinero(retencionVenta.neto) }}</span>
                                    </div>
                                </div>
                                <p class="mt-1.5 text-xs text-neutral-500 dark:text-neutral-400" data-retencion-nota>
                                    No es un descuento: esos {{ dinero(retencionVenta.monto) }} se restan del IGV que pagas a SUNAT. Tu cliente te dará un comprobante de retención.
                                </p>
                                <!-- la factura lleva detracción y ningún producto la trae: se cambia la retención por la detracción -->
                                <button
                                    v-if="puedeAgregarDetraccion && !editorDetraccion"
                                    type="button"
                                    class="mt-2 inline-flex min-h-10 items-center gap-1.5 rounded-xl px-2 text-sm font-semibold text-emerald-700 hover:bg-emerald-50 dark:text-emerald-400 dark:hover:bg-emerald-950/40"
                                    data-detraccion-agregar
                                    @click="abrirEditorDetraccion"
                                >
                                    <Plus class="size-4" />
                                    ¿Lleva detracción? Cambiar por detracción
                                </button>
                            </div>

                            <!-- el cajero decidió no aplicarla -->
                            <p
                                v-else-if="retencionQuitada"
                                class="mt-3 flex flex-wrap items-center justify-between gap-x-3 gap-y-1 rounded-xl border border-stone-200 py-1 pr-1 pl-3 text-sm text-neutral-500 dark:border-neutral-700 dark:text-neutral-400"
                                data-retencion-quitada
                            >
                                <span>Sin retención: se cobra el total.</span>
                                <button
                                    type="button"
                                    class="inline-flex min-h-10 items-center rounded-xl px-2 text-sm font-semibold text-emerald-700 hover:bg-emerald-50 dark:text-emerald-400 dark:hover:bg-emerald-950/40"
                                    data-retencion-restablecer
                                    @click="restablecerRetencion"
                                >
                                    Volver a aplicarla
                                </button>
                            </p>

                            <!-- Condición -->
                            <p class="mt-4 mb-1.5 text-sm font-medium">Condición</p>
                            <div class="grid grid-cols-2 gap-2">
                                <button
                                    class="h-10 rounded-xl border text-sm font-medium transition-colors"
                                    :class="condicion === 'contado'
                                        ? 'border-emerald-600 bg-emerald-600 text-white'
                                        : 'border-stone-300 hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800'"
                                    @click="condicion = 'contado'"
                                >
                                    Contado
                                </button>
                                <button
                                    class="h-10 rounded-xl border text-sm font-medium transition-colors disabled:cursor-not-allowed disabled:opacity-50"
                                    :class="condicion === 'credito'
                                        ? 'border-amber-500 bg-amber-500 text-white'
                                        : 'border-stone-300 hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800'"
                                    :disabled="!puedeFiar || adelantoAplicado > 0"
                                    :title="adelantoAplicado > 0 ? 'Un pedido con adelanto se entrega al contado' : !clienteSeleccionado ? 'Elige un cliente' : !puedeFiar ? 'El cliente no tiene línea de crédito' : undefined"
                                    data-condicion-credito
                                    @click="condicion = 'credito'"
                                >
                                    Crédito (fiado)
                                </button>
                            </div>
                            <p v-if="adelantoAplicado > 0" class="mt-1.5 text-xs text-neutral-400 dark:text-neutral-500">
                                Un pedido con adelanto se entrega al contado.
                            </p>
                            <p v-else-if="!clienteSeleccionado" class="mt-1.5 text-xs text-neutral-400 dark:text-neutral-500">
                                Para fiar, primero elige un cliente.
                            </p>
                            <p v-else-if="!puedeFiar" class="mt-1.5 text-xs text-neutral-400 dark:text-neutral-500" data-sin-linea-credito>
                                Este cliente no tiene línea de crédito.
                            </p>
                        </div>
                        <div v-if="condicion === 'credito' || sinSaldo || !sinPagos" class="min-w-0 md:border-l md:border-stone-200 md:pl-6 md:dark:border-neutral-800">
                            <!-- Crédito: abono opcional y resumen -->
                            <div v-if="condicion === 'credito'" class="mt-4 rounded-xl bg-amber-50 p-4 text-sm md:mt-0 dark:bg-amber-950/40" data-credito-resumen>
                                <div class="flex justify-between gap-3">
                                    <span class="text-neutral-600 dark:text-neutral-300">Crédito disponible</span>
                                    <span class="shrink-0 font-semibold">{{ soles(creditoDisponible) }}</span>
                                </div>
                                <!-- la línea de crédito está en soles: la deuda en dólares se compara por su equivalente -->
                                <p v-if="enDolares" class="mt-1 text-xs text-neutral-500 dark:text-neutral-400" data-credito-equivalente>
                                    La deuda de {{ dinero(Math.max(0, saldoCredito)) }} equivale a {{ soles(Math.max(0, saldoCreditoSoles)) }} al tipo de cambio de hoy (S/ {{ Number(tcVenta).toFixed(3) }}).
                                </p>

                                <!-- fecha de pago acordada (opcional): plazos de un toque o el día exacto -->
                                <div class="mt-3" data-credito-fecha>
                                    <div class="flex items-baseline justify-between gap-3">
                                        <label class="text-sm font-medium" for="credito_fecha_pago">¿Cuándo paga?</label>
                                        <span class="text-xs text-neutral-500 dark:text-neutral-400">Opcional</span>
                                    </div>
                                    <div class="mt-1.5 grid grid-cols-3 gap-2">
                                        <button
                                            v-for="dias in PLAZOS_CREDITO"
                                            :key="dias"
                                            type="button"
                                            class="h-10 rounded-xl border text-sm font-semibold transition-colors"
                                            :class="fechaPago === fechaEnDias(dias)
                                                ? 'border-amber-500 bg-amber-500 text-white'
                                                : 'border-amber-200 bg-white text-neutral-700 hover:border-amber-400 dark:border-amber-900/60 dark:bg-neutral-900 dark:text-neutral-200'"
                                            :aria-pressed="fechaPago === fechaEnDias(dias)"
                                            :data-credito-plazo="dias"
                                            @click="elegirPlazo(dias)"
                                        >
                                            {{ dias }} días
                                        </button>
                                    </div>
                                    <input
                                        id="credito_fecha_pago"
                                        v-model="fechaPago"
                                        type="date"
                                        :min="fechaEnDias(1)"
                                        class="mt-2 h-11 w-full rounded-xl border border-amber-200 bg-white px-3 text-base focus:border-amber-500 focus:outline-none dark:border-amber-900/60 dark:bg-neutral-900"
                                        data-credito-fecha-input
                                    />
                                    <p v-if="fechaPagoInvalida" class="mt-1 text-xs font-medium text-red-600 dark:text-red-400" data-credito-fecha-error>La fecha de pago debe ser posterior a hoy.</p>
                                    <p v-else-if="fechaPago" class="mt-1 text-xs text-neutral-600 dark:text-neutral-300" data-credito-fecha-texto>Paga hasta el {{ fechaPagoTexto }}. Saldrá en el comprobante.</p>
                                </div>

                                <!-- ¿paga algo ahora? toda la fila es pulsable: en el celular el interruptor solo es chico -->
                                <button
                                    type="button"
                                    role="switch"
                                    :aria-checked="abono.activo"
                                    class="mt-3 flex h-11 w-full items-center justify-between gap-3 rounded-xl border border-amber-200 bg-white px-3 text-left dark:border-amber-900/60 dark:bg-neutral-900"
                                    data-abono-toggle
                                    @click="alternarAbono"
                                >
                                    <span class="font-medium">¿Paga algo ahora?</span>
                                    <span
                                        class="relative inline-flex h-6 w-11 shrink-0 rounded-full transition-colors"
                                        :class="abono.activo ? 'bg-amber-500' : 'bg-stone-300 dark:bg-neutral-700'"
                                    >
                                        <span class="absolute top-0.5 left-0.5 size-5 rounded-full bg-white shadow transition-transform" :class="abono.activo ? 'translate-x-5' : ''" />
                                    </span>
                                </button>

                                <template v-if="abono.activo">
                                    <label class="mt-3 mb-1 block text-sm font-medium" for="abono_monto">Paga ahora</label>
                                    <div class="relative">
                                        <span class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-sm text-neutral-400">{{ simbolo }}</span>
                                        <input
                                            id="abono_monto"
                                            ref="inputAbono"
                                            v-model="abono.monto"
                                            type="number"
                                            inputmode="decimal"
                                            step="0.01"
                                            min="0"
                                            :max="totalNeto"
                                            placeholder="0.00"
                                            class="sin-flechas h-11 w-full rounded-xl border border-stone-300 bg-white pr-3 text-right text-base font-semibold focus:border-amber-500 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950"
                                            :class="enDolares ? 'pl-12' : 'pl-9'"
                                            data-abono-monto
                                            @focus="$event.target.select()"
                                            @blur="normalizarMontoAbono"
                                        />
                                    </div>
                                </template>

                                <!-- resumen: cuánto paga y cuánto queda fiado, pegado al monto para verlo sin hacer scroll -->
                                <div class="mt-3 space-y-1 border-t border-amber-200 pt-3 dark:border-amber-900/60">
                                    <div class="flex justify-between text-neutral-600 dark:text-neutral-300">
                                        <span>{{ detraccionVenta || retencionVenta ? 'Total de la factura' : 'Total de la venta' }}</span>
                                        <span>{{ dinero(total) }}</span>
                                    </div>
                                    <div v-if="detraccionVenta" class="flex justify-between gap-3 text-neutral-600 dark:text-neutral-300" data-credito-detraccion>
                                        <span class="min-w-0">Detracción · la deposita el cliente en el banco</span>
                                        <span class="shrink-0">− {{ dinero(detraccionVenta.montoMoneda) }}</span>
                                    </div>
                                    <div v-if="retencionVenta" class="flex justify-between gap-3 text-neutral-600 dark:text-neutral-300" data-credito-retencion>
                                        <span class="min-w-0">Retención · tu cliente la paga a SUNAT</span>
                                        <span class="shrink-0">− {{ dinero(retencionVenta.monto) }}</span>
                                    </div>
                                    <div v-if="abono.activo" class="flex justify-between text-neutral-600 dark:text-neutral-300" data-abono-acuenta>
                                        <span>A cuenta ({{ medioDe(abono.medio_pago_codigo)?.nombre }})</span>
                                        <span>− {{ dinero(montoAbono) }}</span>
                                    </div>
                                    <div class="flex justify-between text-base font-semibold" data-abono-saldo>
                                        <span>Queda como deuda</span>
                                        <span :class="saldoCreditoSoles <= creditoDisponible + 0.001 ? 'text-amber-800 dark:text-amber-300' : 'text-red-700 dark:text-red-400'">{{ dinero(Math.max(0, saldoCredito)) }}</span>
                                    </div>
                                </div>
                                <!-- falta el monto: ayuda neutra; lo demás sí es un error -->
                                <p v-if="abonoAyuda" class="mt-2 text-xs text-neutral-500 dark:text-neutral-400" data-abono-ayuda>{{ abonoAyuda }}</p>
                                <p
                                    v-else-if="abonoErrorMensaje || saldoCreditoSoles > creditoDisponible + 0.001"
                                    class="mt-2 rounded-xl bg-red-100 px-3 py-2 text-xs font-semibold text-red-800 dark:bg-red-500/15 dark:text-red-300"
                                    data-abono-error
                                >
                                    {{ abonoErrorMensaje ?? `La deuda de ${dinero(saldoCredito)} excede el crédito disponible.` }}
                                </p>

                                <template v-if="abono.activo">
                                    <p class="mt-3 mb-1.5 text-sm font-medium">¿Con qué paga?</p>
                                    <div class="grid grid-cols-3 gap-2" :class="enDolares ? '' : 'sm:grid-cols-5'" data-abono-medios>
                                        <button
                                            v-for="m in mediosOrdenados"
                                            :key="m.codigo"
                                            type="button"
                                            class="flex h-14 min-w-0 flex-col items-center justify-center gap-0.5 rounded-xl border px-1 text-xs font-medium transition-colors"
                                            :class="abono.medio_pago_codigo === m.codigo
                                                ? 'border-amber-500 bg-amber-100 text-amber-900 ring-1 ring-amber-500 dark:bg-amber-900/40 dark:text-amber-200'
                                                : 'border-stone-300 bg-white text-neutral-600 hover:bg-stone-50 dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-300 dark:hover:bg-neutral-800 dark:hover:text-white'"
                                            :data-abono-medio="m.codigo"
                                            @click="elegirMedioAbono(m.codigo)"
                                        >
                                            <component :is="ICONO_MEDIO[m.codigo] ?? Banknote" class="size-4" />
                                            <span class="w-full truncate text-center">{{ NOMBRE_ABONO[m.codigo] ?? m.nombre }}</span>
                                        </button>
                                    </div>

                                    <!-- billetera: QR para que el cliente escanee el abono -->
                                    <div v-if="abonoEsBilletera" class="mt-3">
                                        <PanelBilletera
                                            :codigo="abono.medio_pago_codigo"
                                            :nombre="medioDe(abono.medio_pago_codigo)?.nombre ?? ''"
                                            :datos="cobrosQr[abono.medio_pago_codigo] ?? null"
                                            :monto="montoAbono"
                                        >
                                            <template #vacio>
                                                Confirma el abono en tu celular y registra la venta.
                                            </template>
                                        </PanelBilletera>
                                    </div>
                                    <input
                                        v-if="medioDe(abono.medio_pago_codigo)?.requiere_referencia"
                                        v-model="abono.referencia"
                                        type="text"
                                        :placeholder="referenciaObligatoria(abono.medio_pago_codigo) ? 'N° de operación / referencia' : 'N° de operación (opcional)'"
                                        class="mt-2 h-10 w-full rounded-xl border border-stone-300 bg-white px-3 text-sm focus:border-amber-500 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950"
                                        data-abono-referencia
                                    />
                                </template>
                            </div>

                            <!-- Pedido cubierto por el adelanto: no hay nada que cobrar -->
                            <p
                                v-if="condicion === 'contado' && sinSaldo"
                                class="mt-4 rounded-xl bg-emerald-100 px-4 py-2.5 text-sm font-semibold md:mt-0 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300"
                                data-pos-sin-saldo
                            >
                                ✓ El adelanto cubre el total: no hay nada que cobrar hoy.
                            </p>

                            <!-- Pagos (solo contado) -->
                            <template v-if="condicion === 'contado' && !sinPagos">
                                <p class="mt-4 mb-1.5 text-sm font-medium md:mt-0">Método de pago</p>
                                <div class="grid grid-cols-3 gap-2" data-medios-pago>
                                    <button
                                        v-for="m in mediosOrdenados"
                                        :key="m.codigo"
                                        type="button"
                                        class="flex h-14 min-w-0 flex-col items-center justify-center gap-1 rounded-xl border px-1 text-xs font-medium transition-colors"
                                        :class="medioUnico === m.codigo
                                            ? 'border-emerald-600 bg-emerald-50 text-emerald-700 ring-1 ring-emerald-600 dark:bg-emerald-950/40 dark:text-emerald-300'
                                            : 'border-stone-300 text-neutral-600 hover:bg-stone-50 dark:border-neutral-700 dark:text-neutral-300 dark:hover:bg-neutral-800 dark:hover:text-white'"
                                        :data-medio="m.codigo"
                                        @click="elegirMedio(m.codigo)"
                                    >
                                        <component :is="ICONO_MEDIO[m.codigo] ?? Banknote" class="size-5" />
                                        <span class="w-full truncate text-center">{{ NOMBRE_CORTO[m.codigo] ?? m.nombre }}</span>
                                    </button>
                                    <button
                                        type="button"
                                        class="flex h-14 min-w-0 flex-col items-center justify-center gap-1 rounded-xl border px-1 text-xs font-medium transition-colors"
                                        :class="modoMixto
                                            ? 'border-emerald-600 bg-emerald-50 text-emerald-700 ring-1 ring-emerald-600 dark:bg-emerald-950/40 dark:text-emerald-300'
                                            : 'border-stone-300 text-neutral-600 hover:bg-stone-50 dark:border-neutral-700 dark:text-neutral-300 dark:hover:bg-neutral-800 dark:hover:text-white'"
                                        data-medio="mixto"
                                        @click="activarMixto"
                                    >
                                        <Split class="size-5" />
                                        <span class="w-full truncate text-center">Pago mixto</span>
                                    </button>
                                </div>

                                <!-- Billetera: el QR del negocio para que el cliente escanee -->
                                <div v-if="esBilletera" class="mt-3">
                                    <PanelBilletera
                                        :codigo="medioUnico"
                                        :nombre="medioDe(medioUnico)?.nombre ?? ''"
                                        :datos="cobrosQr[medioUnico] ?? null"
                                        :monto="aCobrar"
                                    >
                                        <template #vacio>
                                            Confirma el pago en tu celular y registra la venta.
                                            <Link v-if="puede('empresa.gestionar')" href="/empresa/cobros-qr" class="font-semibold text-emerald-700 underline dark:text-emerald-400">Sube tu QR</Link>
                                            <template v-else>Pide al administrador que suba el QR.</template>
                                        </template>
                                    </PanelBilletera>
                                    <input
                                        v-model="pagos[0].referencia"
                                        type="text"
                                        placeholder="N° de operación (opcional)"
                                        class="mt-2 h-10 w-full rounded-xl border border-stone-300 bg-white px-3 text-sm focus:border-emerald-500 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950"
                                    />
                                </div>

                                <!-- Tarjeta, transferencia: solo la referencia -->
                                <div v-else-if="medioUnico && !esEfectivoSimple" class="mt-3">
                                    <label class="mb-1 block text-sm font-medium" for="referencia_pago">
                                        N° de operación
                                        <span v-if="!referenciaObligatoria(medioUnico)" class="font-normal text-neutral-400">(opcional)</span>
                                    </label>
                                    <input
                                        id="referencia_pago"
                                        v-model="pagos[0].referencia"
                                        type="text"
                                        placeholder="N° de operación / referencia"
                                        :class="claseInput"
                                    />
                                </div>

                                <div v-if="modoMixto" class="mt-3 flex items-center justify-between">
                                    <p class="text-sm font-medium">Pagos</p>
                                    <button
                                        v-if="pagos.length < 4"
                                        class="inline-flex items-center gap-1 rounded-lg px-2 py-1 text-xs font-medium text-emerald-700 hover:bg-emerald-50 dark:text-emerald-400 dark:hover:bg-emerald-950/40"
                                        @click="agregarPago"
                                    >
                                        <Plus class="size-3.5" />
                                        Agregar medio
                                    </button>
                                </div>

                                <div v-if="modoMixto" class="mt-2 space-y-2">
                                    <div
                                        v-for="(p, i) in pagos"
                                        :key="i"
                                        class="rounded-xl border border-stone-200 p-3 dark:border-neutral-700"
                                    >
                                        <div class="flex gap-2">
                                            <select
                                                v-model="p.medio_pago_codigo"
                                                class="h-10 min-w-0 flex-1 rounded-xl border border-stone-300 bg-white px-3 text-sm focus:border-emerald-500 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950"
                                            >
                                                <option v-for="m in mediosVenta" :key="m.codigo" :value="m.codigo">{{ m.nombre }}</option>
                                            </select>
                                            <input
                                                v-model="p.monto"
                                                type="number"
                                                step="0.01"
                                                min="0"
                                                placeholder="0.00"
                                                @input="completarResto(i)"
                                                class="sin-flechas h-10 w-24 shrink-0 rounded-xl sm:w-28 border border-stone-300 bg-white px-3 text-right text-sm focus:border-emerald-500 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950"
                                            />
                                            <button
                                                v-if="pagos.length > 1"
                                                class="grid size-10 shrink-0 place-items-center rounded-xl text-neutral-400 hover:bg-red-50 hover:text-red-600 dark:hover:bg-red-950/40 dark:hover:text-red-400"
                                                title="Quitar"
                                                @click="quitarPago(i)"
                                            >
                                                <Trash2 class="size-4" />
                                            </button>
                                        </div>
                                        <input
                                            v-if="medioDe(p.medio_pago_codigo)?.requiere_referencia"
                                            v-model="p.referencia"
                                            type="text"
                                            :placeholder="referenciaObligatoria(p.medio_pago_codigo) ? 'N° de operación / referencia' : 'N° de operación (opcional)'"
                                            class="mt-2 h-9 w-full rounded-xl border border-stone-300 bg-white px-3 text-sm focus:border-emerald-500 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950"
                                        />
                                    </div>
                                </div>

                                <!-- descuadre (solo en modo mixto) -->
                                <p
                                    v-if="modoMixto && Math.abs(restante) >= 0.005"
                                    class="mt-2 rounded-xl bg-red-100 px-4 py-2.5 text-sm font-semibold text-red-800 dark:bg-red-500/15 dark:text-red-300"
                                >
                                    {{ restante > 0 ? `Falta asignar ${dinero(restante)}` : `Sobran ${dinero(-restante)}` }}
                                </p>
                                <p
                                    v-else-if="modoMixto && pagos.length > 1"
                                    class="mt-2 rounded-xl bg-emerald-100 px-4 py-2.5 text-sm font-semibold text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300"
                                >
                                    ✓ Pagos completos
                                </p>
                            </template>

                            <!-- Efectivo simple: recibido y vuelto -->
                            <div v-if="condicion === 'contado' && !sinPagos && esEfectivoSimple" class="mt-4">
                                <label class="mb-1 block text-sm font-medium" for="recibido">{{ enDolares ? 'Monto recibido (US$)' : 'Monto recibido' }}</label>
                                <div class="md:flex md:items-start md:gap-2">
                                    <input
                                        id="recibido"
                                        ref="inputRecibido"
                                        v-model="recibido"
                                        type="text"
                                        inputmode="decimal"
                                        autocomplete="off"
                                        :class="[claseInput, 'font-semibold tabular-nums md:w-36 md:shrink-0']"
                                        :placeholder="aCobrar.toFixed(2)"
                                        @input="recibido = limpiarNumero(recibido)"
                                        @focus="$event.target.select()"
                                    />
                                    <div class="mt-2 flex flex-wrap gap-1.5 md:mt-0">
                                        <button
                                            v-for="monto in [aCobrar, Math.ceil(aCobrar / 10) * 10, Math.ceil(aCobrar / 20) * 20, Math.ceil(aCobrar / 50) * 50, Math.ceil(aCobrar / 100) * 100].filter((v, idx, arr) => arr.indexOf(v) === idx)"
                                            :key="monto"
                                            class="rounded-lg border border-stone-200 px-2.5 py-1 text-xs font-medium hover:bg-stone-50 md:h-10 md:rounded-xl dark:border-neutral-700 dark:hover:bg-neutral-800"
                                            @click="recibido = monto.toFixed(2)"
                                        >
                                            {{ dinero(monto) }}
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="sticky -bottom-5 z-10 -mx-5 mt-2 -mb-5 bg-white px-5 pt-3 pb-5 sm:-bottom-6 sm:-mx-6 sm:-mb-6 sm:px-6 sm:pb-6 md:mt-5 md:border-t md:border-stone-200 md:pt-4 dark:bg-neutral-900 md:dark:border-neutral-800">
                        <!-- detracción a medio decidir: por qué el botón está apagado -->
                        <p v-if="editorDetraccionAbierto" class="mb-1.5 text-center text-xs text-amber-700 dark:text-amber-400" data-detraccion-pendiente="editor">
                            Toca Aplicar o Cancelar en la detracción para continuar
                        </p>
                        <p v-else-if="mezclaPendiente && puedeAjustarDetraccion" class="mb-1.5 text-center text-xs text-amber-700 dark:text-amber-400" data-detraccion-pendiente="mezcla">
                            Elige el tipo de detracción para continuar
                        </p>
                        <div class="flex flex-col gap-2 md:flex-row md:gap-4">
                            <!-- efectivo: el vuelto, siempre a la vista junto al botón -->
                            <p
                                v-if="condicion === 'contado' && !sinPagos && vuelto !== null"
                                class="flex items-center rounded-xl px-4 py-2.5 text-sm font-semibold md:h-12 md:w-80 md:shrink-0 md:py-0 md:text-base"
                                :class="vuelto >= 0
                                    ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300'
                                    : 'bg-red-100 text-red-800 dark:bg-red-500/15 dark:text-red-300'"
                                data-cobro-vuelto
                            >
                                {{ vuelto === 0 ? 'Monto exacto · sin vuelto' : vuelto > 0 ? `${enDolares ? 'Vuelto en dólares' : 'Vuelto'}: ${dinero(vuelto)}` : `Falta: ${dinero(Math.abs(vuelto))}` }}
                            </p>
                            <button
                                class="inline-flex h-12 w-full items-center justify-center gap-2 rounded-xl text-base font-semibold text-white transition-colors disabled:cursor-not-allowed disabled:opacity-50"
                                :class="condicion === 'credito' ? 'bg-amber-500 hover:bg-amber-600' : 'bg-emerald-600 hover:bg-emerald-700'"
                                :disabled="!puedeCobrar"
                                data-pos-confirmar
                                @click="cobrar"
                            >
                                {{ procesando
                                    ? 'Registrando venta...'
                                    : condicion === 'credito'
                                        ? abono.activo && abonoValido
                                            ? `Fiar ${dinero(saldoCredito)} · a cuenta ${dinero(montoAbono)}`
                                            : `Fiar · ${dinero(totalNeto)}`
                                        : sinSaldo
                                            ? 'Entregar · pagado con el adelanto'
                                            : esBilletera
                                                ? `Ya pagó · Confirmar ${dinero(aCobrar)}`
                                                : adelantoExcedeNeto
                                                    ? 'Entregar pedido'
                                                    : pedidoEnVenta
                                                        ? `Entregar y cobrar · ${dinero(aCobrar)}`
                                                    : `Confirmar venta · ${dinero(aCobrar)}` }}
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </Teleport>
        </div>
    </AppLayout>
</template>
