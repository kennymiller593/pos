<?php

namespace App\Http\Requests;

use App\Models\OrdenCompra;
use App\Services\TipoCambioService;
use App\Support\Moneda;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Datos de una orden de compra o de servicio (crear y editar). */
class OrdenCompraRequest extends FormRequest
{
    /** Una orden de otra empresa no se toca. */
    public function authorize(): bool
    {
        $orden = $this->route('orden');

        return ! $orden instanceof OrdenCompra || $orden->empresa_id === $this->user()->empresa_id;
    }

    public function rules(): array
    {
        return [
            // el tipo solo se elige al crear (la numeración es por tipo): al editar se ignora
            'tipo' => ['required', Rule::in(OrdenCompra::TIPOS)],
            'proveedor_id' => ['required', 'uuid'],
            'fecha_emision' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before:2100-01-01'],
            'fecha_entrega' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:fecha_emision', 'before:2100-01-01'],
            'moneda' => ['required', Rule::in(Moneda::TODAS)],
            'tipo_cambio' => ['nullable', 'required_if:moneda,USD', 'numeric', 'min:'.TipoCambioService::MINIMO, 'max:'.TipoCambioService::MAXIMO],
            'igv_modo' => ['required', Rule::in(OrdenCompra::IGV_MODOS)],
            'atencion' => ['nullable', 'string', 'max:150'],
            'referencia_proveedor' => ['nullable', 'string', 'max:50'],
            'facturar_a' => ['nullable', 'string', 'max:300'],
            'enviar_a' => ['nullable', 'string', 'max:300'],
            'contacto_recepcion' => ['nullable', 'string', 'max:100'],
            'condicion_pago' => ['nullable', 'string', 'max:100'],
            'observaciones' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            // producto del catálogo (opcional) o texto libre
            'items.*.presentacion_id' => ['nullable', 'uuid'],
            'items.*.descripcion' => ['nullable', 'required_without:items.*.presentacion_id', 'string', 'max:250'],
            'items.*.codigo_proveedor' => ['nullable', 'string', 'max:60'],
            'items.*.unidad' => ['nullable', 'string', 'max:20'],
            'items.*.cantidad' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'items.*.precio_unitario' => ['required', 'numeric', 'min:0', 'max:99999999'],
        ];
    }

    public function messages(): array
    {
        return [
            'tipo.required' => 'Elige si es orden de compra o de servicio.',
            'tipo.in' => 'Elige si es orden de compra o de servicio.',
            'proveedor_id.required' => 'Elige el proveedor.',
            'proveedor_id.uuid' => 'Elige el proveedor.',
            'fecha_emision.required' => 'Indica la fecha de la orden.',
            'fecha_emision.date_format' => 'La fecha de la orden no es válida.',
            'fecha_emision.after_or_equal' => 'La fecha de la orden no es válida.',
            'fecha_emision.before' => 'La fecha de la orden no es válida.',
            'fecha_entrega.date_format' => 'La fecha de entrega no es válida.',
            'fecha_entrega.before' => 'La fecha de entrega no es válida.',
            'fecha_entrega.after_or_equal' => 'La fecha de entrega no puede ser anterior a la de la orden.',
            'moneda.in' => 'La moneda debe ser soles o dólares.',
            'tipo_cambio.required_if' => 'Escribe el tipo de cambio (por ejemplo 3.75).',
            'tipo_cambio.numeric' => 'Escribe el tipo de cambio (por ejemplo 3.75).',
            'tipo_cambio.min' => 'El tipo de cambio escrito no parece correcto.',
            'tipo_cambio.max' => 'El tipo de cambio escrito no parece correcto.',
            'igv_modo.in' => 'Indica cómo van los precios: más IGV, con IGV incluido o sin IGV.',
            'atencion.max' => 'El nombre de la persona de atención no debe pasar de 150 caracteres.',
            'referencia_proveedor.max' => 'La referencia del proveedor no debe pasar de 50 caracteres.',
            'facturar_a.max' => '"Facturar a" no debe pasar de 300 caracteres.',
            'enviar_a.max' => '"Enviar a" no debe pasar de 300 caracteres.',
            'contacto_recepcion.max' => 'El contacto de recepción no debe pasar de 100 caracteres.',
            'condicion_pago.max' => 'La condición de pago no debe pasar de 100 caracteres.',
            'observaciones.max' => 'Las observaciones no deben pasar de 1000 caracteres.',
            'items.required' => 'Agrega al menos una línea.',
            'items.min' => 'Agrega al menos una línea.',
            'items.max' => 'Una orden admite hasta 200 líneas.',
            'items.*.descripcion.required_without' => 'Escribe la descripción de cada línea sin producto.',
            'items.*.descripcion.max' => 'La descripción no debe pasar de 250 caracteres.',
            'items.*.codigo_proveedor.max' => 'El código del proveedor no debe pasar de 60 caracteres.',
            'items.*.unidad.max' => 'La unidad no debe pasar de 20 caracteres.',
            'items.*.cantidad.required' => 'Indica la cantidad.',
            'items.*.cantidad.gt' => 'La cantidad debe ser mayor a 0.',
            'items.*.precio_unitario.required' => 'Indica el precio unitario.',
            'items.*.precio_unitario.min' => 'El precio no puede ser negativo.',
        ];
    }
}
