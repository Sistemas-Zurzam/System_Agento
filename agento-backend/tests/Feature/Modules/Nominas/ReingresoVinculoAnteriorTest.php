<?php

namespace Tests\Feature\Modules\Nominas;

use App\Models\User;
use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Nominas\Models\Boleta;
use App\Modules\Nominas\Models\CicloRemunerativo;
use App\Modules\Nominas\Models\LiquidacionCese;
use App\Modules\Nominas\Models\PlanillaComplementaria;
use App\Modules\Nominas\Models\PlanillaComplementariaDetalle;
use App\Modules\Nominas\Services\BoletaService;
use App\Modules\Personas\Models\Colaborador;
use App\Modules\Personas\Models\ColaboradorVinculoAnterior;
use App\Modules\Personas\Support\VinculoLaboral;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreaColaboradorDePrueba;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Fase 2 del reingreso: Nóminas ve el vínculo que corresponde a cada
 * periodo (docs/decisiones/ADR-reingreso-colaborador.md).
 */
class ReingresoVinculoAnteriorTest extends TestCase
{
    use CreaColaboradorDePrueba, RefreshDatabase;

    private Empresa $empresa;

    private Colaborador $colaborador;

    private string $ingresoAnterior;

    private string $ceseAnterior;

    private string $reingreso;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::firstOrFail();

        $this->ingresoAnterior = now()->subMonths(8)->startOfMonth()->toDateString();
        $this->ceseAnterior = now()->subMonths(3)->startOfMonth()->addDays(14)->toDateString();
        $this->reingreso = now()->startOfMonth()->toDateString();

        // Estado que deja RegistrarReingreso: ficha con el vínculo nuevo y el
        // anterior archivado.
        $this->colaborador = $this->crearColaborador($this->empresa, ['fecha_ingreso' => $this->reingreso, 'tipo_contrato' => 'locacion_servicios', 'regimen_laboral' => 'Locacion de Servicios', 'tipo_trabajador' => 'locador']);
        ColaboradorVinculoAnterior::create([
            'empresa_id' => $this->empresa->id, 'colaborador_id' => $this->colaborador->id,
            'fecha_ingreso' => $this->ingresoAnterior, 'fecha_cese' => $this->ceseAnterior,
            'motivo_cese' => 'Renuncia', 'causal_cese' => 'renuncia', 'cargo' => 'Analista',
            'regimen_laboral' => 'General', 'tipo_contrato' => 'indefinido', 'tipo_trabajador' => 'trabajador', 'categoria_trabajador' => 'empleado',
            'reingreso_fecha' => $this->reingreso, 'reingreso_motivo' => 'Reingreso de prueba',
        ]);
    }

    public function test_proyectar_no_cambia_nada_en_el_vinculo_vigente(): void
    {
        $inicio = Carbon::parse($this->reingreso);

        $this->assertSame($this->colaborador, VinculoLaboral::proyectar($this->colaborador, $inicio->toDateString(), $inicio->copy()->endOfMonth()->toDateString()));
    }

    public function test_proyectar_ve_el_vinculo_anterior_sin_escribir_la_ficha(): void
    {
        $mesCese = Carbon::parse($this->ceseAnterior);
        $copia = VinculoLaboral::proyectar($this->colaborador, $mesCese->copy()->startOfMonth()->toDateString(), $mesCese->copy()->endOfMonth()->toDateString());

        $this->assertNotSame($this->colaborador, $copia);
        $this->assertSame($this->ingresoAnterior, $copia->fecha_ingreso->toDateString());
        $this->assertSame($this->ceseAnterior, $copia->fecha_cese->toDateString());
        $this->assertSame('trabajador', $copia->tipo_trabajador);
        $this->assertSame('General', $copia->regimen_laboral);

        $copia->save();
        $ficha = Colaborador::find($this->colaborador->id);
        $this->assertSame($this->reingreso, $ficha->fecha_ingreso->toDateString());
        $this->assertNull($ficha->fecha_cese);
        $this->assertSame('locador', $ficha->tipo_trabajador);
    }

    public function test_un_ciclo_del_vinculo_anterior_incluye_al_colaborador_con_sus_fechas(): void
    {
        $mesCese = Carbon::parse($this->ceseAnterior);
        $elegibles = app(BoletaService::class)->colaboradoresElegibles($this->empresa, $mesCese->copy()->startOfMonth()->toDateString(), $mesCese->copy()->endOfMonth()->toDateString());

        $this->assertTrue($elegibles->contains('id', $this->colaborador->id));

        // Entre el cese y el reingreso no tuvo vínculo: no es elegible.
        $intermedio = Carbon::parse($this->ceseAnterior)->addMonth();
        $this->assertFalse(app(BoletaService::class)->colaboradoresElegibles($this->empresa, $intermedio->copy()->startOfMonth()->toDateString(), $intermedio->copy()->endOfMonth()->toDateString())
            ->contains('id', $this->colaborador->id));
    }

    public function test_no_admite_complementarias_sobre_una_boleta_del_vinculo_anterior(): void
    {
        $mesCese = Carbon::parse($this->ceseAnterior)->startOfMonth();
        $ciclo = CicloRemunerativo::create([
            'empresa_id' => $this->empresa->id, 'nombre' => 'Mes del cese',
            'fecha_inicio' => $mesCese->toDateString(), 'fecha_fin' => $mesCese->copy()->endOfMonth()->toDateString(),
            'fecha_corte_asistencia' => $mesCese->copy()->endOfMonth()->toDateString(), 'fecha_pago' => $mesCese->copy()->endOfMonth()->toDateString(), 'estado' => 'pagado',
        ]);
        $boleta = Boleta::create([
            'empresa_id' => $this->empresa->id, 'ciclo_id' => $ciclo->id, 'colaborador_id' => $this->colaborador->id,
            'regimen_laboral_snapshot' => 'General', 'sueldo_basico_snapshot' => 3000, 'dias_pagados' => 15,
            'total_ingresos' => 1500, 'total_egresos' => 0, 'total_aportaciones' => 0, 'neto_a_pagar' => 1500,
            'estado' => 'pagada', 'es_version_vigente' => true,
            'snapshot_parametros_version' => 'test', 'snapshot_reglas_version' => 'test', 'calculado_at' => now(),
        ]);
        $item = PlanillaComplementaria::create([
            'empresa_id' => $this->empresa->id, 'ciclo_id' => $ciclo->id, 'nombre' => 'Comisiones', 'motivo' => 'Prueba',
            'estado' => 'calculada', 'creado_por' => User::where('username', 'test.user')->value('id'),
        ]);

        $this->expectException(ValidationException::class);
        PlanillaComplementariaDetalle::create([
            'planilla_complementaria_id' => $item->id, 'boleta_original_id' => $boleta->id, 'colaborador_id' => $this->colaborador->id,
            'neto_original' => 1500, 'neto_recalculado' => 1500, 'diferencia_ingresos' => 0, 'diferencia_egresos' => 0,
            'diferencia_aportaciones' => 0, 'diferencia_neta' => 0, 'calculo_snapshot' => [],
        ]);
    }

    public function test_no_permite_anular_la_liquidacion_del_vinculo_anterior(): void
    {
        $usuario = User::where('username', 'test.user')->firstOrFail();
        $usuario->update(['empresa_id' => $this->empresa->id]);
        $headers = ['Authorization' => 'Bearer '.JWTAuth::fromUser($usuario)];
        Auth::forgetGuards();
        $liquidacion = LiquidacionCese::create([
            'empresa_id' => $this->empresa->id, 'colaborador_id' => $this->colaborador->id,
            'fecha_cese' => $this->ceseAnterior, 'motivo_cese' => 'Renuncia',
            'remuneracion_snapshot' => 3000, 'regimen_laboral_snapshot' => 'General',
            'estado' => 'aprobada', 'version' => 1, 'es_version_vigente' => true,
        ]);

        $this->withHeaders($headers)->patchJson("/api/liquidaciones-cese/{$liquidacion->id}/anular", ['motivo' => 'Prueba de anulación'])
            ->assertStatus(422)->assertJsonValidationErrors('estado');
        $this->assertDatabaseHas('liquidaciones_cese', ['id' => $liquidacion->id, 'estado' => 'aprobada']);
    }
}
