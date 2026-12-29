<?php

namespace App\Modules\Personas\Application;

use App\Modules\Asistencia\Models\Horario;
use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Nominas\Application\NotificarCambioAsistenciaCiclo;
use App\Modules\Nominas\Models\CicloRemunerativo;
use App\Modules\Nominas\Models\LiquidacionCese;
use App\Modules\Nominas\Models\PlanillaComplementariaDetalle;
use App\Modules\Personas\Models\Colaborador;
use App\Modules\Personas\Models\ColaboradorCalendarioDia;
use App\Modules\Personas\Models\ColaboradorVinculoAnterior;
use App\Modules\Personas\Services\ColaboradorService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reingreso de un colaborador cesado a la misma empresa: es un vínculo
 * laboral NUEVO con la misma persona. Se conserva la ficha (mismo id y
 * legajo, con todo su historial), se archiva el vínculo terminado en
 * colaborador_vinculos_anteriores y la ficha pasa a representar el vínculo
 * nuevo. Distinto de ColaboradorService::reactivar(), que revierte un cese
 * registrado por error. Ver docs/decisiones/ADR-reingreso-colaborador.md.
 *
 * Las precondiciones sobre la liquidación y el ciclo del cese existen porque
 * Nóminas todavía lee las fechas del vínculo desde la ficha: el vínculo
 * anterior debe quedar cerrado antes de que esas fechas cambien.
 */
class RegistrarReingreso
{
    private const ESTADOS_LIQUIDACION_CERRADA = ['aprobada', 'pagada'];

    private const ESTADOS_CICLO_CERRADO = ['cerrado', 'pagado'];

    public function __construct(
        private readonly ColaboradorService $colaboradores,
        private readonly RegistrarPeriodoPrueba $periodosPrueba,
        private readonly NotificarCambioAsistenciaCiclo $notificarCambioCiclo,
    ) {}

    /**
     * @param  array<string, mixed>  $datos  Validados por ReingresoColaboradorRequest.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function registrar(Empresa $empresa, Colaborador $colaborador, array $datos, int $usuarioId): Colaborador
    {
        if ($colaborador->empresa_id !== $empresa->id) {
            throw new AuthorizationException('Este colaborador no pertenece a la empresa activa.');
        }

        $fechaIngreso = $datos['fecha_ingreso'];

        // Planilla o Recibos por Honorarios según el contrato del vínculo
        // nuevo: el tipo de trabajador, el régimen y la forma de pago se
        // derivan de él para que la ficha nunca quede con una combinación
        // cruzada (ver ReingresoColaboradorRequest).
        $esLocacion = $datos['tipo_contrato'] === 'locacion_servicios';
        $tipoTrabajador = Colaborador::tipoTrabajadorParaContrato($datos['tipo_contrato']);
        $regimen = $esLocacion ? 'Locacion de Servicios' : ($datos['regimen_laboral'] ?? null);
        $periodicidad = $esLocacion ? ($datos['periodicidad_pago'] ?? 'mensual') : 'mensual';
        $modoCalculo = $esLocacion ? ($datos['modo_calculo_honorarios'] ?? 'mensual_con_faltas') : 'mensual_con_faltas';
        $this->colaboradores->exigirReglasPagoPorHora($empresa, $modoCalculo, $periodicidad, $regimen ?? $colaborador->regimen_laboral);

        DB::transaction(function () use ($empresa, $colaborador, $datos, $fechaIngreso, $usuarioId, $esLocacion, $tipoTrabajador, $regimen, $periodicidad, $modoCalculo) {
            $bloqueado = Colaborador::whereKey($colaborador->id)->lockForUpdate()->firstOrFail();
            // Primero las reglas del reingreso (fecha, liquidación, ciclo):
            // un error de fecha no debe esconderse tras "horario no vigente".
            $this->verificarPrecondiciones($empresa, $bloqueado, $fechaIngreso);
            $this->colaboradores->verificarPertenenciaDeReferencias(
                $empresa, (int) $datos['sede_id'], (int) $datos['area_id'], $datos['horario_id'] ?? null, $fechaIngreso,
            );

            ColaboradorVinculoAnterior::create([
                'empresa_id' => $empresa->id,
                'colaborador_id' => $bloqueado->id,
                'fecha_ingreso' => $bloqueado->fecha_ingreso->toDateString(),
                'fecha_cese' => $bloqueado->fecha_cese->toDateString(),
                'motivo_cese' => $bloqueado->motivo_cese,
                'causal_cese' => $bloqueado->causal_cese,
                'cargo' => $bloqueado->cargo,
                'regimen_laboral' => $bloqueado->regimen_laboral,
                'tipo_contrato' => $bloqueado->tipo_contrato,
                'tipo_trabajador' => $bloqueado->tipo_trabajador,
                'categoria_trabajador' => $bloqueado->categoria_trabajador,
                'reingreso_fecha' => $fechaIngreso,
                'reingreso_motivo' => $datos['motivo'],
                'registrado_por' => $usuarioId,
            ]);

            $bloqueado->update([
                'activo' => true,
                'fecha_ingreso' => $fechaIngreso,
                'fecha_cese' => null,
                'motivo_cese' => null,
                'causal_cese' => null,
                'fecha_fin_contrato' => $datos['fecha_fin_contrato'] ?? null,
                'sede_id' => $datos['sede_id'],
                'area_id' => $datos['area_id'],
                'horario_id' => $datos['horario_id'] ?? null,
                'cargo' => $datos['cargo'],
                'tipo_contrato' => $datos['tipo_contrato'],
                'tipo_trabajador' => $tipoTrabajador,
                'regimen_laboral' => $regimen ?? ($bloqueado->regimen_laboral === 'Locacion de Servicios' ? null : $bloqueado->regimen_laboral),
                // Empleado/Obrero solo existe para "trabajador" (SUNAT, Tabla 8).
                'categoria_trabajador' => $tipoTrabajador === 'trabajador' ? ($datos['categoria_trabajador'] ?? null) : null,
                'es_trabajador_confianza' => $datos['es_trabajador_confianza'] ?? $bloqueado->es_trabajador_confianza,
                ...($esLocacion && array_key_exists('tiene_suspension_renta_4ta', $datos)
                    ? ['tiene_suspension_renta_4ta' => (bool) $datos['tiene_suspension_renta_4ta']]
                    : []),
            ]);

            // Historiales con vigencia desde el reingreso: nunca se
            // sobrescribe la remuneración ni la condición del vínculo anterior.
            $vigente = $bloqueado->remuneraciones()->orderByDesc('vigencia_desde')->orderByDesc('id')->first();
            $bloqueado->remuneraciones()->create([
                'salario' => $datos['salario'],
                'moneda_salario' => $datos['moneda_salario'] ?? $vigente?->moneda_salario ?? 'PEN',
                'periodicidad_pago' => $periodicidad,
                'modo_calculo_honorarios' => $modoCalculo,
                'asignacion_familiar' => $datos['asignacion_familiar'] ?? 0,
                'vigencia_desde' => $fechaIngreso,
            ]);

            $bloqueado->refresh();
            $bloqueado->condicionesLaborales()->create([
                'regimen_laboral' => $bloqueado->regimen_laboral,
                'tipo_contrato' => $bloqueado->tipo_contrato,
                'categoria_trabajador' => $bloqueado->categoria_trabajador,
                'sistema_previsional' => $bloqueado->sistema_previsional,
                'afp_id' => $bloqueado->afp_id,
                'tipo_comision' => $bloqueado->tipo_comision,
                'es_trabajador_confianza' => $bloqueado->es_trabajador_confianza,
                'contabilizar_tardanzas' => $bloqueado->contabilizar_tardanzas,
                'contabilizar_faltas' => $bloqueado->contabilizar_faltas,
                'contabilizar_horas_extra' => $bloqueado->contabilizar_horas_extra,
                'vigencia_desde' => $fechaIngreso,
            ]);

            if ($datos['horario_id'] ?? null) {
                $bloqueado->asignacionesHorario()->create([
                    'empresa_id' => $empresa->id,
                    'horario_id' => $datos['horario_id'],
                    'dias_descanso_rotativo_por_semana' => $datos['dias_descanso_rotativo_por_semana'] ?? null,
                    'vigencia_desde' => $fechaIngreso,
                    'vigencia_hasta' => null,
                ]);
                $this->generarCalendarioDelMes($bloqueado, (int) $datos['horario_id'], $fechaIngreso);
            }

            if (! empty($datos['fecha_fin_prueba'])) {
                $this->periodosPrueba->registrar($bloqueado, $fechaIngreso, $datos['fecha_fin_prueba'], $usuarioId);
            }
        });

        // Igual que el cese: el mes del reingreso cambia cuántos días paga
        // su boleta. Se notifica después del commit.
        $this->notificarCambioCiclo->notificar(
            $empresa->id, $colaborador->id, $fechaIngreso,
            Carbon::parse($fechaIngreso)->endOfMonth()->toDateString(),
            "Se registró el reingreso del colaborador al {$fechaIngreso}.",
        );

        $colaborador->refresh();

        return $this->colaboradores->obtenerDetalle($empresa, $colaborador);
    }

    private function verificarPrecondiciones(Empresa $empresa, Colaborador $colaborador, string $fechaIngreso): void
    {
        if ($colaborador->activo || ! $colaborador->fecha_cese) {
            throw ValidationException::withMessages(['colaborador' => 'Solo se puede registrar el reingreso de un colaborador cesado.']);
        }

        $fechaCese = $colaborador->fecha_cese->toDateString();
        if ($fechaIngreso <= $fechaCese) {
            throw ValidationException::withMessages(['fecha_ingreso' => "La fecha de reingreso debe ser posterior al cese ({$colaborador->fecha_cese->format('d/m/Y')}). Si el cese fue un error, usa «Revertir cese»."]);
        }
        // Una boleta mensual representa un solo vínculo: dos vínculos dentro
        // del mismo mes no tienen cómo calcularse ni declararse.
        if (substr($fechaIngreso, 0, 7) === substr($fechaCese, 0, 7)) {
            throw ValidationException::withMessages(['fecha_ingreso' => 'El reingreso debe ser en un mes posterior al del cese. Si la persona siguió trabajando, usa «Revertir cese».']);
        }

        $liquidacion = LiquidacionCese::query()
            ->where('empresa_id', $empresa->id)
            ->where('colaborador_id', $colaborador->id)
            ->where('es_version_vigente', true)
            ->whereDate('fecha_cese', $fechaCese)
            ->where('estado', '!=', 'anulada')
            ->first();
        // Un locador no genera beneficios sociales: LiquidacionCeseService no
        // permite liquidarlo, así que exigírsela impediría siempre su reingreso.
        // Mismo criterio que ese servicio: el régimen de la ficha.
        $sinLiquidacionPorLocacion = ! $liquidacion && $colaborador->regimen_laboral === 'Locacion de Servicios';
        if (! $sinLiquidacionPorLocacion && ! in_array($liquidacion?->estado, self::ESTADOS_LIQUIDACION_CERRADA, true)) {
            throw ValidationException::withMessages(['liquidacion' => 'La liquidación del vínculo anterior debe estar aprobada o pagada antes de registrar el reingreso (Nóminas → Liquidaciones).']);
        }

        $ciclosAbiertos = CicloRemunerativo::query()
            ->where('empresa_id', $empresa->id)
            ->whereDate('fecha_inicio', '<=', $fechaCese)
            ->whereDate('fecha_fin', '>=', $fechaCese)
            ->whereNotIn('estado', self::ESTADOS_CICLO_CERRADO)
            ->exists();
        if ($ciclosAbiertos) {
            throw ValidationException::withMessages(['ciclo' => 'El ciclo de planilla del mes del cese debe estar cerrado o pagado antes de registrar el reingreso.']);
        }

        $complementariaEnBorrador = PlanillaComplementariaDetalle::query()
            ->where('colaborador_id', $colaborador->id)
            ->whereHas('complementaria', fn ($q) => $q->where('empresa_id', $empresa->id)->where('estado', 'calculada'))
            ->exists();
        if ($complementariaEnBorrador) {
            throw ValidationException::withMessages(['complementaria' => 'El colaborador tiene una planilla complementaria en borrador. Apruébala o elimínala antes de registrar el reingreso.']);
        }
    }

    /**
     * Mismo calendario que propone el alta para el mes de ingreso (solo los
     * días desde el reingreso). Un día que ya tenga fila no se toca.
     */
    private function generarCalendarioDelMes(Colaborador $colaborador, int $horarioId, string $fechaIngreso): void
    {
        $horario = Horario::findOrFail($horarioId);
        $existentes = $colaborador->calendario()
            ->whereDate('fecha', '>=', $fechaIngreso)
            ->pluck('fecha')
            ->map(fn ($fecha) => Carbon::parse($fecha)->toDateString())
            ->all();

        collect($this->colaboradores->calendarioPorDefecto($horario, $fechaIngreso)['dias'])
            ->filter(fn (array $dia) => $dia['editable'] && ! in_array($dia['fecha'], $existentes, true))
            ->each(fn (array $dia) => $colaborador->calendario()->create([
                'fecha' => $dia['fecha'],
                'tipo' => $dia['tipo'],
                'origen' => ColaboradorCalendarioDia::ORIGEN_WIZARD,
            ]));
    }
}
