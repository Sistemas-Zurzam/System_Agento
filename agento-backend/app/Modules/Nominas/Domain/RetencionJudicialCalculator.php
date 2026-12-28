<?php

namespace App\Modules\Nominas\Domain;

/**
 * Retención judicial por alimentos sobre la remuneración del mes.
 *
 * - Base: lo que el trabajador percibe en el mes (total de ingresos) menos
 *   los descuentos de ley (AFP/ONP, renta de 5ta) y lo no devengado
 *   (tardanza, horas incompletas). Es la "remuneración neta" sobre la que los
 *   juzgados fijan el porcentaje.
 * - Porcentaje: base × %. Monto fijo: el importe de la orden.
 * - Tope: la suma de todas las órdenes no puede superar el 60% de esa base
 *   (art. 648 inc. 6 del Código Procesal Civil). Si lo supera se retiene el
 *   tope y se avisa para que RR.HH. lo revise con el juzgado.
 */
class RetencionJudicialCalculator
{
    public const TOPE_ALIMENTOS = 0.60;

    /**
     * @param  array<int, array{tipo: string, valor: float|string, expediente: string, beneficiario: string}>  $ordenes
     * @return array{linea: ?array<string, mixed>, alerta: ?string}
     */
    public static function calcular(array $ordenes, float $base): array
    {
        if (! $ordenes || $base <= 0) {
            return ['linea' => null, 'alerta' => $ordenes ? 'Retención judicial: no hay remuneración neta este mes, no se retuvo nada.' : null];
        }

        $monto = 0.0;
        $partes = [];
        foreach ($ordenes as $orden) {
            $valor = (float) $orden['valor'];
            if ($orden['tipo'] === 'porcentaje') {
                $importe = round($base * $valor / 100, 2);
                $partes[] = "{$valor}% de S/ ".number_format($base, 2)." (exp. {$orden['expediente']})";
            } else {
                $importe = round($valor, 2);
                $partes[] = 'S/ '.number_format($valor, 2)." fijo (exp. {$orden['expediente']})";
            }
            $monto += $importe;
        }

        $tope = round($base * self::TOPE_ALIMENTOS, 2);
        $alerta = null;
        if ($monto > $tope) {
            $alerta = 'Retención judicial: las órdenes suman S/ '.number_format($monto, 2).' y superan el 60% de la remuneración neta; se retuvo el tope de S/ '.number_format($tope, 2).'.';
            $monto = $tope;
        }

        return [
            'linea' => [
                'codigo' => 'RETENCION_JUDICIAL',
                'monto' => round($monto, 2),
                'base_utilizada' => round($base, 2),
                'tasa_aplicada' => null,
                'cantidad' => null,
                'formula_texto' => implode(' + ', $partes).' · base = ingresos − AFP/ONP − 5ta − tardanzas',
            ],
            'alerta' => $alerta,
        ];
    }
}
