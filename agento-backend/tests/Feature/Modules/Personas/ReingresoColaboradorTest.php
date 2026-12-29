<?php

namespace Tests\Feature\Modules\Personas;

use App\Models\User;
use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Nominas\Models\CicloRemunerativo;
use App\Modules\Nominas\Models\LiquidacionCese;
use App\Modules\Personas\Models\Colaborador;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Tests\Concerns\CreaColaboradorDePrueba;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Reingreso: vínculo nuevo sobre la misma ficha, con el anterior archivado.
 * Ver docs/decisiones/ADR-reingreso-colaborador.md.
 */
class ReingresoColaboradorTest extends TestCase
{
    use CreaColaboradorDePrueba, RefreshDatabase;

    private Empresa $empresa;

    private array $headers;

    private Colaborador $colaborador;

    private string $ingresoOriginal;

    private string $fechaCese;

    private string $fechaReingreso;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::firstOrFail();
        $usuario = User::where('username', 'test.user')->firstOrFail();
        $usuario->update(['empresa_id' => $this->empresa->id]);
        $this->headers = ['Authorization' => 'Bearer '.JWTAuth::fromUser($usuario)];
        Auth::forgetGuards();

        $this->ingresoOriginal = now()->subMonths(8)->startOfMonth()->toDateString();
        $this->fechaCese = now()->subMonths(3)->startOfMonth()->addDays(14)->toDateString();
        // El horario del fixture rige desde hoy: el reingreso debe caer desde hoy.
        $this->fechaReingreso = now()->toDateString();

        $this->colaborador = $this->crearColaborador($this->empresa, ['fecha_ingreso' => $this->ingresoOriginal]);
        $this->colaborador->update(['activo' => false, 'fecha_cese' => $this->fechaCese, 'motivo_cese' => 'Renuncia voluntaria', 'causal_cese' => 'renuncia']);
    }

    public function test_registra_el_reingreso_y_archiva_el_vinculo_anterior(): void
    {
        $this->liquidacion('pagada');
        $this->cicloDelCese('pagado');

        $this->withHeaders($this->headers)->postJson($this->url(), $this->datos())
            ->assertOk()
            ->assertJsonPath('data.activo', true)
            ->assertJsonPath('data.fecha_ingreso', $this->fechaReingreso)
            ->assertJsonPath('data.fecha_cese', null)
            ->assertJsonPath('data.vinculos_anteriores.0.fecha_ingreso', $this->ingresoOriginal)
            ->assertJsonPath('data.vinculos_anteriores.0.fecha_cese', $this->fechaCese)
            ->assertJsonPath('data.vinculos_anteriores.0.motivo_cese', 'Renuncia voluntaria');

        $this->assertDatabaseHas('colaborador_vinculos_anteriores', [
            'colaborador_id' => $this->colaborador->id, 'empresa_id' => $this->empresa->id, 'causal_cese' => 'renuncia',
        ]);
        // Historiales nuevos desde el reingreso; los del vínculo anterior se conservan.
        $this->assertSame(2, $this->colaborador->remuneraciones()->count());
        $this->assertTrue($this->colaborador->remuneraciones()->whereDate('vigencia_desde', $this->fechaReingreso)->where('salario', 2800)->exists());
        $this->assertTrue($this->colaborador->condicionesLaborales()->whereDate('vigencia_desde', $this->fechaReingreso)->exists());
        $this->assertTrue($this->colaborador->asignacionesHorario()->whereDate('vigencia_desde', $this->fechaReingreso)->whereNull('vigencia_hasta')->exists());
        // La liquidación del vínculo anterior no se toca.
        $this->assertDatabaseHas('liquidaciones_cese', ['colaborador_id' => $this->colaborador->id, 'estado' => 'pagada', 'es_version_vigente' => true]);
    }

    public function test_exige_la_liquidacion_del_vinculo_anterior_aprobada_o_pagada(): void
    {
        $this->cicloDelCese('pagado');
        $this->withHeaders($this->headers)->postJson($this->url(), $this->datos())
            ->assertStatus(422)->assertJsonValidationErrors('liquidacion');

        $this->liquidacion('calculada');
        $this->withHeaders($this->headers)->postJson($this->url(), $this->datos())
            ->assertStatus(422)->assertJsonValidationErrors('liquidacion');

        $this->assertDatabaseCount('colaborador_vinculos_anteriores', 0);
        $this->assertFalse((bool) Colaborador::find($this->colaborador->id)->activo);
    }

    public function test_un_locador_reingresa_sin_liquidacion_pero_con_el_ciclo_del_cese_cerrado(): void
    {
        $this->colaborador->update(['tipo_contrato' => 'locacion_servicios', 'regimen_laboral' => 'Locacion de Servicios', 'tipo_trabajador' => 'locador', 'categoria_trabajador' => null]);
        $datos = [...$this->datos(), 'tipo_contrato' => 'locacion_servicios', 'regimen_laboral' => 'Locacion de Servicios', 'categoria_trabajador' => null];

        $this->cicloDelCese('abierto');
        $this->withHeaders($this->headers)->postJson($this->url(), $datos)
            ->assertStatus(422)->assertJsonValidationErrors('ciclo')->assertJsonMissingValidationErrors('liquidacion');

        CicloRemunerativo::where('nombre', 'Ciclo del cese')->update(['estado' => 'pagado']);
        $this->withHeaders($this->headers)->postJson($this->url(), $datos)
            ->assertOk()->assertJsonPath('data.activo', true);

        $this->assertDatabaseHas('colaborador_vinculos_anteriores', ['colaborador_id' => $this->colaborador->id, 'tipo_trabajador' => 'locador']);
        $this->assertDatabaseCount('liquidaciones_cese', 0);
    }

    public function test_exige_el_ciclo_del_cese_cerrado_o_pagado(): void
    {
        $this->liquidacion('aprobada');
        $this->cicloDelCese('abierto');

        $this->withHeaders($this->headers)->postJson($this->url(), $this->datos())
            ->assertStatus(422)->assertJsonValidationErrors('ciclo');
    }

    public function test_la_fecha_de_reingreso_debe_ser_posterior_al_cese(): void
    {
        $this->liquidacion('pagada');
        $this->cicloDelCese('pagado');

        $this->withHeaders($this->headers)->postJson($this->url(), [...$this->datos(), 'fecha_ingreso' => $this->fechaCese])
            ->assertStatus(422)->assertJsonValidationErrors('fecha_ingreso');
    }

    public function test_reingresa_como_recibo_por_honorarios_y_archiva_que_era_planilla(): void
    {
        $this->liquidacion('pagada');
        $this->cicloDelCese('pagado');

        $this->withHeaders($this->headers)->postJson($this->url(), [
            ...$this->datos(),
            'tipo_contrato' => 'locacion_servicios',
            'regimen_laboral' => 'Locacion de Servicios',
            'categoria_trabajador' => null,
            'periodicidad_pago' => 'quincenal',
            'modo_calculo_honorarios' => 'por_dias_presentes',
            'tiene_suspension_renta_4ta' => true,
        ])->assertOk()
            ->assertJsonPath('data.tipo_contrato', 'locacion_servicios')
            ->assertJsonPath('data.regimen_laboral', 'Locacion de Servicios')
            ->assertJsonPath('data.tipo_trabajador', 'locador')
            ->assertJsonPath('data.categoria_trabajador', null)
            ->assertJsonPath('data.tiene_suspension_renta_4ta', true);

        $this->assertTrue($this->colaborador->remuneraciones()->whereDate('vigencia_desde', $this->fechaReingreso)
            ->where('periodicidad_pago', 'quincenal')->where('modo_calculo_honorarios', 'por_dias_presentes')->exists());
        $this->assertDatabaseHas('colaborador_vinculos_anteriores', [
            'colaborador_id' => $this->colaborador->id, 'tipo_trabajador' => 'trabajador', 'regimen_laboral' => 'General',
        ]);
    }

    public function test_no_mezcla_planilla_con_recibo_por_honorarios(): void
    {
        $this->liquidacion('pagada');
        $this->cicloDelCese('pagado');

        $this->withHeaders($this->headers)->postJson($this->url(), [...$this->datos(), 'tipo_contrato' => 'locacion_servicios', 'regimen_laboral' => 'Pequeña Empresa'])
            ->assertStatus(422)->assertJsonValidationErrors('regimen_laboral');
        $this->withHeaders($this->headers)->postJson($this->url(), [...$this->datos(), 'regimen_laboral' => 'Locacion de Servicios'])
            ->assertStatus(422)->assertJsonValidationErrors('regimen_laboral');
        $this->withHeaders($this->headers)->postJson($this->url(), [...$this->datos(), 'categoria_trabajador' => null])
            ->assertStatus(422)->assertJsonValidationErrors('categoria_trabajador');
        $this->withHeaders($this->headers)->postJson($this->url(), [...$this->datos(), 'periodicidad_pago' => 'semanal'])
            ->assertStatus(422)->assertJsonValidationErrors('periodicidad_pago');
    }

    public function test_el_reingreso_debe_ser_en_un_mes_posterior_al_del_cese(): void
    {
        $this->liquidacion('pagada');
        $this->cicloDelCese('pagado');
        $mismoMes = Carbon::parse($this->fechaCese)->endOfMonth()->toDateString();

        $this->withHeaders($this->headers)->postJson($this->url(), [...$this->datos(), 'fecha_ingreso' => $mismoMes])
            ->assertStatus(422)->assertJsonValidationErrors('fecha_ingreso');
    }

    public function test_no_aplica_a_un_colaborador_activo(): void
    {
        $this->colaborador->update(['activo' => true, 'fecha_cese' => null]);

        $this->withHeaders($this->headers)->postJson($this->url(), $this->datos())
            ->assertStatus(422)->assertJsonValidationErrors('colaborador');
    }

    private function url(): string
    {
        return "/api/colaboradores/{$this->colaborador->id}/reingreso";
    }

    /** @return array<string, mixed> */
    private function datos(): array
    {
        return [
            'fecha_ingreso' => $this->fechaReingreso,
            'motivo' => 'Reingresa al mismo puesto',
            'sede_id' => $this->colaborador->sede_id,
            'area_id' => $this->colaborador->area_id,
            'horario_id' => $this->colaborador->horario_id,
            'cargo' => 'Analista',
            'tipo_contrato' => 'indefinido',
            'regimen_laboral' => 'General',
            'categoria_trabajador' => 'empleado',
            'salario' => 2800,
        ];
    }

    private function liquidacion(string $estado): void
    {
        LiquidacionCese::create([
            'empresa_id' => $this->empresa->id, 'colaborador_id' => $this->colaborador->id,
            'fecha_cese' => $this->fechaCese, 'motivo_cese' => 'Renuncia voluntaria',
            'remuneracion_snapshot' => 3000, 'regimen_laboral_snapshot' => 'General',
            'estado' => $estado, 'version' => 1, 'es_version_vigente' => true,
        ]);
    }

    private function cicloDelCese(string $estado): void
    {
        $inicio = Carbon::parse($this->fechaCese)->startOfMonth();
        CicloRemunerativo::create([
            'empresa_id' => $this->empresa->id, 'nombre' => 'Ciclo del cese',
            'fecha_inicio' => $inicio->toDateString(), 'fecha_fin' => $inicio->copy()->endOfMonth()->toDateString(),
            'fecha_corte_asistencia' => $inicio->copy()->endOfMonth()->toDateString(),
            'fecha_pago' => $inicio->copy()->endOfMonth()->toDateString(), 'estado' => $estado,
        ]);
    }
}
