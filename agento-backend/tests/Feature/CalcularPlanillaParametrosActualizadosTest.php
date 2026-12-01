<?php

namespace Tests\Feature;

use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Configuracion\Models\ParametroLaboralDefinicion;
use App\Modules\Configuracion\Models\ParametroLaboralValor;
use App\Modules\Configuracion\Services\ParametroLaboralService;
use App\Modules\Nominas\Jobs\CalcularPlanillaJob;
use App\Modules\Nominas\Models\CicloRemunerativo;
use App\Modules\Nominas\Services\BoletaService;
use App\Modules\Nominas\Support\ParametrosVigentesResolver;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class CalcularPlanillaParametrosActualizadosTest extends TestCase
{
    use RefreshDatabase;

    public function test_un_nuevo_job_toma_el_sis_editado_aunque_el_worker_tenga_el_valor_anterior_en_cache(): void
    {
        $this->seed(DatabaseSeeder::class);
        $empresa = Empresa::factory()->create(['regimen_laboral' => 'Micro Empresa']);
        app(ParametroLaboralService::class)->inicializarValoresPorDefecto($empresa);
        $definicionId = ParametroLaboralDefinicion::where('clave', 'sis_monto_fijo')->value('id');
        $ciclo = CicloRemunerativo::create([
            'empresa_id' => $empresa->id,
            'nombre' => 'Noviembre 2026',
            'periodicidad' => 'mensual',
            'fecha_inicio' => '2026-11-01',
            'fecha_fin' => '2026-11-30',
            'fecha_corte_asistencia' => '2026-11-27',
            'fecha_pago' => '2026-11-30',
            'estado' => 'calculado',
        ]);

        ParametrosVigentesResolver::limpiarCache();
        $this->assertSame(15.0, ParametrosVigentesResolver::paraRegimen($empresa, 'Micro Empresa', '2026-11-27')['sis_monto_fijo']);

        ParametroLaboralValor::create([
            'empresa_id' => $empresa->id,
            'definicion_id' => $definicionId,
            'regimen_laboral' => 'Micro Empresa',
            'vigencia_desde' => '2026-08-31',
            'valor' => 20,
        ]);
        ParametrosVigentesResolver::limpiarCache();
        $this->assertSame(20.0, ParametrosVigentesResolver::paraRegimen($empresa, 'Micro Empresa', '2026-11-27')['sis_monto_fijo']);

        ParametroLaboralValor::create([
            'empresa_id' => $empresa->id,
            'definicion_id' => $definicionId,
            'regimen_laboral' => 'Micro Empresa',
            'vigencia_desde' => '2026-08-31',
            'valor' => 15,
        ]);

        $boletas = Mockery::mock(BoletaService::class);
        $boletas->shouldReceive('calcularPlanilla')->once()->andReturnUsing(function () use ($empresa) {
            $this->assertSame(15.0, ParametrosVigentesResolver::paraRegimen($empresa, 'Micro Empresa', '2026-11-27')['sis_monto_fijo']);

            return ['procesadas' => 0, 'omitidas' => []];
        });

        (new CalcularPlanillaJob($empresa->id, $ciclo->id, 1, null))->handle($boletas);
        $this->assertSame('completado', $ciclo->fresh()->calculo_estado);
    }
}
