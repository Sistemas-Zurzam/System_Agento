<?php

namespace App\Modules\Nominas\Application\ResumenCiclo;

use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Nominas\Application\RevisionLegal\RevisionLegalPlanilla;
use App\Modules\Nominas\Models\CicloRemunerativo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Datos del Resumen del ciclo (pestaña por defecto de Remuneraciones, Figma
 * sección 20 "Resumen · Dashboard"). Solo lee boletas vigentes del ciclo y de
 * los ciclos anteriores de la misma empresa.
 *
 * Separa lo que el MVP mezclaba en "Aportaciones del empleador":
 *   - Aporte del empleador: EsSalud (o SIS), se paga con el PLAME.
 *   - Provisiones: CTS, gratificación, bonificación extraordinaria y vacaciones
 *     (referenciales, se pagan en su fecha).
 * Y en los descuentos separa las retenciones legales (AFP, ONP, renta) de los
 * demás descuentos (tardanzas, adelantos, etc.).
 */
class ResumenCicloRemunerativo
{
    public const APORTE_EMPLEADOR = ['ESSALUD', 'SIS_APORTACION'];

    public const PROVISIONES = ['CTS_PROVISION', 'GRATIFICACION_LEGAL', 'BONIFICACION_EXTRAORDINARIA', 'VACACIONES_PROVISION'];

    public const RETENCIONES = [
        'AFP' => ['AFP_APORTE_OBLIGATORIO', 'AFP_PRIMA_SEGURO', 'AFP_COMISION'],
        'ONP' => ['ONP'],
        'Renta de 5ta' => ['RENTA_5TA'],
        'Renta de 4ta' => ['RETENCION_RENTA_4TA'],
    ];

    public function __construct(private readonly RevisionLegalPlanilla $revisionLegal) {}

    public function paraCiclo(Empresa $empresa, CicloRemunerativo $ciclo): array
    {
        $anteriores = CicloRemunerativo::where('empresa_id', $empresa->id)
            ->where('id', '!=', $ciclo->id)
            ->whereDate('fecha_inicio', '<', $ciclo->fecha_inicio->toDateString())
            ->orderByDesc('fecha_inicio')
            ->limit(5)
            ->get()
            ->sortBy('fecha_inicio')
            ->values();

        $ids = $anteriores->pluck('id')->push($ciclo->id)->all();
        $porCodigo = $this->montosPorCicloYCodigo($ids);
        $totales = $this->totalesPorCiclo($ids);

        $actual = $this->kpis($totales->get($ciclo->id), $porCodigo->get($ciclo->id, collect()));
        $previo = $anteriores->last();
        $anterior = $previo ? $this->kpis($totales->get($previo->id), $porCodigo->get($previo->id, collect())) : null;

        $estados = DB::table('boletas')->where('ciclo_id', $ciclo->id)->where('es_version_vigente', true)
            ->selectRaw('estado, count(*) as total')->groupBy('estado')->pluck('total', 'estado')->map(fn ($v) => (int) $v)->all();
        $totalBoletas = array_sum($estados);
        $asistenciaProcesada = DB::table('boletas')->where('ciclo_id', $ciclo->id)->where('es_version_vigente', true)
            ->where('asistencia_procesada', true)->exists();

        $revision = $this->revisionLegal->paraCiclo($empresa, $ciclo);

        return [
            'ciclo' => [
                'id' => $ciclo->id, 'nombre' => $ciclo->nombre, 'estado' => $ciclo->estado,
                'fecha_inicio' => $ciclo->fecha_inicio->toDateString(), 'fecha_fin' => $ciclo->fecha_fin->toDateString(),
                'fecha_pago' => $ciclo->fecha_pago?->toDateString(), 'empresa' => $empresa->nombre_comercial,
            ],
            'avance' => $this->avance($ciclo, $estados, $totalBoletas, $asistenciaProcesada),
            'kpis' => $actual,
            'kpis_anterior' => $anterior,
            'ciclo_anterior' => $previo?->nombre,
            'composicion' => $this->composicion($actual),
            'retenciones' => collect(self::RETENCIONES)->map(fn ($codigos, $nombre) => ['nombre' => $nombre, 'monto' => round((float) $porCodigo->get($ciclo->id, collect())->only($codigos)->sum(), 2)])
                ->values()->filter(fn ($r) => $r['monto'] > 0)->values()->all(),
            'tendencia' => $anteriores->push($ciclo)->map(fn (CicloRemunerativo $c) => [
                'ciclo_id' => $c->id, 'nombre' => $c->nombre, 'mes' => $c->fecha_inicio->locale('es')->isoFormat('MMM YY'),
                'costo_laboral' => $this->kpis($totales->get($c->id), $porCodigo->get($c->id, collect()))['costo_laboral'],
                'actual' => $c->id === $ciclo->id,
            ])->values()->all(),
            'por_area' => $this->porArea($ciclo),
            'pendientes' => $this->pendientes($ciclo, $estados, $totalBoletas, $revision),
            'vencimientos' => $this->vencimientos($ciclo),
        ];
    }

    /** @return Collection<int, Collection<string, float>> */
    private function montosPorCicloYCodigo(array $cicloIds): Collection
    {
        return DB::table('boleta_conceptos as bc')
            ->join('boletas as b', 'b.id', '=', 'bc.boleta_id')
            ->join('conceptos_remuneracion as c', 'c.id', '=', 'bc.concepto_id')
            ->whereIn('b.ciclo_id', $cicloIds)->where('b.es_version_vigente', true)
            ->groupBy('b.ciclo_id', 'c.codigo')
            ->selectRaw('b.ciclo_id, c.codigo, sum(bc.monto) as monto')
            ->get()
            ->groupBy('ciclo_id')
            ->map(fn ($filas) => $filas->mapWithKeys(fn ($f) => [$f->codigo => (float) $f->monto]));
    }

    private function totalesPorCiclo(array $cicloIds): Collection
    {
        return DB::table('boletas')->whereIn('ciclo_id', $cicloIds)->where('es_version_vigente', true)
            ->groupBy('ciclo_id')
            ->selectRaw('ciclo_id, count(*) as colaboradores, sum(total_ingresos) as ingresos, sum(total_egresos) as egresos, sum(neto_a_pagar) as neto')
            ->get()->keyBy('ciclo_id');
    }

    private function kpis(?object $t, Collection $porCodigo): array
    {
        $ingresos = round((float) ($t->ingresos ?? 0), 2);
        $aporte = round((float) $porCodigo->only(self::APORTE_EMPLEADOR)->sum(), 2);
        $provisiones = round((float) $porCodigo->only(self::PROVISIONES)->sum(), 2);
        $retenciones = round((float) $porCodigo->only(array_merge(...array_values(self::RETENCIONES)))->sum(), 2);

        return [
            'colaboradores' => (int) ($t->colaboradores ?? 0),
            'costo_laboral' => round($ingresos + $aporte + $provisiones, 2),
            'ingresos_brutos' => $ingresos,
            'neto' => round((float) ($t->neto ?? 0), 2),
            'retenciones' => $retenciones,
            'otros_descuentos' => round(max(0, (float) ($t->egresos ?? 0) - $retenciones), 2),
            'aporte_empleador' => $aporte,
            'provisiones' => $provisiones,
        ];
    }

    private function composicion(array $k): array
    {
        $partes = [
            ['clave' => 'neto', 'nombre' => 'Neto a los colaboradores', 'monto' => $k['neto']],
            ['clave' => 'retenciones', 'nombre' => 'Retenciones (AFP, ONP, renta)', 'monto' => $k['retenciones']],
            ['clave' => 'otros_descuentos', 'nombre' => 'Otros descuentos', 'monto' => $k['otros_descuentos']],
            ['clave' => 'aporte_empleador', 'nombre' => 'EsSalud del empleador', 'monto' => $k['aporte_empleador']],
            ['clave' => 'provisiones', 'nombre' => 'Provisiones (CTS, gratificación, vacaciones)', 'monto' => $k['provisiones']],
        ];
        $total = max(0.01, array_sum(array_column($partes, 'monto')));

        return array_map(fn ($p) => [...$p, 'porcentaje' => round($p['monto'] / $total * 100, 1)], array_values(array_filter($partes, fn ($p) => $p['monto'] > 0)));
    }

    private function avance(CicloRemunerativo $ciclo, array $estados, int $total, bool $asistencia): array
    {
        $aprobadas = ($estados['aprobada'] ?? 0) + ($estados['pagada'] ?? 0);
        $cerrado = in_array($ciclo->estado, ['cerrado', 'pagado'], true);
        $pasos = [
            ['clave' => 'asistencia', 'nombre' => 'Asistencia recibida', 'hecho' => $asistencia, 'detalle' => $asistencia ? 'Período procesado' : 'Pendiente en Asistencias'],
            ['clave' => 'calculado', 'nombre' => 'Calculado', 'hecho' => $total > 0, 'detalle' => $total > 0 ? "{$total} boletas" : 'Sin calcular'],
            ['clave' => 'aprobado', 'nombre' => 'Aprobado', 'hecho' => $total > 0 && $aprobadas === $total, 'detalle' => "{$aprobadas} de {$total}"],
            ['clave' => 'cerrado', 'nombre' => 'Cerrado', 'hecho' => $cerrado, 'detalle' => $cerrado ? 'Período cerrado' : 'Abierto'],
            ['clave' => 'pagado', 'nombre' => 'Pagado', 'hecho' => $ciclo->estado === 'pagado', 'detalle' => $ciclo->fecha_pago ? 'Pago '.$ciclo->fecha_pago->format('d/m') : '—'],
        ];
        $actual = collect($pasos)->search(fn ($p) => ! $p['hecho']);

        return array_map(fn ($p, $i) => [...$p, 'estado' => $p['hecho'] ? 'hecho' : ($i === $actual ? 'actual' : 'pendiente')], $pasos, array_keys($pasos));
    }

    private function porArea(CicloRemunerativo $ciclo): array
    {
        return DB::table('boletas as b')
            ->join('colaboradores as col', 'col.id', '=', 'b.colaborador_id')
            ->leftJoin('areas as a', 'a.id', '=', 'col.area_id')
            ->where('b.ciclo_id', $ciclo->id)->where('b.es_version_vigente', true)
            ->groupBy('a.nombre')
            ->selectRaw("coalesce(a.nombre, 'Sin área') as area, count(*) as colaboradores, sum(b.total_ingresos + b.total_aportaciones) as costo")
            ->orderByDesc('costo')
            ->limit(6)
            ->get()
            ->map(fn ($f) => ['area' => $f->area, 'colaboradores' => (int) $f->colaboradores, 'costo' => round((float) $f->costo, 2)])
            ->all();
    }

    private function pendientes(CicloRemunerativo $ciclo, array $estados, int $total, array $revision): array
    {
        $p = [];
        if ($revision['por_resolver'] > 0) {
            $p[] = ['clave' => 'revision_legal', 'titulo' => "{$revision['por_resolver']} revisión(es) legal(es) por resolver", 'detalle' => collect($revision['revisiones'])->whereIn('estado', ['aviso', 'error'])->pluck('titulo')->join(' · '), 'accion' => 'Ver revisión', 'tab' => 'planilla', 'tono' => 'aviso'];
        }
        if ($total === 0) {
            $p[] = ['clave' => 'calcular', 'titulo' => 'La planilla aún no se calcula', 'detalle' => 'Calcula cuando la asistencia del período esté recibida.', 'accion' => 'Ir a Planilla', 'tab' => 'planilla', 'tono' => 'info'];
        }
        if (($estados['calculada'] ?? 0) > 0) {
            $p[] = ['clave' => 'aprobar', 'titulo' => "{$estados['calculada']} boleta(s) por aprobar", 'detalle' => 'Revisa y aprueba para poder cerrar el período.', 'accion' => 'Aprobar', 'tab' => 'planilla', 'tono' => 'info'];
        }
        if ($total > 0 && ! in_array($ciclo->estado, ['cerrado', 'pagado'], true) && ($estados['calculada'] ?? 0) === 0) {
            $p[] = ['clave' => 'cerrar', 'titulo' => 'Listo para cerrar el período', 'detalle' => 'Todas las boletas están aprobadas.', 'accion' => 'Ir a Planilla', 'tab' => 'planilla', 'tono' => 'info'];
        }
        if ($ciclo->estado === 'cerrado') {
            $p[] = ['clave' => 'pagar', 'titulo' => 'Pago pendiente', 'detalle' => 'Genera el archivo del banco y marca el ciclo como pagado.', 'accion' => 'Ir a Planilla', 'tab' => 'planilla', 'tono' => 'info'];
        }

        return $p;
    }

    private function vencimientos(CicloRemunerativo $ciclo): array
    {
        $fin = $ciclo->fecha_fin->copy();
        $siguiente = $fin->copy()->addMonthNoOverflow()->startOfMonth();
        $v = [];
        if ($ciclo->fecha_pago) {
            $v[] = ['nombre' => 'Entrega de boletas', 'fecha' => $this->sumarDiasHabiles($ciclo->fecha_pago->copy(), 3)->toDateString(), 'detalle' => 'Hasta el tercer día hábil después del pago (DS 001-98-TR).'];
        }
        $v[] = ['nombre' => 'AFPnet', 'fecha' => $this->sumarDiasHabiles($siguiente->copy()->subDay(), 5)->toDateString(), 'detalle' => 'Pago de aportes a la AFP: primeros 5 días hábiles del mes siguiente.'];
        $v[] = ['nombre' => 'PLAME (EsSalud, ONP, renta)', 'fecha' => null, 'detalle' => 'Según el cronograma SUNAT de '.$siguiente->locale('es')->isoFormat('MMMM YYYY').', por el último dígito del RUC.'];
        if ($fin->month === 12) {
            $v[] = ['nombre' => 'Gratificación de diciembre', 'fecha' => $fin->copy()->setDay(15)->toDateString(), 'detalle' => 'Se paga hasta el 15/12 (Ley 27735).'];
        } elseif ($fin->month === 7) {
            $v[] = ['nombre' => 'Gratificación de julio', 'fecha' => $fin->copy()->setDay(15)->toDateString(), 'detalle' => 'Se paga hasta el 15/07 (Ley 27735).'];
        }
        if (in_array($fin->month, [4, 5, 10, 11], true)) {
            $mesCts = $fin->month <= 5 ? 5 : 11;
            $v[] = ['nombre' => 'Depósito de CTS', 'fecha' => Carbon::create($fin->year, $mesCts, 15)->toDateString(), 'detalle' => 'Hasta el 15 de '.($mesCts === 5 ? 'mayo' : 'noviembre').' (DS 001-97-TR).'];
        }

        return collect($v)->sortBy(fn ($x) => $x['fecha'] ?? '9999')->values()->all();
    }

    private function sumarDiasHabiles(Carbon $desde, int $dias): Carbon
    {
        $fecha = $desde->copy();
        while ($dias > 0) {
            $fecha->addDay();
            if (! $fecha->isWeekend()) {
                $dias--;
            }
        }

        return $fecha;
    }
}
