<?php

namespace App\Services;

use App\Exceptions\ErrorDeNegocio;
use App\Models\Auditoria;
use App\Models\Usuario;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Empresas vinculadas: una persona con usuario en varias empresas pasa de una a otra sin cerrar sesión.
 *
 * Cada empresa conserva su propio usuario (rol, permisos, sucursal y caja); lo único que se guarda es que
 * esos usuarios son de la misma persona (usuario_vinculos.grupo_id). Para vincular hay que demostrar que la
 * otra cuenta es propia, con su correo y su contraseña: que dos cuentas tengan el mismo correo no alcanza,
 * porque el administrador de una empresa puede crear un usuario con el correo de quien quiera.
 *
 * Además las dos cuentas necesitan una contraseña creada por su dueño (usuarios.password_propia_en): la que
 * puso el administrador al crear al usuario la conoce él, y con ella pasaría a las otras empresas de esa
 * persona. Por lo mismo, cuando alguien más fija la contraseña o el correo, o se recupera por correo, el
 * vínculo se suelta y hay que volver a agregarlo.
 */
class EmpresasVinculadasService
{
    /** Intentos fallidos de vincular antes de tener que esperar. */
    public const MAX_INTENTOS = 5;

    public const MINUTOS_ESPERA = 10;

    public function __construct(private readonly ImpersonacionService $impersonacion) {}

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
     * Vincula la cuenta de otra empresa, identificada con su correo y contraseña.
     *
     * @throws ErrorDeNegocio
     */
    public function vincular(Usuario $usuario, string $email, string $password): Usuario
    {
        if ($usuario->es_superadmin) {
            throw new ErrorDeNegocio('La cuenta de la plataforma no se vincula con empresas.');
        }

        if (! $usuario->password_propia_en) {
            throw new ErrorDeNegocio('Primero crea tu contraseña propia en esta empresa.');
        }

        $email = mb_strtolower(trim($email));
        // dos topes: por quien prueba y por la cuenta que se intenta abrir (aunque prueben desde varias cuentas).
        // No se borran al acertar: si no, vincular y quitar una cuenta propia daría intentos sin fin.
        $limites = ["vincular-empresa:{$usuario->id}", 'vincular-destino:'.sha1($email)];
        foreach ($limites as $limite) {
            if (RateLimiter::tooManyAttempts($limite, self::MAX_INTENTOS)) {
                $minutos = (int) ceil(RateLimiter::availableIn($limite) / 60);
                throw new ErrorDeNegocio("Demasiados intentos. Vuelve a probar en {$minutos} min.");
            }
        }

        // se comparan todas las cuentas activas con ese correo: el mismo mensaje sirve para "no existe" y "clave errada"
        $candidatas = Usuario::query()
            ->where('email', $email)
            ->where('activo', true)
            ->where('es_superadmin', false)
            ->whereKeyNot($usuario->id)
            ->with('empresa:id,razon_social,nombre_comercial,activo')
            ->get();
        $otra = $candidatas->first(fn (Usuario $u) => Hash::check($password, (string) $u->password_hash));

        if (! $otra) {
            if ($candidatas->isEmpty()) {
                // mismo trabajo que comparar una clave: el tiempo de respuesta no delata si el correo existe
                Hash::make($password);
            }
            foreach ($limites as $limite) {
                RateLimiter::hit($limite, self::MINUTOS_ESPERA * 60);
            }
            throw new ErrorDeNegocio('El correo o la contraseña no coinciden con una cuenta activa de otra empresa.');
        }

        if ($otra->empresa_id === $usuario->empresa_id) {
            throw new ErrorDeNegocio('Esa cuenta es de esta misma empresa. Aquí se agregan cuentas de otras empresas.');
        }
        if (! $otra->empresa?->activo) {
            throw new ErrorDeNegocio('La empresa de esa cuenta está desactivada.');
        }
        if (! $otra->password_propia_en) {
            throw new ErrorDeNegocio('En esa empresa todavía usas una contraseña que no creaste tú. Entra a ella con ese correo, abre "Mis empresas", crea tu contraseña y vuelve a agregarla aquí.');
        }

        DB::transaction(function () use ($usuario, $otra) {
            // se bloquean las dos cuentas (en orden fijo): dos vinculaciones a la vez no dejan grupos a medias
            Usuario::query()->whereIn('id', [$usuario->id, $otra->id])->orderBy('id')->lockForUpdate()->get(['id']);

            $mio = $this->grupoDe($usuario->id, bloquear: true);
            $suyo = $this->grupoDe($otra->id, bloquear: true);

            if ($mio && $mio === $suyo) {
                throw new ErrorDeNegocio('Esa empresa ya está en tu lista.');
            }

            // en un grupo hay una sola cuenta por empresa: si no, el selector no sabría a cuál entrar
            $empresas = Usuario::query()
                ->whereIn('id', DB::table('usuario_vinculos')->whereIn('grupo_id', array_filter([$mio, $suyo]))->select('usuario_id'))
                ->orWhereIn('id', [$usuario->id, $otra->id])
                ->pluck('empresa_id');
            if ($empresas->count() !== $empresas->unique()->count()) {
                throw new ErrorDeNegocio('Ya tienes vinculada otra cuenta de esa empresa. Quítala primero.');
            }

            $grupo = $mio ?? $suyo ?? (string) Str::uuid();
            if ($suyo && $suyo !== $grupo) {
                DB::table('usuario_vinculos')->where('grupo_id', $suyo)->update(['grupo_id' => $grupo]);
            }
            foreach ([$usuario->id, $otra->id] as $id) {
                DB::table('usuario_vinculos')->updateOrInsert(['usuario_id' => $id], ['grupo_id' => $grupo]);
            }
        });

        Auditoria::registrar($usuario, 'cuenta.empresa_vinculada', 'usuario', $otra->id, ['empresa' => $this->nombreEmpresa($otra), 'cuenta' => $otra->email]);
        Auditoria::registrar($otra, 'cuenta.empresa_vinculada', 'usuario', $usuario->id, ['empresa' => $this->nombreEmpresa($usuario), 'cuenta' => $usuario->email, 'desde' => 'la otra empresa']);

        return $otra;
    }

    /**
     * Quita de la lista la cuenta de otra empresa. Esa cuenta sigue existiendo y entra con su correo de siempre.
     *
     * @throws ErrorDeNegocio
     */
    public function quitar(Usuario $usuario, string $usuarioId): Usuario
    {
        $otra = $this->otras($usuario, soloDisponibles: false)->firstWhere('id', $usuarioId);
        if (! $otra) {
            throw new ErrorDeNegocio('Esa empresa ya no está en tu lista.');
        }

        DB::transaction(function () use ($usuario, $otra) {
            $grupo = $this->grupoDe($usuario->id, bloquear: true);
            DB::table('usuario_vinculos')->where('usuario_id', $otra->id)->delete();
            // un grupo de una sola cuenta ya no vincula nada
            if ($grupo && DB::table('usuario_vinculos')->where('grupo_id', $grupo)->count() < 2) {
                DB::table('usuario_vinculos')->where('grupo_id', $grupo)->delete();
            }
        });

        Auditoria::registrar($usuario, 'cuenta.empresa_desvinculada', 'usuario', $otra->id, ['empresa' => $this->nombreEmpresa($otra), 'cuenta' => $otra->email]);
        Auditoria::registrar($otra, 'cuenta.empresa_desvinculada', 'usuario', $usuario->id, ['empresa' => $this->nombreEmpresa($usuario), 'cuenta' => $usuario->email, 'desde' => 'la otra empresa']);

        return $otra;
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
        if (! $usuario->password_propia_en || ! $destino->password_propia_en) {
            throw new ErrorDeNegocio('Antes de cambiar de empresa crea tu contraseña propia en "Mis empresas".');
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
     * Retira a un usuario de su grupo cuando otra persona le cambió el correo o la contraseña, o cuando se
     * recuperó por correo: quien fija esas credenciales podría entrar como él y, por el selector, llegar a
     * empresas que no son suyas. El dueño de la cuenta la vuelve a vincular con su contraseña nueva.
     * Devuelve true si había algo que retirar.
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

    /**
     * El usuario cambia la contraseña que le dieron por una que solo él conoce. Hace falta para vincular empresas.
     *
     * @throws ErrorDeNegocio
     */
    public function crearPasswordPropia(Usuario $usuario, string $actual, string $nueva): void
    {
        $limite = "password-propia:{$usuario->id}";
        if (RateLimiter::tooManyAttempts($limite, self::MAX_INTENTOS)) {
            $minutos = (int) ceil(RateLimiter::availableIn($limite) / 60);
            throw new ErrorDeNegocio("Demasiados intentos. Vuelve a probar en {$minutos} min.");
        }
        if (! Hash::check($actual, (string) $usuario->password_hash)) {
            RateLimiter::hit($limite, self::MINUTOS_ESPERA * 60);
            throw new ErrorDeNegocio('La contraseña actual no es correcta.');
        }
        if ($actual === $nueva) {
            throw new ErrorDeNegocio('La contraseña nueva tiene que ser distinta de la actual.');
        }

        $usuario->password_hash = $nueva;
        $usuario->password_propia_en = now();
        $usuario->save();

        Auditoria::registrar($usuario, 'cuenta.password_propia', 'usuario', $usuario->id, ['usuario' => $usuario->nombre_completo]);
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
