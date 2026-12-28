<?php

namespace App\Modules\Nominas\Application\CiclosPorEmpresa;

use App\Models\User;
use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Nominas\Models\CicloRemunerativo;
use App\Modules\Nominas\Services\CicloRemunerativoService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Ciclos › Por empresa (Figma sección 20). Pedido del stakeholder: generar el
 * ciclo remunerativo por empresa. Para un mes muestra cada empresa autorizada
 * del usuario con su ciclo (o la falta de él) y permite crear en un solo paso
 * un ciclo por empresa con las mismas fechas.
 *
 * La creación es todo o nada: si alguna empresa no se puede (sin acceso, ya
 * tiene un ciclo que se cruza con esas fechas) no se crea ninguno y se dice
 * cuál falló, para que el usuario no termine con la mitad de las empresas.
 */
class CiclosPorEmpresa
{
    /** Estados en los que un ciclo ya terminó su trabajo. */
    public const ESTADOS_TERMINADOS = ['pagado', 'cerrado'];

    private const MESES = [1 => 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];

    public function __construct(private readonly CicloRemunerativoService $ciclos) {}

    /**
     * @param  list<int>  $empresaIds  ya autorizados por el controller
     */
    public function delPeriodo(array $empresaIds, string $periodo): array
    {
        $inicio = Carbon::createFromFormat('Y-m-d', $periodo.'-01')->startOfDay();
        $fin = $inicio->copy()->endOfMonth();

        $empresas = Empresa::whereIn('id', $empresaIds)->orderBy('nombre_comercial')->get(['id', 'nombre_comercial', 'razon_social', 'ruc']);

        $colaboradores = DB::table('colaboradores')
            ->whereIn('empresa_id', $empresaIds)
            ->where('activo', true)
            ->whereNull('deleted_at')
            ->selectRaw('empresa_id, COUNT(*) as total')
            ->groupBy('empresa_id')
            ->pluck('total', 'empresa_id');

        $ciclosDelMes = CicloRemunerativo::whereIn('empresa_id', $empresaIds)
            ->where('fecha_inicio', '<=', $fin->toDateString())
            ->where('fecha_fin', '>=', $inicio->toDateString())
            ->orderBy('fecha_inicio')
            ->get()
            ->groupBy('empresa_id');

        $idsCiclos = $ciclosDelMes->flatten()->pluck('id')->all();
        $boletas = DB::table('boletas')
            ->whereIn('ciclo_id', $idsCiclos ?: [0])
            ->where('es_version_vigente', true)
            ->selectRaw("ciclo_id, COUNT(*) as total, SUM(CASE WHEN estado IN ('aprobada','pagada') THEN 1 ELSE 0 END) as aprobadas, SUM(neto_a_pagar) as neto")
            ->groupBy('ciclo_id')
            ->get()
            ->keyBy('ciclo_id');

        $anterioresPendientes = CicloRemunerativo::whereIn('empresa_id', $empresaIds)
            ->where('fecha_fin', '<', $inicio->toDateString())
            ->whereNotIn('estado', self::ESTADOS_TERMINADOS)
            ->orderBy('fecha_inicio')
            ->get(['id', 'empresa_id', 'nombre', 'estado'])
            ->groupBy('empresa_id');

        $filas = $empresas->map(function (Empresa $empresa) use ($colaboradores, $ciclosDelMes, $boletas, $anterioresPendientes) {
            $ciclo = $ciclosDelMes->get($empresa->id)?->first();
            $b = $ciclo ? $boletas->get($ciclo->id) : null;
            $total = (int) ($b->total ?? 0);
            $aprobadas = (int) ($b->aprobadas ?? 0);
            $pendiente = $anterioresPendientes->get($empresa->id)?->first();

            return [
                'empresa' => [
                    'id' => $empresa->id,
                    'nombre' => $empresa->nombre_comercial,
                    'razon_social' => $empresa->razon_social,
                    'ruc' => $empresa->ruc,
                ],
                'colaboradores_activos' => (int) ($colaboradores[$empresa->id] ?? 0),
                'ciclo' => $ciclo ? [
                    'id' => $ciclo->id,
                    'nombre' => $ciclo->nombre,
                    'estado' => $ciclo->estado,
                    'fecha_inicio' => $ciclo->fecha_inicio->toDateString(),
                    'fecha_fin' => $ciclo->fecha_fin->toDateString(),
                    'fecha_corte_asistencia' => $ciclo->fecha_corte_asistencia?->toDateString(),
                    'fecha_pago' => $ciclo->fecha_pago?->toDateString(),
                    'boletas' => $total,
                    'boletas_aprobadas' => $aprobadas,
                    'avance' => $this->avance($ciclo->estado, $total, $aprobadas),
                    'neto' => round((float) ($b->neto ?? 0), 2),
                ] : null,
                'ciclo_anterior_pendiente' => $pendiente ? [
                    'id' => $pendiente->id,
                    'nombre' => $pendiente->nombre,
                    'estado' => $pendiente->estado,
                ] : null,
            ];
        })->values();

        return [
            'periodo' => $inicio->format('Y-m'),
            'nombre_sugerido' => 'Planilla '.self::MESES[(int) $inicio->month].' '.$inicio->year,
            'fechas_sugeridas' => [
                'fecha_inicio' => $inicio->toDateString(),
                'fecha_fin' => $fin->toDateString(),
                'fecha_corte_asistencia' => $fin->toDateString(),
                'fecha_pago' => $fin->toDateString(),
            ],
            'totales' => [
                'empresas' => $filas->count(),
                'con_ciclo' => $filas->whereNotNull('ciclo')->count(),
                'sin_ciclo' => $filas->whereNull('ciclo')->count(),
                'pagados' => $filas->filter(fn ($f) => ($f['ciclo']['estado'] ?? null) === 'pagado')->count(),
                'neto' => round($filas->sum(fn ($f) => $f['ciclo']['neto'] ?? 0), 2),
            ],
            'empresas' => $filas,
        ];
    }

    /**
     * Crea un ciclo por empresa con las mismas fechas. Todo o nada.
     *
     * @param  list<int>  $empresaIds
     * @return list<CicloRemunerativo>
     */
    public function generar(User $usuario, array $empresaIds, array $datos): array
    {
        $empresas = Empresa::whereIn('id', $empresaIds)->get()->keyBy('id');

        $errores = [];
        foreach ($empresaIds as $id) {
            $empresa = $empresas->get($id);
            if (! $empresa || ! $usuario->tieneAccesoA($empresa)) {
                $errores[] = "No tienes acceso a la empresa #{$id}.";

                continue;
            }
            $cruce = CicloRemunerativo::where('empresa_id', $id)
                ->where('fecha_inicio', '<=', $datos['fecha_fin'])
                ->where('fecha_fin', '>=', $datos['fecha_inicio'])
                ->first(['id', 'nombre']);
            if ($cruce) {
                $errores[] = "{$empresa->nombre_comercial} ya tiene el ciclo \"{$cruce->nombre}\" en esas fechas.";
            }
        }

        if ($errores) {
            throw ValidationException::withMessages(['empresa_ids' => $errores]);
        }

        return DB::transaction(fn () => collect($empresaIds)
            ->map(fn ($id) => $this->ciclos->crear($empresas->get($id), $datos, $usuario->id))
            ->all());
    }

    private function avance(string $estado, int $boletas, int $aprobadas): string
    {
        return match (true) {
            in_array($estado, self::ESTADOS_TERMINADOS, true) => 'pagado',
            $boletas === 0 => 'por_calcular',
            $aprobadas < $boletas => 'por_aprobar',
            default => 'por_pagar',
        };
    }
}
