<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Asistencia\Models\AsistenciaHoraExtra;
use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Configuracion\Services\ParametroLaboralService;
use App\Modules\Nominas\Models\Boleta;
use App\Modules\Nominas\Models\CicloRemunerativo;
use App\Modules\Nominas\Services\BoletaService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreaColaboradorDePrueba;
use Tests\TestCase;

class HorasExtraManualConOmitidosTest extends TestCase
{
    use RefreshDatabase, CreaColaboradorDePrueba;

    private function escenario(int $idOmitido): array
    {
        $this->travelTo(Carbon::parse('2026-10-26 12:00:00'));
        $this->seed(DatabaseSeeder::class);
        $empresa = Empresa::firstOrFail();
        app(ParametroLaboralService::class)->inicializarValoresPorDefecto($empresa);
        $usuario = User::where('username', 'test.user')->firstOrFail();
        $colaborador = $this->crearColaborador($empresa, ['fecha_ingreso' => '2026-01-01']);
        $ciclo = CicloRemunerativo::create([
            'empresa_id' => $empresa->id, 'nombre' => 'Octubre 2026', 'periodicidad' => 'mensual',
            'fecha_inicio' => '2026-10-01', 'fecha_fin' => '2026-10-31',
            'fecha_corte_asistencia' => '2026-10-31', 'fecha_pago' => '2026-10-31',
            'estado' => 'calculado', 'requiere_recalculo' => true,
            'recalculo_detectado_at' => '2026-10-24 12:00:00',
            'calculo_estado' => 'completado', 'calculo_finalizado_at' => '2026-10-25 12:00:00',
            'calculo_resultado' => ['procesadas' => 1, 'omitidas' => [['colaborador_id' => $idOmitido]]],
        ]);
        $boleta = Boleta::create([
            'empresa_id' => $empresa->id, 'ciclo_id' => $ciclo->id, 'colaborador_id' => $colaborador->id,
            'regimen_laboral_snapshot' => 'General', 'sueldo_basico_snapshot' => 3000,
            'dias_pagados' => 30, 'total_ingresos' => 3000, 'total_egresos' => 0,
            'total_aportaciones' => 0, 'neto_a_pagar' => 3000,
            'estado' => 'calculada', 'es_version_vigente' => true,
            'snapshot_parametros_version' => 'test', 'snapshot_reglas_version' => 'test',
            'calculado_at' => '2026-10-25 11:00:00',
        ]);

        return [$empresa, $ciclo, $colaborador, $usuario, $boleta];
    }

    public function test_omite_a_otro_colaborador_pero_permite_horas_manual_en_boleta_vigente(): void
    {
        [$empresa, $ciclo, $colaborador, $usuario, $boleta] = $this->escenario(999999);

        $nueva = app(BoletaService::class)->registrarHorasExtraEnBoleta(
            $empresa, $ciclo, $colaborador, '2026-10-20', 60, '25', 'Horas autorizadas', $usuario->id,
        );

        $this->assertNotSame($boleta->id, $nueva->id);
        $this->assertTrue($ciclo->fresh()->requiere_recalculo);
        $this->assertTrue(AsistenciaHoraExtra::where('colaborador_id', $colaborador->id)->where('origen', 'planilla')->exists());
    }

    public function test_sigue_bloqueando_si_la_boleta_del_colaborador_fue_omitida(): void
    {
        [$empresa, $ciclo, $colaborador, $usuario] = $this->escenario(999999);
        $ciclo->update(['calculo_resultado' => ['procesadas' => 0, 'omitidas' => [['colaborador_id' => $colaborador->id]]]]);

        $this->expectException(ValidationException::class);
        app(BoletaService::class)->registrarHorasExtraEnBoleta(
            $empresa, $ciclo->fresh(), $colaborador, '2026-10-20', 60, '25', 'Horas autorizadas', $usuario->id,
        );
    }

    public function test_sigue_bloqueando_si_la_boleta_es_anterior_al_cambio_pendiente(): void
    {
        [$empresa, $ciclo, $colaborador, $usuario, $boleta] = $this->escenario(999999);
        $boleta->update(['calculado_at' => '2026-10-23 11:00:00']);

        $this->expectException(ValidationException::class);
        app(BoletaService::class)->registrarHorasExtraEnBoleta(
            $empresa, $ciclo, $colaborador, '2026-10-20', 60, '25', 'Horas autorizadas', $usuario->id,
        );
    }
}
