<?php

namespace Tests\Feature\Modules\Nominas;

use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Configuracion\Services\ParametroLaboralService;
use App\Modules\Nominas\Application\Beneficios\ExportarTxtGratificacion;
use App\Modules\Nominas\Application\Beneficios\VariablesFueraPlanilla;
use App\Modules\Nominas\Models\BeneficioSocial;
use App\Modules\Nominas\Models\Boleta;
use App\Modules\Nominas\Models\BoletaConcepto;
use App\Modules\Nominas\Models\CicloRemunerativo;
use App\Modules\Nominas\Models\ConceptoRemuneracion;
use App\Modules\Nominas\Services\BeneficioSocialService;
use App\Modules\Nominas\Support\ParametrosVigentesResolver;
use App\Modules\Personas\Models\Colaborador;
use App\Modules\Personas\Models\ColaboradorCondicionLaboral;
use App\Modules\Personas\Models\ColaboradorRemuneracion;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\CreaColaboradorDePrueba;
use Tests\TestCase;

/**
 * Gratificación de diciembre calculada por fechas (criterio del Excel de
 * RR.HH. de LIVEX, dic-2026): meses completos desde el ingreso aunque Agento
 * no tenga las planillas de esos meses, sueldo vigente al cierre, 50% en
 * pequeña empresa y 9% de bonificación extraordinaria. Datos ficticios.
 */
class GratificacionCalculoTest extends TestCase
{
    use CreaColaboradorDePrueba, RefreshDatabase;

    private Empresa $empresa;

    /** @var array<string, CicloRemunerativo> */
    private array $ciclos = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 09:00:00');
        ParametrosVigentesResolver::limpiarCache();
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::factory()->create(['regimen_laboral' => 'Pequeña Empresa', 'inscrita_remype' => true, 'fecha_inscripcion_remype' => '2026-08-28']);
        app(ParametroLaboralService::class)->inicializarValoresPorDefecto($this->empresa);
        // Agento empezó en agosto: no hay planilla de julio ni (todavía) de diciembre.
        foreach (['08', '09', '10', '11'] as $mes) {
            $fin = "2026-$mes-".cal_days_in_month(CAL_GREGORIAN, (int) $mes, 2026);
            $this->ciclos[$mes] = CicloRemunerativo::create(['empresa_id' => $this->empresa->id, 'nombre' => "Mes $mes", 'periodicidad' => 'mensual',
                'fecha_inicio' => "2026-$mes-01", 'fecha_fin' => $fin, 'fecha_corte_asistencia' => $fin, 'fecha_pago' => $fin, 'estado' => 'pagado']);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, array<string, float>>  $variables  codigo => [mes => monto] */
    private function colaborador(string $nombre, string $ingreso, float $sueldo, array $variables = [], array $atributos = []): Colaborador
    {
        $c = $this->crearColaborador($this->empresa, ['nombres' => $nombre, 'apellidos' => 'Prueba', 'fecha_ingreso' => $ingreso, 'regimen_laboral' => 'Pequeña Empresa', ...$atributos]);
        $c->remuneraciones()->update(['salario' => $sueldo, 'vigencia_desde' => $ingreso]);
        $c->condicionesLaborales()->delete();
        ColaboradorCondicionLaboral::create(['colaborador_id' => $c->id, 'regimen_laboral' => 'Pequeña Empresa', 'vigencia_desde' => $ingreso]);

        foreach ($this->ciclos as $mes => $ciclo) {
            if ($ciclo->fecha_fin->lt($c->fecha_ingreso)) {
                continue;
            }
            $b = Boleta::create(['ciclo_id' => $ciclo->id, 'empresa_id' => $this->empresa->id, 'colaborador_id' => $c->id, 'version' => 1, 'es_version_vigente' => true,
                'regimen_laboral_snapshot' => 'Pequeña Empresa', 'sueldo_basico_snapshot' => $sueldo, 'dias_pagados' => 30, 'total_ingresos' => $sueldo, 'total_egresos' => 0,
                'total_aportaciones' => 0, 'neto_a_pagar' => $sueldo, 'estado' => 'pagada', 'snapshot_parametros_version' => 't', 'snapshot_reglas_version' => 't', 'calculado_at' => now()]);
            $this->linea($b, 'SUELDO_BASICO', $sueldo);
            foreach ($variables as $codigo => $porMes) {
                if (isset($porMes[$mes])) {
                    $this->linea($b, $codigo, $porMes[$mes]);
                }
            }
        }

        return $c;
    }

    private function linea(Boleta $b, string $codigo, float $monto): void
    {
        BoletaConcepto::create(['boleta_id' => $b->id, 'concepto_id' => ConceptoRemuneracion::where('codigo', $codigo)->firstOrFail()->id, 'tipo' => 'ingreso',
            'es_remunerativo_laboral' => true, 'afecta_renta_5ta' => true, 'monto' => $monto]);
    }

    /** @return array<string, array<string, mixed>> fila por nombre */
    private function filas(): array
    {
        return collect(app(BeneficioSocialService::class)->resumen($this->empresa, 'gratificacion_diciembre', 2026)['colaboradores'])
            ->keyBy(fn ($f) => explode(' ', $f['colaborador'])[0])->all();
    }

    public function test_cuenta_los_seis_meses_con_el_sueldo_vigente_aunque_falten_planillas(): void
    {
        $c = $this->colaborador('Michael', '2026-01-01', 1130);
        ColaboradorRemuneracion::create(['colaborador_id' => $c->id, 'salario' => 1230, 'moneda_salario' => 'PEN', 'periodicidad_pago' => 'mensual', 'vigencia_desde' => '2026-10-01']);

        $f = $this->filas()['Michael'];

        // 1,230 × 6/6 × 50% = 615.00; 9% = 55.35 (Excel: 670.35)
        $this->assertSame('calculado', $f['estado'], implode(' | ', $f['alertas']));
        $this->assertSame(6, $f['meses']);
        $this->assertSame(180, $f['dias_computables']);
        $this->assertSame(1230.0, $f['sueldo_basico']);
        $this->assertSame(615.0, $f['bruta']);
        $this->assertSame(55.35, $f['bonificacion_extraordinaria']);
        $this->assertSame(670.35, $f['neta']);
    }

    public function test_la_bonificacion_nocturna_se_promedia_si_se_percibio_tres_meses_y_no_deja_observada_la_fila(): void
    {
        $this->colaborador('Nora', '2026-01-01', 1200, ['BONIFICACION_NOCTURNA' => ['08' => 120, '09' => 120, '10' => 120]]);
        $this->colaborador('Noel', '2026-01-01', 1200, ['BONIFICACION_NOCTURNA' => ['10' => 120, '11' => 120]]);

        $f = $this->filas();

        $this->assertSame('calculado', $f['Nora']['estado'], implode(' | ', $f['Nora']['alertas']));
        $this->assertSame(60.0, $f['Nora']['variables']['BONIFICACION_NOCTURNA']['incluido']); // 360 / 6
        $this->assertSame(630.0, $f['Nora']['bruta']); // (1,200 + 60) × 50%
        $this->assertSame(0.0, $f['Noel']['variables']['BONIFICACION_NOCTURNA']['incluido']);
        $this->assertSame(600.0, $f['Noel']['bruta']);
    }

    public function test_el_mes_de_ingreso_solo_cuenta_si_empezo_el_dia_uno(): void
    {
        $this->colaborador('Andrea', '2026-07-07', 1300);
        $this->colaborador('Adrian', '2026-08-05', 1300);
        $this->colaborador('Lisbeth', '2026-09-02', 1400);
        $this->colaborador('Brisa', '2026-11-01', 1400);

        $filas = $this->filas();

        $this->assertSame(5, $filas['Andrea']['meses']);   // agosto a diciembre
        $this->assertSame(541.67, $filas['Andrea']['bruta']); // 1,300 × 5/6 × 50%
        $this->assertSame(4, $filas['Adrian']['meses']);   // setiembre a diciembre
        $this->assertSame(433.33, $filas['Adrian']['bruta']); // Excel: 433.33 + 39.00
        $this->assertSame(39.0, $filas['Adrian']['bonificacion_extraordinaria']);
        $this->assertSame(3, $filas['Lisbeth']['meses']);  // octubre a diciembre
        $this->assertSame(350.0, $filas['Lisbeth']['bruta']);
        $this->assertSame(2, $filas['Brisa']['meses']);
    }

    public function test_promedia_horas_extra_y_comisiones_percibidas_en_tres_meses_o_mas(): void
    {
        // Horas extra de distinto tipo en 3 meses distintos: cuentan como una sola variable.
        $this->colaborador('Giovanny', '2026-06-01', 1400, ['HE_100' => ['08' => 60], 'HE_25' => ['09' => 60], 'HE_35' => ['10' => 60]]);
        $this->colaborador('Noelia', '2026-06-01', 1400, ['HE_25' => ['10' => 200, '11' => 100]]);

        $filas = $this->filas();

        // (1,400 × 6/6 + 180/6) × 50% = 715.00
        $this->assertSame(30.0, $filas['Giovanny']['conceptos']['HORAS_EXTRA']);
        $this->assertSame(715.0, $filas['Giovanny']['bruta']);
        // Solo dos meses con horas extra: no entran al promedio.
        $this->assertArrayNotHasKey('HORAS_EXTRA', $filas['Noelia']['conceptos']);
        $this->assertSame(700.0, $filas['Noelia']['bruta']);
    }

    public function test_con_menos_de_seis_meses_se_prorratea_toda_la_base_imponible(): void
    {
        // Ingresó el 10/08: cuenta setiembre a diciembre (4 meses).
        $this->colaborador('Jose', '2026-08-10', 1400, ['HE_100' => ['08' => 60, '09' => 60, '10' => 60]]);

        $f = $this->filas()['Jose'];

        // Excel de RR.HH.: (1,400 + 180/6) × 4/6 = 953.33 × 50% = 476.67; 9% = 42.90
        $this->assertSame(4, $f['meses']);
        $this->assertSame(1430.0, $f['base_computable']);
        $this->assertSame(953.33, $f['gratificacion_100']);
        $this->assertSame(476.67, $f['bruta']);
        $this->assertSame(42.9, $f['bonificacion_extraordinaria']);
        $this->assertSame(519.57, $f['neta']);
    }

    public function test_las_horas_extra_de_julio_registradas_fuera_de_planilla_completan_el_promedio(): void
    {
        $c = $this->colaborador('Eros', '2026-04-16', 1400, ['HE_100' => ['08' => 93.33, '09' => 93.33]]);
        $servicio = app(VariablesFueraPlanilla::class);

        // Sin julio: solo 2 meses con horas extra, no entran al promedio.
        $this->assertArrayNotHasKey('HORAS_EXTRA', $this->filas()['Eros']['conceptos']);

        $servicio->registrar($this->empresa, ['tipo' => 'gratificacion_diciembre', 'anio' => 2026, 'colaborador_id' => $c->id,
            'mes' => '2026-07', 'codigo' => 'HORAS_EXTRA', 'monto' => 186.66, 'motivo' => 'Feriados 28 y 29/07 pagados antes de Agento'], 1);

        $f = $this->filas()['Eros'];
        // (93.33 + 93.33 + 186.66) / 6 = 62.22; (1,400 + 62.22) × 50% = 731.11
        $this->assertSame(62.22, $f['conceptos']['HORAS_EXTRA']);
        $this->assertSame(186.66, $f['variables']['HORAS_EXTRA']['fuera_planilla']);
        $this->assertSame(731.11, $f['bruta']);
    }

    public function test_una_comision_registrada_fuera_de_planilla_se_promedia_aunque_sean_dos_meses(): void
    {
        // Caso Briceño: comisión de setiembre en Agento + julio registrado por RR.HH.
        $c = $this->colaborador('Eros', '2026-04-16', 1400, ['COMISION' => ['09' => 480]]);
        app(VariablesFueraPlanilla::class)->registrar($this->empresa, ['tipo' => 'gratificacion_diciembre', 'anio' => 2026, 'colaborador_id' => $c->id,
            'mes' => '2026-07', 'codigo' => 'COMISION', 'monto' => 453.78, 'motivo' => 'Comisión de julio pagada antes de Agento'], 1);

        $f = $this->filas()['Eros'];

        // (480 + 453.78) / 6 = 155.63, como en el Excel de RR.HH.
        $this->assertSame(155.63, $f['conceptos']['COMISION']);
    }

    public function test_no_se_registran_montos_fuera_del_semestre(): void
    {
        $c = $this->colaborador('Eros', '2026-04-16', 1400);

        $this->expectException(ValidationException::class);
        app(VariablesFueraPlanilla::class)->registrar($this->empresa, ['tipo' => 'gratificacion_diciembre', 'anio' => 2026, 'colaborador_id' => $c->id,
            'mes' => '2026-06', 'codigo' => 'COMISION', 'monto' => 100, 'motivo' => 'Fuera del semestre'], 1);
    }

    public function test_no_se_registran_montos_de_meses_anteriores_al_ingreso(): void
    {
        $c = $this->colaborador('Jose', '2026-08-10', 1400);

        $this->expectException(ValidationException::class);
        app(VariablesFueraPlanilla::class)->registrar($this->empresa, ['tipo' => 'gratificacion_diciembre', 'anio' => 2026, 'colaborador_id' => $c->id,
            'mes' => '2026-07', 'codigo' => 'COMISION', 'monto' => 100, 'motivo' => 'Antes del ingreso'], 1);
    }

    public function test_no_entran_cesados_ni_locadores(): void
    {
        $this->colaborador('Activo', '2026-02-01', 1400);
        $this->colaborador('Cesado', '2026-02-01', 1400, [], ['fecha_cese' => '2026-09-30', 'activo' => false]);
        $this->colaborador('Locador', '2026-02-01', 1400, [], ['tipo_trabajador' => 'locador']);

        $this->assertSame(['Activo'], array_keys($this->filas()));
    }

    public function test_el_txt_del_banco_paga_el_neto_a_la_cuenta_de_haberes(): void
    {
        $this->colaborador('Michael', '2026-01-01', 1230, [], ['cci' => '00211300123456789012']);
        $beneficio = app(BeneficioSocialService::class)->calcular($this->empresa, 'gratificacion_diciembre', 2026, 1);

        $boletas = app(ExportarTxtGratificacion::class)->boletasDePago($this->empresa, $beneficio, ExportarTxtGratificacion::NETCASH);

        $this->assertCount(1, $boletas);
        $this->assertSame('670.35', (string) $boletas->first()->neto_a_pagar);
        $this->assertSame('00211300123456789012', $boletas->first()->datosPago->cci_snapshot);
    }

    public function test_el_txt_del_banco_no_se_genera_si_falta_una_cuenta(): void
    {
        $this->colaborador('Michael', '2026-01-01', 1230, [], ['cci' => null, 'banco_id' => null, 'numero_cuenta' => null]);
        $beneficio = app(BeneficioSocialService::class)->calcular($this->empresa, 'gratificacion_diciembre', 2026, 1);

        $this->expectException(ValidationException::class);
        app(ExportarTxtGratificacion::class)->boletasDePago($this->empresa, $beneficio, ExportarTxtGratificacion::TELECREDITO);
    }

    public function test_al_calcular_guarda_la_bonificacion_y_se_puede_marcar_como_pagada(): void
    {
        $this->colaborador('Michael', '2026-01-01', 1230);
        $servicio = app(BeneficioSocialService::class);

        $beneficio = $servicio->calcular($this->empresa, 'gratificacion_diciembre', 2026, 1);
        $detalle = $beneficio->detalles->first();
        $this->assertSame('615.00', (string) $detalle->bruta);
        $this->assertSame('55.35', (string) $detalle->bonificacion_extraordinaria);
        $this->assertSame('670.35', (string) $detalle->neta);

        $servicio->marcarPagado($this->empresa, $beneficio, 1, 'OP-123');
        $this->assertSame('pagado', BeneficioSocial::find($beneficio->id)->estado);
    }
}
