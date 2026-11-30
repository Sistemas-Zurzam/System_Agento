<?php

namespace App\Modules\Integraciones\Domain;

/**
 * Regla de pago por clase (pura: sin base de datos ni HTTP). Los importes se manejan como cadenas con
 * bcmath, nunca como float, para que el total de las clases coincida al centavo con lo que luego se abona.
 *
 *  - Una clase «dictada» se paga a QUIEN LA DICTÓ con la tarifa POR HORA de la TITULAR vigente a la fecha de la
 *    clase (si la titular la dicta, su propia tarifa; si la suple otra, la de la titular), multiplicada por la
 *    duración de la clase. Redondeo al centavo, medio hacia arriba.
 *  - «cancelada_estudio», «no_dictada» y «sin_confirmar» no se pagan.
 *  - Si la instructora que dictó llegó tarde a la clase (`tarde`), se descuenta el 20% de ESA clase (sin tolerancia).
 *  - Una clase dictada cuya titular no tiene tarifa por hora, o sin duración válida, no se puede pagar: se
 *    reporta con motivo.
 */
final class CalculadoraPagoClases
{
    public const MOTIVO_SIN_TARIFA = 'La instructora titular no tiene tarifa por hora vigente a la fecha de la clase.';

    /** Descuento sobre el monto de una clase a la que la instructora llegó después de la hora de inicio. */
    public const DESCUENTO_TARDANZA = '0.20';

    public const MOTIVO_SIN_DURACION = 'La clase no tiene una duración válida (la hora de fin debe ser posterior a la de inicio).';

    /**
     * @param  list<array{clase_id: string, estado: string, ejecutor_id: ?int, tarifa_hora_titular: ?string, minutos: int, tarde?: bool}>  $clases
     * @return array{
     *     clases: array<string, array{monto: string, tarifa: ?string, motivo: ?string, descuento?: string}>,
     *     por_colaborador: array<int, array{clases: int, bruto: string}>,
     *     tardanzas: array<int, array{clases: int, descuento: string}>
     * }
     */
    public function calcular(array $clases): array
    {
        $resultado = [];
        $porColaborador = [];
        $tardanzas = [];

        foreach ($clases as $clase) {
            if ($clase['estado'] !== 'dictada') {
                $resultado[$clase['clase_id']] = ['monto' => '0.00', 'tarifa' => null, 'motivo' => null];

                continue;
            }

            if ($clase['ejecutor_id'] === null) {
                $resultado[$clase['clase_id']] = ['monto' => '0.00', 'tarifa' => null, 'motivo' => 'No se sabe quién dictó la clase.'];

                continue;
            }

            $tarifa = $clase['tarifa_hora_titular'];
            if ($tarifa === null) {
                $resultado[$clase['clase_id']] = ['monto' => '0.00', 'tarifa' => null, 'motivo' => self::MOTIVO_SIN_TARIFA];

                continue;
            }

            if ($clase['minutos'] <= 0) {
                $resultado[$clase['clase_id']] = ['monto' => '0.00', 'tarifa' => null, 'motivo' => self::MOTIVO_SIN_DURACION];

                continue;
            }

            // tarifa × minutos / 60; +0.005 antes de truncar a 2 decimales equivale a redondear medio hacia arriba.
            $monto = bcadd(bcdiv(bcmul($tarifa, (string) $clase['minutos'], 6), '60', 6), '0.005', 2);
            $fila = ['monto' => $monto, 'tarifa' => bcadd($tarifa, '0', 2), 'motivo' => null];
            if ($clase['tarde'] ?? false) {
                // 20% de la clase, redondeado al centavo medio hacia arriba; el neto es monto − descuento.
                $descuento = bcadd(bcmul($monto, self::DESCUENTO_TARDANZA, 6), '0.005', 2);
                $monto = bcsub($monto, $descuento, 2);
                $fila['monto'] = $monto;
                $fila['descuento'] = $descuento;

                $tarde = $tardanzas[$clase['ejecutor_id']] ?? ['clases' => 0, 'descuento' => '0.00'];
                $tardanzas[$clase['ejecutor_id']] = ['clases' => $tarde['clases'] + 1, 'descuento' => bcadd($tarde['descuento'], $descuento, 2)];
            }
            $resultado[$clase['clase_id']] = $fila;

            $acumulado = $porColaborador[$clase['ejecutor_id']] ?? ['clases' => 0, 'bruto' => '0.00'];
            $porColaborador[$clase['ejecutor_id']] = [
                'clases' => $acumulado['clases'] + 1,
                'bruto' => bcadd($acumulado['bruto'], $monto, 2),
            ];
        }

        return ['clases' => $resultado, 'por_colaborador' => $porColaborador, 'tardanzas' => $tardanzas];
    }
}
