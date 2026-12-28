<?php

namespace Tests\Feature\Modules\Nominas;

use App\Modules\Configuracion\Models\Permission;
use App\Modules\Configuracion\Models\Role;
use App\Models\User;
use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Nominas\Models\CicloRemunerativo;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class CiclosPorEmpresaTest extends TestCase
{
    use RefreshDatabase;

    private function ciclo(Empresa $e, int $mes, string $estado): CicloRemunerativo
    {
        $i = Carbon::create(2026, $mes, 1);

        return CicloRemunerativo::create(['empresa_id' => $e->id, 'nombre' => "Planilla {$mes}", 'fecha_inicio' => $i->toDateString(), 'fecha_fin' => $i->copy()->endOfMonth()->toDateString(),
            'fecha_corte_asistencia' => $i->copy()->endOfMonth()->toDateString(), 'fecha_pago' => $i->copy()->endOfMonth()->toDateString(), 'estado' => $estado]);
    }

    private function datos(array $empresaIds, array $extra = []): array
    {
        return array_merge([
            'empresa_ids' => $empresaIds,
            'nombre' => 'Planilla Diciembre 2026',
            'fecha_inicio' => '2026-12-01',
            'fecha_fin' => '2026-12-31',
            'fecha_corte_asistencia' => '2026-12-25',
            'fecha_pago' => '2026-12-31',
        ], $extra);
    }

    public function test_lista_empresas_del_mes_y_genera_un_ciclo_por_empresa(): void
    {
        $this->seed(DatabaseSeeder::class);
        $a = Empresa::firstOrFail();
        $b = Empresa::create(['nombre_comercial' => 'Otra empresa', 'razon_social' => 'Otra SAC', 'ruc' => '20999999991', 'activa' => true]);
        $this->ciclo($a, 10, 'calculado');
        $this->ciclo($a, 12, 'abierto');

        $usuario = User::where('username', 'test.user')->firstOrFail();
        $this->withHeaders(['Authorization' => 'Bearer '.JWTAuth::fromUser($usuario)]);

        $r = $this->getJson('/api/ciclos-remunerativos-por-empresa?periodo=2026-12')->assertOk();
        $filaA = collect($r->json('empresas'))->firstWhere('empresa.id', $a->id);
        $filaB = collect($r->json('empresas'))->firstWhere('empresa.id', $b->id);
        $this->assertSame('abierto', $filaA['ciclo']['estado']);
        $this->assertSame('por_calcular', $filaA['ciclo']['avance']);
        $this->assertSame('Planilla 10', $filaA['ciclo_anterior_pendiente']['nombre']);
        $this->assertNull($filaB['ciclo']);
        $this->assertSame('Planilla Diciembre 2026', $r->json('nombre_sugerido'));

        // Todo o nada: A ya tiene ciclo en diciembre, no se crea ninguno.
        $this->postJson('/api/ciclos-remunerativos-por-empresa', $this->datos([$a->id, $b->id]))
            ->assertStatus(422)->assertJsonValidationErrors('empresa_ids');
        $this->assertSame(0, CicloRemunerativo::where('empresa_id', $b->id)->count());

        // Corte fuera del período.
        $this->postJson('/api/ciclos-remunerativos-por-empresa', $this->datos([$b->id], ['fecha_corte_asistencia' => '2027-01-05']))
            ->assertStatus(422)->assertJsonValidationErrors('fecha_corte_asistencia');

        // Pago antes del fin.
        $this->postJson('/api/ciclos-remunerativos-por-empresa', $this->datos([$b->id], ['fecha_pago' => '2026-12-20']))
            ->assertStatus(422)->assertJsonValidationErrors('fecha_pago');

        $this->postJson('/api/ciclos-remunerativos-por-empresa', $this->datos([$b->id]))->assertCreated();
        $creado = CicloRemunerativo::where('empresa_id', $b->id)->firstOrFail();
        $this->assertSame('abierto', $creado->estado);
        $this->assertSame('2026-12-25', $creado->fecha_corte_asistencia->toDateString());
    }

    public function test_no_crea_ciclos_en_empresas_sin_acceso_ni_las_lista(): void
    {
        $this->seed(DatabaseSeeder::class);
        $propia = Empresa::factory()->create();
        $ajena = Empresa::factory()->create();
        $rol = Role::create(['clave' => 'nomina_ciclos', 'nombre' => 'Nómina ciclos']);
        $rol->permissions()->sync(Permission::whereIn('clave', ['nominas.ver', 'nominas.gestionar_ciclos'])->pluck('id'));
        $usuario = User::factory()->create(['empresa_id' => $propia->id]);
        $usuario->empresas()->syncWithoutDetaching([$propia->id => ['role_id' => $rol->id]]);
        $this->withHeaders(['Authorization' => 'Bearer '.JWTAuth::fromUser($usuario->fresh())]);

        $ids = collect($this->getJson('/api/ciclos-remunerativos-por-empresa?periodo=2026-12')->assertOk()->json('empresas'))->pluck('empresa.id')->all();
        $this->assertSame([$propia->id], $ids);

        $this->postJson('/api/ciclos-remunerativos-por-empresa', $this->datos([$propia->id, $ajena->id]))
            ->assertStatus(422)->assertJsonValidationErrors('empresa_ids');
        $this->assertSame(0, CicloRemunerativo::whereIn('empresa_id', [$propia->id, $ajena->id])->count());
    }
}
