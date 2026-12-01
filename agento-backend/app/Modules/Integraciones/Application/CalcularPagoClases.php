<?php

namespace App\Modules\Integraciones\Application;

use App\Modules\Configuracion\Support\EmpresaContext;
use App\Modules\Integraciones\Domain\CalculadoraPagoClases;
use App\Modules\Integraciones\Models\LoteClasesExternas;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Calcula (o recalcula) el monto ESTIMADO de cada clase de un lote para revisarlo en el panel: tarifa por hora de la
 * titular × duración (ver ValorizarClases). No paga nada: el pago real se calcula en el ciclo mensual de Nóminas
 * («Ciclos y cálculos»), que vuelve a valorizar las clases del período con las tarifas vigentes.
 *
 * Una clase queda «observada» si no se pudo valorizar: sin tarifa por hora vigente de quien la dictó. Las observaciones de
 * la recepción (DNI desconocido, fuera de periodo, duplicada) se conservan. Re-ejecutable mientras el lote no esté
 * anulado.
 */
class CalcularPagoClases
{
    public function __construct(private readonly ValorizarClases $valorizar) {}

    /** @throws ValidationException si el lote ya no admite recálculo */
    public function ejecutar(LoteClasesExternas $lote): LoteClasesExternas
    {
        if (! in_array($lote->estado, [LoteClasesExternas::RECIBIDO, LoteClasesExternas::OBSERVADO], true)) {
            throw ValidationException::withMessages(['estado' => "El lote está {$lote->estado}; no se puede recalcular."]);
        }

        EmpresaContext::como($lote->empresa_id, fn () => DB::transaction(fn () => $this->calcular($lote)));

        return $lote->fresh(['clases']);
    }

    private function calcular(LoteClasesExternas $lote): void
    {
        $clases = $lote->clases()->get();
        $calculo = $this->valorizar->ejecutar($clases, $lote->empresa_id);

        $bruto = '0.00';
        foreach ($clases as $clase) {
            $fila = $calculo['clases'][$clase->clase_id];
            $observacion = $clase->observacion;
            if ($fila['motivo'] === CalculadoraPagoClases::MOTIVO_SIN_TARIFA && $observacion === null) {
                $observacion = CalculadoraPagoClases::MOTIVO_SIN_TARIFA;
            } elseif ($fila['motivo'] === null && CalculadoraPagoClases::esMotivoSinTarifa($observacion)) {
                $observacion = null;
            }
            $clase->update(['monto' => $fila['monto'], 'tarifa_aplicada' => $fila['tarifa'], 'observacion' => $observacion]);
            $bruto = bcadd($bruto, $fila['monto'], 2);
        }

        $observadas = $lote->clases()->whereNotNull('observacion')->count();
        $lote->update([
            'total_bruto' => $bruto,
            'total_observadas' => $observadas,
            'estado' => $observadas > 0 ? LoteClasesExternas::OBSERVADO : LoteClasesExternas::RECIBIDO,
        ]);
    }
}
