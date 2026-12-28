<?php

namespace App\Modules\Nominas\Application\RevisionLegal;

use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Asistencia\Models\AsistenciaHoraExtra;
use App\Modules\Nominas\Application\CalcularBoletaColaborador;
use App\Modules\Nominas\Domain\Plame\ConceptosPlame;
use App\Modules\Nominas\Models\RetencionJudicial;
use App\Modules\Nominas\Models\CicloRemunerativo;
use App\Modules\Nominas\Services\BoletaService;
use App\Modules\Nominas\Support\ParametrosVigentesResolver;
use App\Modules\Personas\Models\Colaborador;
use App\Modules\Personas\Models\ColaboradorRemuneracion;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Revisión legal "antes de calcular" de un ciclo: los parámetros que rigen
 * a la fecha de corte y los datos de los colaboradores elegibles que harían
 * que la planilla incumpla la norma o no se pueda declarar. Solo lee: no
 * bloquea el cálculo (los mismos avisos quedan también en cada boleta).
 */
class RevisionLegalPlanilla
{
    public function __construct(private readonly BoletaService $boletas) {}

    /**
     * @return array{parametros: array<string, mixed>, revisiones: array<int, array<string, mixed>>, por_resolver: int}
     */
    public function paraCiclo(Empresa $empresa, CicloRemunerativo $ciclo): array
    {
        $fechaCorte = ($ciclo->fecha_corte_asistencia ?? $ciclo->fecha_fin)->toDateString();
        $regimenEmpresa = $empresa->regimen_laboral ?: 'General';

        $parametros = $this->parametros($empresa, $regimenEmpresa, $fechaCorte);

        $colaboradores = $this->boletas->colaboradoresElegibles($empresa, $ciclo->fecha_inicio->toDateString(), $ciclo->fecha_fin->toDateString());
        $planilla = $colaboradores->reject(fn (Colaborador $c) => $c->esHonorarios());

        $sueldoBajo = [];
        $sinCuspp = [];
        $conHijos = 0;
        foreach ($planilla as $c) {
            $regimen = $c->regimen_laboral ?: $regimenEmpresa;
            $rmv = (float) ($this->parametros($empresa, $regimen, $fechaCorte)['rmv'] ?? 0);
            $sueldo = (float) ColaboradorRemuneracion::where('colaborador_id', $c->id)
                ->whereDate('vigencia_desde', '<=', $ciclo->fecha_fin->toDateString())
                ->orderByDesc('vigencia_desde')->orderByDesc('id')->value('salario');
            if (CalcularBoletaColaborador::avisoSueldoBajoRmv($c, $sueldo, $rmv)) {
                $sueldoBajo[] = ['id' => $c->id, 'nombre' => trim($c->nombres.' '.$c->apellidos), 'sueldo' => $sueldo, 'rmv' => $rmv];
            }
            if ($c->afp_id !== null && blank($c->cuspp)) {
                $sinCuspp[] = ['id' => $c->id, 'nombre' => trim($c->nombres.' '.$c->apellidos), 'afp' => $c->afp?->nombre];
            }
            if ($c->tiene_hijos_asignacion_familiar) {
                $conHijos++;
            }
        }

        $rmv = (float) ($parametros['rmv'] ?? 0);
        $af = (float) ($parametros['asignacion_familiar_monto'] ?? 0);
        $revisiones = [
            [
                'clave' => 'parametros',
                'estado' => $parametros ? 'ok' : 'error',
                'titulo' => 'Parámetros legales vigentes',
                'detalle' => $parametros
                    ? 'RMV S/ '.number_format($rmv, 2).' · UIT S/ '.number_format((float) $parametros['uit'], 2).' · EsSalud '.round($parametros['tasa_essalud'] * 100, 2).'% · ONP '.round($parametros['tasa_onp'] * 100, 2).'% al '.$ciclo->fecha_corte_asistencia?->format('d/m/Y').'.'
                    : 'No hay parámetros laborales vigentes a la fecha de corte. Configúralos antes de calcular.',
                'accion' => $parametros ? null : 'parametros',
                'colaboradores' => [],
            ],
            [
                'clave' => 'asignacion_familiar',
                'estado' => 'ok',
                'titulo' => 'Asignación familiar',
                'detalle' => $af > 0
                    ? "{$conHijos} colaborador(es) con hijos reciben S/ ".number_format($af, 2).' (10% de la RMV vigente).'
                    : "El régimen {$regimenEmpresa} de la empresa no paga asignación familiar según su configuración.",
                'accion' => null,
                'colaboradores' => [],
            ],
            [
                'clave' => 'sueldo_bajo_rmv',
                'estado' => $sueldoBajo ? 'aviso' : 'ok',
                'titulo' => $sueldoBajo ? count($sueldoBajo).' sueldo(s) por debajo de la RMV' : 'Sueldos sobre la RMV',
                'detalle' => $sueldoBajo
                    ? collect($sueldoBajo)->take(3)->map(fn ($s) => "{$s['nombre']} (S/ ".number_format($s['sueldo'], 2).')')->join(', ').'. El mínimo vigente es S/ '.number_format($rmv, 2).'; solo una jornada menor a 4 horas diarias puede pagarse en proporción.'
                    : 'Todos los trabajadores en planilla ganan al menos la RMV vigente.',
                'accion' => $sueldoBajo ? 'colaborador' : null,
                'colaboradores' => $sueldoBajo,
            ],
            [
                'clave' => 'cuspp',
                'estado' => $sinCuspp ? 'aviso' : 'ok',
                'titulo' => $sinCuspp ? count($sinCuspp).' afiliado(s) a AFP sin CUSPP' : 'CUSPP completos',
                'detalle' => $sinCuspp
                    ? collect($sinCuspp)->take(3)->pluck('nombre')->join(', ').': el aporte se calcula, pero no saldrá en AFPnet ni en el PLAME.'
                    : 'Todos los afiliados a AFP tienen su código CUSPP.',
                'accion' => $sinCuspp ? 'colaborador' : null,
                'colaboradores' => $sinCuspp,
            ],
            $this->revisionFeriados($empresa, $ciclo, $planilla),
            $this->revisionRetenciones($ciclo, $planilla),
            $this->revisionPlame($ciclo, $planilla),
            [
                'clave' => 'renta_5ta',
                'estado' => 'ok',
                'titulo' => 'Renta de 5ta',
                'detalle' => self::textoQuinta((int) $ciclo->fecha_fin->month),
                'accion' => null,
                'colaboradores' => [],
            ],
        ];

        return [
            'parametros' => $parametros ? [
                'fecha_corte' => $fechaCorte,
                'regimen' => $regimenEmpresa,
                'rmv' => $rmv,
                'uit' => (float) $parametros['uit'],
                'asignacion_familiar' => $af,
                'tasa_essalud' => (float) $parametros['tasa_essalud'],
                'tasa_onp' => (float) $parametros['tasa_onp'],
                'deduccion_5ta_uit' => (float) $parametros['deduccion_5ta_uit'],
                'tasa_gratificacion' => (float) $parametros['tasa_gratificacion'],
                'tasa_cts' => (float) $parametros['tasa_cts'],
            ] : null,
            'revisiones' => $revisiones,
            'por_resolver' => collect($revisiones)->whereIn('estado', ['aviso', 'error'])->count(),
        ];
    }

    /**
     * Feriados o descansos trabajados (horas al 100%) que Asistencia detectó y
     * RR.HH. todavía no aprobó: si se calcula así, ese día no se paga.
     *
     * @param  \Illuminate\Support\Collection<int, Colaborador>  $planilla
     * @return array<string, mixed>
     */
    private function revisionFeriados(Empresa $empresa, CicloRemunerativo $ciclo, $planilla): array
    {
        $nombres = $planilla->mapWithKeys(fn (Colaborador $c) => [$c->id => trim($c->nombres.' '.$c->apellidos)]);
        $hasta = ($ciclo->fecha_corte_asistencia ?? $ciclo->fecha_fin)->toDateString();
        $pendientes = DB::table('asistencia_horas_extra')
            ->where('empresa_id', $empresa->id)
            ->where('tasa', '100')
            ->whereIn('estado', AsistenciaHoraExtra::ESTADOS_PENDIENTES_RRHH)
            ->whereIn('colaborador_id', $nombres->keys())
            ->whereBetween('fecha', [$ciclo->fecha_inicio->toDateString(), $hasta])
            ->orderBy('fecha')
            ->get(['colaborador_id', 'fecha', 'minutos_observados']);

        $colaboradores = $pendientes->groupBy('colaborador_id')->map(fn ($filas, $id) => [
            'id' => (int) $id,
            'nombre' => $nombres[$id] ?? '',
            'dias' => $filas->count(),
            'fechas' => $filas->map(fn ($f) => date('d/m', strtotime((string) $f->fecha)))->values()->all(),
        ])->values()->all();

        return [
            'clave' => 'feriados_sin_aprobar',
            'estado' => $colaboradores ? 'aviso' : 'ok',
            'titulo' => $colaboradores ? $pendientes->count().' feriado(s) o descanso(s) trabajado(s) sin aprobar' : 'Feriados trabajados al día',
            'detalle' => $colaboradores
                ? collect($colaboradores)->take(3)->map(fn ($c) => "{$c['nombre']} (".implode(', ', $c['fechas']).')')->join(', ').'. Si calculas sin aprobarlos, esos días no se pagan con la sobretasa del 100% (D. Leg. 713).'
                : 'No hay horas al 100% pendientes de aprobar en el período.',
            'accion' => $colaboradores ? 'asistencias' : null,
            'colaboradores' => $colaboradores,
        ];
    }

    /**
     * Retenciones judiciales vigentes: se informan para que RR.HH. confirme
     * que la orden sigue activa antes de pagar.
     *
     * @param  \Illuminate\Support\Collection<int, Colaborador>  $planilla
     * @return array<string, mixed>
     */
    private function revisionRetenciones(CicloRemunerativo $ciclo, $planilla): array
    {
        $nombres = $planilla->mapWithKeys(fn (Colaborador $c) => [$c->id => trim($c->nombres.' '.$c->apellidos)]);
        $ordenes = RetencionJudicial::whereIn('colaborador_id', $nombres->keys())
            ->vigentesEntre($ciclo->fecha_inicio->toDateString(), $ciclo->fecha_fin->toDateString())
            ->get();
        $colaboradores = $ordenes->groupBy('colaborador_id')->map(fn ($filas, $id) => [
            'id' => (int) $id,
            'nombre' => $nombres[$id] ?? '',
            'ordenes' => $filas->map(fn (RetencionJudicial $r) => ($r->tipo === 'porcentaje' ? rtrim(rtrim((string) $r->valor, '0'), '.').'%' : 'S/ '.number_format((float) $r->valor, 2)).' · exp. '.$r->expediente)->all(),
        ])->values()->all();

        return [
            'clave' => 'retencion_judicial',
            'estado' => 'ok',
            'titulo' => $colaboradores ? count($colaboradores).' colaborador(es) con retención judicial' : 'Sin retenciones judiciales',
            'detalle' => $colaboradores
                ? collect($colaboradores)->take(3)->map(fn ($c) => "{$c['nombre']} (".implode('; ', $c['ordenes']).')')->join(', ').'. Se descuenta sobre la remuneración neta, con tope del 60%.'
                : 'Ningún trabajador tiene una orden de alimentos vigente en el período.',
            'accion' => null,
            'colaboradores' => $colaboradores,
        ];
    }

    /**
     * Conceptos del ciclo sin código PLAME: no bloquean el cálculo, pero sí
     * el archivo .rem. Mejor resolverlos antes que al declarar.
     *
     * @param  \Illuminate\Support\Collection<int, Colaborador>  $planilla
     * @return array<string, mixed>
     */
    private function revisionPlame(CicloRemunerativo $ciclo, $planilla): array
    {
        $ids = $planilla->pluck('id');
        $manuales = DB::table('colaborador_conceptos_periodo as p')
            ->join('conceptos_remuneracion as c', 'c.id', '=', 'p.concepto_id')
            ->where('p.ciclo_id', $ciclo->id)
            ->whereIn('p.colaborador_id', $ids)
            ->where(function ($q) {
                $q->where(fn ($q) => $q->whereIn('c.codigo', ConceptosPlame::CON_DEFINICION)->whereNull('p.concepto_definicion_id'))
                    ->orWhere(fn ($q) => $q->whereNotIn('c.codigo', ConceptosPlame::CON_DEFINICION)->where(fn ($q) => $q->whereNull('c.codigo_plame')->orWhere('c.codigo_plame', '')));
            })
            ->pluck('c.nombre');
        $calculados = DB::table('boleta_conceptos as bc')
            ->join('boletas as b', 'b.id', '=', 'bc.boleta_id')
            ->join('conceptos_remuneracion as c', 'c.id', '=', 'bc.concepto_id')
            ->where('b.ciclo_id', $ciclo->id)
            ->where('b.es_version_vigente', true)
            ->whereIn('b.colaborador_id', $ids)
            ->whereIn('bc.tipo', ['ingreso', 'egreso'])
            ->where('bc.monto', '>', 0)
            ->where(fn ($q) => $q->whereNull('bc.codigo_plame_snapshot')->orWhere('bc.codigo_plame_snapshot', ''))
            ->pluck('c.nombre');
        $conceptos = $manuales->merge($calculados)->unique()->values();

        return [
            'clave' => 'plame',
            'estado' => $conceptos->isNotEmpty() ? 'aviso' : 'ok',
            'titulo' => $conceptos->isNotEmpty() ? $conceptos->count().' concepto(s) sin código PLAME' : 'Conceptos con código PLAME',
            'detalle' => $conceptos->isNotEmpty()
                ? $conceptos->take(4)->join(', ').'. Se calculan, pero el PLAME (.rem) no se podrá generar hasta asignarles su código de la Tabla 22.'
                : 'Todos los conceptos del ciclo tienen su código de la Tabla 22.',
            'accion' => $conceptos->isNotEmpty() ? 'conceptos' : null,
            'colaboradores' => [],
        ];
    }

    public static function textoQuinta(int $mes): string
    {
        [$divisor, $resta] = CalcularBoletaColaborador::divisorQuinta($mes);
        if ($mes === 12) {
            return 'Diciembre es el ajuste final: impuesto anual proyectado menos lo retenido de enero a noviembre.';
        }

        return $resta
            ? "Este mes: (impuesto anual proyectado − lo ya retenido en el año) / {$divisor}."
            : "Este mes: impuesto anual proyectado / {$divisor}.";
    }

    /** @return array<string, mixed> */
    private function parametros(Empresa $empresa, string $regimen, string $fechaCorte): array
    {
        try {
            return ParametrosVigentesResolver::paraRegimen($empresa, $regimen, $fechaCorte);
        } catch (Throwable) {
            return [];
        }
    }
}
