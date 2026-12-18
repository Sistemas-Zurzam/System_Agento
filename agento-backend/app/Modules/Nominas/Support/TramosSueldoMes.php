<?php

namespace App\Modules\Nominas\Support;

use App\Modules\Personas\Models\ColaboradorRemuneracion;
use Illuminate\Support\Carbon;

/**
 * Tramos de sueldo dentro de un ciclo mensual cuando la remuneración cambia a
 * mitad de mes (p. ej. un cambio de puesto el día 18): cada tramo se paga con
 * su sueldo por sus días comerciales (mes de 30 días: el día 31 no suma y un
 * tramo que termina el último día del mes llega hasta el 30, también en
 * febrero). La suma da el sueldo básico del mes:
 *   2,000 × 17/30 (1–17) + 1,500 × 13/30 (18–31) = 1,783.33.
 *
 * Solo aplica a ciclos de mes calendario completo; con un solo sueldo en el
 * período devuelve null y la boleta se calcula como siempre.
 */
final class TramosSueldoMes
{
    /**
     * @return array{tramos: array<int, array{desde: string, hasta: string, salario: float, dias: int, monto: float}>, sueldo_ponderado: float}|null
     */
    public static function resolver(int $colaboradorId, string $fechaInicio, string $fechaFin): ?array
    {
        $inicio = Carbon::parse($fechaInicio)->startOfDay();
        $fin = Carbon::parse($fechaFin)->startOfDay();
        if ($inicio->day !== 1 || ! $fin->isSameDay($inicio->copy()->endOfMonth()->startOfDay())) {
            return null;
        }

        // Vigente al inicio del mes + las que empiezan dentro del mes.
        $alInicio = ColaboradorRemuneracion::where('colaborador_id', $colaboradorId)
            ->whereDate('vigencia_desde', '<=', $inicio)->orderByDesc('vigencia_desde')->orderByDesc('id')->first();
        $dentro = ColaboradorRemuneracion::where('colaborador_id', $colaboradorId)
            ->whereDate('vigencia_desde', '>', $inicio)->whereDate('vigencia_desde', '<=', $fin)
            ->orderBy('vigencia_desde')->orderBy('id')->get()
            // Varias filas con la misma vigencia: vale la última registrada.
            ->groupBy(fn (ColaboradorRemuneracion $r) => $r->vigencia_desde->toDateString())
            ->map(fn ($filas) => $filas->last())->values();

        if ($dentro->isEmpty()) {
            return null;
        }

        // Sin sueldo al inicio (ingresó en el mes), el primer tramo empieza en el
        // primer sueldo: los días previos ya los descuenta ProrateoIngresoTardio.
        $cortes = $alInicio ? collect([['desde' => $inicio, 'salario' => (float) $alInicio->salario]]) : collect();
        foreach ($dentro as $r) {
            $cortes->push(['desde' => $r->vigencia_desde->copy()->startOfDay(), 'salario' => (float) $r->salario]);
        }
        if ($cortes->count() < 2) {
            return null;
        }
        if (! $alInicio) {
            $cortes[0] = ['desde' => $inicio, 'salario' => $cortes[0]['salario']];
        }

        $tramos = [];
        $total = 0.0;
        foreach ($cortes->values() as $i => $corte) {
            $hasta = isset($cortes[$i + 1]) ? $cortes[$i + 1]['desde']->copy()->subDay() : $fin;
            $dias = self::diasComerciales($corte['desde'], $hasta, $fin);
            $monto = $corte['salario'] / 30 * $dias;
            $total += $monto;
            $tramos[] = [
                'desde' => $corte['desde']->toDateString(), 'hasta' => $hasta->toDateString(),
                'salario' => $corte['salario'], 'dias' => $dias, 'monto' => round($monto, 2),
            ];
        }

        return ['tramos' => $tramos, 'sueldo_ponderado' => round($total, 2)];
    }

    /** Texto para la línea del básico: «2,000.00 × 17/30 (01–17/12) + 1,500.00 × 13/30 (18–31/12) = 1,783.33». */
    public static function formula(array $resultado): string
    {
        $partes = array_map(fn (array $t) => number_format($t['salario'], 2, '.', ',')." × {$t['dias']}/30 ("
            .Carbon::parse($t['desde'])->format('d').'–'.Carbon::parse($t['hasta'])->format('d/m').')', $resultado['tramos']);

        return implode(' + ', $partes).' = '.number_format($resultado['sueldo_ponderado'], 2, '.', ',');
    }

    private static function diasComerciales(Carbon $desde, Carbon $hasta, Carbon $finMes): int
    {
        // El día 31 no cuenta en el mes comercial.
        if ($hasta->lt($desde) || $desde->day === 31) {
            return 0;
        }
        $diaFin = $hasta->isSameDay($finMes) ? 30 : min(30, $hasta->day);

        return max(0, $diaFin - min(30, $desde->day) + 1);
    }
}
