<?php

namespace App\Services;

use App\Models\Caja;
use App\Models\Empresa;
use App\Models\Sucursal;
use App\Support\DocumentoIdentidad;
use Closure;
use Illuminate\Validation\Rule;

/**
 * Alta de una empresa nueva: los datos fiscales que se piden, cómo se validan y lo que nace con ella (prueba
 * gratuita, sucursal Principal y Caja 1). La usan el registro público y "Crear otra empresa" de Mis empresas.
 */
class AltaEmpresaService
{
    public const MENSAJES = [
        'ruc.required' => 'Ingresa el RUC.',
        'ruc.digits' => 'El RUC debe tener 11 dígitos.',
        'ruc.unique' => 'Este RUC ya está registrado.',
        'razon_social.required' => 'Ingresa la razón social.',
        'rubro_codigo.required' => 'Elige el rubro de tu negocio.',
        'regimen_tributario.required' => 'Elige tu régimen tributario (figura en tu ficha RUC).',
        'ubigeo.digits' => 'El ubigeo debe tener 6 dígitos.',
    ];

    public function __construct(
        private readonly SuscripcionService $suscripciones,
        private readonly ConsultaRucService $consultas,
    ) {}

    /** Reglas de los datos de la empresa (sin los de la cuenta del administrador). */
    public function reglas(): array
    {
        $consultas = $this->consultas;

        return [
            'ruc' => [
                'required', 'digits:11', Rule::unique('empresas', 'ruc'),
                function (string $atributo, mixed $valor, Closure $falla) use ($consultas) {
                    if (! DocumentoIdentidad::rucValido((string) $valor)) {
                        $falla('El RUC no es válido (revisa el dígito final).');

                        return;
                    }

                    // si SUNAT responde, el RUC debe existir y estar activo; si el servicio
                    // no esta disponible no se bloquea el alta
                    $datos = $consultas->consultar((string) $valor);

                    if ($datos === ConsultaRucService::NO_EXISTE) {
                        $falla('Ese RUC no figura en SUNAT.');
                    } elseif (is_array($datos) && filled($datos['estado']) && mb_strtoupper($datos['estado']) !== 'ACTIVO') {
                        $falla("Ese RUC figura en SUNAT como {$datos['estado']}; solo se registran contribuyentes activos.");
                    }
                },
            ],
            'razon_social' => ['required', 'string', 'max:200'],
            'nombre_comercial' => ['nullable', 'string', 'max:200'],
            'rubro_codigo' => ['required', Rule::exists('rubros', 'codigo')],
            'regimen_tributario' => ['required', Rule::in(['RUS', 'RER', 'MYPE', 'GENERAL'])],
            'direccion' => ['nullable', 'string', 'max:250'],
            'ubigeo' => ['nullable', 'digits:6'],
        ];
    }

    /**
     * Crea la empresa con su prueba gratuita, la sucursal Principal y la Caja 1. Debe llamarse dentro de una transacción.
     *
     * @return array{Empresa, Sucursal}
     */
    public function crear(array $datos): array
    {
        $empresa = Empresa::create([
            'ruc' => $datos['ruc'],
            'razon_social' => $datos['razon_social'],
            'nombre_comercial' => $datos['nombre_comercial'] ?? null,
            'regimen_tributario' => $datos['regimen_tributario'],
            'rubro_codigo' => $datos['rubro_codigo'],
            // los rubros que venden por talla, color o modelo arrancan con las variantes encendidas
            'variantes_activo' => in_array($datos['rubro_codigo'], Empresa::RUBROS_CON_VARIANTES, true),
            // quien vende celulares arranca además registrando el IMEI de cada equipo
            'series_activo' => in_array($datos['rubro_codigo'], Empresa::RUBROS_CON_SERIES, true),
            'activo' => true,
        ]);

        // toda empresa nueva arranca con la prueba gratuita
        $this->suscripciones->iniciarPrueba($empresa);

        $sucursal = Sucursal::create([
            'empresa_id' => $empresa->id,
            'codigo_sunat' => '0000',
            'nombre' => 'Principal',
            'direccion' => $datos['direccion'] ?? null,
            'ubigeo' => $datos['ubigeo'] ?? null,
            'activo' => true,
        ]);

        Caja::create([
            'empresa_id' => $empresa->id,
            'sucursal_id' => $sucursal->id,
            'nombre' => 'Caja 1',
            'activo' => true,
        ]);

        return [$empresa, $sucursal];
    }
}
