<script setup>
import { fechaLocal } from '@/utils/fechas'
import { computed, nextTick, reactive, ref, watch } from 'vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import { Boxes, Building2, ChevronRight, ClipboardCheck, HandCoins, Info, Layers, Link2, LoaderCircle, MapPin, Minus, Package, Plus, RotateCcw, ScanBarcode, Search, Trash2, Truck, X } from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import { useBuscadorRemoto } from '@/composables/buscadorRemoto'
import EscanerCamara from '@/Components/EscanerCamara.vue'
import CapturaSeries from '@/Components/Series/CapturaSeries.vue'
import MatrizCantidades from '@/Components/Variantes/MatrizCantidades.vue'
import { puedeEscanear } from '@/composables/escaner'
import { agruparPorModelo, buscarConModelos } from '@/utils/variantes'

const props = defineProps({
    productos: { type: Array, required: true },
    tiposComprobante: { type: Array, required: true },
    sucursalDestino: { type: String, default: null },
    // viendo "todas las sucursales": se elige aquí cuál recibe la compra
    sucursales: { type: Array, default: () => [] },
    // caja abierta de quien registra (para descontar la compra al contado) y los medios de pago
    caja: { type: Object, default: () => ({ abierta: false, efectivo: 0 }) },
    mediosPago: { type: Array, default: () => [] },
    // variantes (tallas y colores): modelos de los productos con `grupo_id` [{ id, nombre, atributos }]; vacío si no hay
    modelos: { type: Array, default: () => [] },
    // opción de la empresa "Datos para el contador en compras": { igv: 18 }; sin la opción no llega y el bloque no existe
    contable: { type: Object, default: null },
    // solo al convertir una orden de compra (opción de la empresa): { id, codigo, moneda, tipo_cambio, factor_igv,
    // proveedor, lineas: [{ id, descripcion, codigo_proveedor, unidad, cantidad, precio_unitario, presentacion_id, costo_propuesto }] }
    orden: { type: Object, default: null },
})

const soles = (n) => `S/ ${Number(n ?? 0).toFixed(2)}`

// ================= cabecera =================
const form = useForm({
    sucursal_id: props.sucursales[0]?.id ?? null,
    proveedor_id: null,
    tipo_comprobante_codigo: '',
    serie_numero: '',
    fecha: fechaLocal(), // la de hoy en la hora local (no UTC: de noche marcaba mañana)
    es_credito: false,
    fecha_vencimiento: '',
    pagar_desde_caja: false, // siempre desmarcada: descontar de la caja es una decisión explícita en cada compra
    medio_pago_codigo: 'efectivo',
    referencia_pago: '',
    items: [],
})

// ================= proveedor =================
const proveedorSeleccionado = ref(null)
const buscarProveedor = ref('')
const resultadosProveedor = ref([])

// al hacer clic, sin escribir, trae los recientes; al escribir, filtra
const { abrir: abrirProveedor, cerrar: cerrarProveedor, mostrandoRecientes: recientesProveedor } = useBuscadorRemoto('/proveedores/buscar', buscarProveedor, resultadosProveedor)

function elegirProveedor(p) {
    proveedorSeleccionado.value = p
    form.proveedor_id = p.id
    buscarProveedor.value = ''
    resultadosProveedor.value = []
}

function quitarProveedor() {
    proveedorSeleccionado.value = null
    form.proveedor_id = null
}

// --- modal nuevo proveedor ---
const modalProveedor = ref(false)
const nuevoProveedor = ref({ razon_social: '', ruc: '', contacto: '', telefono: '' })
const erroresProveedor = ref({})
const guardandoProveedor = ref(false)
const consultandoRucProv = ref(false)

async function consultarRucProveedor() {
    const ruc = nuevoProveedor.value.ruc.trim()
    if (!/^\d{11}$/.test(ruc) || consultandoRucProv.value) return
    consultandoRucProv.value = true
    try {
        const r = await fetch(`/consultas/ruc/${ruc}`, { headers: { Accept: 'application/json' } })
        const datos = await r.json()
        if (r.ok && datos.razon_social) nuevoProveedor.value.razon_social = datos.razon_social
    } catch {
        // consulta opcional: se puede completar a mano
    } finally {
        consultandoRucProv.value = false
    }
}

async function guardarProveedor() {
    guardandoProveedor.value = true
    erroresProveedor.value = {}
    try {
        const r = await fetch('/proveedores', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-XSRF-TOKEN': decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? ''),
            },
            body: JSON.stringify({
                razon_social: nuevoProveedor.value.razon_social,
                ruc: nuevoProveedor.value.ruc || null,
                contacto: nuevoProveedor.value.contacto || null,
                telefono: nuevoProveedor.value.telefono || null,
            }),
        })
        const datos = await r.json()
        if (!r.ok) {
            erroresProveedor.value = datos.errors ?? { razon_social: [datos.message ?? 'No se pudo guardar.'] }
            return
        }
        elegirProveedor(datos)
        modalProveedor.value = false
        nuevoProveedor.value = { razon_social: '', ruc: '', contacto: '', telefono: '' }
    } finally {
        guardandoProveedor.value = false
    }
}

// ================= items =================
const buscarProducto = ref('')

// lo escrito contra los productos (nombre, código o código de barras) y, si hay variantes, contra sus modelos:
// los modelos salen primero y de sus variantes solo las que lo escrito señala de forma concreta
const resultadosBusqueda = computed(() => buscarConModelos(
    buscarProducto.value,
    props.productos,
    modelosCompra.value,
    (p, texto) => p.nombre.toLowerCase().includes(texto)
        || p.codigo_interno.toLowerCase().includes(texto)
        || p.presentaciones.some((pres) => pres.codigo_barras === texto),
))
const resultadosProducto = computed(() => resultadosBusqueda.value.productos)
const resultadosModelo = computed(() => resultadosBusqueda.value.modelos)

// ---- variantes (tallas y colores): el modelo entero se compra con una matriz de cantidades ----
// Map grupo_id → { id, nombre, modelo, variantes }; vacío si la empresa no tiene variantes
const modelosCompra = computed(() => agruparPorModelo(props.productos, props.modelos))

const matrizDe = ref(null) // modelo cuya matriz de cantidades está abierta
function abrirMatriz(grupo) {
    matrizDe.value = grupo
    buscarProducto.value = ''
}

const presentacionPrincipal = (producto) => producto.presentaciones.find((p) => p.es_default) ?? producto.presentaciones[0]

// si todas las variantes costaron lo mismo la última vez, ese costo sale de referencia; si no, cada una toma el suyo
function costoComun(grupo) {
    const costos = grupo.variantes.map((v) => presentacionPrincipal(v)?.ultimo_costo ?? null)
    return costos[0] != null && costos.every((c) => c === costos[0]) ? costos[0] : ''
}

// una fila normal por cada variante con cantidad (si ya estaba en la compra, se suma y, si se indicó un costo,
// también lo toma: es el que mostró el total de la matriz); de ahí en adelante es la compra de siempre
function confirmarMatriz({ cantidades, costo }) {
    const grupo = matrizDe.value
    matrizDe.value = null
    for (const variante of grupo.variantes) {
        const unidadesVariante = Number(cantidades[variante.id] ?? 0)
        if (!(unidadesVariante > 0)) continue
        const def = presentacionPrincipal(variante)
        const existente = filas.value.find((f) => f.presentacion_id === def.id)
        if (existente) {
            existente.cantidad = Number(existente.cantidad) + unidadesVariante
            if (costo !== null) existente.costo_unitario = costo
            continue
        }
        const fila = nuevaFila(variante, def)
        fila.cantidad = unidadesVariante
        if (costo !== null) fila.costo_unitario = costo
        filas.value.push(fila)
    }
}

// producto y presentación con ese código de barras exacto (o null)
function buscarPorCodigo(codigo) {
    for (const producto of props.productos) {
        const presentacion = producto.presentaciones.find((p) => p.codigo_barras === codigo)
        if (presentacion) return { producto, presentacion }
    }
    return null
}

// pistola lectora (o Enter al escribir): el código exacto se agrega directo
function alPresionarEnter() {
    const texto = buscarProducto.value.trim()
    if (!texto) return
    const encontrado = buscarPorCodigo(texto)
    if (encontrado) return agregarProducto(encontrado.producto, encontrado.presentacion)
    if (resultadosProducto.value.length === 1) agregarProducto(resultadosProducto.value[0])
}

// ---- escáner con la cámara (celulares) ----
const escanerAbierto = ref(false)
const ultimoEscaneado = ref(null) // presentación recién leída (se resalta en la lista)

function leerCodigoCamara(codigo) {
    const encontrado = buscarPorCodigo(codigo)
    if (!encontrado) return { ok: false, mensaje: `Código ${codigo} no está registrado en tus productos.` }
    const fila = agregarProducto(encontrado.producto, encontrado.presentacion)
    ultimoEscaneado.value = fila.presentacion_id
    nextTick(() => document.getElementById(`escaner-fila-${fila.presentacion_id}`)?.scrollIntoView({ block: 'center', behavior: 'smooth' }))
    return { ok: true, mensaje: `${encontrado.producto.nombre} agregado`, detalle: `x${fila.cantidad}` }
}

// filas: { producto, presentacion_id, cantidad, costo_unitario }
const filas = ref([])

// con código de barras entra la presentación escaneada (p. ej. la caja); si no, la principal
function agregarProducto(producto, presentacion = null) {
    const def = presentacion ?? producto.presentaciones.find((p) => p.es_default) ?? producto.presentaciones[0]
    let fila = filas.value.find((f) => f.presentacion_id === def.id)
    if (fila) {
        fila.cantidad = Number(fila.cantidad) + 1
    } else {
        fila = nuevaFila(producto, def)
        filas.value.push(fila)
    }
    buscarProducto.value = ''
    return fila
}

// una fila de la compra recién agregada (1 unidad de esa presentación)
function nuevaFila(producto, presentacion) {
    return {
        producto,
        presentacion_id: presentacion.id,
        cantidad: 1,
        // de referencia, lo último que se pagó por esa presentación (se puede cambiar)
        costo_unitario: presentacion.ultimo_costo ?? '',
        numero_lote: '',
        fecha_vencimiento: '',
        // productos que controlan serie / IMEI: una por unidad [{ numero, alterna }]
        series: [],
    }
}

// botones − / +: de uno en uno (una cantidad menor a 1, p. ej. 0.5 kg, se escribe en el campo)
function cambiarCantidad(fila, delta) {
    const nueva = Math.round((Number(fila.cantidad || 0) + delta) * 1000) / 1000
    if (nueva > 0) fila.cantidad = nueva
}

// al cambiar la presentación, el costo de referencia es el de esa presentación (si hay)
function cambioPresentacion(fila) {
    const pres = presentacionDe(fila)
    if (pres?.ultimo_costo != null) fila.costo_unitario = pres.ultimo_costo
}
const esCostoAnterior = (fila) => presentacionDe(fila)?.ultimo_costo != null && Number(fila.costo_unitario) === presentacionDe(fila).ultimo_costo

// lotes ya registrados de ese producto (en esta u otra sucursal): un clic llena lote y vencimiento
const lotesSugeridos = (fila) => (fila.producto.lotes_recientes ?? []).filter((l) => l.numero.trim().toUpperCase() !== fila.numero_lote.trim().toUpperCase())
function usarLote(fila, lote) {
    fila.numero_lote = lote.numero
    fila.fecha_vencimiento = lote.vence ?? ''
}
// productos que controlan serie / IMEI: tantas series como unidades entran (cantidad × factor de la presentación)
const seriesEsperadas = (fila) => (fila.producto.controla_serie && fila.producto.controla_stock
    ? Math.max(0, Math.round(Number(fila.cantidad || 0) * Number(presentacionDe(fila)?.factor_conversion ?? 1)))
    : 0)
const faltanSeries = (fila) => fila.producto.controla_serie && fila.producto.controla_stock && fila.series.length !== seriesEsperadas(fila)

// error de validación del servidor sobre las series de una fila (items.N.series.M o items.N.series_alternas.M)
const errorSeries = (indice) => Object.entries(form.errors).find(([campo]) => campo.startsWith(`items.${indice}.series`))?.[1] ?? ''

const fechaCorta = (iso) => (iso ? iso.split('-').reverse().join('/') : 'sin vencimiento')

function presentacionDe(fila) {
    return fila.producto.presentaciones.find((p) => p.id === fila.presentacion_id)
}

function subtotal(fila) {
    return Number(fila.cantidad || 0) * Number(fila.costo_unitario || 0)
}

const total = computed(() => Math.round(filas.value.reduce((suma, f) => suma + subtotal(f), 0) * 100) / 100)
const unidades = computed(() => filas.value.reduce((n, f) => n + Number(f.cantidad || 0), 0))

// ================= desde una orden de compra (solo si llega `orden`) =================
// El proveedor y las líneas vienen de la orden. Cada línea con producto entra como una fila normal con su costo
// propuesto (en soles y con IGV); las escritas a mano esperan a que se elija su producto o se quiten.
// Las cantidades se pueden bajar: lo que no llegó no entra.
const tcOrden = ref(props.orden ? String(props.orden.tipo_cambio ?? '') : '')
const ordenEnDolares = computed(() => props.orden?.moneda === 'USD')
const tcOrdenValido = computed(() => {
    const n = Number(String(tcOrden.value ?? '').replace(',', '.'))
    return n >= 1 && n <= 20 ? n : null
})
// costo en soles con IGV: precio × 1.18 si la orden era "más IGV", × tipo de cambio si era en dólares (como el servidor)
const costoDeOrden = (precio) => {
    const conIgv = Number(precio) * Number(props.orden?.factor_igv ?? 1)
    const enSolesOrden = ordenEnDolares.value ? conIgv * (tcOrdenValido.value ?? 0) : conIgv
    return Math.round(Number(`${enSolesOrden.toFixed(6)}e4`)) / 10000
}
// líneas de la orden escritas a mano, aún sin producto: { linea, buscar }
const pendientesOrden = ref([])

function filaDeOrden(linea, producto, presentacion) {
    const fila = nuevaFila(producto, presentacion)
    const costo = costoDeOrden(linea.precio_unitario)
    return Object.assign(fila, {
        clave: `orden-${linea.id}`,
        cantidad: linea.cantidad,
        costo_unitario: costo,
        // de la orden: su texto (queda en la compra) y su precio, para recalcular el costo si cambia el tipo de cambio
        descripcion: linea.descripcion,
        codigo_proveedor: linea.codigo_proveedor,
        precio_orden: linea.precio_unitario,
        costo_propuesto: costo,
    })
}

if (props.orden) {
    proveedorSeleccionado.value = props.orden.proveedor
    form.proveedor_id = props.orden.proveedor.id
    for (const linea of props.orden.lineas) {
        const producto = linea.presentacion_id ? props.productos.find((p) => p.presentaciones.some((pres) => pres.id === linea.presentacion_id)) : null
        if (producto) filas.value.push(filaDeOrden(linea, producto, producto.presentaciones.find((pres) => pres.id === linea.presentacion_id)))
        else pendientesOrden.value.push({ linea, buscar: '' })
    }
}

// al cambiar el tipo de cambio se recalculan los costos que nadie corrigió a mano
watch(tcOrdenValido, () => {
    for (const fila of filas.value) {
        if (fila.precio_orden == null || Number(fila.costo_unitario) !== Number(fila.costo_propuesto)) continue
        fila.costo_propuesto = costoDeOrden(fila.precio_orden)
        fila.costo_unitario = fila.costo_propuesto
    }
})

const productosParaEnlazar = (texto) => {
    const t = String(texto ?? '').trim().toLowerCase()
    if (!t) return []
    return props.productos
        .filter((p) => p.nombre.toLowerCase().includes(t) || String(p.codigo_interno ?? '').toLowerCase().includes(t) || p.presentaciones.some((pres) => pres.codigo_barras === t))
        .slice(0, 6)
}

function enlazarLinea(pendiente, producto) {
    filas.value.push(filaDeOrden(pendiente.linea, producto, presentacionPrincipal(producto)))
    pendientesOrden.value = pendientesOrden.value.filter((p) => p !== pendiente)
}

function quitarLineaOrden(pendiente) {
    pendientesOrden.value = pendientesOrden.value.filter((p) => p !== pendiente)
}

// productos recién creados en otra pestaña (p. ej. el servicio de una orden de servicio)
const recargandoProductos = ref(false)
function recargarProductos() {
    recargandoProductos.value = true
    router.reload({ only: ['productos'], onFinish: () => (recargandoProductos.value = false) })
}

// pago desde caja: con qué medio y si el efectivo del cajón alcanza (si no, se avisa pero no se bloquea)
// solo se descuenta si la caja abierta es de la sucursal que recibe la compra
const cajaDeOtraSucursal = computed(() => props.caja.abierta && props.sucursales.length > 0 && form.sucursal_id !== props.caja.sucursal_id)
const descuentaDeCaja = computed(() => !form.es_credito && form.pagar_desde_caja && props.caja.abierta && !cajaDeOtraSucursal.value)
const medioElegido = computed(() => props.mediosPago.find((m) => m.codigo === form.medio_pago_codigo))
// lo que sale de la caja es lo que se le paga al proveedor: el total más la percepción, si la cobró (sin ella, el total)
const cajaEnNegativo = computed(() => descuentaDeCaja.value && form.medio_pago_codigo === 'efectivo' && totalAPagar.value > Number(props.caja.efectivo) + 0.005)

// ================= datos para el contador (opción de la empresa) =================
// Base gravada, IGV y no gravado de la compra, para el Registro de compras. Se proponen con las líneas (los costos
// se escriben con IGV incluido: lo de productos con IGV se parte en base + IGV; lo demás va a no gravado) y se
// pueden corregir contra la factura. No tocan el total, el costo ni la deuda.
const CAMPOS_DESGLOSE = [
    { clave: 'total_gravado', etiqueta: 'Base gravada', ayuda: 'En la factura: "Op. gravada"' },
    { clave: 'total_igv', etiqueta: 'IGV', ayuda: `En la factura: "IGV ${Number(props.contable?.igv ?? 18)} %"` },
    { clave: 'total_no_gravado', etiqueta: 'No gravado', ayuda: '"Op. exonerada" o "inafecta". Si no hay, deja 0.00' },
]
const centimos = (n) => Math.round((Number(n) + Number.EPSILON) * 100) / 100
// el total de la compra, línea por línea al céntimo. Es el de la pantalla: el servidor redondea por su cuenta y, en
// las líneas que caen justo en medio céntimo (0.5 × 4.27), puede dar un céntimo más o menos
const totalLineas = computed(() => centimos(filas.value.reduce((suma, f) => suma + centimos(subtotal(f)), 0)))
// cuántos céntimos puede separarse ese total del que calcule el servidor: uno por cada línea en medio céntimo
const margenRedondeo = computed(() => centimos(filas.value.filter((f) => {
    const enCentimos = subtotal(f) * 100
    return Math.abs(Math.abs(enCentimos - Math.floor(enCentimos)) - 0.5) < 1e-6
}).length * 0.01))
// factura y boleta son las que salen en el Registro de compras
const saleEnRegistro = computed(() => ['01', '03'].includes(form.tipo_comprobante_codigo))

const desglosePropuesto = computed(() => {
    const tasa = Number(props.contable?.igv ?? 18) / 100
    const conIgv = centimos(filas.value.filter((f) => f.producto.gravado).reduce((suma, f) => suma + centimos(subtotal(f)), 0))
    const base = centimos(conIgv / (1 + tasa))
    return { total_gravado: base, total_igv: centimos(conIgv - base), total_no_gravado: centimos(totalLineas.value - conIgv) }
})

const desglose = reactive({ total_gravado: '', total_igv: '', total_no_gravado: '' })
// en cuanto se corrige una casilla a mano, la propuesta deja de pisarla (hasta "Usar lo calculado").
// Sin tocar nada, las casillas no viajan: el servidor calcula el desglose con su propio total
const desgloseManual = ref(false)

function proponerDesglose() {
    for (const { clave } of CAMPOS_DESGLOSE) desglose[clave] = desglosePropuesto.value[clave].toFixed(2)
}
function recalcularDesglose() {
    desgloseManual.value = false
    proponerDesglose()
    form.clearErrors('total_gravado', 'total_igv', 'total_no_gravado')
}
watch(desglosePropuesto, () => { if (props.contable && !desgloseManual.value) proponerDesglose() }, { immediate: true })

const desgloseSuma = computed(() => centimos(CAMPOS_DESGLOSE.reduce((suma, { clave }) => suma + Number(desglose[clave] || 0), 0)))
const desgloseDiferencia = computed(() => centimos(totalLineas.value - desgloseSuma.value))
const desgloseSinNegativos = computed(() => CAMPOS_DESGLOSE.every(({ clave }) => Number(desglose[clave] || 0) >= 0))
// cuadra a la vista: suma el total que muestra la pantalla (se aceptan 2 céntimos, por el redondeo de la factura)
const desgloseCuadra = computed(() => desgloseSinNegativos.value && Math.abs(desgloseDiferencia.value) <= 0.02)
// lo corregido a mano solo se frena aquí cuando no cuadra con ningún redondeo posible; en la franja de duda
// (líneas en medio céntimo) decide el servidor, que devuelve su error junto a las casillas
const desgloseBloquea = computed(() => desgloseManual.value
    && (!desgloseSinNegativos.value || Math.abs(desgloseDiferencia.value) > centimos(0.02 + margenRedondeo.value)))
const errorDesglose = computed(() => form.errors.total_gravado || form.errors.total_igv || form.errors.total_no_gravado || '')

// ================= percepción (misma opción de la empresa) =================
// Algunos proveedores cobran, aparte del total de su factura, un porcentaje de percepción (normalmente 2 %).
// Se suma a lo que se le paga (deuda o caja); no cambia el total de la compra ni el costo de los productos.
// Vacía por defecto: si no se escribe un monto, no viaja nada.
const ATAJOS_PERCEPCION = [2, 1, 0.5]
const percepcion = reactive({ porcentaje: '', monto: '' })
// el monto sigue al porcentaje (total × %) hasta que se corrige a mano contra la factura
const percepcionManual = ref(false)

const porcentajePercepcion = computed(() => (percepcion.porcentaje === '' || percepcion.porcentaje === null ? null : Number(percepcion.porcentaje)))
const porcentajeInvalido = computed(() => porcentajePercepcion.value !== null && !(porcentajePercepcion.value >= 0.01 && porcentajePercepcion.value <= 100))

function proponerPercepcion() {
    if (percepcionManual.value) return
    const propuesta = porcentajePercepcion.value !== null && !porcentajeInvalido.value ? centimos(total.value * porcentajePercepcion.value / 100) : 0
    percepcion.monto = propuesta > 0 ? propuesta.toFixed(2) : ''
}
watch([porcentajePercepcion, total], () => { if (props.contable) proponerPercepcion() })

// atajo: pone el porcentaje y vuelve a proponer el monto; tocar el que ya está elegido lo quita
function elegirPorcentaje(valor) {
    percepcionManual.value = false
    percepcion.porcentaje = porcentajePercepcion.value === valor ? '' : valor
    form.clearErrors('percepcion_monto', 'percepcion_porcentaje')
    proponerPercepcion()
}
function quitarPercepcion() {
    percepcionManual.value = false
    percepcion.porcentaje = ''
    percepcion.monto = ''
    form.clearErrors('percepcion_monto', 'percepcion_porcentaje')
}

const montoEscrito = computed(() => percepcion.monto !== '' && percepcion.monto !== null)
// al salir de la casilla el monto queda con dos decimales (6.2 → 6.20), como el que propone el atajo
function formatearPercepcion() {
    if (montoEscrito.value && Number.isFinite(Number(percepcion.monto))) percepcion.monto = Number(percepcion.monto).toFixed(2)
}
const montoPercepcion = computed(() => (props.contable && montoEscrito.value ? centimos(Number(percepcion.monto)) : 0))
// el monto debe ser mayor a 0 y no pasar del total del comprobante; un porcentaje sin monto tampoco se puede guardar
const avisoPercepcion = computed(() => {
    if (!props.contable) return ''
    if (porcentajeInvalido.value) return 'El porcentaje de la percepción va entre 0.01 y 100.'
    if (montoEscrito.value && !(montoPercepcion.value > 0)) return 'La percepción debe ser mayor a 0. Si tu proveedor no te la cobró, deja la casilla vacía.'
    if (montoPercepcion.value > total.value + 0.005) return `La percepción no puede ser mayor que el total del comprobante (${soles(total.value)}).`
    if (porcentajePercepcion.value !== null && !montoEscrito.value && total.value > 0) return 'Escribe el monto de la percepción o quita el porcentaje.'
    return ''
})
const hayPercepcion = computed(() => montoPercepcion.value > 0 && !avisoPercepcion.value)
const errorPercepcion = computed(() => form.errors.percepcion_monto || form.errors.percepcion_porcentaje || '')
// lo que se le paga al proveedor: el total del comprobante más la percepción
const totalAPagar = computed(() => centimos(total.value + (hayPercepcion.value ? montoPercepcion.value : 0)))

const puedeGuardar = computed(() =>
    (!props.orden || (pendientesOrden.value.length === 0 && (!ordenEnDolares.value || tcOrdenValido.value))) &&
    (!props.contable || !desgloseBloquea.value) &&
    !avisoPercepcion.value &&
    filas.value.length > 0 &&
    filas.value.every((f) =>
        Number(f.cantidad) > 0 &&
        f.costo_unitario !== '' &&
        Number(f.costo_unitario) >= 0 &&
        (!f.producto.controla_lote || f.numero_lote.trim() !== '') &&
        !faltanSeries(f),
    ),
)

// por qué todavía no se puede registrar (se muestra en el resumen)
const motivoNoGuardar = computed(() => {
    if (props.orden && pendientesOrden.value.length) {
        return pendientesOrden.value.length === 1
            ? 'Falta enlazar a un producto (o quitar) 1 línea de la orden.'
            : `Falta enlazar a un producto (o quitar) ${pendientesOrden.value.length} líneas de la orden.`
    }
    if (props.orden && ordenEnDolares.value && !tcOrdenValido.value) return 'Escribe el tipo de cambio con que pasas la orden a soles.'
    if (!filas.value.length) return ''
    const sinCosto = filas.value.filter((f) => f.costo_unitario === '').length
    if (sinCosto) return `Falta el costo unitario de ${sinCosto} ${sinCosto === 1 ? 'producto' : 'productos'}.`
    if (filas.value.some((f) => !(Number(f.cantidad) > 0))) return 'Hay productos con cantidad 0.'
    if (filas.value.some((f) => f.producto.controla_lote && f.numero_lote.trim() === '')) return 'Falta el número de lote en algunos productos.'
    const sinSeries = filas.value.find(faltanSeries)
    if (sinSeries) return `Registra las series / IMEI de "${sinSeries.producto.nombre}": van ${sinSeries.series.length} de ${seriesEsperadas(sinSeries)}.`
    if (props.contable && desgloseBloquea.value) return 'En "Datos para el contador", la base, el IGV y lo no gravado deben sumar el total de la compra.'
    if (avisoPercepcion.value) return `En "Datos para el contador": ${avisoPercepcion.value}`
    return ''
})

function guardar() {
    form.items = filas.value.map((f) => ({
        presentacion_id: f.presentacion_id,
        cantidad: Number(f.cantidad),
        costo_unitario: Number(f.costo_unitario),
        numero_lote: f.numero_lote.trim() || null,
        fecha_vencimiento: f.fecha_vencimiento || null,
        // solo en productos que controlan serie: la serie de cada unidad y, en paralelo, su segundo IMEI
        ...(seriesEsperadas(f) > 0
            ? { series: f.series.map((s) => s.numero), series_alternas: f.series.map((s) => s.alterna || null) }
            : {}),
        // solo al convertir una orden: el texto de su línea
        ...(props.orden && f.descripcion ? { descripcion: f.descripcion } : {}),
    }))

    form.transform((data) => ({
        ...data,
        tipo_comprobante_codigo: data.tipo_comprobante_codigo || null,
        serie_numero: data.tipo_comprobante_codigo ? (data.serie_numero || null) : null,
        fecha_vencimiento: data.es_credito ? (data.fecha_vencimiento || null) : null,
        pagar_desde_caja: descuentaDeCaja.value,
        medio_pago_codigo: descuentaDeCaja.value ? data.medio_pago_codigo : null,
        referencia_pago: descuentaDeCaja.value ? (data.referencia_pago || null) : null,
        // datos para el contador: solo viajan con la opción de la empresa. Corregidos a mano van los tres importes;
        // si nadie los tocó va solo la marca y el servidor los calcula con su total (no se clona su redondeo aquí)
        ...(props.contable
            ? (desgloseManual.value
                ? Object.fromEntries(CAMPOS_DESGLOSE.map(({ clave }) => [clave, Number(desglose[clave] || 0)]))
                : { desglose_automatico: true })
            : {}),
        // percepción: solo viaja si se escribió un monto (con su porcentaje, si se indicó)
        ...(hayPercepcion.value
            ? { percepcion_monto: montoPercepcion.value, percepcion_porcentaje: porcentajePercepcion.value }
            : {}),
        // solo al convertir una orden: cuál es y, si era en dólares, con qué tipo de cambio se pasó a soles
        ...(props.orden
            ? { orden_compra_id: props.orden.id, tipo_cambio: ordenEnDolares.value ? tcOrdenValido.value : null }
            : {}),
    })).post('/compras')
}

const claseInput =
    'h-10 w-full rounded-xl border border-stone-300 bg-white px-3 text-sm placeholder-neutral-400 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/30 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:placeholder-neutral-500'
const claseLabel = 'mb-1 block text-sm font-medium'
const claseError = 'mt-1 text-xs text-red-600 dark:text-red-400'
const claseCelda =
    'h-9 rounded-lg border border-stone-200 bg-white px-2 text-sm focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/20 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950'
// campo compuesto (− cantidad +, "S/ costo"): un solo borde que se ilumina al enfocar cualquiera de sus partes
const claseGrupo =
    'flex items-center overflow-hidden rounded-xl border border-stone-200 bg-white transition-colors focus-within:border-emerald-500 focus-within:ring-2 focus-within:ring-emerald-400/20 dark:border-neutral-700 dark:bg-neutral-950'
const claseBotonPaso =
    'grid h-full shrink-0 place-items-center text-[#64748B] transition-colors hover:bg-slate-100 hover:text-[#0F172A] active:bg-slate-200 disabled:pointer-events-none disabled:opacity-30 dark:text-neutral-400 dark:hover:bg-neutral-800 dark:hover:text-neutral-100'
const claseNumeroGrupo =
    'h-full w-full min-w-0 flex-1 bg-transparent text-center text-sm font-medium tabular-nums [appearance:textfield] placeholder:font-normal placeholder:text-neutral-400 focus:outline-none [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none'
const claseFalta = '!border-amber-300 dark:!border-amber-700'
const claseTarjeta = 'rounded-2xl border border-[#E2E8F0] bg-white p-5 sm:p-6 dark:border-neutral-800 dark:bg-neutral-900'
const claseTituloSeccion = 'mb-5 flex items-center gap-2.5 font-semibold tracking-tight'
const claseNumero = 'grid size-6 place-items-center rounded-lg bg-emerald-100 text-xs font-bold text-emerald-700 dark:bg-emerald-950/60 dark:text-emerald-400'
</script>

<template>
    <AppLayout titulo="Nueva compra">
        <div>
            <!-- ============ Encabezado ============ -->
            <div class="mb-6 flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between">
                <div class="min-w-0">
                    <nav class="mb-2 flex items-center gap-1.5 text-xs text-[#64748B] dark:text-neutral-400">
                        <Link href="/dashboard" class="hover:text-[#0F172A] dark:hover:text-neutral-100">Inicio</Link>
                        <ChevronRight class="size-3.5" />
                        <Link href="/compras" class="hover:text-[#0F172A] dark:hover:text-neutral-100">Compras</Link>
                        <ChevronRight class="size-3.5" />
                        <span class="text-[#0F172A] dark:text-neutral-200">Registrar compra</span>
                    </nav>
                    <div class="flex items-center gap-3">
                        <div class="grid size-11 shrink-0 place-items-center rounded-xl bg-emerald-100 text-emerald-600 dark:bg-emerald-950/60 dark:text-emerald-400">
                            <Truck class="size-6" />
                        </div>
                        <div class="min-w-0">
                            <h1 class="text-2xl font-bold tracking-tight">Registrar compra</h1>
                            <p class="text-sm text-[#64748B] dark:text-neutral-400">
                                Registra la mercadería que compras a tu proveedor: el stock y el costo se actualizan al guardar.
                            </p>
                        </div>
                    </div>
                </div>
                <div class="hidden shrink-0 gap-2 lg:flex">
                    <Link
                        href="/compras"
                        class="inline-flex h-11 items-center gap-2 rounded-xl border border-[#E2E8F0] bg-white px-4 text-sm font-medium hover:bg-slate-50 dark:border-neutral-700 dark:bg-neutral-900 dark:hover:bg-neutral-800"
                    >
                        <X class="size-4" />
                        Cancelar
                    </Link>

                </div>
            </div>

            <!-- ============ Desde una orden de compra (solo al convertirla) ============ -->
            <div v-if="orden" class="mb-6 rounded-2xl border border-emerald-200 bg-emerald-50/60 p-4 sm:p-5 dark:border-emerald-900/60 dark:bg-emerald-950/20" data-compra-desde-orden>
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div class="flex min-w-0 items-start gap-3">
                        <div class="grid size-10 shrink-0 place-items-center rounded-xl bg-white text-emerald-600 dark:bg-neutral-900 dark:text-emerald-400">
                            <ClipboardCheck class="size-5" />
                        </div>
                        <div class="min-w-0">
                            <p class="font-semibold">Desde la {{ (orden.titulo ?? 'orden de compra').toLowerCase() }} <span class="font-mono">{{ orden.codigo }}</span></p>
                            <p class="text-xs text-[#475569] dark:text-neutral-300">
                                Revisa lo que llegó: baja la cantidad de lo que no vino y quita lo que no entra. Los costos se proponen en soles y con IGV.
                                <template v-if="ordenEnDolares"> La orden está en dólares: la compra, la deuda y el costo quedan en soles.</template>
                            </p>
                        </div>
                    </div>
                    <div v-if="ordenEnDolares" class="flex shrink-0 items-center gap-2" data-compra-orden-tc>
                        <label class="text-sm font-medium" for="compra_tc_orden">Tipo de cambio</label>
                        <div :class="[claseGrupo, 'h-10 w-32 px-2.5', !tcOrdenValido && claseFalta]">
                            <span class="text-xs text-[#94A3B8]">S/</span>
                            <input
                                id="compra_tc_orden"
                                v-model="tcOrden"
                                type="text"
                                inputmode="decimal"
                                autocomplete="off"
                                placeholder="3.75"
                                :class="[claseNumeroGrupo, 'text-right']"
                                data-compra-orden-tc-input
                                @focus="$event.target.select()"
                            />
                        </div>
                    </div>
                </div>
                <p v-if="ordenEnDolares && Number(orden.tipo_cambio_orden) > 1 && Number(orden.tipo_cambio_orden) !== tcOrdenValido" class="mt-2 text-xs text-[#64748B] dark:text-neutral-400">
                    La orden se emitió con un tipo de cambio de {{ Number(orden.tipo_cambio_orden).toFixed(3) }}; se propone el de hoy. Usa el de la factura de tu proveedor.
                </p>
                <p v-if="form.errors.tipo_cambio" :class="claseError">{{ form.errors.tipo_cambio }}</p>
            </div>

            <div class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_360px]">
                <div class="min-w-0 space-y-6">
                    <!-- ============ 1. Datos del proveedor ============ -->
                    <section :class="claseTarjeta">
                        <h2 :class="claseTituloSeccion"><span :class="claseNumero">1</span> Datos del proveedor</h2>

                        <div class="grid gap-4 md:grid-cols-2">
                            <!-- Proveedor -->
                            <div class="min-w-0">
                                <label :class="claseLabel">Proveedor <span class="font-normal text-[#94A3B8]">(opcional al contado)</span></label>
                                <div v-if="proveedorSeleccionado" class="flex items-center gap-3 rounded-xl border border-emerald-200 bg-emerald-50/60 p-3 dark:border-emerald-900/60 dark:bg-emerald-950/20">
                                    <div class="grid size-10 shrink-0 place-items-center rounded-xl bg-white text-emerald-600 dark:bg-neutral-900 dark:text-emerald-400">
                                        <Building2 class="size-5" />
                                    </div>
                                    <div class="min-w-0 flex-1">
                                        <p class="truncate text-sm font-semibold">{{ proveedorSeleccionado.razon_social }}</p>
                                        <p class="text-xs text-[#64748B] dark:text-neutral-400">
                                            {{ proveedorSeleccionado.ruc ? `RUC: ${proveedorSeleccionado.ruc}` : 'Sin RUC' }}
                                        </p>
                                    </div>
                                    <button
                                        v-if="!orden"
                                        type="button"
                                        class="rounded-lg p-1.5 text-[#64748B] hover:bg-white hover:text-red-600 dark:hover:bg-neutral-900 dark:hover:text-red-400"
                                        title="Cambiar proveedor"
                                        @click="quitarProveedor"
                                    >
                                        <X class="size-4" />
                                    </button>
                                </div>
                                <div v-else class="flex gap-2">
                                    <div class="relative flex-1">
                                        <Search class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-neutral-400" />
                                        <input
                                            v-model="buscarProveedor"
                                            autocomplete="off"
                                            @focus="abrirProveedor" @blur="cerrarProveedor" @keydown.esc="cerrarProveedor"
                                            type="text"
                                            placeholder="Buscar por RUC o razón social..."
                                            :class="[claseInput, 'pl-9']"
                                        />
                                        <div
                                            v-if="resultadosProveedor.length"
                                            @mousedown.prevent
                                            class="absolute top-11 right-0 left-0 scroll-fino z-20 max-h-72 overflow-y-auto rounded-xl border border-stone-200 bg-white shadow-lg dark:border-neutral-700 dark:bg-neutral-800"
                                        >
                                            <p v-if="recientesProveedor" class="px-3.5 pt-2.5 pb-1 text-[11px] font-semibold tracking-wide text-neutral-400 uppercase dark:text-neutral-500" data-recientes>Proveedores recientes</p>
                                            <button
                                                v-for="p in resultadosProveedor"
                                                :key="p.id"
                                                type="button"
                                                class="block w-full px-3.5 py-2.5 text-left text-sm hover:bg-stone-50 dark:hover:bg-neutral-700"
                                                @click="elegirProveedor(p)"
                                            >
                                                <span class="font-medium">{{ p.razon_social }}</span>
                                                <span v-if="p.ruc" class="ml-2 text-xs text-neutral-500 dark:text-neutral-400">{{ p.ruc }}</span>
                                            </button>
                                        </div>
                                    </div>
                                    <button
                                        type="button"
                                        class="inline-flex h-10 shrink-0 items-center gap-1.5 rounded-xl border border-stone-300 px-3 text-sm font-medium hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800"
                                        @click="modalProveedor = true"
                                    >
                                        <Plus class="size-4" />
                                        <span class="hidden sm:inline">Nuevo proveedor</span>
                                        <span class="sm:hidden">Nuevo</span>
                                    </button>
                                </div>
                                <p v-if="form.errors.proveedor_id" :class="claseError">{{ form.errors.proveedor_id }}</p>
                            </div>

                            <!-- Comprobante del proveedor -->
                            <div class="grid grid-cols-2 gap-3">
                                <div>
                                    <label :class="claseLabel" for="tipo_doc">Tipo de comprobante</label>
                                    <select id="tipo_doc" v-model="form.tipo_comprobante_codigo" :class="claseInput">
                                        <option value="">Sin documento</option>
                                        <option v-for="t in tiposComprobante" :key="t.codigo" :value="t.codigo">{{ t.nombre }}</option>
                                    </select>
                                </div>
                                <div>
                                    <label :class="claseLabel" for="serie_numero">Serie - Número</label>
                                    <input
                                        id="serie_numero"
                                        v-model="form.serie_numero"
                                        type="text"
                                        maxlength="20"
                                        :disabled="!form.tipo_comprobante_codigo"
                                        :class="[claseInput, 'disabled:bg-stone-50 disabled:text-neutral-400 dark:disabled:bg-neutral-900']"
                                        placeholder="F001-000123"
                                    />
                                </div>
                            </div>

                            <div>
                                <label :class="claseLabel" for="fecha">Fecha de emisión *</label>
                                <input id="fecha" v-model="form.fecha" type="date" :class="claseInput" />
                                <p v-if="form.errors.fecha" :class="claseError">{{ form.errors.fecha }}</p>
                            </div>

                            <!-- Condición de pago -->
                            <div>
                                <label :class="claseLabel">Condición de pago</label>
                                <div class="grid grid-cols-2 gap-1 rounded-xl bg-stone-100 p-1 dark:bg-neutral-800">
                                    <button
                                        v-for="c in [{ v: false, t: 'Contado' }, { v: true, t: 'Crédito' }]"
                                        :key="c.t"
                                        type="button"
                                        class="h-8 rounded-lg text-sm font-medium transition-colors"
                                        :class="form.es_credito === c.v
                                            ? 'bg-white text-[#0F172A] shadow-sm dark:bg-neutral-950 dark:text-neutral-100'
                                            : 'text-[#64748B] hover:text-[#0F172A] dark:text-neutral-400 dark:hover:text-neutral-100'"
                                        @click="form.es_credito = c.v"
                                    >
                                        {{ c.t }}
                                    </button>
                                </div>
                            </div>

                            <div v-if="form.es_credito" class="md:col-span-2">
                                <div class="grid items-end gap-3 rounded-xl bg-amber-50 p-3 sm:grid-cols-[1fr_auto] dark:bg-amber-950/30">
                                    <div>
                                        <label :class="claseLabel" for="fecha_vencimiento">Fecha de pago acordada</label>
                                        <input id="fecha_vencimiento" v-model="form.fecha_vencimiento" type="date" :min="form.fecha" :class="claseInput" />
                                        <p v-if="form.errors.fecha_vencimiento" :class="claseError">{{ form.errors.fecha_vencimiento }}</p>
                                    </div>
                                    <p class="text-xs text-amber-800 sm:max-w-56 sm:pb-2.5 dark:text-amber-300">
                                        La deuda quedará en <strong>Cuentas por pagar</strong>.<template v-if="!proveedorSeleccionado"> Elige el proveedor.</template>
                                    </p>
                                </div>
                            </div>

                            <!-- Contado: ¿el dinero salió de la caja abierta? -->
                            <div v-else class="md:col-span-2">
                                <div class="rounded-xl bg-slate-50 p-3 dark:bg-neutral-950/60" data-pago-caja>
                                    <label class="flex cursor-pointer items-center justify-between gap-3">
                                        <span>
                                            <span class="block text-sm font-medium">Pagar esta compra con dinero de la caja</span>
                                            <span class="block text-xs text-[#64748B] dark:text-neutral-400">
                                                <template v-if="!caja.abierta">No tienes caja abierta: el stock entra igual, pero el pago no se registra en una caja.</template>
                                                <template v-else-if="cajaDeOtraSucursal">Tu caja abierta ({{ caja.nombre }} · {{ caja.sucursal }}) es de otra sucursal: no se puede pagar con ella.</template>
                                                <template v-else>Actívalo si el dinero sale de {{ caja.nombre }}<template v-if="caja.sucursal"> · {{ caja.sucursal }}</template>: el total se resta de la caja y se ve en su cierre. El stock entra igual, esté activado o no.</template>
                                            </span>
                                        </span>
                                        <span class="relative inline-flex h-6 w-11 shrink-0 items-center">
                                            <input v-model="form.pagar_desde_caja" type="checkbox" role="switch" :disabled="!caja.abierta || cajaDeOtraSucursal" class="peer absolute inset-0 z-10 m-0 size-full cursor-pointer opacity-0 disabled:cursor-not-allowed" aria-label="Pagar esta compra con dinero de la caja" />
                                            <span class="absolute inset-0 rounded-full bg-slate-300 transition-colors peer-checked:bg-emerald-600 peer-focus-visible:ring-2 peer-focus-visible:ring-emerald-400 peer-focus-visible:ring-offset-2 peer-disabled:opacity-40 dark:bg-neutral-700 dark:peer-checked:bg-emerald-600 dark:peer-focus-visible:ring-offset-neutral-900" />
                                            <span class="pointer-events-none absolute left-0.5 size-5 rounded-full bg-white shadow transition-transform peer-checked:translate-x-5 peer-disabled:opacity-70" />
                                        </span>
                                    </label>
                                    <div v-if="descuentaDeCaja" class="mt-3 grid gap-3 sm:grid-cols-2">
                                        <div>
                                            <label :class="claseLabel" for="medio_pago">Pagado con</label>
                                            <select id="medio_pago" v-model="form.medio_pago_codigo" :class="claseInput">
                                                <option v-for="m in mediosPago" :key="m.codigo" :value="m.codigo">{{ m.nombre }}</option>
                                            </select>
                                            <p v-if="form.errors.medio_pago_codigo" :class="claseError">{{ form.errors.medio_pago_codigo }}</p>
                                        </div>
                                        <div v-if="medioElegido?.requiere_referencia">
                                            <label :class="claseLabel" for="referencia_pago">N° de operación</label>
                                            <input id="referencia_pago" v-model="form.referencia_pago" type="text" maxlength="100" :class="claseInput" placeholder="Opcional" />
                                        </div>
                                    </div>
                                    <p v-if="cajaEnNegativo" class="mt-2 text-xs font-medium text-amber-700 dark:text-amber-400" data-aviso-negativo>
                                        En caja hay {{ soles(caja.efectivo) }} en efectivo: con esta compra el efectivo esperado quedará en negativo. Se registra igual.
                                    </p>
                                </div>
                            </div>
                        </div>
                    </section>

                    <!-- ============ 2. Detalle de la compra ============ -->
                    <section :class="claseTarjeta">
                        <h2 :class="claseTituloSeccion"><span :class="claseNumero">2</span> Detalle de la compra</h2>

                        <!-- líneas de la orden escritas a mano: se enlazan a un producto (un servicio es un producto sin stock) o se quitan -->
                        <div v-if="orden && pendientesOrden.length" class="mb-4 rounded-xl border border-amber-200 bg-amber-50/70 p-3 sm:p-4 dark:border-amber-900/60 dark:bg-amber-950/20" data-compra-orden-pendientes>
                            <div class="mb-3 flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
                                <p class="text-sm text-amber-900 dark:text-amber-200">
                                    <strong>{{ pendientesOrden.length === 1 ? '1 línea de la orden' : `${pendientesOrden.length} líneas de la orden` }}</strong>
                                    no {{ pendientesOrden.length === 1 ? 'tiene' : 'tienen' }} producto. Elige a cuál de tus productos corresponde o quítala si no llegó.
                                </p>
                                <div class="flex shrink-0 gap-2 text-xs">
                                    <a href="/productos" target="_blank" rel="noopener" class="inline-flex h-9 items-center rounded-lg border border-amber-300 bg-white px-2.5 font-medium hover:bg-amber-50 dark:border-amber-800 dark:bg-neutral-900 dark:hover:bg-neutral-800" title="Abre Productos en otra pestaña para crear el que falta; luego toca «Actualizar lista»">Crear en Productos</a>
                                    <button type="button" class="inline-flex h-9 items-center gap-1.5 rounded-lg border border-amber-300 bg-white px-2.5 font-medium hover:bg-amber-50 disabled:opacity-50 dark:border-amber-800 dark:bg-neutral-900 dark:hover:bg-neutral-800" :disabled="recargandoProductos" @click="recargarProductos">
                                        <RotateCcw class="size-3.5" :class="recargandoProductos && 'animate-spin'" />
                                        Actualizar lista
                                    </button>
                                </div>
                            </div>
                            <div class="space-y-2">
                                <div
                                    v-for="pendiente in pendientesOrden"
                                    :key="pendiente.linea.id"
                                    class="rounded-xl border border-amber-200 bg-white p-3 dark:border-amber-900/60 dark:bg-neutral-900"
                                    :data-compra-orden-pendiente="pendiente.linea.descripcion"
                                >
                                    <div class="flex items-start gap-2">
                                        <div class="min-w-0 flex-1">
                                            <p class="text-sm font-semibold">{{ pendiente.linea.descripcion }}</p>
                                            <p class="text-xs text-[#64748B] dark:text-neutral-400">
                                                <template v-if="pendiente.linea.codigo_proveedor"><span class="font-mono">{{ pendiente.linea.codigo_proveedor }}</span> · </template>
                                                {{ Number(pendiente.linea.cantidad) }} {{ pendiente.linea.unidad ?? '' }} · costo propuesto {{ soles(costoDeOrden(pendiente.linea.precio_unitario)) }} c/u
                                            </p>
                                        </div>
                                        <button
                                            type="button"
                                            class="inline-flex h-9 shrink-0 items-center gap-1 rounded-lg px-2 text-xs font-medium text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-950/40"
                                            data-compra-orden-quitar
                                            @click="quitarLineaOrden(pendiente)"
                                        >
                                            <Trash2 class="size-3.5" />
                                            Quitar
                                        </button>
                                    </div>
                                    <div class="relative mt-2">
                                        <Link2 class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-amber-600" />
                                        <input
                                            v-model="pendiente.buscar"
                                            type="text"
                                            placeholder="¿Qué producto es? Busca por nombre o código..."
                                            :class="[claseInput, 'pl-9']"
                                            data-compra-orden-enlazar
                                            @keydown.enter.prevent="productosParaEnlazar(pendiente.buscar).length === 1 && enlazarLinea(pendiente, productosParaEnlazar(pendiente.buscar)[0])"
                                        />
                                        <div
                                            v-if="productosParaEnlazar(pendiente.buscar).length"
                                            class="absolute top-full right-0 left-0 z-20 mt-1 overflow-hidden rounded-xl border border-stone-200 bg-white shadow-lg dark:border-neutral-700 dark:bg-neutral-800"
                                        >
                                            <button
                                                v-for="p in productosParaEnlazar(pendiente.buscar)"
                                                :key="p.id"
                                                type="button"
                                                class="flex w-full items-center gap-3 px-3.5 py-2.5 text-left text-sm hover:bg-stone-50 dark:hover:bg-neutral-700"
                                                :data-compra-orden-opcion="p.nombre"
                                                @click="enlazarLinea(pendiente, p)"
                                            >
                                                <span class="min-w-0 flex-1 truncate font-medium">{{ p.nombre }}</span>
                                                <span v-if="!p.controla_stock" class="shrink-0 text-xs text-amber-600 dark:text-amber-400">sin stock</span>
                                                <span class="shrink-0 font-mono text-xs text-neutral-500 dark:text-neutral-400">{{ p.codigo_interno }}</span>
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- celular: una tarjeta por producto, con todos los campos a la vista -->
                        <div v-if="filas.length" class="space-y-3 md:hidden">
                            <div
                                v-for="(fila, i) in filas"
                                :key="fila.clave ?? fila.presentacion_id"
                                class="rounded-2xl border border-[#E2E8F0] p-3 dark:border-neutral-800"
                            >
                                <div class="flex items-start gap-3">
                                    <div class="grid size-11 shrink-0 place-items-center overflow-hidden rounded-xl bg-[#F8FAFC] text-[#CBD5E1] dark:bg-neutral-800 dark:text-neutral-600">
                                        <img v-if="fila.producto.imagen_url" :src="fila.producto.imagen_url" :alt="fila.producto.nombre" class="size-full bg-white object-contain" />
                                        <Package v-else class="size-5" />
                                    </div>
                                    <div class="min-w-0 flex-1">
                                        <p class="text-sm leading-snug font-semibold">{{ fila.producto.nombre }}</p>
                                        <p class="text-xs text-[#94A3B8]">
                                            <span class="font-mono">{{ fila.producto.codigo_interno }}</span>
                                            <template v-if="fila.producto.presentaciones.length === 1"> · {{ presentacionDe(fila)?.nombre }}</template>
                                        </p>
                                        <p v-if="!fila.producto.controla_stock" class="text-xs text-amber-600 dark:text-amber-400">No controla stock: no genera inventario</p>
                                        <p v-if="fila.descripcion" class="text-xs text-emerald-700 dark:text-emerald-400" data-compra-fila-orden>De la orden: {{ fila.descripcion }}<template v-if="fila.codigo_proveedor"> · {{ fila.codigo_proveedor }}</template></p>
                                    </div>
                                    <button
                                        type="button"
                                        class="-mt-1 -mr-1 grid size-9 shrink-0 place-items-center rounded-lg text-neutral-400 hover:bg-red-50 hover:text-red-600 dark:hover:bg-red-950/40 dark:hover:text-red-400"
                                        :aria-label="`Quitar ${fila.producto.nombre}`"
                                        @click="filas.splice(i, 1)"
                                    >
                                        <Trash2 class="size-4" />
                                    </button>
                                </div>

                                <select
                                    v-if="fila.producto.presentaciones.length > 1"
                                    v-model="fila.presentacion_id"
                                    aria-label="Presentación"
                                    :class="[claseCelda, 'mt-3 h-10 w-full text-base']"
                                    @change="cambioPresentacion(fila)"
                                >
                                    <option v-for="pres in fila.producto.presentaciones" :key="pres.id" :value="pres.id">
                                        {{ pres.nombre }} (x{{ pres.factor_conversion }})
                                    </option>
                                </select>

                                <div class="mt-3 grid grid-cols-2 gap-2">
                                    <div>
                                        <span class="mb-1 block text-xs text-[#64748B] dark:text-neutral-400">Cantidad</span>
                                        <div :class="[claseGrupo, 'h-11']">
                                            <button type="button" :class="[claseBotonPaso, 'w-11']" aria-label="Restar" :disabled="Number(fila.cantidad) <= 1" @click="cambiarCantidad(fila, -1)">
                                                <Minus class="size-4" />
                                            </button>
                                            <input
                                                v-model="fila.cantidad"
                                                type="number"
                                                inputmode="decimal"
                                                :step="fila.producto.permite_fraccion ? '0.001' : '1'"
                                                min="0"
                                                aria-label="Cantidad"
                                                :class="[claseNumeroGrupo, 'text-base']"
                                                @focus="$event.target.select()"
                                            />
                                            <button type="button" :class="[claseBotonPaso, 'w-11']" aria-label="Sumar" @click="cambiarCantidad(fila, 1)">
                                                <Plus class="size-4" />
                                            </button>
                                        </div>
                                    </div>
                                    <div>
                                        <span class="mb-1 block text-xs text-[#64748B] dark:text-neutral-400">Costo unitario<span v-if="esCostoAnterior(fila)" class="ml-1 text-emerald-600 dark:text-emerald-400" data-costo-anterior>· último pagado</span></span>
                                        <div :class="[claseGrupo, 'h-11 px-3', fila.costo_unitario === '' && claseFalta]">
                                            <span class="text-sm text-[#94A3B8]">S/</span>
                                            <input
                                                v-model="fila.costo_unitario"
                                                type="number"
                                                inputmode="decimal"
                                                step="0.000001"
                                                min="0"
                                                placeholder="0.00"
                                                aria-label="Costo unitario"
                                                :class="[claseNumeroGrupo, 'text-right text-base']"
                                            />
                                        </div>
                                    </div>
                                </div>

                                <div v-if="fila.producto.controla_lote" class="mt-2 grid grid-cols-2 gap-2 rounded-xl bg-amber-50 p-2.5 dark:bg-amber-950/30">
                                    <label class="block">
                                        <span class="mb-1 block text-xs font-semibold text-amber-700 dark:text-amber-400">Lote *</span>
                                        <input v-model="fila.numero_lote" type="text" maxlength="50" placeholder="N° de lote" :class="[claseCelda, 'h-10 w-full', fila.numero_lote.trim() === '' && '!border-amber-400 dark:!border-amber-700']" />
                                    </label>
                                    <label class="block">
                                        <span class="mb-1 block text-xs text-neutral-500 dark:text-neutral-400">Vence</span>
                                        <input v-model="fila.fecha_vencimiento" type="date" :class="[claseCelda, 'h-10 w-full']" />
                                    </label>
                                    <div v-if="lotesSugeridos(fila).length" class="col-span-2 flex flex-wrap items-center gap-1.5" data-lotes-sugeridos>
                                        <span class="text-xs text-amber-700 dark:text-amber-400">Usar:</span>
                                        <button v-for="l in lotesSugeridos(fila)" :key="l.numero + l.vence" type="button" class="rounded-lg border border-amber-200 bg-white px-2.5 py-1.5 text-left text-xs hover:border-emerald-400 hover:bg-emerald-50 dark:border-amber-800 dark:bg-neutral-950 dark:hover:bg-emerald-950/40" @click="usarLote(fila, l)">
                                            <span class="font-semibold">{{ l.numero }}</span> · vence {{ fechaCorta(l.vence) }} <span class="text-neutral-500">· {{ l.sucursal }}</span>
                                        </button>
                                    </div>
                                </div>

                                <!-- Series / IMEI (productos que controlan serie): una por unidad -->
                                <CapturaSeries v-if="seriesEsperadas(fila) > 0 || fila.series.length" v-model="fila.series" :esperadas="seriesEsperadas(fila)" :producto="fila.producto.nombre" :error="errorSeries(i)" class="mt-2" />

                                <div class="mt-3 flex items-center justify-between border-t border-[#F1F5F9] pt-3 text-sm dark:border-neutral-800">
                                    <span class="text-[#64748B] dark:text-neutral-400">Subtotal</span>
                                    <span class="text-base font-bold tabular-nums">{{ soles(subtotal(fila)) }}</span>
                                </div>
                            </div>
                        </div>

                        <!-- PC y tablet: tabla -->
                        <div v-if="filas.length" class="@container -mx-5 hidden overflow-x-auto sm:-mx-6 md:block">
                            <table class="w-full min-w-[40rem] text-left text-sm">
                                <thead class="border-y border-[#E2E8F0] bg-slate-50 text-xs text-[#64748B] dark:border-neutral-800 dark:bg-neutral-950/50 dark:text-neutral-400">
                                    <tr>
                                        <th class="py-2.5 pl-5 font-semibold sm:pl-6">Producto</th>
                                        <th class="px-2 py-2.5 text-center font-semibold">Cantidad</th>
                                        <th class="px-2 py-2.5 text-right font-semibold">Costo unitario</th>
                                        <th class="px-2 py-2.5 text-right font-semibold">Subtotal</th>
                                        <th class="w-12 py-2.5 pr-5 sm:pr-6" />
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-[#F1F5F9] dark:divide-neutral-800">
                                    <template v-for="(fila, i) in filas" :key="fila.clave ?? fila.presentacion_id">
                                        <tr class="transition-colors hover:bg-slate-50/60 dark:hover:bg-neutral-800/30">
                                            <td class="py-3 pl-5 sm:pl-6">
                                                <div class="flex min-w-52 items-center gap-3">
                                                    <div class="grid size-11 shrink-0 place-items-center overflow-hidden rounded-xl bg-[#F8FAFC] text-[#CBD5E1] dark:bg-neutral-800 dark:text-neutral-600">
                                                        <img v-if="fila.producto.imagen_url" :src="fila.producto.imagen_url" :alt="fila.producto.nombre" class="size-full bg-white object-contain" />
                                                        <Package v-else class="size-5" />
                                                    </div>
                                                    <div class="min-w-0">
                                                        <p class="leading-snug font-semibold">{{ fila.producto.nombre }}</p>
                                                        <p class="text-xs text-[#94A3B8]">
                                                            <span class="font-mono">{{ fila.producto.codigo_interno }}</span>
                                                            <template v-if="fila.producto.presentaciones.length === 1"> · {{ presentacionDe(fila)?.nombre }}</template>
                                                        </p>
                                                        <!-- varias presentaciones (unidad, caja, saco...): se elige aquí mismo -->
                                                        <select
                                                            v-if="fila.producto.presentaciones.length > 1"
                                                            v-model="fila.presentacion_id"
                                                            aria-label="Presentación"
                                                            @change="cambioPresentacion(fila)"
                                                            class="mt-1 h-7 max-w-full rounded-lg border border-stone-200 bg-white pr-6 pl-2 text-xs font-medium focus:border-emerald-500 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950"
                                                        >
                                                            <option v-for="pres in fila.producto.presentaciones" :key="pres.id" :value="pres.id">
                                                                {{ pres.nombre }} (x{{ pres.factor_conversion }})
                                                            </option>
                                                        </select>
                                                        <p v-if="!fila.producto.controla_stock" class="text-xs text-amber-600 dark:text-amber-400">
                                                            No controla stock: no genera inventario
                                                        </p>
                                                        <p v-if="fila.descripcion" class="max-w-md text-xs text-emerald-700 dark:text-emerald-400" data-compra-fila-orden>De la orden: {{ fila.descripcion }}<template v-if="fila.codigo_proveedor"> · {{ fila.codigo_proveedor }}</template></p>
                                                    </div>
                                                </div>
                                            </td>
                                            <td class="px-2 py-3">
                                                <div :class="[claseGrupo, 'mx-auto h-10 w-32']">
                                                    <button type="button" :class="[claseBotonPaso, 'w-9']" aria-label="Restar" title="Restar" :disabled="Number(fila.cantidad) <= 1" @click="cambiarCantidad(fila, -1)">
                                                        <Minus class="size-3.5" />
                                                    </button>
                                                    <input
                                                        v-model="fila.cantidad"
                                                        type="number"
                                                        :step="fila.producto.permite_fraccion ? '0.001' : '1'"
                                                        min="0"
                                                        aria-label="Cantidad"
                                                        :class="claseNumeroGrupo"
                                                        @focus="$event.target.select()"
                                                    />
                                                    <button type="button" :class="[claseBotonPaso, 'w-9']" aria-label="Sumar" title="Sumar" @click="cambiarCantidad(fila, 1)">
                                                        <Plus class="size-3.5" />
                                                    </button>
                                                </div>
                                            </td>
                                            <td class="px-2 py-3">
                                                <div :class="[claseGrupo, 'ml-auto h-10 w-32 px-2.5', fila.costo_unitario === '' && claseFalta, esCostoAnterior(fila) && 'ring-1 ring-emerald-300 dark:ring-emerald-700']" :title="fila.costo_unitario === '' ? 'Falta el costo' : (esCostoAnterior(fila) ? 'Último costo pagado por esta presentación; puedes cambiarlo' : undefined)" :data-costo-anterior="esCostoAnterior(fila) || undefined">
                                                    <span class="text-xs text-[#94A3B8]">S/</span>
                                                    <input
                                                        v-model="fila.costo_unitario"
                                                        type="number"
                                                        step="0.000001"
                                                        min="0"
                                                        placeholder="0.00"
                                                        aria-label="Costo unitario"
                                                        :class="[claseNumeroGrupo, 'text-right']"
                                                    />
                                                </div>
                                            </td>
                                            <td class="px-2 py-3 text-right text-base font-bold whitespace-nowrap tabular-nums">{{ soles(subtotal(fila)) }}</td>
                                            <td class="py-3 pr-5 text-right sm:pr-6">
                                                <button
                                                    type="button"
                                                    class="inline-grid size-9 place-items-center rounded-lg text-neutral-400 transition-colors hover:bg-red-50 hover:text-red-600 dark:hover:bg-red-950/40 dark:hover:text-red-400"
                                                    title="Quitar"
                                                    :aria-label="`Quitar ${fila.producto.nombre}`"
                                                    @click="filas.splice(i, 1)"
                                                >
                                                    <Trash2 class="size-4" />
                                                </button>
                                            </td>
                                        </tr>

                                        <!-- Lote y vencimiento (productos que controlan lote) -->
                                        <tr v-if="fila.producto.controla_lote" class="!border-t-0">
                                            <td colspan="5" class="px-5 pt-0 pb-3 sm:px-6">
                                                <div class="ml-14 flex flex-wrap items-center gap-3 rounded-xl bg-amber-50 px-3 py-2 dark:bg-amber-950/30">
                                                    <span class="text-xs font-semibold text-amber-700 dark:text-amber-400">Lote *</span>
                                                    <input
                                                        v-model="fila.numero_lote"
                                                        type="text"
                                                        maxlength="50"
                                                        placeholder="N° de lote"
                                                        class="h-8 w-36 rounded-lg border bg-white px-2 text-sm focus:outline-none dark:bg-neutral-950"
                                                        :class="fila.numero_lote.trim() === ''
                                                            ? 'border-amber-400 focus:border-amber-500 dark:border-amber-700'
                                                            : 'border-stone-200 focus:border-emerald-500 dark:border-neutral-700'"
                                                    />
                                                    <span class="text-xs text-neutral-500 dark:text-neutral-400">Vence</span>
                                                    <input
                                                        v-model="fila.fecha_vencimiento"
                                                        type="date"
                                                        class="h-8 rounded-lg border border-stone-200 bg-white px-2 text-sm focus:border-emerald-500 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950"
                                                    />
                                                    <template v-if="lotesSugeridos(fila).length">
                                                        <span class="text-xs text-amber-700 dark:text-amber-400" data-lotes-sugeridos>Usar:</span>
                                                        <button v-for="l in lotesSugeridos(fila)" :key="l.numero + l.vence" type="button" class="h-8 rounded-lg border border-amber-200 bg-white px-2.5 text-xs hover:border-emerald-400 hover:bg-emerald-50 dark:border-amber-800 dark:bg-neutral-950 dark:hover:bg-emerald-950/40" :title="`Lote registrado en ${l.sucursal}`" @click="usarLote(fila, l)">
                                                            <span class="font-semibold">{{ l.numero }}</span> · vence {{ fechaCorta(l.vence) }} <span class="text-neutral-500">· {{ l.sucursal }}</span>
                                                        </button>
                                                    </template>
                                                </div>
                                            </td>
                                        </tr>

                                        <!-- Series / IMEI (productos que controlan serie): una por unidad -->
                                        <tr v-if="seriesEsperadas(fila) > 0 || fila.series.length" class="!border-t-0">
                                            <td colspan="5" class="px-5 pt-0 pb-3 sm:px-6">
                                                <CapturaSeries v-model="fila.series" :esperadas="seriesEsperadas(fila)" :producto="fila.producto.nombre" :error="errorSeries(i)" class="ml-14" />
                                            </td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>

                        <!-- Agregar producto: buscar, pistola lectora o cámara -->
                        <div class="relative" :class="filas.length ? 'mt-4' : ''">
                            <div
                                v-if="!filas.length"
                                class="mb-3 rounded-xl border border-dashed border-[#CBD5E1] px-4 py-8 text-center dark:border-neutral-700"
                            >
                                <Package class="mx-auto mb-2 size-8 text-[#CBD5E1] dark:text-neutral-600" />
                                <p class="text-sm font-medium">Aún no agregas productos</p>
                                <p class="text-xs text-[#64748B] dark:text-neutral-400">Búscalos por nombre o escanea su código de barras.</p>
                            </div>
                            <div class="relative">
                                <Plus class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-emerald-600" />
                                <input
                                    v-model="buscarProducto"
                                    type="text"
                                    placeholder="Agregar producto: busca o escanea (nombre, código o código de barras)..."
                                    :class="[claseInput, 'h-11 border-emerald-300 pl-10 dark:border-emerald-900', puedeEscanear ? 'pr-12' : '']"
                                    @keydown.enter.prevent="alPresionarEnter"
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
                            <div
                                v-if="resultadosProducto.length || resultadosModelo.length"
                                class="absolute top-full right-0 left-0 z-20 mt-1 overflow-hidden rounded-xl border border-stone-200 bg-white shadow-lg dark:border-neutral-700 dark:bg-neutral-800"
                            >
                                <!-- modelo con variantes: abre la matriz de cantidades (talla × color) -->
                                <button
                                    v-for="g in resultadosModelo"
                                    :key="g.id"
                                    type="button"
                                    class="flex w-full items-center gap-3 border-b border-stone-100 bg-emerald-50/60 px-3.5 py-2.5 text-left text-sm hover:bg-emerald-50 dark:border-neutral-700 dark:bg-emerald-950/20 dark:hover:bg-emerald-950/40"
                                    :data-opcion-modelo="g.nombre"
                                    @click="abrirMatriz(g)"
                                >
                                    <span class="grid size-9 shrink-0 place-items-center rounded-lg bg-white text-emerald-600 dark:bg-neutral-900 dark:text-emerald-400">
                                        <Layers class="size-4" />
                                    </span>
                                    <span class="min-w-0 truncate font-medium">{{ g.nombre }} <span class="font-normal text-neutral-500 dark:text-neutral-400">· {{ g.variantes.length }} variantes</span></span>
                                    <span class="ml-auto shrink-0 text-xs font-medium text-emerald-700 dark:text-emerald-400">Por tallas</span>
                                </button>
                                <button
                                    v-for="p in resultadosProducto"
                                    :key="p.id"
                                    type="button"
                                    class="flex w-full items-center gap-3 px-3.5 py-2.5 text-left text-sm hover:bg-stone-50 dark:hover:bg-neutral-700"
                                    @click="agregarProducto(p)"
                                >
                                    <span class="grid size-9 shrink-0 place-items-center overflow-hidden rounded-lg bg-[#F8FAFC] text-neutral-400 dark:bg-neutral-900">
                                        <img v-if="p.imagen_url" :src="p.imagen_url" :alt="p.nombre" loading="lazy" class="size-full bg-white object-contain" />
                                        <Package v-else class="size-4" />
                                    </span>
                                    <span class="font-medium">{{ p.nombre }}</span>
                                    <span class="ml-auto font-mono text-xs text-neutral-500 dark:text-neutral-400">{{ p.codigo_interno }}</span>
                                </button>
                            </div>
                        </div>

                        <EscanerCamara
                            v-if="puedeEscanear"
                            :abierto="escanerAbierto"
                            :al-leer="leerCodigoCamara"
                            @cerrar="escanerAbierto = false"
                        >
                            <!-- el detalle de la compra queda a la vista bajo la cámara mientras se escanea -->
                            <div class="mb-2 flex items-center gap-2 px-1">
                                <p class="text-base font-semibold">Detalle de la compra</p>
                                <span class="rounded-full bg-stone-200 px-2 py-0.5 text-xs font-medium text-neutral-600 dark:bg-neutral-800 dark:text-neutral-300">
                                    {{ filas.length }} {{ filas.length === 1 ? 'item' : 'items' }}
                                </span>
                            </div>
                            <p v-if="!filas.length" class="rounded-2xl border border-dashed border-stone-300 px-4 py-8 text-center text-sm text-neutral-500 dark:border-neutral-700 dark:text-neutral-400">
                                Aún no hay productos.<br />Apunta la cámara a un código de barras.
                            </p>
                            <div class="space-y-2">
                                <div
                                    v-for="(fila, i) in filas"
                                    :id="`escaner-fila-${fila.presentacion_id}`"
                                    :key="fila.clave ?? fila.presentacion_id"
                                    class="rounded-2xl border bg-white p-3 transition-colors dark:bg-neutral-900"
                                    :class="ultimoEscaneado === fila.presentacion_id
                                        ? 'border-emerald-400 ring-2 ring-emerald-400/25'
                                        : 'border-stone-200 dark:border-neutral-800'"
                                >
                                    <div class="flex items-start gap-2">
                                        <div class="min-w-0 flex-1">
                                            <p class="truncate text-sm font-semibold">{{ fila.producto.nombre }}</p>
                                            <p class="truncate text-xs text-neutral-500 dark:text-neutral-400">
                                                {{ presentacionDe(fila)?.nombre }}<template v-if="Number(presentacionDe(fila)?.factor_conversion) !== 1"> (x{{ presentacionDe(fila)?.factor_conversion }})</template>
                                            </p>
                                        </div>
                                        <button
                                            type="button"
                                            class="grid size-8 shrink-0 place-items-center rounded-lg text-red-500 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-950/40"
                                            :aria-label="`Quitar ${fila.producto.nombre} de la compra`"
                                            @click="filas.splice(i, 1)"
                                        >
                                            <Trash2 class="size-4" />
                                        </button>
                                    </div>
                                    <div class="mt-2 flex items-end gap-3">
                                        <div class="flex items-center gap-1">
                                            <button
                                                type="button"
                                                class="grid size-9 place-items-center rounded-lg border border-stone-200 disabled:opacity-40 dark:border-neutral-700"
                                                aria-label="Restar uno"
                                                :disabled="Number(fila.cantidad) <= 1"
                                                @click="fila.cantidad = Number(fila.cantidad) - 1"
                                            >
                                                <Minus class="size-3.5" />
                                            </button>
                                            <span class="min-w-8 text-center text-sm font-semibold">{{ fila.cantidad }}</span>
                                            <button
                                                type="button"
                                                class="grid size-9 place-items-center rounded-lg border border-stone-200 dark:border-neutral-700"
                                                aria-label="Sumar uno"
                                                @click="fila.cantidad = Number(fila.cantidad) + 1"
                                            >
                                                <Plus class="size-3.5" />
                                            </button>
                                        </div>
                                        <label class="block w-24">
                                            <span class="mb-0.5 block text-[11px] text-neutral-500 dark:text-neutral-400">Costo unit. S/</span>
                                            <input
                                                v-model="fila.costo_unitario"
                                                type="number"
                                                inputmode="decimal"
                                                step="0.000001"
                                                min="0"
                                                placeholder="0.00"
                                                :class="[claseCelda, 'h-9 w-full text-right text-base', fila.costo_unitario === '' ? '!border-amber-300 dark:!border-amber-700' : '']"
                                            />
                                        </label>
                                        <p class="ml-auto pb-1.5 text-base font-bold tabular-nums">{{ soles(subtotal(fila)) }}</p>
                                    </div>
                                    <p v-if="fila.producto.controla_lote && !fila.numero_lote" class="mt-1.5 text-xs font-medium text-amber-600 dark:text-amber-400">
                                        Lleva lote: complétalo al terminar de escanear.
                                    </p>
                                </div>
                            </div>

                            <template #pie="{ cerrar }">
                                <div class="flex items-center gap-2">
                                    <div class="min-w-0 flex-1 px-1">
                                        <p class="text-xs text-neutral-500 dark:text-neutral-400">Total · {{ unidades }} {{ unidades === 1 ? 'unidad' : 'unidades' }}</p>
                                        <p class="text-lg leading-tight font-bold tracking-tight">{{ soles(total) }}</p>
                                    </div>
                                    <button type="button" class="h-11 shrink-0 rounded-xl bg-emerald-600 px-8 text-sm font-semibold text-white" @click="cerrar">
                                        Listo
                                    </button>
                                </div>
                            </template>
                        </EscanerCamara>

                        <p v-if="form.errors.items" :class="claseError">{{ form.errors.items }}</p>

                        <p class="mt-4 flex items-start gap-2 rounded-xl bg-indigo-50 px-3 py-2.5 text-xs text-indigo-800 dark:bg-indigo-500/10 dark:text-indigo-300">
                            <Info class="mt-0.5 size-4 shrink-0" />
                            Escribe el costo tal como figura en el comprobante del proveedor: con él se calcula el costo FIFO y la ganancia de cada venta.
                        </p>
                    </section>

                    <!-- ============ 3. Datos para el contador (opción de la empresa) ============ -->
                    <section v-if="contable" :class="claseTarjeta" data-compra-contable>
                        <h2 :class="[claseTituloSeccion, '!mb-2']"><span :class="claseNumero">3</span> Datos para el contador</h2>
                        <p v-if="saleEnRegistro" class="mb-4 text-sm text-[#64748B] dark:text-neutral-400" data-compra-contable-entrada="registro">
                            Así saldrá esta compra en tu Registro de compras. El sistema ya los calculó con tus productos: si coinciden con la factura de tu proveedor, no toques nada.
                        </p>
                        <p v-else class="mb-4 text-sm text-[#64748B] dark:text-neutral-400" data-compra-contable-entrada="fuera">
                            Esta compra no es factura ni boleta, así que no saldrá en el Registro de compras. Puedes dejar estos datos como están.
                        </p>

                        <div class="grid gap-3 sm:grid-cols-3">
                            <div v-for="campo in CAMPOS_DESGLOSE" :key="campo.clave" class="min-w-0">
                                <label :class="claseLabel" :for="`compra_${campo.clave}`">{{ campo.etiqueta }}</label>
                                <div :class="[claseGrupo, 'h-11 px-3', desgloseBloquea && claseFalta]">
                                    <span class="text-sm text-[#94A3B8]">S/</span>
                                    <input
                                        :id="`compra_${campo.clave}`"
                                        v-model="desglose[campo.clave]"
                                        type="number"
                                        inputmode="decimal"
                                        step="0.01"
                                        min="0"
                                        placeholder="0.00"
                                        :class="[claseNumeroGrupo, 'text-right text-base']"
                                        :data-compra-contable-campo="campo.clave"
                                        @input="desgloseManual = true"
                                        @focus="$event.target.select()"
                                    />
                                </div>
                                <p class="mt-1 text-xs text-[#94A3B8] dark:text-neutral-500">{{ campo.ayuda }}</p>
                            </div>
                        </div>

                        <div class="mt-3 flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
                            <p v-if="desgloseCuadra" class="text-xs text-[#64748B] dark:text-neutral-400" data-compra-contable-cuadra>
                                <template v-if="Math.abs(desgloseSuma - totalLineas) < 0.005">Suman {{ soles(desgloseSuma) }}, igual al total de la compra.</template>
                                <template v-else>Suman {{ soles(desgloseSuma) }}; la compra es de {{ soles(totalLineas) }} (un céntimo de redondeo se acepta).</template>
                            </p>
                            <p v-else-if="desgloseBloquea" class="min-w-0 text-xs font-medium text-amber-700 dark:text-amber-400" data-compra-contable-aviso>
                                Suman {{ soles(desgloseSuma) }} y la compra es de {{ soles(totalLineas) }}:
                                {{ desgloseDiferencia > 0 ? `faltan ${soles(desgloseDiferencia)}` : `sobran ${soles(-desgloseDiferencia)}` }}.
                                Corrige una casilla o toca «Usar lo calculado».
                            </p>
                            <!-- diferencia de céntimos por líneas en medio céntimo: se comprueba al registrar, con el total del servidor -->
                            <p v-else class="text-xs text-[#64748B] dark:text-neutral-400" data-compra-contable-por-comprobar>
                                Suman {{ soles(desgloseSuma) }}. Se comprobará con el total al registrar la compra.
                            </p>
                            <button
                                v-if="desgloseManual"
                                type="button"
                                class="inline-flex h-10 shrink-0 items-center gap-1.5 rounded-xl border border-stone-300 px-3 text-sm font-medium hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800"
                                data-compra-contable-recalcular
                                @click="recalcularDesglose"
                            >
                                <RotateCcw class="size-4" />
                                Usar lo calculado
                            </button>
                        </div>
                        <p v-if="errorDesglose" :class="claseError" data-compra-contable-error>{{ errorDesglose }}</p>

                        <!-- Percepción: opcional, solo si el proveedor la cobró aparte en su factura -->
                        <div class="mt-5 border-t border-[#E2E8F0] pt-5 dark:border-neutral-800" data-compra-percepcion>
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <h3 class="text-sm font-semibold">Percepción <span class="font-normal text-[#94A3B8]">(opcional)</span></h3>
                                    <p class="mt-0.5 text-xs text-[#64748B] dark:text-neutral-400" data-compra-percepcion-ayuda>
                                        Solo si tu proveedor te cobró percepción (aparece aparte en su factura). Se suma a lo que le pagas, no al costo de tus productos.
                                    </p>
                                </div>
                                <button
                                    v-if="montoEscrito || porcentajePercepcion !== null"
                                    type="button"
                                    class="inline-flex h-9 shrink-0 items-center gap-1.5 rounded-xl border border-stone-300 px-3 text-sm font-medium hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800"
                                    data-compra-percepcion-quitar
                                    @click="quitarPercepcion"
                                >
                                    <X class="size-4" />
                                    Quitar
                                </button>
                            </div>

                            <div class="mt-3 grid gap-3 sm:grid-cols-3">
                                <div class="min-w-0">
                                    <label :class="claseLabel" for="compra_percepcion_porcentaje">Porcentaje</label>
                                    <div :class="[claseGrupo, 'h-11 px-3', porcentajeInvalido && claseFalta]">
                                        <input
                                            id="compra_percepcion_porcentaje"
                                            v-model="percepcion.porcentaje"
                                            type="number"
                                            inputmode="decimal"
                                            step="0.01"
                                            min="0.01"
                                            max="100"
                                            placeholder="—"
                                            :class="[claseNumeroGrupo, 'text-right text-base']"
                                            data-compra-percepcion-porcentaje
                                            @input="percepcionManual = false"
                                            @focus="$event.target.select()"
                                        />
                                        <span class="pl-1.5 text-sm text-[#94A3B8]">%</span>
                                    </div>
                                    <div class="mt-1.5 flex gap-1.5">
                                        <button
                                            v-for="atajo in ATAJOS_PERCEPCION"
                                            :key="atajo"
                                            type="button"
                                            class="h-10 min-w-0 flex-1 rounded-lg border text-sm font-medium tabular-nums transition-colors sm:h-8 sm:text-xs"
                                            :class="porcentajePercepcion === atajo
                                                ? 'border-emerald-600 bg-emerald-600 text-white'
                                                : 'border-stone-300 hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800'"
                                            :aria-pressed="porcentajePercepcion === atajo"
                                            :data-compra-percepcion-atajo="atajo"
                                            @click="elegirPorcentaje(atajo)"
                                        >
                                            {{ atajo }} %
                                        </button>
                                    </div>
                                </div>
                                <div class="min-w-0">
                                    <label :class="claseLabel" for="compra_percepcion_monto">Monto de la percepción</label>
                                    <div :class="[claseGrupo, 'h-11 px-3', avisoPercepcion && !porcentajeInvalido && claseFalta]">
                                        <span class="text-sm text-[#94A3B8]">S/</span>
                                        <input
                                            id="compra_percepcion_monto"
                                            v-model="percepcion.monto"
                                            type="number"
                                            inputmode="decimal"
                                            step="0.01"
                                            min="0.01"
                                            placeholder="0.00"
                                            :class="[claseNumeroGrupo, 'text-right text-base']"
                                            data-compra-percepcion-monto
                                            @input="percepcionManual = true"
                                            @blur="formatearPercepcion"
                                            @focus="$event.target.select()"
                                        />
                                    </div>
                                    <p class="mt-1 text-xs text-[#94A3B8] dark:text-neutral-500">Como figura en la factura. Puedes corregirlo.</p>
                                </div>
                                <div class="min-w-0">
                                    <p :class="claseLabel">Total a pagar al proveedor</p>
                                    <div class="flex h-11 items-center justify-between gap-2 rounded-xl bg-slate-50 px-3 dark:bg-neutral-950/60">
                                        <span class="text-sm text-[#94A3B8]">S/</span>
                                        <span class="text-base font-bold tabular-nums" data-compra-total-a-pagar>{{ totalAPagar.toFixed(2) }}</span>
                                    </div>
                                    <p class="mt-1 text-xs text-[#94A3B8] dark:text-neutral-500" data-compra-total-a-pagar-detalle>
                                        <template v-if="hayPercepcion">{{ soles(total) }} del comprobante + {{ soles(montoPercepcion) }} de percepción</template>
                                        <template v-else>Sin percepción: el total del comprobante</template>
                                    </p>
                                </div>
                            </div>
                            <p v-if="avisoPercepcion" class="mt-2 text-xs font-medium text-amber-700 dark:text-amber-400" data-compra-percepcion-aviso>{{ avisoPercepcion }}</p>
                            <p v-if="errorPercepcion" :class="claseError" data-compra-percepcion-error>{{ errorPercepcion }}</p>
                        </div>
                    </section>
                </div>

                <!-- ============ Resumen ============ -->
                <aside class="space-y-4 lg:sticky lg:top-20">
                    <section :class="claseTarjeta">
                        <h2 class="mb-4 font-semibold tracking-tight">Resumen de la compra</h2>
                        <dl class="space-y-2.5 text-sm">
                            <div class="flex justify-between">
                                <dt class="text-[#64748B] dark:text-neutral-400">Productos</dt>
                                <dd class="font-medium tabular-nums">{{ filas.length }}</dd>
                            </div>
                            <div class="flex justify-between">
                                <dt class="text-[#64748B] dark:text-neutral-400">Unidades</dt>
                                <dd class="font-medium tabular-nums">{{ unidades }}</dd>
                            </div>
                            <div class="flex justify-between">
                                <dt class="text-[#64748B] dark:text-neutral-400">Condición</dt>
                                <dd class="font-medium">{{ form.es_credito ? 'Crédito' : 'Contado' }}</dd>
                            </div>
                            <div v-if="!form.es_credito" class="flex justify-between">
                                <dt class="text-[#64748B] dark:text-neutral-400">Caja</dt>
                                <dd class="font-medium">{{ descuentaDeCaja ? `Se paga con caja (${medioElegido?.nombre ?? form.medio_pago_codigo})` : 'No se resta dinero' }}</dd>
                            </div>
                        </dl>
                        <div class="mt-4 flex items-baseline justify-between border-t border-[#E2E8F0] pt-4 dark:border-neutral-800">
                            <span class="text-base font-semibold">Total</span>
                            <span class="text-2xl font-bold tracking-tight tabular-nums">{{ soles(total) }}</span>
                        </div>
                        <!-- solo con percepción: lo que realmente se le paga al proveedor -->
                        <dl v-if="hayPercepcion" class="mt-3 space-y-1.5 text-sm" data-resumen-percepcion>
                            <div class="flex justify-between">
                                <dt class="text-[#64748B] dark:text-neutral-400">Percepción<template v-if="porcentajePercepcion !== null"> ({{ porcentajePercepcion }} %)</template></dt>
                                <dd class="font-medium tabular-nums">{{ soles(montoPercepcion) }}</dd>
                            </div>
                            <div class="flex items-baseline justify-between">
                                <dt class="font-semibold">Total a pagar</dt>
                                <dd class="text-lg font-bold tracking-tight tabular-nums" data-resumen-total-a-pagar>{{ soles(totalAPagar) }}</dd>
                            </div>
                        </dl>

                        <div class="mt-4 space-y-2 rounded-xl bg-slate-50 p-3 text-xs text-[#475569] dark:bg-neutral-950/60 dark:text-neutral-300">
                            <label v-if="sucursales.length" class="flex items-center gap-2">
                                <MapPin class="size-4 shrink-0 text-emerald-600 dark:text-emerald-400" />
                                <span class="shrink-0">Ingresa a:</span>
                                <select v-model="form.sucursal_id" class="h-8 min-w-0 flex-1 rounded-lg border border-[#E2E8F0] bg-white px-2 text-xs font-semibold focus:border-emerald-500 focus:outline-none dark:border-neutral-700 dark:bg-neutral-900" data-compra-sucursal>
                                    <option v-for="s in sucursales" :key="s.id" :value="s.id">{{ s.nombre }}</option>
                                </select>
                            </label>
                            <p v-else-if="sucursalDestino" class="flex items-center gap-2" title="La sucursal se cambia con el selector de la barra superior">
                                <MapPin class="size-4 shrink-0 text-emerald-600 dark:text-emerald-400" />
                                <span>Ingresa a: <strong>{{ sucursalDestino }}</strong></span>
                            </p>
                            <p class="flex items-center gap-2">
                                <Boxes class="size-4 shrink-0 text-emerald-600 dark:text-emerald-400" />
                                El stock y el costo se actualizan al guardar.
                            </p>
                            <p v-if="form.es_credito" class="flex items-center gap-2">
                                <HandCoins class="size-4 shrink-0 text-amber-600 dark:text-amber-400" />
                                Quedará como deuda en Cuentas por pagar.
                            </p>
                        </div>

                        <p v-if="motivoNoGuardar" class="mt-3 text-xs font-medium text-amber-700 dark:text-amber-400">{{ motivoNoGuardar }}</p>

                        <button
                            type="button"
                            :disabled="!puedeGuardar || form.processing"
                            class="mt-4 inline-flex h-12 w-full items-center justify-center gap-2 rounded-xl bg-emerald-600 px-6 text-base font-semibold text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-50"
                            @click="guardar"
                        >
                            {{ form.processing ? 'Registrando...' : 'Registrar compra' }}
                        </button>
                        <Link
                            href="/compras"
                            class="mt-2 flex h-10 items-center justify-center rounded-xl text-sm font-medium text-[#64748B] hover:bg-slate-50 lg:hidden dark:text-neutral-400 dark:hover:bg-neutral-800"
                        >
                            Cancelar
                        </Link>
                    </section>
                </aside>
            </div>
        </div>

        <!-- Matriz de cantidades de un modelo con variantes: agrega una fila por cada variante con cantidad -->
        <MatrizCantidades
            v-if="matrizDe"
            :key="matrizDe.id"
            :grupo="matrizDe"
            titulo="Comprar por variantes"
            texto-confirmar="Agregar a la compra"
            con-costo
            :costo-inicial="costoComun(matrizDe)"
            ayuda="Se agrega una fila por cada variante con cantidad; el lote, las series y el costo se ajustan después en su fila."
            data-matriz-compra
            @confirmar="confirmarMatriz"
            @cerrar="matrizDe = null"
        />

        <!-- Modal nuevo proveedor -->
        <Teleport to="body">
            <div v-if="modalProveedor" class="fixed inset-0 z-50 grid place-items-center p-4">
                <div class="fixed inset-0 bg-neutral-950/60" @click="modalProveedor = false" />
                <form
                    class="relative w-full max-w-sm rounded-2xl border border-stone-200 bg-white p-6 text-neutral-900 shadow-xl dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-100"
                    @submit.prevent="guardarProveedor"
                >
                    <div class="mb-4 flex items-center justify-between">
                        <h3 class="font-semibold tracking-tight">Nuevo proveedor</h3>
                        <button
                            type="button"
                            class="rounded-lg p-1.5 text-neutral-400 hover:bg-stone-100 hover:text-neutral-700 dark:hover:bg-neutral-800 dark:hover:text-neutral-200"
                            @click="modalProveedor = false"
                        >
                            <X class="size-5" />
                        </button>
                    </div>

                    <div class="space-y-4">
                        <div>
                            <label :class="claseLabel" for="prov_ruc">RUC</label>
                            <div class="relative">
                                <input
                                    id="prov_ruc"
                                    v-model="nuevoProveedor.ruc"
                                    type="text"
                                    maxlength="11"
                                    inputmode="numeric"
                                    :class="[claseInput, 'pr-11']"
                                    placeholder="20123456789"
                                    @blur="consultarRucProveedor"
                                />
                                <button
                                    type="button"
                                    class="absolute top-1/2 right-2 grid size-8 -translate-y-1/2 place-items-center rounded-lg text-neutral-400 hover:bg-stone-100 hover:text-emerald-600 dark:hover:bg-neutral-800 dark:hover:text-emerald-400"
                                    title="Buscar en SUNAT"
                                    :disabled="consultandoRucProv"
                                    @click="consultarRucProveedor"
                                >
                                    <LoaderCircle v-if="consultandoRucProv" class="size-4 animate-spin" />
                                    <Search v-else class="size-4" />
                                </button>
                            </div>
                            <p v-if="erroresProveedor.ruc" :class="claseError">{{ erroresProveedor.ruc[0] }}</p>
                        </div>
                        <div>
                            <label :class="claseLabel" for="prov_razon">Razón social *</label>
                            <input id="prov_razon" v-model="nuevoProveedor.razon_social" type="text" :class="claseInput" />
                            <p v-if="erroresProveedor.razon_social" :class="claseError">{{ erroresProveedor.razon_social[0] }}</p>
                        </div>
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label :class="claseLabel" for="prov_contacto">Contacto</label>
                                <input id="prov_contacto" v-model="nuevoProveedor.contacto" type="text" :class="claseInput" />
                            </div>
                            <div>
                                <label :class="claseLabel" for="prov_telefono">Teléfono</label>
                                <input id="prov_telefono" v-model="nuevoProveedor.telefono" type="text" :class="claseInput" />
                            </div>
                        </div>
                    </div>

                    <div class="mt-5 flex justify-end gap-2">
                        <button
                            type="button"
                            class="rounded-xl border border-stone-300 px-4 py-2 text-sm font-medium hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800"
                            @click="modalProveedor = false"
                        >
                            Cancelar
                        </button>
                        <button
                            type="submit"
                            :disabled="guardandoProveedor"
                            class="rounded-xl bg-emerald-600 px-5 py-2 text-sm font-semibold text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60"
                        >
                            {{ guardandoProveedor ? 'Guardando...' : 'Guardar' }}
                        </button>
                    </div>
                </form>
            </div>
        </Teleport>
    </AppLayout>
</template>
