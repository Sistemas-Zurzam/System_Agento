<?php

namespace Tests\Feature\Modules\Nominas;

use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Configuracion\Services\ParametroLaboralService;
use App\Modules\Nominas\Application\CalcularBoletaColaborador;
use App\Modules\Nominas\Models\BeneficioSocial;
use App\Modules\Nominas\Models\BeneficioSocialDetalle;
use App\Modules\Nominas\Models\Boleta;
use App\Modules\Nominas\Models\CicloRemunerativo;
use App\Modules\Nominas\Models\ConceptoRemuneracion;
use App\Modules\Personas\Models\Colaborador;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\CreaColaboradorDePrueba;
use Tests\TestCase;

/**
 * Retención mensual de 5ta según el Reglamento de la LIR, art. 40.
 *
 * Caso: sueldo 10,000 todo 2026, régimen general, UIT 5,500.
 * Renta bruta anual: 120,000 + gratificaciones 2 × (10,000 + 9%) = 141,800.
 * Renta neta: 141,800 − 38,500 = 103,300.
 * Impuesto: 27,500 × 8% + 75,800 × 14% = 12,812.
 * Retención pareja: 12,812 / 12 = 1,067.67 cada mes.
 */
class Renta5taRetencionMensualTest extends TestCase
{
    use RefreshDatabase, CreaColaboradorDePrueba;

    private const IMPUESTO_ANUAL = 12812.0;

    private Empresa $empresa;

    private Colaborador $colaborador;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-20'));
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::factory()->create(['regimen_laboral' => 'General']);
        app(ParametroLaboralService::class)->inicializarValoresPorDefecto($this->empresa);
        $this->colaborador = $this->crearColaborador($this->empresa, ['fecha_ingreso' => '2026-01-01', 'regimen_laboral' => 'General']);
    }

    private function parametros(): array
    {
        return [
            'uit' => 5500, 'deduccion_5ta_uit' => 7, 'tasa_gratificacion' => 1.0, 'tasa_bonificacion_extraordinaria' => 0.09,
            'tramos_renta_5ta' => [
                ['limite_inferior_uit' => 0, 'limite_superior_uit' => 5, 'tasa' => 0.08],
                ['limite_inferior_uit' => 5, 'limite_superior_uit' => 20, 'tasa' => 0.14],
                ['limite_inferior_uit' => 20, 'limite_superior_uit' => 35, 'tasa' => 0.17],
                ['limite_inferior_uit' => 35, 'limite_superior_uit' => 45, 'tasa' => 0.20],
                ['limite_inferior_uit' => 45, 'limite_superior_uit' => null, 'tasa' => 0.30],
            ],
        ];
    }

    private function ciclo(int $mes, string $estado = 'pagado'): CicloRemunerativo
    {
        $inicio = Carbon::create(2026, $mes, 1);

        return CicloRemunerativo::create(['empresa_id' => $this->empresa->id, 'nombre' => "M{$mes}", 'fecha_inicio' => $inicio->toDateString(),
            'fecha_fin' => $inicio->copy()->endOfMonth()->toDateString(), 'fecha_corte_asistencia' => $inicio->copy()->endOfMonth()->toDateString(),
            'fecha_pago' => $inicio->copy()->endOfMonth()->toDateString(), 'estado' => $estado]);
    }

    private function boletaEmitida(int $mes, float $gravado, float $quinta): void
    {
        $ciclo = $this->ciclo($mes);
        $b = Boleta::create(['empresa_id' => $this->empresa->id, 'ciclo_id' => $ciclo->id, 'colaborador_id' => $this->colaborador->id, 'regimen_laboral_snapshot' => 'General',
            'sueldo_basico_snapshot' => $gravado, 'dias_pagados' => 30, 'total_ingresos' => $gravado, 'total_egresos' => $quinta, 'total_aportaciones' => 0,
            'neto_a_pagar' => $gravado - $quinta, 'estado' => 'pagada', 'es_version_vigente' => true, 'snapshot_parametros_version' => 't',
            'snapshot_reglas_version' => 't', 'calculado_at' => Carbon::create(2026, $mes, 28)]);
        foreach ([['SUELDO_BASICO', 'ingreso', $gravado], ['RENTA_5TA', 'egreso', $quinta]] as [$codigo, $tipo, $monto]) {
            $b->conceptos()->create(['concepto_id' => ConceptoRemuneracion::where('codigo', $codigo)->firstOrFail()->id, 'tipo' => $tipo,
                'es_remunerativo_laboral' => $tipo === 'ingreso', 'afecta_renta_5ta' => $tipo === 'ingreso', 'monto' => $monto, 'formula_texto' => 'emitida']);
        }
    }

    private function gratificacionPagada(string $tipo, float $bruta): void
    {
        $beneficio = BeneficioSocial::create(['empresa_id' => $this->empresa->id, 'tipo' => $tipo, 'anio' => 2026, 'version' => 1, 'es_version_vigente' => true,
            'total_colaboradores' => 1, 'total_bruto' => $bruta, 'total_neto' => $bruta * 1.09, 'estado' => 'pagado', 'calculado_at' => '2026-07-10', 'pagado_at' => '2026-07-15']);
        BeneficioSocialDetalle::create(['beneficio_social_id' => $beneficio->id, 'colaborador_id' => $this->colaborador->id, 'sueldo_basico' => $bruta, 'meses' => 6,
            'bruta' => $bruta, 'bonificacion_extraordinaria' => round($bruta * 0.09, 2), 'neta' => round($bruta * 1.09, 2)]);
    }

    private function retencion(int $mes, int $cicloId): ?float
    {
        $fecha = Carbon::create(2026, $mes, 1)->endOfMonth()->toDateString();
        $linea = app(CalcularBoletaColaborador::class)->calcularRenta5ta($this->colaborador, 10000, $this->parametros(), $fecha, $cicloId);

        return $linea['monto'] ?? null;
    }

    public function test_divisores_del_reglamento_por_mes(): void
    {
        $esperado = [1 => [12, false], 2 => [12, false], 3 => [12, false], 4 => [9, true], 5 => [8, true], 6 => [8, true], 7 => [8, true],
            8 => [5, true], 9 => [4, true], 10 => [4, true], 11 => [4, true], 12 => [1, true]];
        foreach ($esperado as $mes => $par) {
            $this->assertSame($par, CalcularBoletaColaborador::divisorQuinta($mes), "Mes {$mes}");
        }
    }

    public function test_enero_divide_el_impuesto_anual_entre_doce_con_dos_gratificaciones_completas(): void
    {
        $ciclo = $this->ciclo(1, 'abierto');

        $this->assertEqualsWithDelta(round(self::IMPUESTO_ANUAL / 12, 2), $this->retencion(1, $ciclo->id), 0.01);
    }

    public function test_abril_resta_lo_retenido_de_enero_a_marzo_y_divide_entre_nueve(): void
    {
        foreach (range(1, 3) as $m) {
            $this->boletaEmitida($m, 10000, 1000); // se retuvo de menos: 3,000
        }
        $ciclo = $this->ciclo(4, 'abierto');

        $this->assertEqualsWithDelta(round((self::IMPUESTO_ANUAL - 3000) / 9, 2), $this->retencion(4, $ciclo->id), 0.01);
    }

    public function test_diciembre_es_el_ajuste_final_y_no_vuelve_a_retener_el_impuesto_de_todo_el_anio(): void
    {
        foreach (range(1, 11) as $m) {
            $this->boletaEmitida($m, 10000, 1067.67);
        }
        $this->gratificacionPagada('gratificacion_julio', 10000);
        $ciclo = $this->ciclo(12, 'abierto');

        $retenido = round(1067.67 * 11, 2);
        $this->assertEqualsWithDelta(round(self::IMPUESTO_ANUAL - $retenido, 2), $this->retencion(12, $ciclo->id), 0.02);
        $this->assertLessThan(1100, $this->retencion(12, $ciclo->id));
    }

    public function test_si_ya_se_retuvo_todo_el_impuesto_no_retiene_mas(): void
    {
        foreach (range(1, 11) as $m) {
            $this->boletaEmitida($m, 10000, 1200);
        }
        $ciclo = $this->ciclo(12, 'abierto');

        $this->assertNull($this->retencion(12, $ciclo->id));
    }

    public function test_la_gratificacion_pagada_se_toma_por_su_importe_real_y_no_se_vuelve_a_proyectar(): void
    {
        foreach (range(1, 7) as $m) {
            $this->boletaEmitida($m, 10000, 0);
        }
        // Julio se pagó con un sueldo menor (8,000): 8,000 + 720 en vez de 10,900.
        $this->gratificacionPagada('gratificacion_julio', 8000);
        $ciclo = $this->ciclo(8, 'abierto');

        $bruta = 70000 + 8720 + 10000 * 5 + 10900; // 139,620
        $impuesto = 27500 * 0.08 + ($bruta - 38500 - 27500) * 0.14;
        $this->assertEqualsWithDelta(round($impuesto / 5, 2), $this->retencion(8, $ciclo->id), 0.01);
    }

    public function test_avisa_sueldo_por_debajo_de_la_rmv_vigente_solo_a_trabajadores_en_planilla(): void
    {
        $aviso = CalcularBoletaColaborador::avisoSueldoBajoRmv($this->colaborador, 1130, 1230);
        $this->assertNotNull($aviso);
        $this->assertStringContainsString('1,230.00', $aviso);

        $this->assertNull(CalcularBoletaColaborador::avisoSueldoBajoRmv($this->colaborador, 1230, 1230));
        $this->colaborador->tipo_trabajador = 'practicante';
        $this->assertNull(CalcularBoletaColaborador::avisoSueldoBajoRmv($this->colaborador, 900, 1230));
    }

    public function test_los_valores_por_defecto_crean_la_rmv_de_1230_desde_octubre_2026(): void
    {
        $this->assertSame(['2026-01-01' => 1130, '2026-10-01' => 1230], ParametroLaboralService::tramosRmvDesde('2026-01-01'));
        $this->assertSame(['2027-01-01' => 1230], ParametroLaboralService::tramosRmvDesde('2027-01-01'));

        $parametrosSetiembre = \App\Modules\Nominas\Support\ParametrosVigentesResolver::paraRegimen($this->empresa, 'General', '2026-09-30');
        $parametrosOctubre = \App\Modules\Nominas\Support\ParametrosVigentesResolver::paraRegimen($this->empresa, 'General', '2026-10-31');
        $this->assertEquals(1130, $parametrosSetiembre['rmv']);
        $this->assertEquals(1230, $parametrosOctubre['rmv']);
        $this->assertEquals(123.0, $parametrosOctubre['asignacion_familiar_monto']);
    }
}
