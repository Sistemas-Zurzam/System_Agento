<?php

namespace App\Modules\Integraciones\Application;

use App\Models\User;
use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Configuracion\Support\EmpresaContext;
use App\Modules\Integraciones\Models\AnulacionDescuentoClaseExterna;
use App\Modules\Integraciones\Models\ClaseExterna;
use App\Modules\Integraciones\Models\LoteClasesExternas;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Anula (o revierte la anulación de) el descuento de una clase: la TARDANZA de una clase dictada, o la FALTA de la titular
 * cuando la clase quedó «no dictada» (solo afecta a quien cobra con sueldo base). Con el descuento anulado, el ciclo de
 * Nóminas paga o no descuenta esa clase como si no hubiera pasado.
 *
 * La anulación se guarda por `clase_id` del proveedor, no por la fila del lote: sobrevive a que el proveedor reenvíe el
 * lote. Se exige motivo y queda quién la hizo. Solo aplica a lotes que aún se pueden revisar (no aprobados, pagados ni
 * anulados).
 */
class AnularDescuentoClaseExterna
{
    public function anular(ClaseExterna $clase, User $usuario, string $motivo): AnulacionDescuentoClaseExterna
    {
        $this->validarEditable($clase);
        $tipo = $this->tipoAnulable($clase);

        $anulacion = EmpresaContext::como($clase->empresa_id, fn () => AnulacionDescuentoClaseExterna::updateOrCreate(
            ['empresa_id' => $clase->empresa_id, 'clase_id' => $clase->clase_id, 'tipo' => $tipo],
            [
                'motivo' => $motivo, 'anulado_por' => $usuario->id,
                'revertida_at' => null, 'revertida_por' => null, 'motivo_reversion' => null,
            ],
        ));

        // Solo identificadores: nada de nombres ni DNI en logs.
        Log::info('integraciones.clases_externas.descuento_anulado', [
            'clase_externa_id' => $clase->id, 'empresa_id' => $clase->empresa_id, 'usuario_id' => $usuario->id, 'tipo' => $tipo,
        ]);

        return $anulacion;
    }

    public function revertir(ClaseExterna $clase, User $usuario, string $motivo): AnulacionDescuentoClaseExterna
    {
        $this->validarEditable($clase);

        $anulacion = EmpresaContext::como($clase->empresa_id, fn () => AnulacionDescuentoClaseExterna::where('empresa_id', $clase->empresa_id)
            ->where('clase_id', $clase->clase_id)->whereNull('revertida_at')->first());
        if (! $anulacion) {
            throw ValidationException::withMessages(['clase' => 'La clase no tiene un descuento anulado vigente.']);
        }

        $anulacion->update(['revertida_at' => now(), 'revertida_por' => $usuario->id, 'motivo_reversion' => $motivo]);

        Log::info('integraciones.clases_externas.anulacion_revertida', [
            'clase_externa_id' => $clase->id, 'empresa_id' => $clase->empresa_id, 'usuario_id' => $usuario->id, 'tipo' => $anulacion->tipo,
        ]);

        return $anulacion;
    }

    /** Qué descuento se puede anular en esta clase: la tardanza si se dictó con llegada tarde; la falta si quedó no dictada. */
    private function tipoAnulable(ClaseExterna $clase): string
    {
        if ($clase->estado === ClaseExterna::NO_DICTADA) {
            if ($clase->titular_colaborador_id === null) {
                throw ValidationException::withMessages(['clase' => 'La instructora titular no corresponde a ningún colaborador: no hay falta que anular.']);
            }

            return AnulacionDescuentoClaseExterna::FALTA;
        }

        if ($clase->estado === ClaseExterna::DICTADA && $clase->hora_llegada !== null) {
            $tolerancia = (int) (Empresa::whereKey($clase->empresa_id)->value('pago_clases_tolerancia_minutos') ?? 5);
            if (ValorizarClases::llegoTarde((string) $clase->hora_inicio, (string) $clase->hora_llegada, $tolerancia)) {
                return AnulacionDescuentoClaseExterna::TARDANZA;
            }
        }

        throw ValidationException::withMessages(['clase' => 'La clase no tiene una tardanza ni una falta que anular.']);
    }

    private function validarEditable(ClaseExterna $clase): void
    {
        $lote = EmpresaContext::como($clase->empresa_id, fn () => LoteClasesExternas::find($clase->lote_id));
        if (! $lote || ! in_array($lote->estado, [LoteClasesExternas::RECIBIDO, LoteClasesExternas::OBSERVADO], true)) {
            throw ValidationException::withMessages(['clase' => 'El lote ya no admite cambios (está aprobado, pagado o anulado).']);
        }
    }
}
