<?php

namespace App\Modules\Nominas\Application;

use App\Modules\Asistencia\Models\AsistenciaPeriodo;
use App\Modules\Asistencia\Models\AsistenciaResultadoDiario;
use App\Modules\Asistencia\Support\FechaOperativa;
use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Personas\Models\Colaborador;
use App\Modules\Personas\Support\VinculoLaboral;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Fase A.1 del endurecimiento Asistencia → Nómina (plan "Descanso semanal
 * flexible automático", v5) — hoy `CalcularBoletaColaborador` nunca consulta
 * `AsistenciaPeriodo` en absoluto: un `CicloRemunerativo` se puede calcular,
 * cerrar y pagar mientras su período de asistencia sigue abierto o incluso
 * inexistente. Esta clase es el primer punto donde Nómina realmente verifica
 * ese terreno antes de avanzar.
 *
 * Ya no exige que exista un `AsistenciaPeriodo` cubriendo el rango -- ese
 * chequeo (`fechasSinPeriodoAsociado`) nació atado al flujo de reconciliación
 * de descanso flexible/rotativos, pero para una empresa sin esa complejidad
 * era pura burocracia sin proteger nada real: `tieneColaboradoresSinCobertura()`
 * ya verifica lo que de verdad importa (que exista asistencia procesada), sin
 * importar si esa asistencia se generó dentro de un período formal o solo vía
 * Reprocesar. Incidencias bloqueantes y horas extra pendientes quedan fuera
 * de esta clase a propósito -- eso solo se exige al cerrar el período de
 * asistencia (AsistenciaPeriodoService), no al calcular/cerrar el ciclo de
 * Nómina.
 *
 * Todas las comparaciones de fecha usan `>=`/`<` directos sobre la columna,
 * nunca `whereBetween()` ni `whereDate()` con un límite superior inclusivo:
 * envolver la columna en una función (whereDate) impide que MySQL aproveche
 * su índice, y comparar como texto contra un límite superior inclusivo
 * (whereBetween) puede excluir el último día si el driver persiste `fecha`
 * con componente de hora (confirmado en SQLite: '2026-07-02 00:00:00' no es
 * `<=` '2026-07-02' en una comparación de texto). Un límite superior
 * EXCLUSIVO un día después sí es seguro y aprovechable por índice en ambos
 * motores.
 */
class VerificarConsistenciaAsistenciaCiclo
{
    public function __construct(
        private readonly FechaOperativa $fechaOperativa,
    ) {}

    /**
     * $exigirPeriodoCerrado distingue dos momentos muy distintos:
     *  - true  (default, usado por CicloRemunerativoService::cerrar()/
     *          marcarPagado()): el compromiso final -- ahí sí debe exigirse
     *          que el período de asistencia esté cerrado/enviado a Nómina
     *          (RR.HH. ya resolvió pendientes), porque después de esto se
     *          paga de verdad.
     *  - false (usado por BoletaService::calcularPlanilla()/
     *          iniciarCalculoAsync()): un "pre-cálculo" recalculable las
     *          veces que haga falta mientras RR.HH. todavía está
     *          verificando/corrigiendo asistencia -- exigir el período
     *          cerrado ahí bloquearía justo el flujo de "calculo, reviso,
     *          corrijo, vuelvo a calcular" que se necesita ANTES de cerrar
     *          de verdad. La cobertura diaria (¿hay algo que calcular?) sí
     *          se sigue exigiendo en ambos casos -- lo que se relaja es
     *          únicamente "¿ya está resuelto/cerrado?".
     *
     * @throws ValidationException
     */
    public function verificar(Empresa $empresa, string $fechaInicio, string $fechaFin, bool $exigirPeriodoCerrado = true): void
    {
        if ($exigirPeriodoCerrado) {
            $finExclusivo = $this->finExclusivo($fechaFin);

            $periodoAbierto = AsistenciaPeriodo::query()
                ->where('empresa_id', $empresa->id)
                ->where('estado', 'abierto')
                ->where('fecha_inicio', '<', $finExclusivo)
                ->where('fecha_fin', '>=', $fechaInicio)
                ->first();
            if ($periodoAbierto) {
                throw ValidationException::withMessages([
                    'asistencia' => ["El período de asistencia {$periodoAbierto->fecha_inicio->toDateString()} – {$periodoAbierto->fecha_fin->toDateString()} sigue abierto. Ciérralo o envíalo a Nómina antes de calcular este ciclo."],
                ]);
            }
        }

        if ($this->tieneColaboradoresSinCobertura($empresa, $fechaInicio, $fechaFin)) {
            throw ValidationException::withMessages([
                'asistencia' => ['Hay colaboradores sin asistencia procesada entre '.$fechaInicio.' y '.$fechaFin.'. Procesa la asistencia antes de calcular el ciclo.'],
            ]);
        }
    }

    /** Límite superior EXCLUSIVO (un día después) -- ver docblock de la clase. */
    private function finExclusivo(string $fecha): string
    {
        return Carbon::parse($fecha)->addDay()->toDateString();
    }

    /**
     * Mismo criterio de elegibilidad que AsegurarCoberturaAsistenciaPeriodo::
     * detectarFaltantes() (sin where('activo', true) a propósito -- un
     * colaborador cesado igual necesita cobertura para las fechas anteriores
     * a su cese), pero simplificado a un booleano con corte temprano: acá
     * solo hace falta saber SI falta algo, no enumerar cada combinación.
     *
     * Las fechas posteriores a hoy quedan explícitamente exentas -- por
     * decisión de negocio (RR.HH. cierra el ciclo antes de que termine el
     * mes y los días restantes se cuentan como presente; si el mes
     * siguiente aparece una falta real ahí, se ajusta vía planilla
     * complementaria). AsistenciaResultadoDiario nunca tiene filas para
     * fechas futuras (ProcesarAsistenciaDiaria las marcaría como "falta"
     * por no tener marcaciones, lo cual sería incorrecto para un día que
     * todavía no ocurrió), así que exigir cobertura ahí bloquearía el
     * cálculo para siempre sin aportar ninguna protección real.
     */
    private function tieneColaboradoresSinCobertura(Empresa $empresa, string $fechaInicio, string $fechaFin): bool
    {
        $finExclusivo = $this->finExclusivo($fechaFin);

        $colaboradores = Colaborador::query()
            ->where('empresa_id', $empresa->id)
            ->where(fn ($vinculos) => $vinculos
                ->where(fn ($vigente) => $vigente
                    ->where('fecha_ingreso', '<', $finExclusivo)
                    ->where(fn ($query) => $query->whereNull('fecha_cese')->orWhere('fecha_cese', '>=', $fechaInicio)))
                // Reingreso: el rango cae en un vínculo anterior ya archivado.
                ->orWhereExists(fn ($query) => $query->selectRaw('1')->from('colaborador_vinculos_anteriores as cva')
                    ->whereColumn('cva.colaborador_id', 'colaboradores.id')
                    ->where('cva.fecha_ingreso', '<', $finExclusivo)
                    ->where('cva.fecha_cese', '>=', $fechaInicio)))
            ->get(['id', 'fecha_ingreso', 'fecha_cese'])
            ->map(fn (Colaborador $colaborador) => VinculoLaboral::proyectar($colaborador, $fechaInicio, $fechaFin));

        if ($colaboradores->isEmpty()) {
            return false;
        }

        $inicioRango = Carbon::parse($fechaInicio);
        $finRango = Carbon::parse($fechaFin)->min($this->fechaOperativa->hoy());

        $cubiertasPorColaborador = AsistenciaResultadoDiario::query()
            ->where('empresa_id', $empresa->id)
            ->where('fecha', '>=', $fechaInicio)
            ->where('fecha', '<', $finExclusivo)
            ->get(['colaborador_id', 'fecha'])
            ->groupBy('colaborador_id')
            ->map(fn ($grupo) => $grupo->pluck('fecha')->map(fn (Carbon $fecha) => $fecha->toDateString())->flip());

        foreach ($colaboradores as $colaborador) {
            $inicioVigente = $colaborador->fecha_ingreso->greaterThan($inicioRango) ? $colaborador->fecha_ingreso->copy() : $inicioRango->copy();
            $finVigente = $colaborador->fecha_cese?->lessThan($finRango) ? $colaborador->fecha_cese->copy() : $finRango->copy();
            $yaCubiertas = $cubiertasPorColaborador->get($colaborador->id);

            for ($fecha = $inicioVigente->copy(); $fecha->lte($finVigente); $fecha->addDay()) {
                if ($yaCubiertas === null || ! $yaCubiertas->has($fecha->toDateString())) {
                    return true;
                }
            }
        }

        return false;
    }
}
