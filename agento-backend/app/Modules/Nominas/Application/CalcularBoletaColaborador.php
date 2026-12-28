<?php

namespace App\Modules\Nominas\Application;

use App\Modules\Asistencia\Models\AsistenciaHoraExtra;
use App\Modules\Asistencia\Models\AsistenciaIncidencia;
use App\Modules\Asistencia\Models\AsistenciaPermiso;
use App\Modules\Asistencia\Models\AsistenciaResultadoDiario;
use App\Modules\Asistencia\Services\AsistenciaOperacionService;
use App\Modules\Asistencia\Support\FechaOperativa;
use App\Modules\Nominas\Domain\RegimenCalculatorFactory;
use App\Modules\Nominas\Application\Liquidacion\BasesVariablesLiquidacion;
use App\Modules\Nominas\Models\BeneficioSocialDetalle;
use App\Modules\Nominas\Models\BoletaConcepto;
use App\Modules\Nominas\Models\ColaboradorConceptoPeriodo;
use App\Modules\Nominas\Models\ConceptoRemuneracion;
use App\Modules\Configuracion\Models\ReglaDescuentoTardanza;
use App\Modules\Nominas\Support\ParametrosVigentesResolver;
use App\Modules\Nominas\Support\PeriodoAsistenciaCiclo;
use App\Modules\Nominas\Support\ProrateoCese;
use App\Modules\Nominas\Support\ProrateoIngresoTardio;
use App\Modules\Nominas\Support\ProrateoRango;
use App\Modules\Nominas\Support\TramosSueldoMes;
use App\Modules\Nominas\Support\ValorHoraOrdinaria;
use App\Modules\Nominas\Application\Quinta\AjusteFinalQuintaCese;
use App\Modules\Nominas\Models\QuintaAjusteCese;
use App\Modules\Personas\Models\Colaborador;
use App\Modules\Personas\Models\ColaboradorCondicionLaboral;
use App\Modules\Personas\Models\ColaboradorHorarioAsignacion;
use App\Modules\Personas\Models\ColaboradorRemuneracion;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use RuntimeException;
use App\Modules\Nominas\Domain\RetencionJudicialCalculator;
use App\Modules\Nominas\Models\RetencionJudicial;

/**
 * Orquesta el cálculo de UNA boleta para un colaborador dentro de un ciclo,
 * siguiendo el pseudocódigo de la Sección 2.14 del encargo:
 * asistencia + parámetros vigentes + motor del régimen → ingresos/egresos/
 * aportaciones → neto + snapshots de auditoría. No persiste nada —
 * BoletaService decide cómo guardar el resultado (transacción, versión).
 */
class CalcularBoletaColaborador
{
    public function __construct(
        private readonly AsistenciaOperacionService $asistenciaOperacion,
        private readonly FechaOperativa $fechaOperativa,
        private readonly AjusteFinalQuintaCese $quintaCese,
        private readonly BasesVariablesLiquidacion $bases,
    ) {}

    /**
     * @param  int|null  $cicloId  Necesario para recoger comisiones/bonos del período
     *   (colaborador_conceptos_periodo) y para excluir la boleta del propio
     *   ciclo del histórico de gratificaciones/renta anual. Null solo en
     *   contexto de prueba manual sin ciclo real todavía creado.
     * @param  string|null  $fechaPago  V3 Fase 6F.2.3 — ciclo.fecha_pago,
     *   ÚNICA fecha que debe usarse para resolver la Remuneración Máxima
     *   Asegurable (RMA) de AFP_PRIMA_SEGURO (Fase 6F.2.2: la RMA está
     *   normada como "vigente a la fecha de pago", a diferencia de RMV/UIT/
     *   tasas, que siguen usando $fechaCorte sin cambios). Null solo en
     *   flujos sin ciclo real (previsualización) — en ese caso se usa
     *   $fechaCorte como estimación explícita, marcada en `alertas`, nunca
     *   de forma silenciosa.
     * @return array{
     *   regimen_laboral: string, sueldo_basico: float, dias_pagados: float,
     *   asistencia_procesada: bool, dias_falta: float, minutos_tardanza: int,
     *   ingresos: array<int, array>, egresos: array<int, array>, aportaciones: array<int, array>,
     *   total_ingresos: float, total_egresos: float, total_aportaciones: float, neto_a_pagar: float,
     *   snapshot_parametros_version: string, snapshot_reglas_version: string, alertas: array<int, string>,
     * }
     */
    public function calcular(Colaborador $colaborador, string $fechaInicio, string $fechaFin, string $fechaCorte, ?int $cicloId = null, ?string $fechaPago = null, ?float $salarioBaseOverride = null, ?string $finAsistencia = null, bool $prorratearRango = false): array
    {
        $regimen = $colaborador->regimen_laboral ?: 'General';
        $calculadora = RegimenCalculatorFactory::paraRegimen($regimen);
        $parametros = ParametrosVigentesResolver::paraRegimen($colaborador->empresa, $regimen, $fechaCorte);

        $remuneracion = ColaboradorRemuneracion::where('colaborador_id', $colaborador->id)
            ->whereDate('vigencia_desde', '<=', $fechaFin)
            ->orderByDesc('vigencia_desde')
            ->orderByDesc('id')
            ->first();

        if (! $remuneracion && $salarioBaseOverride === null) {
            throw new RuntimeException("El colaborador #{$colaborador->id} no tiene remuneración vigente durante el período pagado hasta {$fechaFin}.");
        }

        $sueldoBasico = (float) ($remuneracion?->salario ?? $salarioBaseOverride);
        $alertas = [];

        // Cambio de sueldo a mitad de mes: el básico se paga por tramos (cada
        // sueldo por sus días) y no el mes entero con el último sueldo. Faltas,
        // tardanzas y horas extra se valorizan con ese sueldo ponderado del mes.
        $tramosSueldo = $salarioBaseOverride === null ? TramosSueldoMes::resolver($colaborador->id, $fechaInicio, $fechaFin) : null;
        if ($tramosSueldo) {
            $sueldoBasico = $tramosSueldo['sueldo_ponderado'];
            $cambios = collect($tramosSueldo['tramos'])->skip(1)
                ->map(fn ($t) => Carbon::parse($t['desde'])->format('d/m/Y').' (S/ '.number_format($t['salario'], 2, '.', ',').')')->join(', ');
            $alertas[] = "Cambio de sueldo dentro del mes desde el {$cambios}: el básico se paga por tramos ("
                .TramosSueldoMes::formula($tramosSueldo).'). Faltas, tardanzas y horas extra se valorizan con ese sueldo ponderado del mes.';
        }

        if ($aviso = self::avisoSueldoBajoRmv($colaborador, $sueldoBasico, (float) ($parametros['rmv'] ?? 0))) {
            $alertas[] = $aviso;
        }
        if ($colaborador->afp_id !== null && ! $colaborador->esHonorarios() && blank($colaborador->cuspp)) {
            $alertas[] = 'Afiliado a AFP sin CUSPP: el aporte se calcula, pero no podrá declararse en AFPnet ni en el PLAME hasta completar el código en su ficha.';
        }

        // V3 P3/T1 — la condición de confianza SIEMPRE se resuelve por
        // fecha dentro de obtenerAsistenciaDelPeriodo() (nunca acá con un
        // solo booleano para todo el período): un cambio de condición a
        // mitad de mes solo debe neutralizar los días posteriores a su
        // vigencia real, nunca el mes completo retroactivamente.
        // $finAsistencia solo lo usa el Proyectado de planilla (ver
        // PeriodoAsistenciaCiclo::acotar()); la planilla real nunca lo pasa.
        $periodoAsistencia = PeriodoAsistenciaCiclo::acotar(PeriodoAsistenciaCiclo::resolver($fechaInicio, $fechaFin, $fechaCorte), $finAsistencia);
        $asistencia = $this->obtenerAsistenciaDelPeriodo(
            $colaborador, $periodoAsistencia['inicio'], $periodoAsistencia['fin']
        );

        $condicionVigenteCorte = ColaboradorCondicionLaboral::vigenteEn($colaborador->id, $fechaCorte);
        if ($condicionVigenteCorte?->es_trabajador_confianza) {
            // Los aportes obligatorios (AFP/ONP, EsSalud, renta 5ta) NO
            // cambian por esto — siguen calculándose normal más abajo,
            // dependen del sueldo básico completo, no de esta neutralización.
            $alertas[] = 'Trabajador de confianza — no se aplican descuentos por tardanza, horario desplazado, horas incompletas ni ingresos por horas extra en los días bajo esa condición; se paga el sueldo básico completo.';
        }

        if (! $asistencia['asistencia_procesada']) {
            // El básico/tardanza de este cálculo se basan en 0 faltas y 0
            // minutos de tardanza porque Asistencia todavía no procesó el
            // período — NO porque el colaborador tenga asistencia perfecta.
            // La UI debe mostrar "Sin procesar", nunca el número como si
            // fuera un resultado confirmado.
            $alertas[] = 'Asistencia del período aún no procesada — el cálculo asume 0 faltas y 0 minutos de tardanza hasta que se procese.';
        }
        $ingresos = [];
        $egresos = [];
        $aportaciones = [];

        // --- Ingresos ---
        $basico = $calculadora->calcularBasico($sueldoBasico, $asistencia['dias_falta'], $asistencia['horas_permiso_sin_goce']);
        $diasPagados = $basico['dias_pagados'];
        if ($tramosSueldo) {
            $basico['linea']['formula_texto'] = 'Sueldo por tramos: '.TramosSueldoMes::formula($tramosSueldo).' — '.$basico['linea']['formula_texto'];
        }

        // calcularBasico() no conoce fecha_ingreso (solo recibe dias_falta,
        // que nunca incluye días previos al ingreso porque Asistencia ni
        // genera fila para esas fechas) — así que un colaborador que
        // ingresa a mitad de $fechaInicio cobraba el mes nominal completo.
        // Se muta $basico['linea'] explícitamente (no solo la variable
        // $diasPagados): si no, dias_pagados queda correcto en la boleta
        // pero el monto de la línea de ingreso sigue sin prorratear.
        $diasNoPagadosPorIngresoTardio = ProrateoIngresoTardio::diasNoPagados($colaborador->fecha_ingreso, $fechaInicio);
        // El cese ya no paga el mes dentro de la liquidación: la boleta
        // normal del ciclo paga hasta la fecha de cese (inclusive).
        $diasNoPagadosPorCese = ProrateoCese::diasNoPagados($colaborador->fecha_cese, $fechaInicio, $fechaFin);
        // Solo el Proyectado de planilla por rango (ej. una quincena); la
        // planilla real nunca lo activa.
        $diasNoPagadosPorRango = $prorratearRango ? ProrateoRango::diasNoPagados($fechaInicio, $fechaFin, $colaborador->fecha_cese) : 0.0;
        $diasPagados = max(0, $diasPagados - $diasNoPagadosPorIngresoTardio - $diasNoPagadosPorCese - $diasNoPagadosPorRango);
        if ($diasNoPagadosPorIngresoTardio > 0 || $diasNoPagadosPorCese > 0 || $diasNoPagadosPorRango > 0) {
            $basico['linea']['monto'] = round(($sueldoBasico / 30) * $diasPagados, 2);
            $basico['linea']['cantidad'] = $diasPagados;
            $basico['linea']['formula_texto'] = "({$sueldoBasico} / 30) × {$diasPagados} días pagados"
                .($diasNoPagadosPorIngresoTardio > 0 ? " — excluye {$diasNoPagadosPorIngresoTardio} día(s) previos al ingreso ({$colaborador->fecha_ingreso->toDateString()})" : '')
                .($diasNoPagadosPorCese > 0 ? " — excluye {$diasNoPagadosPorCese} día(s) posteriores al cese ({$colaborador->fecha_cese->toDateString()})" : '')
                .($diasNoPagadosPorRango > 0 ? " — excluye {$diasNoPagadosPorRango} día(s) fuera del rango {$fechaInicio} a {$fechaFin}" : '');
            if ($diasNoPagadosPorCese > 0) {
                $alertas[] = "Colaborador cesado el {$colaborador->fecha_cese->format('d/m/Y')}: la boleta paga hasta esa fecha. Los beneficios (CTS, gratificación y vacaciones truncas) se liquidan aparte en Liquidaciones.";
            }
        }

        // SUNAT distingue Remuneración Vacacional (Tabla 22: 0118) de
        // Remuneración/Jornal Básico (0121) — calcularBasico() ya paga el
        // mes completo incluyendo los días de vacaciones (no los descuenta
        // de dias_pagados, a diferencia de una falta), así que acá solo se
        // DESCOMPONE esa misma línea en dos, nunca se suma un monto nuevo
        // encima (evita duplicar sueldo). No se toca PlanillaDependienteCalculator.
        $vacaciones = $this->asistenciaOperacion->vacacionesTomadas($colaborador, $fechaInicio, $fechaFin);
        $diasVacaciones = min($vacaciones['dias'], $diasPagados);

        if ($diasVacaciones > 0) {
            $montoVacacional = round(($sueldoBasico / 30) * $diasVacaciones, 2);
            $ingresos[] = [
                ...$basico['linea'],
                'monto' => round($basico['linea']['monto'] - $montoVacacional, 2),
                'cantidad' => $diasPagados - $diasVacaciones,
                'formula_texto' => $basico['linea']['formula_texto']." — excluye {$diasVacaciones} día(s) de vacaciones tomadas (ver Remuneración Vacacional)",
            ];
            $ingresos[] = [
                'codigo' => 'REMUNERACION_VACACIONAL',
                'monto' => $montoVacacional,
                'base_utilizada' => $sueldoBasico,
                'tasa_aplicada' => null,
                'cantidad' => $diasVacaciones,
                'formula_texto' => "({$sueldoBasico} / 30) × {$diasVacaciones} día(s) de vacaciones tomadas en el período",
            ];
        } else {
            $ingresos[] = $basico['linea'];
        }

        // Valor hora con la remuneración ordinaria (básico + asignación
        // familiar) y la jornada real del período (D.S. 007-2002-TR art. 12).
        $asignacionFamiliar = $calculadora->calcularAsignacionFamiliar((bool) $colaborador->tiene_hijos_asignacion_familiar, $parametros);
        foreach ($calculadora->calcularHorasExtra($sueldoBasico, $asistencia['horas_he25'], $asistencia['horas_he35'], $asistencia['horas_he100'], $parametros, (float) ($asignacionFamiliar['monto'] ?? 0), $asistencia['horas_jornada']) as $linea) {
            $tasa = str_replace('HE_', '', $linea['codigo']);
            if ($detalle = $asistencia['detalle_horas_extra'][$tasa] ?? null) {
                // La pantalla de boleta ya muestra formula_texto debajo del
                // concepto: deja visible la fecha y duración que originaron
                // el pago (especialmente útil para feriado/descanso).
                $linea['formula_texto'] .= " — {$detalle}";
            }
            $ingresos[] = $linea;
        }
        if ($asistencia['horas_he25'] + $asistencia['horas_he35'] + $asistencia['horas_he100'] > 0
            && ($aviso = ValorHoraOrdinaria::avisoProvisional($asistencia['horas_jornada']))) {
            $alertas[] = $aviso;
        }

        if ($asignacionFamiliar) {
            $ingresos[] = $asignacionFamiliar;
        }

        // Las comisiones/bonos/adelantos que RR.HH. registró para este
        // período (colaborador_conceptos_periodo) se enrutan según el TIPO
        // real del concepto en el catálogo — nunca se asume que todo lo
        // manual es un ingreso. Un adelanto de sueldo (tipo=egreso) debe
        // descontar, no sumar (Sección 47).
        $conceptosManuales = $this->conceptosDelPeriodo($colaborador, $cicloId);
        $reintegros = collect($conceptosManuales)->pluck('linea.periodo_origen')->filter()->unique();
        if ($reintegros->isNotEmpty()) {
            $alertas[] = 'Incluye reintegros de '.$reintegros->map(fn ($p) => self::nombreMes($p))->join(', ').': la 5ta se retiene este mes (renta percibida); EsSalud y AFP/ONP corresponden al mes de origen, rectifica su PLAME si el monto lo amerita.';
        }
        foreach ($conceptosManuales as $manual) {
            if ($manual['tipo'] === 'egreso') {
                $egresos[] = $manual['linea'];
            } else {
                $ingresos[] = $manual['linea'];
            }
        }

        $codigosIngreso = collect($ingresos)->pluck('codigo')->unique()->values();
        $catalogoIngresos = ConceptoRemuneracion::whereIn('codigo', $codigosIngreso)->get()->keyBy('codigo');

        $baseRemunerativa = $this->sumarPorFlag($ingresos, $catalogoIngresos, 'es_remunerativo_laboral');
        $baseAfectaRenta5ta = $this->sumarPorFlag($ingresos, $catalogoIngresos, 'afecta_renta_5ta');

        // --- Egresos ---
        // V3 Fase 6D/6F.1 — la tardanza se calcula ANTES de AFP/ONP (antes
        // ocurría al revés) porque ONP, Renta 5ta y (desde Fase 6F.1) AFP
        // necesitan consumir la base YA neta de tardanza — Informe SUNAT
        // N.° 004-2014-SUNAT/5D0000, Conclusión 1, para ONP/Renta 5ta, y el
        // Artículo 30 del TUO de la Ley del SPP (D.S. 054-97-EF) para AFP:
        // "toda vez que ésta debe estar integrada únicamente por los
        // importes que hubieren sido efectivamente percibidos".
        //
        // $asistencia['minutos_tardanza'] ya llega consolidado desde
        // obtenerAsistenciaDelPeriodo() (HD aprobado, contabilizar_tardanzas
        // = false y trabajador de confianza ya la neutralizan ahí) — por eso
        // $tardanza['monto'] es directamente la tardanza REMUNERATIVA final,
        // nunca los minutos brutos detectados por Asistencia.
        $reglasDescuentoTardanza = ReglaDescuentoTardanza::where('empresa_id', $colaborador->empresa_id)
            ->orderBy('orden')
            ->get(['minutos_desde', 'minutos_hasta', 'tipo', 'valor'])
            ->map(fn ($r) => $r->toArray())
            ->all();
        $tardanza = $calculadora->calcularDescuentoTardanza($sueldoBasico, $asistencia['minutos_tardanza'], $reglasDescuentoTardanza);
        $egresos[] = $tardanza;

        // V3 A10 — HI aprobado: el día se sigue pagando completo en
        // calcularBasico() (sí asistió), y este descuento proporcional por
        // los minutos de salida anticipada aprobados es lo que efectivamente
        // deja el pago equivalente a "solo las horas trabajadas". Mismo
        // divisor que la tardanza (sueldo/240/60) — no se inventa uno nuevo.
        //
        // V3 Fase 6A — a diferencia de DESCUENTO_TARDANZA (que sí tiene
        // codigo_plame configurado y por eso puede mostrarse siempre en
        // S/0.00 sin problema), este concepto todavía no tiene clasificación
        // PLAME homologada. calcularDescuentoHorasIncompletas() SIEMPRE
        // devuelve una línea (por diseño, no se toca esa fórmula) — pero acá
        // solo se agrega a egresos (y por tanto solo se persiste en
        // boleta_conceptos) cuando el monto es efectivamente > 0. Mismo
        // patrón ya usado en este método para asignación familiar/renta 5ta
        // (conceptos opcionales que solo se agregan si aplican), no una
        // abstracción nueva. Sin esta guarda, CADA boleta —tuviera HI o
        // no— quedaba con una fila S/0.00 sin codigo_plame, y
        // PlameValidator bloqueaba el .rem de absolutamente todas. El código
        // PLAME de este concepto sigue sin homologar (V3 Fase 6B) — eso NO
        // cambia acá, solo su efecto sobre las bases previsionales (6E.1).
        $horasIncompletas = $calculadora->calcularDescuentoHorasIncompletas($sueldoBasico, $asistencia['minutos_horas_incompletas_aprobadas']);
        if ((float) $horasIncompletas['monto'] > 0) {
            $egresos[] = $horasIncompletas;
        }

        // V3 Fase 6E.1/6F.1 — tardanza e HI remunerativas se calculan ANTES
        // de AFP/ONP (y se suman en un solo descuento) porque ONP, EsSalud,
        // Renta 5ta y (desde Fase 6F.1) AFP deben consumir la base ya neta de
        // AMBAS. Fundamento: Informe SUNAT 004-2014-SUNAT/5D0000 (ONP/Renta
        // 5ta, tardanza y permisos) + definición SUNAT de la base de EsSalud
        // como "remuneración DEVENGADA en el mes" (Fase 6E) + Artículo 30 del
        // TUO de la Ley del SPP — D.S. 054-97-EF (Fase 6F): la remuneración
        // asegurable es "el total de las rentas... percibidas en dinero" —
        // el mismo test de "percibido/devengado" que ya se aplicó a
        // ESSALUD/ONP/Quinta, ahora también a AFP. Un trabajador con
        // tardanza o HI aprobada no percibió ni devengó esos minutos, así
        // que tampoco forman parte de ninguna de las 4 bases.
        //
        // $asistencia['minutos_tardanza'] y
        // $asistencia['minutos_horas_incompletas_aprobadas'] ya llegan
        // consolidados desde obtenerAsistenciaDelPeriodo() (HD aprobado,
        // contabilizar_tardanzas=false y confianza ya los neutralizan ahí) —
        // por eso $tardanza['monto']/$horasIncompletas['monto'] son
        // directamente el descuento REMUNERATIVO final de cada uno, nunca
        // los minutos brutos detectados por Asistencia. HI pendiente o
        // rechazada ya llega en 0 desde ese mismo punto (V3 A2/T2, mismo
        // criterio que HE), por lo que nunca reduce estas bases.
        $descuentoRemunerativoAsistencia = $tardanza['monto'] + $horasIncompletas['monto'];
        $baseRemunerativaNetaAsistencia = max(0, $baseRemunerativa - $descuentoRemunerativoAsistencia);
        // Renta 5ta usa su propio flag (afecta_renta_5ta), distinto de
        // es_remunerativo_laboral — no necesariamente suman lo mismo (ej. un
        // concepto puede ser remunerativo pero no afecto a renta 5ta, o
        // viceversa), así que se resuelve como una base separada, no
        // reutilizando $baseRemunerativaNetaAsistencia.
        $baseAfectaRenta5taNetaAsistencia = max(0, $baseAfectaRenta5ta - $descuentoRemunerativoAsistencia);

        // V3 Fase 6F.1 — ONP y AFP ya usan la misma base neta de asistencia
        // (Art. 30 TUO SPP homologado en Fase 6F), así que la distinción por
        // sistema_previsional que existía desde la Fase 6D ya no aplica acá
        // — se retira en vez de mantenerla sin uso real.
        //
        // V3 Fase 6F.2.1 — la Remuneración Máxima Asegurable (RMA) SOLO se
        // resuelve para afiliados AFP: ONP nunca la usa (su rama ni siquiera
        // recibe el parámetro dentro de calcularAporteAfpOnp()), así que
        // consultarla únicamente en la rama AFP evita que la ausencia de
        // este parámetro bloquee a colaboradores ONP o cualquier otro flujo
        // que no la necesite (Fase 6F.2, Sección 14).
        //
        // V3 Fase 6F.2.3 — la RMA se resuelve por $fechaPago (ciclo.fecha_pago),
        // NUNCA por $fechaCorte — son fechas distintas a propósito (Fase
        // 6F.2.2). Una boleta real siempre trae $fechaPago (columna
        // required desde la creación del ciclo); solo la previsualización
        // sin ciclo (BoletaService::previsualizarPlanilla()) no la tiene,
        // y en ese caso se usa $fechaCorte como estimación EXPLÍCITA — vía
        // `alertas`, el mismo mecanismo ya usado para otras advertencias no
        // vinculantes de este método (ej. "asistencia aún no procesada") —
        // nunca de forma silenciosa.
        $fechaRma = $fechaPago ?? $fechaCorte;
        if ($colaborador->sistema_previsional !== 'onp' && $fechaPago === null) {
            $alertas[] = 'Fecha de pago no disponible (cálculo sin ciclo real) — la Remuneración Máxima Asegurable (RMA) de la prima AFP se estimó usando la fecha de corte de asistencia; el monto real puede variar si la fecha de pago efectiva cae en un trimestre distinto de RMA.';
        }
        $rmaAfp = $colaborador->sistema_previsional === 'onp'
            ? null
            : ParametrosVigentesResolver::rmaAfp($colaborador->empresa, $regimen, $fechaRma);

        foreach ($calculadora->calcularAporteAfpOnp($colaborador, $baseRemunerativaNetaAsistencia, $parametros, $fechaCorte, $rmaAfp) as $linea) {
            $egresos[] = $linea;
        }

        // V3 Fase 6D/6E.1 — misma lógica que ONP, con su propia base
        // (afecta_renta_5ta) ya neta de tardanza e HI: el Informe SUNAT
        // 004-2014-SUNAT/5D0000 cubre explícitamente Renta de 5ta junto con
        // ESSALUD/ONP. $baseAfectaRenta5taNetaAsistencia es el parámetro que
        // calcularRenta5ta() usa como "ingreso mensual afecto" tanto para el
        // mes en curso como para la proyección de gratificación — no hay
        // reconstrucción interna de la base que este cambio deje sin efecto.
        // Mes del cese: ajuste final único compartido con la liquidación
        // (Reglamento LIR art. 41 d), nunca la retención mensual proyectada.
        $quintaCese = null;
        if (AjusteFinalQuintaCese::esMesDelCese($colaborador, $fechaInicio, $fechaFin) && ! empty($parametros['tramos_renta_5ta'])) {
            $quintaCese = $this->quintaCese->calcular($colaborador, QuintaAjusteCese::BOLETA, $baseAfectaRenta5taNetaAsistencia, $parametros, ['ciclo_id' => $cicloId]);
            if ($linea = $this->quintaCese->linea($quintaCese)) {
                if ($linea['tipo'] === 'egreso') {
                    $egresos[] = $linea;
                } else {
                    $ingresos[] = $linea;
                }
            }
            if ($quintaCese['mensaje']) {
                $alertas[] = 'Renta de 5ta: '.$quintaCese['mensaje'];
            }
        } elseif ($renta5ta = $this->calcularRenta5ta($colaborador, $baseAfectaRenta5taNetaAsistencia, $parametros, $fechaCorte, $cicloId)) {
            $egresos[] = $renta5ta;
        }

        // Retención judicial por alimentos: va después de AFP/ONP y 5ta porque
        // se calcula sobre lo que queda tras los descuentos de ley. No toca
        // ninguna base (es un egreso sin flags).
        $retencionJudicial = $this->retencionJudicial($colaborador, $ingresos, $egresos, $fechaInicio, $fechaFin);
        if ($retencionJudicial['linea']) {
            $egresos[] = $retencionJudicial['linea'];
        }
        if ($retencionJudicial['alerta']) {
            $alertas[] = $retencionJudicial['alerta'];
        }

        // --- Aportaciones ---
        // V3 Fase 6D/6E.1 — EsSalud ya restaba la tardanza desde antes; ahora
        // reutiliza $baseRemunerativaNetaAsistencia (tardanza + HI, calculada
        // una sola vez más arriba) en vez de repetir la resta acá.
        $essalud = $calculadora->calcularEsSalud($baseRemunerativaNetaAsistencia, $parametros, $colaborador->empresa->seguroSaludAplicable());
        $aportaciones[] = $essalud['linea'];
        if ($essalud['piso_activado']) {
            $alertas[] = 'Se aplicó el piso legal de EsSalud (9% de la RMV vigente) porque el cálculo sobre la base remunerativa fue menor.';
        }

        $gratificacionesSemestre = $this->gratificacionesPercibidasSemestre($colaborador, $fechaCorte, $cicloId);
        foreach ($calculadora->calcularProvisiones($baseRemunerativa, $gratificacionesSemestre, $parametros) as $linea) {
            $aportaciones[] = $linea;
        }

        $totalIngresos = round(collect($ingresos)->sum('monto'), 2);
        $totalEgresos = round(collect($egresos)->sum('monto'), 2);
        $totalAportaciones = round(collect($aportaciones)->sum('monto'), 2);

        return [
            'regimen_laboral' => $regimen,
            'sueldo_basico' => $sueldoBasico,
            'dias_pagados' => $diasPagados,
            'asistencia_procesada' => $asistencia['asistencia_procesada'],
            'dias_falta' => $asistencia['dias_falta'],
            'minutos_tardanza' => $asistencia['minutos_tardanza'],
            'ingresos' => $ingresos,
            'egresos' => $egresos,
            'aportaciones' => $aportaciones,
            'total_ingresos' => $totalIngresos,
            'total_egresos' => $totalEgresos,
            'total_aportaciones' => $totalAportaciones,
            'neto_a_pagar' => round($totalIngresos - $totalEgresos, 2),
            'snapshot_parametros_version' => $parametros['version_id'],
            'snapshot_reglas_version' => 'planilla-dependiente-v1',
            'alertas' => $alertas,
            'quinta_cese' => $quintaCese,
        ];
    }

    public static function nombreMes(string $periodo): string
    {
        $meses = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'setiembre', 'octubre', 'noviembre', 'diciembre'];
        [$anio, $mes] = array_map('intval', explode('-', $periodo));

        return ($meses[$mes - 1] ?? $periodo).' '.$anio;
    }

    /**
     * Órdenes de retención judicial vigentes en el período, aplicadas sobre
     * ingresos − (AFP/ONP + 5ta + tardanza + horas incompletas).
     *
     * @return array{linea: ?array<string, mixed>, alerta: ?string}
     */
    private function retencionJudicial(Colaborador $colaborador, array $ingresos, array $egresos, string $fechaInicio, string $fechaFin): array
    {
        $ordenes = RetencionJudicial::where('colaborador_id', $colaborador->id)
            ->vigentesEntre($fechaInicio, $fechaFin)
            ->orderBy('vigencia_desde')
            ->get(['tipo', 'valor', 'expediente', 'beneficiario'])
            ->map(fn (RetencionJudicial $r) => $r->only(['tipo', 'valor', 'expediente', 'beneficiario']))
            ->all();
        if (! $ordenes) {
            return ['linea' => null, 'alerta' => null];
        }

        $deLey = ['AFP_APORTE_OBLIGATORIO', 'AFP_PRIMA_SEGURO', 'AFP_COMISION', 'ONP', 'RENTA_5TA', 'DESCUENTO_TARDANZA', 'DESCUENTO_HORAS_INCOMPLETAS'];
        $base = collect($ingresos)->sum('monto') - collect($egresos)->whereIn('codigo', $deLey)->sum('monto');

        return RetencionJudicialCalculator::calcular($ordenes, round((float) $base, 2));
    }

    /**
     * La clasificación remunerativo/renta-5ta SIEMPRE viene del catálogo
     * ConceptoRemuneracion — nunca de una lista hardcodeada acá (Sección 18).
     */
    private function sumarPorFlag(array $lineas, $catalogo, string $flag): float
    {
        return round(collect($lineas)->sum(function (array $linea) use ($catalogo, $flag) {
            $concepto = $catalogo->get($linea['codigo']);

            return ($concepto && $concepto->{$flag}) ? $linea['monto'] : 0;
        }), 2);
    }

    /**
     * Comisiones/bonos que RR.HH. ingresó para este colaborador+ciclo antes
     * de calcular (colaborador_conceptos_periodo, Sección 46).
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
                    'formula_texto' => $item->periodo_origen
                        ? 'Reintegro de '.self::nombreMes($item->periodo_origen).($item->motivo ? " — {$item->motivo}" : '')
                        : 'Monto ingresado por RR.HH. para este período'.($item->motivo ? " — {$item->motivo}" : ''),
                    'periodo_origen' => $item->periodo_origen,
                    // Si RR.HH. eligió una clasificación PLAME concreta
                    // (BONIFICACION/BONO_NO_REMUNERATIVO genéricos no la
                    // tienen por defecto), el snapshot debe usar ESE código,
                    // no el del concepto motor.
                    'concepto_definicion_id' => $item->concepto_definicion_id,
                ],
            ])
            ->values()
            ->all();
    }

    /**
     * Renta de 5ta — retención mensual según el art. 40 del Reglamento de la
     * LIR (procedimiento que publica SUNAT para el empleador):
     *
     *  1. Renta bruta anual proyectada = ingreso afecto del mes × meses que
     *     faltan (incluido el actual) + renta afecta ya percibida en el año
     *     (boletas propias de ciclos anteriores) + gratificaciones ordinarias
     *     de julio y diciembre con su bonificación extraordinaria (Ley 30334):
     *     las pagadas, por su importe real; las pendientes, proyectadas.
     *  2. − 7 UIT y escala del art. 53 → impuesto anual proyectado.
     *  3. Retención del mes:
     *       enero–marzo      impuesto / 12
     *       abril            (impuesto − retenido ene–mar) / 9
     *       mayo–julio       (impuesto − retenido ene–abr) / 8
     *       agosto           (impuesto − retenido ene–jul) / 5
     *       setiembre–nov.   (impuesto − retenido ene–ago) / 4
     *       diciembre        impuesto − retenido ene–nov (ajuste final)
     *     Para simplificar y quedar siempre del lado correcto se resta todo
     *     lo retenido en el año en ciclos anteriores (que en cada tramo es
     *     exactamente lo que pide el reglamento cuando no hay ciclos
     *     duplicados en un mismo mes).
     *
     * Antes se dividía el impuesto anual entre los meses restantes sin restar
     * lo ya retenido (en diciembre se retenía el impuesto de todo el año) y
     * la gratificación se proyectaba como 1/3 de sueldo al año en vez de dos
     * sueldos completos.
     */
    public function calcularRenta5ta(Colaborador $colaborador, float $ingresoMensualAfectoRenta5ta, array $parametros, string $fechaCorte, ?int $cicloId): ?array
    {
        if (empty($parametros['tramos_renta_5ta'])) {
            return null;
        }

        $fecha = Carbon::parse($fechaCorte);
        $mes = $fecha->month;
        $mesesRestantes = 13 - $mes; // incluye el mes actual

        $previo = $this->bases->quintaDelAnio($colaborador, $fecha->year, $cicloId);
        $ingresosYaPercibidos = (float) $previo['gravado'];
        $retenidoPrevio = max(0.0, (float) $previo['retenido']);

        $gratificaciones = $this->gratificacionesDelAnioParaQuinta($colaborador, $fecha->year, $ingresoMensualAfectoRenta5ta, $parametros);

        $ingresoAnualProyectado = round($ingresosYaPercibidos
            + ($ingresoMensualAfectoRenta5ta * $mesesRestantes)
            + $gratificaciones['total'], 2);

        $deduccion = $parametros['deduccion_5ta_uit'] * $parametros['uit'];
        $rentaNetaAnual = max(0, $ingresoAnualProyectado - $deduccion);
        $impuestoAnual = round(self::impuestoQuinta($rentaNetaAnual, $parametros), 2);

        [$divisor, $restaRetenido] = self::divisorQuinta($mes);
        $retenidoConsiderado = $restaRetenido ? $retenidoPrevio : 0.0;
        $retencionMensual = round(max(0.0, ($impuestoAnual - $retenidoConsiderado) / $divisor), 2);

        if ($retencionMensual <= 0) {
            return null;
        }

        $tramoTexto = $restaRetenido
            ? "(impuesto anual {$impuestoAnual} − retenido en el año {$retenidoConsiderado}) / {$divisor}"
            : "impuesto anual {$impuestoAnual} / {$divisor}";

        return [
            'codigo' => 'RENTA_5TA',
            'monto' => $retencionMensual,
            'base_utilizada' => round($rentaNetaAnual, 2),
            'tasa_aplicada' => null,
            'cantidad' => null,
            'formula_texto' => "Proyección anual {$ingresoAnualProyectado} (percibido {$ingresosYaPercibidos} + {$ingresoMensualAfectoRenta5ta} × {$mesesRestantes} meses + gratificaciones {$gratificaciones['total']}) − {$deduccion} ({$parametros['deduccion_5ta_uit']} UIT) = {$rentaNetaAnual} renta neta → {$tramoTexto}",
        ];
    }

    /**
     * Aviso (no bloqueante) cuando el sueldo pactado de un trabajador en
     * planilla es menor a la RMV vigente a la fecha de corte. La RMV sube
     * por decreto a mitad de año (DS 015-2026-TR: S/ 1,230 desde el
     * 01/10/2026) y los contratos no se actualizan solos. Practicantes y
     * locadores no se rigen por la RMV de la misma forma, así que se omiten.
     * La jornada parcial de menos de 4 horas diarias puede pagar la
     * proporción: por eso es aviso y no error.
     */
    public static function avisoSueldoBajoRmv(Colaborador $colaborador, float $sueldoBasico, float $rmv): ?string
    {
        if ($rmv <= 0 || $sueldoBasico <= 0 || $sueldoBasico >= $rmv) {
            return null;
        }
        if (($colaborador->tipo_trabajador ?? 'trabajador') !== 'trabajador' || $colaborador->esHonorarios()) {
            return null;
        }

        $sueldo = number_format($sueldoBasico, 2);
        $minimo = number_format($rmv, 2);

        return "Sueldo S/ {$sueldo} por debajo de la RMV vigente (S/ {$minimo}). Si trabaja jornada completa, actualiza su remuneración; solo una jornada parcial menor a 4 horas diarias puede pagarse en proporción.";
    }

    /**
     * Divisor del mes y si corresponde restar lo ya retenido (Reglamento LIR
     * art. 40). Diciembre devuelve divisor 1: es el ajuste final.
     *
     * @return array{0: int, 1: bool}
     */
    public static function divisorQuinta(int $mes): array
    {
        return match (true) {
            $mes <= 3 => [12, false],
            $mes === 4 => [9, true],
            $mes <= 7 => [8, true],
            $mes === 8 => [5, true],
            $mes <= 11 => [4, true],
            default => [1, true],
        };
    }

    /** Impuesto anual por la escala progresiva acumulativa (TUO LIR art. 53). */
    public static function impuestoQuinta(float $rentaNetaAnual, array $parametros): float
    {
        $impuesto = 0.0;
        foreach ($parametros['tramos_renta_5ta'] as $tramo) {
            $limiteInferior = $tramo['limite_inferior_uit'] * $parametros['uit'];
            $limiteSuperior = $tramo['limite_superior_uit'] !== null ? $tramo['limite_superior_uit'] * $parametros['uit'] : null;

            if ($rentaNetaAnual <= $limiteInferior) {
                continue;
            }

            $baseTramo = $limiteSuperior !== null ? min($rentaNetaAnual, $limiteSuperior) - $limiteInferior : $rentaNetaAnual - $limiteInferior;
            $impuesto += $baseTramo * $tramo['tasa'];
        }

        return $impuesto;
    }

    /**
     * Gratificaciones ordinarias del año para la proyección de 5ta: las de
     * julio/diciembre ya pagadas (Beneficios sociales) por su importe real con
     * bonificación extraordinaria; las que faltan, una remuneración mensual ×
     * tasa del régimen (100%/50%/0%) × (1 + tasa de bonificación).
     *
     * @return array{total: float, pagadas: float, proyectadas: float}
     */
    private function gratificacionesDelAnioParaQuinta(Colaborador $colaborador, int $anio, float $ingresoMensual, array $parametros): array
    {
        $tasa = (float) ($parametros['tasa_gratificacion'] ?? 0);
        $bonificacion = (float) ($parametros['tasa_bonificacion_extraordinaria'] ?? 0);

        $pagadasPorTipo = BeneficioSocialDetalle::where('colaborador_id', $colaborador->id)
            ->whereHas('beneficioSocial', fn ($q) => $q->whereIn('tipo', ['gratificacion_julio', 'gratificacion_diciembre'])
                ->where('anio', $anio)->where('estado', 'pagado')->where('es_version_vigente', true))
            ->with('beneficioSocial:id,tipo')
            ->get()
            ->groupBy(fn ($d) => $d->beneficioSocial->tipo)
            ->map(fn ($ds) => (float) $ds->sum(fn ($d) => (float) $d->bruta + (float) $d->bonificacion_extraordinaria));

        $pagadas = 0.0;
        $proyectadas = 0.0;
        foreach (['gratificacion_julio', 'gratificacion_diciembre'] as $tipo) {
            if ($pagadasPorTipo->has($tipo)) {
                $pagadas += $pagadasPorTipo->get($tipo);
            } elseif ($tasa > 0) {
                $proyectadas += $ingresoMensual * $tasa * (1 + $bonificacion);
            }
        }

        return ['total' => round($pagadas + $proyectadas, 2), 'pagadas' => round($pagadas, 2), 'proyectadas' => round($proyectadas, 2)];
    }

    /**
     * Público (no solo uso interno de calcular()): PlanillaComplementariaService
     * la reutiliza para recalcular la provisión de CTS/gratificación cuando se
     * agrega un ingreso remunerativo a una complementaria — la misma consulta
     * real contra boleta_conceptos, nunca una fórmula paralela.
     */
    public function gratificacionesPercibidasSemestre(Colaborador $colaborador, string $fechaCorte, ?int $cicloId): float
    {
        $fecha = Carbon::parse($fechaCorte);
        $inicioSemestre = $fecha->month <= 6 ? $fecha->copy()->startOfYear() : Carbon::create($fecha->year, 7, 1);

        $conceptoId = ConceptoRemuneracion::where('codigo', 'GRATIFICACION_LEGAL')->value('id');
        if (! $conceptoId) {
            return 0.0;
        }

        return (float) BoletaConcepto::where('concepto_id', $conceptoId)
            ->whereHas('boleta', function ($q) use ($colaborador, $inicioSemestre, $fecha, $cicloId) {
                $q->where('colaborador_id', $colaborador->id)
                    ->where('es_version_vigente', true)
                    ->whereDate('calculado_at', '>=', $inicioSemestre->toDateString())
                    ->whereDate('calculado_at', '<=', $fecha->toDateString())
                    ->when($cicloId, fn ($q2) => $q2->where('ciclo_id', '!=', $cicloId));
            })
            ->sum('monto');
    }

    /**
     * @return array{dias_falta: float, horas_permiso_sin_goce: float, minutos_tardanza: int, horas_he25: float, horas_he35: float, horas_he100: float, detalle_horas_extra: array<string, string>}
     */
    private function obtenerAsistenciaDelPeriodo(Colaborador $colaborador, string $fechaInicio, string $fechaFin): array
    {
        $resultados = AsistenciaResultadoDiario::where('colaborador_id', $colaborador->id)
            ->whereBetween('fecha', [$fechaInicio, $fechaFin])
            ->get();

        $this->verificarRolRotativoCompleto($colaborador, $fechaInicio, $fechaFin, $resultados);

        // V3 P3/T1 — días donde el colaborador fue trabajador de confianza
        // según su HISTORIAL real (nunca colaborador.es_trabajador_confianza
        // actual) quedan fuera de todo efecto remunerativo de asistencia
        // (falta/tardanza/HD/HI/HE) — pero siguen contando como día pagado
        // (no se excluyen de dias_pagados, solo de los descuentos/ingresos
        // derivados de asistencia). Respeta un cambio de condición a mitad
        // de período: solo los días bajo la vigencia confianza se filtran.
        $fechasConfianza = $this->fechasConCondicionLaboral(
            $colaborador, $fechaInicio, $fechaFin, fn (ColaboradorCondicionLaboral $c) => (bool) $c->es_trabajador_confianza
        );
        $resultadosControlados = $fechasConfianza->isEmpty()
            ? $resultados
            : $resultados->reject(fn (AsistenciaResultadoDiario $r) => $fechasConfianza->contains($r->fecha->toDateString()));

        // V3 P2/T1 — "contabilizar_tardanzas" resuelto por HISTORIAL (nunca
        // el valor actual), mismo criterio que confianza: un cambio a mitad
        // de mes solo afecta los días posteriores a su vigencia. Por
        // defecto (fila sin valor, ej. históricos previos a esta migración)
        // se asume true — NO excluir — igual que el default real de la
        // columna en `colaboradores` (default true).
        $fechasSinContabilizarTardanzas = $this->fechasConCondicionLaboral(
            $colaborador, $fechaInicio, $fechaFin,
            fn (ColaboradorCondicionLaboral $c) => $c->contabilizar_tardanzas === false
        );

        // Permisos sin goce NO se neutralizan por confianza — es una
        // decisión funcional explícita (V3 Sección 31): la condición solo
        // cubre falta/tardanza/HD/HI/HE, nunca una licencia formal.
        $horasPermisoSinGoce = AsistenciaPermiso::where('colaborador_id', $colaborador->id)
            ->where('estado', 'aprobado')
            ->where('con_goce', false)
            ->where('fecha_inicio', '<=', $fechaFin)
            ->where('fecha_fin', '>=', $fechaInicio)
            ->get()
            ->sum(function (AsistenciaPermiso $permiso) use ($fechaInicio, $fechaFin) {
                $desde = $permiso->fecha_inicio->max(Carbon::parse($fechaInicio));
                $hasta = $permiso->fecha_fin->min(Carbon::parse($fechaFin));

                return max(0, $desde->diffInDays($hasta) + 1) * 8;
            });

        // Las horas extra NUNCA se leen de AsistenciaResultadoDiario.minutos_extra_*
        // para efectos de pago: esas columnas son la detección automática de
        // ProcesarAsistenciaDiaria (dato operativo para que Asistencia muestre
        // "posible HE"), no una aprobación. La única fuente de verdad para
        // Nómina es AsistenciaHoraExtra.estado='aprobado' con sus
        // minutos_aprobados — pendientes y rechazadas pagan 0 (V3 A2/T2).
        $horasExtraAprobadas = AsistenciaHoraExtra::where('colaborador_id', $colaborador->id)
            ->whereBetween('fecha', [$fechaInicio, $fechaFin])
            ->where('estado', 'aprobado')
            ->when($fechasConfianza->isNotEmpty(), fn ($q) => $q->whereNotIn('fecha', $fechasConfianza->all()))
            ->orderBy('fecha')
            ->get(['fecha', 'tasa', 'minutos_aprobados']);
        $minutosHeAprobados = $horasExtraAprobadas
            ->groupBy('tasa')
            ->map(fn (Collection $items) => (int) $items->sum('minutos_aprobados'));
        $detalleHorasExtra = $horasExtraAprobadas
            ->groupBy('tasa')
            ->map(fn (Collection $items) => $items->map(function (AsistenciaHoraExtra $horaExtra) {
                $minutos = (int) $horaExtra->minutos_aprobados;
                $duracion = intdiv($minutos, 60).' h'.($minutos % 60 ? ' '.($minutos % 60).' min' : '');

                return $horaExtra->fecha->format('d/m').' · '.$duracion;
            })->implode(', '))
            ->all();

        // HD/HI (V3 A7/A9/A10): igual que con HE, el dato DETECTADO
        // (minutos_tardanza / minutos_salida_anticipada en el resultado
        // diario) nunca se usa directo para pagar — solo la DECISIÓN de
        // RR.HH. sobre la incidencia (AsistenciaIncidencia.estado) decide el
        // efecto remunerativo final. Pendiente o rechazada = sin efecto
        // especial (se mantiene el comportamiento de hoy).
        $incidenciasHdHi = AsistenciaIncidencia::where('colaborador_id', $colaborador->id)
            ->whereBetween('fecha', [$fechaInicio, $fechaFin])
            ->whereIn('tipo', [AsistenciaIncidencia::TIPO_HORARIO_DESPLAZADO, AsistenciaIncidencia::TIPO_HORAS_INCOMPLETAS])
            ->where('estado', AsistenciaIncidencia::ESTADO_RESUELTA)
            ->when($fechasConfianza->isNotEmpty(), fn ($q) => $q->whereNotIn('fecha', $fechasConfianza->all()))
            ->get(['resultado_diario_id', 'tipo']);
        $resultadosHdAprobado = $incidenciasHdHi->where('tipo', AsistenciaIncidencia::TIPO_HORARIO_DESPLAZADO)
            ->pluck('resultado_diario_id')->flip();
        $resultadosHiAprobado = $incidenciasHdHi->where('tipo', AsistenciaIncidencia::TIPO_HORAS_INCOMPLETAS)
            ->pluck('resultado_diario_id')->flip();

        // HD aprobado: la tardanza detectada ese día deja de descontarse
        // ("presente sin tardanza para nómina" — el dato bruto en
        // AsistenciaResultadoDiario NO se toca, solo se excluye acá).
        // Prioridad (V3 Sección 21): HD aprobado siempre gana — si el día
        // ya no genera descuento por HD, la regla de contabilizar_tardanzas
        // no tiene nada que anular encima (no hay doble negación, solo se
        // evalúa la condición extra cuando HD no aplicó).
        $minutosTardanza = (int) $resultadosControlados->sum(function (AsistenciaResultadoDiario $r) use ($resultadosHdAprobado, $fechasSinContabilizarTardanzas) {
            if ($resultadosHdAprobado->has($r->id)) {
                return 0;
            }
            if ($fechasSinContabilizarTardanzas->contains($r->fecha->toDateString())) {
                return 0;
            }

            return $r->minutos_tardanza;
        });
        // HI aprobado: los minutos de salida anticipada de ESE día entran al
        // descuento proporcional (Sección PlanillaDependienteCalculator).
        // No se solapan con la tardanza: cada uno cubre un extremo distinto
        // de la jornada (llegada tarde vs. salida temprana).
        $minutosHorasIncompletasAprobadas = (int) $resultadosControlados->sum(
            fn (AsistenciaResultadoDiario $r) => $resultadosHiAprobado->has($r->id) ? $r->minutos_salida_anticipada : 0
        );

        return [
            'asistencia_procesada' => $resultados->isNotEmpty(),
            // Los últimos días del mes permanecen bajo revisión de RR. HH.
            // Las marcaciones se ingresan al mes siguiente, por lo que una
            // falta automática entre el 27 y el cierre no descuenta todavía.
            // El resultado diario se conserva para que el reproceso posterior
            // determine su estado definitivo y marque la planilla afectada.
            'dias_falta' => (float) $resultadosControlados
                ->reject(fn (AsistenciaResultadoDiario $r) => $r->estado === 'falta' && $r->fecha->day >= 27)
                ->where('estado', 'falta')
                ->count(),
            'horas_permiso_sin_goce' => (float) $horasPermisoSinGoce,
            'minutos_tardanza' => $minutosTardanza,
            'minutos_horas_incompletas_aprobadas' => $minutosHorasIncompletasAprobadas,
            'horas_he25' => round((float) ($minutosHeAprobados['25'] ?? 0) / 60, 2),
            'horas_he35' => round((float) ($minutosHeAprobados['35'] ?? 0) / 60, 2),
            'horas_he100' => round((float) ($minutosHeAprobados['100'] ?? 0) / 60, 2),
            'detalle_horas_extra' => $detalleHorasExtra,
            'horas_jornada' => ($programados = $resultados->where('minutos_programados', '>', 0))->isNotEmpty()
                ? round($programados->avg('minutos_programados') / 60, 4) : null,
        ];
    }

    /**
     * V3 P3/T1/P2 — reconstruye, día por día dentro del rango, en cuáles el
     * colaborador cumplía una condición laboral según su HISTORIAL real
     * (ColaboradorCondicionLaboral, append-only por vigencia_desde) — nunca
     * el valor mutable actual del colaborador. Necesario para que un cambio
     * de condición a mitad de período (Sección 25 del encargo P3, mismo
     * criterio aplicado a "contabilizar_tardanzas" en P2) solo afecte los
     * días posteriores a su vigencia, nunca el período completo.
     *
     * Genérico por predicado (en vez de duplicar este recorrido para cada
     * campo histórico que necesite esta misma reconstrucción por fecha) —
     * hoy lo usan trabajador de confianza y contabilizar_tardanzas.
     *
     * @param  callable(ColaboradorCondicionLaboral): bool  $predicado
     * @return Collection<int, string> fechas Y-m-d
     */
    private function fechasConCondicionLaboral(Colaborador $colaborador, string $fechaInicio, string $fechaFin, callable $predicado): Collection
    {
        $condiciones = ColaboradorCondicionLaboral::where('colaborador_id', $colaborador->id)
            ->whereDate('vigencia_desde', '<=', $fechaFin)
            ->orderBy('vigencia_desde')
            ->orderBy('id')
            ->get(['es_trabajador_confianza', 'contabilizar_tardanzas', 'vigencia_desde']);

        if ($condiciones->isEmpty()) {
            return collect();
        }

        $fechas = collect();
        $inicioPeriodo = Carbon::parse($fechaInicio);
        $finPeriodo = Carbon::parse($fechaFin);

        foreach ($condiciones as $indice => $condicion) {
            if (! $predicado($condicion)) {
                continue;
            }

            $desde = $condicion->vigencia_desde->max($inicioPeriodo);
            $siguiente = $condiciones->get($indice + 1);
            $hasta = $siguiente ? $siguiente->vigencia_desde->copy()->subDay()->min($finPeriodo) : $finPeriodo;

            if ($desde->gt($hasta)) {
                continue;
            }

            for ($fecha = $desde->copy(); $fecha->lte($hasta); $fecha->addDay()) {
                $fechas->push($fecha->toDateString());
            }
        }

        return $fechas;
    }

    /**
     * Un horario rotativo nunca calcula planilla con días sin clasificar —
     * si falta declarar el rol de algún día del período, se rechaza el
     * cálculo completo de este colaborador en vez de omitirlo en silencio
     * (Sección: rotativos, cero inferencia — un día sin rol no es lo mismo
     * que un día sin marcaciones).
     *
     * V3 Rotativo Fase 1 — antes esto se detectaba por AUSENCIA de fila en
     * AsistenciaResultadoDiario (ProcesarAsistenciaDiaria abortaba antes de
     * persistir un día "sin_rol_definido"). Ahora ProcesarAsistenciaDiaria
     * SIEMPRE persiste un resultado (con
     * estado=AsistenciaIncidencia::TIPO_DIA_SIN_CLASIFICAR cuando no hay
     * planificación), así que la señal correcta es ese estado, no la
     * ausencia de la fila. Se mantiene esta verificación como defensa en
     * profundidad (el gate de enviar_nomina en AsistenciaPeriodoService ya
     * bloquea el envío con incidencias pendientes, pero un cálculo/
     * recálculo de boleta puede dispararse sobre un ciclo aún no cerrado).
     *
     * Pre-cálculo antes del corte: un día de hoy en adelante que TODAVÍA no
     * tiene resultado no bloquea — aún no ocurrió (o no se procesó), así que
     * se paga como cualquier día sin incidencias, igual que el resto del
     * motor. Un día pasado sin resultado, o cualquier día ya procesado como
     * "sin clasificar", sigue bloqueando. Calculado después del corte, todos
     * los días son pasados y la verificación es completa.
     */
    private function verificarRolRotativoCompleto(Colaborador $colaborador, string $fechaInicio, string $fechaFin, $resultados): void
    {
        // La boleta del mes de cese ya se prorratea hasta el último día del
        // vínculo. Un rol rotativo pendiente no debe impedir pagar los días
        // trabajados de quien ya cesó; los resultados existentes conservan
        // sus efectos reales (faltas, tardanzas y horas extra aprobadas).
        if ($colaborador->fecha_cese !== null) {
            return;
        }

        $esRotativo = ColaboradorHorarioAsignacion::where('colaborador_id', $colaborador->id)
            ->whereDate('vigencia_desde', '<=', $fechaFin)
            ->where(fn ($query) => $query->whereNull('vigencia_hasta')->orWhereDate('vigencia_hasta', '>=', $fechaInicio))
            ->whereHas('horario', fn ($query) => $query->where('tipo_turno', 'rotativo'))
            ->exists();

        if (! $esRotativo) {
            return;
        }

        $desde = Carbon::parse(max($fechaInicio, $colaborador->fecha_ingreso->toDateString()));
        $hasta = Carbon::parse($fechaFin);
        if ($desde->gt($hasta)) {
            return;
        }

        $resultadosPorFecha = $resultados->keyBy(fn ($r) => $r->fecha->toDateString());
        $hoy = $this->fechaOperativa->hoy()->toDateString();

        for ($fecha = $desde->copy(); $fecha->lte($hasta); $fecha->addDay()) {
            $fechaTexto = $fecha->toDateString();
            $resultado = $resultadosPorFecha->get($fechaTexto);
            $sinOcurrirAun = $resultado === null && $fechaTexto >= $hoy;
            if (! $sinOcurrirAun && ($resultado === null || $resultado->estado === AsistenciaIncidencia::TIPO_DIA_SIN_CLASIFICAR)) {
                throw new RuntimeException(
                    "Tiene horario rotativo y le falta declarar el rol de turnos del {$fechaTexto} — no se puede calcular su planilla hasta que se complete.",
                );
            }
        }
    }
}
