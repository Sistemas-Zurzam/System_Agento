<?php

namespace Tests\Feature\Modules\Nominas;

use App\Models\User;
use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Configuracion\Services\ParametroLaboralService;
use App\Modules\Nominas\Models\Boleta;
use App\Modules\Nominas\Models\CicloRemunerativo;
use App\Modules\Nominas\Models\ConceptoRemuneracion;
use App\Modules\Personas\Models\Colaborador;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\CreaColaboradorDePrueba;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class ResumenCicloRemunerativoTest extends TestCase
{
    use RefreshDatabase, CreaColaboradorDePrueba;

    private function ciclo(Empresa $e, int $mes, string $estado): CicloRemunerativo
    {
        $i = Carbon::create(2026, $mes, 1);

        return CicloRemunerativo::create(['empresa_id' => $e->id, 'nombre' => "Planilla {$mes}", 'fecha_inicio' => $i->toDateString(), 'fecha_fin' => $i->copy()->endOfMonth()->toDateString(),
            'fecha_corte_asistencia' => $i->copy()->endOfMonth()->toDateString(), 'fecha_pago' => $i->copy()->endOfMonth()->toDateString(), 'estado' => $estado]);
    }

    private function boleta(Empresa $e, CicloRemunerativo $c, Colaborador $col, string $estado, array $lineas): void
    {
        $ing = collect($lineas)->where(1, 'ingreso')->sum(2);
        $egr = collect($lineas)->where(1, 'egreso')->sum(2);
        $apo = collect($lineas)->where(1, 'aportacion')->sum(2);
        $b = Boleta::create(['empresa_id' => $e->id, 'ciclo_id' => $c->id, 'colaborador_id' => $col->id, 'regimen_laboral_snapshot' => 'General', 'sueldo_basico_snapshot' => 3000,
            'dias_pagados' => 30, 'total_ingresos' => $ing, 'total_egresos' => $egr, 'total_aportaciones' => $apo, 'neto_a_pagar' => $ing - $egr, 'estado' => $estado,
            'es_version_vigente' => true, 'snapshot_parametros_version' => 't', 'snapshot_reglas_version' => 't', 'calculado_at' => now(), 'asistencia_procesada' => true]);
        foreach ($lineas as [$codigo, $tipo, $monto]) {
            $b->conceptos()->create(['concepto_id' => ConceptoRemuneracion::where('codigo', $codigo)->firstOrFail()->id, 'tipo' => $tipo,
                'es_remunerativo_laboral' => $tipo === 'ingreso', 'afecta_renta_5ta' => $tipo === 'ingreso', 'monto' => $monto, 'formula_texto' => 't']);
        }
    }

    public function test_separa_essalud_de_provisiones_y_retenciones_de_otros_descuentos(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20'));
        $this->seed(DatabaseSeeder::class);
        $e = Empresa::firstOrFail();
        app(ParametroLaboralService::class)->inicializarValoresPorDefecto($e);
        $col = $this->crearColaborador($e);
        $nov = $this->ciclo($e, 11, 'pagado');
        $dic = $this->ciclo($e, 12, 'abierto');
        $this->boleta($e, $nov, $col, 'pagada', [['SUELDO_BASICO', 'ingreso', 2800], ['ONP', 'egreso', 364], ['ESSALUD', 'aportacion', 252]]);
        $this->boleta($e, $dic, $col, 'calculada', [
            ['SUELDO_BASICO', 'ingreso', 3000], ['ONP', 'egreso', 390], ['DESCUENTO_TARDANZA', 'egreso', 10],
            ['ESSALUD', 'aportacion', 270], ['CTS_PROVISION', 'aportacion', 250], ['GRATIFICACION_LEGAL', 'aportacion', 500],
        ]);

        $usuario = User::where('username', 'test.user')->firstOrFail();
        $this->withHeaders(['Authorization' => 'Bearer '.JWTAuth::fromUser($usuario)]);
        $r = $this->getJson("/api/ciclos-remunerativos/{$dic->id}/dashboard")->assertOk();

        $this->assertEquals(3000, $r->json('kpis.ingresos_brutos'));
        $this->assertEquals(270, $r->json('kpis.aporte_empleador'));
        $this->assertEquals(750, $r->json('kpis.provisiones'));
        $this->assertEquals(390, $r->json('kpis.retenciones'));
        $this->assertEquals(10, $r->json('kpis.otros_descuentos'));
        $this->assertEquals(4020, $r->json('kpis.costo_laboral'));
        $this->assertEquals(3052, $r->json('kpis_anterior.costo_laboral'));
        $this->assertCount(2, $r->json('tendencia'));
        $this->assertSame('actual', collect($r->json('avance'))->firstWhere('clave', 'aprobado')['estado']);
        $this->assertContains('aprobar', collect($r->json('pendientes'))->pluck('clave')->all());
        $this->assertContains('Gratificación de diciembre', collect($r->json('vencimientos'))->pluck('nombre')->all());

        // Listado de planilla: retenciones legales, EsSalud y provisiones por boleta.
        $fila = $this->getJson("/api/ciclos-remunerativos/{$dic->id}/boletas")->assertOk()->json('data.0');
        $this->assertEquals(390, $fila['total_retenciones']);
        $this->assertEquals(270, $fila['aporte_empleador']);
        $this->assertEquals(750, $fila['provisiones']);
        $this->assertSame([$fila['id']], $this->getJson("/api/ciclos-remunerativos/{$dic->id}/boletas-exportables/ids?estado=calculada")->json('data'));
        $this->assertSame([], $this->getJson("/api/ciclos-remunerativos/{$dic->id}/boletas-exportables/ids")->json('data'));
    }
}
