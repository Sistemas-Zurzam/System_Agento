<?php

namespace App\Modules\Integraciones\Domain;

/**
 * Regla de pago por clase (pura: sin base de datos ni HTTP). Los importes se manejan como cadenas con
 * bcmath, nunca como float, para que el total de las clases coincida al centavo con lo que luego se abona.
 *
 *  - Una clase «dictada» se paga a QUIEN LA DICTÓ con SU PROPIA tarifa POR HORA vigente a la fecha de la clase
 *    (también cuando suple a otra instructora: reemplazar no cambia el monto), multiplicada por la duración de
 *    la clase. Redondeo al centavo, medio hacia arriba.
 *  - «cancelada_estudio», «no_dictada» y «sin_confirmar» no se pagan.
 *  - Si la instructora que dictó llegó tarde a la clase (`tarde`), se descuenta de ESA clase el porcentaje `descuento_pct`
 *    (20 si no viene). La tolerancia se resuelve antes, al decidir `tarde`.
 *  - Una clase dictada cuya instructora no tiene tarifa por hora, o sin duración válida, no se puede pagar: se
 *    reporta con motivo.
 */
final class CalculadoraPagoClases
{
    public const MOTIVO_SIN_TARIFA = 'La instructora que dictó la clase no tiene tarifa por hora vigente a la fecha de la clase.';

    /** Texto anterior (cuando se pagaba con la tarifa de la titular): las observaciones ya guardadas lo conservan. */
    public const MOTIVOS_SIN_TARIFA = [
        self::MOTIVO_SIN_TARIFA,
        'La instructora titular no tiene tarifa por hora vigente a la fecha de la clase.',
    ];

    /** ¿La observación guardada en la clase es la de «sin tarifa» (con el texto actual o el anterior)? */
    public static function esMotivoSinTarifa(?string $observacion): bool
    {
        return $observacion !== null && in_array($observacion, self::MOTIVOS_SIN_TARIFA, true);
    }

    /** Porcentaje de descuento si la entrada no trae uno (el de la empresa o el propio de la instructora lo reemplazan). */
    public const DESCUENTO_TARDANZA_DEFECTO = '20';

    public const MOTIVO_SIN_DURACION = 'La clase no tiene una duración válida (la hora de fin debe ser posterior a la de inicio).';

    /**
     * @param  list<array{clase_id: string, estado: string, ejecutor_id: ?int, tarifa_hora: ?string, minutos: int, tarde?: bool, descuento_pct?: string}>  $clases
     * @return array{
     *     clases: array<string, array{monto: string, tarifa: ?string, motivo: ?string, descuento?: string}>,
     *     por_colaborador: array<int, array{clases: int, bruto: string}>,
     *     tardanzas: array<int, array{clases: int, descuento: string, porcentajes: list<string>}>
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

            $tarifa = $clase['tarifa_hora'];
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
            $porcentaje = bcadd($clase['descuento_pct'] ?? self::DESCUENTO_TARDANZA_DEFECTO, '0', 2);
            if (($clase['tarde'] ?? false) && bccomp($porcentaje, '0', 2) > 0) {
                // % de la clase, redondeado al centavo medio hacia arriba; el neto es monto − descuento.
                $descuento = bcadd(bcdiv(bcmul($monto, $porcentaje, 6), '100', 6), '0.005', 2);
                $monto = bcsub($monto, $descuento, 2);
                $fila['monto'] = $monto;
                $fila['descuento'] = $descuento;

                $tarde = $tardanzas[$clase['ejecutor_id']] ?? ['clases' => 0, 'descuento' => '0.00', 'porcentajes' => []];
                $tarde['porcentajes'][$porcentaje] = true;
                $tardanzas[$clase['ejecutor_id']] = [
                    'clases' => $tarde['clases'] + 1,
                    'descuento' => bcadd($tarde['descuento'], $descuento, 2),
                    'porcentajes' => $tarde['porcentajes'],
                ];
            }
            $resultado[$clase['clase_id']] = $fila;

            $acumulado = $porColaborador[$clase['ejecutor_id']] ?? ['clases' => 0, 'bruto' => '0.00'];
            $porColaborador[$clase['ejecutor_id']] = [
                'clases' => $acumulado['clases'] + 1,
                'bruto' => bcadd($acumulado['bruto'], $monto, 2),
            ];
        }

        foreach ($tardanzas as $id => $tarde) {
            $tardanzas[$id]['porcentajes'] = array_map('strval', array_keys($tarde['porcentajes']));
        }

        return ['clases' => $resultado, 'por_colaborador' => $porColaborador, 'tardanzas' => $tardanzas];
    }
}
