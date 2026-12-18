<?php

namespace Tests\Feature\Modules\Nominas;

use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Configuracion\Services\ParametroLaboralService;
use App\Modules\Nominas\Application\CalcularBoletaColaborador;
use App\Modules\Nominas\Models\CicloRemunerativo;
use App\Modules\Nominas\Support\TramosSueldoMes;
use App\Modules\Personas\Models\Colaborador;
use App\Modules\Personas\Models\ColaboradorRemuneracion;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\CreaColaboradorDePrueba;
use Tests\TestCase;

/**
 * Cambio de sueldo a mitad de mes (cambio de puesto el 18/12): el básico se
 * paga por tramos y no el mes entero con el último sueldo. Datos ficticios.
 */
class SueldoPorTramosTest extends TestCase
{
    use CreaColaboradorDePrueba, RefreshDatabase;

    private function colaborador(float $sueldo, string $ingreso = '2026-01-01'): Colaborador
    {
        $c = $this->crearColaborador(Empresa::firstOrFail(), ['nombres' => 'Rosa', 'apellidos' => 'Prueba', 'fecha_ingreso' => $ingreso]);
        $c->remuneraciones()->update(['salario' => $sueldo, 'vigencia_desde' => $ingreso]);

        return $c;
    }

    private function nuevoSueldo(Colaborador $c, float $sueldo, string $desde): void
    {
        ColaboradorRemuneracion::create(['colaborador_id' => $c->id, 'salario' => $sueldo, 'moneda_salario' => 'PEN', 'periodicidad_pago' => 'mensual', 'vigencia_desde' => $desde]);
    }

    public function test_tramos_con_mes_comercial_de_30_dias(): void
    {
        $this->seed(DatabaseSeeder::class);
        $c = $this->colaborador(2000);
        $this->nuevoSueldo($c, 1500, '2026-12-18');

        $r = TramosSueldoMes::resolver($c->id, '2026-12-01', '2026-12-31');

        // 2,000 × 17/30 = 1,133.33 + 1,500 × 13/30 = 650.00
        $this->assertSame([17, 13], array_column($r['tramos'], 'dias'));
        $this->assertSame(1783.33, $r['sueldo_ponderado']);
    }

    public function test_febrero_completa_30_dias_y_un_solo_sueldo_no_genera_tramos(): void
    {
        $this->seed(DatabaseSeeder::class);
        $c = $this->colaborador(3000);
        $this->nuevoSueldo($c, 3600, '2027-02-15');

        $febrero = TramosSueldoMes::resolver($c->id, '2027-02-01', '2027-02-28');
        $this->assertSame([14, 16], array_column($febrero['tramos'], 'dias'));
        $this->assertSame(3320.0, $febrero['sueldo_ponderado']); // 3,000 × 14/30 + 3,600 × 16/30

        $this->assertNull(TramosSueldoMes::resolver($c->id, '2027-03-01', '2027-03-31'));
        // Un ciclo que no es de mes calendario completo no se prorratea.
        $this->assertNull(TramosSueldoMes::resolver($c->id, '2027-02-08', '2027-02-21'));
    }

    public function test_la_boleta_paga_el_basico_por_tramos(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20'));
        $this->seed(DatabaseSeeder::class);
        $empresa = Empresa::firstOrFail();
        app(ParametroLaboralService::class)->inicializarValoresPorDefecto($empresa);
        $ciclo = CicloRemunerativo::create(['empresa_id' => $empresa->id, 'nombre' => 'Diciembre', 'fecha_inicio' => '2026-12-01', 'fecha_fin' => '2026-12-31',
            'fecha_corte_asistencia' => '2026-12-27', 'fecha_pago' => '2026-12-31', 'estado' => 'abierto']);
        $c = $this->colaborador(2000);
        $this->nuevoSueldo($c, 1500, '2026-12-18');

        $calculo = app(CalcularBoletaColaborador::class)->calcular($c->fresh(), '2026-12-01', '2026-12-31', '2026-12-27', $ciclo->id, '2026-12-31');

        $basico = collect($calculo['ingresos'])->firstWhere('codigo', 'SUELDO_BASICO');
        $this->assertSame(1783.33, (float) $basico['monto']);
        $this->assertStringContainsString('Sueldo por tramos', $basico['formula_texto']);
        $this->assertSame(1783.33, (float) $calculo['sueldo_basico']);
        $this->assertNotEmpty(array_filter($calculo['alertas'], fn ($a) => str_contains($a, 'Cambio de sueldo dentro del mes')));
    }
}
