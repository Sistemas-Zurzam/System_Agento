<?php

namespace Tests\Feature\Modules\Nominas;

use App\Models\User;
use App\Modules\Asistencia\Models\AsistenciaHoraExtra;
use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Configuracion\Services\ParametroLaboralService;
use App\Modules\Nominas\Application\CalcularBoletaColaborador;
use App\Modules\Nominas\Domain\RetencionJudicialCalculator;
use App\Modules\Nominas\Models\CicloRemunerativo;
use App\Modules\Nominas\Models\ConceptoRemuneracion;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreaColaboradorDePrueba;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class RetencionJudicialTest extends TestCase
{
    use RefreshDatabase, CreaColaboradorDePrueba;

    public function test_calculadora_porcentaje_monto_fijo_y_tope_de_60(): void
    {
        $orden = fn ($tipo, $valor) => ['tipo' => $tipo, 'valor' => $valor, 'expediente' => '123-2026', 'beneficiario' => 'Menor'];

        $this->assertSame(1000.0, RetencionJudicialCalculator::calcular([$orden('porcentaje', 40)], 2500)['linea']['monto']);
        $this->assertSame(800.0, RetencionJudicialCalculator::calcular([$orden('monto_fijo', 800)], 2500)['linea']['monto']);

        $topado = RetencionJudicialCalculator::calcular([$orden('porcentaje', 40), $orden('monto_fijo', 600)], 2500);
        $this->assertSame(1500.0, $topado['linea']['monto']);
        $this->assertStringContainsString('60%', $topado['alerta']);

        $this->assertNull(RetencionJudicialCalculator::calcular([], 2500)['linea']);
    }

    public function test_api_registra_la_orden_y_la_boleta_la_descuenta_sobre_el_neto_de_ley(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20'));
        $this->seed(DatabaseSeeder::class);
        $empresa = Empresa::firstOrFail();
        app(ParametroLaboralService::class)->inicializarValoresPorDefecto($empresa);
        $ciclo = CicloRemunerativo::create(['empresa_id' => $empresa->id, 'nombre' => 'Diciembre', 'fecha_inicio' => '2026-12-01', 'fecha_fin' => '2026-12-31',
            'fecha_corte_asistencia' => '2026-12-27', 'fecha_pago' => '2026-12-31', 'estado' => 'abierto']);
        $colaborador = $this->crearColaborador($empresa, ['nombres' => 'Diego', 'apellidos' => 'Salazar', 'fecha_ingreso' => '2026-01-01']);
        $colaborador->remuneraciones()->update(['salario' => 3000]);

        $usuario = User::where('username', 'test.user')->firstOrFail();
        $this->withHeaders(['Authorization' => 'Bearer '.JWTAuth::fromUser($usuario)]);
        $url = "/api/colaboradores/{$colaborador->id}/retenciones-judiciales";

        $this->postJson($url, ['tipo' => 'porcentaje', 'valor' => 70, 'beneficiario' => 'Menor', 'expediente' => '1-2026', 'vigencia_desde' => '2026-11-01'])
            ->assertUnprocessable()->assertJsonValidationErrors('valor');
        $this->postJson($url, ['tipo' => 'porcentaje', 'valor' => 30, 'beneficiario' => 'Menor', 'expediente' => '1-2026', 'vigencia_desde' => '2026-11-01'])
            ->assertCreated()->assertJsonPath('data.vigente', true);
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data');

        $calculo = app(CalcularBoletaColaborador::class)->calcular($colaborador->fresh(), '2026-12-01', '2026-12-31', '2026-12-27', $ciclo->id, '2026-12-31');
        $egresos = collect($calculo['egresos']);
        $linea = $egresos->firstWhere('codigo', 'RETENCION_JUDICIAL');
        $this->assertNotNull($linea);
        $deLey = $egresos->whereIn('codigo', ['AFP_APORTE_OBLIGATORIO', 'AFP_PRIMA_SEGURO', 'AFP_COMISION', 'ONP', 'RENTA_5TA', 'DESCUENTO_TARDANZA', 'DESCUENTO_HORAS_INCOMPLETAS'])->sum('monto');
        $base = round(collect($calculo['ingresos'])->sum('monto') - $deLey, 2);
        $this->assertEqualsWithDelta(round($base * 0.30, 2), $linea['monto'], 0.01);
        $this->assertSame('0703', ConceptoRemuneracion::where('codigo', 'RETENCION_JUDICIAL')->value('codigo_plame'));

        // Fuera de vigencia: no se descuenta.
        DB::table('retenciones_judiciales')->update(['vigencia_hasta' => '2026-11-30']);
        $sin = app(CalcularBoletaColaborador::class)->calcular($colaborador->fresh(), '2026-12-01', '2026-12-31', '2026-12-27', $ciclo->id, '2026-12-31');
        $this->assertNull(collect($sin['egresos'])->firstWhere('codigo', 'RETENCION_JUDICIAL'));
    }

    public function test_revision_legal_avisa_feriado_trabajado_sin_aprobar_y_lista_retenciones(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20'));
        $this->seed(DatabaseSeeder::class);
        $empresa = Empresa::firstOrFail();
        app(ParametroLaboralService::class)->inicializarValoresPorDefecto($empresa);
        $ciclo = CicloRemunerativo::create(['empresa_id' => $empresa->id, 'nombre' => 'Diciembre', 'fecha_inicio' => '2026-12-01', 'fecha_fin' => '2026-12-31',
            'fecha_corte_asistencia' => '2026-12-27', 'fecha_pago' => '2026-12-31', 'estado' => 'abierto']);
        $colaborador = $this->crearColaborador($empresa, ['nombres' => 'Andrés', 'apellidos' => 'Paredes']);
        DB::table('asistencia_horas_extra')->insert(['empresa_id' => $empresa->id, 'colaborador_id' => $colaborador->id, 'fecha' => '2026-12-08',
            'minutos_observados' => 480, 'tasa' => '100', 'estado' => AsistenciaHoraExtra::ESTADO_PENDIENTE, 'origen' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('retenciones_judiciales')->insert(['empresa_id' => $empresa->id, 'colaborador_id' => $colaborador->id, 'tipo' => 'monto_fijo', 'valor' => 500,
            'beneficiario' => 'Menor', 'expediente' => '9-2026', 'vigencia_desde' => '2026-01-01', 'created_at' => now(), 'updated_at' => now()]);

        $usuario = User::where('username', 'test.user')->firstOrFail();
        $this->withHeaders(['Authorization' => 'Bearer '.JWTAuth::fromUser($usuario)]);
        $revisiones = collect($this->getJson("/api/ciclos-remunerativos/{$ciclo->id}/revision-legal")->assertOk()->json('revisiones'))->keyBy('clave');

        $this->assertSame('aviso', $revisiones['feriados_sin_aprobar']['estado']);
        $this->assertStringContainsString('08/12', $revisiones['feriados_sin_aprobar']['detalle']);
        $this->assertStringContainsString('Andrés Paredes', $revisiones['retencion_judicial']['detalle']);
        $this->assertArrayHasKey('plame', $revisiones->all());
    }
}
