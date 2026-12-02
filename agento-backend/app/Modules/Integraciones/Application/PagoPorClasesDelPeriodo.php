<?php

namespace App\Modules\Integraciones\Application;

use App\Modules\Configuracion\Support\EmpresaContext;
use App\Modules\Integraciones\Domain\CalculadoraPagoClases;
use App\Modules\Integraciones\Models\ClaseExterna;
use App\Modules\Integraciones\Models\LoteClasesExternas;
use App\Modules\Personas\Models\Colaborador;
use App\Modules\Personas\Models\ColaboradorRemuneracion;

/**
 * Lo que se le paga a una instructora por las clases que DICTÓ dentro de un período. Es el punto de entrada que usa el
 * ciclo mensual de Nóminas (CalcularReciboHonorarios) cuando la remuneración de la instructora está en modo «por_hora»:
 * Nóminas depende de este contrato; Integraciones no depende de Nóminas.
 *
 * Cuentan solo las clases dictadas en el período por esa persona, de lotes no anulados y sin observaciones (una clase
 * observada por DNI desconocido, duplicada o fuera de periodo no se paga). Se recalcula en cada llamada con las tarifas
 * vigentes: no depende de montos guardados.
 *
 * Si la remuneración vigente tiene `sueldo_base_clases` el pago es «híbrido»: sueldo base ajustado con faltas, tardanzas y
 * reemplazos (ver AjusteSueldoBaseClases) en lugar de la suma clase por clase.
 */
class PagoPorClasesDelPeriodo
{
    public function __construct(
        private readonly ValorizarClases $valorizar,
        private readonly AjusteSueldoBaseClases $ajusteSueldoBase,
    ) {}

    /**
     * @return array{monto: string, clases: int, minutos: int, tarifas: list<string>, sin_tarifa: int, clases_tarde: int, descuento_tardanza: string, porcentajes_tardanza: list<string>}
     */
    public function ejecutar(Colaborador $colaborador, string $fechaInicio, string $fechaFin): array
    {
        return EmpresaContext::como($colaborador->empresa_id, function () use ($colaborador, $fechaInicio, $fechaFin): array {
            $sueldoBase = ColaboradorRemuneracion::where('colaborador_id', $colaborador->id)
                ->whereDate('vigencia_desde', '<=', $fechaFin)
                ->orderByDesc('vigencia_desde')->orderByDesc('id')
                ->value('sueldo_base_clases');
            if ($sueldoBase !== null && (float) $sueldoBase > 0) {
                return $this->ajusteSueldoBase->ejecutar($colaborador, $fechaInicio, $fechaFin, (string) $sueldoBase);
            }

            // Las dictadas por ella, más las de las que es titular y se pagan como dictadas por una decisión manual en Agento:
            // las «sin confirmar» confirmadas y las «no dictadas» con la falta anulada.
            $clases = ClaseExterna::where(fn ($q) => $q
                ->where(fn ($d) => $d->where('ejecutor_colaborador_id', $colaborador->id)->where('estado', ClaseExterna::DICTADA))
                ->orWhere(fn ($c) => $c->where('titular_colaborador_id', $colaborador->id)
                    ->where('estado', ClaseExterna::SIN_CONFIRMAR)
                    ->whereHas('confirmacion', fn ($f) => $f->whereNull('revertida_at')))
                ->orWhere(fn ($n) => $n->where('titular_colaborador_id', $colaborador->id)
                    ->where('estado', ClaseExterna::NO_DICTADA)
                    ->whereHas('anulaciones', fn ($a) => $a->where('tipo', 'falta')->whereNull('revertida_at'))))
                ->whereBetween('fecha', [$fechaInicio, $fechaFin])
                ->where(fn ($q) => $q->whereNull('observacion')->orWhereIn('observacion', CalculadoraPagoClases::MOTIVOS_SIN_TARIFA))
                ->whereHas('lote', fn ($q) => $q->where('estado', '!=', LoteClasesExternas::ANULADO))
                ->orderBy('fecha')->orderBy('hora_inicio')
                ->get();

            $calculo = $this->valorizar->ejecutar($clases, $colaborador->empresa_id);

            $minutos = 0;
            $tarifas = [];
            $sinTarifa = 0;
            foreach ($clases as $clase) {
                $fila = $calculo['clases'][$clase->clase_id];
                if (CalculadoraPagoClases::esMotivoSinTarifa($fila['motivo'])) {
                    $sinTarifa++;

                    continue;
                }
                if ($fila['tarifa'] === null) {
                    continue;
                }
                $minutos += ValorizarClases::minutosPagados((string) $clase->hora_inicio, (string) $clase->hora_fin);
                $tarifas[$fila['tarifa']] = true;
            }

            $acumulado = $calculo['por_colaborador'][$colaborador->id] ?? ['clases' => 0, 'bruto' => '0.00'];

            $tardanzas = $calculo['tardanzas'][$colaborador->id] ?? ['clases' => 0, 'descuento' => '0.00', 'porcentajes' => []];

            return [
                'monto' => $acumulado['bruto'],
                'clases' => $acumulado['clases'],
                'minutos' => $minutos,
                'tarifas' => array_map('strval', array_keys($tarifas)),
                'sin_tarifa' => $sinTarifa,
                'clases_tarde' => $tardanzas['clases'],
                'descuento_tardanza' => $tardanzas['descuento'],
                // Porcentajes distintos aplicados (sin ceros sobrantes: "20", "12.5"), para el texto de la fórmula.
                'porcentajes_tardanza' => array_map(fn (string $p) => rtrim(rtrim($p, '0'), '.'), $tardanzas['porcentajes']),
            ];
        });
    }
}
