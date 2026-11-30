<?php

namespace App\Modules\Personas\Http\Requests;

use App\Modules\Asistencia\Models\Horario;
use App\Modules\Personas\Models\Colaborador;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Datos del vínculo nuevo al registrar un reingreso. Los datos personales,
 * previsionales y bancarios se conservan de la ficha y se editan aparte.
 */
class ReingresoColaboradorRequest extends FormRequest
{
    /**
     * Pertenencia ANTES de validar el cuerpo: un colaborador de otra empresa
     * responde 403, nunca 422 (AislamientoRutasTest).
     */
    public function authorize(): bool
    {
        $colaborador = $this->route('colaborador');

        return $colaborador instanceof Colaborador
            && (bool) $this->user('api')?->tieneAccesoA($colaborador->empresa);
    }

    public function rules(): array
    {
        return [
            'fecha_ingreso' => ['required', 'date_format:Y-m-d'],
            'motivo' => ['required', 'string', 'min:5', 'max:1000'],
            'sede_id' => ['required', 'integer'],
            'area_id' => ['required', 'integer'],
            'horario_id' => ['nullable', 'integer'],
            'dias_descanso_rotativo_por_semana' => ['nullable', 'integer', 'min:1', 'max:6'],
            'cargo' => ['required', 'string', 'max:255'],
            'tipo_contrato' => ['required', Rule::in(['plazo_fijo', 'indefinido', 'locacion_servicios', 'practicas'])],
            'fecha_fin_contrato' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:fecha_ingreso'],
            'regimen_laboral' => ['nullable', Rule::in(Colaborador::REGIMENES_LABORALES)],
            'categoria_trabajador' => ['nullable', Rule::in(Colaborador::CATEGORIAS_TRABAJADOR)],
            'es_trabajador_confianza' => ['nullable', 'boolean'],
            'salario' => ['required', 'numeric', 'min:0'],
            'moneda_salario' => ['nullable', Rule::in(['PEN', 'USD'])],
            'asignacion_familiar' => ['nullable', 'numeric', 'min:0'],
            'fecha_fin_prueba' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:fecha_ingreso'],
            // Solo Recibos por Honorarios (locación de servicios).
            'periodicidad_pago' => ['nullable', Rule::in(['mensual', 'quincenal', 'semanal'])],
            'modo_calculo_honorarios' => ['nullable', Rule::in(['mensual_con_faltas', 'por_dias_presentes', 'por_hora'])],
            'tiene_suspension_renta_4ta' => ['nullable', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            // El fin de contrato es opcional en el reingreso (aun en plazo
            // fijo): se puede completar después en la ficha.

            // Planilla y Recibos por Honorarios no se mezclan: Nóminas decide
            // el motor por contrato O régimen (BoletaService), así que una
            // combinación cruzada se calcularía como RH con datos de planilla.
            $esLocacion = $this->input('tipo_contrato') === 'locacion_servicios';
            $regimen = $this->input('regimen_laboral');
            if ($esLocacion && filled($regimen) && $regimen !== 'Locacion de Servicios') {
                $validator->errors()->add('regimen_laboral', 'Un contrato de locación de servicios va con el régimen «Locación de Servicios».');
            }
            if (! $esLocacion && $regimen === 'Locacion de Servicios') {
                $validator->errors()->add('regimen_laboral', 'El régimen «Locación de Servicios» solo aplica a un contrato de locación de servicios.');
            }

            $tipoTrabajador = filled($this->input('tipo_contrato')) ? Colaborador::tipoTrabajadorParaContrato($this->input('tipo_contrato')) : null;
            if ($tipoTrabajador === 'trabajador' && ! $this->input('categoria_trabajador')) {
                $validator->errors()->add('categoria_trabajador', 'Indica si es Empleado u Obrero (requerido por SUNAT, Tabla 8).');
            }

            if (! $esLocacion) {
                if (filled($this->input('periodicidad_pago')) && $this->input('periodicidad_pago') !== 'mensual') {
                    $validator->errors()->add('periodicidad_pago', 'La periodicidad debe ser mensual para este tipo de contrato.');
                }
                if (filled($this->input('modo_calculo_honorarios')) && $this->input('modo_calculo_honorarios') !== 'mensual_con_faltas') {
                    $validator->errors()->add('modo_calculo_honorarios', 'El modo de cálculo por días presentes o por hora solo aplica a recibos por honorarios.');
                }
            }

            if (! $this->input('horario_id') && ! $this->boolean('es_trabajador_confianza')) {
                $validator->errors()->add('horario_id', 'Selecciona el horario del colaborador.');
            }

            $horario = $this->input('horario_id') ? Horario::find($this->input('horario_id')) : null;
            if ($horario?->tipo_turno === 'rotativo' && ! $this->input('dias_descanso_rotativo_por_semana')) {
                $validator->errors()->add('dias_descanso_rotativo_por_semana', 'Indica cuántos días de descanso a la semana tiene en el horario rotativo.');
            }
        });
    }
}
