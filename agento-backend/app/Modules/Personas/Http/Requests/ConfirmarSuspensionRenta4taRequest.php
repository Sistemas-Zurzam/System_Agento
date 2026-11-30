<?php

namespace App\Modules\Personas\Http\Requests;

use App\Modules\Personas\Models\Colaborador;
use Illuminate\Foundation\Http\FormRequest;

class ConfirmarSuspensionRenta4taRequest extends FormRequest
{
    /** Pertenencia antes de validar: una empresa ajena recibe 403, nunca 422. */
    public function authorize(): bool
    {
        $colaborador = $this->route('colaborador');

        return $colaborador instanceof Colaborador
            && (bool) $this->user('api')?->tieneAccesoA($colaborador->empresa);
    }

    public function rules(): array
    {
        return [
            'anio' => ['required', 'integer', 'min:2000', 'max:2100'],
            'presento' => ['required', 'boolean'],
        ];
    }
}
