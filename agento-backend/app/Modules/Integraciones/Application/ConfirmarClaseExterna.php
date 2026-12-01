<?php

namespace App\Modules\Integraciones\Application;

use App\Models\User;
use App\Modules\Configuracion\Support\EmpresaContext;
use App\Modules\Integraciones\Domain\CalculadoraPagoClases;
use App\Modules\Integraciones\Models\ClaseExterna;
use App\Modules\Integraciones\Models\ConfirmacionClaseExterna;
use App\Modules\Integraciones\Models\LoteClasesExternas;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Confirma (o revierte la confirmación de) una clase que el sistema externo informa «sin confirmar»: la instructora la
 * dictó pero recepción no marcó su llegada. Con la confirmación, el ciclo de Nóminas la paga a la titular con la misma
 * regla de las demás (tarifa de la instructora × duración, sin descuento por tardanza porque no hay hora de llegada).
 *
 * La confirmación se guarda por `clase_id` del proveedor, no por la fila del lote: si el proveedor reenvía el lote, la
 * confirmación sigue vigente mientras la clase continúe «sin confirmar»; si llega «dictada», deja de importar. Se exige
 * motivo y queda quién la hizo. Solo aplica a lotes que aún se pueden revisar (no aprobados, pagados ni anulados).
 */
class ConfirmarClaseExterna
{
    public function confirmar(ClaseExterna $clase, User $usuario, string $motivo): ConfirmacionClaseExterna
    {
        $this->validarConfirmable($clase);

        $confirmacion = EmpresaContext::como($clase->empresa_id, fn () => ConfirmacionClaseExterna::updateOrCreate(
            ['empresa_id' => $clase->empresa_id, 'clase_id' => $clase->clase_id],
            [
                'motivo' => $motivo, 'confirmado_por' => $usuario->id,
                'revertida_at' => null, 'revertida_por' => null, 'motivo_reversion' => null,
            ],
        ));

        // Solo identificadores: nada de nombres ni DNI en logs.
        Log::info('integraciones.clases_externas.confirmada', [
            'clase_externa_id' => $clase->id, 'empresa_id' => $clase->empresa_id, 'usuario_id' => $usuario->id,
        ]);

        return $confirmacion;
    }

    public function revertir(ClaseExterna $clase, User $usuario, string $motivo): ConfirmacionClaseExterna
    {
        $this->validarEditable($clase);

        $confirmacion = EmpresaContext::como($clase->empresa_id, fn () => ConfirmacionClaseExterna::where('empresa_id', $clase->empresa_id)
            ->where('clase_id', $clase->clase_id)->whereNull('revertida_at')->first());
        if (! $confirmacion) {
            throw ValidationException::withMessages(['clase' => 'La clase no tiene una confirmación vigente.']);
        }

        $confirmacion->update(['revertida_at' => now(), 'revertida_por' => $usuario->id, 'motivo_reversion' => $motivo]);

        Log::info('integraciones.clases_externas.confirmacion_revertida', [
            'clase_externa_id' => $clase->id, 'empresa_id' => $clase->empresa_id, 'usuario_id' => $usuario->id,
        ]);

        return $confirmacion;
    }

    private function validarConfirmable(ClaseExterna $clase): void
    {
        $this->validarEditable($clase);

        if ($clase->estado !== ClaseExterna::SIN_CONFIRMAR) {
            throw ValidationException::withMessages(['clase' => 'Solo se pueden confirmar clases que están sin confirmar.']);
        }
        if ($clase->titular_colaborador_id === null) {
            throw ValidationException::withMessages(['clase' => 'La instructora titular no corresponde a ningún colaborador: no hay a quién pagar la clase.']);
        }
        if ($clase->observacion !== null && ! CalculadoraPagoClases::esMotivoSinTarifa($clase->observacion)) {
            throw ValidationException::withMessages(['clase' => "La clase tiene una observación que la deja fuera del pago: {$clase->observacion}"]);
        }
    }

    private function validarEditable(ClaseExterna $clase): void
    {
        $lote = EmpresaContext::como($clase->empresa_id, fn () => LoteClasesExternas::find($clase->lote_id));
        if (! $lote || ! in_array($lote->estado, [LoteClasesExternas::RECIBIDO, LoteClasesExternas::OBSERVADO], true)) {
            throw ValidationException::withMessages(['clase' => 'El lote ya no admite cambios (está aprobado, pagado o anulado).']);
        }
    }
}
