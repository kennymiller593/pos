<?php

namespace App\Services\Pse;

use App\Models\Empresa;
use App\Models\PlataformaAjuste;
use Greenter\Zip\ZipFly;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

/**
 * QPSE (qpse.pe): firma los XML con el certificado del PSE Vida Software S.A.C. API REST, docs.qpse.pe.
 *  - La cuenta de la plataforma tiene un API token: con él se registran las empresas (una por RUC).
 *  - Cada empresa recibe un usuario y una clave; con ellos se pide un token "CPE" que dura un tiempo y es el
 *    que firma. Pedir un token nuevo invalida el anterior: por eso se guarda uno por empresa y se renueva
 *    de a uno (con candado), nunca en paralelo.
 *  - Hay un servidor de pruebas (demo) y otro de producción; la empresa vive en uno u otro.
 */
class QpseProveedor implements ProveedorPse
{
    public const CODIGO = 'qpse';

    /** Clave en plataforma_ajustes donde el superadmin guarda el API token de la cuenta (cifrado). */
    public const AJUSTE = 'pse_qpse';

    /** Plan "por comprobante": las empresas consumen firmas del paquete de la cuenta, sin costo fijo por RUC. */
    private const PLAN_CONSUMO = '01';

    public function codigo(): string
    {
        return self::CODIGO;
    }

    public function nombre(): string
    {
        return 'QPSE';
    }

    public function datosAlta(): array
    {
        return ['razon_social' => 'VIDA SOFTWARE S.A.C.', 'ruc' => '20600337832'];
    }

    public function configurado(): bool
    {
        return filled($this->tokenCuenta());
    }

    public function probar(): array
    {
        return ['empresas' => count($this->listarEmpresas())];
    }

    public function registrarEmpresa(Empresa $empresa): array
    {
        $respuesta = $this->pedir(fn () => $this->cuenta()->post($this->url('demo').'/api/empresa/crear', [
            'ruc' => $empresa->ruc,
            'tipo_de_plan' => self::PLAN_CONSUMO,
        ]));

        // si el RUC ya estaba en la cuenta (alta repetida) se recuperan sus credenciales en vez de fallar
        if (! $respuesta->successful() && ! str_contains(mb_strtolower($this->mensaje($respuesta)), 'registrada en su cuenta')) {
            throw new ErrorPse('QPSE no registró la empresa: '.$this->mensaje($respuesta), false);
        }

        return $this->datosDe($empresa);
    }

    public function pasarAProduccion(Empresa $empresa): array
    {
        $actual = $this->datosDe($empresa);

        if ($actual['entorno'] !== 'produccion') {
            $respuesta = $this->pedir(fn () => $this->cuenta()->post($this->url('produccion').'/api/empresa/produccion', [
                'external_id' => $actual['external_id'],
                'plan_type' => self::PLAN_CONSUMO,
            ]));

            if (! $respuesta->successful() && ! str_contains(mb_strtolower($this->mensaje($respuesta)), 'ya se encuentra en producc')) {
                throw new ErrorPse('QPSE no pasó la empresa a producción: '.$this->mensaje($respuesta), false);
            }

            $actual = $this->datosDe($empresa);
        }

        Cache::forget($this->claveToken($empresa));

        return $actual;
    }

    public function firmar(Empresa $empresa, string $nombre, string $xml): XmlFirmado
    {
        $cuerpo = ['xml_filename' => $nombre, 'xml_content_base64' => base64_encode($xml)];
        $url = $this->url((string) $empresa->pse_entorno).'/api/cpe/generar';

        $respuesta = $this->pedir(fn () => $this->conToken($empresa)->post($url, $cuerpo));

        // token vencido o invalidado por otro proceso: se renueva una vez y se repite
        if ($respuesta->status() === 401) {
            Cache::forget($this->claveToken($empresa));
            $respuesta = $this->pedir(fn () => $this->conToken($empresa)->post($url, $cuerpo));
        }

        $firmado = $respuesta->successful() && $respuesta->json('success') ? $this->contenido((string) $respuesta->json('xml')) : null;

        if ($firmado === null) {
            // 5xx sin explicación = caída del PSE (se reintenta); con mensaje (sin saldo, sin alta, duplicado) no se arregla solo
            $mensaje = $this->mensaje($respuesta);
            $pasajero = $respuesta->status() === 429 || ($respuesta->serverError() && $mensaje === '');

            throw new ErrorPse('El PSE no firmó el comprobante'.($mensaje !== '' ? ': '.$mensaje : ' (sin respuesta).'), $pasajero);
        }

        return new XmlFirmado($firmado, $respuesta->json('external_id'));
    }

    /** @return list<array<string, mixed>> empresas de la cuenta tal como las devuelve QPSE */
    public function listarEmpresas(): array
    {
        $respuesta = $this->pedir(fn () => $this->cuenta()->get($this->url('demo').'/api/empresas'));

        if (! $respuesta->successful()) {
            throw new ErrorPse($respuesta->status() === 401
                ? 'QPSE rechazó el token de la cuenta. Revísalo en Superadmin → Firma PSE.'
                : 'QPSE no respondió la lista de empresas: '.$this->mensaje($respuesta), $respuesta->serverError());
        }

        return array_values((array) $respuesta->json('data', []));
    }

    /** El registro de la empresa en la cuenta, en nuestro formato. */
    private function datosDe(Empresa $empresa): array
    {
        $fila = collect($this->listarEmpresas())->firstWhere('ruc', $empresa->ruc);

        if (! $fila || blank($fila['username'] ?? null) || blank($fila['password'] ?? null)) {
            throw new ErrorPse("QPSE no devolvió las credenciales del RUC {$empresa->ruc}.", false);
        }

        return [
            'usuario' => (string) $fila['username'],
            'clave' => (string) $fila['password'],
            'external_id' => $fila['external_id'] ?? null,
            'entorno' => ($fila['environment'] ?? 'demo') === 'production' ? 'produccion' : 'demo',
        ];
    }

    /** Pedido autenticado con el token CPE de la empresa (guardado mientras dure; se obtiene de a uno). */
    private function conToken(Empresa $empresa): PendingRequest
    {
        $clave = $this->claveToken($empresa);
        $token = Cache::get($clave);

        if (! $token) {
            $token = Cache::lock($clave.'.candado', 20)->block(15, function () use ($empresa, $clave) {
                // otro proceso pudo obtenerlo mientras se esperaba el candado
                if ($ya = Cache::get($clave)) {
                    return $ya;
                }

                if (blank($empresa->pse_usuario) || blank($empresa->pse_clave)) {
                    throw new ErrorPse('La empresa no tiene credenciales del PSE. Regístrala desde el superadmin.', false);
                }

                $respuesta = $this->pedir(fn () => $this->base()->post($this->url((string) $empresa->pse_entorno).'/api/auth/cpe/token', [
                    'username' => $empresa->pse_usuario,
                    'password' => $empresa->pse_clave,
                ]));
                $nuevo = $respuesta->json('access_token') ?? $respuesta->json('token_acceso');

                if (! $respuesta->successful() || blank($nuevo)) {
                    throw new ErrorPse('El PSE no aceptó las credenciales de la empresa: '.$this->mensaje($respuesta), $respuesta->serverError());
                }

                // se renueva un poco antes de que venza
                $segundos = max(60, (int) ($respuesta->json('expires_in') ?? $respuesta->json('expira_en') ?? 600) - 120);
                Cache::put($clave, Crypt::encryptString((string) $nuevo), $segundos);

                return Cache::get($clave);
            });
        }

        return $this->base()->withToken(Crypt::decryptString($token));
    }

    private function claveToken(Empresa $empresa): string
    {
        return "pse.qpse.token.{$empresa->id}.{$empresa->pse_entorno}";
    }

    private function cuenta(): PendingRequest
    {
        $token = $this->tokenCuenta();

        if (blank($token)) {
            throw new ErrorPse('Falta el token de la cuenta QPSE. Cárgalo en Superadmin → Firma PSE.', false);
        }

        return $this->base()->withToken($token);
    }

    /** El token de la cuenta: el que guardó el superadmin (cifrado) o, en desarrollo, el del .env. */
    private function tokenCuenta(): ?string
    {
        $guardado = PlataformaAjuste::valor(self::AJUSTE)['token'] ?? null;

        if (filled($guardado)) {
            try {
                return Crypt::decryptString($guardado);
            } catch (\Throwable) {
                return null;
            }
        }

        return config('services.qpse.token');
    }

    private function base(): PendingRequest
    {
        return Http::acceptJson()->asJson()->timeout(25)->connectTimeout(8);
    }

    private function url(string $entorno): string
    {
        return rtrim((string) config($entorno === 'produccion' ? 'services.qpse.url_produccion' : 'services.qpse.url_demo'), '/');
    }

    /** Ejecuta el pedido convirtiendo una caída de red en un error reintentable. */
    private function pedir(callable $pedido): Response
    {
        try {
            return $pedido();
        } catch (ConnectionException) {
            throw new ErrorPse('No hay conexión con el PSE (QPSE). Se volverá a intentar.', true);
        }
    }

    private function mensaje(Response $respuesta): string
    {
        $mensaje = $respuesta->json('message') ?? $respuesta->json('mensaje') ?? '';

        return trim(is_string($mensaje) ? $mensaje : json_encode($mensaje, JSON_UNESCAPED_UNICODE));
    }

    /** El XML firmado llega en base64; según el documento puede venir además comprimido en ZIP. */
    private function contenido(string $base64): ?string
    {
        $crudo = base64_decode($base64, true);

        if ($crudo === false || $crudo === '') {
            return null;
        }

        if (str_starts_with($crudo, 'PK')) {
            $archivos = (new ZipFly)->decompress($crudo, fn ($nombre) => str_ends_with(strtolower((string) $nombre), '.xml'));
            $crudo = $archivos[0]['content'] ?? null;
        }

        return is_string($crudo) && str_contains($crudo, '<') ? $crudo : null;
    }
}
