<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import { watchDebounced } from '@vueuse/core'
import {
    ArrowDown,
    ArrowUp,
    Check,
    Copy,
    ExternalLink,
    Eye,
    EyeOff,
    FileText,
    FileUp,
    Globe,
    ImageOff,
    ImagePlus,
    LoaderCircle,
    MapPin,
    Package,
    Pencil,
    Search,
    Sparkles,
    Star,
    Trash2,
    X,
} from '@lucide/vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import BannersTienda from '@/Components/Tienda/BannersTienda.vue'
import CategoriasTienda from '@/Components/Tienda/CategoriasTienda.vue'
import ContenidoTienda from '@/Components/Tienda/ContenidoTienda.vue'
import MedicionTienda from '@/Components/Tienda/MedicionTienda.vue'
import DominioTienda from '@/Components/Tienda/DominioTienda.vue'
import { claseArea, claseAyuda, claseError, claseInput, claseInterruptor, claseLabel, claseTarjeta } from '@/Components/Tienda/clases'

const props = defineProps({
    // { slug, sugerencia, publicada, config, dominio, url, colores: { nombre: '#hex' }, categorias: [{ id, nombre }], limites: { banners, preguntas } }
    tienda: { type: Object, required: true },
    resumen: { type: Object, required: true },
    maxDestacados: { type: Number, default: 8 },
    productos: { type: Object, required: true },
    filtros: { type: Object, default: () => ({ buscar: '', ver: 'todos' }) },
    // redacción de descripciones con IA: { modelos: [{ clave, nombre, modelo, lee_pdf }] } o null si no está activada
    iaDescripcion: { type: Object, default: null },
})

const soles = (n) => `S/ ${Number(n ?? 0).toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`

// ---- secciones de la pantalla ----
const SECCIONES = [
    { valor: 'general', nombre: 'General', campos: ['slug', 'descripcion', 'whatsapp', 'telefono', 'email', 'direccion', 'mapa_url', 'horario', 'facebook', 'instagram', 'tiktok'] },
    { valor: 'apariencia', nombre: 'Apariencia', campos: ['color', 'color_propio', 'color_texto', 'color_secundario', 'mostrar_precios', 'mostrar_stock', 'nombres_bonitos', 'favicon'] },
    { valor: 'portada', nombre: 'Portada', campos: ['plantilla', 'portada_estilo', 'portada_imagen', 'portada_solo_foto', 'portada_fotos', 'portada_titulo', 'portada_boton', 'anuncio'] },
    { valor: 'promociones', nombre: 'Promociones', campos: ['banners'] },
    { valor: 'contenido', nombre: 'Contenido', campos: ['nosotros', 'envios', 'devoluciones', 'pagos', 'preguntas', 'seo_titulo', 'seo_descripcion', 'categorias_texto'] },
    { valor: 'medicion', nombre: 'Medición', campos: ['medicion_ga4', 'medicion_meta', 'medicion_tiktok', 'medicion_clarity', 'medicion_google_verificacion'] },
    { valor: 'productos', nombre: 'Productos', campos: [] },
    { valor: 'categorias', nombre: 'Categorías', campos: [] },
    { valor: 'dominio', nombre: 'Dominio', campos: [] },
]
const seccion = ref('general')

function irA(valor) {
    seccion.value = valor
    // la sección queda en la dirección: al recargar o compartir el enlace se vuelve a la misma
    history.replaceState(history.state, '', `${location.pathname}${location.search}#${valor}`)
}

function leerSeccion() {
    // la pestaña se llamaba "banners": los enlaces guardados con ese nombre siguen funcionando
    const pedida = location.hash.slice(1) === 'banners' ? 'promociones' : location.hash.slice(1)
    if (SECCIONES.some((s) => s.valor === pedida)) seccion.value = pedida
}

onMounted(() => {
    leerSeccion()
    window.addEventListener('hashchange', leerSeccion)
})
onBeforeUnmount(() => window.removeEventListener('hashchange', leerSeccion))

// ---- configuración ----
const nuevaClave = () => Math.random().toString(36).slice(2)
// las fotos de portada de más (sin la principal), como filas del formulario
const fotosExtraGuardadas = () =>
    (props.tienda.config.portada_fotos ?? []).map((f) => ({ clave: Math.random().toString(36).slice(2), imagen: f.imagen, archivo: null, vista: null }))

// los banners y las preguntas guardados, como filas del formulario
const bannersGuardados = () =>
    (props.tienda.config.banners ?? []).map((b) => ({
        clave: nuevaClave(),
        imagen: b.imagen,
        archivo: null, // imagen nueva, si se cambia
        vista: null, // vista previa local de la imagen nueva
        titulo: b.titulo ?? '',
        destino: b.destino ?? 'ninguno',
        categoria: b.destino === 'categoria' ? (b.valor ?? '') : '',
        url: b.destino === 'url' ? (b.valor ?? '') : '',
    }))
const preguntasGuardadas = () => (props.tienda.config.preguntas ?? []).map((p) => ({ clave: nuevaClave(), pregunta: p.pregunta, respuesta: p.respuesta }))

const form = useForm({
    slug: props.tienda.sugerencia ?? '',
    publicada: props.tienda.publicada,
    descripcion: props.tienda.config.descripcion ?? '',
    color: props.tienda.config.color,
    color_propio: props.tienda.config.color_propio ?? '#0F766E',
    color_secundario: props.tienda.config.color_secundario ?? '',
    color_texto: props.tienda.config.color_texto ?? null, // "claro" u "oscuro"; null = el que mejor se lea
    mostrar_precios: props.tienda.config.mostrar_precios,
    mostrar_stock: props.tienda.config.mostrar_stock,
    nombres_bonitos: props.tienda.config.nombres_bonitos ?? true,
    whatsapp: props.tienda.config.whatsapp ?? '',
    telefono: props.tienda.config.telefono ?? '',
    email: props.tienda.config.email ?? '',
    direccion: props.tienda.config.direccion ?? '',
    mapa_url: props.tienda.config.mapa_url ?? '',
    horario: props.tienda.config.horario ?? '',
    facebook: props.tienda.config.facebook ?? '',
    instagram: props.tienda.config.instagram ?? '',
    tiktok: props.tienda.config.tiktok ?? '',
    // diseño de la tienda y apariencia de la portada
    plantilla: props.tienda.config.plantilla ?? 'clasica',
    portada_estilo: props.tienda.config.portada_estilo ?? 'vitrina',
    portada_titulo: props.tienda.config.portada_titulo ?? '',
    portada_boton: props.tienda.config.portada_boton ?? '',
    anuncio: props.tienda.config.anuncio ?? '',
    portada_imagen: null, // archivo nuevo, si se elige uno
    portada_imagen_quitar: false,
    portada_solo_foto: props.tienda.config.portada_solo_foto ?? false,
    portada_fotos: fotosExtraGuardadas(),
    favicon: null, // ícono de la pestaña nuevo, si se elige uno
    favicon_quitar: false,
    banners: bannersGuardados(),
    // contenido: páginas de texto
    nosotros: props.tienda.config.nosotros ?? '',
    envios: props.tienda.config.envios ?? '',
    devoluciones: props.tienda.config.devoluciones ?? '',
    pagos: props.tienda.config.pagos ?? '',
    preguntas: preguntasGuardadas(),
    // medición: identificadores guardados (el dueño puede pegar el código completo; se guarda el ID)
    medicion_ga4: props.tienda.config.medicion_ga4 ?? '',
    medicion_meta: props.tienda.config.medicion_meta ?? '',
    medicion_tiktok: props.tienda.config.medicion_tiktok ?? '',
    medicion_clarity: props.tienda.config.medicion_clarity ?? '',
    medicion_google_verificacion: props.tienda.config.medicion_google_verificacion ?? '',
    // para los buscadores
    seo_titulo: props.tienda.config.seo_titulo ?? '',
    seo_descripcion: props.tienda.config.seo_descripcion ?? '',
    categorias_texto: props.tienda.categorias.map((c) => ({ id: c.id, nombre: c.nombre, texto: props.tienda.config.categorias_texto?.[c.id] ?? '' })),
})

/** Lo que viaja al servidor: sin los datos que solo usa la pantalla (claves, vistas locales). */
function carga(datos) {
    return {
        ...datos,
        con_portada_fotos: true,
        portada_fotos: datos.portada_fotos.map((f) => ({ imagen: f.imagen ?? '', archivo: f.archivo })),
        con_banners: true,
        banners: datos.banners.map((b) => ({ imagen: b.imagen ?? '', archivo: b.archivo, titulo: b.titulo, destino: b.destino, categoria: b.categoria, url: b.url })),
        con_preguntas: true,
        preguntas: datos.preguntas.map((p) => ({ pregunta: p.pregunta, respuesta: p.respuesta })),
        categorias_texto: Object.fromEntries(datos.categorias_texto.map((c) => [c.id, c.texto])),
    }
}

/** Pasa un objeto con listas y archivos a FormData: banners[0][titulo], banners[0][archivo]... */
function aFormulario(cuerpo, clave, valor) {
    if (valor === null || valor === undefined) return
    if (valor instanceof File) cuerpo.append(clave, valor)
    else if (Array.isArray(valor)) valor.forEach((v, i) => aFormulario(cuerpo, `${clave}[${i}]`, v))
    else if (typeof valor === 'object') Object.entries(valor).forEach(([k, v]) => aFormulario(cuerpo, `${clave}[${k}]`, v))
    else cuerpo.append(clave, typeof valor === 'boolean' ? (valor ? '1' : '0') : valor)
}

// ---- color propio: qué texto se lee encima ----
const TEXTOS = { claro: '#FFFFFF', oscuro: '#0F172A' }
const colorValido = computed(() => /^#[0-9a-f]{6}$/i.test(form.color_propio ?? ''))
// color secundario (pie, franjas y botones oscuros): opcional; vacío = el gris azulado oscuro de siempre
const secundarioValido = computed(() => /^#[0-9a-f]{6}$/i.test(form.color_secundario ?? ''))
const colorPrincipal = computed(() => (form.color === 'propio' ? (colorValido.value ? form.color_propio : '#e7e5e4') : props.tienda.colores[form.color]))

function contraste(a, b) {
    const luminancia = (hex) => {
        const [r, g, v] = [1, 3, 5].map((i) => {
            const c = parseInt(hex.slice(i, i + 2), 16) / 255
            return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4
        })
        return 0.2126 * r + 0.7152 * g + 0.0722 * v
    }
    const [clara, oscura] = [luminancia(a), luminancia(b)].sort((x, y) => y - x)
    return (clara + 0.05) / (oscura + 0.05)
}

// el que mejor se lee sobre el color elegido
const textoSugerido = computed(() => (!colorValido.value || contraste(form.color_propio, TEXTOS.claro) >= contraste(form.color_propio, TEXTOS.oscuro) ? 'claro' : 'oscuro'))
const textoElegido = computed(() => form.color_texto ?? textoSugerido.value)

function cambioElColor() {
    form.clearErrors('color_propio')
    // con otro color, vuelve a decidirse solo qué texto va encima
    form.color_texto = null
}

// secciones que tienen algún aviso de error (para marcarlas y saltar a la primera)
const conError = computed(() => {
    const campos = Object.keys(form.errors).map((c) => c.split('.')[0])
    return SECCIONES.filter((s) => s.campos.some((c) => campos.includes(c))).map((s) => s.valor)
})

function mostrarErrores() {
    if (conError.value.length && !conError.value.includes(seccion.value)) irA(conError.value[0])
}

// ---- diseño de la tienda ----
const PLANTILLAS = [
    { valor: 'clasica', nombre: 'Clásica', detalle: 'Portada con tu estilo elegido, destacados y categorías con foto.' },
    { valor: 'mercado', nombre: 'Mercado', detalle: 'Estilo marketplace: campaña arriba y filtros por categoría, marca y precio al costado.' },
    { valor: 'plaza', nombre: 'Plaza', detalle: 'Estilo gran almacén: buscador grande sobre tu color, menú blanco y secciones en paneles.' },
]

// ---- apariencia de la portada ----
const ESTILOS = [
    { valor: 'vitrina', nombre: 'Vitrina', detalle: 'Tus productos destacados al lado del título.' },
    { valor: 'foto', nombre: 'Foto grande', detalle: 'Una foto tuya de fondo, a todo el ancho.' },
    { valor: 'texto', nombre: 'Sencilla', detalle: 'Solo el título y los botones, al centro.' },
]

const inputPortada = ref(null)
const fotoNueva = ref(null) // vista previa local del archivo elegido
// la foto que se vería: la recién elegida, o la guardada si no se pidió quitarla
const fotoPortada = computed(() => fotoNueva.value ?? (form.portada_imagen_quitar ? null : props.tienda.config.portada_imagen))

function elegirFoto(evento) {
    const archivo = evento.target.files?.[0]
    if (!archivo) return
    form.clearErrors('portada_imagen')
    if (archivo.size > 6 * 1024 * 1024) {
        form.setError('portada_imagen', 'La foto de portada no debe pesar más de 6 MB.')
        evento.target.value = ''
        return
    }
    if (fotoNueva.value) URL.revokeObjectURL(fotoNueva.value)
    fotoNueva.value = URL.createObjectURL(archivo)
    form.portada_imagen = archivo
    form.portada_imagen_quitar = false
    // subir una foto es querer usarla
    form.portada_estilo = 'foto'
}

function quitarFoto() {
    if (fotoNueva.value) URL.revokeObjectURL(fotoNueva.value)
    fotoNueva.value = null
    form.portada_imagen = null
    form.portada_imagen_quitar = true
    if (inputPortada.value) inputPortada.value.value = ''
    if (form.portada_estilo === 'foto') form.portada_estilo = 'vitrina'
    // sin principal no hay pase de fotos: se van también las de más (si no, la primera pasaría a ser la principal)
    form.portada_fotos.forEach((f) => f.vista && URL.revokeObjectURL(f.vista))
    form.portada_fotos = []
}

// ---- fotos de portada de más (se deslizan con la principal) ----
const inputFotoExtra = ref(null)
const maxFotosExtra = computed(() => props.tienda.limites.fotos_portada ?? 3)

function elegirFotoExtra(evento) {
    const archivo = evento.target.files?.[0]
    evento.target.value = ''
    if (!archivo) return
    form.clearErrors('portada_fotos')
    if (archivo.size > 6 * 1024 * 1024) {
        form.setError('portada_fotos', 'Cada foto de portada debe pesar como máximo 6 MB.')
        return
    }
    if (form.portada_fotos.length >= maxFotosExtra.value) return
    form.portada_fotos.push({ clave: Math.random().toString(36).slice(2), imagen: null, archivo, vista: URL.createObjectURL(archivo) })
}

function quitarFotoExtra(indice) {
    const [foto] = form.portada_fotos.splice(indice, 1)
    if (foto?.vista) URL.revokeObjectURL(foto.vista)
    form.clearErrors('portada_fotos')
}

// ---- ícono de la pestaña (favicon) ----
const inputIcono = ref(null)
const iconoNuevo = ref(null) // vista previa local del archivo elegido
const icono = computed(() => iconoNuevo.value ?? (form.favicon_quitar ? null : props.tienda.config.favicon))

function elegirIcono(evento) {
    const archivo = evento.target.files?.[0]
    if (!archivo) return
    form.clearErrors('favicon')
    if (archivo.size > 2 * 1024 * 1024) {
        form.setError('favicon', 'El ícono no debe pesar más de 2 MB.')
        evento.target.value = ''
        return
    }
    if (iconoNuevo.value) URL.revokeObjectURL(iconoNuevo.value)
    iconoNuevo.value = URL.createObjectURL(archivo)
    form.favicon = archivo
    form.favicon_quitar = false
}

function quitarIcono() {
    if (iconoNuevo.value) URL.revokeObjectURL(iconoNuevo.value)
    iconoNuevo.value = null
    form.favicon = null
    form.favicon_quitar = true
    if (inputIcono.value) inputIcono.value.value = ''
}

function limpiarIconoElegido() {
    if (iconoNuevo.value) URL.revokeObjectURL(iconoNuevo.value)
    iconoNuevo.value = null
    form.favicon = null
    form.favicon_quitar = false
    if (inputIcono.value) inputIcono.value.value = ''
}

function limpiarFotoElegida() {
    if (fotoNueva.value) URL.revokeObjectURL(fotoNueva.value)
    fotoNueva.value = null
    form.portada_imagen = null
    form.portada_imagen_quitar = false
    if (inputPortada.value) inputPortada.value.value = ''
}

// ---- vista previa: la tienda con lo que hay en el formulario, sin guardarlo ----
const previsualizando = ref(false)

async function vistaPrevia() {
    if (previsualizando.value) return
    // la pestaña se abre ya, dentro del clic: si se abriera al llegar la respuesta, el navegador la bloquearía
    const pestana = window.open('', '_blank')
    if (pestana) pestana.document.write('<p style="font:16px system-ui;padding:32px;color:#475569">Preparando la vista previa...</p>')

    previsualizando.value = true
    form.clearErrors()
    try {
        const cuerpo = new FormData()
        Object.entries(carga(form.data())).forEach(([clave, valor]) => aFormulario(cuerpo, clave, valor))
        const r = await fetch('/tienda-en-linea/vista-previa', {
            method: 'POST',
            headers: { Accept: 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '') },
            body: cuerpo,
        })
        const datos = await r.json().catch(() => ({}))
        if (r.ok && datos.url) {
            if (pestana) pestana.location = datos.url
            else window.location.assign(datos.url)
            return
        }
        pestana?.close()
        // los mismos avisos que al guardar, cada uno en su campo
        for (const [campo, mensajes] of Object.entries(datos.errors ?? {})) form.setError(campo, mensajes[0])
        if (!datos.errors) form.setError('vista_previa', r.status === 413 ? 'Las imágenes pesan demasiado para la vista previa. Prueba con menos o más livianas.' : (datos.message ?? 'No se pudo preparar la vista previa. Inténtalo de nuevo.'))
        mostrarErrores()
    } catch {
        pestana?.close()
        form.setError('vista_previa', 'No se pudo preparar la vista previa. Revisa tu conexión.')
    } finally {
        previsualizando.value = false
    }
}

// la dirección solo admite minúsculas, números y guiones: se corrige mientras se escribe
function limpiarSlug() {
    form.slug = form.slug
        .toLowerCase()
        .normalize('NFD').replace(/[̀-ͯ]/g, '')
        .replace(/[^a-z0-9-]+/g, '-')
        .replace(/-{2,}/g, '-')
        .replace(/^-/, '')
        .slice(0, 40)
}

const direccionCompleta = computed(() => `${form.slug || 'tu-negocio'}.${props.tienda.dominio}`)
// cambiar la dirección de una tienda ya publicada rompe los enlaces que el dueño ya compartió
const cambiaDireccion = computed(() => props.tienda.publicada && props.tienda.slug && form.slug !== props.tienda.slug)

function guardar() {
    // lleva un archivo (la foto de portada): viaja como formulario con el método PUT indicado dentro
    form.transform((datos) => ({ ...carga(datos), _method: 'put' })).post('/tienda-en-linea', {
        preserveScroll: true,
        forceFormData: true,
        // lo guardado pasa a ser el punto de partida ("cambios sin guardar" se apaga)
        onSuccess: () => {
            limpiarFotoElegida()
            limpiarIconoElegido()
            // los banners y las fotos recién subidos ya tienen su dirección guardada
            form.banners.forEach((b) => b.vista && URL.revokeObjectURL(b.vista))
            form.banners = bannersGuardados()
            form.portada_fotos.forEach((f) => f.vista && URL.revokeObjectURL(f.vista))
            form.portada_fotos = fotosExtraGuardadas()
            form.preguntas = preguntasGuardadas()
            form.defaults()
            // al guardar la dirección pierde la sección: se vuelve a poner
            irA(seccion.value)
        },
        // si no se pudo publicar (falta un contacto, dirección ocupada...), el estado vuelve al real
        onError: () => {
            form.publicada = props.tienda.publicada
            mostrarErrores()
        },
    })
}

function publicar(valor) {
    form.publicada = valor
    guardar()
}

const copiado = ref(false)
async function copiar() {
    try {
        await navigator.clipboard.writeText(props.tienda.url)
        copiado.value = true
        setTimeout(() => (copiado.value = false), 1800)
    } catch {
        // sin permiso de portapapeles: el enlace sigue visible para copiarlo a mano
    }
}

const COLORES = { esmeralda: 'Esmeralda', azul: 'Azul', indigo: 'Índigo', rojo: 'Rojo', naranja: 'Naranja', grafito: 'Grafito' }

// ---- productos de la tienda ----
const buscar = ref(props.filtros.buscar ?? '')
const ver = ref(props.filtros.ver ?? 'todos')
const VISTAS = [
    { valor: 'todos', label: 'Todos' },
    { valor: 'destacados', label: 'Destacados' },
    { valor: 'ocultos', label: 'Ocultos' },
]

function filtrar() {
    router.get('/tienda-en-linea', {
        buscar: buscar.value || undefined,
        ver: ver.value !== 'todos' ? ver.value : undefined,
    }, { preserveState: true, preserveScroll: true, replace: true, only: ['productos', 'filtros'] })
}
watchDebounced(buscar, filtrar, { debounce: 350 })

function verVista(valor) {
    ver.value = valor
    filtrar()
}

const guardando = ref(null) // id del producto que se está cambiando
function cambiar(producto, datos, alTerminar = null) {
    guardando.value = producto.id
    router.patch(`/tienda-en-linea/productos/${producto.id}`, datos, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => alTerminar?.(),
        onFinish: () => (guardando.value = null),
    })
}

// la sección destacada de la portada: de dónde salen sus productos y cómo se titula
const ORIGENES = [
    { valor: 'auto', nombre: 'Automático', detalle: 'Los que marcas con la estrella; si no marcas ninguno, los más vendidos; y si aún no vendes, los más nuevos.' },
    { valor: 'elegidos', nombre: 'Los que yo elijo', detalle: 'Solo los productos con estrella, en el orden que les des aquí.' },
    { valor: 'vendidos', nombre: 'Los más vendidos', detalle: 'Se calcula con tus ventas de los últimos 90 días.' },
    { valor: 'nuevos', nombre: 'Los más nuevos', detalle: 'Los últimos productos que registraste.' },
]
const TITULOS = { auto: 'según el origen', elegidos: 'Productos destacados', vendidos: 'Lo más pedido', nuevos: 'Productos de lanzamiento' }
const formDestacados = useForm({
    origen: props.tienda.config.destacados_origen ?? 'auto',
    titulo: props.tienda.config.destacados_titulo ?? '',
})
const destacadosCambiados = computed(() => formDestacados.origen !== (props.tienda.config.destacados_origen ?? 'auto') || formDestacados.titulo.trim() !== (props.tienda.config.destacados_titulo ?? ''))
function guardarDestacados() {
    formDestacados.patch('/tienda-en-linea/destacados', { preserveScroll: true, preserveState: true, only: ['tienda', 'flash', 'errors'] })
}

// orden de los destacados: se mueven al instante y el servidor lo confirma
const listaProductos = ref([...props.productos.data])
watch(() => props.productos.data, (v) => (listaProductos.value = [...v]))
const ordenando = ref(false)
function moverDestacado(i, paso) {
    const destino = i + paso
    if (destino < 0 || destino >= listaProductos.value.length) return
    const copia = [...listaProductos.value]
    ;[copia[i], copia[destino]] = [copia[destino], copia[i]]
    listaProductos.value = copia
    ordenando.value = true
    router.patch('/tienda-en-linea/destacados', { orden: copia.map((p) => p.id) }, {
        preserveScroll: true,
        preserveState: true,
        only: ['productos', 'flash'],
        onFinish: () => (ordenando.value = false),
    })
}

// descripción del producto (sale en su página de la tienda)
const editando = ref(null)
const formDescripcion = useForm({ descripcion: '' })

function editarDescripcion(producto) {
    editando.value = producto
    formDescripcion.clearErrors()
    formDescripcion.descripcion = producto.descripcion ?? ''
    // abrir (otro producto, o el mismo otra vez) invalida la generación que siguiera en curso
    turnoIa += 1
    Object.assign(ia.value, { url: '', error: '', aviso: '', anterior: null, generando: false })
    quitarPdf()
}

// ---- redactar la descripción con IA (desde el enlace de la ficha, desde su PDF o desde el nombre) ----
// El modelo elegido se recuerda entre productos; el resultado va al cuadro de texto y NO se guarda solo.
const ia = ref({ url: '', modelo: props.iaDescripcion?.modelos?.[0]?.clave ?? '', generando: false, error: '', aviso: '', anterior: null })
// número de la generación vigente: una respuesta que llega tarde (se cerró el modal o se abrió otro producto) se descarta
let turnoIa = 0

// La ficha en PDF (hay proveedores que solo la entregan así). Se envía con el pedido y el servidor no la guarda.
const PDF_MAXIMO = 5 * 1000 * 1000
const pdfFicha = ref(null)
const entradaPdf = ref(null)
const pesoPdf = computed(() => {
    const bytes = pdfFicha.value?.size ?? 0
    return bytes < 1000000 ? `${Math.max(1, Math.round(bytes / 1000))} KB` : `${(bytes / 1000000).toFixed(1)} MB`
})

function elegirPdf(evento) {
    const archivo = evento.target.files?.[0] ?? null
    evento.target.value = '' // para poder volver a elegir el mismo archivo
    if (!archivo) return

    Object.assign(ia.value, { error: '', aviso: '' })
    if (archivo.type !== 'application/pdf' && !/\.pdf$/i.test(archivo.name)) {
        ia.value.error = 'El archivo debe ser un PDF.'
        return
    }
    if (archivo.size > PDF_MAXIMO) {
        ia.value.error = `Ese PDF pesa ${(archivo.size / 1000000).toFixed(1)} MB y el máximo es 5 MB. Sube uno más liviano o usa el enlace de la ficha.`
        return
    }
    pdfFicha.value = archivo

    // si el modelo elegido no lee PDF, se pasa al primero que sí (y se avisa)
    const modelos = props.iaDescripcion?.modelos ?? []
    const actual = modelos.find((m) => m.clave === ia.value.modelo)
    const capaz = modelos.find((m) => m.lee_pdf)
    if (actual && !actual.lee_pdf) {
        if (capaz) {
            ia.value.modelo = capaz.clave
            ia.value.aviso = `${actual.nombre} no lee PDF: cambié el modelo a ${capaz.nombre}.`
        } else {
            ia.value.error = 'Ninguno de los modelos disponibles lee PDF. Usa el enlace de la ficha.'
        }
    }
}

function quitarPdf() {
    pdfFicha.value = null
}

function xsrf() {
    const m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/)
    return m ? decodeURIComponent(m[1]) : ''
}

async function generarConIa() {
    if (ia.value.generando || !editando.value) return

    const producto = editando.value
    const turno = ++turnoIa
    Object.assign(ia.value, { generando: true, error: '', aviso: '' })
    try {
        // como formulario (no JSON) para poder adjuntar el PDF; el navegador pone solo el Content-Type
        const cuerpo = new FormData()
        if (pdfFicha.value) cuerpo.append('pdf', pdfFicha.value, pdfFicha.value.name)
        else if (ia.value.url) cuerpo.append('url', ia.value.url)
        if (ia.value.modelo) cuerpo.append('modelo', ia.value.modelo)
        if (formDescripcion.descripcion) cuerpo.append('borrador', formDescripcion.descripcion)

        const r = await fetch(`/tienda-en-linea/productos/${producto.id}/descripcion-ia`, {
            method: 'POST',
            headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf(), 'X-Requested-With': 'XMLHttpRequest' },
            body: cuerpo,
        })
        const datos = await r.json().catch(() => ({}))
        // si mientras tanto cerraron el modal o abrieron otro producto, el borrador ya no corresponde
        if (turno !== turnoIa || editando.value?.id !== producto.id) return
        if (!r.ok || !datos.descripcion) {
            ia.value.error = r.status === 419
                ? 'Tu sesión expiró. Recarga la página y vuelve a intentarlo.'
                : r.status === 429
                    ? 'Has generado varias seguidas. Espera un minuto y vuelve a intentarlo.'
                    : r.status === 413
                        ? 'Ese archivo pesa demasiado. El máximo es 5 MB.'
                        : (datos.mensaje ?? datos.message ?? 'No se pudo generar la descripción. Inténtalo de nuevo.')
            return
        }
        ia.value.anterior = formDescripcion.descripcion
        formDescripcion.descripcion = datos.descripcion
        formDescripcion.clearErrors()
        ia.value.aviso = `${datos.aviso} (${datos.modelo})`
    } catch {
        if (turno === turnoIa) ia.value.error = 'No se pudo conectar. Revisa tu internet y vuelve a intentarlo.'
    } finally {
        if (turno === turnoIa) ia.value.generando = false
    }
}

function cerrarDescripcion() {
    turnoIa += 1
    ia.value.generando = false
    editando.value = null
}

function deshacerIa() {
    formDescripcion.descripcion = ia.value.anterior ?? ''
    Object.assign(ia.value, { anterior: null, aviso: '' })
}

function guardarDescripcion() {
    formDescripcion.patch(`/tienda-en-linea/productos/${editando.value.id}`, {
        preserveScroll: true,
        onSuccess: () => (editando.value = null),
    })
}

</script>

<template>
    <AppLayout titulo="Tienda en línea">
        <!-- Estado: publicada o no, y su dirección -->
        <div
            :class="[claseTarjeta, 'mb-4 flex flex-col gap-4 p-5 lg:flex-row lg:items-center', tienda.publicada ? 'border-emerald-300 dark:border-emerald-500/40' : '']"
            data-estado-tienda
        >
            <div class="flex min-w-0 flex-1 items-center gap-4">
                <div
                    class="grid size-12 shrink-0 place-items-center rounded-2xl"
                    :class="tienda.publicada ? 'bg-emerald-600 text-white' : 'bg-stone-100 text-neutral-400 dark:bg-neutral-800'"
                >
                    <Globe class="size-6" />
                </div>
                <div class="min-w-0">
                    <p class="font-semibold tracking-tight">
                        {{ tienda.publicada ? 'Tu tienda está publicada' : 'Tu tienda aún no está publicada' }}
                    </p>
                    <p v-if="tienda.publicada" class="truncate text-sm text-emerald-700 dark:text-emerald-400">
                    {{ tienda.url }}<span v-if="tienda.url !== tienda.url_gratuita" class="text-neutral-400"> · también {{ tienda.url_gratuita }}</span>
                </p>
                    <p v-else class="text-sm text-neutral-500 dark:text-neutral-400">
                        Un catálogo en internet con tus productos, tu buscador y tus contactos. Complétala abajo y publícala.
                    </p>
                </div>
            </div>

            <div class="flex flex-wrap gap-2">
                <template v-if="tienda.publicada">
                    <button
                        type="button"
                        class="inline-flex h-10 items-center gap-2 rounded-xl border border-stone-300 px-4 text-sm font-medium transition-colors hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800"
                        @click="copiar"
                    >
                        <component :is="copiado ? Check : Copy" class="size-4" />
                        {{ copiado ? 'Copiado' : 'Copiar enlace' }}
                    </button>
                    <a
                        :href="tienda.url"
                        target="_blank"
                        rel="noopener"
                        class="inline-flex h-10 items-center gap-2 rounded-xl bg-emerald-600 px-4 text-sm font-semibold text-white transition-colors hover:bg-emerald-700"
                    >
                        <ExternalLink class="size-4" />
                        Ver mi tienda
                    </a>
                    <button
                        type="button"
                        :disabled="form.processing"
                        class="inline-flex h-10 items-center rounded-xl px-3 text-sm font-medium text-neutral-500 hover:bg-stone-100 hover:text-neutral-900 disabled:opacity-60 dark:text-neutral-400 dark:hover:bg-neutral-800 dark:hover:text-neutral-100"
                        @click="publicar(false)"
                    >
                        Dejar de publicar
                    </button>
                </template>
                <button
                    v-else
                    type="button"
                    :disabled="form.processing"
                    class="inline-flex h-10 items-center gap-2 rounded-xl bg-emerald-600 px-5 text-sm font-semibold text-white transition-colors hover:bg-emerald-700 disabled:opacity-60"
                    @click="publicar(true)"
                >
                    <Globe class="size-4" />
                    Publicar tienda
                </button>
            </div>
        </div>

        <!-- Secciones -->
        <div class="mb-4 overflow-x-auto [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
            <div class="flex w-max min-w-full gap-1 rounded-xl bg-stone-100 p-1 dark:bg-neutral-800" role="tablist" aria-label="Secciones de la tienda">
                <button
                    v-for="s in SECCIONES"
                    :key="s.valor"
                    type="button"
                    role="tab"
                    :aria-selected="seccion === s.valor"
                    :data-seccion="s.valor"
                    class="relative h-9 flex-1 rounded-lg px-4 text-sm font-medium whitespace-nowrap transition-colors"
                    :class="seccion === s.valor ? 'bg-white shadow-sm dark:bg-neutral-950' : 'text-neutral-500 hover:text-neutral-900 dark:text-neutral-400 dark:hover:text-neutral-100'"
                    @click="irA(s.valor)"
                >
                    {{ s.nombre }}
                    <span v-if="conError.includes(s.valor)" class="absolute top-1.5 right-1.5 size-2 rounded-full bg-red-500" aria-label="Tiene un dato por corregir" />
                </button>
            </div>
        </div>

        <form v-show="seccion !== 'productos' && seccion !== 'dominio' && seccion !== 'categorias'" class="grid items-start gap-4 xl:grid-cols-2" @submit.prevent="guardar">
            <!-- Dirección y presentación -->
            <section v-show="seccion === 'general'" :class="[claseTarjeta, 'p-5']">
                <h2 class="font-semibold tracking-tight">Dirección y presentación</h2>

                <div class="mt-4">
                    <label :class="claseLabel" for="tienda_slug">Dirección de tu tienda</label>
                    <div class="flex h-10 items-stretch overflow-hidden rounded-xl border border-stone-300 bg-white focus-within:border-emerald-500 focus-within:ring-2 focus-within:ring-emerald-400/30 dark:border-neutral-700 dark:bg-neutral-950">
                        <input
                            id="tienda_slug"
                            v-model="form.slug"
                            type="text"
                            maxlength="40"
                            autocomplete="off"
                            spellcheck="false"
                            placeholder="tu-negocio"
                            class="min-w-0 flex-1 bg-transparent px-3 text-sm focus:outline-none"
                            @input="limpiarSlug"
                        />
                        <span class="flex shrink-0 items-center border-l border-stone-200 bg-stone-50 px-3 text-sm text-neutral-500 dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-400">.{{ tienda.dominio }}</span>
                    </div>
                    <p v-if="form.errors.slug" :class="claseError">{{ form.errors.slug }}</p>
                    <p v-else-if="cambiaDireccion" class="mt-1 text-xs text-amber-600 dark:text-amber-400">
                        Si la cambias, los enlaces que ya compartiste ({{ tienda.slug }}.{{ tienda.dominio }}) dejarán de funcionar.
                    </p>
                    <p v-else :class="claseAyuda">Tus clientes entrarán a {{ direccionCompleta }}</p>
                </div>

                <div class="mt-4">
                    <label :class="claseLabel" for="tienda_descripcion">Presentación <span class="font-normal text-neutral-400">(opcional)</span></label>
                    <textarea
                        id="tienda_descripcion"
                        v-model="form.descripcion"
                        rows="3"
                        maxlength="300"
                        placeholder="Qué vendes, dónde atiendes, si haces envíos..."
                        class="w-full rounded-xl border border-stone-300 bg-white px-3 py-2 text-sm placeholder-neutral-400 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/30 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:placeholder-neutral-500"
                    />
                    <p v-if="form.errors.descripcion" :class="claseError">{{ form.errors.descripcion }}</p>
                    <p v-else :class="claseAyuda">{{ form.descripcion.length }} de 300. Sale en la portada, debajo del nombre de tu negocio.</p>
                </div>
            </section>

            <!-- Contactos -->
            <section v-show="seccion === 'general'" :class="[claseTarjeta, 'p-5']">
                <h2 class="font-semibold tracking-tight">Contactos</h2>
                <p class="text-sm text-neutral-500 dark:text-neutral-400">Lo que llenes aparece en tu tienda. Los pedidos llegan a tu WhatsApp.</p>

                <div class="mt-4 grid gap-4 sm:grid-cols-2">
                    <div>
                        <label :class="claseLabel" for="tienda_whatsapp">WhatsApp de pedidos</label>
                        <input id="tienda_whatsapp" v-model="form.whatsapp" type="tel" inputmode="tel" maxlength="20" :class="claseInput" placeholder="987 654 321" />
                        <p v-if="form.errors.whatsapp" :class="claseError">{{ form.errors.whatsapp }}</p>
                    </div>
                    <div>
                        <label :class="claseLabel" for="tienda_telefono">Teléfono <span class="font-normal text-neutral-400">(opcional)</span></label>
                        <input id="tienda_telefono" v-model="form.telefono" type="tel" inputmode="tel" maxlength="30" :class="claseInput" placeholder="(01) 234 5678" />
                        <p v-if="form.errors.telefono" :class="claseError">{{ form.errors.telefono }}</p>
                    </div>
                    <div class="sm:col-span-2">
                        <label :class="claseLabel" for="tienda_email">Correo <span class="font-normal text-neutral-400">(opcional)</span></label>
                        <input id="tienda_email" v-model="form.email" type="email" maxlength="150" :class="claseInput" placeholder="ventas@tunegocio.com" />
                        <p v-if="form.errors.email" :class="claseError">{{ form.errors.email }}</p>
                    </div>
                    <div class="sm:col-span-2">
                        <label :class="claseLabel" for="tienda_direccion">Dirección <span class="font-normal text-neutral-400">(opcional)</span></label>
                        <textarea
                            id="tienda_direccion"
                            v-model="form.direccion"
                            rows="2"
                            maxlength="400"
                            :class="claseArea"
                            placeholder="Av. Principal 123, tu distrito"
                        />
                        <p v-if="form.errors.direccion" :class="claseError">{{ form.errors.direccion }}</p>
                        <p v-else :class="claseAyuda">Si tienes más de un local, escribe una dirección por línea. Cada una sale con su enlace al mapa. Tus sucursales con dirección también aparecen.</p>
                    </div>
                    <div class="sm:col-span-2">
                        <label :class="claseLabel" for="tienda_mapa">Enlace de Google Maps <span class="font-normal text-neutral-400">(opcional)</span></label>
                        <div class="relative">
                            <MapPin class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-neutral-400" />
                            <input id="tienda_mapa" v-model="form.mapa_url" type="url" inputmode="url" maxlength="500" :class="[claseInput, 'pl-9']" placeholder="https://maps.app.goo.gl/..." />
                        </div>
                        <p v-if="form.errors.mapa_url" :class="claseError">{{ form.errors.mapa_url }}</p>
                        <p v-else :class="claseAyuda">
                            Busca tu local en Google Maps, toca "Compartir" y pega aquí el enlace. Lleva al punto exacto de tu local principal, el de la primera línea.
                            Sin él, el mapa se busca por el texto de la dirección.
                        </p>
                    </div>
                    <div class="sm:col-span-2">
                        <label :class="claseLabel" for="tienda_horario">Horario de atención <span class="font-normal text-neutral-400">(opcional)</span></label>
                        <textarea
                            id="tienda_horario"
                            v-model="form.horario"
                            rows="2"
                            maxlength="300"
                            :class="claseArea"
                            placeholder="Lunes a sábado, 8 a. m. a 6 p. m.&#10;Domingos, 8 a. m. a 1 p. m."
                        />
                        <p v-if="form.errors.horario" :class="claseError">{{ form.errors.horario }}</p>
                        <p v-else :class="claseAyuda">Un horario por línea si cambia según el día.</p>
                    </div>
                    <div>
                        <label :class="claseLabel" for="tienda_facebook">Facebook <span class="font-normal text-neutral-400">(opcional)</span></label>
                        <input id="tienda_facebook" v-model="form.facebook" type="text" maxlength="150" :class="claseInput" placeholder="tunegocio" />
                    </div>
                    <div>
                        <label :class="claseLabel" for="tienda_instagram">Instagram <span class="font-normal text-neutral-400">(opcional)</span></label>
                        <input id="tienda_instagram" v-model="form.instagram" type="text" maxlength="150" :class="claseInput" placeholder="@tunegocio" />
                    </div>
                    <div>
                        <label :class="claseLabel" for="tienda_tiktok">TikTok <span class="font-normal text-neutral-400">(opcional)</span></label>
                        <input id="tienda_tiktok" v-model="form.tiktok" type="text" maxlength="150" :class="claseInput" placeholder="@tunegocio" />
                    </div>
                </div>

            </section>

            <!-- Apariencia: color y qué se muestra -->
            <section v-show="seccion === 'apariencia'" :class="[claseTarjeta, 'p-5']" aria-labelledby="titulo-color">
                <h2 id="titulo-color" class="font-semibold tracking-tight">Color de tu tienda</h2>
                <p class="text-sm text-neutral-500 dark:text-neutral-400">Se usa en los botones, los enlaces y la franja del anuncio.</p>

                <fieldset class="mt-4">
                    <legend class="sr-only">Color de tu tienda</legend>
                    <div class="flex flex-wrap gap-2">
                        <label
                            v-for="(hex, nombre) in tienda.colores"
                            :key="nombre"
                            class="flex cursor-pointer items-center gap-2 rounded-xl border px-3 py-2 text-sm font-medium transition-colors"
                            :class="form.color === nombre
                                ? 'border-neutral-900 bg-stone-50 dark:border-neutral-100 dark:bg-neutral-800'
                                : 'border-stone-200 hover:bg-stone-50 dark:border-neutral-800 dark:hover:bg-neutral-800'"
                        >
                            <input v-model="form.color" type="radio" name="color" :value="nombre" class="sr-only" />
                            <span class="size-5 rounded-full ring-1 ring-black/10" :style="{ backgroundColor: hex }" />
                            {{ COLORES[nombre] ?? nombre }}
                        </label>
                        <label
                            class="flex cursor-pointer items-center gap-2 rounded-xl border px-3 py-2 text-sm font-medium transition-colors"
                            :class="form.color === 'propio'
                                ? 'border-neutral-900 bg-stone-50 dark:border-neutral-100 dark:bg-neutral-800'
                                : 'border-stone-200 hover:bg-stone-50 dark:border-neutral-800 dark:hover:bg-neutral-800'"
                        >
                            <input v-model="form.color" type="radio" name="color" value="propio" class="sr-only" />
                            <span class="size-5 rounded-full ring-1 ring-black/10" :style="{ background: form.color === 'propio' ? form.color_propio : 'conic-gradient(#ef4444, #f59e0b, #22c55e, #06b6d4, #6366f1, #ec4899, #ef4444)' }" />
                            Mi color
                        </label>
                    </div>
                </fieldset>

                <div v-if="form.color === 'propio'" class="mt-4">
                    <label :class="claseLabel" for="tienda_color_propio">El color de tu marca</label>
                    <div class="flex items-center gap-2">
                        <input v-model="form.color_propio" type="color" aria-label="Elegir el color" @input="cambioElColor" class="h-10 w-14 shrink-0 cursor-pointer rounded-xl border border-stone-300 bg-white p-1 dark:border-neutral-700 dark:bg-neutral-950" />
                        <input id="tienda_color_propio" v-model="form.color_propio" type="text" @input="cambioElColor" maxlength="7" spellcheck="false" autocomplete="off" :class="[claseInput, 'max-w-36 font-mono uppercase']" placeholder="#0F766E" />
                    </div>
                    <p v-if="form.errors.color_propio" :class="claseError">{{ form.errors.color_propio }}</p>
                    <p v-else :class="claseAyuda">Toca el cuadro para elegirlo, o escribe su código (por ejemplo #33CC66).</p>

                    <fieldset class="mt-4">
                        <legend :class="claseLabel">Color del texto sobre tu color</legend>
                        <div class="flex flex-wrap items-center gap-2">
                            <label
                                v-for="(hex, nombre) in TEXTOS"
                                :key="nombre"
                                class="flex cursor-pointer items-center gap-2 rounded-xl border px-3 py-2 text-sm font-medium transition-colors"
                                :class="textoElegido === nombre
                                    ? 'border-neutral-900 bg-stone-50 dark:border-neutral-100 dark:bg-neutral-800'
                                    : 'border-stone-200 hover:bg-stone-50 dark:border-neutral-800 dark:hover:bg-neutral-800'"
                            >
                                <input type="radio" name="color_texto" :value="nombre" :checked="textoElegido === nombre" class="sr-only" @change="form.color_texto = nombre" />
                                <span class="size-5 rounded-full ring-1 ring-black/15" :style="{ backgroundColor: hex }" />
                                {{ nombre === 'claro' ? 'Blanco' : 'Oscuro' }}
                            </label>
                            <span
                                class="ml-1 inline-flex h-10 items-center rounded-xl px-4 text-sm font-semibold"
                                :style="{ backgroundColor: colorValido ? form.color_propio : '#e7e5e4', color: TEXTOS[textoElegido] }"
                                data-muestra-boton
                            >Así se ve un botón</span>
                        </div>
                        <p :class="claseAyuda">Es el texto de los botones y de la franja del anuncio. Elige el que prefieras: el botón de muestra te enseña cómo queda.</p>
                    </fieldset>
                </div>

                <div class="mt-6 border-t border-stone-100 pt-5 dark:border-neutral-800" data-color-secundario>
                    <label :class="claseLabel" for="tienda_color_secundario">Color secundario <span class="font-normal text-neutral-400">(opcional)</span></label>
                    <p class="mb-2 text-sm text-neutral-500 dark:text-neutral-400">El fondo del pie, la franja superior y el botón "Agregar al carrito". Si no eliges uno, el pie va en gris azulado oscuro y el botón en tu color principal.</p>
                    <div class="flex flex-wrap items-center gap-2">
                        <input :value="secundarioValido ? form.color_secundario : '#0F172A'" type="color" aria-label="Elegir el color secundario" class="h-10 w-14 shrink-0 cursor-pointer rounded-xl border border-stone-300 bg-white p-1 dark:border-neutral-700 dark:bg-neutral-950" @input="form.color_secundario = $event.target.value.toUpperCase()" />
                        <input id="tienda_color_secundario" v-model="form.color_secundario" type="text" maxlength="7" spellcheck="false" autocomplete="off" :class="[claseInput, 'max-w-36 font-mono uppercase']" placeholder="#1E3A8A" />
                        <button v-if="form.color_secundario" type="button" class="h-10 rounded-xl px-3 text-sm font-medium text-neutral-500 hover:bg-stone-100 hover:text-neutral-900 dark:text-neutral-400 dark:hover:bg-neutral-800" @click="form.color_secundario = ''">Quitar</button>
                    </div>
                    <p v-if="form.errors.color_secundario" :class="claseError">{{ form.errors.color_secundario }}</p>
                    <p v-else :class="claseAyuda">Combina bien un tono oscuro de tu marca (azul marino, verde bosque, vino). Si eliges uno claro, lo oscurecemos para que el texto blanco se lea.</p>
                    <!-- muestra: cómo se ven juntos el principal y el secundario -->
                    <div class="mt-3 max-w-md overflow-hidden rounded-xl border border-stone-200 dark:border-neutral-800" data-muestra-colores aria-hidden="true">
                        <div class="flex items-center justify-between px-3 py-1.5 text-[11px] font-semibold text-white" :style="{ backgroundColor: secundarioValido ? form.color_secundario : '#0F172A' }"><span>Envíos a todo el Perú</span><span>Atención al cliente</span></div>
                        <div class="flex items-center gap-2 bg-white px-3 py-2 dark:bg-neutral-950"><span class="h-6 flex-1 rounded-full bg-stone-100 dark:bg-neutral-800" /><span class="h-7 rounded-lg px-3 text-xs leading-7 font-semibold" :style="secundarioValido ? { backgroundColor: form.color_secundario, color: '#fff' } : { backgroundColor: colorPrincipal, color: form.color === 'propio' ? TEXTOS[textoElegido] : '#fff' }">Agregar al carrito</span></div>
                        <div class="px-3 py-2 text-[11px] text-white/80" :style="{ backgroundColor: secundarioValido ? form.color_secundario : '#020617' }">© Tu tienda · RUC · Libro de Reclamaciones</div>
                    </div>
                </div>
            </section>

            <section v-show="seccion === 'apariencia'" :class="[claseTarjeta, 'p-5']" aria-labelledby="titulo-muestra">
                <h2 id="titulo-muestra" class="font-semibold tracking-tight">Qué se muestra</h2>
                <p class="text-sm text-neutral-500 dark:text-neutral-400">Tú decides cuánto ve quien visita tu tienda.</p>
                <div class="mt-4 divide-y divide-stone-100 rounded-xl border border-stone-200 dark:divide-neutral-800 dark:border-neutral-800">
                    <label class="flex cursor-pointer items-center justify-between gap-3 px-4 py-3">
                        <span>
                            <span class="block text-sm font-medium">Mostrar precios</span>
                            <span class="block text-xs text-neutral-500 dark:text-neutral-400">
                                {{ form.mostrar_precios ? 'Cualquiera puede ver tus precios.' : 'En lugar del precio dirá "Consultar precio".' }}
                            </span>
                        </span>
                        <input v-model="form.mostrar_precios" type="checkbox" class="peer sr-only" />
                        <span :class="claseInterruptor" aria-hidden="true" />
                    </label>
                    <label class="flex cursor-pointer items-center justify-between gap-3 px-4 py-3">
                        <span>
                            <span class="block text-sm font-medium">Marcar lo agotado</span>
                            <span class="block text-xs text-neutral-500 dark:text-neutral-400">
                                {{ form.mostrar_stock
                                    ? 'Lo que no tiene stock sale como "Agotado" y al final del catálogo. Nunca se muestra cuántas unidades hay.'
                                    : 'La tienda no mira tu stock: todos los productos se muestran igual, haya o no existencias.' }}
                            </span>
                        </span>
                        <input v-model="form.mostrar_stock" type="checkbox" class="peer sr-only" />
                        <span :class="claseInterruptor" aria-hidden="true" />
                    </label>
                    <label class="flex cursor-pointer items-center justify-between gap-3 px-4 py-3">
                        <span>
                            <span class="block text-sm font-medium">Ordenar las mayúsculas de los nombres</span>
                            <span class="block text-xs text-neutral-500 dark:text-neutral-400">
                                {{ form.nombres_bonitos
                                    ? 'Un nombre escrito todo en mayúsculas ("UREA 46% X 50 KG") se muestra como "Urea 46% x 50 kg". Tus productos no cambian.'
                                    : 'Los nombres se muestran tal cual los escribiste.' }}
                            </span>
                        </span>
                        <input v-model="form.nombres_bonitos" type="checkbox" class="peer sr-only" />
                        <span :class="claseInterruptor" aria-hidden="true" />
                    </label>
                </div>
            </section>

            <!-- Ícono de la pestaña -->
            <section v-show="seccion === 'apariencia'" :class="[claseTarjeta, 'p-5 xl:col-span-2']" aria-labelledby="titulo-icono" data-icono-tienda>
                <h2 id="titulo-icono" class="font-semibold tracking-tight">Ícono de la pestaña</h2>
                <p class="text-sm text-neutral-500 dark:text-neutral-400">
                    El cuadradito que sale en la pestaña del navegador, en favoritos y al guardar tu tienda en la pantalla del celular. Si no subes uno, se usa tu logo.
                </p>
                <div class="mt-4 flex flex-wrap items-center gap-4">
                    <!-- así se ve en una pestaña -->
                    <div class="flex h-10 items-center gap-2 rounded-t-xl border border-b-0 border-stone-200 bg-stone-50 px-3 text-sm text-neutral-700 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-200" aria-hidden="true">
                        <img v-if="icono" :src="icono" alt="" class="size-4 rounded-sm object-contain" />
                        <span v-else class="grid size-4 place-items-center rounded-sm bg-emerald-600 text-[9px] font-bold text-white">{{ (tienda.nombre_inicial ?? 'T') }}</span>
                        <span class="max-w-40 truncate">{{ tienda.nombre_tienda ?? 'Tu tienda' }} | Catálogo</span>
                        <X class="size-3.5 text-neutral-400" />
                    </div>
                    <div class="grid size-16 place-items-center overflow-hidden rounded-2xl border border-stone-200 bg-white dark:border-neutral-700 dark:bg-neutral-950">
                        <img v-if="icono" :src="icono" alt="Ícono actual" class="size-12 object-contain" />
                        <ImageOff v-else class="size-6 text-neutral-300" />
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <button type="button" class="inline-flex h-10 items-center gap-2 rounded-xl border border-stone-300 px-4 text-sm font-semibold hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800" @click="inputIcono?.click()">
                            <ImagePlus class="size-4" />
                            {{ icono ? 'Cambiar ícono' : 'Subir ícono' }}
                        </button>
                        <button v-if="icono" type="button" class="inline-flex h-10 items-center gap-2 rounded-xl px-3 text-sm font-medium text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-500/10" @click="quitarIcono">
                            <Trash2 class="size-4" />
                            Quitar
                        </button>
                    </div>
                    <input ref="inputIcono" type="file" accept="image/png,image/jpeg,image/webp" class="sr-only" aria-label="Ícono de la pestaña" @change="elegirIcono" />
                </div>
                <p v-if="form.errors.favicon" :class="claseError">{{ form.errors.favicon }}</p>
                <p v-else :class="claseAyuda">Mejor un PNG cuadrado con fondo transparente, de al menos 256 × 256 px. Se guarda cuadrado sin recortar nada.</p>
            </section>

            <!-- Portada -->
            <section v-show="seccion === 'portada'" :class="[claseTarjeta, 'p-5 xl:col-span-2']" aria-labelledby="titulo-apariencia">
                <h2 id="titulo-apariencia" class="font-semibold tracking-tight">Portada</h2>
                <p class="text-sm text-neutral-500 dark:text-neutral-400">Lo primero que ve tu cliente al entrar. Usa "Vista previa" para probar sin que nadie más lo vea.</p>

                <fieldset class="mt-4" data-plantillas>
                    <legend :class="claseLabel">Plantilla</legend>
                    <div class="grid gap-3 sm:grid-cols-3">
                        <label
                            v-for="plantilla in PLANTILLAS"
                            :key="plantilla.valor"
                            class="cursor-pointer rounded-2xl border p-3 transition-colors"
                            :class="form.plantilla === plantilla.valor
                                ? 'border-emerald-600 bg-emerald-50/60 ring-1 ring-emerald-600 dark:border-emerald-500 dark:bg-emerald-500/10 dark:ring-emerald-500'
                                : 'border-stone-200 hover:bg-stone-50 dark:border-neutral-800 dark:hover:bg-neutral-800'"
                        >
                            <input v-model="form.plantilla" type="radio" name="plantilla" :value="plantilla.valor" class="sr-only" />
                            <!-- miniatura de la plantilla -->
                            <span class="relative block aspect-[16/8] overflow-hidden rounded-xl border border-stone-200 bg-white dark:border-neutral-700 dark:bg-neutral-800" aria-hidden="true">
                                <template v-if="plantilla.valor === 'clasica'">
                                    <span class="absolute inset-x-0 top-0 h-[12%] bg-white shadow-sm dark:bg-neutral-700" />
                                    <span class="absolute top-[18%] right-[6%] bottom-[46%] left-[6%] rounded-md bg-emerald-50 dark:bg-emerald-500/15" />
                                    <span class="absolute top-[30%] left-[11%] h-[7%] w-[28%] rounded bg-neutral-800 dark:bg-neutral-200" />
                                    <span class="absolute top-[41%] left-[11%] h-[8%] w-[12%] rounded bg-emerald-600" />
                                    <span v-for="i in 4" :key="i" class="absolute bottom-[8%] h-[30%] w-[19%] rounded-md bg-stone-100 ring-1 ring-stone-200 dark:bg-neutral-700 dark:ring-neutral-600" :style="{ left: `${6 + (i - 1) * 22.5}%` }" />
                                </template>
                                <template v-else-if="plantilla.valor === 'plaza'">
                                    <span class="absolute inset-0 bg-slate-100 dark:bg-neutral-800" />
                                    <span class="absolute inset-x-0 top-0 h-[15%] bg-emerald-700" />
                                    <span class="absolute inset-x-0 top-[15%] h-[8%] bg-white shadow-sm dark:bg-neutral-600" />
                                    <span class="absolute top-[4%] left-[22%] h-[7%] w-[48%] rounded-sm bg-white" />
                                    <span class="absolute top-[4%] left-[63%] h-[7%] w-[7%] rounded-r-sm bg-lime-400" />
                                    <span class="absolute top-[28%] right-[6%] left-[6%] h-[30%] overflow-hidden rounded-md bg-emerald-700">
                                        <span class="absolute -top-[40%] -right-[6%] aspect-square h-[190%] rounded-full bg-lime-400" />
                                        <span class="absolute top-[30%] left-[7%] h-[18%] w-[34%] rounded bg-white" />
                                        <span class="absolute top-[60%] left-[7%] h-[18%] w-[14%] rounded bg-lime-400" />
                                    </span>
                                    <span v-for="i in 3" :key="i" class="absolute top-[52%] h-[13%] w-[27%] rounded bg-white shadow-sm ring-1 ring-stone-200 dark:bg-neutral-600 dark:ring-neutral-500" :style="{ left: `${8 + (i - 1) * 28.5}%` }" />
                                    <span class="absolute right-[6%] bottom-[5%] left-[6%] h-[24%] rounded-md bg-white ring-1 ring-stone-200 dark:bg-neutral-700 dark:ring-neutral-600" />
                                    <span v-for="i in 5" :key="`p${i}`" class="absolute bottom-[8%] h-[14%] w-[14%] rounded-sm bg-stone-100 ring-1 ring-stone-200 dark:bg-neutral-600 dark:ring-neutral-500" :style="{ left: `${9 + (i - 1) * 16.6}%` }" />
                                </template>
                                <template v-else>
                                    <span class="absolute inset-x-0 top-0 h-[14%] bg-emerald-800" />
                                    <span class="absolute inset-x-0 top-[14%] h-[9%] bg-emerald-600" />
                                    <span class="absolute top-[30%] right-[6%] left-[6%] h-[26%] rounded-md bg-emerald-950" />
                                    <span class="absolute top-[37%] left-[10%] h-[7%] w-[28%] rounded bg-white" />
                                    <span class="absolute top-[47%] left-[10%] h-[6%] w-[11%] rounded bg-lime-400" />
                                    <span class="absolute bottom-[6%] left-[6%] h-[30%] w-[16%] rounded-md bg-stone-100 ring-1 ring-stone-200 dark:bg-neutral-700 dark:ring-neutral-600" />
                                    <span v-for="i in 3" :key="i" class="absolute bottom-[6%] h-[30%] w-[20%] rounded-md bg-white ring-1 ring-stone-200 dark:bg-neutral-700 dark:ring-neutral-600" :style="{ left: `${26 + (i - 1) * 23}%` }" />
                                </template>
                            </span>
                            <span class="mt-2.5 flex items-center justify-between gap-2 text-sm font-semibold">
                                {{ plantilla.nombre }}
                                <Check v-if="form.plantilla === plantilla.valor" class="size-4 text-emerald-600 dark:text-emerald-400" />
                            </span>
                            <span class="block text-xs text-neutral-500 dark:text-neutral-400">{{ plantilla.detalle }}</span>
                        </label>
                    </div>
                </fieldset>

                <fieldset v-show="form.plantilla === 'clasica'" class="mt-5">
                    <legend :class="claseLabel">Estilo de portada</legend>
                    <div class="grid gap-3 sm:grid-cols-3">
                        <label
                            v-for="estilo in ESTILOS"
                            :key="estilo.valor"
                            class="cursor-pointer rounded-2xl border p-3 transition-colors"
                            :class="form.portada_estilo === estilo.valor
                                ? 'border-emerald-600 bg-emerald-50/60 ring-1 ring-emerald-600 dark:border-emerald-500 dark:bg-emerald-500/10 dark:ring-emerald-500'
                                : 'border-stone-200 hover:bg-stone-50 dark:border-neutral-800 dark:hover:bg-neutral-800'"
                        >
                            <input v-model="form.portada_estilo" type="radio" name="portada_estilo" :value="estilo.valor" class="sr-only" />
                            <!-- miniatura del estilo -->
                            <span class="relative block aspect-[16/8] overflow-hidden rounded-xl border border-stone-200 bg-emerald-50 dark:border-neutral-700 dark:bg-neutral-800" aria-hidden="true">
                                <template v-if="estilo.valor === 'vitrina'">
                                    <span class="absolute top-1/2 left-[9%] h-2 w-[32%] -translate-y-[170%] rounded bg-neutral-800 dark:bg-neutral-200" />
                                    <span class="absolute top-1/2 left-[9%] h-1.5 w-[24%] rounded bg-neutral-400" />
                                    <span class="absolute top-1/2 left-[9%] h-2.5 w-[14%] translate-y-[150%] rounded bg-emerald-600" />
                                    <span class="absolute top-[14%] right-[30%] bottom-[14%] w-[19%] rounded-lg bg-white shadow-sm" />
                                    <span class="absolute top-[14%] right-[8%] h-[33%] w-[19%] rounded-lg bg-white shadow-sm" />
                                    <span class="absolute right-[8%] bottom-[14%] h-[33%] w-[19%] rounded-lg bg-white shadow-sm" />
                                </template>
                                <template v-else-if="estilo.valor === 'foto'">
                                    <span class="absolute inset-0 bg-gradient-to-br from-emerald-700 via-teal-700 to-sky-800" />
                                    <span class="absolute inset-0 bg-gradient-to-r from-black/70 to-transparent" />
                                    <span class="absolute top-1/2 left-[9%] h-2 w-[36%] -translate-y-[170%] rounded bg-white" />
                                    <span class="absolute top-1/2 left-[9%] h-1.5 w-[26%] rounded bg-white/60" />
                                    <span class="absolute top-1/2 left-[9%] h-2.5 w-[14%] translate-y-[150%] rounded bg-emerald-400" />
                                </template>
                                <template v-else>
                                    <span class="absolute top-1/2 left-1/2 h-2 w-[40%] -translate-x-1/2 -translate-y-[170%] rounded bg-neutral-800 dark:bg-neutral-200" />
                                    <span class="absolute top-1/2 left-1/2 h-1.5 w-[28%] -translate-x-1/2 rounded bg-neutral-400" />
                                    <span class="absolute top-1/2 left-1/2 h-2.5 w-[16%] -translate-x-1/2 translate-y-[150%] rounded bg-emerald-600" />
                                </template>
                            </span>
                            <span class="mt-2.5 flex items-center justify-between gap-2 text-sm font-semibold">
                                {{ estilo.nombre }}
                                <Check v-if="form.portada_estilo === estilo.valor" class="size-4 text-emerald-600 dark:text-emerald-400" />
                            </span>
                            <span class="block text-xs text-neutral-500 dark:text-neutral-400">{{ estilo.detalle }}</span>
                        </label>
                    </div>
                </fieldset>

                <div class="mt-5 grid gap-5 lg:grid-cols-2">
                    <!-- Foto de portada -->
                    <div>
                        <p :class="claseLabel">Foto de portada <span class="font-normal text-neutral-400">{{ form.plantilla === 'mercado' ? '(de fondo en la campaña de la portada, detrás del título y los destacados)' : form.plantilla === 'plaza' ? '(de fondo en la campaña de la portada, detrás del título)' : (form.portada_estilo === 'foto' ? '' : '(para el estilo "Foto grande")') }}</span></p>
                        <div v-if="fotoPortada" class="relative overflow-hidden rounded-2xl border border-stone-200 bg-stone-100 dark:border-neutral-800 dark:bg-neutral-800">
                            <!-- entera si la foto ya trae su texto; si no, recortada y con el velo que lleva en la tienda, para ver cómo se leerá el título -->
                            <img :src="fotoPortada" alt="Foto de portada" :class="form.portada_solo_foto ? 'h-auto w-full' : 'aspect-[16/7] w-full object-cover'" />
                            <div v-if="!form.portada_solo_foto" class="pointer-events-none absolute inset-0 flex items-center bg-gradient-to-r from-neutral-950/85 via-neutral-950/55 to-neutral-950/15 px-5">
                                <p class="max-w-[60%] text-lg leading-tight font-semibold text-white">{{ form.portada_titulo || 'El título de tu tienda' }}</p>
                            </div>
                            <div class="absolute top-2 right-2 flex gap-1.5">
                                <button type="button" class="inline-flex h-8 items-center gap-1.5 rounded-lg bg-white/95 px-2.5 text-xs font-semibold text-neutral-800 shadow hover:bg-white" @click="inputPortada?.click()">
                                    <ImagePlus class="size-3.5" />
                                    Cambiar
                                </button>
                                <button type="button" class="grid size-8 place-items-center rounded-lg bg-white/95 text-red-600 shadow hover:bg-white" aria-label="Quitar la foto de portada" title="Quitar la foto" @click="quitarFoto">
                                    <Trash2 class="size-4" />
                                </button>
                            </div>
                        </div>
                        <button
                            v-else
                            type="button"
                            class="flex aspect-[16/7] w-full flex-col items-center justify-center gap-1.5 rounded-2xl border-2 border-dashed border-stone-300 text-sm text-neutral-500 transition-colors hover:border-emerald-500 hover:bg-emerald-50/50 hover:text-emerald-700 dark:border-neutral-700 dark:text-neutral-400 dark:hover:border-emerald-500 dark:hover:bg-emerald-500/10 dark:hover:text-emerald-300"
                            @click="inputPortada?.click()"
                        >
                            <ImagePlus class="size-7" />
                            <span class="font-semibold">Subir una foto</span>
                            <span class="text-xs">Tu local, tus productos o tu equipo</span>
                        </button>
                        <input ref="inputPortada" type="file" accept="image/jpeg,image/png,image/webp" class="sr-only" aria-label="Foto de portada" @change="elegirFoto" />
                        <p v-if="form.errors.portada_imagen" :class="claseError">{{ form.errors.portada_imagen }}</p>
                        <p v-else :class="claseAyuda">Horizontal y de al menos 1600 px de ancho. JPG, PNG o WEBP, hasta 6 MB.{{ form.portada_solo_foto ? '' : ' Se oscurece un poco para que el título se lea.' }}</p>
                        <label v-if="fotoPortada" class="mt-3 flex cursor-pointer items-center justify-between gap-3 rounded-xl border border-stone-200 px-4 py-3 dark:border-neutral-800" data-solo-foto>
                            <span>
                                <span class="block text-sm font-medium">La foto ya tiene su propio texto</span>
                                <span class="block text-xs text-neutral-500 dark:text-neutral-400">
                                    {{ form.portada_solo_foto
                                        ? 'Se muestra entera, sin recortes y sin el título ni los botones encima. Al tocarla se abre el catálogo.'
                                        : 'Márcalo si es un diseño con texto (una campaña, una promoción): se verá completa y sin nada encima.' }}
                                </span>
                            </span>
                            <input v-model="form.portada_solo_foto" type="checkbox" class="peer sr-only" />
                            <span :class="claseInterruptor" aria-hidden="true" />
                        </label>

                        <!-- Más fotos de portada: se van pasando con la principal -->
                        <div v-if="fotoPortada" class="mt-4" data-portada-fotos>
                            <p :class="claseLabel">Más fotos de portada <span class="font-normal text-neutral-400">(opcional, hasta {{ maxFotosExtra }} más)</span></p>
                            <div class="mt-2 grid grid-cols-3 gap-2">
                                <div v-for="(foto, i) in form.portada_fotos" :key="foto.clave" class="relative overflow-hidden rounded-xl border border-stone-200 bg-stone-100 dark:border-neutral-800 dark:bg-neutral-800">
                                    <img :src="foto.vista ?? foto.imagen" :alt="`Foto de portada ${i + 2}`" class="aspect-[16/9] w-full object-cover" />
                                    <span class="absolute top-1.5 left-1.5 rounded-md bg-white/95 px-1.5 text-xs font-semibold text-neutral-800 shadow">{{ i + 2 }}</span>
                                    <button type="button" class="absolute top-1.5 right-1.5 grid size-7 place-items-center rounded-lg bg-white/95 text-red-600 shadow hover:bg-white" :aria-label="`Quitar la foto ${i + 2}`" title="Quitar" @click="quitarFotoExtra(i)">
                                        <Trash2 class="size-3.5" />
                                    </button>
                                </div>
                                <button
                                    v-if="form.portada_fotos.length < maxFotosExtra"
                                    type="button"
                                    class="flex aspect-[16/9] flex-col items-center justify-center gap-1 rounded-xl border-2 border-dashed border-stone-300 text-xs text-neutral-500 transition-colors hover:border-emerald-500 hover:bg-emerald-50/50 hover:text-emerald-700 dark:border-neutral-700 dark:text-neutral-400 dark:hover:border-emerald-500 dark:hover:bg-emerald-500/10 dark:hover:text-emerald-300"
                                    @click="inputFotoExtra?.click()"
                                >
                                    <ImagePlus class="size-5" />
                                    Agregar foto
                                </button>
                            </div>
                            <input ref="inputFotoExtra" type="file" accept="image/jpeg,image/png,image/webp" class="sr-only" aria-label="Más fotos de portada" @change="elegirFotoExtra" />
                            <p v-if="form.errors.portada_fotos" :class="claseError">{{ form.errors.portada_fotos }}</p>
                            <p v-else-if="Object.keys(form.errors).some((k) => k.startsWith('portada_fotos.'))" :class="claseError">Revisa las fotos: alguna no es una imagen válida.</p>
                            <p v-else :class="claseAyuda">Con más de una foto, la portada las va pasando sola cada 5 segundos. Usa el mismo formato que la principal.</p>
                        </div>
                    </div>

                    <!-- Textos -->
                    <div class="space-y-4">
                        <div>
                            <label :class="claseLabel" for="tienda_titulo">Título de la portada <span class="font-normal text-neutral-400">(opcional)</span></label>
                            <input id="tienda_titulo" v-model="form.portada_titulo" type="text" maxlength="80" :class="claseInput" placeholder="Todo para tu campo, en un solo lugar" />
                            <p v-if="form.errors.portada_titulo" :class="claseError">{{ form.errors.portada_titulo }}</p>
                            <p v-else :class="claseAyuda">Si lo dejas vacío sale el nombre de tu negocio. Debajo va tu presentación.</p>
                        </div>
                        <div>
                            <label :class="claseLabel" for="tienda_boton">Texto del botón <span class="font-normal text-neutral-400">(opcional)</span></label>
                            <input id="tienda_boton" v-model="form.portada_boton" type="text" maxlength="30" :class="claseInput" placeholder="Ver catálogo" />
                            <p v-if="form.errors.portada_boton" :class="claseError">{{ form.errors.portada_boton }}</p>
                        </div>
                        <div>
                            <label :class="claseLabel" for="tienda_anuncio">Anuncio <span class="font-normal text-neutral-400">(opcional)</span></label>
                            <input id="tienda_anuncio" v-model="form.anuncio" type="text" maxlength="120" :class="claseInput" placeholder="Envíos a todo Huánuco · Delivery gratis desde S/ 100" />
                            <p v-if="form.errors.anuncio" :class="claseError">{{ form.errors.anuncio }}</p>
                            <p v-else :class="claseAyuda">Una franja con el color de tu tienda, arriba de todas las páginas.</p>
                        </div>
                    </div>
                </div>
            </section>

            <!-- Promociones (en la configuración se guardan como "banners") -->
            <BannersTienda v-show="seccion === 'promociones'" class="xl:col-span-2" :form="form" :categorias="tienda.categorias" :max="tienda.limites.banners" />

            <!-- Contenido: páginas de texto -->
            <ContenidoTienda
                v-show="seccion === 'contenido'"
                class="xl:col-span-2"
                :form="form"
                :url="tienda.publicada ? tienda.url : null"
                :guardado="tienda.config"
                :max-preguntas="tienda.limites.preguntas"
                :nombre="tienda.nombre_tienda"
            />

            <!-- Medición: Analytics, píxeles, Clarity y Search Console -->
            <MedicionTienda v-show="seccion === 'medicion'" class="xl:col-span-2" :form="form" :guardado="tienda.config" />

            <!-- Guardar y vista previa: siempre a la mano, en cualquier sección -->
            <div
                :class="[claseTarjeta, 'sticky bottom-3 z-10 flex flex-wrap items-center gap-x-3 gap-y-2 p-3 shadow-lg shadow-neutral-900/5 sm:justify-end xl:col-span-2']"
                data-barra-guardar
            >
                <p v-if="form.errors.vista_previa" class="w-full text-sm text-red-600 sm:mr-auto sm:w-auto dark:text-red-400">{{ form.errors.vista_previa }}</p>
                <span v-else-if="form.isDirty" class="w-full text-xs text-neutral-500 sm:mr-auto sm:w-auto dark:text-neutral-400">Tienes cambios sin guardar</span>
                <button
                    type="button"
                    :disabled="previsualizando || form.processing"
                    class="inline-flex h-10 flex-1 items-center justify-center gap-2 rounded-xl border border-stone-300 bg-white px-5 text-sm font-semibold transition-colors hover:bg-stone-50 disabled:cursor-not-allowed sm:flex-none disabled:opacity-60 dark:border-neutral-700 dark:bg-neutral-900 dark:hover:bg-neutral-800"
                    @click="vistaPrevia"
                >
                    <LoaderCircle v-if="previsualizando" class="size-4 animate-spin" />
                    <Eye v-else class="size-4" />
                    Vista previa
                </button>
                <button
                    type="submit"
                    :disabled="form.processing"
                    class="inline-flex h-10 flex-1 items-center justify-center rounded-xl bg-emerald-600 px-5 text-sm font-semibold whitespace-nowrap text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60 sm:flex-none"
                >
                    {{ form.processing ? 'Guardando...' : 'Guardar cambios' }}
                </button>
            </div>
        </form>

        <!-- Dominio propio (fuera del formulario: se guarda por su cuenta) -->
        <DominioTienda v-if="seccion === 'dominio'" :tienda="tienda" />

        <!-- Categorías: su orden y su foto (se guardan al momento) -->
        <CategoriasTienda v-if="seccion === 'categorias'" :categorias="tienda.categorias" />

        <!-- Productos de la tienda -->
        <section v-show="seccion === 'productos'" :class="[claseTarjeta, 'overflow-hidden']" aria-label="Productos de la tienda">
            <div class="flex flex-col gap-3 border-b border-stone-200 p-5 dark:border-neutral-800">
                <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                    <div>
                        <h2 class="font-semibold tracking-tight">Productos de la tienda</h2>
                        <p class="text-sm text-neutral-500 dark:text-neutral-400">
                            Todos tus productos activos aparecen. Oculta los que no quieras mostrar y marca con la estrella los destacados.
                        </p>
                    </div>
                    <p class="text-sm text-neutral-600 dark:text-neutral-300" data-resumen-tienda>
                        <span class="font-semibold">{{ resumen.visibles }}</span> visibles ·
                        <span class="font-semibold">{{ resumen.destacados }}</span> de {{ maxDestacados }} destacados
                        <template v-if="resumen.ocultos"> · <span class="font-semibold">{{ resumen.ocultos }}</span> ocultos</template>
                    </p>
                </div>

                <p v-if="resumen.sin_foto > 0" class="flex items-start gap-2 rounded-xl bg-amber-50 px-3.5 py-2.5 text-sm text-amber-900 dark:bg-amber-500/10 dark:text-amber-200">
                    <ImageOff class="mt-0.5 size-4 shrink-0" />
                    <span>
                        {{ resumen.sin_foto }} producto{{ resumen.sin_foto === 1 ? '' : 's' }} visible{{ resumen.sin_foto === 1 ? '' : 's' }} no tiene{{ resumen.sin_foto === 1 ? '' : 'n' }} foto.
                        Una tienda con fotos vende más: agrégalas en <Link href="/productos" class="font-semibold underline underline-offset-2">Productos</Link>.
                    </span>
                </p>

                <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
                    <div class="relative w-full sm:max-w-xs">
                        <Search class="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-neutral-400" />
                        <input
                            v-model="buscar"
                            type="search"
                            placeholder="Buscar producto..."
                            aria-label="Buscar producto"
                            class="h-10 w-full rounded-xl border border-stone-200 bg-white pr-4 pl-10 text-sm placeholder-neutral-400 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/30 focus:outline-none dark:border-neutral-800 dark:bg-neutral-950 dark:placeholder-neutral-500"
                        />
                    </div>
                    <div class="flex gap-1 rounded-xl bg-stone-100 p-1 dark:bg-neutral-800" role="tablist" aria-label="Qué productos ver">
                        <button
                            v-for="vista in VISTAS"
                            :key="vista.valor"
                            type="button"
                            role="tab"
                            :aria-selected="ver === vista.valor"
                            class="h-8 flex-1 rounded-lg px-3.5 text-sm font-medium whitespace-nowrap transition-colors sm:flex-none"
                            :class="ver === vista.valor ? 'bg-white shadow-sm dark:bg-neutral-950' : 'text-neutral-500 dark:text-neutral-400'"
                            @click="verVista(vista.valor)"
                        >
                            {{ vista.label }}
                        </button>
                    </div>
                </div>
            </div>

            <form v-if="ver === 'destacados'" class="border-b border-stone-200 bg-stone-50/60 p-5 dark:border-neutral-800 dark:bg-neutral-950/40" data-seccion-destacada @submit.prevent="guardarDestacados">
                <h3 class="flex items-center gap-2 text-sm font-semibold"><Sparkles class="size-4 text-amber-500" />Sección destacada de la portada</h3>
                <p class="text-sm text-neutral-500 dark:text-neutral-400">Qué productos salen en el bloque principal de tu portada y con qué título.</p>
                <div class="mt-4 grid gap-2 sm:grid-cols-2">
                    <label
                        v-for="o in ORIGENES"
                        :key="o.valor"
                        class="flex cursor-pointer items-start gap-3 rounded-xl border p-3 transition-colors"
                        :class="formDestacados.origen === o.valor
                            ? 'border-emerald-500 bg-emerald-50/60 ring-1 ring-emerald-500 dark:bg-emerald-500/10'
                            : 'border-stone-200 bg-white hover:bg-stone-50 dark:border-neutral-800 dark:bg-neutral-900 dark:hover:bg-neutral-800'"
                    >
                        <input v-model="formDestacados.origen" type="radio" name="destacados_origen" :value="o.valor" class="mt-0.5 accent-emerald-600" />
                        <span class="min-w-0">
                            <span class="block text-sm font-semibold">{{ o.nombre }}</span>
                            <span class="block text-xs text-neutral-500 dark:text-neutral-400">{{ o.detalle }}</span>
                        </span>
                    </label>
                </div>
                <div class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-end">
                    <div class="min-w-0 flex-1 sm:max-w-md">
                        <label :class="claseLabel" for="destacados_titulo">Título de la sección</label>
                        <input id="destacados_titulo" v-model="formDestacados.titulo" type="text" maxlength="60" :class="claseInput" :placeholder="formDestacados.origen === 'auto' ? 'Lo más pedido, Productos destacados...' : TITULOS[formDestacados.origen]" />
                        <p v-if="formDestacados.errors.titulo" :class="claseError">{{ formDestacados.errors.titulo }}</p>
                        <p v-else :class="claseAyuda">Vacío: {{ formDestacados.origen === 'auto' ? 'el título va según de dónde salgan los productos' : `"${TITULOS[formDestacados.origen]}"` }}.</p>
                    </div>
                    <button
                        type="submit"
                        :disabled="formDestacados.processing || !destacadosCambiados"
                        class="inline-flex h-10 items-center justify-center rounded-xl bg-emerald-600 px-5 text-sm font-semibold text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60"
                        data-guardar-destacados
                    >
                        {{ formDestacados.processing ? 'Guardando...' : 'Guardar sección' }}
                    </button>
                </div>
                <p v-if="formDestacados.origen !== 'vendidos' && formDestacados.origen !== 'nuevos' && listaProductos.length > 1" class="mt-3 text-xs text-neutral-500 dark:text-neutral-400">
                    Con las flechas ordenas los destacados tal como saldrán en la portada.
                </p>
            </form>

            <p v-if="!productos.data.length" class="px-5 py-12 text-center text-sm text-neutral-500 dark:text-neutral-400">
                <Package class="mx-auto mb-2 size-8 text-neutral-300 dark:text-neutral-600" />
                {{ ver === 'destacados' ? 'Aún no destacas ningún producto. Mientras tanto, la tienda muestra los que más vendes.' : ver === 'ocultos' ? 'No tienes productos ocultos.' : 'No hay productos que mostrar.' }}
            </p>

            <ul class="divide-y divide-stone-100 dark:divide-neutral-800">
                <li
                    v-for="(p, i) in listaProductos"
                    :key="p.id"
                    class="flex items-center gap-3 px-5 py-3 transition-opacity"
                    :class="guardando === p.id ? 'opacity-60' : ''"
                    :data-producto-tienda="p.id"
                >
                    <div v-if="ver === 'destacados'" class="flex shrink-0 flex-col gap-0.5">
                        <button type="button" class="grid size-7 place-items-center rounded-lg text-neutral-500 hover:bg-stone-100 disabled:opacity-30 dark:text-neutral-400 dark:hover:bg-neutral-800" :disabled="i === 0 || ordenando" :aria-label="`Subir ${p.nombre}`" data-subir @click="moverDestacado(i, -1)"><ArrowUp class="size-4" /></button>
                        <button type="button" class="grid size-7 place-items-center rounded-lg text-neutral-500 hover:bg-stone-100 disabled:opacity-30 dark:text-neutral-400 dark:hover:bg-neutral-800" :disabled="i === listaProductos.length - 1 || ordenando" :aria-label="`Bajar ${p.nombre}`" data-bajar @click="moverDestacado(i, 1)"><ArrowDown class="size-4" /></button>
                    </div>
                    <div class="grid size-12 shrink-0 place-items-center overflow-hidden rounded-xl border border-stone-200 bg-white dark:border-neutral-700" :class="p.en_tienda ? '' : 'opacity-40'">
                        <img v-if="p.imagen" :src="p.imagen" :alt="p.nombre" class="size-full object-contain" loading="lazy" />
                        <Package v-else class="size-5 text-neutral-300" />
                    </div>

                    <div class="min-w-0 flex-1" :class="p.en_tienda ? '' : 'opacity-50'">
                        <p class="line-clamp-2 text-sm font-medium sm:line-clamp-none sm:truncate">{{ p.nombre }}</p>
                        <p class="truncate text-xs text-neutral-500 dark:text-neutral-400">
                            {{ p.codigo }}<template v-if="p.categoria"> · {{ p.categoria }}</template>
                            <template v-if="p.precio !== null"> · {{ soles(p.precio) }}</template>
                            <span v-if="p.sin_presentacion" class="text-amber-600 dark:text-amber-400"> · sin presentación a la venta: no aparece</span>
                            <span v-else-if="!p.en_tienda"> · oculto</span>
                        </p>
                    </div>

                    <button
                        type="button"
                        class="hidden h-9 shrink-0 items-center gap-1.5 rounded-lg px-2.5 text-xs font-medium text-neutral-500 hover:bg-stone-100 hover:text-neutral-900 sm:inline-flex dark:text-neutral-400 dark:hover:bg-neutral-800 dark:hover:text-neutral-100"
                        :title="p.descripcion ? 'Editar la descripción' : 'Agregar una descripción para su página'"
                        @click="editarDescripcion(p)"
                    >
                        <Pencil class="size-3.5" />
                        {{ p.descripcion ? 'Descripción' : 'Agregar descripción' }}
                    </button>
                    <button
                        type="button"
                        class="grid size-9 shrink-0 place-items-center rounded-lg text-neutral-500 hover:bg-stone-100 sm:hidden dark:text-neutral-400 dark:hover:bg-neutral-800"
                        :aria-label="`Descripción de ${p.nombre}`"
                        @click="editarDescripcion(p)"
                    >
                        <Pencil class="size-4" />
                    </button>

                    <button
                        type="button"
                        class="grid size-9 shrink-0 place-items-center rounded-lg transition-colors hover:bg-amber-50 dark:hover:bg-amber-500/10"
                        :aria-pressed="p.destacado"
                        :aria-label="p.destacado ? `Quitar ${p.nombre} de destacados` : `Destacar ${p.nombre}`"
                        :title="p.destacado ? 'Quitar de destacados' : 'Destacar en la portada'"
                        :disabled="guardando === p.id"
                        @click="cambiar(p, { destacado: !p.destacado })"
                    >
                        <Star class="size-5" :class="p.destacado ? 'fill-amber-400 text-amber-400' : 'text-neutral-300 dark:text-neutral-600'" />
                    </button>

                    <button
                        type="button"
                        class="grid size-9 shrink-0 place-items-center rounded-lg transition-colors hover:bg-stone-100 dark:hover:bg-neutral-800"
                        :aria-pressed="p.en_tienda"
                        :aria-label="p.en_tienda ? `Ocultar ${p.nombre} de la tienda` : `Mostrar ${p.nombre} en la tienda`"
                        :title="p.en_tienda ? 'Visible en la tienda: clic para ocultar' : 'Oculto: clic para mostrar'"
                        :disabled="guardando === p.id"
                        @click="cambiar(p, { en_tienda: !p.en_tienda })"
                    >
                        <Eye v-if="p.en_tienda" class="size-5 text-emerald-600 dark:text-emerald-400" />
                        <EyeOff v-else class="size-5 text-neutral-400" />
                    </button>
                </li>
            </ul>

            <div
                v-if="productos.last_page > 1"
                class="flex flex-col items-center justify-between gap-3 border-t border-stone-200 px-5 py-3 text-sm text-neutral-500 sm:flex-row dark:border-neutral-800 dark:text-neutral-400"
            >
                <span>{{ productos.from }}–{{ productos.to }} de {{ productos.total }}</span>
                <div class="flex flex-wrap gap-1.5">
                    <template v-for="(link, i) in productos.links" :key="i">
                        <Link
                            v-if="link.url"
                            :href="link.url"
                            preserve-scroll
                            preserve-state
                            :only="['productos', 'filtros']"
                            class="rounded-lg border px-3.5 py-1.5"
                            :class="link.active
                                ? 'border-emerald-600 bg-emerald-600 font-semibold text-white'
                                : 'border-stone-200 hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800'"
                            v-html="link.label"
                        />
                        <span v-else class="rounded-lg border border-stone-200 px-3.5 py-1.5 opacity-50 dark:border-neutral-700" v-html="link.label" />
                    </template>
                </div>
            </div>
        </section>

        <!-- Modal: descripción del producto -->
        <Teleport to="body">
            <div v-if="editando" class="fixed inset-0 z-50 grid place-items-center overflow-y-auto p-4">
                <div class="fixed inset-0 bg-neutral-950/60" @click="cerrarDescripcion" />
                <form
                    class="relative w-full max-w-lg min-w-0 rounded-2xl border border-stone-200 bg-white p-6 text-neutral-900 shadow-xl dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-100"
                    @submit.prevent="guardarDescripcion"
                >
                    <div class="mb-1 flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <h3 class="font-semibold tracking-tight">Descripción para la tienda</h3>
                            <p class="truncate text-sm text-neutral-500 dark:text-neutral-400">{{ editando.nombre }}</p>
                        </div>
                        <button type="button" class="rounded-lg p-1.5 text-neutral-400 hover:bg-stone-100 hover:text-neutral-700 dark:hover:bg-neutral-800 dark:hover:text-neutral-200" aria-label="Cerrar" @click="cerrarDescripcion">
                            <X class="size-5" />
                        </button>
                    </div>

                    <label for="producto_descripcion" class="sr-only">Descripción</label>
                    <textarea
                        id="producto_descripcion"
                        v-model="formDescripcion.descripcion"
                        rows="7"
                        maxlength="3000"
                        placeholder="Para qué sirve, cómo se usa, qué incluye, medidas..."
                        class="mt-3 w-full rounded-xl border border-stone-300 bg-white px-3 py-2 text-sm placeholder-neutral-400 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/30 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:placeholder-neutral-500"
                    />
                    <p v-if="formDescripcion.errors.descripcion" :class="claseError">{{ formDescripcion.errors.descripcion }}</p>
                    <p v-else :class="claseAyuda">{{ formDescripcion.descripcion.length }} de 3000. Sale en la página del producto. Separa los párrafos con una línea en blanco; puedes dejarla vacía.</p>

                    <!-- redactar con IA: desde el enlace de la ficha o, sin enlace, desde el nombre (si la plataforma lo activó) -->
                    <div v-if="iaDescripcion?.modelos?.length" class="mt-4 min-w-0 rounded-xl border border-stone-200 bg-stone-50 p-3 dark:border-neutral-800 dark:bg-neutral-950" data-ia-descripcion>
                        <p class="flex items-center gap-1.5 text-sm font-semibold">
                            <Sparkles class="size-4 text-emerald-600 dark:text-emerald-400" />
                            Redactar con IA
                        </p>
                        <p class="mt-0.5 text-xs text-neutral-500 dark:text-neutral-400">
                            Pega el enlace de la ficha del producto o sube su PDF, y la IA redacta con lo que diga. Sin ninguno de los dos, redacta solo con el nombre (sin dosis ni cifras).
                        </p>

                        <!-- la ficha: un enlace o un PDF (el PDF manda si están los dos) -->
                        <div class="mt-2.5 flex gap-2">
                            <label for="ia_url" class="sr-only">Enlace de la ficha del producto</label>
                            <input
                                id="ia_url"
                                v-model.trim="ia.url"
                                type="url"
                                inputmode="url"
                                autocomplete="off"
                                maxlength="1000"
                                :disabled="ia.generando || !!pdfFicha"
                                :placeholder="pdfFicha ? 'Se usará el PDF' : 'https://… enlace de la ficha'"
                                class="h-10 min-w-0 flex-1 rounded-xl border border-stone-300 bg-white px-3 text-sm placeholder-neutral-400 focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/30 focus:outline-none disabled:opacity-60 dark:border-neutral-700 dark:bg-neutral-900 dark:placeholder-neutral-500"
                                @keydown.enter.prevent="generarConIa"
                            />
                            <input ref="entradaPdf" type="file" accept="application/pdf,.pdf" class="hidden" data-pdf-ia @change="elegirPdf" />
                            <button
                                type="button"
                                :disabled="ia.generando"
                                class="inline-flex h-10 shrink-0 items-center justify-center gap-1.5 rounded-xl border border-stone-300 bg-white px-3 text-sm font-medium transition-colors hover:bg-stone-50 disabled:opacity-60 dark:border-neutral-700 dark:bg-neutral-900 dark:hover:bg-neutral-800"
                                title="Sube la ficha del producto en PDF (máximo 5 MB). No se guarda."
                                data-subir-pdf
                                @click="entradaPdf?.click()"
                            >
                                <FileUp class="size-4" />
                                {{ pdfFicha ? 'Cambiar' : 'Subir PDF' }}
                            </button>
                        </div>
                        <p v-if="pdfFicha" class="mt-2 flex min-w-0 items-center gap-2 overflow-hidden rounded-xl border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs text-emerald-900 dark:border-emerald-500/30 dark:bg-emerald-950/30 dark:text-emerald-200" data-pdf-elegido>
                            <FileText class="size-4 shrink-0" />
                            <span class="min-w-0 flex-1 truncate"><span class="font-semibold">{{ pdfFicha.name }}</span> · {{ pesoPdf }} · no se guarda, solo se lee para redactar</span>
                            <button type="button" :disabled="ia.generando" class="shrink-0 rounded-lg p-1 hover:bg-emerald-100 disabled:opacity-60 dark:hover:bg-emerald-900/40" aria-label="Quitar el PDF" @click="quitarPdf">
                                <X class="size-4" />
                            </button>
                        </p>

                        <div class="mt-2 flex flex-col gap-2 sm:flex-row">
                            <label for="ia_modelo" class="sr-only">Modelo de IA</label>
                            <select
                                id="ia_modelo"
                                v-model="ia.modelo"
                                :disabled="ia.generando || iaDescripcion.modelos.length === 1"
                                class="h-10 min-w-0 flex-1 rounded-xl border border-stone-300 bg-white px-3 text-sm focus:border-emerald-500 focus:ring-2 focus:ring-emerald-400/30 focus:outline-none disabled:opacity-60 dark:border-neutral-700 dark:bg-neutral-900"
                            >
                                <option v-for="m in iaDescripcion.modelos" :key="m.clave" :value="m.clave">{{ m.nombre }} · {{ m.modelo }}{{ m.lee_pdf ? '' : ' (no lee PDF)' }}</option>
                            </select>
                            <button
                                type="button"
                                :disabled="ia.generando"
                                class="inline-flex h-10 shrink-0 items-center justify-center gap-2 rounded-xl border border-emerald-600 px-4 text-sm font-semibold text-emerald-700 transition-colors hover:bg-emerald-50 disabled:cursor-wait disabled:opacity-60 dark:text-emerald-400 dark:hover:bg-emerald-950/30"
                                data-generar-ia
                                @click="generarConIa"
                            >
                                <LoaderCircle v-if="ia.generando" class="size-4 animate-spin" />
                                <Sparkles v-else class="size-4" />
                                {{ ia.generando ? (ia.url || pdfFicha ? 'Leyendo la ficha…' : 'Redactando…') : 'Generar con IA' }}
                            </button>
                        </div>

                        <p v-if="ia.error" class="mt-2 text-xs text-red-600 dark:text-red-400" role="alert" data-ia-error>{{ ia.error }}</p>
                        <p v-else-if="ia.aviso" class="mt-2 text-xs text-amber-700 dark:text-amber-400" data-ia-aviso>
                            {{ ia.aviso }}
                            <button v-if="ia.anterior !== null" type="button" class="ml-1 font-semibold underline underline-offset-2" @click="deshacerIa">Deshacer</button>
                        </p>
                    </div>

                    <div class="mt-5 flex justify-end gap-2">
                        <button type="button" class="rounded-xl border border-stone-300 px-4 py-2 text-sm font-medium hover:bg-stone-50 dark:border-neutral-700 dark:hover:bg-neutral-800" @click="cerrarDescripcion">Cancelar</button>
                        <button type="submit" :disabled="formDescripcion.processing" class="rounded-xl bg-emerald-600 px-5 py-2 text-sm font-semibold text-white transition-colors hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60">
                            {{ formDescripcion.processing ? 'Guardando...' : 'Guardar' }}
                        </button>
                    </div>
                </form>
            </div>
        </Teleport>
    </AppLayout>
</template>
