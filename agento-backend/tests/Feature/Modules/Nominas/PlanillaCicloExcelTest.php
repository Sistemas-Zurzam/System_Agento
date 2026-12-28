<?php

namespace Tests\Feature\Modules\Nominas;

use App\Models\User;
use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Nominas\Models\Boleta;
use App\Modules\Nominas\Models\CicloRemunerativo;
use App\Modules\Nominas\Models\ConceptoRemuneracion;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Concerns\CreaColaboradorDePrueba;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class PlanillaCicloExcelTest extends TestCase
{
    use RefreshDatabase, CreaColaboradorDePrueba;

    public function test_exporta_detalle_por_concepto_de_un_ciclo_calculado(): void
    {
        $this->seed(DatabaseSeeder::class);
        $e = Empresa::firstOrFail();
        $col = $this->crearColaborador($e);
        $ciclo = CicloRemunerativo::create(['empresa_id' => $e->id, 'nombre' => 'Planilla Diciembre 2026', 'fecha_inicio' => '2026-12-01', 'fecha_fin' => '2026-12-31',
            'fecha_corte_asistencia' => '2026-12-31', 'fecha_pago' => '2026-12-31', 'estado' => 'calculado']);

        $usuario = User::where('username', 'test.user')->firstOrFail();
        $this->withHeaders(['Authorization' => 'Bearer '.JWTAuth::fromUser($usuario)]);
        $this->get("/api/ciclos-remunerativos/{$ciclo->id}/planilla/excel")->assertStatus(422);

        $b = Boleta::create(['empresa_id' => $e->id, 'ciclo_id' => $ciclo->id, 'colaborador_id' => $col->id, 'regimen_laboral_snapshot' => 'General', 'sueldo_basico_snapshot' => 3000,
            'dias_pagados' => 30, 'total_ingresos' => 3000, 'total_egresos' => 390, 'total_aportaciones' => 270, 'neto_a_pagar' => 2610, 'estado' => 'calculada',
            'es_version_vigente' => true, 'snapshot_parametros_version' => 't', 'snapshot_reglas_version' => 't', 'calculado_at' => now(), 'asistencia_procesada' => true]);
        foreach ([['SUELDO_BASICO', 'ingreso', 3000], ['ONP', 'egreso', 390], ['ESSALUD', 'aportacion', 270]] as [$codigo, $tipo, $monto]) {
            $b->conceptos()->create(['concepto_id' => ConceptoRemuneracion::where('codigo', $codigo)->firstOrFail()->id, 'tipo' => $tipo,
                'es_remunerativo_laboral' => $tipo === 'ingreso', 'afecta_renta_5ta' => $tipo === 'ingreso', 'monto' => $monto, 'formula_texto' => 't']);
        }

        $r = $this->get("/api/ciclos-remunerativos/{$ciclo->id}/planilla/excel")->assertOk();
        $archivo = tempnam(sys_get_temp_dir(), 'pl').'.xlsx';
        file_put_contents($archivo, $r->getContent());
        $hoja = IOFactory::load($archivo)->getActiveSheet();
        $this->assertStringContainsString('BORRADOR', $hoja->getCell('A1')->getValue());
        $fila = $hoja->rangeToArray('A5:'.$hoja->getHighestColumn().'6', null, true, false);
        $titulos = $fila[0];
        $valores = array_combine($titulos, $fila[1]);
        $this->assertSame('Calculada', $valores['Estado']);
        $this->assertEquals(390, $valores['ONP'] ?? $valores[ConceptoRemuneracion::where('codigo', 'ONP')->value('nombre')]);
        $this->assertEquals(2610, $valores['Neto a pagar']);
        @unlink($archivo);
    }
}
