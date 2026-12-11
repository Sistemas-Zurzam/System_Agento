<?php

namespace Tests\Feature\Modules\Nominas;

use App\Models\User;
use App\Modules\Asistencia\Models\AsistenciaResultadoDiario;
use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Configuracion\Services\ParametroLaboralService;
use App\Modules\Nominas\Models\Boleta;
use App\Modules\Nominas\Models\CicloRemunerativo;
use App\Modules\Nominas\Models\ColaboradorConceptoPeriodo;
use App\Modules\Nominas\Models\PlanillaComplementaria;
use App\Modules\Nominas\Services\BoletaService;
use App\Modules\Nominas\Support\ParametrosVigentesResolver;
use App\Modules\Personas\Models\Colaborador;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Tests\Concerns\CreaColaboradorDePrueba;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * «Generar comisiones»: a la boleta (ciclo calculado, recalculando con el
 * motor real) o a una complementaria (ciclo pagado), según el estado del ciclo.
 */
class GenerarComisionesTest extends TestCase
{
    use CreaColaboradorDePrueba, RefreshDatabase;

    private Empresa $empresa;

    private User $usuario;

    private array $headers;

    private CicloRemunerativo $ciclo;

    private Colaborador $ana;

    private Colaborador $luis;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        ParametrosVigentesResolver::limpiarCache();
        $this->empresa = Empresa::firstOrFail();
        app(ParametroLaboralService::class)->inicializarValoresPorDefecto($this->empresa);
        $this->usuario = User::where('username', 'test.user')->firstOrFail();
        $this->usuario->update(['empresa_id' => $this->empresa->id]);
        $this->headers = ['Authorization' => 'Bearer '.JWTAuth::fromUser($this->usuario)];
        Auth::forgetGuards();

        $this->ciclo = CicloRemunerativo::create([
            'empresa_id' => $this->empresa->id, 'nombre' => 'Octubre 2026',
            'fecha_inicio' => '2026-10-01', 'fecha_fin' => '2026-10-31',
            'fecha_corte_asistencia' => '2026-10-31', 'fecha_pago' => '2026-11-05', 'estado' => 'abierto',
        ]);
        $this->ana = $this->crearColaborador($this->empresa, ['numero_documento' => '00123456', 'fecha_ingreso' => '2026-01-01', 'nombres' => 'Ana']);
        $this->luis = $this->crearColaborador($this->empresa, ['numero_documento' => '71234567', 'fecha_ingreso' => '2026-01-01', 'nombres' => 'Luis']);
        $this->cubrirAsistencia('2026-10-01', '2026-10-31');
        app(BoletaService::class)->calcularPlanilla($this->empresa, $this->ciclo->fresh(), $this->usuario->id);
    }

    public function test_ciclo_calculado_agrega_la_comision_y_recalcula_solo_esa_boleta(): void
    {
        $anaAntes = $this->boletaVigente($this->ana);
        $luisAntes = $this->boletaVigente($this->luis);

        $this->withHeaders($this->headers)->getJson($this->url('/candidatos'))
            ->assertOk()->assertJsonPath('data.destino', 'planilla')->assertJsonCount(2, 'data.candidatos');

        $this->withHeaders($this->headers)->postJson($this->url(), [
            'motivo' => 'Comisión ventas octubre',
            'comisiones' => [['boleta_id' => $anaAntes->id, 'monto' => 500]],
        ])->assertOk()->assertJsonPath('data.destino', 'planilla')->assertJsonPath('data.cantidad', 1);

        $anaDespues = $this->boletaVigente($this->ana);
        $this->assertGreaterThan($anaAntes->version, $anaDespues->version);
        $this->assertEqualsWithDelta((float) $anaAntes->total_ingresos + 500, (float) $anaDespues->total_ingresos, 0.01);
        // La comisión es remunerativa: los descuentos (AFP/ONP) suben con ella.
        $this->assertGreaterThan((float) $anaAntes->total_egresos, (float) $anaDespues->total_egresos);
        $this->assertSame(1, ColaboradorConceptoPeriodo::where('ciclo_id', $this->ciclo->id)->where('colaborador_id', $this->ana->id)->count());
        $this->assertSame($luisAntes->id, $this->boletaVigente($this->luis)->id, 'Las demás boletas no se tocan.');
    }

    public function test_boleta_aprobada_rechaza_el_lote_completo(): void
    {
        $ana = $this->boletaVigente($this->ana);
        $luis = $this->boletaVigente($this->luis);
        $luis->update(['estado' => 'aprobada']);

        $this->withHeaders($this->headers)->postJson($this->url(), [
            'motivo' => 'Comisión ventas octubre',
            'comisiones' => [['boleta_id' => $ana->id, 'monto' => 300], ['boleta_id' => $luis->id, 'monto' => 200]],
        ])->assertStatus(422)->assertJsonValidationErrors('comisiones');

        $this->assertSame(0, ColaboradorConceptoPeriodo::where('ciclo_id', $this->ciclo->id)->count());
    }

    public function test_ciclo_cerrado_pide_reabrir_o_pagar(): void
    {
        $this->ciclo->update(['estado' => 'cerrado']);

        $this->withHeaders($this->headers)->postJson($this->url(), [
            'motivo' => 'Comisión ventas octubre',
            'comisiones' => [['boleta_id' => $this->boletaVigente($this->ana)->id, 'monto' => 300]],
        ])->assertStatus(422)->assertJsonValidationErrors('estado');
    }

    public function test_ciclo_pagado_genera_una_complementaria_de_comisiones(): void
    {
        Boleta::where('ciclo_id', $this->ciclo->id)->where('es_version_vigente', true)->update(['estado' => 'pagada']);
        $this->ciclo->update(['estado' => 'pagado']);
        $ana = $this->boletaVigente($this->ana);

        $this->withHeaders($this->headers)->getJson($this->url('/candidatos'))
            ->assertOk()->assertJsonPath('data.destino', 'complementaria');

        $respuesta = $this->withHeaders($this->headers)->postJson($this->url(), [
            'motivo' => 'Comisión ventas octubre',
            'comisiones' => [['boleta_id' => $ana->id, 'monto' => 500]],
        ])->assertOk()->assertJsonPath('data.destino', 'complementaria');

        $complementaria = PlanillaComplementaria::findOrFail($respuesta->json('data.complementaria_id'));
        $this->assertSame(1, $complementaria->detalles()->count());
        $this->assertSame($this->ana->id, $complementaria->detalles()->value('colaborador_id'));
        // Referencia en los TXT bancarios y nombre del archivo.
        $this->assertSame('COMISIONES OCT2026 L1', $complementaria->etiquetaPago());
        $this->assertSame('2026-10_LOTE1', $complementaria->sufijoArchivo());
    }

    private function boletaVigente(Colaborador $colaborador): Boleta
    {
        return Boleta::where('ciclo_id', $this->ciclo->id)->where('colaborador_id', $colaborador->id)->where('es_version_vigente', true)->firstOrFail();
    }

    private function url(string $sufijo = ''): string
    {
        return "/api/ciclos-remunerativos/{$this->ciclo->id}/comisiones{$sufijo}";
    }

    private function cubrirAsistencia(string $desde, string $hasta): void
    {
        $filas = [];
        foreach (Colaborador::where('empresa_id', $this->empresa->id)->pluck('id') as $colaboradorId) {
            for ($fecha = Carbon::parse($desde); $fecha->lte(Carbon::parse($hasta)); $fecha->addDay()) {
                $filas[] = [
                    'empresa_id' => $this->empresa->id, 'colaborador_id' => $colaboradorId, 'fecha' => $fecha->toDateString(),
                    'tipo_dia' => 'laborable_presencial', 'estado' => 'presente', 'procesado_at' => now(),
                    'created_at' => now(), 'updated_at' => now(),
                ];
            }
        }
        foreach (array_chunk($filas, 500) as $lote) {
            AsistenciaResultadoDiario::insert($lote);
        }
    }
}
