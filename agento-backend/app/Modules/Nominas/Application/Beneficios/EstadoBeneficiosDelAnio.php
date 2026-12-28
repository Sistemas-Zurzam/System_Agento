<?php

namespace App\Modules\Nominas\Application\Beneficios;

use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Nominas\Services\BeneficioSocialService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Beneficios (Figma sección 20, "Beneficios · Gratificación de diciembre").
 * Para cada beneficio del año da un solo estado legible (sin calcular,
 * calculada, pagada, depositada, parcial) y su vencimiento, dice cuál es el
 * más próximo a vencer (con el que abre la pestaña) y explica el régimen de
 * la empresa, que es lo que define cuánto corresponde.
 */
class EstadoBeneficiosDelAnio
{
    public const TIPOS = ['cts_mayo', 'gratificacion_julio', 'cts_noviembre', 'gratificacion_diciembre'];

    private const NOMBRES = [
        'cts_mayo' => 'CTS de mayo',
        'gratificacion_julio' => 'Gratificación de julio',
        'cts_noviembre' => 'CTS de noviembre',
        'gratificacion_diciembre' => 'Gratificación de diciembre',
    ];

    public function paraEmpresa(Empresa $empresa, int $anio, ?Carbon $hoy = null): array
    {
        $hoy ??= Carbon::today();

        $vigentes = DB::table('beneficios_sociales')
            ->where('empresa_id', $empresa->id)
            ->where('anio', $anio)
            ->where('es_version_vigente', true)
            ->get(['id', 'tipo', 'estado', 'total_neto', 'total_colaboradores', 'calculado_at'])
            ->keyBy('tipo');

        $depositos = DB::table('beneficio_social_depositos as d')
            ->join('beneficio_social_detalles as det', 'det.id', '=', 'd.beneficio_social_detalle_id')
            ->whereIn('det.beneficio_social_id', $vigentes->pluck('id')->all() ?: [0])
            ->selectRaw('det.beneficio_social_id as id, SUM(d.importe) as total, MAX(d.fecha_deposito) as ultima')
            ->groupBy('det.beneficio_social_id')
            ->get()
            ->keyBy('id');

        $beneficios = collect(self::TIPOS)->map(function (string $tipo) use ($anio, $vigentes, $depositos, $hoy) {
            $r = BeneficioSocialService::rango($tipo, $anio);
            $b = $vigentes->get($tipo);
            $estado = 'sin_calcular';
            $fecha = null;
            if ($b) {
                $estado = $b->estado === 'pagado' ? 'pagado' : 'calculado';
                if (str_starts_with($tipo, 'cts_')) {
                    $dep = $depositos->get($b->id);
                    $depositado = (float) ($dep->total ?? 0);
                    if ($depositado > 0) {
                        $estado = round($depositado, 2) >= round((float) $b->total_neto, 2) ? 'depositado' : 'depositado_parcial';
                        $fecha = $dep->ultima;
                    }
                }
            }
            $vence = Carbon::parse($r['vence']);
            $terminado = in_array($estado, ['pagado', 'depositado'], true);

            return [
                'tipo' => $tipo,
                'nombre' => self::NOMBRES[$tipo],
                'anio' => $anio,
                'periodo' => ['inicio' => $r['inicio'], 'fin' => $r['fin']],
                'vence' => $vence->toDateString(),
                'dias_para_vencer' => (int) $hoy->diffInDays($vence, false),
                'vencido' => ! $terminado && $vence->lt($hoy),
                'estado' => $estado,
                'fecha_estado' => $fecha,
                'total' => $b ? round((float) $b->total_neto, 2) : null,
            ];
        })->sortBy('vence')->values();

        // El más próximo a vencer que no esté terminado; si todo el año está
        // al día, el último del año.
        $proximo = $beneficios->first(fn ($x) => ! in_array($x['estado'], ['pagado', 'depositado'], true) && $x['dias_para_vencer'] >= 0)
            ?? $beneficios->first(fn ($x) => $x['vencido'])
            ?? $beneficios->last();

        return [
            'anio' => $anio,
            'proximo' => $proximo['tipo'],
            'beneficios' => $beneficios->all(),
            'regimen' => $this->regimen($empresa),
        ];
    }

    private function regimen(Empresa $empresa): array
    {
        $regimen = $empresa->regimen_laboral ?: 'General';

        return match (true) {
            $regimen === 'Micro Empresa' && $empresa->inscrita_remype => [
                'nombre' => 'Microempresa (REMYPE)',
                'gratificacion' => 'No corresponde gratificación.',
                'cts' => 'No corresponde CTS.',
            ],
            $regimen === 'Pequeña Empresa' => [
                'nombre' => 'Pequeña empresa (REMYPE)',
                'gratificacion' => 'Media remuneración computable por semestre completo (50%), más la bonificación extraordinaria del 9% (Ley 30334).',
                'cts' => 'Media remuneración computable por año (15 remuneraciones diarias), en dos depósitos.',
            ],
            default => [
                'nombre' => $regimen === 'Micro Empresa' ? 'Microempresa sin inscripción REMYPE (régimen general)' : 'Régimen general',
                'gratificacion' => 'Una remuneración computable por semestre completo (sextos por mes trabajado), más la bonificación extraordinaria del 9% (Ley 30334).',
                'cts' => 'Media remuneración computable por semestre, más 1/6 de la gratificación (DS 001-97-TR).',
            ],
        };
    }
}
