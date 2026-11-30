<?php

namespace App\Modules\Personas\Application;

use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Personas\Models\Colaborador;
use App\Modules\Personas\Models\ColaboradorSuspensionRenta4ta;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * RR. HH. confirma, para un ejercicio, si el locador presentó la constancia
 * de suspensión de retenciones de 4ta. Queda una fila por año (historial).
 *
 * El motor de Recibos por Honorarios lee colaboradores.tiene_suspension_renta_4ta,
 * así que esa marca se alinea con la confirmación del ejercicio más reciente.
 * Confirmar un año anterior no la cambia si ya hay uno posterior confirmado.
 */
class ConfirmarSuspensionRenta4ta
{
    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function confirmar(Empresa $empresa, Colaborador $colaborador, int $anio, bool $presento, int $usuarioId): ColaboradorSuspensionRenta4ta
    {
        if ($colaborador->empresa_id !== $empresa->id) {
            throw new AuthorizationException('Este colaborador no pertenece a la empresa indicada.');
        }
        if (! $colaborador->esHonorarios()) {
            throw ValidationException::withMessages(['colaborador' => 'La suspensión de retenciones de 4ta solo aplica a colaboradores por Recibos por Honorarios.']);
        }

        return DB::transaction(function () use ($empresa, $colaborador, $anio, $presento, $usuarioId) {
            $confirmacion = ColaboradorSuspensionRenta4ta::updateOrCreate(
                ['colaborador_id' => $colaborador->id, 'anio' => $anio],
                ['empresa_id' => $empresa->id, 'presento' => $presento, 'confirmado_por' => $usuarioId],
            );

            $hayPosterior = ColaboradorSuspensionRenta4ta::query()
                ->where('colaborador_id', $colaborador->id)
                ->where('anio', '>', $anio)
                ->exists();
            if (! $hayPosterior) {
                $colaborador->update(['tiene_suspension_renta_4ta' => $presento]);
            }

            return $confirmacion;
        });
    }
}
