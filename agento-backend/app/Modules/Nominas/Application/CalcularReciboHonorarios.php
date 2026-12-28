<?php

namespace App\Modules\Nominas\Application;

use App\Modules\Asistencia\Models\AsistenciaHoraExtra;
use App\Modules\Asistencia\Models\AsistenciaResultadoDiario;
use App\Modules\Integraciones\Application\PagoPorClasesDelPeriodo;
use App\Modules\Nominas\Models\ColaboradorConceptoPeriodo;
use App\Modules\Nominas\Support\ParametrosVigentesResolver;
use App\Modules\Nominas\Support\PeriodoAsistenciaCiclo;
use App\Modules\Nominas\Support\ProrateoCese;
use App\Modules\Nominas\Support\ProrateoIngresoTardio;
use App\Modules\Nominas\Support\ProrateoRango;
use App\Modules\Personas\Models\Colaborador;
use App\Modules\Personas\Models\ColaboradorCondicionLaboral;
use App\Modules\Personas\Models\ColaboradorRemuneracion;
use App\Modules\Personas\Support\FeriadosPeru;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Motor de cálculo para Recibos por Honorarios (locadores, renta de 4ta
 * categoría) — deliberadamente SEPARADO de CalcularBoletaColaborador: un
 * locador no tiene relación laboral, así que no hay CTS, gratificación,
 * vacaciones, EsSalud ni AFP/ONP. Tardanzas, faltas y horas extra son
 * ajustes contractuales opcionales: solo aplican cuando su configuración
 * histórica los habilita. Comparte con la planilla dependiente:
 * el colaborador, los parámetros vigentes por fecha, el mecanismo de
 * boleta/versión/snapshot de BoletaService, y la lectura de
 * colaborador_conceptos_periodo (adelantos/descuentos operativos
 * registrados por RR.HH. — ver conceptosDelPeriodo()) — nunca las fórmulas.
 *
 * Devuelve exactamente la misma forma de array que
 * CalcularBoletaColaborador::calcular() para que BoletaService pueda
 * persistir el resultado sin duplicar esa lógica, aunque el cálculo interno
 * no tenga nada en común.
 */
class CalcularReciboHonorarios
{
    /** Lo que no se prestó: reduce el importe del recibo y, con él, la base de la retención de 4ta. */
    private const DESCUENTOS_DEL_SERVICIO = ['DESCUENTO_FALTA', 'DESCUENTO_TARDANZA', 'DESCUENTO_TARDANZA_CLASES', 'DESCUENTO_CLASE_NO_BRINDADA'];

    public function calcular(Colaborador $colaborador, string $fechaInicio, string $fechaFin, string $fechaCorte, ?int $cicloId = null, ?float $salarioBaseOverride = null, ?string $finAsistencia = null, bool $prorratearRango = false): array
    {
        $parametros = ParametrosVigentesResolver::paraHonorarios($colaborador->empresa, $fechaCorte);

        $remuneracion = ColaboradorRemuneracion::where('colaborador_id', $colaborador->id)
            ->whereDate('vigencia_desde', '<=', $fechaFin)
            ->orderByDesc('vigencia_desde')
            ->orderByDesc('id')
            ->first();

        if (! $remuneracion && $salarioBaseOverride === null) {
            throw new RuntimeException("El colaborador #{$colaborador->id} no tiene un honorario pactado vigente durante el período pagado hasta {$fechaFin}.");
        }

        $honorarioBruto = (float) ($remuneracion?->salario ?? $salarioBaseOverride);
        // $finAsistencia solo lo usa el Proyectado de planilla (ver
        // PeriodoAsistenciaCiclo::acotar()); la planilla real nunca lo pasa.
        $periodoAsistencia = PeriodoAsistenciaCiclo::acotar(PeriodoAsistenciaCiclo::resolver($fechaInicio, $fechaFin, $fechaCorte), $finAsistencia);
        $asistencia = $this->obtenerAsistenciaConfigurada(
            $colaborador, $periodoAsistencia['inicio'], $periodoAsistencia['fin']
        );
        $pagoPorDiasPresentes = $remuneracion?->modo_calculo_honorarios === 'por_dias_presentes';
        // Instructoras con pago por clases: el «salario» es la tarifa por hora y el honorario del período es lo que
        // valen las clases que dictaron (Integraciones). Solo se activa con este modo, que no usan las demás empresas.
        $pagoPorHora = $remuneracion?->modo_calculo_honorarios === 'por_hora';
        $pagoPorClases = $pagoPorHora ? app(PagoPorClasesDelPeriodo::class)->ejecutar($colaborador, $fechaInicio, $fechaFin) : null;
        // Esta modalidad paga exactamente el período mostrado en la
        // planilla; el corte diferido no arrastra presentes de otro mes.
        $finPresentes = $finAsistencia !== null ? min($fechaFin, $finAsistencia) : $fechaFin;
        $asistenciaParaPago = $pagoPorDiasPresentes
            ? $this->obtenerAsistenciaConfigurada($colaborador, $fechaInicio, $finPresentes)
            : $asistencia;
        // Proyectado: los días aún sin asistencia procesada se proyectan
        // como presentes, dentro del vínculo (ingreso/cese) y hasta 30.
        $diasProyectados = 0;
        if ($pagoPorDiasPresentes && $finPresentes < $fechaFin) {
            $desde = Carbon::parse(max($fechaInicio, $colaborador->fecha_ingreso->toDateString()))
                ->max(Carbon::parse($finPresentes)->addDay());
            $hasta = Carbon::parse($fechaFin)->min($colaborador->fecha_cese ?? Carbon::parse($fechaFin));
            if ($desde->lte($hasta)) {
                $diasProyectados = (int) min(30 - $asistenciaParaPago['dias_presentes'], $desde->diffInDays($hasta) + 1);
                $asistenciaParaPago['dias_presentes'] += max(0, $diasProyectados);
            }
        }

        // Un locador que ingresa a mitad de $fechaInicio no debe facturar el
        // honorario pactado completo — el recibo real de ese período es
        // menor, y la retención de 4ta se calcula sobre el monto
        // efectivamente emitido, no sobre una tarifa mensual hipotética
        // (por eso esto se resuelve ANTES del bloque de retención, no
        // después). $honorarioBruto se deja nominal a propósito para los
        // divisores de HE (/240) y DESCUENTO_FALTA (/30) más abajo — el
        // valor-hora/valor-día no se prorratea, mismo criterio que
        // CalcularBoletaColaborador. No-op si ya estaba activo antes del
        // período — ver ProrateoIngresoTardio.
        $diasNoPagadosPorIngresoTardio = ProrateoIngresoTardio::diasNoPagados($colaborador->fecha_ingreso, $fechaInicio)
            + ProrateoCese::diasNoPagados($colaborador->fecha_cese, $fechaInicio, $fechaFin)
            // Solo el Proyectado por rango (ej. una quincena); la planilla
            // real nunca lo activa. Por días presentes ya se acota al rango.
            + ($prorratearRango ? ProrateoRango::diasNoPagados($fechaInicio, $fechaFin, $colaborador->fecha_cese) : 0.0);
        $honorarioDelPeriodo = $pagoPorHora
            ? round((float) $pagoPorClases['monto'], 2)
            : ($pagoPorDiasPresentes
            ? round(($honorarioBruto / 30) * $asistenciaParaPago['dias_presentes'], 2)
            : ($diasNoPagadosPorIngresoTardio > 0
                ? round($honorarioBruto * max(0, 30 - $diasNoPagadosPorIngresoTardio) / 30, 2)
                : $honorarioBruto));

        $conceptosManuales = $this->conceptosDelPeriodo($colaborador, $cicloId);
        $feriadosTrabajados = AsistenciaResultadoDiario::where('colaborador_id', $colaborador->id)
            // Por hora: el «salario» es una tarifa, no un honorario mensual; el feriado trabajado (base/30) no aplica.
            ->when($pagoPorHora, fn ($query) => $query->whereRaw('1 = 0'))
            ->whereBetween('fecha', [$fechaInicio, $fechaFin])
            ->where(function ($query): void {
                // ProcesarAsistenciaDiaria guarda el estado como "feriado"
                // cuando resuelve una fecha festiva con marcaciones; no usa
                // "presente" para ese tipo de jornada.
                $query->whereIn('estado', AsistenciaResultadoDiario::ESTADOS_CON_ASISTENCIA)
                    ->orWhere('estado', 'feriado');
            })
            // Sin control de horario (tipo_dia no_sujeto_control) el motor
            // guarda minutos_trabajados en 0 aunque haya marcaciones; ahí la
            // evidencia de trabajo es tener entrada y salida.
            ->where(function ($query): void {
                $query->where('minutos_trabajados', '>', 0)
                    ->orWhere(fn ($marcado) => $marcado->whereNotNull('entrada_at')->whereNotNull('salida_at'));
            })
            ->orderBy('fecha')
            ->get()
            // Usa el calendario oficial además del tipo de día persistido:
            // algunos resultados históricos conservan tipo_dia laborable.
            ->filter(fn (AsistenciaResultadoDiario $resultado): bool => FeriadosPeru::esFeriado($resultado->fecha->toDateString()))
            ->map(function (AsistenciaResultadoDiario $resultado) use ($colaborador, $honorarioBruto): array {
                $remuneracionFeriado = ColaboradorRemuneracion::where('colaborador_id', $colaborador->id)
                    ->whereDate('vigencia_desde', '<=', $resultado->fecha->toDateString())
                    ->orderByDesc('vigencia_desde')
                    ->orderByDesc('id')
                    ->first();
                // Honorario registrado con vigencia posterior al feriado
                // (ej. ingresó el 08 y la remuneración rige desde el 28):
                // se usa el mismo honorario del período, como el bruto.
                $base = (float) ($remuneracionFeriado?->salario ?? $honorarioBruto);

                return [
                    'fecha' => $resultado->fecha->toDateString(),
                    'base' => $base,
                    'monto' => round($base / 30, 2),
                ];
            })
            ->filter(fn (array $feriado): bool => $feriado['monto'] > 0)
            ->values();
        $alertas = [];
        if ($pagoPorHora && $pagoPorClases['sin_tarifa'] > 0) {
            $alertas[] = "{$pagoPorClases['sin_tarifa']} clase(s) dictada(s) no se pagaron: la instructora titular no tiene tarifa por hora vigente a la fecha de la clase.";
        }

        $ingresos = [[
            'codigo' => 'HONORARIO_BRUTO',
            'monto' => round($honorarioDelPeriodo, 2),
            'base_utilizada' => null,
            'tasa_aplicada' => null,
            'cantidad' => null,
            'formula_texto' => $pagoPorHora
                ? "Clases dictadas en el período: {$pagoPorClases['clases']} clase(s), ".round($pagoPorClases['minutos'] / 60, 2).' hora(s)'
                    .($pagoPorClases['tarifas'] ? ' — tarifa(s) por hora aplicada(s): S/ '.implode(', S/ ', $pagoPorClases['tarifas']) : '')
                    .($pagoPorClases['clases_tarde'] > 0 ? " — {$pagoPorClases['clases_tarde']} clase(s) con llegada tarde: −".implode('% / −', $pagoPorClases['porcentajes_tardanza'])."% (descuento S/ {$pagoPorClases['descuento_tardanza']})" : '')
                : ($pagoPorDiasPresentes
                ? "Honorario/30 (".round($honorarioBruto / 30, 2)." × {$asistenciaParaPago['dias_presentes']} día(s) con asistencia presente"
                    .($asistenciaParaPago['fechas_presentes'] ? ' — '.implode(', ', $asistenciaParaPago['fechas_presentes']) : '')
                    .($diasProyectados > 0 ? " — incluye {$diasProyectados} día(s) proyectados sin asistencia procesada" : '')
                : ($diasNoPagadosPorIngresoTardio > 0
                    ? "Monto pactado vigente para este período — excluye {$diasNoPagadosPorIngresoTardio} día(s) fuera del vínculo (ingreso {$colaborador->fecha_ingreso->toDateString()}".($colaborador->fecha_cese ? ", cese {$colaborador->fecha_cese->toDateString()}" : '').')'
                    : 'Monto pactado vigente para este período (historial remunerativo del colaborador)')),
        ]];

        $egresos = [];

        // Pago por clases con sueldo base (solo empresas con «Pago por clases»): la boleta muestra el sueldo acordado como
        // honorario bruto y cada ajuste en su propia línea. El neto es el mismo que daba el honorario ya ajustado
        // ($honorarioDelPeriodo); solo cambia cómo se presenta.
        if ($pagoPorHora && isset($pagoPorClases['sueldo_base'])) {
            $ajuste = $pagoPorClases['ajuste'];
            $cubiertas = (float) $ajuste['cubiertas']['bruto'];
            $tardanza = (float) $pagoPorClases['descuento_tardanza'];
            $noBrindadas = (float) $ajuste['faltas']['monto'] + (float) $ajuste['reemplazadas']['monto'];
            // Si los descuentos superan al sueldo (el honorario no baja de cero), se recorta la última línea para que cuadre.
            $exceso = max(0.0, round($tardanza + $noBrindadas - ((float) $pagoPorClases['sueldo_base'] + $cubiertas), 2));
            $noBrindadas = max(0.0, round($noBrindadas - $exceso, 2));

            $ingresos[0]['monto'] = round((float) $pagoPorClases['sueldo_base'], 2);
            $ingresos[0]['formula_texto'] = "Sueldo base acordado (S/ {$pagoPorClases['sueldo_base']}) — los ajustes por clases van en las líneas siguientes";
            if ($cubiertas > 0) {
                $ingresos[] = [
                    'codigo' => 'CLASES_EXTRA',
                    'monto' => round($cubiertas, 2),
                    'base_utilizada' => null,
                    'tasa_aplicada' => null,
                    'cantidad' => $ajuste['cubiertas']['clases'],
                    'formula_texto' => "Clases que cubrió de otra instructora: {$ajuste['cubiertas']['clases']} clase(s) a su tarifa por hora",
                ];
            }
            if ($tardanza > 0) {
                $egresos[] = [
                    'codigo' => 'DESCUENTO_TARDANZA_CLASES',
                    'monto' => round($tardanza, 2),
                    'base_utilizada' => null,
                    'tasa_aplicada' => null,
                    'cantidad' => $pagoPorClases['clases_tarde'],
                    'formula_texto' => "{$pagoPorClases['clases_tarde']} clase(s) con llegada tarde: −".implode('% / −', $pagoPorClases['porcentajes_tardanza']).'% de cada clase',
                ];
            }
            if ($noBrindadas > 0) {
                $egresos[] = [
                    'codigo' => 'DESCUENTO_CLASE_NO_BRINDADA',
                    'monto' => $noBrindadas,
                    'base_utilizada' => null,
                    'tasa_aplicada' => null,
                    'cantidad' => $ajuste['faltas']['clases'] + $ajuste['reemplazadas']['clases'],
                    'formula_texto' => "{$ajuste['faltas']['clases']} falta(s) y {$ajuste['reemplazadas']['clases']} clase(s) en que la reemplazaron, a su tarifa por hora",
                ];
            }
        }

        foreach ($feriadosTrabajados as $feriado) {
            $ingresos[] = [
                'codigo' => 'HONORARIO_FERIADO_TRABAJADO',
                'monto' => $feriado['monto'],
                'base_utilizada' => $feriado['base'],
                'tasa_aplicada' => null,
                'cantidad' => 1,
                'formula_texto' => "({$feriado['base']} / 30) × 1 por feriado trabajado {$feriado['fecha']} — adicional contractual para recibo por honorarios",
            ];
        }

        // Honorarios y dependientes deben usar el mismo corte diferido. De
        // otro modo un locador seguía descontando todo el mes calendario,
        // aunque el ciclo tuviera corte el 27.
        $valorHora = $honorarioBruto / 240;

        foreach ([
            ['codigo' => 'HE_25', 'horas' => $asistencia['horas_he25'], 'tasa' => $parametros['horas_extra_tasa_x25']],
            ['codigo' => 'HE_35', 'horas' => $asistencia['horas_he35'], 'tasa' => $parametros['horas_extra_tasa_x35']],
            ['codigo' => 'HE_100', 'horas' => $asistencia['horas_he100'], 'tasa' => $parametros['horas_extra_tasa_nocturna']],
        ] as $tramo) {
            // Por hora: sin horas extra sobre una tarifa (el valor-hora es la propia tarifa).
            if ($tramo['horas'] <= 0 || $pagoPorHora) {
                continue;
            }

            $ingresos[] = [
                'codigo' => $tramo['codigo'],
                'monto' => round($valorHora * $tramo['horas'] * $tramo['tasa'], 2),
                'base_utilizada' => round($valorHora, 6),
                'tasa_aplicada' => $tramo['tasa'],
                'cantidad' => $tramo['horas'],
                'formula_texto' => "Honorario/240 ({$valorHora}) × {$tramo['horas']} horas aprobadas × {$tramo['tasa']}"
                    .($asistencia['detalle_horas_extra'][str_replace('HE_', '', $tramo['codigo'])] ?? '' ? ' — '.($asistencia['detalle_horas_extra'][str_replace('HE_', '', $tramo['codigo'])]) : ''),
            ];
        }

        if ($asistencia['minutos_tardanza'] > 0 && ! $pagoPorHora) {
            $valorMinuto = $valorHora / 60;
            $egresos[] = [
                'codigo' => 'DESCUENTO_TARDANZA',
                'monto' => round($valorMinuto * $asistencia['minutos_tardanza'], 2),
                'base_utilizada' => round($valorMinuto, 6),
                'tasa_aplicada' => null,
                'cantidad' => $asistencia['minutos_tardanza'],
                'formula_texto' => "Honorario/240/60 ({$valorMinuto}) × {$asistencia['minutos_tardanza']} minutos configurados",
            ];
        }

        if (! $pagoPorDiasPresentes && ! $pagoPorHora && $asistencia['dias_falta'] > 0) {
            $valorDia = $honorarioBruto / 30;
            $egresos[] = [
                'codigo' => 'DESCUENTO_FALTA',
                'monto' => round($valorDia * $asistencia['dias_falta'], 2),
                'base_utilizada' => round($valorDia, 6),
                'tasa_aplicada' => null,
                'cantidad' => $asistencia['dias_falta'],
                'formula_texto' => "Honorario/30 ({$valorDia}) × {$asistencia['dias_falta']} días configurados",
            ];
        }

        // Adelantos/descuentos operativos que RR.HH. registró para este
        // locador+ciclo (colaborador_conceptos_periodo). CicloRemunerativoService::
        // Los descuentos y adicionales permitidos para honorarios se enrutan
        // por el tipo real del catálogo, nunca se asume.
        foreach ($conceptosManuales as $manual) {
            if ($manual['tipo'] === 'egreso') {
                $egresos[] = $manual['linea'];
            } else {
                $ingresos[] = $manual['linea'];
            }
        }

        array_unshift($egresos, $this->retencionCuarta($colaborador, $ingresos, $egresos, $parametros));

        $totalIngresos = round(collect($ingresos)->sum('monto'), 2);
        $totalEgresos = round(collect($egresos)->sum('monto'), 2);

        return [
            'regimen_laboral' => 'Locacion de Servicios',
            'sueldo_basico' => $honorarioBruto,
            // dias_pagados no aplica a un recibo por honorarios (no hay
            // prorrateo por asistencia) — se deja en 0 porque la columna de
            // boletas no admite null, nunca debe leerse como "días trabajados".
            'dias_pagados' => 0.0,
            // Un locador puede participar en Asistencia si fue configurado
            // para ello; la boleta refleja si el período produjo resultados.
            'asistencia_procesada' => $asistencia['asistencia_procesada'],
            'dias_falta' => $asistencia['dias_falta'],
            'minutos_tardanza' => $asistencia['minutos_tardanza'],
            'ingresos' => $ingresos,
            'egresos' => $egresos,
            'aportaciones' => [],
            'total_ingresos' => $totalIngresos,
            'total_egresos' => $totalEgresos,
            'total_aportaciones' => 0.0,
            'neto_a_pagar' => round($totalIngresos - $totalEgresos, 2),
            'snapshot_parametros_version' => $parametros['version_id'],
            'snapshot_reglas_version' => $pagoPorHora
                ? 'recibos-honorarios-v4-por-hora'
                : ($pagoPorDiasPresentes
                    ? 'recibos-honorarios-v3-dias-presentes'
                    : 'recibos-honorarios-v2-asistencia-configurable'),
            'alertas' => $alertas,
        ];
    }

    /**
     * Retención de 4ta sobre el importe del recibo por honorarios: todo lo
     * que se paga por el servicio (honorario, feriados, horas extra y
     * adicionales) menos lo que no se prestó (faltas, tardanzas, clases no
     * brindadas) y menos el adelanto, que no forma parte de este recibo.
     *
     * El umbral se compara ANTES de restar el adelanto: pedir uno no cambia
     * lo ganado en el mes, así que no debe librar de la retención. Los demás
     * descuentos (compra de mercadería, error operativo, consumos) son
     * deudas del locador, no un menor servicio: no reducen la base.
     *
     * @return array<string, mixed> Línea de egreso RETENCION_RENTA_4TA.
     */
    private function retencionCuarta(Colaborador $colaborador, array $ingresos, array $egresos, array $parametros): array
    {
        $adicionales = round(collect($ingresos)->where('codigo', '!=', 'HONORARIO_BRUTO')->sum('monto'), 2);
        $noPrestado = round(collect($egresos)->whereIn('codigo', self::DESCUENTOS_DEL_SERVICIO)->sum('monto'), 2);
        $adelanto = round(collect($egresos)->where('codigo', 'ADELANTO_SUELDO')->sum('monto'), 2);
        $servicio = max(0.0, round(collect($ingresos)->sum('monto') - $noPrestado, 2));
        $base = max(0.0, round($servicio - $adelanto, 2));
        $tasa = $parametros['tasa_retencion_4ta'];
        $umbral = $parametros['umbral_retencion_4ta'];

        $monto = 0.0;
        if ($colaborador->tiene_suspension_renta_4ta) {
            $formula = 'Sin retención — el colaborador presentó constancia de suspensión de retenciones de renta de 4ta.';
        } elseif ($servicio <= $umbral) {
            $formula = "Sin retención — el total del servicio (S/ {$servicio}) no supera el umbral vigente (S/ {$umbral}).";
        } else {
            $monto = round($base * $tasa, 2);
            $detalle = array_filter([
                $adicionales > 0 ? "incluye S/ {$adicionales} en feriados, horas extra y adicionales" : null,
                $noPrestado > 0 ? "resta S/ {$noPrestado} por faltas y tardanzas" : null,
                $adelanto > 0 ? "resta S/ {$adelanto} de adelanto" : null,
            ]);
            $formula = "{$tasa} × total del recibo (S/ {$base})".($detalle ? ' — '.implode('; ', $detalle) : '')." — supera el umbral de S/ {$umbral}";
        }

        return [
            'codigo' => 'RETENCION_RENTA_4TA',
            'monto' => $monto,
            'base_utilizada' => $base,
            'tasa_aplicada' => $colaborador->tiene_suspension_renta_4ta ? null : $tasa,
            'cantidad' => null,
            'formula_texto' => $formula,
        ];
    }

    /**
     * Mismo patrón que CalcularBoletaColaborador::conceptosDelPeriodo() —
     * ver ese método para el detalle de por qué el tipo se toma siempre del
     * catálogo, nunca se asume aquí.
     *
     * @return array<int, array{tipo: string, linea: array}>
     */
    private function conceptosDelPeriodo(Colaborador $colaborador, ?int $cicloId): array
    {
        if (! $cicloId) {
            return [];
        }

        return ColaboradorConceptoPeriodo::where('ciclo_id', $cicloId)
            ->where('colaborador_id', $colaborador->id)
            ->with('concepto')
            ->get()
            ->map(fn (ColaboradorConceptoPeriodo $item) => [
                'tipo' => $item->concepto->tipo,
                'linea' => [
                    'codigo' => $item->concepto->codigo,
                    'monto' => (float) $item->monto,
                    'base_utilizada' => null,
                    'tasa_aplicada' => null,
                    'cantidad' => null,
                    'formula_texto' => 'Monto ingresado por RR.HH. para este período'.($item->motivo ? " — {$item->motivo}" : ''),
                    'concepto_definicion_id' => $item->concepto_definicion_id,
                ],
            ])
            ->values()
            ->all();
    }

    private function obtenerAsistenciaConfigurada(Colaborador $colaborador, string $fechaInicio, string $fechaFin): array
    {
        $condiciones = ColaboradorCondicionLaboral::where('colaborador_id', $colaborador->id)
            ->whereDate('vigencia_desde', '<=', $fechaFin)
            ->orderBy('vigencia_desde')
            ->orderBy('id')
            ->get();

        $resultados = AsistenciaResultadoDiario::where('colaborador_id', $colaborador->id)
            ->whereBetween('fecha', [$fechaInicio, $fechaFin])
            ->get();

        $minutosTardanza = (int) $resultados->sum(function (AsistenciaResultadoDiario $resultado) use ($condiciones, $colaborador) {
            $config = $this->configuracionEnFecha($condiciones, $resultado->fecha->toDateString(), $colaborador);

            return $config['contabilizar_tardanzas'] ? (int) $resultado->minutos_tardanza : 0;
        });

        $diasFalta = (float) $resultados->filter(function (AsistenciaResultadoDiario $resultado) use ($condiciones, $colaborador) {
            $config = $this->configuracionEnFecha($condiciones, $resultado->fecha->toDateString(), $colaborador);

            // Del 27 al cierre la asistencia sigue en revisión de RR. HH.;
            // no se descuenta hasta contar con las marcaciones definitivas.
            return $config['contabilizar_faltas']
                && $resultado->estado === 'falta'
                && $resultado->fecha->day < 27;
        })->count();
        $diasPresentes = (float) $resultados->where('estado', 'presente')->count();
        $fechasPresentes = $resultados->where('estado', 'presente')
            ->sortBy('fecha')
            ->map(fn (AsistenciaResultadoDiario $resultado) => $resultado->fecha->format('d/m'))
            ->values()
            ->all();

        $horasExtraAprobadas = AsistenciaHoraExtra::where('colaborador_id', $colaborador->id)
            ->whereBetween('fecha', [$fechaInicio, $fechaFin])
            ->where('estado', AsistenciaHoraExtra::ESTADO_APROBADO)
            // El adicional contractual por feriado se calcula como un día
            // de honorario; no se duplica con la aprobación automática HE_100.
            ->whereDoesntHave('resultado', fn ($query) => $query->where('tipo_dia', 'feriado'))
            ->get()
            ->filter(fn (AsistenciaHoraExtra $horaExtra) => $this->configuracionEnFecha(
                $condiciones,
                $horaExtra->fecha->toDateString(),
                $colaborador,
            )['contabilizar_horas_extra']);
        $minutosHe = $horasExtraAprobadas->groupBy('tasa')
            ->map(fn (Collection $items) => (int) $items->sum('minutos_aprobados'));
        $detalleHorasExtra = $horasExtraAprobadas->sortBy('fecha')->groupBy('tasa')
            ->map(fn (Collection $items) => $items->map(function (AsistenciaHoraExtra $horaExtra) {
                $minutos = (int) $horaExtra->minutos_aprobados;
                $duracion = intdiv($minutos, 60).' h'.($minutos % 60 ? ' '.($minutos % 60).' min' : '');

                return $horaExtra->fecha->format('d/m').' · '.$duracion;
            })->implode(', '))
            ->all();

        return [
            'asistencia_procesada' => $resultados->isNotEmpty(),
            'dias_presentes' => $diasPresentes,
            'fechas_presentes' => $fechasPresentes,
            'dias_falta' => $diasFalta,
            'minutos_tardanza' => $minutosTardanza,
            'horas_he25' => round((float) $minutosHe->get('25', 0) / 60, 2),
            'horas_he35' => round((float) $minutosHe->get('35', 0) / 60, 2),
            'horas_he100' => round((float) $minutosHe->get('100', 0) / 60, 2),
            'detalle_horas_extra' => $detalleHorasExtra,
        ];
    }

    private function configuracionEnFecha(Collection $condiciones, string $fecha, Colaborador $colaborador): array
    {
        $vigente = $condiciones
            ->filter(fn (ColaboradorCondicionLaboral $condicion) => $condicion->vigencia_desde->toDateString() <= $fecha)
            ->last();

        return [
            'contabilizar_tardanzas' => (bool) ($vigente?->contabilizar_tardanzas ?? $colaborador->contabilizar_tardanzas ?? true),
            'contabilizar_faltas' => (bool) ($vigente?->contabilizar_faltas ?? $colaborador->contabilizar_faltas ?? true),
            'contabilizar_horas_extra' => (bool) ($vigente?->contabilizar_horas_extra ?? $colaborador->contabilizar_horas_extra ?? true),
        ];
    }
}
