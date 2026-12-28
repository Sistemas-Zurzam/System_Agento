<?php

namespace Tests\Feature\Modules\Nominas;

use App\Models\User;
use App\Modules\Configuracion\Models\Empresa;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class EstadoBeneficiosDelAnioTest extends TestCase
{
    use RefreshDatabase;

    public function test_abre_en_el_mas_proximo_a_vencer_con_un_solo_estado_y_el_regimen(): void
    {
        $this->travelTo(Carbon::parse('2026-12-11'));
        $this->seed(DatabaseSeeder::class);
        $usuario = User::where('username', 'test.user')->firstOrFail();
        $empresa = Empresa::findOrFail($usuario->empresa_id);
        $empresa->update(['regimen_laboral' => 'Pequeña Empresa']);

        $ahora = now();
        DB::table('beneficios_sociales')->insertGetId(['empresa_id' => $empresa->id, 'tipo' => 'gratificacion_julio', 'anio' => 2026, 'version' => 1, 'es_version_vigente' => true,
            'total_colaboradores' => 1, 'total_bruto' => 1000, 'total_neto' => 1090, 'estado' => 'pagado', 'calculado_at' => $ahora, 'created_at' => $ahora, 'updated_at' => $ahora]);
        DB::table('beneficios_sociales')->insertGetId(['empresa_id' => $empresa->id, 'tipo' => 'cts_noviembre', 'anio' => 2026, 'version' => 1, 'es_version_vigente' => true,
            'total_colaboradores' => 1, 'total_bruto' => 500, 'total_neto' => 500, 'estado' => 'calculado', 'calculado_at' => $ahora, 'created_at' => $ahora, 'updated_at' => $ahora]);

        $this->withHeaders(['Authorization' => 'Bearer '.JWTAuth::fromUser($usuario)]);
        $r = $this->getJson('/api/beneficios-sociales/estados')->assertOk();
        $porTipo = collect($r->json('beneficios'))->keyBy('tipo');

        $this->assertSame('gratificacion_diciembre', $r->json('proximo'));
        $this->assertSame(4, $porTipo['gratificacion_diciembre']['dias_para_vencer']);
        $this->assertSame('sin_calcular', $porTipo['gratificacion_diciembre']['estado']);
        $this->assertSame('pagado', $porTipo['gratificacion_julio']['estado']);
        $this->assertSame('calculado', $porTipo['cts_noviembre']['estado']);
        $this->assertTrue($porTipo['cts_noviembre']['vencido']);
        $this->assertStringContainsString('Pequeña empresa', $r->json('regimen.nombre'));
        $this->assertStringContainsString('50%', $r->json('regimen.gratificacion'));
    }
}
