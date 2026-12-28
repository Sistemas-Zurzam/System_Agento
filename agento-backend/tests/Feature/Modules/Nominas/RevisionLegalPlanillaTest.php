<?php

namespace Tests\Feature\Modules\Nominas;

use App\Models\User;
use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Configuracion\Services\ParametroLaboralService;
use App\Modules\Nominas\Models\CicloRemunerativo;
use App\Modules\Configuracion\Models\Afp;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\CreaColaboradorDePrueba;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class RevisionLegalPlanillaTest extends TestCase
{
    use RefreshDatabase, CreaColaboradorDePrueba;

    public function test_revision_legal_avisa_sueldo_bajo_la_rmv_y_afp_sin_cuspp(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20'));
        $this->seed(DatabaseSeeder::class);
        $empresa = Empresa::firstOrFail();
        app(ParametroLaboralService::class)->inicializarValoresPorDefecto($empresa);
        $ciclo = CicloRemunerativo::create(['empresa_id' => $empresa->id, 'nombre' => 'Diciembre', 'fecha_inicio' => '2026-12-01', 'fecha_fin' => '2026-12-31',
            'fecha_corte_asistencia' => '2026-12-27', 'fecha_pago' => '2026-12-31', 'estado' => 'abierto']);

        $bajo = $this->crearColaborador($empresa, ['nombres' => 'Lucía', 'apellidos' => 'Mendoza']);
        $bajo->remuneraciones()->update(['salario' => 1130]);
        $afpId = Afp::query()->value('id');
        if ($afpId) {
            $sinCuspp = $this->crearColaborador($empresa, ['nombres' => 'Sofía', 'apellidos' => 'Castillo', 'sistema_previsional' => 'prima', 'afp_id' => $afpId, 'tipo_comision' => 'flujo', 'cuspp' => null]);
            $sinCuspp->remuneraciones()->update(['salario' => 3000]);
        }

        $usuario = User::where('username', 'test.user')->firstOrFail();
        $this->withHeaders(['Authorization' => 'Bearer '.JWTAuth::fromUser($usuario)]);
        $r = $this->getJson("/api/ciclos-remunerativos/{$ciclo->id}/revision-legal")->assertOk();

        $this->assertEquals(1230, $r->json('parametros.rmv'));
        $this->assertEquals(123, $r->json('parametros.asignacion_familiar'));
        $revisiones = collect($r->json('revisiones'))->keyBy('clave');
        $this->assertSame('aviso', $revisiones['sueldo_bajo_rmv']['estado']);
        $this->assertContains('Lucía Mendoza', collect($revisiones['sueldo_bajo_rmv']['colaboradores'])->pluck('nombre')->all());
        if ($afpId) {
            $this->assertSame('aviso', $revisiones['cuspp']['estado']);
        }
        $this->assertStringContainsString('ajuste final', $revisiones['renta_5ta']['detalle']);
        $this->assertGreaterThanOrEqual(1, $r->json('por_resolver'));
    }
}
