<?php

use App\Http\Controllers\Admin\AgenteIaController as AdminAgenteIaController;
use App\Http\Controllers\Admin\CuentaConsultaController as AdminCuentaConsultaController;
use App\Http\Controllers\Admin\CuentaController as AdminCuentaController;
use App\Http\Controllers\Admin\EmpresaController as AdminEmpresaController;
use App\Http\Controllers\Admin\ErrorClienteController as AdminErrorClienteController;
use App\Http\Controllers\Admin\FirmaPseController as AdminFirmaPseController;
use App\Http\Controllers\Admin\ImpersonacionController;
use App\Http\Controllers\Admin\InvitacionController as AdminInvitacionController;
use App\Http\Controllers\Admin\PlanController as AdminPlanController;
use App\Http\Controllers\Admin\PortadaController as AdminPortadaController;
use App\Http\Controllers\Admin\ProveedorIaController as AdminProveedorIaController;
use App\Http\Controllers\Admin\RubroController as AdminRubroController;
use App\Http\Controllers\Admin\UnidadMedidaController as AdminUnidadMedidaController;
use App\Http\Controllers\AsistenteConfigController;
use App\Http\Controllers\AsistenteController;
use App\Http\Controllers\AsistenteTiendaController;
use App\Http\Controllers\AuditoriaController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\InvitacionController;
use App\Http\Controllers\Auth\RecuperacionPasswordController;
use App\Http\Controllers\Auth\RegistroController;
use App\Http\Controllers\Auth\VerificacionCorreoController;
use App\Http\Controllers\CajaController;
use App\Http\Controllers\CajaMovimientosController;
use App\Http\Controllers\CatalogoController;
use App\Http\Controllers\CategoriaController;
use App\Http\Controllers\ChatsTiendaController;
use App\Http\Controllers\ClienteController;
use App\Http\Controllers\CobroQrController;
use App\Http\Controllers\CompraController;
use App\Http\Controllers\ComprobanteController;
use App\Http\Controllers\ConsultaComprobanteController;
use App\Http\Controllers\ConsultaController;
use App\Http\Controllers\CorreccionStockController;
use App\Http\Controllers\CotizacionController;
use App\Http\Controllers\CuentaPorCobrarController;
use App\Http\Controllers\CuentaPorPagarController;
use App\Http\Controllers\EmpresaController;
use App\Http\Controllers\ErrorClienteController;
use App\Http\Controllers\EtiquetaController;
use App\Http\Controllers\GuiaRemisionController;
use App\Http\Controllers\HistorialProductoController;
use App\Http\Controllers\ImportacionProductoController;
use App\Http\Controllers\InicioController;
use App\Http\Controllers\LandingController;
use App\Http\Controllers\MarcaController;
use App\Http\Controllers\MezclaController;
use App\Http\Controllers\MisEmpresasController;
use App\Http\Controllers\NotificacionController;
use App\Http\Controllers\OrdenCompraController;
use App\Http\Controllers\PedidoController;
use App\Http\Controllers\PosController;
use App\Http\Controllers\ProductoController;
use App\Http\Controllers\ProductoGrupoController;
use App\Http\Controllers\ProveedorController;
use App\Http\Controllers\ReclamacionController;
use App\Http\Controllers\RecorridoController;
use App\Http\Controllers\ReporteController;
use App\Http\Controllers\SerieController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\SucursalController;
use App\Http\Controllers\SuscripcionController;
use App\Http\Controllers\TiendaConfigController;
use App\Http\Controllers\TiendaController;
use App\Http\Controllers\TiendaDominioController;
use App\Http\Controllers\TokenApiController;
use App\Http\Controllers\TransferenciaController;
use App\Http\Controllers\UsuarioController;
use App\Http\Middleware\CabecerasTienda;
use App\Http\Middleware\ResolverTienda;
use App\Http\Middleware\Superadmin;
use App\Support\Tienda;
use Illuminate\Support\Facades\Route;

// ---- tienda en linea: {slug}.inkanet.pro ----
// Va primero porque comparte "/" con la app, y fuera del grupo web: es publica, sin sesion ni cookies
// (un buscador o un pico de visitas no abre sesiones ni toca nada del sistema).
if (Tienda::dominio()) {
    $rutasDeTienda = function () {
        Route::get('/', [TiendaController::class, 'inicio'])->name('inicio');
        Route::get('/categoria/{categoria}', [TiendaController::class, 'categoria'])->where('categoria', '[a-z0-9-]+')->name('categoria');
        Route::get('/catalogo', [TiendaController::class, 'catalogo'])->name('catalogo');
        // sugerencias del buscador mientras se escribe
        Route::get('/buscar', [TiendaController::class, 'buscar'])->name('buscar');
        Route::get('/catalogo/{ref}', [TiendaController::class, 'producto'])->where('ref', '[A-Za-z0-9_-]+')->name('producto');
        // enlaces de antes (/producto/urea-46-x-50-kg y /producto/P0006/urea-46-x-50-kg): se redirigen
        Route::get('/producto/{ref}/{nombre?}', [TiendaController::class, 'productoAntiguo'])->where('ref', '[A-Za-z0-9_-]+');
        // páginas que tenía la web anterior de una tienda y aquí no existen: 301 a la más parecida en vez de 404
        Route::get('/{retirada}', [TiendaController::class, 'paginaRetirada'])->where('retirada', 'combos|blog|calculadora|asistente');
        // diagnóstico de cultivos por foto con IA (adicional que activa la plataforma); cada análisis cuesta: 6 por minuto por IP
        Route::get('/diagnostico', [TiendaController::class, 'diagnostico'])->name('diagnostico');
        Route::post('/diagnostico', [TiendaController::class, 'diagnosticar'])->middleware('throttle:6,1,diagnostico')->name('diagnostico.analizar');
        Route::get('/combos/{combo}', [TiendaController::class, 'paginaRetirada'])->where('combo', '[A-Za-z0-9_-]+');
        // páginas de texto que escribe el dueño (existen solo si las llenó)
        foreach (TiendaController::PAGINAS as $ruta => $pagina) {
            Route::get("/{$ruta}", [TiendaController::class, 'pagina'])->defaults('pagina', $pagina)->name("pagina.{$pagina}");
        }
        // Libro de Reclamaciones virtual (obligatorio para vender en línea en Perú)
        Route::get('/libro-de-reclamaciones', [TiendaController::class, 'libroReclamaciones'])->name('reclamaciones');
        Route::post('/libro-de-reclamaciones', [TiendaController::class, 'registrarReclamacion'])->middleware('throttle:5,1,reclamaciones')->name('reclamaciones.registrar');
        Route::get('/sitemap.xml', [TiendaController::class, 'sitemap'])->name('sitemap');
        Route::get('/robots.txt', [TiendaController::class, 'robots'])->name('robots');
        // chatbot de la tienda (sin sesión; el límite por IP evita que un visitante consuma el tope de la empresa)
        Route::post('/asistente', [AsistenteTiendaController::class, 'enviar'])->middleware('throttle:12,1,bot-enviar')->name('asistente');
        Route::get('/asistente/mensajes', [AsistenteTiendaController::class, 'mensajes'])->middleware('throttle:60,1,bot-sondeo')->name('asistente.mensajes');
    };
    $middlewareDeTienda = [CabecerasTienda::class, 'throttle:180,1', ResolverTienda::class];

    Route::domain('{tienda}.'.Tienda::dominio())
        ->where(['tienda' => Tienda::patronDeRuta()])
        ->withoutMiddleware('web')
        ->middleware($middlewareDeTienda)
        ->name('tienda.')
        ->group($rutasDeTienda);

    // la misma tienda en su dominio propio (www.agrocampo.com): cualquier host que no sea nuestro
    if (Tienda::conDominiosPropios()) {
        Route::domain('{dominio}')
            ->where(['dominio' => Tienda::patronDeDominioPropio()])
            ->withoutMiddleware('web')
            ->middleware($middlewareDeTienda)
            ->name('tienda-dominio.')
            ->group($rutasDeTienda);
    }
}

// PDF de un comprobante para el cliente final (enlace firmado que se envia por WhatsApp)
Route::get('/c/{comprobante}', [ComprobanteController::class, 'publico'])
    ->middleware(['signed', 'throttle:30,1'])
    ->name('comprobantes.publico');

// consulta pública de comprobantes electrónicos: quien recibió una boleta o factura la busca con todos sus datos
// y descarga el PDF, el XML y el CDR (enlaces firmados de corta duración). Pocas consultas por minuto por IP
Route::get('/consulta', [ConsultaComprobanteController::class, 'ver'])->name('consulta.ver');
Route::post('/consulta', [ConsultaComprobanteController::class, 'buscar'])->middleware('throttle:10,1')->name('consulta.buscar');
Route::get('/consulta/{comprobante}/{archivo}', [ConsultaComprobanteController::class, 'archivo'])
    ->whereUuid('comprobante')->where('archivo', 'xml|cdr')
    ->middleware(['signed', 'throttle:30,1'])
    ->name('consulta.archivo');

// PDF de una cotizacion para el cliente final (enlace firmado que se envia por WhatsApp)
Route::get('/q/{cotizacion}', [CotizacionController::class, 'publico'])
    ->middleware(['signed', 'throttle:30,1'])
    ->name('cotizaciones.publico');

// PDF de una orden de compra o de servicio para el proveedor (enlace firmado que se envia por WhatsApp)
Route::get('/oc/{orden}', [OrdenCompraController::class, 'publico'])
    ->whereUuid('orden')
    ->middleware(['signed', 'throttle:30,1'])
    ->name('ordenes-compra.publico');

// pagina publica del producto (un usuario con sesion va directo a su dashboard)
Route::get('/', [LandingController::class, 'index'])->name('landing');

// consulta RUC en SUNAT: disponible tambien para invitados (la usa el registro)
Route::get('/consultas/ruc/{numero}', [ConsultaController::class, 'ruc'])
    ->where('numero', '\d{11}')
    ->middleware('throttle:20,1')
    ->name('consultas.ruc');

// consulta DNI en RENIEC: solo usuarios autenticados
Route::get('/consultas/dni/{numero}', [ConsultaController::class, 'dni'])
    ->where('numero', '\d{8}')
    ->middleware(['auth', 'throttle:20,1'])
    ->name('consultas.dni');

// autocompletado de ubigeos (catalogo local, sin API externa)
Route::get('/consultas/ubigeos', [ConsultaController::class, 'ubigeos'])
    ->middleware('auth')
    ->name('consultas.ubigeos');

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'create'])->name('login');
    Route::post('/login', [AuthController::class, 'store'])->middleware('throttle:login');
    Route::get('/registro', [RegistroController::class, 'create'])->name('registro');
    Route::post('/registro', [RegistroController::class, 'store'])->middleware('throttle:5,1');

    Route::get('/olvide-password', [RecuperacionPasswordController::class, 'solicitar'])->name('password.solicitar');
    Route::post('/olvide-password', [RecuperacionPasswordController::class, 'enviar'])->middleware('throttle:5,1');
    Route::get('/restablecer-password/{token}', [RecuperacionPasswordController::class, 'restablecer'])->name('password.restablecer');
    Route::post('/restablecer-password', [RecuperacionPasswordController::class, 'guardar'])->middleware('throttle:5,1');
});

// invitación a una empresa: quien no tiene cuenta la crea desde el enlace que le llegó por correo
Route::get('/invitacion/{token}', [InvitacionController::class, 'ver'])->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:30,1')->name('invitacion.ver');
Route::post('/invitacion/{token}', [InvitacionController::class, 'crear'])->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:10,1')->name('invitacion.crear');

// confirmacion del correo: el enlace firmado llega por correo (no exige sesion iniciada)
Route::get('/verificar-correo/{usuario}/{hash}', [VerificacionCorreoController::class, 'verificar'])
    ->middleware('throttle:10,1')
    ->name('verificacion.verificar');

// Cada ruta que muta datos lleva el permiso que exige (ver App\Support\Permisos).
Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'destroy'])->name('logout');

    Route::get('/verificar-correo', [VerificacionCorreoController::class, 'aviso'])->name('verificacion.aviso');
    Route::post('/verificar-correo/reenviar', [VerificacionCorreoController::class, 'reenviar'])->middleware('throttle:3,1')->name('verificacion.reenviar');

    Route::get('/dashboard', [InicioController::class, 'index'])->name('inicio');

    Route::post('/sucursal-activa', [SucursalController::class, 'cambiarActiva'])->name('sucursal.activa');
    Route::get('/notificaciones', [NotificacionController::class, 'index'])->middleware('flash.conservar')->name('notificaciones');
    // avisos del navegador: lo que falla antes de llegar al servidor
    Route::post('/errores-cliente', [ErrorClienteController::class, 'store'])->middleware('throttle:30,1')->name('errores-cliente');
    Route::post('/recorrido-visto', [RecorridoController::class, 'visto'])->name('recorrido.visto');

    // empresas vinculadas de la misma persona: se gestionan y se alterna aunque la suscripción de esta haya vencido
    Route::get('/mis-empresas', [MisEmpresasController::class, 'index'])->name('mis-empresas.index');
    Route::post('/mis-empresas', [MisEmpresasController::class, 'store'])->middleware('throttle:5,60')->name('mis-empresas.store');
    Route::post('/mis-empresas/invitaciones/{invitacion}/aceptar', [MisEmpresasController::class, 'aceptar'])->whereUuid('invitacion')->name('mis-empresas.aceptar');
    Route::delete('/mis-empresas/invitaciones/{invitacion}', [MisEmpresasController::class, 'rechazar'])->whereUuid('invitacion')->name('mis-empresas.rechazar');
    Route::delete('/mis-empresas/{usuario}', [MisEmpresasController::class, 'destroy'])->whereUuid('usuario')->name('mis-empresas.destroy');
    Route::post('/mis-empresas/{usuario}/entrar', [MisEmpresasController::class, 'cambiar'])->whereUuid('usuario')->middleware('throttle:30,1')->name('mis-empresas.cambiar');

    // el superadmin vuelve a la plataforma tras "entrar como" (accesible aunque la empresa este vencida o desactivada)
    Route::post('/volver-plataforma', [ImpersonacionController::class, 'salir'])->name('plataforma.volver');

    // accesible aunque la suscripcion haya vencido (ver SuscripcionVigente)
    Route::get('/suscripcion', [SuscripcionController::class, 'index'])->name('suscripcion.index');
    Route::get('/suscripcion/pagos/{pago}/recibo', [SuscripcionController::class, 'recibo'])->whereUuid('pago')->name('suscripcion.recibo');

    // ---- panel de la plataforma (superadmin) ----
    Route::prefix('admin')->name('admin.')->middleware(Superadmin::class)->group(function () {
        Route::get('/', fn () => redirect()->route('admin.empresas.index'));
        Route::get('/empresas', [AdminEmpresaController::class, 'index'])->name('empresas.index');
        Route::get('/empresas/{empresa}', [AdminEmpresaController::class, 'show'])->name('empresas.show');
        Route::post('/empresas/{empresa}/plan', [AdminEmpresaController::class, 'activarPlan'])->name('empresas.plan');
        Route::post('/empresas/{empresa}/extender', [AdminEmpresaController::class, 'extender'])->name('empresas.extender');
        Route::post('/empresas/{empresa}/vencimiento', [AdminEmpresaController::class, 'cambiarVencimiento'])->name('empresas.vencimiento');
        Route::put('/empresas/{empresa}/pagos/{pago}', [AdminEmpresaController::class, 'actualizarPago'])->whereUuid('pago')->name('empresas.pagos.actualizar');
        Route::get('/empresas/{empresa}/pagos/{pago}/recibo', [AdminEmpresaController::class, 'reciboPago'])->whereUuid('pago')->name('empresas.pagos.recibo');
        Route::post('/empresas/{empresa}/activo', [AdminEmpresaController::class, 'alternarActivo'])->name('empresas.activo');
        Route::post('/empresas/{empresa}/tienda', [AdminEmpresaController::class, 'alternarTienda'])->name('empresas.tienda');
        Route::post('/empresas/{empresa}/dominio', [AdminEmpresaController::class, 'alternarDominio'])->name('empresas.dominio');
        Route::post('/empresas/{empresa}/agentes/{agente}', [AdminEmpresaController::class, 'alternarAgente'])->name('empresas.agente');
        Route::post('/empresas/{empresa}/entrar', [ImpersonacionController::class, 'entrar'])->name('empresas.entrar');
        Route::get('/empresas/{empresa}/auditoria', [AuditoriaController::class, 'deEmpresa'])->name('empresas.auditoria');
        Route::get('/auditoria/{empresa}', [AuditoriaController::class, 'deEmpresa'])->name('auditoria');
        Route::get('/errores', [AdminErrorClienteController::class, 'index'])->name('errores');
        // invitaciones entre empresas: la plataforma puede aceptarlas en nombre del invitado
        Route::get('/invitaciones', [AdminInvitacionController::class, 'index'])->name('invitaciones.index');
        Route::post('/invitaciones/{invitacion}/aceptar', [AdminInvitacionController::class, 'aceptar'])->whereUuid('invitacion')->name('invitaciones.aceptar');
        Route::delete('/invitaciones/{invitacion}', [AdminInvitacionController::class, 'rechazar'])->whereUuid('invitacion')->name('invitaciones.rechazar');
        // inteligencia artificial: proveedores (claves, precios) y agentes por rubro
        Route::get('/ia/proveedores', [AdminProveedorIaController::class, 'index'])->name('ia.proveedores');
        Route::put('/ia/proveedores/{proveedor}', [AdminProveedorIaController::class, 'update'])->name('ia.proveedores.update');
        Route::post('/ia/proveedores/{proveedor}/probar', [AdminProveedorIaController::class, 'probar'])->middleware('throttle:20,1')->name('ia.proveedores.probar');
        Route::post('/ia/proveedores/{proveedor}/modelos', [AdminProveedorIaController::class, 'guardarModelo'])->name('ia.modelos.guardar');
        Route::delete('/ia/modelos/{modelo}', [AdminProveedorIaController::class, 'eliminarModelo'])->name('ia.modelos.eliminar');
        Route::get('/ia/agentes', [AdminAgenteIaController::class, 'index'])->name('ia.agentes');
        Route::post('/ia/agentes', [AdminAgenteIaController::class, 'store'])->name('ia.agentes.store');
        Route::put('/ia/agentes/{agente}', [AdminAgenteIaController::class, 'update'])->name('ia.agentes.update');
        Route::post('/ia/agentes/{agente}/activar-rubro', [AdminAgenteIaController::class, 'activarRubro'])->name('ia.agentes.rubro');
        Route::post('/ia/agentes/{agente}/probar', [AdminAgenteIaController::class, 'probar'])->middleware('throttle:20,1')->name('ia.agentes.probar');
        // consultas de DNI y RUC: las cuentas de la API que usan todos los negocios (cuál se usa y cuáles respaldan)
        Route::get('/consultas', [AdminCuentaConsultaController::class, 'index'])->name('consultas.index');
        Route::post('/consultas', [AdminCuentaConsultaController::class, 'store'])->name('consultas.store');
        Route::put('/consultas/{cuenta}', [AdminCuentaConsultaController::class, 'update'])->whereUuid('cuenta')->name('consultas.update');
        Route::post('/consultas/{cuenta}/usar', [AdminCuentaConsultaController::class, 'usar'])->whereUuid('cuenta')->name('consultas.usar');
        Route::post('/consultas/{cuenta}/probar', [AdminCuentaConsultaController::class, 'probar'])->whereUuid('cuenta')->middleware('throttle:20,1')->name('consultas.probar');
        Route::delete('/consultas/{cuenta}', [AdminCuentaConsultaController::class, 'destroy'])->whereUuid('cuenta')->name('consultas.destroy');
        // firma de comprobantes con PSE: la cuenta de la plataforma en el proveedor y, por empresa, alta, producción y modo de firma
        Route::get('/firma-pse', [AdminFirmaPseController::class, 'index'])->name('firma-pse.index');
        Route::put('/firma-pse/{proveedor}/token', [AdminFirmaPseController::class, 'guardarToken'])->name('firma-pse.token');
        Route::post('/firma-pse/{proveedor}/probar', [AdminFirmaPseController::class, 'probar'])->middleware('throttle:20,1')->name('firma-pse.probar');
        Route::post('/empresas/{empresa}/pse/registrar', [AdminFirmaPseController::class, 'registrar'])->middleware('throttle:20,1')->name('empresas.pse.registrar');
        Route::post('/empresas/{empresa}/pse/produccion', [AdminFirmaPseController::class, 'produccion'])->middleware('throttle:20,1')->name('empresas.pse.produccion');
        Route::post('/empresas/{empresa}/firma', [AdminFirmaPseController::class, 'modo'])->name('empresas.firma');
        // portada pública (landing): widget de chat que se pone sin tocar el código
        Route::get('/portada', [AdminPortadaController::class, 'index'])->name('portada.index');
        Route::put('/portada/chat', [AdminPortadaController::class, 'guardarChat'])->name('portada.chat');
        Route::delete('/portada/chat', [AdminPortadaController::class, 'quitarChat'])->name('portada.chat.quitar');
        Route::get('/planes', [AdminPlanController::class, 'index'])->name('planes.index');
        Route::post('/planes', [AdminPlanController::class, 'store'])->name('planes.store');
        Route::put('/planes/{plan}', [AdminPlanController::class, 'update'])->whereUuid('plan')->name('planes.update');
        // horas de gracia tras el vencimiento de un plan (para todas las empresas)
        Route::put('/planes/gracia', [AdminPlanController::class, 'gracia'])->name('planes.gracia');
        Route::get('/unidades', [AdminUnidadMedidaController::class, 'index'])->name('unidades.index');
        Route::post('/unidades', [AdminUnidadMedidaController::class, 'store'])->name('unidades.store');
        Route::put('/unidades/{unidad}', [AdminUnidadMedidaController::class, 'update'])->name('unidades.update');
        Route::get('/rubros', [AdminRubroController::class, 'index'])->name('rubros.index');
        Route::post('/rubros', [AdminRubroController::class, 'store'])->name('rubros.store');
        Route::put('/rubros/{rubro}', [AdminRubroController::class, 'update'])->name('rubros.update');
        Route::get('/cuenta', [AdminCuentaController::class, 'index'])->name('cuenta');
        Route::post('/cuenta/migrar', [AdminCuentaController::class, 'migrar'])->middleware('throttle:5,1')->name('cuenta.migrar');
    });

    // ---- configuracion (solo admin) ----
    Route::middleware('can:empresa.gestionar')->group(function () {
        Route::get('/tienda-en-linea', [TiendaConfigController::class, 'edit'])->name('tienda-config.edit');
        Route::put('/tienda-en-linea', [TiendaConfigController::class, 'update'])->name('tienda-config.update');
        Route::post('/tienda-en-linea/vista-previa', [TiendaConfigController::class, 'vistaPrevia'])->middleware('throttle:20,1')->name('tienda-config.vista-previa');
        Route::patch('/tienda-en-linea/productos/{producto}', [TiendaConfigController::class, 'producto'])->name('tienda-config.producto');
        // borrador de la descripción redactado con IA (desde un enlace o desde el nombre); no guarda nada
        Route::post('/tienda-en-linea/productos/{producto}/descripcion-ia', [TiendaConfigController::class, 'descripcionIa'])->middleware('throttle:10,1')->name('tienda-config.descripcion-ia');
        Route::patch('/tienda-en-linea/destacados', [TiendaConfigController::class, 'destacados'])->name('tienda-config.destacados');
        Route::get('/tienda-en-linea/reclamaciones', [ReclamacionController::class, 'index'])->name('reclamaciones.index');
        Route::post('/tienda-en-linea/reclamaciones/{reclamacion}/responder', [ReclamacionController::class, 'responder'])->name('reclamaciones.responder');
        Route::patch('/tienda-en-linea/categorias/orden', [TiendaConfigController::class, 'ordenarCategorias'])->name('tienda-config.categorias.orden');
        Route::post('/tienda-en-linea/categorias/{categoria}/imagen', [TiendaConfigController::class, 'imagenCategoria'])->name('tienda-config.categorias.imagen');
        Route::delete('/tienda-en-linea/categorias/{categoria}/imagen', [TiendaConfigController::class, 'quitarImagenCategoria'])->name('tienda-config.categorias.imagen.quitar');
        // dominio propio de la tienda
        Route::post('/tienda-en-linea/dominio', [TiendaDominioController::class, 'guardar'])->middleware('throttle:10,1')->name('tienda-dominio.guardar');
        Route::post('/tienda-en-linea/dominio/verificar', [TiendaDominioController::class, 'verificar'])->middleware('throttle:10,1')->name('tienda-dominio.verificar');
        Route::delete('/tienda-en-linea/dominio', [TiendaDominioController::class, 'quitar'])->name('tienda-dominio.quitar');
        Route::get('/empresa', [EmpresaController::class, 'edit'])->name('empresa.edit');
        Route::put('/empresa', [EmpresaController::class, 'update'])->name('empresa.update');
        Route::post('/empresa/logo', [EmpresaController::class, 'logo'])->middleware('throttle:10,1')->name('empresa.logo');
        // comprobante de ejemplo con el diseño que se está eligiendo (HTML para la pantalla, PDF con ?pdf=1)
        Route::get('/empresa/comprobante-previa', [EmpresaController::class, 'previaComprobante'])->middleware('throttle:120,1')->name('empresa.comprobante-previa');
        // facturación electrónica: credenciales SUNAT y el interruptor, en su propia pantalla
        Route::get('/empresa/facturacion-electronica', [EmpresaController::class, 'facturacion'])->name('empresa.facturacion.edit');
        Route::put('/empresa/facturacion-electronica', [EmpresaController::class, 'guardarFacturacion'])->name('empresa.facturacion.update');
        Route::post('/empresa/facturacion', [EmpresaController::class, 'alternarFacturacion'])->name('empresa.facturacion');
        // QR de cobro (Yape, Plin) que el POS muestra al cliente
        Route::get('/empresa/cobros-qr', [CobroQrController::class, 'edit'])->name('cobros-qr.edit');
        // asistente de IA: cómo se presenta el chatbot en la tienda, uso y accesos
        Route::get('/asistente', [AsistenteConfigController::class, 'edit'])->name('asistente.config');
        Route::put('/asistente', [AsistenteConfigController::class, 'update'])->name('asistente.config.update');
        Route::post('/empresa/cobros-qr', [CobroQrController::class, 'guardar'])->name('cobros-qr.guardar');
        // conexión con VentaBot: token de la API de solo lectura del catálogo (routes/api.php)
        Route::get('/empresa/api', [TokenApiController::class, 'edit'])->name('empresa.api.edit');
        Route::post('/empresa/api/token', [TokenApiController::class, 'generar'])->middleware('throttle:10,1')->name('empresa.api.generar');
        Route::delete('/empresa/api/token', [TokenApiController::class, 'revocar'])->name('empresa.api.revocar');
    });

    Route::get('/auditoria', [AuditoriaController::class, 'index'])->middleware('can:auditoria.ver')->name('auditoria.index');

    Route::middleware('can:reportes.ver')->group(function () {
        Route::get('/reportes', [ReporteController::class, 'index'])->name('reportes.index');
        Route::get('/reportes/exportar', [ReporteController::class, 'exportar'])->name('reportes.exportar');
        // los productos de una venta (el ojito de los reportes de ventas)
        Route::get('/reportes/venta/{comprobante}', [ReporteController::class, 'venta'])->whereUuid('comprobante')->name('reportes.venta');
    });

    Route::middleware('can:usuarios.gestionar')->group(function () {
        Route::get('/usuarios', [UsuarioController::class, 'index'])->name('usuarios.index');
        Route::post('/usuarios', [UsuarioController::class, 'store'])->name('usuarios.store');
        Route::put('/usuarios/{usuario}', [UsuarioController::class, 'update'])->name('usuarios.update');
        Route::delete('/usuarios/{usuario}', [UsuarioController::class, 'destroy'])->name('usuarios.destroy');
        // acceso para alguien que ya usa inkaPos en otra empresa: se le invita por correo
        Route::post('/usuarios-invitaciones', [UsuarioController::class, 'invitar'])->middleware('throttle:20,1')->name('usuarios.invitar');
        Route::delete('/usuarios-invitaciones/{invitacion}', [UsuarioController::class, 'cancelarInvitacion'])->whereUuid('invitacion')->name('usuarios.invitaciones.cancelar');
    });

    Route::middleware('can:sucursales.gestionar')->group(function () {
        Route::get('/sucursales', [SucursalController::class, 'index'])->name('sucursales.index');
        Route::post('/sucursales', [SucursalController::class, 'store'])->name('sucursales.store');
        Route::put('/sucursales/{sucursal}', [SucursalController::class, 'update'])->name('sucursales.update');
        Route::post('/sucursales/{sucursal}/cajas', [SucursalController::class, 'guardarCaja'])->name('sucursales.cajas');
        Route::post('/sucursales/{sucursal}/series', [SucursalController::class, 'guardarSerie'])->name('sucursales.series');
        Route::delete('/sucursales/{sucursal}/series/{serie}', [SucursalController::class, 'eliminarSerie'])->name('sucursales.series.eliminar');
    });

    // ---- productos y catalogos ----
    Route::get('/productos', [ProductoController::class, 'index'])->middleware('can:productos.ver')->name('productos.index');
    Route::get('/productos/exportar', [ProductoController::class, 'exportar'])->middleware('can:productos.ver')->name('productos.exportar');
    Route::get('/productos/{producto}/historial', HistorialProductoController::class)->middleware('can:productos.ver')->name('productos.historial');
    // corregir stock y costo de un producto mal registrado (mismo ajuste de Stock, en un solo paso)
    Route::get('/productos/{producto}/correccion-stock', [CorreccionStockController::class, 'mostrar'])->middleware(['can:stock.ajustar', 'can:stock.costos'])->name('productos.correccion-stock');
    Route::post('/productos/{producto}/correccion-stock', [CorreccionStockController::class, 'guardar'])->middleware(['can:stock.ajustar', 'can:stock.costos'])->name('productos.correccion-stock.guardar');
    Route::post('/productos', [ProductoController::class, 'store'])->middleware('can:productos.gestionar')->name('productos.store');
    // etiquetas con codigo de barras (ticketera o impresora de etiquetas)
    Route::get('/productos/etiquetas', [EtiquetaController::class, 'index'])->middleware('can:productos.ver')->name('productos.etiquetas');
    Route::post('/productos/codigos-barras/generar', [EtiquetaController::class, 'generar'])->middleware(['can:productos.gestionar', 'throttle:120,1'])->name('productos.codigos.generar');
    Route::post('/productos/codigos-barras/asignar', [EtiquetaController::class, 'asignar'])->middleware('can:productos.gestionar')->name('productos.codigos.asignar');
    Route::middleware('can:productos.gestionar')->group(function () {
        Route::get('/productos/importar/plantilla', [ImportacionProductoController::class, 'plantilla'])->name('productos.importar.plantilla');
        Route::post('/productos/importar/previsualizar', [ImportacionProductoController::class, 'previsualizar'])->middleware('throttle:20,1')->name('productos.importar.previsualizar');
        Route::post('/productos/importar', [ImportacionProductoController::class, 'importar'])->name('productos.importar');
    });
    Route::put('/productos/{producto}', [ProductoController::class, 'update'])->middleware('can:productos.gestionar')->name('productos.update');
    Route::delete('/productos/{producto}', [ProductoController::class, 'destroy'])->middleware('can:productos.eliminar')->name('productos.destroy');
    // modelos con variantes: talla, color... (módulo opcional: Configuración → Empresa). Cada variante es un producto normal
    Route::middleware(['variantes.activas', 'can:productos.gestionar'])->group(function () {
        Route::get('/productos/modelos/crear', [ProductoGrupoController::class, 'crear'])->name('productos.modelos.crear');
        Route::post('/productos/modelos', [ProductoGrupoController::class, 'store'])->name('productos.modelos.store');
        Route::get('/productos/modelos/{grupo}/editar', [ProductoGrupoController::class, 'editar'])->name('productos.modelos.editar');
        Route::put('/productos/modelos/{grupo}', [ProductoGrupoController::class, 'update'])->name('productos.modelos.update');
        // eliminar el modelo elimina sus productos: pide el mismo permiso que eliminar un producto
        Route::delete('/productos/modelos/{grupo}', [ProductoGrupoController::class, 'destroy'])->middleware('can:productos.eliminar')->name('productos.modelos.destroy');
    });

    Route::get('/catalogos', [CatalogoController::class, 'index'])->middleware('can:productos.ver')->name('catalogos.index');
    Route::middleware('can:catalogos.gestionar')->group(function () {
        Route::post('/categorias', [CategoriaController::class, 'store'])->name('categorias.store');
        Route::put('/categorias/{categoria}', [CategoriaController::class, 'update'])->name('categorias.update');
        Route::delete('/categorias/{categoria}', [CategoriaController::class, 'destroy'])->name('categorias.destroy');
        Route::post('/marcas', [MarcaController::class, 'store'])->name('marcas.store');
        Route::put('/marcas/{marca}', [MarcaController::class, 'update'])->name('marcas.update');
        Route::delete('/marcas/{marca}', [MarcaController::class, 'destroy'])->name('marcas.destroy');
    });

    // ---- POS y caja ----
    Route::middleware('can:pos.vender')->group(function () {
        Route::get('/pos', [PosController::class, 'index'])->name('pos.index');

        // asistente de IA (adicional: solo si la plataforma activó un agente para la empresa)
        Route::get('/asistente/consultas', [AsistenteController::class, 'index'])->name('asistente.consultas');
        Route::post('/asistente/mensajes', [AsistenteController::class, 'enviar'])->middleware('throttle:30,1,asistente-enviar')->name('asistente.enviar');
        Route::delete('/asistente/conversaciones/{conversacion}', [AsistenteController::class, 'eliminar'])->name('asistente.eliminar');
        // chats que dejan los clientes en la tienda: leerlos, tomar la conversación y responder
        Route::get('/asistente/tienda', [ChatsTiendaController::class, 'index'])->name('asistente.tienda');
        Route::get('/asistente/tienda/{conversacion}/mensajes', [ChatsTiendaController::class, 'mensajes'])->name('asistente.tienda.mensajes');
        Route::post('/asistente/tienda/{conversacion}/tomar', [ChatsTiendaController::class, 'tomar'])->name('asistente.tienda.tomar');
        Route::post('/asistente/tienda/{conversacion}/devolver', [ChatsTiendaController::class, 'devolver'])->name('asistente.tienda.devolver');
        Route::post('/asistente/tienda/{conversacion}/responder', [ChatsTiendaController::class, 'responder'])->middleware('throttle:60,1,chats-responder')->name('asistente.tienda.responder');
        Route::delete('/asistente/tienda/{conversacion}', [ChatsTiendaController::class, 'eliminar'])->name('asistente.tienda.eliminar');
        Route::get('/pos/clientes', [PosController::class, 'clientes'])->name('pos.clientes');
        Route::post('/pos/clientes', [PosController::class, 'crearCliente'])->middleware('can:clientes.gestionar')->name('pos.clientes.crear');
        Route::post('/pos/ventas', [PosController::class, 'vender'])->name('pos.vender');
        // unidades con serie / IMEI: las disponibles de un producto en la sucursal de la caja, o la unidad de un número escaneado
        Route::get('/pos/series', [PosController::class, 'series'])->name('pos.series');
    });
    // últimas compras (stock.costos) y ventas (comprobantes.ver) de un producto; la ruta del POS se mantiene por compatibilidad
    Route::get('/pos/productos/{producto}/historial', HistorialProductoController::class)->middleware('can:stock.costos')->name('pos.historial');

    Route::middleware('can:caja.operar')->group(function () {
        Route::get('/caja', [CajaController::class, 'index'])->name('caja.index');
        Route::get('/caja/historial', [CajaController::class, 'historial'])->name('caja.historial');
        Route::post('/caja/abrir', [CajaController::class, 'abrir'])->name('caja.abrir');
        Route::post('/caja/movimientos', [CajaController::class, 'movimiento'])->name('caja.movimiento');
        Route::delete('/caja/movimientos/{movimiento}', [CajaController::class, 'eliminarMovimiento'])->whereUuid('movimiento')->name('caja.movimiento.eliminar');
        Route::post('/caja/cerrar', [CajaController::class, 'cerrar'])->name('caja.cerrar');
        Route::get('/caja/turnos/{apertura}/ticket', [CajaController::class, 'ticketCierre'])->name('caja.turnos.ticket');
        // todo lo que entró y salió, fila por fila (por fechas o por turno), con el detalle de cada fila
        Route::get('/caja/movimientos', [CajaMovimientosController::class, 'index'])->name('caja.movimientos');
        Route::get('/caja/movimientos/detalle', [CajaMovimientosController::class, 'detalle'])->name('caja.movimientos.detalle');
    });

    // ---- cotizaciones (no van a SUNAT ni mueven stock; se venden desde el POS) ----
    Route::middleware('can:cotizaciones.ver')->group(function () {
        Route::get('/cotizaciones', [CotizacionController::class, 'index'])->name('cotizaciones.index');
        Route::get('/cotizaciones/{cotizacion}/pdf', [CotizacionController::class, 'pdf'])->whereUuid('cotizacion')->name('cotizaciones.pdf');
        Route::get('/cotizaciones/{cotizacion}/ticket', [CotizacionController::class, 'ticket'])->whereUuid('cotizacion')->name('cotizaciones.ticket');
    });
    Route::middleware('can:cotizaciones.gestionar')->group(function () {
        Route::get('/cotizaciones/crear', [CotizacionController::class, 'crear'])->name('cotizaciones.crear');
        Route::get('/cotizaciones/clientes', [PosController::class, 'clientes'])->name('cotizaciones.clientes');
        Route::post('/cotizaciones/clientes', [PosController::class, 'crearCliente'])->middleware('can:clientes.gestionar')->name('cotizaciones.clientes.crear');
        Route::post('/cotizaciones', [CotizacionController::class, 'store'])->name('cotizaciones.store');
        Route::get('/cotizaciones/{cotizacion}/editar', [CotizacionController::class, 'editar'])->whereUuid('cotizacion')->name('cotizaciones.editar');
        Route::put('/cotizaciones/{cotizacion}', [CotizacionController::class, 'update'])->whereUuid('cotizacion')->name('cotizaciones.update');
        Route::post('/cotizaciones/{cotizacion}/correo', [CotizacionController::class, 'correo'])->whereUuid('cotizacion')->middleware('throttle:30,1')->name('cotizaciones.correo');
    });
    Route::post('/cotizaciones/{cotizacion}/anular', [CotizacionController::class, 'anular'])->whereUuid('cotizacion')->middleware('can:cotizaciones.anular')->name('cotizaciones.anular');

    // ---- pedidos / encargos (no reservan stock; los adelantos entran a caja y la venta nace al entregar desde el POS) ----
    Route::middleware('can:pedidos.ver')->group(function () {
        Route::get('/pedidos', [PedidoController::class, 'index'])->name('pedidos.index');
        Route::get('/pedidos/{pedido}/ticket', [PedidoController::class, 'ticket'])->whereUuid('pedido')->name('pedidos.ticket');
    });
    Route::middleware('can:pedidos.gestionar')->group(function () {
        Route::get('/pedidos/crear', [PedidoController::class, 'crear'])->name('pedidos.crear');
        Route::get('/pedidos/clientes', [PosController::class, 'clientes'])->name('pedidos.clientes');
        Route::post('/pedidos/clientes', [PosController::class, 'crearCliente'])->middleware('can:clientes.gestionar')->name('pedidos.clientes.crear');
        Route::post('/pedidos', [PedidoController::class, 'store'])->name('pedidos.store');
        Route::get('/pedidos/{pedido}/editar', [PedidoController::class, 'editar'])->whereUuid('pedido')->name('pedidos.editar');
        Route::put('/pedidos/{pedido}', [PedidoController::class, 'update'])->whereUuid('pedido')->name('pedidos.update');
        Route::post('/pedidos/{pedido}/adelantos', [PedidoController::class, 'adelanto'])->whereUuid('pedido')->name('pedidos.adelanto');
        Route::post('/pedidos/{pedido}/listo', [PedidoController::class, 'listo'])->whereUuid('pedido')->name('pedidos.listo');
    });
    Route::post('/pedidos/{pedido}/anular', [PedidoController::class, 'anular'])->whereUuid('pedido')->middleware('can:pedidos.anular')->name('pedidos.anular');

    // ---- guias de remision (sustentan el traslado; no mueven stock ni caja) ----
    Route::middleware('can:guias.ver')->group(function () {
        Route::get('/guias', [GuiaRemisionController::class, 'index'])->name('guias.index');
        Route::get('/guias/{guia}/pdf', [GuiaRemisionController::class, 'pdf'])->whereUuid('guia')->name('guias.pdf');
        Route::get('/guias/{guia}/xml', [GuiaRemisionController::class, 'xml'])->whereUuid('guia')->name('guias.xml');
        Route::get('/guias/{guia}/cdr', [GuiaRemisionController::class, 'cdr'])->whereUuid('guia')->name('guias.cdr');
    });
    Route::middleware('can:guias.gestionar')->group(function () {
        Route::get('/guias/crear', [GuiaRemisionController::class, 'crear'])->name('guias.crear');
        Route::get('/guias/clientes', [PosController::class, 'clientes'])->name('guias.clientes');
        Route::post('/guias/clientes', [PosController::class, 'crearCliente'])->middleware('can:clientes.gestionar')->name('guias.clientes.crear');
        Route::post('/guias', [GuiaRemisionController::class, 'store'])->name('guias.store');
        Route::post('/guias/{guia}/sunat', [GuiaRemisionController::class, 'enviarSunat'])->whereUuid('guia')->middleware('throttle:30,1')->name('guias.sunat');
    });
    Route::post('/guias/{guia}/anular', [GuiaRemisionController::class, 'anular'])->whereUuid('guia')->middleware('can:guias.anular')->name('guias.anular');

    // ---- comprobantes ----
    Route::middleware('can:comprobantes.ver')->group(function () {
        Route::get('/comprobantes', [ComprobanteController::class, 'index'])->name('comprobantes.index');
        Route::get('/comprobantes/exportar', [ComprobanteController::class, 'exportar'])->name('comprobantes.exportar');
        Route::get('/comprobantes/{comprobante}/ticket', [ComprobanteController::class, 'ticket'])->name('comprobantes.ticket');
        Route::get('/comprobantes/{comprobante}/a4', [ComprobanteController::class, 'a4'])->name('comprobantes.a4');
        Route::get('/comprobantes/{comprobante}/xml', [ComprobanteController::class, 'xml'])->name('comprobantes.xml');
        Route::get('/comprobantes/{comprobante}/cdr', [ComprobanteController::class, 'cdr'])->name('comprobantes.cdr');
        Route::get('/comprobantes/{comprobante}/a5', [ComprobanteController::class, 'a5'])->name('comprobantes.a5');
        Route::get('/comprobantes/{comprobante}/estado-sunat', [ComprobanteController::class, 'estadoSunat'])->middleware('flash.conservar')->name('comprobantes.estado-sunat');
        Route::post('/comprobantes/{comprobante}/correo', [ComprobanteController::class, 'correo'])->middleware('throttle:30,1')->name('comprobantes.correo');
    });
    Route::post('/comprobantes/{comprobante}/sunat', [ComprobanteController::class, 'enviarSunat'])->middleware('can:comprobantes.sunat')->name('comprobantes.sunat');
    Route::post('/comprobantes/{comprobante}/reemitir', [ComprobanteController::class, 'reemitir'])->middleware('can:comprobantes.sunat')->name('comprobantes.reemitir');
    Route::post('/comprobantes/{comprobante}/convertir', [ComprobanteController::class, 'convertir'])->middleware('can:comprobantes.convertir')->name('comprobantes.convertir');
    Route::post('/comprobantes/{comprobante}/anular', [ComprobanteController::class, 'anular'])->middleware('can:comprobantes.anular')->name('comprobantes.anular');
    Route::post('/comprobantes/{comprobante}/nota-credito', [ComprobanteController::class, 'notaCredito'])->middleware('can:comprobantes.nota_credito')->name('comprobantes.nota-credito');
    // constancia del depósito de la detracción de una factura (quien cobra a los clientes)
    Route::post('/comprobantes/{comprobante}/detraccion', [ComprobanteController::class, 'registrarConstancia'])->middleware('can:cuentas_cobrar.cobrar')->name('comprobantes.detraccion');
    // comprobante de retención que entrega el cliente al pagar una factura con retención del IGV (quien cobra a los clientes)
    Route::post('/comprobantes/{comprobante}/retencion', [ComprobanteController::class, 'registrarRetencion'])->middleware('can:cuentas_cobrar.cobrar')->name('comprobantes.retencion');

    // ---- compras y proveedores ----
    Route::get('/compras', [CompraController::class, 'index'])->middleware('can:compras.ver')->name('compras.index');
    Route::get('/compras/{compra}/pdf', [CompraController::class, 'pdf'])->middleware('can:compras.ver')->name('compras.pdf');
    Route::get('/compras/crear', [CompraController::class, 'crear'])->middleware('can:compras.gestionar')->name('compras.crear');
    Route::post('/compras', [CompraController::class, 'store'])->middleware('can:compras.gestionar')->name('compras.store');
    Route::post('/compras/{compra}/anular', [CompraController::class, 'anular'])->middleware('can:compras.anular')->name('compras.anular');

    // ---- órdenes de compra y de servicio a proveedores (opcional: Configuración → Empresa) ----
    Route::middleware('ordenes_compra.activas')->group(function () {
        Route::middleware('can:ordenes_compra.ver')->group(function () {
            Route::get('/ordenes-compra', [OrdenCompraController::class, 'index'])->name('ordenes-compra.index');
            Route::get('/ordenes-compra/{orden}/pdf', [OrdenCompraController::class, 'pdf'])->whereUuid('orden')->name('ordenes-compra.pdf');
        });
        Route::middleware('can:ordenes_compra.gestionar')->group(function () {
            Route::get('/ordenes-compra/crear', [OrdenCompraController::class, 'crear'])->name('ordenes-compra.crear');
            Route::get('/ordenes-compra/proveedores', [OrdenCompraController::class, 'proveedores'])->name('ordenes-compra.proveedores');
            Route::post('/ordenes-compra', [OrdenCompraController::class, 'store'])->name('ordenes-compra.store');
            Route::get('/ordenes-compra/{orden}/editar', [OrdenCompraController::class, 'editar'])->whereUuid('orden')->name('ordenes-compra.editar');
            Route::put('/ordenes-compra/{orden}', [OrdenCompraController::class, 'update'])->whereUuid('orden')->name('ordenes-compra.update');
            Route::post('/ordenes-compra/{orden}/correo', [OrdenCompraController::class, 'correo'])->whereUuid('orden')->middleware('throttle:30,1')->name('ordenes-compra.correo');
        });
        Route::post('/ordenes-compra/{orden}/anular', [OrdenCompraController::class, 'anular'])->whereUuid('orden')->middleware('can:ordenes_compra.anular')->name('ordenes-compra.anular');
    });

    Route::get('/proveedores', [ProveedorController::class, 'index'])->middleware('can:proveedores.ver')->name('proveedores.index');
    Route::get('/proveedores/buscar', [ProveedorController::class, 'buscar'])->middleware('can:proveedores.ver')->name('proveedores.buscar');
    Route::middleware('can:proveedores.gestionar')->group(function () {
        Route::post('/proveedores', [ProveedorController::class, 'store'])->name('proveedores.store');
        Route::put('/proveedores/{proveedor}', [ProveedorController::class, 'update'])->name('proveedores.update');
        Route::delete('/proveedores/{proveedor}', [ProveedorController::class, 'destroy'])->name('proveedores.destroy');
    });

    // ---- clientes y cuentas ----
    Route::get('/clientes', [ClienteController::class, 'index'])->middleware('can:clientes.ver')->name('clientes.index');
    Route::post('/clientes', [ClienteController::class, 'store'])->middleware('can:clientes.gestionar')->name('clientes.store');
    Route::put('/clientes/{cliente}', [ClienteController::class, 'update'])->middleware('can:clientes.gestionar')->name('clientes.update');
    Route::delete('/clientes/{cliente}', [ClienteController::class, 'destroy'])->middleware('can:clientes.eliminar')->name('clientes.destroy');
    Route::get('/clientes/{cliente}', [ClienteController::class, 'show'])->middleware('can:clientes.ver')->name('clientes.show');
    Route::put('/programa-puntos', [ClienteController::class, 'guardarProgramaPuntos'])->middleware('can:clientes.puntos')->name('puntos.programa');
    Route::post('/clientes/{cliente}/puntos', [ClienteController::class, 'ajustarPuntos'])->middleware('can:clientes.puntos')->name('clientes.puntos');

    Route::get('/cuentas-por-cobrar', [CuentaPorCobrarController::class, 'index'])->middleware('can:cuentas_cobrar.ver')->name('cuentas.index');
    Route::post('/cuentas-por-cobrar/{cuenta}/cobrar', [CuentaPorCobrarController::class, 'cobrar'])->middleware('can:cuentas_cobrar.cobrar')->name('cuentas.cobrar');
    Route::put('/cuentas-por-cobrar/{cuenta}/fecha-pago', [CuentaPorCobrarController::class, 'cambiarFechaPago'])->middleware('can:cuentas_cobrar.cobrar')->name('cuentas.fecha-pago');

    Route::get('/cuentas-por-pagar', [CuentaPorPagarController::class, 'index'])->middleware('can:cuentas_pagar.ver')->name('cuentas-pagar.index');
    Route::post('/cuentas-por-pagar/{cuenta}/pagar', [CuentaPorPagarController::class, 'pagar'])->middleware('can:cuentas_pagar.pagar')->name('cuentas-pagar.pagar');

    // ---- stock y transferencias ----
    Route::get('/stock', [StockController::class, 'index'])->middleware('can:stock.ver')->name('stock.index');
    Route::get('/stock/{producto}/kardex', [StockController::class, 'kardex'])->middleware('can:stock.ver')->name('stock.kardex');
    Route::post('/stock/{producto}/ajustar', [StockController::class, 'ajustar'])->middleware('can:stock.ajustar')->name('stock.ajustar');
    // series / IMEI: registrar el número de unidades que ya están en stock sin serie (no mueve stock)
    Route::post('/stock/{producto}/regularizar-series', [StockController::class, 'regularizarSeries'])->middleware('can:stock.ajustar')->name('stock.regularizar-series');

    // series / IMEI (módulo opcional: Configuración → Empresa): dónde está cada unidad y a quién se vendió
    Route::middleware(['series.activas', 'can:series.ver'])->group(function () {
        Route::get('/series', [SerieController::class, 'index'])->name('series.index');
        Route::get('/series/buscar', [SerieController::class, 'buscar'])->name('series.buscar');
    });

    Route::get('/transferencias', [TransferenciaController::class, 'index'])->middleware('can:transferencias.ver')->name('transferencias.index');
    Route::middleware('can:transferencias.gestionar')->group(function () {
        Route::get('/transferencias/crear', [TransferenciaController::class, 'crear'])->name('transferencias.crear');
        Route::post('/transferencias', [TransferenciaController::class, 'store'])->name('transferencias.store');
    });
    Route::post('/transferencias/{transferencia}/recibir', [TransferenciaController::class, 'recibir'])->middleware('can:transferencias.recibir')->name('transferencias.recibir');
    Route::post('/transferencias/{transferencia}/anular', [TransferenciaController::class, 'anular'])->middleware('can:transferencias.anular')->name('transferencias.anular');

    // ---- mezclas y preparados (módulo opcional: Configuración → Empresa) ----
    Route::middleware('mezclas.activas')->group(function () {
        Route::get('/mezclas', [MezclaController::class, 'index'])->middleware('can:mezclas.ver')->name('mezclas.index');
        Route::get('/mezclas/{mezcla}/pdf', [MezclaController::class, 'pdf'])->middleware('can:mezclas.ver')->name('mezclas.pdf');
        Route::middleware('can:mezclas.gestionar')->group(function () {
            Route::get('/mezclas/crear', [MezclaController::class, 'crear'])->name('mezclas.crear');
            Route::post('/mezclas', [MezclaController::class, 'store'])->name('mezclas.store');
        });
        Route::post('/mezclas/{mezcla}/anular', [MezclaController::class, 'anular'])->middleware('can:mezclas.anular')->name('mezclas.anular');
    });
});
