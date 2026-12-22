<script setup>
import { computed, onMounted, ref, watch, onBeforeUnmount, nextTick } from 'vue'
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import { onClickOutside, useDark, useStorage, useToggle } from '@vueuse/core'
import DialogoConfirmacion from '@/Components/DialogoConfirmacion.vue'
import LogoInkaPos from '@/Components/LogoInkaPos.vue'
import RecorridoGuiado from '@/Components/RecorridoGuiado.vue'
import { usePermisos } from '@/composables/permisos'
import { estiloMenu, previaColorMenu, previaZonaMenu } from '@/composables/colorMenu'
import { useSonido } from '@/composables/sonido'
import {
    ArrowLeftRight,
    Banknote,
    Bell,
    Boxes,
    Building2,
    CalendarClock,
    Camera,
    LoaderCircle,
    ChartColumnBig,
    CheckCircle2,
    ChevronDown,
    CreditCard,
    Compass,
    ClipboardCheck,
    ClipboardList,
    FileText,
    Bot,
    BrainCircuit,
    BookOpen,
    Globe,
    HandCoins,
    FileSignature,
    IdCard,
    LayoutDashboard,
    LogOut,
    Mail,
    MapPin,
    MailPlus, Menu,
    Moon,
    Navigation,
    MessageCircle,
    Package,
    QrCode,
    Plug,
    PanelLeftClose,
    PanelLeftOpen,
    ReceiptText,
    Ruler,
    ScanBarcode,
    ScrollText,
    ShieldCheck,
    Settings,
    ShoppingCart,
    Sparkles,
    TriangleAlert,
    Store,
    Sun,
    Tags,
    Truck,
    Undo2,
    UserCog,
    FlaskConical,
    FileKey,
    Bug,
    Users,
    Wallet,
    X,
    XCircle,
    Zap,
} from '@lucide/vue'

defineProps({
    titulo: { type: String, default: '' },
})

const page = usePage()
const usuario = computed(() => page.props.auth?.user ?? null)
const empresa = computed(() => usuario.value?.empresa ?? null)

// soporte de inkaPos por WhatsApp: el mensaje ya dice de qué empresa escriben
const numeroSoporte = computed(() => String(page.props.soporteWhatsapp ?? '').replace(/^51(?=\d{9}$)/, '').replace(/(\d{3})(\d{3})(\d{3})/, '$1 $2 $3'))
const enlaceSoporte = computed(() => {
    const numero = String(page.props.soporteWhatsapp ?? '').replace(/\D/g, '')
    if (!numero) return null
    const quien = empresa.value?.nombre_comercial || empresa.value?.razon_social
    return `https://wa.me/${numero}?text=${encodeURIComponent(`Hola, necesito ayuda con inkaPos${quien ? ` (${quien})` : ''}.`)}`
})
// sesión "entrar como" del superadmin: franja superior fija con el botón para volver
const impersonacion = computed(() => page.props.impersonacion ?? null)
const volviendo = ref(false)
function volverPlataforma() {
    volviendo.value = true
    router.post('/volver-plataforma', {}, { onFinish: () => { volviendo.value = false } })
}

// el superadmin es una cuenta exclusiva de la plataforma: sin empresa, sucursal ni módulos de venta
const esPlataforma = computed(() => !!usuario.value?.es_superadmin)
const nombreEmpresa = computed(() => (esPlataforma.value ? 'inkaPos' : empresa.value?.nombre_comercial || empresa.value?.razon_social || page.props.appName || 'inkaPos'))
const inicialEmpresa = computed(() => nombreEmpresa.value.charAt(0).toUpperCase())

const menuBase = [
    {
        seccion: 'General',
        items: [
            { label: 'Dashboard', href: '/dashboard', icon: LayoutDashboard, exact: true },
        ],
    },
    {
        seccion: 'Ventas',
        items: [
            { label: 'POS', href: '/pos', icon: ShoppingCart, permiso: 'pos.vender' },
            { label: 'Comprobantes', href: '/comprobantes', icon: ReceiptText, permiso: 'comprobantes.ver' },
            { label: 'Cotizaciones', href: '/cotizaciones', icon: FileText, permiso: 'cotizaciones.ver' },
            { label: 'Pedidos', href: '/pedidos', icon: ClipboardList, permiso: 'pedidos.ver' },
            { label: 'Guías de remisión', href: '/guias', icon: Navigation, permiso: 'guias.ver' },
            { label: 'Cuentas por cobrar', href: '/cuentas-por-cobrar', icon: HandCoins, permiso: 'cuentas_cobrar.ver' },
        ],
    },
    {
        seccion: 'Inventario',
        items: [
            { label: 'Productos', href: '/productos', icon: Package, permiso: 'productos.ver' },
            { label: 'Categorías y marcas', href: '/catalogos', icon: Tags, permiso: 'productos.ver' },
            { label: 'Stock', href: '/stock', icon: Boxes, permiso: 'stock.ver' },
            { label: 'Transferencias', href: '/transferencias', icon: ArrowLeftRight, permiso: 'transferencias.ver' },
            // módulo opcional: se enciende en Configuración → Empresa
            { label: 'Mezclas', href: '/mezclas', icon: FlaskConical, permiso: 'mezclas.ver', si: () => !!empresa.value?.mezclas_activo },
            { label: 'Series / IMEI', href: '/series', icon: ScanBarcode, permiso: 'series.ver', si: () => !!empresa.value?.series_activo },
        ],
    },
    {
        seccion: 'Compras',
        items: [
            { label: 'Compras', href: '/compras', icon: Truck, permiso: 'compras.ver' },
            // opción de la empresa: se enciende en Configuración → Empresa
            { label: 'Órdenes de compra', href: '/ordenes-compra', icon: ClipboardCheck, permiso: 'ordenes_compra.ver', si: () => !!empresa.value?.ordenes_compra_activo },
            { label: 'Proveedores', href: '/proveedores', icon: Building2, permiso: 'proveedores.ver' },
            { label: 'Cuentas por pagar', href: '/cuentas-por-pagar', icon: Banknote, permiso: 'cuentas_pagar.ver' },
        ],
    },
    {
        seccion: 'Caja',
        items: [
            { label: 'Caja', href: '/caja', icon: Wallet, permiso: 'caja.operar' },
        ],
    },
    {
        seccion: 'Clientes',
        items: [
            { label: 'Clientes', href: '/clientes', icon: Users, permiso: 'clientes.ver' },
        ],
    },
    {
        seccion: 'Reportes',
        items: [
            { label: 'Reportes', href: '/reportes', icon: ChartColumnBig, permiso: 'reportes.ver' },
        ],
    },
    {
        seccion: 'Configuración',
        items: [
            // desplegable: los datos de la empresa y lo que cuelga de ella
            {
                label: 'Empresa', icon: Settings, hijos: [
                    { label: 'Datos de la empresa', href: '/empresa', icon: Settings, exact: true, permiso: 'empresa.gestionar' },
                    { label: 'Facturación electrónica', href: '/empresa/facturacion-electronica', icon: FileKey, permiso: 'empresa.gestionar' },
                    { label: 'Cobros con QR', href: '/empresa/cobros-qr', icon: QrCode, permiso: 'empresa.gestionar' },
                    { label: 'Conexión con VentaBot', href: '/empresa/api', icon: Plug, permiso: 'empresa.gestionar' },
                    // adicional de pago: solo aparece si la plataforma activó un agente de IA para la empresa
                    { label: 'Asistente de IA', href: '/asistente', icon: Bot, exact: true, permiso: 'empresa.gestionar', si: () => !!empresa.value?.ia_habilitada },
                    { label: 'Consultar al asistente', href: '/asistente/consultas', icon: Sparkles, si: () => !!empresa.value?.ia_habilitada },
                    { label: 'Chats de la tienda', href: '/asistente/tienda', icon: MessageCircle, si: () => !!empresa.value?.ia_habilitada && !!empresa.value?.tienda_habilitada },
                    // adicional de pago: solo aparece si la plataforma lo activó para la empresa
                    { label: 'Tienda en línea', href: '/tienda-en-linea', icon: Globe, exact: true, permiso: 'empresa.gestionar', si: () => !!empresa.value?.tienda_habilitada },
                    { label: 'Libro de Reclamaciones', href: '/tienda-en-linea/reclamaciones', icon: BookOpen, permiso: 'empresa.gestionar', si: () => !!empresa.value?.tienda_habilitada },
                    { label: 'Sucursales', href: '/sucursales', icon: Store, permiso: 'sucursales.gestionar' },
                    { label: 'Usuarios', href: '/usuarios', icon: UserCog, permiso: 'usuarios.gestionar' },
                    { label: 'Suscripción', href: '/suscripcion', icon: CreditCard, permiso: 'empresa.gestionar' },
                ],
            },
            { label: 'Auditoría', href: '/auditoria', icon: ScrollText, permiso: 'auditoria.ver' },
        ],
    },
]

const menuPlataforma = [
    {
        seccion: 'Plataforma',
        items: [
            { label: 'Empresas', href: '/admin/empresas', icon: Building2 },
            { label: 'Planes', href: '/admin/planes', icon: CreditCard },
            { label: 'Portada', href: '/admin/portada', icon: MessageCircle },
            { label: 'Unidades de medida', href: '/admin/unidades', icon: Ruler },
            { label: 'Rubros', href: '/admin/rubros', icon: Tags },
            { label: 'Agentes de IA', href: '/admin/ia/agentes', icon: Bot },
            { label: 'Proveedores de IA', href: '/admin/ia/proveedores', icon: BrainCircuit },
            { label: 'Consultas DNI / RUC', href: '/admin/consultas', icon: IdCard },
            { label: 'Firma PSE', href: '/admin/firma-pse', icon: FileSignature },
            { label: 'Invitaciones', href: '/admin/invitaciones', icon: MailPlus },
            { label: 'Errores del cliente', href: '/admin/errores', icon: Bug },
            { label: 'Mi cuenta', href: '/admin/cuenta', icon: UserCog },
        ],
    },
]

// cada item se muestra solo si el usuario tiene su permiso (sin permiso = visible para todos)
const { puede } = usePermisos()
const visible = (item) => (!item.permiso || puede(item.permiso)) && (!item.si || item.si())
const menu = computed(() => (esPlataforma.value ? menuPlataforma : menuBase)
    .map((grupo) => ({
        ...grupo,
        items: grupo.items
            .map((item) => (item.hijos ? { ...item, hijos: item.hijos.filter(visible) } : item))
            .filter((item) => (item.hijos ? item.hijos.length > 0 : visible(item))),
    }))
    .filter((grupo) => grupo.items.length))

// desplegables: abiertos a mano, o solos cuando una de sus páginas está activa
const desplegados = ref({})
const desplegado = (item) => desplegados.value[item.label] ?? item.hijos.some(esActivo)
const alternarDesplegable = (item) => (desplegados.value[item.label] = !desplegado(item))

// al cargar, el menú baja hasta la página activa (si no, con el desplegable abierto quedaba fuera de vista)
onMounted(() => nextTick(() => document.querySelector('aside nav a.font-semibold')?.scrollIntoView({ block: 'nearest' })))

// modo oscuro: agrega .dark en <html>, persiste en localStorage y respeta la preferencia del sistema
const esOscuro = useDark()
const alternarTema = useToggle(esOscuro)

// colapsado (solo iconos) en escritorio, persistido entre sesiones
const colapsado = useStorage('sidebar-colapsado', false)
// abierto en móvil (off-canvas)
const abiertoMovil = ref(false)

const menuUsuarioAbierto = ref(false)
const menuUsuarioRef = ref(null)
onClickOutside(menuUsuarioRef, () => (menuUsuarioAbierto.value = false))

// ---- sucursal actual (selector de la barra superior) ----
// Una sola noción para todo el sistema: lo que dice el selector es lo que muestran el dashboard,
// los reportes, las listas y las pantallas de trabajo. El POS vende en la sucursal de la caja abierta.
const sucursalesAccesibles = computed(() => usuario.value?.sucursales_accesibles ?? [])
const puedeVerTodas = computed(() => usuario.value?.puede_ver_todas ?? false)
const sucursalConsultaId = computed(() => usuario.value?.sucursal_consulta_id ?? null)
const etiquetaSelector = computed(() => usuario.value?.sucursal_etiqueta ?? 'Sucursal')
const cajaAbierta = computed(() => usuario.value?.caja_abierta ?? null)
// la empresa tiene más de una sucursal activa: se muestra el selector aunque el usuario solo entre a una
const multisucursal = computed(() => !!empresa.value?.multisucursal)
const mostrarSelector = computed(() => multisucursal.value && !esPlataforma.value)
const puedeCambiarSucursal = computed(() => sucursalesAccesibles.value.length > 1)
// tiene la caja abierta en una sucursal distinta a la que está consultando: se le avisa
const cajaEnOtraSucursal = computed(() => !!cajaAbierta.value && sucursalConsultaId.value !== cajaAbierta.value.sucursal_id)

// ---- empresa activa: sus cuentas en otras empresas (solo sale si tiene más de una) ----
// color del menú y la barra superior elegido por la empresa (con vista previa mientras se elige en Datos de la empresa)
const menuColor = computed(() => (esPlataforma.value ? null : estiloMenu(previaColorMenu.value !== undefined ? previaColorMenu.value : empresa.value?.color_menu)))
// la empresa puede pintar los dos, solo el menú izquierdo o solo la barra de arriba
const zonaMenu = computed(() => previaZonaMenu.value ?? empresa.value?.color_menu_zona ?? 'ambos')
const colorLateral = computed(() => (zonaMenu.value !== 'superior' ? menuColor.value : null))
const colorSuperior = computed(() => (zonaMenu.value !== 'lateral' ? menuColor.value : null))
const logoDe = (color) => (color ? { blanco: color.textoBlanco, azul: !color.textoBlanco } : {})
const empresasVinculadas = computed(() => usuario.value?.empresas_vinculadas ?? [])
// invitaciones de otras empresas sin responder: punto rojo en el avatar y contador en "Mis empresas"
const invitacionesEmpresa = computed(() => usuario.value?.invitaciones_empresa ?? 0)
const selectorEmpresaAbierto = ref(false)
const selectorEmpresaRef = ref(null)
const cambiandoEmpresa = ref(false)
onClickOutside(selectorEmpresaRef, () => (selectorEmpresaAbierto.value = false))

function cambiarEmpresa(usuarioId) {
    if (cambiandoEmpresa.value) return
    cambiandoEmpresa.value = true
    // el servidor responde con una carga completa de la página: nada de la empresa anterior queda en pantalla
    router.post(`/mis-empresas/${usuarioId}/entrar`, {}, {
        onFinish: () => {
            cambiandoEmpresa.value = false
            selectorEmpresaAbierto.value = false
        },
    })
}

const selectorAbierto = ref(false)
const selectorRef = ref(null)
onClickOutside(selectorRef, () => (selectorAbierto.value = false))

function cambiarSucursal(id) {
    selectorAbierto.value = false
    if (id === sucursalConsultaId.value) return
    // la pantalla se vuelve a montar con la nueva sucursal: un formulario abierto (compra, mezcla,
    // transferencia) no puede quedarse con la sucursal y el stock de la anterior
    router.post('/sucursal-activa', { sucursal_id: id }, { preserveScroll: true, preserveState: false })
}
function abrirSelector() {
    if (puedeCambiarSucursal.value) selectorAbierto.value = !selectorAbierto.value
}

// ---- notificaciones (campanita) ----
const ICONOS_NOTIFICACION = {
    chats_tienda: MessageCircle,
    stock_bajo: Boxes,
    lotes_por_vencer: CalendarClock,
    por_cobrar: HandCoins,
    por_pagar: Banknote,
    pedidos_atrasados: CalendarClock,
    pedidos_hoy: ClipboardList,
    pedidos_manana: ClipboardList,
}

const notificaciones = ref({ items: [], total: 0 })
// clientes de la tienda esperando respuesta (sale del mismo aviso de la campanita)
const chatsSinLeer = computed(() => notificaciones.value.items.find((i) => i.clave === 'chats_tienda')?.cantidad ?? 0)
const notiAbierto = ref(false)
const notiRef = ref(null)
onClickOutside(notiRef, () => (notiAbierto.value = false))

// cuántos chats de la tienda esperaban la última vez: si suben, suena un aviso
let chatsVistos = null
const { pitido } = useSonido()

async function cargarNotificaciones() {
    try {
        const r = await fetch('/notificaciones', { headers: { Accept: 'application/json' } })
        if (!r.ok) return
        notificaciones.value = await r.json()
        const chats = notificaciones.value.items.find((i) => i.clave === 'chats_tienda')?.cantidad ?? 0
        if (chatsVistos !== null && chats > chatsVistos) {
            pitido('ok')
            setTimeout(() => pitido('ok'), 180)
        }
        chatsVistos = chats
    } catch {
        // sin red no pasa nada: la campanita simplemente no marca alertas
    }
}

// con el asistente de la tienda activo, la campanita se revisa sola cada medio minuto
let vigilanteChats = null
onBeforeUnmount(() => clearInterval(vigilanteChats))

function alternarNotificaciones() {
    notiAbierto.value = !notiAbierto.value
    if (notiAbierto.value) cargarNotificaciones()
}

onMounted(() => {
    if (usuario.value && !esPlataforma.value) {
        cargarNotificaciones()
        if (empresa.value?.ia_habilitada && empresa.value?.tienda_habilitada) {
            vigilanteChats = setInterval(() => { if (!document.hidden) cargarNotificaciones() }, 30000)
        }
    }
})

// ---- recorrido guiado de bienvenida (globos que señalan cada parte de la pantalla) ----
// Se abre solo la primera vez que el usuario entra; después se repite desde el menú de usuario.
// Los pasos apuntan a elementos del layout: si el usuario no tiene ese módulo, el paso se salta.
const primerNombre = computed(() => (usuario.value?.nombre_completo ?? '').trim().split(/\s+/)[0] ?? '')
const pasosRecorrido = computed(() => [
    {
        titulo: primerNombre.value ? `¡Bienvenido, ${primerNombre.value}!` : '¡Bienvenido!',
        texto: 'En menos de un minuto te mostramos dónde está lo principal para que empieces a vender hoy.',
    },
    {
        objetivo: '[data-recorrido="/productos"]', zona: 'menu',
        titulo: 'Empieza por tus productos',
        texto: 'Registra lo que vendes con su precio y su stock. Puedes crearlos uno por uno o cargarlos todos desde un Excel.',
    },
    {
        objetivo: '[data-recorrido="/caja"]', zona: 'menu',
        titulo: 'Abre tu caja',
        texto: 'Antes de vender, abre la caja con el efectivo con el que empiezas el día. Al cerrarla verás cuánto debería haber.',
    },
    {
        objetivo: '[data-recorrido="/pos"]', zona: 'menu',
        titulo: 'Aquí vendes',
        texto: 'Busca o escanea el producto, elige cómo te pagan y cobra. El comprobante sale al instante.',
    },
    {
        objetivo: '[data-recorrido="/comprobantes"]', zona: 'menu',
        titulo: 'Tus ventas',
        texto: 'Todo lo que vendes queda aquí: puedes volver a imprimir un comprobante, descargarlo o anularlo.',
    },
    {
        objetivo: '[data-recorrido="/reportes"]', zona: 'menu',
        titulo: 'Cómo va tu negocio',
        texto: 'Cuánto vendiste, cuánto ganaste y qué productos se mueven más, por día o por mes.',
    },
    {
        objetivo: '[data-recorrido="/empresa"]', zona: 'menu',
        titulo: 'Los datos de tu negocio',
        texto: 'Sube tu logo y activa las boletas y facturas electrónicas. Mientras tanto puedes vender con notas de venta.',
    },
    {
        objetivo: '[data-recorrido="notificaciones"]', zona: 'barra',
        titulo: 'Avisos',
        texto: 'La campanita te avisa cuando un producto se está acabando, está por vencer o tienes cuentas pendientes.',
    },
    {
        objetivo: '[data-recorrido="soporte"]', zona: 'menu',
        titulo: '¿Necesitas ayuda?',
        texto: 'Escríbenos por WhatsApp con este botón y te ayudamos. Y puedes repetir este recorrido cuando quieras desde el menú con tu nombre, arriba a la derecha.',
    },
])

const recorridoAbierto = ref(false)
// true = se abrió solo (primera vez): al cerrarlo se guarda que ya lo vio
let recorridoAutomatico = false

function abrirRecorrido(automatico = false) {
    menuUsuarioAbierto.value = false
    recorridoAutomatico = automatico
    recorridoAbierto.value = true
}

// en el celular el menú lateral está escondido: se abre para los pasos que lo señalan y se cierra para el resto
async function prepararPasoRecorrido(paso) {
    if (window.matchMedia('(min-width: 1024px)').matches) return
    const abrir = paso?.zona === 'menu'
    if (abiertoMovil.value === abrir) return
    abiertoMovil.value = abrir
    await new Promise((listo) => setTimeout(listo, 240)) // lo que dura la animación del menú
}

function cerrarRecorrido() {
    recorridoAbierto.value = false
    abiertoMovil.value = false
    if (recorridoAutomatico) {
        router.post('/recorrido-visto', {}, { preserveScroll: true, preserveState: true })
    }
    recorridoAutomatico = false
}

onMounted(() => {
    // en una sesión de soporte ("entrar como") no se le gasta el recorrido al cliente
    if (usuario.value?.recorrido_pendiente && !esPlataforma.value && !impersonacion.value) {
        setTimeout(() => abrirRecorrido(true), 500)
    }
})

function esActivo(item) {
    const url = page.url
    return item.exact ? url === item.href : url.startsWith(item.href)
}

// ---- aviso de suscripcion (prueba por vencer, plan por vencer o en gracia) ----
const suscripcion = computed(() => usuario.value?.suscripcion ?? null)

// 'YYYY-MM-DD' se interpreta como fecha local (new Date('YYYY-MM-DD') seria UTC y podria restar un dia)
function fechaLarga(iso) {
    if (!iso) return ''
    const [a, m, d] = iso.split('-').map(Number)
    return new Date(a, m - 1, d).toLocaleDateString('es-PE', { day: '2-digit', month: 'long' })
}

// 'YYYY-MM-DD HH:MM:SS' (hora de Lima) -> "la 1:00 a. m. del 1 de diciembre"; a medianoche,
// "que termine el 30 de noviembre" ("las 12:00 a. m. del 1 de diciembre" se presta a confusión)
function limiteGracia(fechaHora) {
    if (!fechaHora) return 'que termine el periodo de gracia'
    const [f, h] = String(fechaHora).split(' ')
    const [a, m, d] = f.split('-').map(Number)
    const [hh, mm] = (h ?? '00:00').split(':').map(Number)
    const momento = new Date(a, m - 1, d, hh, mm)
    if (hh === 0 && mm === 0) {
        momento.setDate(momento.getDate() - 1)
        return `que termine el ${momento.toLocaleDateString('es-PE', { day: 'numeric', month: 'long' })}`
    }
    const hora = momento.toLocaleTimeString('es-PE', { hour: 'numeric', minute: '2-digit' })
    const dia = momento.toLocaleDateString('es-PE', { day: 'numeric', month: 'long' })
    return `${hora.startsWith('1:') ? 'la' : 'las'} ${hora} del ${dia}`
}

const avisoSuscripcion = computed(() => {
    if (esPlataforma.value) return null
    const s = suscripcion.value
    if (!s) return null
    const dias = s.dias_restantes ?? 0
    if (s.estado === 'en_gracia') {
        return {
            tono: 'rojo',
            texto: `Tu plan venció el ${fechaLarga(s.fecha_fin)}. Renuévalo antes de ${limiteGracia(s.gracia_hasta)} para no perder el acceso.`,
            enlace: 'Renovar',
        }
    }
    if (s.es_prueba && s.vigente) {
        return {
            tono: dias <= 3 ? 'fuerte' : 'suave',
            texto: dias <= 0
                ? 'Tu prueba vence hoy.'
                : `Prueba gratuita: te ${dias === 1 ? 'queda 1 día' : `quedan ${dias} días`}.`,
            enlace: 'Ver planes',
        }
    }
    // el plan pagado se avisa recién 2 días antes de vencer (antes eran 7: muy pronto, molestaba)
    if (!s.es_prueba && s.vigente && dias <= 2) {
        return {
            tono: 'suave',
            texto: `Tu plan${s.plan ? ` ${s.plan}` : ''} vence el ${fechaLarga(s.fecha_fin)}.`,
            enlace: 'Renovar',
        }
    }
    return null
})

const CLASES_AVISO = {
    suave: 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-500/20 dark:bg-amber-500/10 dark:text-amber-300',
    fuerte: 'border-amber-300 bg-amber-100 text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/20 dark:text-amber-200',
    rojo: 'border-red-200 bg-red-50 text-red-800 dark:border-red-500/20 dark:bg-red-500/10 dark:text-red-300',
}

// ---- aviso de correo por confirmar (gracia de 3 dias) ----
const avisoCorreo = computed(() => {
    const u = usuario.value
    if (!u || u.correo_verificado || u.dias_para_verificar === null || u.dias_para_verificar === undefined) return null
    const dias = u.dias_para_verificar
    return {
        texto: `Confirma tu correo: te enviamos un enlace a tu bandeja. ${dias <= 0 ? 'Hoy es el último día.' : `Te quedan ${dias} días.`}`,
    }
})

const reenviandoCorreo = ref(false)
function reenviarCorreo() {
    reenviandoCorreo.value = true
    router.post('/verificar-correo/reenviar', {}, {
        preserveScroll: true,
        onFinish: () => { reenviandoCorreo.value = false },
    })
}

// toast para mensajes flash (exito o error)
const toast = ref(null) // { mensaje, tipo: 'exito' | 'error' }
let toastTimer = null
watch(
    () => page.props,
    (props) => {
        const exito = props.flash?.success
        const error = props.flash?.error
        if (!exito && !error) return
        toast.value = exito ? { mensaje: exito, tipo: 'exito' } : { mensaje: error, tipo: 'error' }
        clearTimeout(toastTimer)
        toastTimer = setTimeout(() => (toast.value = null), 4000)
    },
    { immediate: true },
)

function avisar(mensaje, tipo = 'error') {
    toast.value = { mensaje, tipo }
    clearTimeout(toastTimer)
    toastTimer = setTimeout(() => (toast.value = null), 4000)
}

// cámara sobre el logo: cambia el logo de la empresa sin entrar a Configuración
const puedeCambiarLogo = computed(() => !esPlataforma.value && !!empresa.value && puede('empresa.gestionar'))
const inputLogo = ref(null)
const subiendoLogo = ref(false)
function cambiarLogo(evento) {
    const archivo = evento.target.files?.[0]
    evento.target.value = ''
    if (!archivo) return
    if (!['image/jpeg', 'image/png', 'image/webp'].includes(archivo.type)) return avisar('Formatos permitidos: JPG, PNG o WEBP.')
    if (archivo.size > 2 * 1024 * 1024) return avisar('El logo no debe pesar más de 2 MB.')
    subiendoLogo.value = true
    router.post('/empresa/logo', { logo: archivo }, {
        forceFormData: true,
        preserveScroll: true,
        preserveState: true,
        onError: (e) => avisar(e.logo || 'No se pudo cambiar el logo.'),
        onFinish: () => (subiendoLogo.value = false),
    })
}
</script>

<template>
    <Head v-if="titulo" :title="titulo" />
    <div class="min-h-screen bg-stone-100 text-neutral-900 dark:bg-neutral-950 dark:text-neutral-100">
        <!-- Overlay móvil -->
        <div v-if="abiertoMovil" class="fixed inset-0 z-30 bg-neutral-950/60 lg:hidden" @click="abiertoMovil = false" />

        <!-- Sidebar -->
        <aside
            class="fixed inset-y-0 left-0 z-40 flex flex-col border-r border-[#E2E8F0] bg-white transition-all duration-200 lg:translate-x-0 dark:border-neutral-800 dark:bg-neutral-900"
            :style="colorLateral?.variables" data-menu-lateral
            :class="[
                colorLateral ? 'menu-color' : '',
                colapsado ? 'lg:w-[4.5rem]' : 'lg:w-64',
                abiertoMovil ? 'w-64 translate-x-0' : 'w-64 -translate-x-full',
            ]">
            <!-- Logo y nombre de la empresa -->
            <div class="flex h-16 shrink-0 items-center gap-3 px-4">
                <div class="relative shrink-0">
                    <div class="grid size-10 place-items-center overflow-hidden rounded-full" :class="empresa?.logo_url && !esPlataforma
                        ? 'border-2 border-[#00B1C3] bg-white p-0.5'
                        : 'bg-[#4F46E5] font-bold text-white dark:bg-emerald-500 dark:text-white'"
                        :title="colapsado && !abiertoMovil ? nombreEmpresa : undefined">
                        <img v-if="empresa?.logo_url && !esPlataforma" :src="empresa.logo_url" :alt="nombreEmpresa"
                            class="size-full rounded-full object-contain" />
                        <template v-else>{{ inicialEmpresa }}</template>
                    </div>
                    <template v-if="puedeCambiarLogo">
                        <button type="button" :disabled="subiendoLogo"
                            class="absolute -right-1 -bottom-1 grid size-5 place-items-center rounded-full bg-[#00B1C3] text-white shadow ring-2 ring-white transition hover:scale-110 hover:bg-[#0099a8] disabled:cursor-wait dark:ring-[#171717]"
                            :title="empresa?.logo_url ? 'Cambiar logo' : 'Subir logo'"
                            :aria-label="empresa?.logo_url ? 'Cambiar logo de la empresa' : 'Subir logo de la empresa'"
                            @click="inputLogo?.click()">
                            <LoaderCircle v-if="subiendoLogo" class="size-3 animate-spin" />
                            <Camera v-else class="size-3" />
                        </button>
                        <input ref="inputLogo" type="file" accept="image/png,image/jpeg,image/webp" class="hidden" @change="cambiarLogo" />
                    </template>
                </div>
                <div v-if="!colapsado || abiertoMovil" class="min-w-0">
                    <span class="block truncate text-lg leading-tight font-semibold tracking-tight">
                        {{ nombreEmpresa }}
                    </span>
                    <span v-if="esPlataforma" class="mc-suave block text-[11px] text-[#64748B] dark:text-neutral-400">Panel de la plataforma</span>
                    <span v-else
                        class="mc-suave flex items-center gap-1 text-[11px] text-[#64748B] dark:text-neutral-400"
                        :title="cajaAbierta ? `${cajaAbierta.caja_nombre} abierta en ${cajaAbierta.sucursal_nombre}` : etiquetaSelector"
                        data-sucursal-badge>
                        <MapPin class="mc-texto size-3 shrink-0 text-[#4F46E5] dark:text-emerald-400" />
                        <span class="truncate">
                            {{ etiquetaSelector }}<template v-if="cajaAbierta && !cajaEnOtraSucursal"> · {{ cajaAbierta.caja_nombre }}</template>
                        </span>
                    </span>
                    <span v-if="!esPlataforma && cajaEnOtraSucursal"
                        class="mc-texto flex items-center gap-1 text-[11px] text-amber-700 dark:text-amber-400"
                        title="Tu caja está abierta en otra sucursal: el POS vende ahí">
                        <span class="size-1.5 shrink-0 rounded-full bg-amber-500" />
                        <span class="truncate">{{ cajaAbierta.caja_nombre }} abierta en {{ cajaAbierta.sucursal_nombre }}</span>
                    </span>
                </div>
                <button
                    class="mc-item ml-auto rounded-lg p-1.5 text-[#64748B] hover:bg-[#F1F5F9] hover:text-[#0F172A] lg:hidden dark:hover:bg-neutral-800 dark:hover:text-neutral-200"
                    @click="abiertoMovil = false">
                    <X class="size-5" />
                </button>
            </div>

            <!-- Empresa activa: pasar a otra empresa de la misma persona sin cerrar sesión -->
            <div v-if="empresasVinculadas.length && !esPlataforma" ref="selectorEmpresaRef" class="relative shrink-0 px-3 pt-1 pb-2" data-empresa-activa>
                <p v-if="!colapsado || abiertoMovil" class="mc-suave px-1 pb-1 text-[11px] font-medium text-[#64748B] dark:text-neutral-400">Empresa activa</p>
                <button type="button"
                    class="mc-boton mc-boton-texto flex h-10 w-full items-center gap-2 rounded-xl border border-[#E2E8F0] bg-white text-sm font-medium transition-colors hover:border-[#CBD5E1] dark:border-neutral-800 dark:bg-neutral-900 dark:hover:border-neutral-700"
                    :class="colapsado && !abiertoMovil ? 'justify-center' : 'px-3'"
                    :title="colapsado && !abiertoMovil ? `Empresa activa: ${nombreEmpresa}. Cambiar de empresa` : 'Cambiar de empresa'"
                    :aria-expanded="selectorEmpresaAbierto" data-selector-empresa
                    @click="selectorEmpresaAbierto = !selectorEmpresaAbierto">
                    <LoaderCircle v-if="cambiandoEmpresa" class="mc-texto size-4 shrink-0 animate-spin text-[#4F46E5] dark:text-emerald-400" />
                    <Building2 v-else class="mc-texto size-4 shrink-0 text-[#4F46E5] dark:text-emerald-400" />
                    <template v-if="!colapsado || abiertoMovil">
                        <span class="truncate">{{ nombreEmpresa }}</span>
                        <ChevronDown class="mc-suave ml-auto size-4 shrink-0 text-[#64748B]" />
                    </template>
                </button>

                <div v-if="selectorEmpresaAbierto"
                    class="mc-pop absolute left-3 z-50 mt-1 w-60 overflow-hidden rounded-2xl border border-[#E2E8F0] bg-white py-1 shadow-lg shadow-slate-900/10 dark:border-neutral-800 dark:bg-neutral-900 dark:shadow-black/40"
                    data-selector-empresa-lista>
                    <p class="px-4 pt-2.5 pb-1.5 text-[11px] font-semibold tracking-wider text-[#64748B] uppercase dark:text-neutral-500">Tus empresas</p>
                    <div class="flex items-center justify-between gap-2 px-4 py-2 text-sm font-medium">
                        <span class="truncate">{{ nombreEmpresa }}</span>
                        <CheckCircle2 class="size-4 shrink-0 text-[#4F46E5] dark:text-emerald-400" />
                    </div>
                    <button v-for="e in empresasVinculadas" :key="e.usuario_id" type="button" :disabled="cambiandoEmpresa"
                        class="flex w-full items-center gap-2 px-4 py-2 text-left text-sm hover:bg-[#F1F5F9] disabled:opacity-60 dark:hover:bg-neutral-800"
                        data-empresa-opcion @click="cambiarEmpresa(e.usuario_id)">
                        <span class="truncate">{{ e.empresa }}</span>
                    </button>
                    <Link href="/mis-empresas"
                        class="mt-1 flex items-center gap-2 border-t border-[#E2E8F0] px-4 py-2.5 text-sm font-medium text-[#4F46E5] hover:bg-[#F1F5F9] dark:border-neutral-800 dark:text-emerald-400 dark:hover:bg-neutral-800"
                        @click="selectorEmpresaAbierto = false">
                        <Building2 class="size-4" />
                        Gestionar empresas
                    </Link>
                </div>
            </div>

            <!-- Navegación -->
            <nav class="nav-scroll flex-1 space-y-3 overflow-y-auto px-3 py-3">
                <div v-for="grupo in menu" :key="grupo.seccion">
                    <p v-if="!colapsado || abiertoMovil"
                        class="mc-suave mb-1 px-2.5 text-[10px] font-semibold tracking-wider text-[#64748B] uppercase dark:text-neutral-500">
                        {{ grupo.seccion }}
                    </p>
                    <ul class="space-y-0.5">
                        <li v-for="item in grupo.items" :key="item.href ?? item.label">
                            <!-- desplegable: con el menú angosto, sus páginas van como íconos sueltos -->
                            <template v-if="item.hijos">
                                <template v-if="colapsado && !abiertoMovil">
                                    <Link v-for="hijo in item.hijos" :key="hijo.href" :href="hijo.href" :data-recorrido="hijo.href"
                                        class="mc-item group mb-0.5 flex items-center gap-2.5 rounded-lg px-2.5 py-1.5 text-sm font-medium transition-colors"
                                        :class="esActivo(hijo)
                                            ? 'mc-activo bg-[#EEF2FF] font-semibold text-[#4338CA] dark:bg-emerald-500 dark:text-white'
                                            : 'text-[#64748B] hover:bg-[#F1F5F9] hover:text-[#0F172A] dark:text-neutral-400 dark:hover:bg-neutral-800 dark:hover:text-neutral-100'"
                                        :title="hijo.label">
                                        <component :is="hijo.icon" class="size-4.5 shrink-0" :class="esActivo(hijo) ? 'text-[#4338CA] dark:text-white' : ''" />
                                    </Link>
                                </template>
                                <template v-else>
                                    <button type="button" :data-desplegable="item.label" :data-recorrido="item.hijos[0]?.href" :aria-expanded="desplegado(item)"
                                        class="mc-item flex w-full items-center gap-2.5 rounded-lg px-2.5 py-1.5 text-sm font-medium transition-colors"
                                        :class="item.hijos.some(esActivo)
                                            ? 'mc-padre-activo text-[#4338CA] dark:text-emerald-400'
                                            : 'text-[#64748B] hover:bg-[#F1F5F9] hover:text-[#0F172A] dark:text-neutral-400 dark:hover:bg-neutral-800 dark:hover:text-neutral-100'"
                                        @click="alternarDesplegable(item)">
                                        <component :is="item.icon" class="size-4.5 shrink-0" />
                                        <span class="flex-1 truncate text-left">{{ item.label }}</span>
                                        <ChevronDown class="size-4 shrink-0 transition-transform" :class="desplegado(item) ? 'rotate-180' : ''" />
                                    </button>
                                    <ul v-show="desplegado(item)" class="mc-borde mt-0.5 ml-4 space-y-0.5 border-l border-[#E2E8F0] pl-2 dark:border-neutral-800">
                                        <li v-for="hijo in item.hijos" :key="hijo.href">
                                            <Link :href="hijo.href" :data-recorrido="hijo.href"
                                                class="mc-item flex items-center gap-2.5 rounded-lg px-2.5 py-1.5 text-sm font-medium transition-colors"
                                                :class="esActivo(hijo)
                                                    ? 'mc-activo bg-[#EEF2FF] font-semibold text-[#4338CA] dark:bg-emerald-500 dark:text-white'
                                                    : 'text-[#64748B] hover:bg-[#F1F5F9] hover:text-[#0F172A] dark:text-neutral-400 dark:hover:bg-neutral-800 dark:hover:text-neutral-100'"
                                                @click="abiertoMovil = false">
                                                <component :is="hijo.icon" class="size-4 shrink-0" :class="esActivo(hijo) ? 'text-[#4338CA] dark:text-white' : ''" />
                                                <span class="truncate">{{ hijo.label }}</span>
                                            </Link>
                                        </li>
                                    </ul>
                                </template>
                            </template>
                            <Link v-else :href="item.href" :data-recorrido="item.href"
                                class="mc-item group flex items-center gap-2.5 rounded-lg px-2.5 py-1.5 text-sm font-medium transition-colors"
                                :class="esActivo(item)
                                        ? 'mc-activo bg-[#EEF2FF] font-semibold text-[#4338CA] dark:bg-emerald-500 dark:text-white'
                                        : 'text-[#64748B] hover:bg-[#F1F5F9] hover:text-[#0F172A] dark:text-neutral-400 dark:hover:bg-neutral-800 dark:hover:text-neutral-100'
                                    " :title="colapsado && !abiertoMovil ? item.label : undefined"
                                @click="abiertoMovil = false">
                                <component :is="item.icon" class="size-4.5 shrink-0"
                                    :class="esActivo(item) ? 'text-[#4338CA] dark:text-white' : ''" />
                                <span v-if="!colapsado || abiertoMovil" class="truncate">{{ item.label }}</span>
                            </Link>
                        </li>
                    </ul>
                </div>
            </nav>

            <!-- la marca al pie del menú cuando no entra en la barra de arriba (laptop chica, tablet y celular) -->
            <div class="mc-borde flex shrink-0 justify-center border-t border-[#E2E8F0] px-3 py-3 xl:hidden dark:border-neutral-800" data-marca-menu>
                <LogoInkaPos v-if="!colapsado || abiertoMovil" v-bind="logoDe(colorLateral)" class="h-7 w-auto" />
                <LogoInkaPos v-else solo-simbolo v-bind="logoDe(colorLateral)" class="size-7" />
            </div>

            <!-- Soporte de inkaPos por WhatsApp -->
            <div v-if="!esPlataforma && enlaceSoporte" class="mc-borde shrink-0 border-t border-[#E2E8F0] px-3 py-2.5 dark:border-neutral-800">
                <a :href="enlaceSoporte" target="_blank" rel="noopener noreferrer" data-recorrido="soporte" data-soporte
                    class="group flex items-center gap-2.5 rounded-xl bg-[#25D366] text-white shadow-md shadow-[#25D366]/30 transition hover:bg-[#1eb957] hover:shadow-lg hover:shadow-[#25D366]/40"
                    :class="colapsado && !abiertoMovil ? 'justify-center p-2.5' : 'px-3 py-2'"
                    :title="colapsado && !abiertoMovil ? `Soporte por WhatsApp: ${numeroSoporte}` : undefined">
                    <span class="relative shrink-0">
                        <svg viewBox="0 0 24 24" fill="currentColor" class="size-5" aria-hidden="true"><path d="M17.47 14.38c-.3-.15-1.75-.86-2.02-.96-.27-.1-.47-.15-.67.15-.2.3-.77.96-.94 1.16-.17.2-.35.22-.64.07-.3-.15-1.25-.46-2.38-1.47-.88-.79-1.47-1.76-1.65-2.06-.17-.3-.02-.46.13-.6.13-.14.3-.35.45-.52.15-.17.2-.3.3-.5.1-.2.05-.37-.03-.52-.07-.15-.67-1.6-.92-2.2-.24-.58-.49-.5-.67-.5h-.57c-.2 0-.52.07-.8.37-.27.3-1.04 1.02-1.04 2.48s1.07 2.88 1.21 3.08c.15.2 2.1 3.2 5.08 4.49.71.31 1.26.49 1.7.63.71.23 1.36.2 1.87.12.57-.09 1.75-.72 2-1.41.25-.7.25-1.29.17-1.41-.07-.13-.27-.2-.57-.35M12.05 21.79h-.01a9.87 9.87 0 0 1-5.03-1.38l-.36-.21-3.74.98 1-3.65-.24-.37a9.86 9.86 0 0 1-1.51-5.26c0-5.45 4.44-9.88 9.89-9.88a9.82 9.82 0 0 1 6.99 2.9 9.82 9.82 0 0 1 2.89 6.99c0 5.45-4.44 9.88-9.88 9.88m8.41-18.3A11.81 11.81 0 0 0 12.05 0C5.5 0 .16 5.34.16 11.9c0 2.1.55 4.14 1.59 5.95L.06 24l6.3-1.65a11.88 11.88 0 0 0 5.68 1.45h.01c6.55 0 11.89-5.34 11.89-11.9a11.82 11.82 0 0 0-3.48-8.41"/></svg>
                        <span class="absolute -top-0.5 -right-0.5 flex size-2"><span class="absolute inline-flex size-full animate-ping rounded-full bg-white opacity-75" /><span class="relative inline-flex size-2 rounded-full bg-white" /></span>
                    </span>
                    <span v-if="!colapsado || abiertoMovil" class="min-w-0 leading-tight">
                        <span class="block text-sm font-bold">Soporte</span>
                        <span class="block text-[11px] font-medium text-white/85 tabular-nums">{{ numeroSoporte }}</span>
                    </span>
                </a>
            </div>

        </aside>

        <!-- Contenido -->
        <div class="flex min-h-screen min-w-0 flex-col transition-all duration-200"
            :class="colapsado ? 'lg:pl-[4.5rem]' : 'lg:pl-64'">
            <!-- Franja de soporte: el superadmin está dentro de una empresa -->
            <div v-if="impersonacion"
                class="sticky top-0 z-30 flex min-h-10 flex-wrap items-center justify-center gap-x-3 gap-y-1 bg-indigo-700 px-4 py-1.5 text-sm text-white dark:bg-indigo-600">
                <ShieldCheck class="size-4 shrink-0" />
                <span>
                    Estás viendo <strong>{{ impersonacion.empresa }}</strong> como <strong>{{ impersonacion.usuario }}</strong>
                    <span class="text-indigo-200">· soporte de {{ impersonacion.superadmin }}</span>
                </span>
                <button type="button" :disabled="volviendo"
                    class="inline-flex h-7 items-center gap-1.5 rounded-lg bg-white/15 px-3 text-xs font-semibold hover:bg-white/25 disabled:opacity-60"
                    @click="volverPlataforma">
                    <Undo2 class="size-3.5" />
                    Volver a la plataforma
                </button>
            </div>

            <!-- Barra superior -->
            <header
                class="sticky z-20 flex h-16 items-center gap-3 border-b border-[#E2E8F0] bg-white px-4 backdrop-blur-md sm:px-6 dark:border-transparent dark:bg-[#171717]"
                :style="colorSuperior?.variables" data-barra-superior
                :class="[impersonacion ? 'top-10' : 'top-0', colorSuperior ? 'menu-color' : '']">
                <button
                    class="mc-boton grid size-10 place-items-center rounded-xl border border-[#E2E8F0] bg-white text-[#64748B] hover:text-[#0F172A] lg:hidden dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-400 dark:hover:text-neutral-100"
                    @click="abiertoMovil = true">
                    <Menu class="size-5" />
                </button>

                <!-- Colapsar / expandir el menú lateral (solo escritorio) -->
                <button
                    class="mc-item -ml-2 hidden size-9 place-items-center rounded-lg text-[#64748B] hover:bg-[#F1F5F9] hover:text-[#0F172A] lg:grid dark:text-neutral-400 dark:hover:bg-neutral-800 dark:hover:text-neutral-100"
                    :title="colapsado ? 'Expandir menú' : 'Colapsar menú'"
                    :aria-label="colapsado ? 'Expandir menú' : 'Colapsar menú'"
                    @click="colapsado = !colapsado">
                    <PanelLeftOpen v-if="colapsado" class="size-5" />
                    <PanelLeftClose v-else class="size-5" />
                </button>

                <h1 class="truncate text-xl font-semibold tracking-tight">{{ titulo }}</h1>

                <div class="ml-auto flex items-center gap-2">
                    <!-- la marca: en la barra solo donde hay ancho; en pantallas más chicas va al pie del menú lateral -->
                    <LogoInkaPos v-bind="logoDe(colorSuperior)" class="mr-2 hidden h-8 w-auto shrink-0 xl:block" data-marca />
                    <!-- Estado de facturación electrónica -->
                    <component
                        :is="puede('empresa.gestionar') ? Link : 'span'"
                        v-if="empresa?.facturacion_electronica && !esPlataforma"
                        :href="puede('empresa.gestionar') ? '/empresa/facturacion-electronica' : undefined"
                        class="hidden h-10 items-center gap-1.5 rounded-xl px-3 text-xs font-bold tracking-wide uppercase sm:flex"
                        :class="empresa.entorno_sunat === 'produccion'
                            ? 'bg-[#10B981] text-white'
                            : 'mc-aviso bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300'"
                        :title="empresa.entorno_sunat === 'produccion'
                            ? 'Facturación electrónica activa (SUNAT real)'
                            : 'Facturación electrónica en entorno de pruebas'"
                    >
                        <Zap class="size-3.5" />
                        {{ empresa.entorno_sunat === 'produccion' ? 'SUNAT' : 'SUNAT · Beta' }}
                    </component>

                    <!-- Selector de sucursal -->
                    <div v-if="mostrarSelector" ref="selectorRef" class="relative">
                        <button
                            class="flex h-10 items-center gap-2 rounded-xl border bg-white px-3 text-sm font-medium transition-colors dark:bg-neutral-900"
                            :class="[
                                cajaEnOtraSucursal
                                    ? 'mc-aviso border-amber-300 text-amber-800 dark:border-amber-500/40 dark:text-amber-300'
                                    : 'mc-boton border-[#E2E8F0] text-[#64748B] dark:border-neutral-800 dark:text-neutral-300',
                                puedeCambiarSucursal ? 'hover:border-[#CBD5E1] hover:text-[#0F172A] dark:hover:border-neutral-700 dark:hover:text-neutral-100' : 'cursor-default',
                            ]"
                            :title="puedeCambiarSucursal ? 'Cambiar la sucursal que estás viendo' : 'Solo tienes acceso a esta sucursal'"
                            :aria-expanded="selectorAbierto"
                            data-selector-sucursal
                            @click="abrirSelector">
                            <Store class="size-4 shrink-0" :class="cajaEnOtraSucursal ? 'mc-aviso-icono text-amber-600 dark:text-amber-400' : 'mc-texto text-[#4F46E5] dark:text-emerald-400'" />
                            <span class="hidden max-w-44 truncate sm:block">{{ etiquetaSelector }}</span>
                            <ChevronDown v-if="puedeCambiarSucursal" class="hidden size-4 shrink-0 sm:block" />
                        </button>

                        <div v-if="selectorAbierto"
                            class="mc-pop absolute right-0 mt-2 w-64 overflow-hidden rounded-2xl border border-[#E2E8F0] bg-white py-1 shadow-lg shadow-slate-900/5 dark:border-neutral-800 dark:bg-neutral-900 dark:shadow-black/30"
                            data-selector-sucursal-lista>
                            <p
                                class="px-4 pt-2.5 pb-1.5 text-[11px] font-semibold tracking-wider text-[#64748B] uppercase dark:text-neutral-500">
                                Viendo datos de
                            </p>
                            <button
                                class="flex w-full items-center justify-between px-4 py-2 text-sm hover:bg-[#F1F5F9] dark:hover:bg-neutral-800"
                                @click="cambiarSucursal(null)">
                                {{ puedeVerTodas ? 'Todas las sucursales' : 'Todas mis sucursales' }}
                                <CheckCircle2 v-if="!sucursalConsultaId"
                                    class="size-4 text-[#4F46E5] dark:text-emerald-400" />
                            </button>
                            <button v-for="s in sucursalesAccesibles" :key="s.id"
                                class="flex w-full items-center justify-between gap-2 px-4 py-2 text-sm hover:bg-[#F1F5F9] dark:hover:bg-neutral-800"
                                @click="cambiarSucursal(s.id)">
                                <span class="truncate">{{ s.nombre }}</span>
                                <span v-if="cajaAbierta?.sucursal_id === s.id" class="ml-auto shrink-0 text-[11px] text-[#94A3B8] dark:text-neutral-500">tu caja</span>
                                <CheckCircle2 v-if="sucursalConsultaId === s.id"
                                    class="size-4 shrink-0 text-[#4F46E5] dark:text-emerald-400" />
                            </button>
                            <p v-if="cajaEnOtraSucursal"
                                class="mx-2 mt-1 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:bg-amber-500/10 dark:text-amber-300">
                                Tienes {{ cajaAbierta.caja_nombre }} abierta en {{ cajaAbierta.sucursal_nombre }}: el POS vende ahí. Aquí solo cambias lo que consultas.
                            </p>
                            <p v-else class="mx-2 mt-1 rounded-lg bg-[#F8FAFC] px-3 py-2 text-xs text-[#64748B] dark:bg-neutral-950/60 dark:text-neutral-400">
                                Dashboard, reportes, listas, stock y compras muestran esta sucursal.
                            </p>
                        </div>
                    </div>

                    <button
                        class="mc-boton grid size-10 place-items-center rounded-xl border border-[#E2E8F0] bg-white text-[#64748B] transition-colors hover:text-[#0F172A] dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-400 dark:hover:text-neutral-100"
                        :title="esOscuro ? 'Cambiar a modo claro' : 'Cambiar a modo oscuro'" @click="alternarTema()">
                        <Sun v-if="esOscuro" class="size-5" />
                        <Moon v-else class="size-5" />
                    </button>
                    <!-- chats de la tienda: solo si el asistente atiende en la tienda en línea -->
                    <Link v-if="!esPlataforma && empresa?.chatbot_tienda && puede('pos.vender')" href="/asistente/tienda"
                        class="mc-boton relative grid size-10 place-items-center rounded-xl border border-[#E2E8F0] bg-white text-[#64748B] transition-colors hover:text-[#0F172A] dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-400 dark:hover:text-neutral-100"
                        title="Chats de la tienda" aria-label="Chats de la tienda" data-chats-tienda>
                        <MessageCircle class="size-5" />
                        <span v-if="chatsSinLeer > 0"
                            class="absolute -top-1 -right-1 grid h-4.5 min-w-4.5 place-items-center rounded-full bg-red-600 px-1 text-[10px] font-bold text-white">
                            {{ chatsSinLeer > 99 ? '99+' : chatsSinLeer }}
                        </span>
                    </Link>
                    <div v-if="!esPlataforma" ref="notiRef" class="relative">
                        <button
                            class="mc-boton relative grid size-10 place-items-center rounded-xl border border-[#E2E8F0] bg-white text-[#64748B] transition-colors hover:text-[#0F172A] dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-400 dark:hover:text-neutral-100"
                            title="Notificaciones" data-recorrido="notificaciones" @click="alternarNotificaciones">
                            <Bell class="size-5" />
                            <span v-if="notificaciones.total > 0"
                                class="absolute -top-1 -right-1 grid h-4.5 min-w-4.5 place-items-center rounded-full bg-red-600 px-1 text-[10px] font-bold text-white">
                                {{ notificaciones.total > 99 ? '99+' : notificaciones.total }}
                            </span>
                        </button>

                        <div v-if="notiAbierto"
                            class="mc-pop absolute right-0 mt-2 w-80 overflow-hidden rounded-2xl border border-[#E2E8F0] bg-white py-1 shadow-lg shadow-slate-900/5 dark:border-neutral-800 dark:bg-neutral-900 dark:shadow-black/30">
                            <p
                                class="border-b border-stone-100 px-4 py-2.5 text-sm font-semibold tracking-tight dark:border-neutral-800">
                                Notificaciones
                            </p>
                            <div v-if="!notificaciones.items.length"
                                class="px-4 py-8 text-center text-sm text-[#64748B] dark:text-neutral-400">
                                <CheckCircle2 class="mx-auto mb-2 size-7 text-[#10B981]" />
                                Todo en orden, sin pendientes.
                            </div>
                            <Link v-for="item in notificaciones.items" :key="item.clave" :href="item.url"
                                class="flex items-start gap-3 px-4 py-3 transition-colors hover:bg-[#F1F5F9] dark:hover:bg-neutral-800"
                                @click="notiAbierto = false">
                                <div
                                    class="grid size-9 shrink-0 place-items-center rounded-xl"
                                    :class="item.clave === 'pedidos_atrasados'
                                        ? 'bg-red-100 text-red-600 dark:bg-red-950/60 dark:text-red-400'
                                        : 'bg-amber-100 text-amber-600 dark:bg-amber-950/60 dark:text-amber-400'">
                                    <component :is="ICONOS_NOTIFICACION[item.clave] ?? Bell" class="size-4.5" />
                                </div>
                                <div class="min-w-0">
                                    <p class="text-sm font-medium">{{ item.titulo }}</p>
                                    <p class="text-xs text-[#64748B] dark:text-neutral-400">{{ item.detalle }}</p>
                                </div>
                            </Link>
                        </div>
                    </div>

                    <!-- Menú de usuario -->
                    <div ref="menuUsuarioRef" class="relative">
                        <button
                            class="mc-boton mc-boton-texto flex h-10 items-center gap-2 rounded-xl border border-[#E2E8F0] bg-white p-1 transition-colors hover:border-[#CBD5E1] sm:pr-3 dark:border-neutral-800 dark:bg-neutral-900 dark:hover:border-neutral-700"
                            @click="menuUsuarioAbierto = !menuUsuarioAbierto">
                            <div
                                class="mc-avatar relative grid size-8 place-items-center rounded-full bg-[#4F46E5] text-sm font-bold text-white">
                                {{ (usuario?.nombre_completo ?? 'U').charAt(0).toUpperCase() }}
                                <span v-if="invitacionesEmpresa" class="absolute -top-0.5 -right-0.5 size-2.5 rounded-full bg-red-500 ring-2 ring-white dark:ring-neutral-900" data-invitaciones-punto />
                            </div>
                            <span class="hidden max-w-40 truncate text-sm font-medium sm:block">
                                {{ usuario?.nombre_completo ?? 'Usuario' }}
                            </span>
                            <ChevronDown class="mc-suave hidden size-4 text-[#64748B] sm:block" />
                        </button>

                        <div v-if="menuUsuarioAbierto"
                            class="mc-pop absolute right-0 mt-2 w-56 overflow-hidden rounded-2xl border border-[#E2E8F0] bg-white py-1 shadow-lg shadow-slate-900/5 dark:border-neutral-800 dark:bg-neutral-900 dark:shadow-black/30">
                            <div class="border-b border-stone-100 px-4 py-2.5 dark:border-neutral-800">
                                <p class="truncate text-sm font-medium">
                                    {{ usuario?.nombre_completo ?? 'Usuario' }}
                                </p>
                                <p class="truncate text-xs text-[#64748B] dark:text-neutral-400">{{ usuario?.email ??
                                    '' }}
                                </p>
                            </div>
                            <!-- vincular su cuenta de otra empresa (el soporte dentro de la cuenta no lo ve) -->
                            <Link v-if="!esPlataforma && !impersonacion" href="/mis-empresas"
                                class="flex w-full items-center gap-2 px-4 py-2 text-sm text-[#475569] hover:bg-[#F1F5F9] dark:text-neutral-300 dark:hover:bg-neutral-800"
                                data-mis-empresas @click="menuUsuarioAbierto = false">
                                <Building2 class="size-4" />
                                Mis empresas
                                <span v-if="invitacionesEmpresa" class="ml-auto rounded-full bg-red-500 px-1.5 text-[11px] font-bold text-white" data-invitaciones-aviso>{{ invitacionesEmpresa }}</span>
                            </Link>
                            <button v-if="!esPlataforma" type="button"
                                class="flex w-full items-center gap-2 px-4 py-2 text-sm text-[#475569] hover:bg-[#F1F5F9] dark:text-neutral-300 dark:hover:bg-neutral-800"
                                @click="abrirRecorrido()">
                                <Compass class="size-4" />
                                Ver recorrido guiado
                            </button>
                            <Link href="/logout" method="post" as="button"
                                class="flex w-full items-center gap-2 px-4 py-2 text-sm text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-950/40">
                                <LogOut class="size-4" />
                                Cerrar sesión
                            </Link>
                        </div>
                    </div>
                </div>
            </header>

            <!-- Página -->
            <main class="min-w-0 flex-1 p-4 sm:p-6">
                <!-- Aviso de suscripción -->
                <div v-if="avisoSuscripcion"
                    class="mb-4 flex flex-wrap items-center gap-x-3 gap-y-1 rounded-xl border px-4 py-2.5 text-sm"
                    :class="CLASES_AVISO[avisoSuscripcion.tono]">
                    <Sparkles v-if="avisoSuscripcion.tono === 'suave' && suscripcion?.es_prueba" class="size-4 shrink-0" />
                    <TriangleAlert v-else class="size-4 shrink-0" />
                    <span class="font-medium">{{ avisoSuscripcion.texto }}</span>
                    <Link v-if="!page.url.startsWith('/suscripcion')" href="/suscripcion"
                        class="ml-auto font-semibold underline underline-offset-2 hover:no-underline">
                        {{ avisoSuscripcion.enlace }}
                    </Link>
                </div>

                <!-- Aviso de correo por confirmar -->
                <div v-if="avisoCorreo"
                    class="mb-4 flex flex-wrap items-center gap-x-3 gap-y-1 rounded-xl border px-4 py-2.5 text-sm"
                    :class="CLASES_AVISO.suave">
                    <Mail class="size-4 shrink-0" />
                    <span class="font-medium">{{ avisoCorreo.texto }}</span>
                    <button type="button" :disabled="reenviandoCorreo"
                        class="ml-auto font-semibold underline underline-offset-2 hover:no-underline disabled:cursor-not-allowed disabled:opacity-60"
                        @click="reenviarCorreo">
                        {{ reenviandoCorreo ? 'Enviando...' : 'Reenviar' }}
                    </button>
                </div>
                <slot />
            </main>
        </div>

        <!-- Diálogo de confirmación global -->
        <DialogoConfirmacion />

        <!-- Recorrido guiado de bienvenida -->
        <RecorridoGuiado v-if="!esPlataforma" :abierto="recorridoAbierto" :pasos="pasosRecorrido"
            :preparar="prepararPasoRecorrido" texto-final="¡A vender!" @cerrar="cerrarRecorrido" />

        <!-- Toast de éxito (verde) o error (rojo): fondo lleno para que no pase desapercibido -->
        <Transition enter-active-class="transition duration-200" enter-from-class="translate-y-2 opacity-0"
            leave-active-class="transition duration-200" leave-to-class="translate-y-2 opacity-0">
            <div v-if="toast"
                class="fixed right-4 bottom-4 z-50 flex max-w-[calc(100vw-2rem)] items-center gap-2.5 rounded-xl py-3 pr-5 pl-4 text-white shadow-lg sm:max-w-md"
                :class="toast.tipo === 'exito' ? 'bg-emerald-600 shadow-emerald-900/20' : 'bg-red-600 shadow-red-900/20'"
                :role="toast.tipo === 'exito' ? 'status' : 'alert'"
                data-toast>
                <CheckCircle2 v-if="toast.tipo === 'exito'" class="size-5 shrink-0" />
                <XCircle v-else class="size-5 shrink-0" />
                <span class="text-sm font-medium">{{ toast.mensaje }}</span>
            </div>
        </Transition>
    </div>
</template>

<style scoped>
/*
 * Menú y barra superior con el color que eligió la empresa (.menu-color + variables --m-*, ver composables/colorMenu.js).
 * Vale igual en modo claro y oscuro; sin color elegido nada de esto se aplica. Los desplegables (.mc-pop) no cambian.
 */
.menu-color {
    background-color: var(--m-fondo) !important;
    border-color: var(--m-borde) !important;
    color: var(--m-texto);
}

.menu-color .mc-texto {
    color: var(--m-texto) !important;
}

.menu-color .mc-suave {
    color: var(--m-suave) !important;
}

.menu-color .mc-borde {
    border-color: var(--m-borde) !important;
}

.menu-color .mc-item {
    color: var(--m-suave) !important;
}

.menu-color .mc-item:hover {
    background-color: var(--m-hover) !important;
    color: var(--m-texto) !important;
}

.menu-color .mc-item.mc-padre-activo {
    color: var(--m-texto) !important;
}

.menu-color .mc-item.mc-activo,
.menu-color .mc-item.mc-activo:hover {
    background-color: var(--m-activo) !important;
    color: var(--m-texto) !important;
}

.menu-color .mc-item.mc-activo :deep(svg) {
    color: inherit !important;
}

.menu-color .mc-boton {
    background-color: var(--m-boton) !important;
    border-color: var(--m-borde) !important;
    color: var(--m-suave) !important;
}

.menu-color .mc-boton:hover,
.menu-color .mc-boton.mc-boton-texto {
    color: var(--m-texto) !important;
}

/* las etiquetas de aviso (SUNAT Beta, caja en otra sucursal) van siempre como en modo claro: sobre un color se leen igual */
.menu-color .mc-aviso {
    background-color: #fef3c7 !important;
    border-color: #fcd34d !important;
    color: #92400e !important;
}

.menu-color .mc-aviso-icono {
    color: #d97706 !important;
}

/* el círculo del usuario no se pierde sobre un color parecido al suyo */
.menu-color .mc-avatar {
    box-shadow: 0 0 0 2px var(--m-suave);
}

.menu-color .mc-pop {
    color: #0f172a;
}

:global(.dark .menu-color .mc-pop) {
    color: #f5f5f5;
}

/* scroll del menu lateral: invisible hasta pasar el cursor */
.nav-scroll {
    scrollbar-width: thin;
    scrollbar-color: transparent transparent;
}

.nav-scroll:hover {
    scrollbar-color: rgb(163 163 163 / 0.4) transparent;
}
</style>
