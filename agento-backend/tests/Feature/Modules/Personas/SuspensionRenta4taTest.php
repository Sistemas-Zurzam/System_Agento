<?php

namespace Tests\Feature\Modules\Personas;

use App\Models\User;
use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Nominas\Models\Boleta;
use App\Modules\Nominas\Models\CicloRemunerativo;
use App\Modules\Personas\Models\Colaborador;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\Concerns\CreaColaboradorDePrueba;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Confirmación anual de la constancia de suspensión de retenciones de 4ta
 * (Personas) y recálculo individual de la boleta (Nóminas).
 */
class SuspensionRenta4taTest extends TestCase
{
    use CreaColaboradorDePrueba, RefreshDatabase;

    private Empresa $empresa;

    private array $headers;

    private Colaborador $locador;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::firstOrFail();
        $usuario = User::where('username', 'test.user')->firstOrFail();
        $usuario->update(['empresa_id' => $this->empresa->id]);
        $this->headers = ['Authorization' => 'Bearer '.JWTAuth::fromUser($usuario)];
        Auth::forgetGuards();
        $this->locador = $this->crearColaborador($this->empresa, [
            'tipo_contrato' => 'locacion_servicios', 'regimen_laboral' => 'Locacion de Servicios', 'tipo_trabajador' => 'locador',
        ]);
    }

    public function test_confirma_por_anio_y_actualiza_la_marca_del_motor(): void
    {
        $this->withHeaders($this->headers)->postJson($this->url(), ['anio' => 2026, 'presento' => true])
            ->assertOk()
            ->assertJsonPath('data.tiene_suspension_renta_4ta', true)
            ->assertJsonPath('data.es_honorarios', true)
            ->assertJsonPath('data.suspensiones_renta_4ta.0.anio', 2026)
            ->assertJsonPath('data.suspensiones_renta_4ta.0.presento', true);

        // Corregir la respuesta del mismo año actualiza la fila (una por año).
        $this->withHeaders($this->headers)->postJson($this->url(), ['anio' => 2026, 'presento' => false])
            ->assertOk()->assertJsonPath('data.tiene_suspension_renta_4ta', false);
        $this->assertDatabaseCount('colaborador_suspensiones_renta_4ta', 1);
    }

    public function test_confirmar_un_anio_anterior_no_pisa_la_marca_del_mas_reciente(): void
    {
        $this->withHeaders($this->headers)->postJson($this->url(), ['anio' => 2027, 'presento' => true])->assertOk();
        $this->withHeaders($this->headers)->postJson($this->url(), ['anio' => 2026, 'presento' => false])->assertOk()
            ->assertJsonPath('data.tiene_suspension_renta_4ta', true);

        $this->assertDatabaseCount('colaborador_suspensiones_renta_4ta', 2);
    }

    public function test_solo_aplica_a_honorarios(): void
    {
        $planilla = $this->crearColaborador($this->empresa);

        $this->withHeaders($this->headers)->postJson("/api/colaboradores/{$planilla->id}/suspension-renta-4ta", ['anio' => 2026, 'presento' => true])
            ->assertStatus(422)->assertJsonValidationErrors('colaborador');
    }

    public function test_solo_recalcula_una_boleta_vigente_calculada_de_un_ciclo_calculado(): void
    {
        $ciclo = CicloRemunerativo::create([
            'empresa_id' => $this->empresa->id, 'nombre' => 'Noviembre 2026',
            'fecha_inicio' => '2026-11-01', 'fecha_fin' => '2026-11-30', 'fecha_corte_asistencia' => '2026-11-30',
            'fecha_pago' => '2026-11-30', 'estado' => 'calculado',
        ]);
        $boleta = Boleta::create([
            'empresa_id' => $this->empresa->id, 'ciclo_id' => $ciclo->id, 'colaborador_id' => $this->locador->id,
            'regimen_laboral_snapshot' => 'Locacion de Servicios', 'sueldo_basico_snapshot' => 1600, 'dias_pagados' => 30,
            'total_ingresos' => 1600, 'total_egresos' => 0, 'total_aportaciones' => 0, 'neto_a_pagar' => 1600,
            'estado' => 'aprobada', 'es_version_vigente' => true,
            'snapshot_parametros_version' => 'test', 'snapshot_reglas_version' => 'test', 'calculado_at' => now(),
        ]);

        $this->withHeaders($this->headers)->postJson("/api/boletas/{$boleta->id}/recalcular")
            ->assertStatus(422)->assertJsonValidationErrors('boleta');

        $ciclo->update(['estado' => 'cerrado']);
        $boleta->update(['estado' => 'calculada']);
        $this->withHeaders($this->headers)->postJson("/api/boletas/{$boleta->id}/recalcular")
            ->assertStatus(422)->assertJsonValidationErrors('estado');
    }

    private function url(): string
    {
        return "/api/colaboradores/{$this->locador->id}/suspension-renta-4ta";
    }
}
