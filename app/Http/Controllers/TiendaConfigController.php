<?php

namespace App\Http\Controllers;

use App\Exceptions\ErrorDeNegocio;
use App\Models\Auditoria;
use App\Models\Categoria;
use App\Models\Empresa;
use App\Models\Producto;
use App\Services\CatalogoTiendaService;
use App\Services\CloudflareService;
use App\Services\DominioTiendaService;
use App\Services\IA\DescripcionIaService;
use App\Services\IA\LectorDePagina;
use App\Services\PortadaTiendaService;
use App\Support\Medicion;
use App\Support\Tienda;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Configuración de la tienda en línea de la empresa: su dirección, lo que muestra y qué productos van. */
class TiendaConfigController extends Controller
{
    public function __construct(private readonly CatalogoTiendaService $catalogo, private readonly DescripcionIaService $descripciones) {}

    /** La tienda es un adicional: sin él, la pantalla no existe para la empresa. */
    private function exigirAdicional(Request $request): void
    {
        abort_unless($request->user()->empresa->tienda_habilitada, 403);
    }

    public function edit(Request $request): Response
    {
        $this->exigirAdicional($request);

        $empresa = $request->user()->empresa;
        $filtros = ['buscar' => trim((string) $request->query('buscar')), 'ver' => in_array($request->query('ver'), ['destacados', 'ocultos'], true) ? $request->query('ver') : 'todos'];

        $productos = Producto::query()
            ->where('empresa_id', $empresa->id)
            ->where('activo', true)
            ->with(['categoria:id,nombre', 'presentaciones' => fn ($q) => $q->where('activo', true)->orderByDesc('es_default')->orderBy('factor_conversion')])
            ->when($filtros['buscar'] !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('nombre', 'ilike', "%{$filtros['buscar']}%")
                ->orWhere('codigo_interno', 'ilike', "%{$filtros['buscar']}%")))
            ->when($filtros['ver'] === 'destacados', fn ($q) => $q->where('destacado', true))
            ->when($filtros['ver'] === 'ocultos', fn ($q) => $q->where('en_tienda', false))
            // los destacados se listan como salen en la portada: en el orden que les dio el dueño
            ->when($filtros['ver'] === 'destacados', fn ($q) => $q->orderByRaw('destacado_orden NULLS LAST'))
            ->orderBy('nombre')
            ->paginate(10)
            ->withQueryString()
            ->through(fn (Producto $p) => [
                'id' => $p->id,
                'nombre' => $p->nombre,
                'codigo' => $p->codigo_interno,
                'categoria' => $p->categoria?->nombre,
                'imagen' => $p->imagen_url,
                'precio' => $p->presentaciones->first() ? (float) $p->presentaciones->first()->precio_venta : null,
                'sin_presentacion' => $p->presentaciones->isEmpty(),
                'en_tienda' => (bool) $p->en_tienda,
                'destacado' => (bool) $p->destacado,
                'descripcion' => $p->descripcion,
            ]);

        return Inertia::render('Tienda/Configurar', [
            'tienda' => [
                'slug' => $empresa->tienda_slug,
                'sugerencia' => $empresa->tienda_slug ?: Tienda::sugerirSlug($empresa),
                'publicada' => (bool) $empresa->tienda_publicada,
                'config' => Tienda::config($empresa),
                'dominio' => Tienda::dominio(),
                'url' => Tienda::urlDe($empresa),
                'url_gratuita' => Tienda::url($empresa->tienda_slug),
                'nombre_tienda' => $empresa->nombre_comercial ?: $empresa->razon_social,
                'nombre_inicial' => mb_strtoupper(mb_substr($empresa->nombre_comercial ?: $empresa->razon_social, 0, 1)),
                'dominio_propio' => [
                    'habilitado' => (bool) $empresa->tienda_dominio_habilitado,
                    'disponible' => DominioTiendaService::disponible(),
                    'dominio' => $empresa->tienda_dominio,
                    'raiz' => $empresa->tienda_dominio ? DominioTiendaService::raiz($empresa->tienda_dominio) : null,
                    'estado' => $empresa->tienda_dominio_estado,
                    'detalle' => $empresa->tienda_dominio_detalle,
                    'activado_en' => $empresa->tienda_dominio_activado_en?->toDateTimeString(),
                    'origen' => config('tienda.origen'),
                ],
                'colores' => collect(config('tienda.colores'))->map(fn ($c) => $c[0])->all(),
                // las categorías con productos en la tienda, en el orden en que salen (orden del dueño; sin él, por nombre)
                'categorias' => $this->catalogo->categorias($empresa)->map(fn ($c) => [
                    'id' => $c->id,
                    'nombre' => $c->nombre,
                    'productos' => (int) $c->productos,
                    'imagen' => $c->imagen,
                    'imagen_propia' => $c->imagen_propia !== null,
                    'ordenada' => $c->orden !== null,
                ])->values(),
                'limites' => ['banners' => Tienda::MAX_BANNERS, 'preguntas' => Tienda::MAX_PREGUNTAS, 'fotos_portada' => Tienda::MAX_FOTOS_PORTADA],
            ],
            'resumen' => $this->catalogo->resumen($empresa),
            'maxDestacados' => CatalogoTiendaService::DESTACADOS,
            // redacción de descripciones con IA: los modelos a elegir, o null si la plataforma no la activó
            'iaDescripcion' => ($redactor = $this->descripciones->agenteDe($empresa))
                ? ['modelos' => array_map(fn ($m) => ['clave' => $m['clave'], 'nombre' => $m['nombre'], 'modelo' => $m['modelo'], 'lee_pdf' => $m['lee_pdf']], $this->descripciones->modelos($redactor))]
                : null,
            'productos' => $productos,
            'filtros' => $filtros,
        ]);
    }

    /**
     * Borrador de la descripción de un producto redactado con IA: desde el enlace de su ficha, desde un PDF que
     * se sube en ese momento o, sin nada de eso, desde su nombre. Solo devuelve el texto al cuadro del modal;
     * guardar sigue siendo decisión de la persona.
     *
     * El PDF no se almacena: se lee del archivo temporal de la subida (que PHP borra al terminar el pedido) y
     * no se mueve ni se copia a ningún disco.
     */
    public function descripcionIa(Request $request, Producto $producto): JsonResponse
    {
        $this->exigirAdicional($request);
        abort_unless($producto->empresa_id === $request->user()->empresa_id, 403);

        $datos = $request->validate([
            'url' => ['nullable', 'string', 'max:1000'],
            'modelo' => ['nullable', 'string', 'max:200'],
            'borrador' => ['nullable', 'string', 'max:3000'],
            'pdf' => ['nullable', 'file', 'mimes:pdf', 'max:'.(int) (LectorDePagina::MAX_PDF / 1000)],
        ], [
            'url.max' => 'Ese enlace es demasiado largo.',
            'pdf.file' => 'No se pudo subir el archivo. Inténtalo de nuevo.',
            'pdf.uploaded' => 'No se pudo subir el archivo: pesa demasiado. El máximo es 5 MB.',
            'pdf.mimes' => 'El archivo debe ser un PDF.',
            'pdf.max' => 'Ese PDF pesa más de 5 MB. Sube uno más liviano o usa el enlace de la ficha.',
        ]);

        $archivo = $request->file('pdf');
        $pdf = $archivo ? ['nombre' => (string) $archivo->getClientOriginalName(), 'contenido' => (string) file_get_contents($archivo->getRealPath())] : null;

        try {
            $r = $this->descripciones->generar($request->user()->empresa, $request->user(), $producto, $datos['url'] ?? null, $datos['modelo'] ?? null, (string) ($datos['borrador'] ?? ''), $pdf);
        } catch (ErrorDeNegocio $e) {
            return response()->json(['ok' => false, 'mensaje' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true] + $r);
    }

    public function update(Request $request, PortadaTiendaService $portada): RedirectResponse
    {
        $this->exigirAdicional($request);

        $empresa = $request->user()->empresa;
        $datos = $this->validar($request);

        // una tienda sin forma de contacto no le sirve al cliente que quiere comprar
        if ($datos['publicada'] && blank($datos['whatsapp'] ?? null) && blank($datos['telefono'] ?? null)) {
            return back()->withErrors(['whatsapp' => 'Para publicar la tienda pon un WhatsApp o un teléfono de contacto.'])->withInput();
        }

        $antes = ['slug' => $empresa->tienda_slug, 'publicada' => (bool) $empresa->tienda_publicada];
        $anterior = Tienda::config($empresa);
        $fotosDe = fn (array $config) => [
            $config['portada_imagen'], $config['portada_imagen_movil'], $config['favicon'], $config['chatbot_avatar'],
            ...array_column($config['banners'], 'imagen'),
            ...array_column($config['portada_fotos'], 'imagen'), ...array_column($config['portada_fotos'], 'imagen_movil'),
        ];
        $fotosAnteriores = array_filter($fotosDe($anterior));

        $config = $this->armarConfig(
            $request,
            $datos,
            fn ($archivo) => $portada->guardar($archivo, $empresa),
            fn ($archivo) => $portada->guardarIcono($archivo, $empresa),
            fn ($archivo) => $portada->guardarPortada($archivo, $empresa),
        );

        $empresa->update([
            'tienda_slug' => $datos['slug'],
            'tienda_publicada' => $datos['publicada'],
            'tienda_config' => $config,
        ]);

        // las fotos que se reemplazaron o se quitaron (portada o banners) ya no se usan
        foreach (array_diff($fotosAnteriores, $fotosDe($config)) as $sobrante) {
            $portada->eliminar($sobrante);
        }

        // lo cacheado en Cloudflare se olvida para que el cambio se vea al momento
        $this->purgarTienda($empresa->fresh());

        $ahora = ['slug' => $datos['slug'], 'publicada' => (bool) $datos['publicada']];
        if ($antes !== $ahora) {
            Auditoria::registrar($request->user(), 'tienda.publicacion', 'empresa', $empresa->id, ['antes' => $antes, 'ahora' => $ahora]);
        }

        return back()->with('success', match (true) {
            $ahora['publicada'] && ! $antes['publicada'] => 'Tu tienda ya está publicada.',
            ! $ahora['publicada'] && $antes['publicada'] => 'Tu tienda dejó de estar visible.',
            default => 'Tienda actualizada.',
        });
    }

    /**
     * Enlace para ver la tienda con lo que hay en el formulario, sin guardarlo: los visitantes
     * siguen viendo la versión guardada. Sirve también para mirarla antes de publicarla.
     */
    public function vistaPrevia(Request $request, PortadaTiendaService $portada): JsonResponse
    {
        $this->exigirAdicional($request);

        $datos = $this->validar($request);
        $config = $this->armarConfig(
            $request,
            $datos,
            fn ($archivo) => $portada->incrustada($archivo),
            fn ($archivo) => $portada->iconoIncrustado($archivo),
            fn ($archivo) => [$portada->incrustada($archivo), null],
        );

        return response()->json([
            'url' => $portada->crearVistaPrevia($request->user()->empresa, $datos['slug'], $config),
            'minutos' => PortadaTiendaService::MINUTOS_PREVIA,
        ]);
    }

    private function validar(Request $request): array
    {
        $empresa = $request->user()->empresa;
        $request->merge(['slug' => mb_strtolower(trim((string) $request->input('slug')))]);

        $datos = $request->validate([
            'slug' => [
                'required', 'string', 'min:3', 'max:40',
                function (string $atributo, mixed $valor, \Closure $falla) {
                    if (! Tienda::slugValido((string) $valor)) {
                        $falla('Usa solo letras, números y guiones (sin espacios, tildes ni ñ), y que empiece y termine en letra o número.');
                    } elseif (Tienda::reservado((string) $valor)) {
                        $falla('Esa dirección está reservada. Elige otra.');
                    }
                },
                Rule::unique('empresas', 'tienda_slug')->ignore($empresa->id),
            ],
            'publicada' => ['required', 'boolean'],
            'descripcion' => ['nullable', 'string', 'max:300'],
            'color' => ['required', Rule::in([...array_keys(config('tienda.colores')), 'propio'])],
            'color_propio' => ['nullable', 'required_if:color,propio', 'string', function (string $atributo, mixed $valor, \Closure $falla) {
                if (! Tienda::esColor((string) $valor)) {
                    $falla('Elige un color válido, por ejemplo #33CC66.');
                }
            }],
            'color_texto' => ['nullable', Rule::in(['claro', 'oscuro'])],
            'color_secundario' => ['nullable', 'string', function (string $atributo, mixed $valor, \Closure $falla) {
                if (filled($valor) && ! Tienda::esColor((string) $valor)) {
                    $falla('Escribe el color secundario como #RRGGBB, por ejemplo #1E3A8A.');
                }
            }],
            'mostrar_precios' => ['required', 'boolean'],
            'mostrar_stock' => ['required', 'boolean'],
            'whatsapp' => ['nullable', 'string', 'max:20', 'regex:/^[0-9+\s()-]{6,20}$/'],
            'telefono' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:150'],
            'direccion' => ['nullable', 'string', 'max:400'],
            'mapa_url' => ['nullable', 'string', 'max:500', function (string $atributo, mixed $valor, \Closure $falla) {
                if (! Tienda::esEnlaceDeMapa(trim((string) $valor))) {
                    $falla('Pega el enlace de Google Maps de tu local (en Maps: Compartir, Copiar enlace).');
                }
            }],
            'horario' => ['nullable', 'string', 'max:300'],
            'facebook' => ['nullable', 'string', 'max:150'],
            'instagram' => ['nullable', 'string', 'max:150'],
            'tiktok' => ['nullable', 'string', 'max:150'],
            // diseño de la tienda y apariencia de la portada (opcionales: quien no los manda conserva lo que tenía)
            'plantilla' => ['sometimes', Rule::in(Tienda::PLANTILLAS)],
            'portada_estilo' => ['sometimes', Rule::in(Tienda::ESTILOS)],
            'portada_solo_foto' => ['sometimes', 'boolean'],
            'portada_titulo' => ['nullable', 'string', 'max:80'],
            'portada_boton' => ['nullable', 'string', 'max:30'],
            'anuncio' => ['nullable', 'string', 'max:120'],
            'portada_imagen' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:6144'],
            'portada_imagen_quitar' => ['nullable', 'boolean'],
            // fotos de portada además de la principal (solo cuentan si el formulario avisa que las manda)
            'con_portada_fotos' => ['sometimes', 'boolean'],
            'portada_fotos' => ['nullable', 'array', 'max:'.Tienda::MAX_FOTOS_PORTADA],
            'portada_fotos.*.imagen' => ['nullable', 'string', 'max:500'],
            'portada_fotos.*.archivo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:6144'],
            // ícono de la pestaña
            'favicon' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'favicon_quitar' => ['nullable', 'boolean'],
            // para los buscadores
            'seo_titulo' => ['nullable', 'string', 'max:70'],
            'destacados_origen' => ['sometimes', Rule::in(Tienda::ORIGENES)],
            'destacados_titulo' => ['sometimes', 'nullable', 'string', 'max:60'],
            'seo_descripcion' => ['nullable', 'string', 'max:170'],
            'categorias_texto' => ['nullable', 'array'],
            'categorias_texto.*' => ['nullable', 'string', 'max:400'],
            'nombres_bonitos' => ['sometimes', 'boolean'],
            // medición: se acepta el código completo pegado o solo el identificador; se guarda el identificador
            ...collect(Medicion::HERRAMIENTAS)->mapWithKeys(fn ($h, $clave) => [$clave => ['nullable', 'string', 'max:6000', function (string $atributo, mixed $valor, \Closure $falla) use ($h, $clave) {
                if (Medicion::extraer($clave, (string) $valor) === false) {
                    $falla("No reconocimos el identificador de {$h['nombre']}. Pega el código completo que te da la plataforma o solo su ID.");
                }
            }]])->all(),
            // banners (solo cuentan si el formulario avisa que los manda: una lista vacía no viaja)
            'con_banners' => ['sometimes', 'boolean'],
            'banners' => ['nullable', 'array', 'max:'.Tienda::MAX_BANNERS],
            'banners.*.imagen' => ['nullable', 'string', 'max:500'],
            'banners.*.archivo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:6144'],
            'banners.*.titulo' => ['nullable', 'string', 'max:80'],
            'banners.*.destino' => ['nullable', Rule::in(Tienda::DESTINOS)],
            'banners.*.categoria' => ['nullable', 'string', 'max:40'],
            'banners.*.url' => ['nullable', 'string', 'max:300', 'url:https'],
            // contenido
            'nosotros' => ['nullable', 'string', 'max:3000'],
            'envios' => ['nullable', 'string', 'max:2000'],
            'devoluciones' => ['nullable', 'string', 'max:2000'],
            'pagos' => ['nullable', 'string', 'max:1000'],
            'con_preguntas' => ['sometimes', 'boolean'],
            'preguntas' => ['nullable', 'array', 'max:'.Tienda::MAX_PREGUNTAS],
            'preguntas.*.pregunta' => ['required', 'string', 'max:160'],
            'preguntas.*.respuesta' => ['required', 'string', 'max:1000'],
        ], [
            'color_propio.required_if' => 'Elige tu color.',
            'favicon.image' => 'El ícono debe ser una imagen.',
            'favicon.mimes' => 'Formatos permitidos para el ícono: PNG, JPG o WEBP.',
            'favicon.max' => 'El ícono no debe pesar más de 2 MB.',
            'seo_titulo.max' => 'El título para Google no puede pasar de 70 caracteres.',
            'seo_descripcion.max' => 'La descripción para Google no puede pasar de 170 caracteres.',
            'categorias_texto.*.max' => 'El texto de una categoría no puede pasar de 400 caracteres.',
            'banners.max' => 'Puedes tener hasta '.Tienda::MAX_BANNERS.' promociones.',
            'banners.*.archivo.image' => 'La promoción debe ser una imagen.',
            'banners.*.archivo.mimes' => 'Formatos permitidos: JPG, PNG o WEBP.',
            'banners.*.archivo.max' => 'La imagen de la promoción no debe pesar más de 6 MB.',
            'banners.*.titulo.max' => 'El texto de la promoción no puede pasar de 80 caracteres.',
            'banners.*.url.url' => 'El enlace debe empezar con https://',
            'banners.*.url.max' => 'El enlace es demasiado largo.',
            'nosotros.max' => 'Este texto no puede pasar de 3000 caracteres.',
            'envios.max' => 'Este texto no puede pasar de 2000 caracteres.',
            'devoluciones.max' => 'Este texto no puede pasar de 2000 caracteres.',
            'pagos.max' => 'Este texto no puede pasar de 1000 caracteres.',
            'preguntas.max' => 'Puedes tener hasta '.Tienda::MAX_PREGUNTAS.' preguntas.',
            'preguntas.*.pregunta.required' => 'Escribe la pregunta.',
            'preguntas.*.pregunta.max' => 'La pregunta no puede pasar de 160 caracteres.',
            'preguntas.*.respuesta.required' => 'Escribe la respuesta.',
            'preguntas.*.respuesta.max' => 'La respuesta no puede pasar de 1000 caracteres.',
            'slug.required' => 'Elige la dirección de tu tienda.',
            'slug.min' => 'La dirección debe tener al menos 3 caracteres.',
            'slug.max' => 'La dirección no puede pasar de 40 caracteres.',
            'slug.unique' => 'Esa dirección ya la usa otro negocio. Prueba con otra.',
            'whatsapp.regex' => 'El WhatsApp no es válido. Ejemplo: 987 654 321.',
            'email.email' => 'El correo no es válido.',
            'portada_imagen.image' => 'La foto de portada debe ser una imagen.',
            'portada_imagen.mimes' => 'Formatos permitidos: JPG, PNG o WEBP.',
            'portada_imagen.max' => 'La foto de portada no debe pesar más de 6 MB.',
            'direccion.max' => 'La dirección no puede pasar de 400 caracteres.',
            'horario.max' => 'El horario no puede pasar de 300 caracteres.',
            'portada_fotos.max' => 'Como máximo '.Tienda::MAX_FOTOS_PORTADA.' fotos más de portada.',
            'portada_fotos.*.archivo.image' => 'Cada foto de portada debe ser una imagen.',
            'portada_fotos.*.archivo.mimes' => 'Formatos permitidos: JPG, PNG o WEBP.',
            'portada_fotos.*.archivo.max' => 'Cada foto de portada debe pesar como máximo 6 MB.',
            'portada_titulo.max' => 'El título no puede pasar de 80 caracteres.',
            'portada_boton.max' => 'El texto del botón no puede pasar de 30 caracteres.',
            'anuncio.max' => 'El anuncio no puede pasar de 120 caracteres.',
        ]);

        $actual = Tienda::config($empresa);
        // cada foto de más es una imagen: la que ya tenía guardada o la que está subiendo
        $fotosGuardadas = array_column($actual['portada_fotos'], 'imagen');
        $errores = [];
        foreach ($datos['portada_fotos'] ?? [] as $i => $foto) {
            if (! ($foto['archivo'] ?? null) && ! in_array($foto['imagen'] ?? null, $fotosGuardadas, true)) {
                $errores["portada_fotos.{$i}.archivo"] = 'Sube esta foto de portada.';
            }
        }

        // el estilo "foto grande" necesita una foto: la que ya tiene, la que está subiendo o alguna de las de más
        $tendraFoto = $request->hasFile('portada_imagen')
            || (filled($actual['portada_imagen']) && ! $request->boolean('portada_imagen_quitar'))
            || collect($datos['portada_fotos'] ?? [])->contains(fn ($f) => ($f['archivo'] ?? null) || in_array($f['imagen'] ?? null, $fotosGuardadas, true));

        if (($datos['portada_estilo'] ?? null) === 'foto' && ! $tendraFoto) {
            throw ValidationException::withMessages(['portada_imagen' => 'Para el estilo "Foto grande" sube una foto de portada.']);
        }

        // cada banner es una imagen: la que ya tenía guardada o la que está subiendo
        $guardadas = array_column($actual['banners'], 'imagen');

        foreach ($datos['banners'] ?? [] as $i => $banner) {
            if (! ($banner['archivo'] ?? null) && ! in_array($banner['imagen'] ?? null, $guardadas, true)) {
                $errores["banners.{$i}.archivo"] = 'Sube la imagen de esta promoción.';
            }
            if (($banner['destino'] ?? null) === 'url' && blank($banner['url'] ?? null)) {
                $errores["banners.{$i}.url"] = 'Pega el enlace al que lleva la promoción.';
            }
            if (($banner['destino'] ?? null) === 'categoria' && blank($banner['categoria'] ?? null)) {
                $errores["banners.{$i}.categoria"] = 'Elige la categoría a la que lleva la promoción.';
            }
        }

        if ($errores) {
            throw ValidationException::withMessages($errores);
        }

        return $datos;
    }

    /**
     * La configuración completa a partir del formulario. $fotoNueva recibe el archivo subido y
     * devuelve lo que se guarda como foto (su dirección al guardar; la imagen incrustada en la vista previa).
     */
    private function armarConfig(Request $request, array $datos, \Closure $fotoNueva, \Closure $iconoNuevo, \Closure $portadaNueva): array
    {
        $actual = Tienda::config($request->user()->empresa);

        $config = collect(Tienda::CONFIG)->map(fn ($porDefecto, $clave) => match (true) {
            // las listas (banners, preguntas) se arman más abajo
            is_array($porDefecto) || ! array_key_exists($clave, $datos) => $actual[$clave],
            is_bool($porDefecto) => (bool) $datos[$clave],
            default => filled($datos[$clave]) ? trim((string) $datos[$clave]) : null,
        })->all();

        // dirección y horario: una por línea, sin líneas vacías ni espacios sobrantes
        foreach (['direccion', 'horario'] as $clave) {
            $config[$clave] = implode("\n", Tienda::lineas($config[$clave])) ?: null;
        }

        $config['color_propio'] = $config['color'] === 'propio' ? strtoupper((string) $config['color_propio']) : null;

        // las coordenadas del local salen del enlace de Maps (se resuelven una vez, al cambiarlo)
        if ($config['mapa_url'] !== $actual['mapa_url'] || ($config['mapa_url'] && ! $actual['mapa_lat'])) {
            [$config['mapa_lat'], $config['mapa_lng']] = $config['mapa_url'] ? ($this->coordenadas($config['mapa_url']) ?? [null, null]) : [null, null];
        }
        $config['color_texto'] = $config['color'] === 'propio' ? $config['color_texto'] : null;
        $config['color_secundario'] = $config['color_secundario'] ? strtoupper($config['color_secundario']) : null;

        if ($request->boolean('con_banners')) {
            $config['banners'] = array_values(array_map(function (array $banner) use ($fotoNueva) {
                $destino = $banner['destino'] ?? 'ninguno';

                return [
                    'imagen' => ($banner['archivo'] ?? null) ? $fotoNueva($banner['archivo']) : $banner['imagen'],
                    'titulo' => filled($banner['titulo'] ?? null) ? trim($banner['titulo']) : null,
                    'destino' => $destino ?: 'ninguno',
                    'valor' => match ($destino) {
                        'categoria' => $banner['categoria'],
                        'url' => trim($banner['url']),
                        default => null,
                    },
                ];
            }, $datos['banners'] ?? []));
        }

        if ($request->boolean('con_preguntas')) {
            $config['preguntas'] = array_values(array_map(
                fn (array $p) => ['pregunta' => trim($p['pregunta']), 'respuesta' => trim($p['respuesta'])],
                $datos['preguntas'] ?? [],
            ));
        }

        $config['portada_estilo'] = $datos['portada_estilo'] ?? $actual['portada_estilo'];
        [$config['portada_imagen'], $config['portada_imagen_movil']] = match (true) {
            $request->hasFile('portada_imagen') => $portadaNueva($request->file('portada_imagen')),
            $request->boolean('portada_imagen_quitar') => [null, null],
            default => [$actual['portada_imagen'], $actual['portada_imagen_movil']],
        };

        if ($request->boolean('con_portada_fotos')) {
            // las que ya estaban conservan su versión para el celular; las nuevas se guardan en los dos tamaños
            $anteriores = collect($actual['portada_fotos'])->keyBy('imagen');
            $config['portada_fotos'] = array_values(array_map(function (array $foto) use ($portadaNueva, $anteriores) {
                if ($foto['archivo'] ?? null) {
                    [$imagen, $movil] = $portadaNueva($foto['archivo']);

                    return ['imagen' => $imagen, 'imagen_movil' => $movil];
                }

                return ['imagen' => $foto['imagen'], 'imagen_movil' => $anteriores[$foto['imagen']]['imagen_movil'] ?? null];
            }, $datos['portada_fotos'] ?? []));
        }

        // sin foto principal, la primera de las de más pasa a serlo
        if (! $config['portada_imagen'] && $config['portada_fotos']) {
            $primera = array_shift($config['portada_fotos']);
            [$config['portada_imagen'], $config['portada_imagen_movil']] = [$primera['imagen'], $primera['imagen_movil'] ?? null];
            $config['portada_fotos'] = array_values($config['portada_fotos']);
        }

        // texto por categoría: solo de categorías de la empresa y sin vacíos
        if (array_key_exists('categorias_texto', $datos)) {
            $ids = array_filter(array_map('strval', array_keys((array) $datos['categorias_texto'])), fn ($id) => Str::isUuid($id));
            $propias = Categoria::where('empresa_id', $request->user()->empresa_id)->whereIn('id', $ids)->pluck('id')->all();
            $config['categorias_texto'] = collect((array) $datos['categorias_texto'])
                ->only($propias)
                ->map(fn ($t) => trim((string) $t))
                ->filter()
                ->all();
        }
        // medición: de lo pegado queda solo el identificador
        foreach (array_keys(Medicion::HERRAMIENTAS) as $clave) {
            if (array_key_exists($clave, $datos)) {
                $config[$clave] = Medicion::extraer($clave, $datos[$clave]) ?: null;
            }
        }
        $config['favicon'] = match (true) {
            $request->hasFile('favicon') => $iconoNuevo($request->file('favicon')),
            $request->boolean('favicon_quitar') => null,
            default => $actual['favicon'],
        };

        return $config;
    }

    /**
     * Latitud y longitud de un enlace de Google Maps. Los enlaces de "Compartir" son cortos
     * (maps.app.goo.gl): se siguen sus redirecciones hasta el enlace largo, que sí trae las coordenadas.
     *
     * @return array{0: float, 1: float}|null
     */
    private function coordenadas(string $url): ?array
    {
        try {
            for ($salto = 0; $salto < 4; $salto++) {
                if ($coordenadas = Tienda::coordenadasDeMapa($url)) {
                    return $coordenadas;
                }

                $respuesta = Http::withOptions(['allow_redirects' => false])->timeout(5)->withUserAgent('Mozilla/5.0 (inkaPos)')->get($url);
                $siguiente = $respuesta->header('Location');

                if (! $respuesta->redirect() || ! $siguiente) {
                    return null;
                }

                $url = $siguiente;
            }
        } catch (\Throwable) {
            // sin internet o Google no respondió: la tienda funciona igual, solo sin coordenadas
        }

        return null;
    }

    /** Cambia cómo aparece un producto en la tienda: si se muestra, si va destacado y su descripción. */
    public function producto(Request $request, Producto $producto): RedirectResponse
    {
        $this->exigirAdicional($request);
        abort_unless($producto->empresa_id === $request->user()->empresa_id, 403);

        $datos = $request->validate([
            'en_tienda' => ['sometimes', 'boolean'],
            'destacado' => ['sometimes', 'boolean'],
            'descripcion' => ['sometimes', 'nullable', 'string', 'max:3000'],
        ], [
            'descripcion.max' => 'La descripción no puede pasar de 3000 caracteres.',
        ]);

        if (($datos['destacado'] ?? false) && ! $producto->destacado) {
            $destacados = Producto::where('empresa_id', $producto->empresa_id)->where('activo', true)->where('destacado', true)->count();

            if ($destacados >= CatalogoTiendaService::DESTACADOS) {
                return back()->with('error', 'Ya tienes '.CatalogoTiendaService::DESTACADOS.' productos destacados. Quita uno para destacar otro.');
            }

            // lo destacado se tiene que ver
            $datos['en_tienda'] = true;
        }

        // lo que se oculta de la tienda deja de estar destacado
        if (array_key_exists('en_tienda', $datos) && ! $datos['en_tienda']) {
            $datos['destacado'] = false;
        }

        if (array_key_exists('descripcion', $datos)) {
            $datos['descripcion'] = filled($datos['descripcion']) ? trim($datos['descripcion']) : null;
        }

        $producto->update($datos);

        $this->purgarTienda($request->user()->empresa, [$this->catalogo->url($producto)]);

        return back();
    }

    /**
     * La sección destacada de la portada: de dónde salen sus productos, cómo se titula y en qué
     * orden van los que el dueño marcó con la estrella.
     */
    public function destacados(Request $request): RedirectResponse
    {
        $this->exigirAdicional($request);
        $empresa = $request->user()->empresa;

        $datos = $request->validate([
            'origen' => ['sometimes', Rule::in(Tienda::ORIGENES)],
            'titulo' => ['sometimes', 'nullable', 'string', 'max:60'],
            'orden' => ['sometimes', 'array', 'max:'.CatalogoTiendaService::DESTACADOS],
            'orden.*' => ['uuid'],
        ], [
            'titulo.max' => 'El título no puede pasar de 60 caracteres.',
        ]);

        if (array_key_exists('origen', $datos) || array_key_exists('titulo', $datos)) {
            $config = Tienda::config($empresa);
            $config['destacados_origen'] = $datos['origen'] ?? $config['destacados_origen'];
            if (array_key_exists('titulo', $datos)) {
                $config['destacados_titulo'] = filled($datos['titulo']) ? trim($datos['titulo']) : null;
            }
            $empresa->update(['tienda_config' => $config]);
        }

        if (isset($datos['orden'])) {
            $this->ordenar(Producto::where('empresa_id', $empresa->id)->where('destacado', true), 'destacado_orden', $datos['orden']);
        }

        $this->purgarTienda($empresa->fresh());

        return back();
    }

    /** El orden en que las categorías salen en la tienda (menú, portada y filtros). */
    public function ordenarCategorias(Request $request): RedirectResponse
    {
        $this->exigirAdicional($request);
        $datos = $request->validate(['orden' => ['required', 'array', 'max:200'], 'orden.*' => ['uuid']]);

        $this->ordenar(Categoria::where('empresa_id', $request->user()->empresa_id), 'orden', $datos['orden']);
        $this->purgarTienda($request->user()->empresa);

        return back();
    }

    /** La foto propia de una categoría (reemplaza a la de sus productos en la tienda). */
    public function imagenCategoria(Request $request, Categoria $categoria, PortadaTiendaService $portada): RedirectResponse
    {
        $this->exigirAdicional($request);
        abort_unless($categoria->empresa_id === $request->user()->empresa_id, 403);

        $request->validate(['imagen' => ['required', 'image', 'max:8192']], [
            'imagen.image' => 'Sube una imagen (JPG, PNG o WebP).',
            'imagen.max' => 'La imagen no puede pasar de 8 MB.',
        ]);

        $anterior = $categoria->imagen_url;
        $categoria->update(['imagen_url' => $portada->guardarCategoria($request->file('imagen'), $request->user()->empresa)]);
        $portada->eliminar($anterior);
        $this->purgarTienda($request->user()->empresa);

        return back()->with('success', 'Foto de '.$categoria->nombre.' guardada.');
    }

    /** Quita la foto propia: la categoría vuelve a mostrar la de uno de sus productos. */
    public function quitarImagenCategoria(Request $request, Categoria $categoria, PortadaTiendaService $portada): RedirectResponse
    {
        $this->exigirAdicional($request);
        abort_unless($categoria->empresa_id === $request->user()->empresa_id, 403);

        $portada->eliminar($categoria->imagen_url);
        $categoria->update(['imagen_url' => null]);
        $this->purgarTienda($request->user()->empresa);

        return back();
    }

    /** Numera 1, 2, 3... las filas de la empresa en el orden recibido (los ids ajenos o repetidos se ignoran). */
    private function ordenar(Builder $propias, string $columna, array $ids): void
    {
        $posicion = 0;
        foreach (array_unique($ids) as $id) {
            if ((clone $propias)->where('id', $id)->update([$columna => $posicion + 1])) {
                $posicion++;
            }
        }
    }

    /** Pide a Cloudflare que olvide las páginas de la tienda que pudieron cambiar (en sus dos direcciones). */
    private function purgarTienda(Empresa $empresa, array $rutasExtra = []): void
    {
        if (! CloudflareService::configurado() || ! $empresa->tienda_slug) {
            return;
        }

        $rutas = ['/', '/catalogo', '/sitemap.xml', '/robots.txt', '/nosotros', '/politicas', '/preguntas-frecuentes', ...$rutasExtra];
        $rutas = [...$rutas, ...$this->catalogo->categorias($empresa)->pluck('url')->all()];

        $bases = array_filter(array_unique([rtrim((string) Tienda::urlDe($empresa), '/'), rtrim((string) Tienda::url($empresa->tienda_slug), '/')]));
        $urls = [];
        foreach ($bases as $base) {
            foreach ($rutas as $ruta) {
                $urls[] = $base.$ruta;
            }
        }

        app(CloudflareService::class)->purgar($urls);
    }
}
