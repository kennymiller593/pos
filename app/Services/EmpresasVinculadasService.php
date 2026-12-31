<?php

namespace App\Services;

use App\Exceptions\ErrorDeNegocio;
use App\Mail\InvitacionEmpresa;
use App\Models\Auditoria;
use App\Models\Empresa;
use App\Models\Rol;
use App\Models\Usuario;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Empresas vinculadas: una persona pasa de una empresa a otra sin cerrar sesión.
 *
 * El acceso se da por invitación: el administrador de una empresa escribe el correo de alguien que ya usa
 * inkaPos en otra empresa. Cuando esa persona acepta (o la plataforma acepta por ella) se le crea un usuario
 * en la empresa que invita, con el rol elegido (usuarios.es_invitado), unido a su cuenta de siempre por
 * usuario_vinculos.grupo_id. El usuario invitado lleva el mismo correo, no tiene contraseña utilizable y no
 * entra por la pantalla de ingreso: solo se llega a él con el selector "Empresa activa".
 */
class EmpresasVinculadasService
{
    /** Invitaciones que un mismo usuario puede enviar por hora. */
    public const MAX_INVITACIONES_HORA = 20;

    /** Días que vale el enlace del correo para crear la cuenta. */
    public const DIAS_ENLACE = 7;

    public function __construct(
        private readonly ImpersonacionService $impersonacion,
        private readonly SuscripcionService $suscripciones,
    ) {}

    /**
     * Cuentas de la misma persona en otras empresas, con la empresa cargada. Con $soloDisponibles quedan
     * las que hoy se pueden abrir: usuario activo y empresa activa.
     *
     * @return Collection<int, Usuario>
     */
    public function otras(Usuario $usuario, bool $soloDisponibles = true): Collection
    {
        $grupo = $this->grupoDe($usuario->id);
        if (! $grupo) {
            return collect();
        }

        return Usuario::query()
            ->whereIn('id', DB::table('usuario_vinculos')->where('grupo_id', $grupo)->select('usuario_id'))
            ->whereKeyNot($usuario->id)
            ->where('es_superadmin', false)
            ->with('empresa:id,razon_social,nombre_comercial,ruc,logo_url,activo')
            ->get()
            ->filter(fn (Usuario $u) => $u->empresa && (! $soloDisponibles || ($u->activo && $u->empresa->activo)))
            ->sortBy(fn (Usuario $u) => mb_strtolower($this->nombreEmpresa($u)))
            ->values();
    }

    /** Lo que necesita el selector del menú. Vacío mientras el soporte está dentro de la cuenta. */
    public function paraMenu(Request $request, Usuario $usuario): array
    {
        if ($usuario->es_superadmin || $this->impersonacion->activa($request)) {
            return [];
        }

        return $this->otras($usuario)->map(fn (Usuario $u) => [
            'usuario_id' => $u->id,
            'empresa' => $this->nombreEmpresa($u),
            'logo_url' => $u->empresa->logo_url,
        ])->all();
    }

    /**
     * El administrador de una empresa invita a alguien por correo. Si ya tiene cuenta en inkaPos la acepta en
     * su panel; si no, el correo lleva un enlace para crear su usuario en esta empresa.
     * Devuelve false si la invitación quedó guardada pero el correo no se pudo enviar.
     *
     * @throws ErrorDeNegocio
     */
    public function invitar(Usuario $admin, string $email, int $rolId): bool
    {
        $email = mb_strtolower(trim($email));
        if ($email === $admin->email) {
            throw new ErrorDeNegocio('Ese es tu propio correo.');
        }
        if (Usuario::where('empresa_id', $admin->empresa_id)->where('email', $email)->where('activo', true)->exists()) {
            throw new ErrorDeNegocio('Ese correo ya es de un usuario de esta empresa.');
        }

        $limite = "invitar-empresa:{$admin->id}";
        if (RateLimiter::tooManyAttempts($limite, self::MAX_INVITACIONES_HORA)) {
            throw new ErrorDeNegocio('Enviaste muchas invitaciones seguidas. Vuelve a probar más tarde.');
        }
        RateLimiter::hit($limite, 3600);

        // el invitado ocupa un lugar de usuario: se avisa ahora y se vuelve a comprobar al aceptar
        $this->suscripciones->verificarLimite($admin->empresa, 'usuarios');

        // del enlace solo se guarda la huella; volver a invitar lo renueva
        $token = Str::random(64);
        DB::table('invitaciones_empresa')->updateOrInsert(
            ['empresa_id' => $admin->empresa_id, 'email' => $email],
            ['rol_id' => $rolId, 'invitado_por' => $admin->id, 'creado_en' => now(), 'token_hash' => hash('sha256', $token)],
        );

        $rol = Rol::find($rolId)?->nombre;
        Auditoria::registrar($admin, 'usuario.invitado', 'empresa', $admin->empresa_id, ['correo' => $email, 'rol' => $rol]);

        $tieneCuenta = $this->cuentaDe($email) !== null;
        try {
            Mail::to($email)->send(new InvitacionEmpresa(
                empresa: $this->nombreEmpresa($admin),
                rol: $rol,
                invitadoPor: $admin->nombre_completo,
                url: $tieneCuenta ? route('mis-empresas.index') : route('invitacion.ver', $token),
                tieneCuenta: $tieneCuenta,
                diasVigencia: self::DIAS_ENLACE,
            ));
        } catch (\Throwable $e) {
            report($e);

            return false;
        }

        return true;
    }

    /** La cuenta con la que esa persona ya entra a inkaPos (null si ese correo todavía no se registró). */
    public function cuentaDe(string $email): ?Usuario
    {
        return Usuario::query()->where('email', $email)
            ->where('es_invitado', false)->where('es_superadmin', false)->where('activo', true)
            ->with('empresa')->first();
    }

    /**
     * La invitación del enlace que llegó por correo, con la empresa y el rol. Null si no existe o ya venció.
     *
     * @return array{id: string, email: string, empresa: string, logo_url: ?string, rol: string}|null
     */
    public function porEnlace(string $token): ?array
    {
        $f = DB::table('invitaciones_empresa as i')
            ->join('empresas as e', 'e.id', '=', 'i.empresa_id')
            ->join('roles as r', 'r.id', '=', 'i.rol_id')
            ->where('i.token_hash', hash('sha256', $token))
            ->where('i.creado_en', '>=', now()->subDays(self::DIAS_ENLACE))
            ->where('e.activo', true)
            ->first(['i.id', 'i.email', 'e.razon_social', 'e.nombre_comercial', 'e.logo_url', 'r.nombre as rol']);

        return $f ? ['id' => $f->id, 'email' => $f->email, 'empresa' => $f->nombre_comercial ?: $f->razon_social, 'logo_url' => $f->logo_url, 'rol' => $f->rol] : null;
    }

    /**
     * Quien no tenía cuenta la crea desde el enlace del correo: queda como usuario de la empresa que lo invitó.
     *
     * @throws ErrorDeNegocio
     */
    public function registrarPorEnlace(string $token, string $nombre, string $password): Usuario
    {
        $datos = $this->porEnlace($token);
        if (! $datos) {
            throw new ErrorDeNegocio('El enlace no es válido o ya venció. Pide que te inviten otra vez.');
        }

        $usuario = DB::transaction(function () use ($datos, $nombre, $password) {
            $inv = DB::table('invitaciones_empresa')->where('id', $datos['id'])->lockForUpdate()->first();
            if (! $inv) {
                throw new ErrorDeNegocio('Esa invitación ya se usó.');
            }
            if (Usuario::where('email', $inv->email)->where(fn ($q) => $q->where('es_invitado', false)->orWhere('empresa_id', $inv->empresa_id))->exists()) {
                throw new ErrorDeNegocio('Ya hay una cuenta con ese correo. Ingresa con ella y acepta la invitación en «Mis empresas».');
            }
            $this->suscripciones->verificarLimite(Empresa::findOrFail($inv->empresa_id), 'usuarios');

            $usuario = Usuario::create([
                'empresa_id' => $inv->empresa_id,
                'rol_id' => $inv->rol_id,
                'email' => $inv->email,
                'password_hash' => $password,
                'nombre_completo' => $nombre,
                'activo' => true,
                // el enlace llegó a ese buzón: el correo ya está confirmado
                'email_verificado_en' => now(),
            ]);
            DB::table('invitaciones_empresa')->where('id', $inv->id)->delete();

            return $usuario;
        });

        Auditoria::registrar($usuario, 'usuario.invitacion_aceptada', 'usuario', $usuario->id, ['usuario' => $usuario->nombre_completo, 'correo' => $usuario->email, 'acepto' => 'creó su cuenta desde el correo']);

        return $usuario;
    }

    /** El administrador retira una invitación que todavía no se aceptó. */
    public function cancelar(Usuario $admin, string $invitacionId): void
    {
        $inv = DB::table('invitaciones_empresa')->where('id', $invitacionId)->where('empresa_id', $admin->empresa_id)->first();
        if (! $inv) {
            return;
        }
        DB::table('invitaciones_empresa')->where('id', $inv->id)->delete();
        Auditoria::registrar($admin, 'usuario.invitacion_cancelada', 'empresa', $admin->empresa_id, ['correo' => $inv->email]);
    }

    /**
     * Invitaciones pendientes. Con $empresaId, las que envió esa empresa; con $email, las que recibió ese
     * correo; sin nada, todas (panel de la plataforma). Cada una trae la empresa que invita, el rol, quién
     * invitó y la cuenta que la aceptaría (null si nadie usa inkaPos con ese correo).
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function invitaciones(?string $empresaId = null, ?string $email = null): Collection
    {
        $filas = DB::table('invitaciones_empresa as i')
            ->join('empresas as e', 'e.id', '=', 'i.empresa_id')
            ->join('roles as r', 'r.id', '=', 'i.rol_id')
            ->leftJoin('usuarios as u', 'u.id', '=', 'i.invitado_por')
            ->when($empresaId, fn ($q) => $q->where('i.empresa_id', $empresaId))
            ->when($email, fn ($q) => $q->where('i.email', $email)->where('e.activo', true))
            ->orderByDesc('i.creado_en')
            ->get(['i.id', 'i.email', 'i.creado_en', 'e.razon_social', 'e.nombre_comercial', 'e.ruc', 'e.logo_url', 'r.nombre as rol', 'u.nombre_completo as invitado_por']);

        $cuentas = Usuario::query()->whereIn('email', $filas->pluck('email')->unique())
            ->where('es_invitado', false)->where('es_superadmin', false)->where('activo', true)
            ->with('empresa:id,razon_social,nombre_comercial')->get()->keyBy('email');

        return $filas->map(fn ($f) => [
            'id' => $f->id,
            'email' => $f->email,
            'empresa' => $f->nombre_comercial ?: $f->razon_social,
            'ruc' => $f->ruc,
            'logo_url' => $f->logo_url,
            'rol' => $f->rol,
            'invitado_por' => $f->invitado_por,
            'fecha' => Carbon::parse($f->creado_en)->timezone(config('app.timezone'))->format('d/m/Y H:i'),
            'cuenta' => ($c = $cuentas->get($f->email)) ? ['nombre' => $c->nombre_completo, 'empresa' => $this->nombreEmpresa($c)] : null,
        ]);
    }

    /** Cuántas invitaciones esperan respuesta de este usuario (para el aviso del menú). */
    public function pendientesDe(Request $request, Usuario $usuario): int
    {
        if ($usuario->es_superadmin || $this->impersonacion->activa($request)) {
            return 0;
        }

        return DB::table('invitaciones_empresa as i')->join('empresas as e', 'e.id', '=', 'i.empresa_id')
            ->where('i.email', $usuario->email)->where('e.activo', true)->count();
    }

    /**
     * La persona invitada acepta: desde ahora puede pasar a esa empresa.
     *
     * @throws ErrorDeNegocio
     */
    public function aceptar(Usuario $usuario, string $invitacionId): Usuario
    {
        if ($usuario->es_superadmin) {
            throw new ErrorDeNegocio('La cuenta de la plataforma no entra a empresas por invitación.');
        }
        $inv = DB::table('invitaciones_empresa')->where('id', $invitacionId)->where('email', $usuario->email)->first();
        if (! $inv) {
            throw new ErrorDeNegocio('Esa invitación ya no está disponible.');
        }

        return $this->darAcceso($usuario, $inv, $usuario);
    }

    /**
     * La plataforma acepta la invitación en nombre de la persona invitada.
     *
     * @throws ErrorDeNegocio
     */
    public function aceptarDesdePlataforma(Usuario $superadmin, string $invitacionId): Usuario
    {
        $inv = DB::table('invitaciones_empresa')->where('id', $invitacionId)->first();
        if (! $inv) {
            throw new ErrorDeNegocio('Esa invitación ya no está disponible.');
        }
        $cuenta = $this->cuentaDe($inv->email);
        if (! $cuenta) {
            throw new ErrorDeNegocio("Nadie usa inkaPos con el correo {$inv->email}: primero tiene que tener su cuenta.");
        }

        return $this->darAcceso($cuenta, $inv, $superadmin);
    }

    /** La persona invitada (o la plataforma) descarta la invitación. */
    public function rechazar(Usuario $actor, string $invitacionId): void
    {
        $inv = DB::table('invitaciones_empresa')->where('id', $invitacionId)
            ->when(! $actor->es_superadmin, fn ($q) => $q->where('email', $actor->email))->first();
        if (! $inv) {
            return;
        }
        DB::table('invitaciones_empresa')->where('id', $inv->id)->delete();
        // queda en la auditoría de la empresa que invitó, a nombre de quien envió la invitación
        try {
            Auditoria::create([
                'empresa_id' => $inv->empresa_id, 'usuario_id' => $inv->invitado_por,
                'accion' => 'usuario.invitacion_rechazada', 'entidad' => 'empresa', 'entidad_id' => $inv->empresa_id,
                'detalle' => ['correo' => $inv->email, 'por' => $actor->es_superadmin ? 'la plataforma' : 'el invitado'],
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Crea (o reactiva) el usuario invitado en la empresa que invita y lo une a la cuenta de la persona. */
    private function darAcceso(Usuario $cuenta, object $inv, Usuario $actor): Usuario
    {
        $empresa = Empresa::find($inv->empresa_id);
        if (! $empresa?->activo) {
            throw new ErrorDeNegocio('La empresa que invitó está desactivada.');
        }
        if ($empresa->id === $cuenta->empresa_id) {
            throw new ErrorDeNegocio('Ya trabajas en esa empresa.');
        }

        $invitado = DB::transaction(function () use ($cuenta, $inv, $empresa) {
            // dos aceptaciones a la vez no dejan grupos a medias
            Usuario::query()->whereKey($cuenta->id)->lockForUpdate()->get(['id']);
            $grupo = $this->grupoDe($cuenta->id, bloquear: true);

            $existente = Usuario::where('empresa_id', $empresa->id)->where('email', $inv->email)->first();
            if ($existente && (! $existente->es_invitado || $existente->activo)) {
                throw new ErrorDeNegocio('Ese correo ya es de un usuario de esa empresa.');
            }
            if ($grupo && Usuario::whereIn('id', DB::table('usuario_vinculos')->where('grupo_id', $grupo)->select('usuario_id'))
                ->where('empresa_id', $empresa->id)->where('activo', true)->exists()) {
                throw new ErrorDeNegocio('Ya tienes acceso a esa empresa.');
            }

            $this->suscripciones->verificarLimite($empresa, 'usuarios');

            // un invitado que había salido vuelve con su mismo usuario (conserva su historial)
            $invitado = $existente ?? new Usuario(['empresa_id' => $empresa->id, 'email' => $inv->email]);
            $invitado->fill([
                'rol_id' => $inv->rol_id,
                'nombre_completo' => $cuenta->nombre_completo,
                'activo' => true,
                'email_verificado_en' => now(),
                // nadie entra con esta contraseña: el acceso es por el selector de empresa
                'password_hash' => Str::random(64),
            ]);
            // ya conoce el sistema por su otra empresa: no se le repite el recorrido de bienvenida
            $invitado->forceFill(['es_invitado' => true, 'recorrido_visto_en' => $invitado->recorrido_visto_en ?? now()])->save();

            $grupo ??= (string) Str::uuid();
            foreach ([$cuenta->id, $invitado->id] as $id) {
                DB::table('usuario_vinculos')->updateOrInsert(['usuario_id' => $id], ['grupo_id' => $grupo]);
            }
            DB::table('invitaciones_empresa')->where('id', $inv->id)->delete();

            return $invitado;
        });

        $invitado->setRelation('empresa', $empresa);
        $cuenta->loadMissing('empresa');
        $por = $actor->es_superadmin ? 'la plataforma' : 'el invitado';
        Auditoria::registrar($invitado, 'usuario.invitacion_aceptada', 'usuario', $invitado->id, ['usuario' => $invitado->nombre_completo, 'correo' => $invitado->email, 'viene_de' => $this->nombreEmpresa($cuenta), 'acepto' => $por]);
        Auditoria::registrar($cuenta, 'cuenta.empresa_vinculada', 'usuario', $invitado->id, ['empresa' => $this->nombreEmpresa($invitado), 'acepto' => $por]);

        return $invitado;
    }

    /**
     * De qué empresa viene cada usuario invitado (para la lista de Usuarios).
     *
     * @param  array<int, string>  $invitadoIds
     * @return array<string, string> id del invitado => nombre de la empresa de su cuenta principal
     */
    public function origenes(array $invitadoIds): array
    {
        if (! $invitadoIds) {
            return [];
        }

        return DB::table('usuario_vinculos as v')
            ->join('usuario_vinculos as o', 'o.grupo_id', '=', 'v.grupo_id')
            ->join('usuarios as u', fn ($j) => $j->on('u.id', '=', 'o.usuario_id')->where('u.es_invitado', false))
            ->join('empresas as e', 'e.id', '=', 'u.empresa_id')
            ->whereIn('v.usuario_id', $invitadoIds)
            ->selectRaw("v.usuario_id, COALESCE(NULLIF(e.nombre_comercial, ''), e.razon_social) AS empresa")
            ->pluck('empresa', 'usuario_id')->all();
    }

    /**
     * La persona deja una empresa a la que entró por invitación: su usuario de allá queda desactivado.
     *
     * @throws ErrorDeNegocio
     */
    public function quitar(Usuario $usuario, string $usuarioId): Usuario
    {
        $otra = $this->otras($usuario, soloDisponibles: false)->firstWhere('id', $usuarioId);
        if (! $otra) {
            throw new ErrorDeNegocio('Esa empresa ya no está en tu lista.');
        }
        if (! $otra->es_invitado) {
            throw new ErrorDeNegocio('Esa es tu cuenta principal: no se quita de la lista.');
        }
        if ($this->esUnicoAdmin($otra)) {
            throw new ErrorDeNegocio('Eres el único administrador de esa empresa: no puedes salir de ella.');
        }

        DB::transaction(function () use ($usuario, $otra) {
            $grupo = $this->grupoDe($usuario->id, bloquear: true);
            DB::table('usuario_vinculos')->where('usuario_id', $otra->id)->delete();
            // un grupo de una sola cuenta ya no vincula nada
            if ($grupo && DB::table('usuario_vinculos')->where('grupo_id', $grupo)->count() < 2) {
                DB::table('usuario_vinculos')->where('grupo_id', $grupo)->delete();
            }
            $otra->update(['activo' => false]);
        });

        Auditoria::registrar($otra, 'usuario.invitado_salio', 'usuario', $otra->id, ['usuario' => $otra->nombre_completo, 'correo' => $otra->email]);
        Auditoria::registrar($usuario, 'cuenta.empresa_desvinculada', 'usuario', $otra->id, ['empresa' => $this->nombreEmpresa($otra)]);

        return $otra;
    }

    /** Si el usuario es administrador de su empresa y no hay otro administrador activo en ella. */
    public function esUnicoAdmin(Usuario $usuario): bool
    {
        $admin = (int) Rol::where('codigo', 'admin')->value('id');

        return (int) $usuario->rol_id === $admin
            && ! Usuario::where('empresa_id', $usuario->empresa_id)->where('rol_id', $admin)->where('activo', true)->whereKeyNot($usuario->id)->exists();
    }

    /**
     * La persona crea otra empresa suya desde "Mis empresas": nace con su prueba gratuita, sucursal y caja, y con un
     * usuario administrador unido a su cuenta de siempre (mismo correo, sin contraseña propia: se entra con el
     * selector "Empresa activa", igual que a una empresa a la que la invitaron).
     */
    public function crearEmpresa(Usuario $cuenta, array $datos, AltaEmpresaService $alta): Usuario
    {
        $nuevo = DB::transaction(function () use ($cuenta, $datos, $alta) {
            Usuario::query()->whereKey($cuenta->id)->lockForUpdate()->get(['id']);
            $grupo = $this->grupoDe($cuenta->id, bloquear: true);

            [$empresa, $sucursal] = $alta->crear($datos);

            $nuevo = new Usuario([
                'empresa_id' => $empresa->id,
                'sucursal_id' => $sucursal->id,
                'rol_id' => Rol::where('codigo', 'admin')->value('id'),
                'email' => $cuenta->email,
                'nombre_completo' => $cuenta->nombre_completo,
                'activo' => true,
                // nadie entra con esta contraseña: el acceso es por el selector de empresa
                'password_hash' => Str::random(64),
            ]);
            $nuevo->forceFill(['es_invitado' => true, 'email_verificado_en' => now(), 'recorrido_visto_en' => now()])->save();

            $grupo ??= (string) Str::uuid();
            foreach ([$cuenta->id, $nuevo->id] as $id) {
                DB::table('usuario_vinculos')->updateOrInsert(['usuario_id' => $id], ['grupo_id' => $grupo]);
            }

            $nuevo->setRelation('empresa', $empresa);

            return $nuevo;
        });

        $cuenta->loadMissing('empresa');
        Auditoria::registrar($nuevo, 'empresa.creada_desde_cuenta', 'empresa', $nuevo->empresa_id, ['empresa' => $this->nombreEmpresa($nuevo), 'ruc' => $nuevo->empresa->ruc, 'creada_por' => $cuenta->email, 'desde' => $this->nombreEmpresa($cuenta)]);
        Auditoria::registrar($cuenta, 'cuenta.empresa_creada', 'empresa', $nuevo->empresa_id, ['empresa' => $this->nombreEmpresa($nuevo), 'ruc' => $nuevo->empresa->ruc]);

        return $nuevo;
    }

    /**
     * Pasa la sesión a la cuenta vinculada de otra empresa.
     *
     * @throws ErrorDeNegocio
     */
    public function cambiar(Request $request, Usuario $usuario, string $usuarioId): Usuario
    {
        if ($usuario->es_superadmin || $this->impersonacion->activa($request)) {
            throw new ErrorDeNegocio('Desde una sesión de soporte no se cambia de empresa.');
        }

        $destino = $this->otras($usuario)->firstWhere('id', $usuarioId);
        if (! $destino) {
            throw new ErrorDeNegocio('Ya no tienes acceso a esa empresa.');
        }

        Auditoria::registrar($usuario, 'cuenta.cambio_empresa', 'usuario', $destino->id, ['a' => $this->nombreEmpresa($destino)]);
        Auditoria::registrar($destino, 'cuenta.ingreso_desde_empresa', 'usuario', $usuario->id, ['desde' => $this->nombreEmpresa($usuario), 'cuenta' => $usuario->email]);

        Auth::guard('web')->login($destino);
        $request->session()->regenerate();
        // lo que se eligió en la empresa anterior no vale en esta
        $request->session()->forget(['sucursal_activa_id', 'url.intended']);

        return $destino;
    }

    /**
     * Retira a un usuario de su grupo cuando otra persona le cambió el correo o la contraseña: quien fija esas
     * credenciales podría entrar como él y, por el selector, llegar a empresas que no son suyas. Para volver
     * a tener el acceso hace falta una invitación nueva. Devuelve true si había algo que retirar.
     */
    public function soltar(Usuario $usuario, Usuario $actor, string $motivo): bool
    {
        $miembros = DB::transaction(function () use ($usuario) {
            $grupo = $this->grupoDe($usuario->id, bloquear: true);
            if (! $grupo) {
                return [];
            }
            $miembros = DB::table('usuario_vinculos')->where('grupo_id', $grupo)->pluck('usuario_id')->all();
            DB::table('usuario_vinculos')->where('usuario_id', $usuario->id)->delete();
            if (DB::table('usuario_vinculos')->where('grupo_id', $grupo)->count() < 2) {
                DB::table('usuario_vinculos')->where('grupo_id', $grupo)->delete();
            }

            return $miembros;
        });
        $retirado = $miembros !== [];

        // quien ya había pasado a otra empresa con esta cuenta no se queda dentro (solo con sesiones en base de datos)
        if ($retirado && config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))->whereIn('user_id', $miembros)->where('user_id', '!=', $actor->id)->delete();
        }

        if ($retirado) {
            Auditoria::registrar($actor, 'cuenta.vinculos_retirados', 'usuario', $usuario->id, ['usuario' => $usuario->nombre_completo, 'motivo' => $motivo]);
        }

        return $retirado;
    }

    public function nombreEmpresa(Usuario $usuario): string
    {
        return (string) ($usuario->empresa?->nombre_comercial ?: $usuario->empresa?->razon_social);
    }

    private function grupoDe(string $usuarioId, bool $bloquear = false): ?string
    {
        return DB::table('usuario_vinculos')->where('usuario_id', $usuarioId)->when($bloquear, fn ($q) => $q->lockForUpdate())->value('grupo_id');
    }
}
