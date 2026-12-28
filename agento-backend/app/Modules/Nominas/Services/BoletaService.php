<?php

namespace App\Modules\Nominas\Services;

use App\Modules\Asistencia\Models\AsistenciaPermiso;
use App\Modules\Asistencia\Models\AsistenciaResultadoDiario;
use App\Modules\Asistencia\Models\AsistenciaHoraExtra;
use App\Modules\Asistencia\Services\AsistenciaAuditoriaService;
use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Configuracion\Models\Scopes\EmpresaScope;
use App\Modules\Nominas\Application\CalcularBoletaColaborador;
use App\Modules\Nominas\Application\CalcularReciboHonorarios;
use App\Modules\Nominas\Application\Quinta\AjusteFinalQuintaCese;
use App\Modules\Nominas\Models\QuintaAjusteCese;
use App\Modules\Nominas\Support\PeriodoAsistenciaCiclo;
use App\Modules\Nominas\Support\ProrateoRango;
use App\Modules\Nominas\Models\Boleta;
use App\Modules\Nominas\Models\BoletaConcepto;
use App\Modules\Nominas\Models\CicloRemunerativo;
use App\Modules\Nominas\Models\ConceptoDefinicionPlame;
use App\Modules\Nominas\Models\ConceptoRemuneracion;
use App\Modules\Nominas\Models\ConsumoComidaAplicacion;
use App\Modules\Nominas\Models\PlanillaComplementariaDetalle;
use App\Modules\Nominas\Jobs\CalcularPlanillaJob;
use App\Modules\Personas\Models\Colaborador;
use App\Modules\Personas\Support\VinculoLaboral;
use App\Modules\Personas\Models\ColaboradorCondicionLaboral;
use App\Modules\Personas\Models\ColaboradorRemuneracion;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class BoletaService
{
    public function __construct(
        private readonly CalcularBoletaColaborador $calculador,
        private readonly CalcularReciboHonorarios $calculadorHonorarios,
        private readonly IncidenciasPendientesNominaService $incidenciasPendientes,
        private readonly AsistenciaAuditoriaService $auditoria,
        private readonly AjusteFinalQuintaCese $quintaCese,
    ) {}

    public function registrarHorasExtraEnBoleta(
        Empresa $empresa,
        CicloRemunerativo $ciclo,
        Colaborador $colaborador,
        string $fecha,
        int $minutos,
        string $tasa,
        string $motivo,
        int $usuarioId,
    ): Boleta {
        $this->verificarPertenencia($empresa, $ciclo);
        if ($ciclo->estado !== 'calculado' || $ciclo->calculo_estado === 'en_proceso') {
            throw ValidationException::withMessages(['estado' => 'Las horas extra se pueden agregar a ciclos calculados que no estén recalculándose.']);
        }
        if ((int) $colaborador->empresa_id !== (int) $empresa->id) {
            throw ValidationException::withMessages(['colaborador_id' => 'El colaborador no pertenece a la empresa del ciclo.']);
        }
        $condicion = ColaboradorCondicionLaboral::vigenteEn($colaborador->id, $fecha);
        if ($condicion?->es_trabajador_confianza || ! ($condicion?->contabilizar_horas_extra ?? $colaborador->contabilizar_horas_extra ?? true)) {
            throw ValidationException::withMessages(['colaborador_id' => 'El colaborador no tiene habilitado el pago de horas extra en la fecha indicada.']);
        }
        return DB::transaction(function () use ($empresa, $ciclo, $colaborador, $fecha, $minutos, $tasa, $motivo, $usuarioId) {
            $boleta = Boleta::query()->where('ciclo_id', $ciclo->id)
                ->where('colaborador_id', $colaborador->id)
                ->where('es_version_vigente', true)
                ->lockForUpdate()->first();
            if (! $boleta || $boleta->estado !== 'calculada') {
                throw ValidationException::withMessages(['boleta' => 'La boleta debe estar calculada y aún no aprobada para agregar horas extra.']);
            }
            if ($ciclo->requiere_recalculo) {
                $ultimaCorridaVigente = $ciclo->calculo_estado === 'completado'
                    && $ciclo->calculo_finalizado_at
                    && (! $ciclo->recalculo_detectado_at
                        || $ciclo->calculo_finalizado_at->greaterThanOrEqualTo($ciclo->recalculo_detectado_at));
                $colaboradorOmitido = collect($ciclo->calculo_resultado['omitidas'] ?? [])
                    ->contains(fn (array $omitida) => (int) $omitida['colaborador_id'] === (int) $colaborador->id);
                $boletaVigente = $boleta->calculado_at
                    && (! $ciclo->recalculo_detectado_at
                        || $boleta->calculado_at->greaterThanOrEqualTo($ciclo->recalculo_detectado_at));
                if (! $ultimaCorridaVigente || $colaboradorOmitido || ! $boletaVigente) {
                    throw ValidationException::withMessages(['estado' => 'La boleta de este colaborador tiene cambios pendientes de recalcular. Recalcula la planilla antes de agregar horas extra manuales.']);
                }
            }

            $horaExtra = AsistenciaHoraExtra::withoutGlobalScopes()
                ->where('empresa_id', $empresa->id)
                ->where('colaborador_id', $colaborador->id)
                ->whereDate('fecha', $fecha)
                ->where('tasa', $tasa)
                ->where('origen', 'planilla')
                ->lockForUpdate()->first();
            if ($horaExtra) {
                throw ValidationException::withMessages(['tasa' => 'Ya se registraron horas manuales con esta fecha y tasa.']);
            }

            $salarioEnFecha = ColaboradorRemuneracion::where('colaborador_id', $colaborador->id)
                ->whereDate('vigencia_desde', '<=', $fecha)
                ->orderByDesc('vigencia_desde')->orderByDesc('id')->value('salario');
            $salarioBase = $salarioEnFecha !== null ? (float) $salarioEnFecha : (float) $boleta->sueldo_basico_snapshot;
            if ($salarioBase <= 0) {
                throw ValidationException::withMessages(['fecha' => 'No hay una remuneración histórica ni una remuneración en la boleta para calcular este importe.']);
            }

            $horaExtra = new AsistenciaHoraExtra();
            $horaExtra->resultado_diario_id = null;
            $horaExtra->empresa_id = $empresa->id;
            $horaExtra->colaborador_id = $colaborador->id;
            $horaExtra->fecha = $fecha;
            $horaExtra->tasa = $tasa;
            $horaExtra->origen = 'planilla';

            $horaExtra->fill([
                'minutos_observados' => $minutos,
                'minutos_solicitados' => $minutos,
                'minutos_aprobados' => $minutos,
                'estado' => AsistenciaHoraExtra::ESTADO_APROBADO,
                'motivo' => $motivo,
                'resuelto_por' => $usuarioId,
                'resuelto_at' => now(),
            ])->save();

            $this->auditoria->registrar($empresa->id, $usuarioId, 'hora_extra_manual_planilla', $horaExtra,
                $motivo, null, $horaExtra->toArray());

            return $this->calcularBoletaColaborador(
                $ciclo, $colaborador, $usuarioId,
                "Horas extra agregadas desde planilla: {$minutos} min al {$tasa}% el {$fecha}.",
                $salarioBase,
            );
        });
    }

    /**
     * @param  string|null  $tipo  'planilla' | 'honorarios' | null (ambos) —
     *   filtro de presentación; ambos tipos se calculan con motores
     *   distintos pero se listan y pagan desde la misma tabla (Sección
     *   acordada con el usuario: una sola vista, dos motores).
     * @param  string|null  $busqueda  Filtra por nombre/apellido/cargo del
     *   colaborador — mismo criterio que ColaboradorService::listar().
     * @return LengthAwarePaginator<int, Boleta>
     */
    public function listar(Empresa $empresa, CicloRemunerativo $ciclo, int $perPage = 25, ?string $tipo = null, ?string $busqueda = null): LengthAwarePaginator
    {
        $this->verificarPertenencia($empresa, $ciclo);

        $pagina = Boleta::where('ciclo_id', $ciclo->id)
            ->where('es_version_vigente', true)
            ->when($tipo === 'honorarios', fn ($q) => $q->where('regimen_laboral_snapshot', 'Locacion de Servicios'))
            ->when($tipo === 'planilla', fn ($q) => $q->where('regimen_laboral_snapshot', '!=', 'Locacion de Servicios'))
            ->when($busqueda, fn ($q) => $q->whereHas('colaborador', fn ($qq) => $qq->where(function ($qq) use ($busqueda) {
                $qq->where('nombres', 'like', "%{$busqueda}%")
                    ->orWhere('apellidos', 'like', "%{$busqueda}%")
                    ->orWhere('cargo', 'like', "%{$busqueda}%");
            })))
            // suspensionesRenta4ta: la planilla muestra si falta confirmar la
            // constancia de 4ta del año del ciclo (solo Honorarios).
            ->with(['colaborador.empresa', 'colaborador.suspensionesRenta4ta'])
            ->orderBy('colaborador_id')
            ->paginate($perPage);

        // BoletaResource necesita el período para informar la fecha de cese;
        // todas las boletas son de este ciclo, no hace falta otra consulta.
        $pagina->getCollection()->each(fn (Boleta $boleta) => $boleta->setRelation('ciclo', $ciclo));

        return $pagina;
    }

    /**
     * Recalcula SOLO la boleta de un colaborador (p. ej. tras confirmar su
     * constancia de suspensión de 4ta), con el mismo motor y versionado que
     * el cálculo del ciclo. Mismas condiciones que agregar horas extra desde
     * planilla: ciclo calculado, sin cálculo en curso ni cambios pendientes,
     * y boleta vigente aún no aprobada.
     */
    public function recalcularBoleta(Empresa $empresa, Boleta $boleta, int $usuarioId, string $motivo): Boleta
    {
        $this->verificarPertenenciaBoleta($empresa, $boleta);
        $ciclo = $boleta->ciclo()->firstOrFail();
        if ($ciclo->estado !== 'calculado' || $ciclo->calculo_estado === 'en_proceso') {
            throw ValidationException::withMessages(['estado' => 'Solo se puede recalcular una boleta de un ciclo calculado que no se esté recalculando.']);
        }
        if ($ciclo->requiere_recalculo) {
            throw ValidationException::withMessages(['estado' => 'El ciclo tiene cambios pendientes: recalcula la planilla completa.']);
        }

        return DB::transaction(function () use ($ciclo, $boleta, $usuarioId, $motivo) {
            $vigente = Boleta::query()->whereKey($boleta->id)->lockForUpdate()->first();
            if (! $vigente || ! $vigente->es_version_vigente || $vigente->estado !== 'calculada') {
                throw ValidationException::withMessages(['boleta' => 'Solo se puede recalcular una boleta vigente que aún no fue aprobada.']);
            }
            $colaborador = Colaborador::withTrashed()->findOrFail($vigente->colaborador_id);

            return $this->calcularBoletaColaborador($ciclo, $colaborador, $usuarioId, $motivo);
        });
    }

    /**
     * IDs de todas las boletas que pueden incluirse en archivos bancarios,
     * respetando los mismos filtros de la tabla sin limitarse a su pagina actual.
     *
     * @return array<int, int>
     */
    public function idsExportables(Empresa $empresa, CicloRemunerativo $ciclo, ?string $tipo = null, ?string $busqueda = null, array $estados = ['aprobada', 'pagada']): array
    {
        $this->verificarPertenencia($empresa, $ciclo);

        return Boleta::where('ciclo_id', $ciclo->id)
            ->where('es_version_vigente', true)
            ->whereIn('estado', $estados)
            ->when($tipo === 'honorarios', fn ($q) => $q->where('regimen_laboral_snapshot', 'Locacion de Servicios'))
            ->when($tipo === 'planilla', fn ($q) => $q->where('regimen_laboral_snapshot', '!=', 'Locacion de Servicios'))
            ->when($busqueda, fn ($q) => $q->whereHas('colaborador', fn ($qq) => $qq->where(function ($qq) use ($busqueda) {
                $qq->where('nombres', 'like', "%{$busqueda}%")
                    ->orWhere('apellidos', 'like', "%{$busqueda}%")
                    ->orWhere('cargo', 'like', "%{$busqueda}%");
            })))
            ->orderBy('colaborador_id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Totales del dashboard — SIEMPRE derivados de las boletas ya
     * calculadas (SUM en base de datos), nunca un valor guardado aparte que
     * pueda desincronizarse (Sección 63).
     *
     * @return array{total_colaboradores: int, total_ingresos: float, total_egresos: float, total_aportaciones: float, neto_a_pagar: float, por_estado: array<string, int>}
     */
    public function resumen(Empresa $empresa, CicloRemunerativo $ciclo, ?string $tipo = null, ?string $busqueda = null): array
    {
        $this->verificarPertenencia($empresa, $ciclo);

        $vigentes = Boleta::where('ciclo_id', $ciclo->id)
            ->where('es_version_vigente', true)
            ->when($tipo === 'honorarios', fn ($q) => $q->where('regimen_laboral_snapshot', 'Locacion de Servicios'))
            ->when($tipo === 'planilla', fn ($q) => $q->where('regimen_laboral_snapshot', '!=', 'Locacion de Servicios'))
            ->when($busqueda, fn ($q) => $q->whereHas('colaborador', fn ($qq) => $qq->where(function ($qq) use ($busqueda) {
                $qq->where('nombres', 'like', "%{$busqueda}%")
                    ->orWhere('apellidos', 'like', "%{$busqueda}%")
                    ->orWhere('cargo', 'like', "%{$busqueda}%");
            })));

        return [
            'total_colaboradores' => (clone $vigentes)->count(),
            'total_ingresos' => (float) (clone $vigentes)->sum('total_ingresos'),
            'total_egresos' => (float) (clone $vigentes)->sum('total_egresos'),
            'total_aportaciones' => (float) (clone $vigentes)->sum('total_aportaciones'),
            'neto_a_pagar' => (float) (clone $vigentes)->sum('neto_a_pagar'),
            'por_estado' => (clone $vigentes)->selectRaw('estado, count(*) as total')->groupBy('estado')->pluck('total', 'estado')->all(),
        ];
    }

    public function ver(Empresa $empresa, Boleta $boleta): Boleta
    {
        $this->verificarPertenenciaBoleta($empresa, $boleta);

        $boleta->load($this->relacionesImprimibles());
        $this->adjuntarDatosImprimibles($boleta);

        return $boleta;
    }

    /**
     * Boletas imprimibles del ciclo, para la impresión masiva de "Planilla
     * mensual" — mismas relaciones y atributos calculados que ver(), sobre
     * varias boletas a la vez. Scoping por ciclo_id (no solo boleta_id in)
     * asegura que no se cuele una boleta de otro ciclo/empresa en el lote.
     *
     * @param  array<int, int>  $boletaIds
     * @return \Illuminate\Support\Collection<int, Boleta>
     */
    public function verMasivo(Empresa $empresa, CicloRemunerativo $ciclo, array $boletaIds): Collection
    {
        $this->verificarPertenencia($empresa, $ciclo);

        $boletas = Boleta::where('ciclo_id', $ciclo->id)
            ->whereIn('id', $boletaIds)
            ->with($this->relacionesImprimibles())
            ->get();

        $boletas->each(fn (Boleta $boleta) => $this->adjuntarDatosImprimibles($boleta));

        return $boletas;
    }

    /** Conceptos previsionales (AFP/ONP) que se desglosan en la boleta entre
     * lo generado por la remuneración regular y lo generado por reintegros. */
    private const CODIGOS_PREVISIONALES = ['AFP_APORTE_OBLIGATORIO', 'AFP_PRIMA_SEGURO', 'AFP_COMISION', 'ONP'];

    /** @return array<string, mixed> */
    private function relacionesImprimibles(): array
    {
        return [
            'colaborador.empresa',
            'colaborador.area' => fn ($query) => $query->withoutGlobalScope(EmpresaScope::class),
            'colaborador.sede',
            'colaborador.banco',
            'conceptos.concepto',
            'ciclo',
            'comprobanteRh',
            'datosPago.banco',
        ];
    }

    private function adjuntarDatosImprimibles(Boleta $boleta): void
    {
        $detallesPagados = $this->detallesReintegrosPagados($boleta);

        $boleta->setAttribute('ausencias_periodo', $this->resolverAusenciasPeriodo($boleta));
        $boleta->setAttribute('reintegros', $this->resolverReintegros($detallesPagados));
        $boleta->setAttribute('desglose_previsional', $this->resolverDesglosePrevisional($boleta, $detallesPagados));
    }

    /**
     * Detalles de planilla complementaria ya PAGADOS sobre esta boleta,
     * ordenados cronológicamente por fecha de pago — extraído para que
     * resolverReintegros() y resolverDesglosePrevisional() compartan la
     * misma consulta sin duplicarla.
     *
     * @return Collection<int, PlanillaComplementariaDetalle>
     */
    private function detallesReintegrosPagados(Boleta $boleta): Collection
    {
        return PlanillaComplementariaDetalle::where('boleta_original_id', $boleta->id)
            ->whereHas('complementaria', fn ($q) => $q->where('estado', 'pagada'))
            ->with('complementaria')
            ->get()
            ->sortBy(fn (PlanillaComplementariaDetalle $detalle) => $detalle->complementaria->pagado_at)
            ->values();
    }

    /**
     * Reintegros ya PAGADOS de planillas complementarias sobre esta boleta —
     * la boleta oficial nunca se modifica (ver PlanillaComplementariaService),
     * pero el colaborador debe poder ver en su documento qué se le pagó de
     * más/de menos después. Solo 'pagada': mientras el reintegro siga
     * calculada/aprobada todavía no es dinero que el colaborador haya
     * recibido, mostrarlo en su boleta sería prematuro.
     *
     * @param  Collection<int, PlanillaComplementariaDetalle>  $detallesPagados
     * @return array<int, array{nombre: string, tipo: string, motivo: ?string, monto: float, afp_retenido: float, pagado_at: ?string, referencia_pago: ?string}>
     */
    private function resolverReintegros(Collection $detallesPagados): array
    {
        return $detallesPagados
            ->map(function (PlanillaComplementariaDetalle $detalle) {
                $tipo = $detalle->tipoReintegro();
                $motivo = $detalle->complementaria->motivo;

                if ($tipo === 'Bonificación') {
                    $motivoBono = collect($detalle->calculo_snapshot['ingresos'] ?? [])
                        ->first(fn (array $linea) => ($linea['codigo'] ?? null) === 'BONIFICACION' && isset($linea['agregado_por']))['motivo'] ?? null;
                    $motivo = $motivoBono ?: 'Bono de asistencia';
                }

                return [
                    'nombre' => $detalle->complementaria->nombre,
                    'tipo' => $tipo,
                    'motivo' => $motivo,
                    'monto' => (float) $detalle->diferencia_neta,
                    // Solo un egreso adicional positivo representa AFP/ONP
                    // retenido. Una devolución tiene diferencia_egresos
                    // negativa y forma parte íntegra del neto reintegrado.
                    'afp_retenido' => max(0, (float) $detalle->diferencia_egresos),
                    'pagado_at' => $detalle->complementaria->pagado_at?->toDateTimeString(),
                    'referencia_pago' => $detalle->complementaria->referencia_pago,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Desglosa cada concepto previsional (AFP/ONP) de la boleta entre lo
     * generado por la remuneración regular del período y lo generado por
     * reintegros de planillas complementarias ya pagadas — sin recalcular
     * nada: "de remuneración" es el monto de la boleta original (congelado,
     * nunca se modifica) y "vigente" es el snapshot de la última
     * complementaria pagada (que ya recalcula estas líneas completas, ver
     * PlanillaComplementariaService::recalcularAfpEssalud()); la diferencia
     * entre ambos es lo atribuible a reintegros.
     *
     * @param  Collection<int, PlanillaComplementariaDetalle>  $detallesPagados
     * @return array<int, array{codigo: string, nombre: string, tasa_aplicada: ?float, de_remuneracion: float, de_reintegros: float}>
     */
    private function resolverDesglosePrevisional(Boleta $boleta, Collection $detallesPagados): array
    {
        if ($detallesPagados->isEmpty()) {
            return [];
        }

        $snapshotVigente = collect($detallesPagados->last()->calculo_snapshot['egresos'] ?? []);

        $desgloses = $boleta->conceptos
            ->filter(fn (BoletaConcepto $concepto) => in_array($concepto->concepto?->codigo, self::CODIGOS_PREVISIONALES, true))
            ->map(function (BoletaConcepto $concepto) use ($snapshotVigente) {
                $codigo = $concepto->concepto->codigo;
                $deRemuneracion = (float) $concepto->monto;
                $vigente = (float) ($snapshotVigente->first(fn (array $linea) => ($linea['codigo'] ?? null) === $codigo)['monto'] ?? $deRemuneracion);

                return [
                    'codigo' => $codigo,
                    'nombre' => $concepto->concepto->nombre,
                    'tasa_aplicada' => $concepto->tasa_aplicada !== null ? (float) $concepto->tasa_aplicada : null,
                    'de_remuneracion' => $deRemuneracion,
                    'de_reintegros' => round($vigente - $deRemuneracion, 2),
                ];
            })
            ->values()
            ->all();

        /*
         * Los snapshots antiguos pueden no traer todas las líneas AFP/ONP.
         * El aporte obligatorio se determina sobre la remuneración bruta
         * reintegrada; no debe absorber la prima de seguro ni la comisión.
         */
        $codigoObligatorio = $boleta->conceptos->contains(fn (BoletaConcepto $concepto) => $concepto->concepto?->codigo === 'ONP')
            ? 'ONP'
            : 'AFP_APORTE_OBLIGATORIO';
        $obligatorio = collect($desgloses)->firstWhere('codigo', $codigoObligatorio);
        $tasaObligatoria = (float) ($obligatorio['tasa_aplicada'] ?? 0);
        $baseReintegros = (float) $detallesPagados->sum(fn (PlanillaComplementariaDetalle $detalle) => (float) $detalle->diferencia_ingresos);

        if (abs($baseReintegros) >= 0.01) {
            foreach ($desgloses as &$desglose) {
                if (in_array($desglose['codigo'], [$codigoObligatorio, 'AFP_PRIMA_SEGURO'], true)
                    && (float) ($desglose['tasa_aplicada'] ?? 0) > 0) {
                    $desglose['de_reintegros'] = round($baseReintegros * (float) $desglose['tasa_aplicada'], 2);
                }
            }
            unset($desglose);
        }

        return $desgloses;
    }

    /**
     * Vacaciones / descanso médico / licencias del período de la boleta —
     * para mostrarlas en la boleta imprimible. Mismo patrón que
     * IncidenciasPendientesNominaService: Nóminas consulta Eloquent de
     * Asistencia directamente, con withoutGlobalScope(EmpresaScope::class)
     * porque la empresa "activa" de la sesión puede no ser la de esta
     * boleta (un administrador puede ver boletas de otra empresa que
     * administra sin haberla cambiado).
     *
     * @return array{vacaciones: bool, descanso_medico: bool, licencia: ?string}
     */
    private function resolverAusenciasPeriodo(Boleta $boleta): array
    {
        if (! $boleta->ciclo) {
            return ['vacaciones' => false, 'descanso_medico' => false, 'licencia' => null];
        }

        $permisos = AsistenciaPermiso::withoutGlobalScope(EmpresaScope::class)
            ->where('empresa_id', $boleta->empresa_id)
            ->where('colaborador_id', $boleta->colaborador_id)
            ->where('estado', 'aprobado')
            ->whereDate('fecha_inicio', '<=', $boleta->ciclo->fecha_fin)
            ->whereDate('fecha_fin', '>=', $boleta->ciclo->fecha_inicio)
            ->with('tipoAusencia')
            ->get();

        $licencia = $permisos->first(fn ($p) => ! in_array($p->tipoAusencia?->codigo, ['vacaciones', 'medico'], true));

        return [
            'vacaciones' => $permisos->contains(fn ($p) => $p->tipoAusencia?->codigo === 'vacaciones'),
            'descanso_medico' => $permisos->contains(fn ($p) => $p->tipoAusencia?->codigo === 'medico'),
            'licencia' => $licencia?->tipoAusencia?->nombre,
        ];
    }

    /**
     * "Monto total del servicio" (E20, campo 6) para una boleta de
     * honorarios — suma los conceptos de ingreso ya calculados, incluidos
     * los adicionales de honorarios. Nunca se duplica el dato en
     * boleta_comprobantes_rh (sección 34 del encargo).
     */
    public function montoTotalServicioRh(Boleta $boleta): float
    {
        return (float) $boleta->conceptos()
            ->where('tipo', 'ingreso')
            ->sum('monto');
    }

    /**
     * Calcula (o recalcula) la planilla completa de un ciclo. Un período
     * cerrado/pagado no se puede recalcular (Sección 59) — hay que
     * reabrirlo primero. Cada colaborador que falle se registra como
     * "omitida" en vez de tumbar el cálculo de toda la empresa.
     *
     * @return array{procesadas: int, omitidas: array<int, array{colaborador_id: int, colaborador_nombre: string, motivo: string}>}
     */
    public function calcularPlanilla(Empresa $empresa, CicloRemunerativo $ciclo, int $usuarioId, ?string $motivoRecalculo = null): array
    {
        $this->verificarPertenencia($empresa, $ciclo);
        if (in_array($ciclo->estado, ['cerrado', 'pagado'], true)) {
            throw ValidationException::withMessages([
                'estado' => 'Este período está cerrado — no se puede recalcular. Reábrelo primero si necesitas corregirlo.',
            ]);
        }

        $procesadas = 0;
        $omitidas = [];

        $elegibles = $this->colaboradoresElegibles($empresa, $ciclo->fecha_inicio->toDateString(), $ciclo->fecha_fin->toDateString());

        foreach ($elegibles as $colaborador) {
            try {
                $this->calcularBoletaColaborador($ciclo, $colaborador, $usuarioId, $motivoRecalculo);
                $procesadas++;
            } catch (Throwable $e) {
                $omitidas[] = [
                    'colaborador_id' => $colaborador->id,
                    'colaborador_nombre' => trim("{$colaborador->nombres} {$colaborador->apellidos}"),
                    'motivo' => $e->getMessage(),
                ];
            }
        }

        $actualizacion = ['estado' => 'calculado'];
        if ($omitidas === []) {
            $actualizacion += [
                'requiere_recalculo' => false,
                'recalculo_motivo' => null,
                'recalculo_detectado_at' => null,
            ];
        }
        $ciclo->update($actualizacion);

        return ['procesadas' => $procesadas, 'omitidas' => $omitidas];
    }

    /**
     * Encola el cálculo en vez de correrlo dentro del request HTTP — con
     * una planilla de cientos de colaboradores, `calcularPlanilla()` puede
     * tardar más de lo que un navegador espera. Valida todo lo que
     * `calcularPlanilla()` valida ANTES de encolar (para fallar rápido con
     * un mensaje claro), y deja el resultado real para cuando el worker
     * termine — el frontend hace polling de `calculo_estado`.
     */
    public function iniciarCalculoAsync(Empresa $empresa, CicloRemunerativo $ciclo, int $usuarioId, ?string $motivoRecalculo = null): CicloRemunerativo
    {
        $this->verificarPertenencia($empresa, $ciclo);
        if (in_array($ciclo->estado, ['cerrado', 'pagado'], true)) {
            throw ValidationException::withMessages([
                'estado' => 'Este período está cerrado — no se puede recalcular. Reábrelo primero si necesitas corregirlo.',
            ]);
        }

        if ($ciclo->calculo_estado === 'en_proceso') {
            throw ValidationException::withMessages([
                'calculo_estado' => 'Ya hay un cálculo en curso para este ciclo.',
            ]);
        }

        $ciclo->update([
            'calculo_estado' => 'en_proceso',
            'calculo_iniciado_at' => now(),
            'calculo_finalizado_at' => null,
            'calculo_resultado' => null,
        ]);

        CalcularPlanillaJob::dispatch($empresa->id, $ciclo->id, $usuarioId, $motivoRecalculo);

        return $ciclo;
    }

    private function calcularBoletaColaborador(CicloRemunerativo $ciclo, Colaborador $colaborador, int $usuarioId, ?string $motivoRecalculo, ?float $salarioBaseOverride = null): Boleta
    {
        // Reingreso: un ciclo de un vínculo anterior se calcula con las
        // fechas y el contrato de ESE vínculo (no-op para quien no reingresó).
        $colaborador = VinculoLaboral::proyectar($colaborador, $ciclo->fecha_inicio->toDateString(), $ciclo->fecha_fin->toDateString());

        return DB::transaction(function () use ($ciclo, $colaborador, $usuarioId, $motivoRecalculo, $salarioBaseOverride) {
            $inicioCalculo = now();
            // Único punto de bifurcación entre los dos motores (Sección de
            // Recibos por Honorarios acordada con el usuario): un locador
            // nunca entra a CalcularBoletaColaborador ni a
            // RegimenCalculatorFactory — ambos motores solo comparten esta
            // orquestación de persistencia/versión, no las fórmulas.
            // Se acepta cualquiera de las dos señales (tipo_contrato o
            // régimen_laboral) porque se editan en pantallas distintas
            // (Personas vs. Configuración de planilla) y pueden quedar
            // temporalmente desincronizadas — nunca debe reventar en
            // RegimenCalculatorFactory por esa combinación.
            $esHonorarios = $colaborador->tipo_contrato === 'locacion_servicios'
                || $colaborador->regimen_laboral === 'Locacion de Servicios';
            $calculador = $esHonorarios ? $this->calculadorHonorarios : $this->calculador;

            $argumentosBase = [
                $colaborador,
                $ciclo->fecha_inicio->toDateString(),
                $ciclo->fecha_fin->toDateString(),
                $ciclo->fecha_corte_asistencia->toDateString(),
                $ciclo->id,
            ];
            // Mes del cese: mismo bloqueo que el registro de la liquidación,
            // para que el ajuste final de 5ta no se calcule en paralelo.
            $esMesDelCese = ! $esHonorarios && AjusteFinalQuintaCese::esMesDelCese($colaborador, $ciclo->fecha_inicio->toDateString(), $ciclo->fecha_fin->toDateString());
            if ($esMesDelCese) {
                Colaborador::whereKey($colaborador->id)->lockForUpdate()->first();
            }
            $resultado = $esHonorarios
                ? $calculador->calcular(...[...$argumentosBase, $salarioBaseOverride])
                : $calculador->calcular(...[...$argumentosBase, $ciclo->fecha_pago->toDateString(), $salarioBaseOverride]);

            $versionAnterior = Boleta::where('ciclo_id', $ciclo->id)
                ->where('colaborador_id', $colaborador->id)
                ->where('es_version_vigente', true)
                ->first();

            // Nunca se sobrescribe: la versión anterior se apaga, no se borra
            // ni se pisa — así queda el historial de recálculos (Sección 56).
            $versionAnterior?->update(['es_version_vigente' => false]);

            $boleta = Boleta::create([
                'ciclo_id' => $ciclo->id,
                'empresa_id' => $ciclo->empresa_id,
                'colaborador_id' => $colaborador->id,
                // Estable entre versiones: una boleta recalculada hereda el
                // número de su versión anterior (mismo documento corregido,
                // no una boleta nueva) — solo se genera uno nuevo la primera
                // vez que este colaborador tiene boleta en este ciclo.
                'numero_boleta' => $versionAnterior?->numero_boleta ?? $this->generarNumeroBoleta($ciclo),
                'version' => ($versionAnterior?->version ?? 0) + 1,
                'es_version_vigente' => true,
                'regimen_laboral_snapshot' => $resultado['regimen_laboral'],
                'sueldo_basico_snapshot' => $resultado['sueldo_basico'],
                'dias_pagados' => $resultado['dias_pagados'],
                'asistencia_procesada' => $resultado['asistencia_procesada'],
                'dias_falta' => $resultado['dias_falta'],
                'minutos_tardanza' => $resultado['minutos_tardanza'],
                'total_ingresos' => $resultado['total_ingresos'],
                'total_egresos' => $resultado['total_egresos'],
                'total_aportaciones' => $resultado['total_aportaciones'],
                'neto_a_pagar' => $resultado['neto_a_pagar'],
                'estado' => 'calculada',
                'snapshot_parametros_version' => $resultado['snapshot_parametros_version'],
                'snapshot_reglas_version' => $resultado['snapshot_reglas_version'],
                'alertas' => $resultado['alertas'],
                'motivo_recalculo' => $motivoRecalculo,
                'calculado_por' => $usuarioId,
                'calculado_at' => now(),
            ]);

            $codigos = collect([...$resultado['ingresos'], ...$resultado['egresos'], ...$resultado['aportaciones']])
                ->pluck('codigo')->unique();
            $conceptos = ConceptoRemuneracion::whereIn('codigo', $codigos)->get()->keyBy('codigo');
            $definicionIds = collect([...$resultado['ingresos'], ...$resultado['egresos'], ...$resultado['aportaciones']])
                ->pluck('concepto_definicion_id')->filter()->unique();
            $definiciones = $definicionIds->isEmpty() ? collect() : ConceptoDefinicionPlame::whereIn('id', $definicionIds)->get()->keyBy('id');

            foreach (['ingresos' => 'ingreso', 'egresos' => 'egreso', 'aportaciones' => 'aportacion'] as $bloque => $tipo) {
                foreach ($resultado[$bloque] as $linea) {
                    $concepto = $conceptos->get($linea['codigo']);
                    if (! $concepto) {
                        continue; // catálogo incompleto para este código — se omite la línea, no la boleta completa
                    }

                    // Si RR.HH. eligió una clasificación PLAME concreta al
                    // registrar el concepto del período (BONIFICACION/
                    // BONO_NO_REMUNERATIVO son demasiado genéricos por sí
                    // solos), el snapshot conserva ESE código específico —
                    // nunca el genérico del concepto motor.
                    $definicion = $definiciones->get($linea['concepto_definicion_id'] ?? null);

                    BoletaConcepto::create([
                        'boleta_id' => $boleta->id,
                        'concepto_id' => $concepto->id,
                        'concepto_definicion_id' => $definicion?->id,
                        'tipo' => $tipo,
                        'es_remunerativo_laboral' => $concepto->es_remunerativo_laboral,
                        'afecta_renta_5ta' => $concepto->afecta_renta_5ta,
                        // Snapshot del código PLAME vigente en el catálogo al
                        // momento del cálculo — si un administrador lo cambia
                        // después (ej. SUNAT reasigna el código), esta boleta
                        // ya calculada conserva el que realmente se usó.
                        'codigo_plame_snapshot' => $definicion?->codigo_plame ?? $concepto->codigo_plame,
                        'base_utilizada' => $linea['base_utilizada'],
                        'tasa_aplicada' => $linea['tasa_aplicada'],
                        'cantidad' => $linea['cantidad'],
                        'monto' => $linea['monto'],
                        // El motor de cálculo (RegimenCalculator/CalcularReciboHonorarios)
                        // no distingue devengado de pagado — hoy Agento no tiene ningún
                        // mecanismo de pago parcial, así que "lo calculado" es, por
                        // definición, tanto lo devengado como lo pagado/descontado. Se
                        // guardan como columnas separadas (no una sola) para que PLAME
                        // (estructura E18/.rem) pueda leerlas de forma independiente el
                        // día que exista una razón real para que diverjan (ej. un ajuste
                        // de regularización), sin tener que migrar el esquema entonces.
                        'monto_devengado' => $linea['monto'],
                        'monto_pagado_descontado' => $linea['monto'],
                        'formula_texto' => $linea['formula_texto'],
                    ]);
                }
            }

            // Vínculo consumo de comida → versión de boleta (ver
            // ConsumoComidaImportacionService).
            ConsumoComidaAplicacion::registrarIncorporacion($ciclo->id, $colaborador->id, $boleta->id, $inicioCalculo);

            // Aplicación del ajuste final de 5ta del cese en esta versión de la
            // boleta (un reintento o recálculo la reemplaza, no la suma).
            if ($esMesDelCese && ($quinta = $resultado['quinta_cese'] ?? null)) {
                $monto = round(collect($resultado['egresos'])->where('codigo', 'RENTA_5TA')->sum('monto') - collect($resultado['ingresos'])->where('codigo', 'DEVOLUCION_RENTA_5TA')->sum('monto'), 2);
                $this->quintaCese->registrarAplicacion($colaborador, QuintaAjusteCese::BOLETA, $boleta->id, $boleta->version, $monto,
                    [...$quinta['desglose'], 'difiere' => $quinta['difiere']], 'borrador');
            }

            return $boleta->load('conceptos.concepto');
        });
    }

    /**
     * Correlativo de boleta para auditoría — por empresa, por período
     * (ciclo): se reinicia en 1 en cada ciclo remunerativo, contando
     * colaboradores YA numerados en ese ciclo (no filas — una misma boleta
     * recalculada no vuelve a consumir número, ver llamador). Formato
     * "{año de pago}-{correlativo con 6 dígitos}".
     *
     * Se apoya en el mismo orden secuencial de calcularPlanilla() (un
     * colaborador a la vez, dentro de una única transacción por
     * colaborador) — no hay ejecución concurrente que pueda generar dos
     * boletas del mismo ciclo con el número repetido.
     */
    private function generarNumeroBoleta(CicloRemunerativo $ciclo): string
    {
        $correlativo = Boleta::where('ciclo_id', $ciclo->id)
            ->whereNotNull('numero_boleta')
            ->distinct()
            ->count('colaborador_id') + 1;

        $anio = ($ciclo->fecha_pago ?? $ciclo->fecha_fin)->year;

        return sprintf('%d-%06d', $anio, $correlativo);
    }

    /**
     * Aprobar es solo un cambio de estado auditado — sin lógica bancaria.
     * Una boleta observada no puede aprobarse sin volver a calcularse
     * primero (evita aprobar un cálculo que ya se sabe incorrecto). Las
     * incidencias de asistencia pendientes no bloquean la aprobación; se
     * conservan para seguimiento aunque la boleta continúe hacia el pago.
     */
    public function aprobar(Empresa $empresa, Boleta $boleta, int $usuarioId): Boleta
    {
        $this->verificarPertenenciaBoleta($empresa, $boleta);

        if ($boleta->estado !== 'calculada') {
            throw ValidationException::withMessages([
                'estado' => 'Solo se puede aprobar una boleta en estado "calculada".',
            ]);
        }

        // No existe una regla de saldo negativo (recortar, trasladar o
        // generar deuda): un neto negativo es un conflicto que RR.HH. debe
        // resolver antes de aprobar.
        if ((float) $boleta->neto_a_pagar < 0) {
            throw ValidationException::withMessages([
                'neto_a_pagar' => 'El neto a pagar de esta boleta es negativo: los descuentos superan los ingresos. Resuelve el conflicto antes de aprobarla.',
            ]);
        }

        $consumosPendientes = ConsumoComidaAplicacion::where('ciclo_id', $boleta->ciclo_id)
            ->where('colaborador_id', $boleta->colaborador_id)->pendientesDeRecalculo()->exists();
        if ($consumosPendientes) {
            throw ValidationException::withMessages([
                'estado' => 'Hay descuentos por consumo de comida que esta boleta todavía no incorpora. Recalcula la planilla antes de aprobarla.',
            ]);
        }

        $boleta->update(['estado' => 'aprobada', 'aprobado_por' => $usuarioId, 'aprobado_at' => now()]);
        $this->emitirQuintaCese($boleta);

        return $boleta;
    }

    /**
     * Detalle (con nombre del colaborador) de las incidencias que hoy
     * bloquearían aprobar estas boletas — pensado para que el frontend lo
     * muestre ANTES de intentar aprobar, individual o masivamente. Agrupa
     * por ciclo porque cada colaborador se revisa contra las fechas del
     * ciclo AL QUE PERTENECE su boleta (en la práctica todas las boletas de
     * un aprobar-masivo comparten el mismo ciclo, porque "Planilla mensual"
     * siempre opera sobre un ciclo a la vez).
     *
     * @param  \Illuminate\Support\Collection<int, Boleta>  $boletas
     * @return \Illuminate\Database\Eloquent\Collection<int, \App\Modules\Asistencia\Models\AsistenciaIncidencia>
     */
    public function incidenciasPendientesAprobar(Empresa $empresa, \Illuminate\Support\Collection $boletas)
    {
        // groupBy('ciclo_id') es válido tanto en Support\Collection como en
        // Eloquent\Collection — a diferencia de loadMissing(), que solo
        // existe en la segunda. $ciclo se resuelve accediendo a la
        // relación directamente (lazy-load si hace falta): en la práctica
        // esto es como mucho una consulta extra por ciclo distinto, nunca
        // por boleta, porque el groupBy ya las agrupó antes.
        return $boletas->groupBy('ciclo_id')->flatMap(function ($grupo) use ($empresa) {
            $ciclo = $grupo->first()->ciclo;
            if (! $ciclo) {
                return collect();
            }

            return $this->incidenciasPendientes
                ->query($empresa, $grupo->pluck('colaborador_id'), $ciclo->fecha_inicio, $ciclo->fecha_fin)
                ->with('colaborador:id,nombres,apellidos,legajo')
                ->get();
        });
    }

    /**
     * Registra el pago manual con usuario y fecha. La referencia bancaria
     * es opcional mientras Tesorería no la haya proporcionado.
     */
    public function marcarPagada(Empresa $empresa, Boleta $boleta, int $usuarioId, ?string $referenciaPago = null): Boleta
    {
        $this->verificarPertenenciaBoleta($empresa, $boleta);

        if ($boleta->estado !== 'aprobada') {
            throw ValidationException::withMessages([
                'estado' => 'Solo se puede marcar como pagada una boleta previamente aprobada.',
            ]);
        }

        $boleta->update([
            'estado' => 'pagada',
            'pagado_por' => $usuarioId,
            'pagado_at' => now(),
            'referencia_pago' => $referenciaPago,
        ]);
        $this->emitirQuintaCese($boleta);

        return $boleta;
    }

    /** Si la boleta aplicó (o concilió) la 5ta del cese, esa aplicación queda emitida. */
    private function emitirQuintaCese(Boleta $boleta): void
    {
        $colaborador = $boleta->colaborador()->first();
        $ciclo = $boleta->ciclo()->first();
        if ($colaborador && $ciclo) {
            $colaborador = VinculoLaboral::proyectar($colaborador, $ciclo->fecha_inicio->toDateString(), $ciclo->fecha_fin->toDateString());
        }
        if ($colaborador?->fecha_cese) {
            $this->quintaCese->actualizarEstado($colaborador, QuintaAjusteCese::BOLETA, $boleta->id, 'emitido');
        }
    }

    private function verificarPertenenciaBoleta(Empresa $empresa, Boleta $boleta): void
    {
        if ($boleta->empresa_id !== $empresa->id) {
            throw new AuthorizationException('Esta boleta no pertenece a la empresa activa.');
        }
    }

    /**
     * Elegibilidad (Sección 28): activos, ya ingresados a la fecha de fin
     * del período, sin cese antes del inicio. Incluye locadores (Recibos por
     * Honorarios) — calcularBoletaColaborador()/previsualizarPlanilla() los
     * enrutan a CalcularReciboHonorarios en vez de excluirlos.
     *
     * Recibe fechas planas (no un CicloRemunerativo) para poder reutilizarse
     * también desde previsualizarPlanilla(), que no tiene ni necesita un
     * ciclo persistido — evita una segunda copia de este filtro (Sección 98,
     * "no duplicar motores"). Público para que la importación de consumos de
     * comida valide contra los mismos colaboradores que tendrán boleta.
     */
    public function colaboradoresElegibles(Empresa $empresa, string $fechaInicio, string $fechaFin)
    {
        return Colaborador::where('empresa_id', $empresa->id)
            ->where(fn ($vinculos) => $vinculos
                ->where(fn ($vigente) => $vigente
                    // Un cesado queda inactivo, pero igual cobra en la planilla del
                    // período de su cese (hasta esa fecha, ver ProrateoCese).
                    ->where(fn ($query) => $query->where('activo', true)->orWhereNotNull('fecha_cese'))
                    ->whereDate('fecha_ingreso', '<=', $fechaFin)
                    ->where(fn ($query) => $query->whereNull('fecha_cese')->orWhereDate('fecha_cese', '>=', $fechaInicio)))
                // Reingreso: el período cae en un vínculo anterior ya archivado.
                ->orWhereExists(fn ($query) => $query->select(DB::raw(1))->from('colaborador_vinculos_anteriores as cva')
                    ->whereColumn('cva.colaborador_id', 'colaboradores.id')
                    ->whereDate('cva.fecha_ingreso', '<=', $fechaFin)
                    ->whereDate('cva.fecha_cese', '>=', $fechaInicio)))
            // Cesados con el flujo anterior: su último mes ya se pagó dentro
            // de la liquidación ("legado" con remuneración incluida).
            ->whereNotExists(fn ($query) => $query->select(DB::raw(1))->from('liquidaciones_cese')
                ->whereColumn('liquidaciones_cese.colaborador_id', 'colaboradores.id')
                ->where('liquidaciones_cese.modo', 'legado')
                ->where('liquidaciones_cese.incluir_remuneracion', true)
                ->where('liquidaciones_cese.estado', '!=', 'anulada')
                // Solo la del cese que cae en este período: tras un reingreso,
                // una liquidación legado del vínculo anterior no debe sacarlo
                // de las planillas del vínculo nuevo. Sin reingreso es
                // equivalente: un cese anterior al período ya lo excluye.
                ->whereDate('liquidaciones_cese.fecha_cese', '>=', $fechaInicio))
            // Pagados por semana (motorizados de Zazu, lotes de PagoSemanalZazuService):
            // su remuneración vigente al cierre del período es "semanal". Si
            // entraran también aquí cobrarían dos veces.
            ->whereNotExists(fn ($query) => $query->select(DB::raw(1))->from('colaborador_remuneraciones as cr')
                ->whereColumn('cr.colaborador_id', 'colaboradores.id')
                ->where('cr.periodicidad_pago', 'semanal')
                ->whereDate('cr.vigencia_desde', '<=', $fechaFin)
                ->whereNotExists(fn ($posterior) => $posterior->select(DB::raw(1))->from('colaborador_remuneraciones as cr2')
                    ->whereColumn('cr2.colaborador_id', 'cr.colaborador_id')
                    ->whereDate('cr2.vigencia_desde', '<=', $fechaFin)
                    ->where(fn ($q) => $q->whereColumn('cr2.vigencia_desde', '>', 'cr.vigencia_desde')
                        ->orWhere(fn ($q2) => $q2->whereColumn('cr2.vigencia_desde', 'cr.vigencia_desde')->whereColumn('cr2.id', '>', 'cr.id')))))
            ->get();
    }

    /**
     * Previsualización mensual continua (Sección 5 de la documentación
     * funcional, y FEEDBACK V1: "botón de previsualización... permite
     * realizar un cálculo hasta el momento sin la necesidad de abrir un
     * ciclo"). Reutiliza exactamente el mismo motor que calcularPlanilla()
     * (CalcularBoletaColaborador / CalcularReciboHonorarios), pero:
     *   - NO requiere un CicloRemunerativo persistido (cicloId = null).
     *   - NUNCA persiste Boleta ni BoletaConcepto — es de solo lectura.
     *   - NUNCA se confunde con la boleta oficial (no tiene id, no se puede
     *     aprobar/pagar/descargar).
     *
     * @return array<int, array{colaborador_id:int, nombre:string, cargo:?string, sueldo_basico:?float,
     *   asistencia_procesada:bool, dias_falta:?float, minutos_tardanza:?int,
     *   total_ingresos:?float, total_egresos:?float, total_aportaciones:?float, neto_a_pagar:?float,
     *   estado:string, motivo:?string, dias_devengados:?float, basico_devengado:?float,
     *   dni:string, area:string, tipo:string, fecha_corte_asistencia:?string, lineas:?array}>
     *
     * Proyectado de planilla: la asistencia de cada colaborador se lee solo
     * hasta su último día ya procesado (`fecha_corte_asistencia`, nunca
     * después de $hoy); desde ahí hasta el fin del período se proyecta al
     * sueldo, sin incidencias. `lineas` trae los conceptos calculados
     * (ingresos/egresos/aportaciones) para el Excel con formato de Resumen
     * contable.
     *
     * $hoy: con un período en curso, además del neto proyectado al período
     * completo se informa el básico devengado a la fecha (días ya
     * transcurridos menos faltas). Solo planilla dependiente.
     *
     * $prorratearRango: el período es un rango libre (ej. una quincena) y se
     * paga sueldo/30 × días del rango — ver ProrateoRango.
     *
     * $corteAsistencia: fecha de corte elegida por el usuario — hasta ese día
     * se usan los resultados reales de asistencia (faltas, tardanzas…) y
     * desde el día siguiente se proyecta al sueldo, igual para todos. Null =
     * automático: el último día procesado de cada colaborador.
     */
    public function previsualizarPlanilla(Empresa $empresa, string $fechaInicio, string $fechaFin, string $fechaCorte, ?Carbon $hoy = null, ?int $cicloId = null, bool $prorratearRango = false, ?string $corteAsistencia = null): array
    {
        $filas = [];
        // Días del período (de 30, o los del rango) que todavía no ocurren.
        // Un período ya terminado no tiene días por devengar.
        $diasPorTranscurrir = 0;
        if ($hoy && $hoy->lt(Carbon::parse($fechaFin))) {
            $diasPeriodo = $prorratearRango ? ProrateoRango::diasDelRango($fechaInicio, $fechaFin) : 30;
            $transcurridos = $hoy->lt(Carbon::parse($fechaInicio)) ? 0 : (int) round(Carbon::parse($fechaInicio)->diffInDays($hoy)) + 1;
            $diasPorTranscurrir = max(0, $diasPeriodo - min($diasPeriodo, $transcurridos));
        }

        $colaboradores = $this->colaboradoresElegibles($empresa, $fechaInicio, $fechaFin)->load('area:id,nombre');

        // Último día con asistencia procesada por colaborador, dentro del
        // rango que lee la planilla real (incluye corte diferido).
        $periodoAsistencia = PeriodoAsistenciaCiclo::resolver($fechaInicio, $fechaFin, $fechaCorte);
        $limiteLectura = $hoy ? min($periodoAsistencia['fin'], $hoy->toDateString()) : $periodoAsistencia['fin'];
        $ultimoDiaProcesado = AsistenciaResultadoDiario::whereIn('colaborador_id', $colaboradores->pluck('id'))
            ->whereBetween('fecha', [$periodoAsistencia['inicio'], $limiteLectura])
            ->groupBy('colaborador_id')
            ->selectRaw('colaborador_id, MAX(fecha) as ultima')
            ->pluck('ultima', 'colaborador_id');
        $sinAsistencia = Carbon::parse($periodoAsistencia['inicio'])->subDay()->toDateString();

        foreach ($colaboradores as $colaborador) {
            $colaborador = VinculoLaboral::proyectar($colaborador, $fechaInicio, $fechaFin);
            $esHonorarios = $colaborador->tipo_contrato === 'locacion_servicios'
                || $colaborador->regimen_laboral === 'Locacion de Servicios';
            $calculador = $esHonorarios ? $this->calculadorHonorarios : $this->calculador;
            $ultima = $corteAsistencia ?? $ultimoDiaProcesado->get($colaborador->id);
            $finAsistencia = $ultima ? substr((string) $ultima, 0, 10) : $sinAsistencia;

            $fila = [
                'colaborador_id' => $colaborador->id,
                'nombre' => trim("{$colaborador->nombres} {$colaborador->apellidos}"),
                'cargo' => $colaborador->cargo,
                'dni' => (string) $colaborador->numero_documento,
                'area' => $colaborador->area?->nombre ?? '',
                'tipo' => $esHonorarios ? 'RH' : 'Planilla',
                'fecha_corte_asistencia' => $ultima ? $finAsistencia : null,
            ];

            try {
                $resultado = $calculador->calcular($colaborador, $fechaInicio, $fechaFin, $fechaCorte, $cicloId, finAsistencia: $finAsistencia, prorratearRango: $prorratearRango);

                $diasDevengados = null;
                $basicoDevengado = null;
                if (! $esHonorarios) {
                    // dias_pagados ya descuenta faltas, ingreso tardío y cese;
                    // un cesado no tiene días futuros que restar.
                    $porTranscurrir = $colaborador->fecha_cese && $hoy && $colaborador->fecha_cese->lt($hoy) ? 0 : $diasPorTranscurrir;
                    $diasDevengados = max(0, (float) $resultado['dias_pagados'] - $porTranscurrir);
                    $basicoDevengado = round((float) $resultado['sueldo_basico'] / 30 * $diasDevengados, 2);
                }

                $filas[] = [
                    ...$fila,
                    'sueldo_basico' => $resultado['sueldo_basico'],
                    'asistencia_procesada' => $resultado['asistencia_procesada'],
                    'dias_falta' => $resultado['dias_falta'],
                    'minutos_tardanza' => $resultado['minutos_tardanza'],
                    'total_ingresos' => $resultado['total_ingresos'],
                    'total_egresos' => $resultado['total_egresos'],
                    'total_aportaciones' => $resultado['total_aportaciones'],
                    'neto_a_pagar' => $resultado['neto_a_pagar'],
                    'dias_devengados' => $diasDevengados,
                    'basico_devengado' => $basicoDevengado,
                    'estado' => 'calculable',
                    'motivo' => null,
                    'lineas' => [
                        'ingresos' => $resultado['ingresos'],
                        'egresos' => $resultado['egresos'],
                        'aportaciones' => $resultado['aportaciones'],
                    ],
                ];
            } catch (Throwable $e) {
                $filas[] = [
                    ...$fila,
                    'sueldo_basico' => null,
                    'asistencia_procesada' => false,
                    'dias_falta' => null,
                    'minutos_tardanza' => null,
                    'total_ingresos' => null,
                    'total_egresos' => null,
                    'total_aportaciones' => null,
                    'neto_a_pagar' => null,
                    'dias_devengados' => null,
                    'basico_devengado' => null,
                    'estado' => 'no_calculable',
                    'motivo' => $e->getMessage(),
                    'lineas' => null,
                ];
            }
        }

        return $filas;
    }

    private function verificarPertenencia(Empresa $empresa, CicloRemunerativo $ciclo): void
    {
        if ($ciclo->empresa_id !== $empresa->id) {
            throw new AuthorizationException('Este ciclo remunerativo no pertenece a la empresa activa.');
        }
    }
}
