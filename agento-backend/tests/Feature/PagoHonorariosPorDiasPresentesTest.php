<?php

namespace Tests\Feature;

use App\Modules\Asistencia\Models\AsistenciaHoraExtra;
use App\Modules\Asistencia\Models\AsistenciaResultadoDiario;
use App\Modules\Configuracion\Models\ParametroLaboralDefinicion;
use App\Modules\Configuracion\Models\ParametroLaboralValor;
use App\Modules\Nominas\Application\CalcularReciboHonorarios;
use App\Modules\Nominas\Models\CicloRemunerativo;
use App\Modules\Nominas\Models\ConceptoRemuneracion;
use App\Modules\Nominas\Services\CicloRemunerativoService;
use App\Modules\Personas\Models\Colaborador;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreaColaboradorDePrueba;
use Tests\TestCase;

class PagoHonorariosPorDiasPresentesTest extends TestCase
{
    use RefreshDatabase, CreaColaboradorDePrueba;

    public function test_feriado_trabajado_se_incluye_automaticamente_en_el_recibo_del_locador(): void
    {
        $this->seed(DatabaseSeeder::class);
        $colaborador = $this->crearColaborador(atributos: [
            'tipo_contrato' => 'locacion_servicios',
            'regimen_laboral' => 'Locacion de Servicios',
            'fecha_ingreso' => '2026-10-01',
        ]);
        $colaborador->remuneraciones()->update(['salario' => 2800, 'vigencia_desde' => '2026-10-01']);
        foreach (['renta_4ta_tasa' => 8, 'renta_4ta_umbral' => 3500] as $clave => $valor) {
            ParametroLaboralValor::create([
                'empresa_id' => $colaborador->empresa_id,
                'definicion_id' => ParametroLaboralDefinicion::where('clave', $clave)->value('id'),
                'regimen_laboral' => 'Locacion de Servicios',
                'vigencia_desde' => '2026-10-01',
                'valor' => $valor,
                'motivo' => 'Configuración de prueba',
            ]);
        }
        AsistenciaResultadoDiario::create([
            'empresa_id' => $colaborador->empresa_id,
            'colaborador_id' => $colaborador->id,
            'fecha' => '2026-10-08',
            'tipo_dia' => 'feriado',
            // Es el estado que ProcesarAsistenciaDiaria asigna a feriados
            // trabajados, no "presente".
            'estado' => 'feriado',
            'minutos_trabajados' => 480,
            'procesado_at' => now(),
        ]);

        $resultado = app(CalcularReciboHonorarios::class)->calcular(
            $colaborador, '2026-10-01', '2026-10-31', '2026-10-27',
        );

        $lineaFeriado = collect($resultado['ingresos'])->firstWhere('codigo', 'HONORARIO_FERIADO_TRABAJADO');
        $this->assertSame(93.33, $lineaFeriado['monto']);
        $this->assertStringContainsString('2026-10-08', $lineaFeriado['formula_texto']);
        $this->assertSame(2893.33, $resultado['total_ingresos']);
    }

    public function test_feriado_con_entrada_y_salida_de_un_locador_sin_control_de_horario_se_paga(): void
    {
        $colaborador = $this->crearLocadorDeOctubre();
        // Así guarda ProcesarAsistenciaDiaria un día sin control de horario:
        // presente, con marcaciones, pero con minutos_trabajados en 0.
        AsistenciaResultadoDiario::create([
            'empresa_id' => $colaborador->empresa_id,
            'colaborador_id' => $colaborador->id,
            'fecha' => '2026-10-08',
            'tipo_dia' => 'no_sujeto_control',
            'estado' => 'presente',
            'entrada_at' => '2026-10-08 09:20:00',
            'salida_at' => '2026-10-08 13:49:00',
            'minutos_trabajados' => 0,
            'procesado_at' => now(),
        ]);

        $resultado = app(CalcularReciboHonorarios::class)->calcular(
            $colaborador, '2026-10-01', '2026-10-31', '2026-10-27',
        );

        $lineaFeriado = collect($resultado['ingresos'])->firstWhere('codigo', 'HONORARIO_FERIADO_TRABAJADO');
        $this->assertSame(93.33, $lineaFeriado['monto']);
        $this->assertStringContainsString('2026-10-08', $lineaFeriado['formula_texto']);
        $this->assertSame(2893.33, $resultado['total_ingresos']);
    }

    public function test_feriado_con_solo_entrada_de_un_locador_sin_control_de_horario_no_se_paga(): void
    {
        $colaborador = $this->crearLocadorDeOctubre();
        AsistenciaResultadoDiario::create([
            'empresa_id' => $colaborador->empresa_id,
            'colaborador_id' => $colaborador->id,
            'fecha' => '2026-10-08',
            'tipo_dia' => 'no_sujeto_control',
            'estado' => 'presente',
            'entrada_at' => '2026-10-08 09:20:00',
            'salida_at' => null,
            'minutos_trabajados' => 0,
            'procesado_at' => now(),
        ]);

        $resultado = app(CalcularReciboHonorarios::class)->calcular(
            $colaborador, '2026-10-01', '2026-10-31', '2026-10-27',
        );

        $this->assertNull(collect($resultado['ingresos'])->firstWhere('codigo', 'HONORARIO_FERIADO_TRABAJADO'));
    }

    public function test_feriado_trabajado_antes_de_la_vigencia_del_honorario_usa_el_honorario_del_periodo(): void
    {
        $colaborador = $this->crearLocadorDeOctubre();
        $colaborador->update(['fecha_ingreso' => '2026-10-08']);
        $colaborador->remuneraciones()->update(['salario' => 1300, 'vigencia_desde' => '2026-10-28']);
        AsistenciaResultadoDiario::create([
            'empresa_id' => $colaborador->empresa_id,
            'colaborador_id' => $colaborador->id,
            'fecha' => '2026-10-08',
            'tipo_dia' => 'laborable_presencial',
            'estado' => 'presente',
            'entrada_at' => '2026-10-08 10:52:00',
            'salida_at' => '2026-10-08 20:03:00',
            'minutos_trabajados' => 550,
            'procesado_at' => now(),
        ]);

        $resultado = app(CalcularReciboHonorarios::class)->calcular(
            $colaborador->fresh(), '2026-10-01', '2026-10-31', '2026-10-27',
        );

        $lineaFeriado = collect($resultado['ingresos'])->firstWhere('codigo', 'HONORARIO_FERIADO_TRABAJADO');
        $this->assertNotNull($lineaFeriado);
        $this->assertSame(43.33, $lineaFeriado['monto']);
        $this->assertSame(1300.0, $lineaFeriado['base_utilizada']);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['BONIFICACION'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['BONIFICACION_NOCTURNA'])]
    public function test_bonificacion_manual_se_suma_al_servicio_de_un_locador(string $codigo): void
    {
        $this->seed(DatabaseSeeder::class);
        $colaborador = $this->crearColaborador(atributos: [
            'tipo_contrato' => 'locacion_servicios',
            'regimen_laboral' => 'Locacion de Servicios',
            'fecha_ingreso' => '2026-09-01',
        ]);
        $colaborador->remuneraciones()->update(['salario' => 1800, 'vigencia_desde' => '2026-09-01']);
        foreach (['renta_4ta_tasa' => 8, 'renta_4ta_umbral' => 3500] as $clave => $valor) {
            ParametroLaboralValor::create([
                'empresa_id' => $colaborador->empresa_id,
                'definicion_id' => ParametroLaboralDefinicion::where('clave', $clave)->value('id'),
                'regimen_laboral' => 'Locacion de Servicios',
                'vigencia_desde' => '2026-09-01',
                'valor' => $valor,
                'motivo' => 'Configuración de prueba',
            ]);
        }
        $ciclo = CicloRemunerativo::create([
            'empresa_id' => $colaborador->empresa_id, 'nombre' => 'Septiembre 2026',
            'fecha_inicio' => '2026-09-01', 'fecha_fin' => '2026-09-30',
            'fecha_corte_asistencia' => '2026-09-30', 'fecha_pago' => '2026-09-30', 'estado' => 'abierto',
        ]);
        app(CicloRemunerativoService::class)->registrarConcepto(
            $colaborador->empresa,
            $ciclo,
            $colaborador,
            [
                'concepto_id' => ConceptoRemuneracion::where('codigo', $codigo)->value('id'),
                'monto' => 500,
                'motivo' => 'Bono por cumplimiento',
            ],
            \App\Models\User::firstOrFail()->id,
        );

        $resultado = app(CalcularReciboHonorarios::class)->calcular(
            $colaborador, '2026-09-01', '2026-09-30', '2026-09-30', $ciclo->id,
        );

        $this->assertSame(2300.0, $resultado['total_ingresos']);
        $this->assertSame(2300.0, $resultado['neto_a_pagar']);
        $this->assertSame(500.0, collect($resultado['ingresos'])->firstWhere('codigo', $codigo)['monto']);
    }

    /** Caso contrastado con el recibo emitido en SUNAT: total 6,942.13, retención 555.37, neto 6,386.76. */
    public function test_la_retencion_de_4ta_se_calcula_sobre_el_total_del_recibo(): void
    {
        [$colaborador, $ciclo] = $this->locadorDeDiciembre(5000);
        foreach (['2026-12-08', '2026-12-09'] as $feriado) {
            $this->resultadoDiario($colaborador, $feriado, ['tipo_dia' => 'feriado', 'estado' => 'feriado', 'minutos_trabajados' => 480]);
        }
        $this->resultadoDiario($colaborador, '2026-12-10', ['tipo_dia' => 'laborable', 'estado' => 'falta', 'minutos_trabajados' => 0]);
        $laborable = $this->resultadoDiario($colaborador, '2026-12-03', ['tipo_dia' => 'laborable', 'estado' => 'presente', 'minutos_trabajados' => 480]);
        foreach (['25' => 2062, '35' => 2518] as $tasa => $minutos) { // 34.37 h y 41.97 h
            AsistenciaHoraExtra::create([
                'empresa_id' => $colaborador->empresa_id, 'colaborador_id' => $colaborador->id, 'resultado_diario_id' => $laborable->id,
                'fecha' => '2026-12-03', 'tasa' => (string) $tasa, 'minutos_observados' => $minutos, 'minutos_aprobados' => $minutos,
                'estado' => AsistenciaHoraExtra::ESTADO_APROBADO,
            ]);
        }
        $this->registrarConcepto($colaborador, $ciclo, 'ADELANTO_SUELDO', 300);

        $recibo = $this->calcularDiciembre($colaborador, $ciclo);
        $retencion = collect($recibo['egresos'])->firstWhere('codigo', 'RETENCION_RENTA_4TA');

        $this->assertSame(7408.8, $recibo['total_ingresos']);
        $this->assertSame(6942.13, $retencion['base_utilizada']);
        $this->assertSame(555.37, $retencion['monto']);
        $this->assertSame(6386.76, $recibo['neto_a_pagar']);
    }

    public function test_el_umbral_de_4ta_mira_el_total_del_servicio_y_el_adelanto_no_libra_de_la_retencion(): void
    {
        [$colaborador, $ciclo] = $this->locadorDeDiciembre(3600);
        $this->registrarConcepto($colaborador, $ciclo, 'ADELANTO_SUELDO', 300);
        $retencion = collect($this->calcularDiciembre($colaborador, $ciclo)['egresos'])->firstWhere('codigo', 'RETENCION_RENTA_4TA');
        $this->assertSame(264.0, $retencion['monto']); // 3,300 × 8%

        // Una falta sí reduce el servicio: 3,600 − 120 = 3,480, por debajo del umbral.
        $this->resultadoDiario($colaborador, '2026-12-10', ['tipo_dia' => 'laborable', 'estado' => 'falta', 'minutos_trabajados' => 0]);
        $retencion = collect($this->calcularDiciembre($colaborador, $ciclo)['egresos'])->firstWhere('codigo', 'RETENCION_RENTA_4TA');
        $this->assertSame(0.0, $retencion['monto']);
    }

    public function test_una_compra_de_mercaderia_no_reduce_la_base_de_la_retencion_de_4ta(): void
    {
        [$colaborador, $ciclo] = $this->locadorDeDiciembre(5000);
        $this->registrarConcepto($colaborador, $ciclo, 'DESCUENTO_COMPRA_MERCADERIA', 200);

        $recibo = $this->calcularDiciembre($colaborador, $ciclo);

        $this->assertSame(400.0, collect($recibo['egresos'])->firstWhere('codigo', 'RETENCION_RENTA_4TA')['monto']);
        $this->assertSame(4400.0, $recibo['neto_a_pagar']);
    }

    /** @return array{0: Colaborador, 1: CicloRemunerativo} */
    private function locadorDeDiciembre(float $honorario): array
    {
        $this->seed(DatabaseSeeder::class);
        $colaborador = $this->crearColaborador(atributos: [
            'tipo_contrato' => 'locacion_servicios', 'regimen_laboral' => 'Locacion de Servicios', 'fecha_ingreso' => '2026-09-01',
        ]);
        $colaborador->remuneraciones()->update(['salario' => $honorario, 'vigencia_desde' => '2026-09-01']);
        foreach (['renta_4ta_tasa' => 8, 'renta_4ta_umbral' => 3500] as $clave => $valor) {
            ParametroLaboralValor::create([
                'empresa_id' => $colaborador->empresa_id,
                'definicion_id' => ParametroLaboralDefinicion::where('clave', $clave)->value('id'),
                'regimen_laboral' => 'Locacion de Servicios', 'vigencia_desde' => '2026-09-01', 'valor' => $valor, 'motivo' => 'Configuración de prueba',
            ]);
        }
        $ciclo = CicloRemunerativo::create([
            'empresa_id' => $colaborador->empresa_id, 'nombre' => 'Diciembre 2026', 'fecha_inicio' => '2026-12-01', 'fecha_fin' => '2026-12-31',
            'fecha_corte_asistencia' => '2026-12-31', 'fecha_pago' => '2026-12-31', 'estado' => 'abierto',
        ]);

        return [$colaborador, $ciclo];
    }

    private function resultadoDiario(Colaborador $colaborador, string $fecha, array $datos): AsistenciaResultadoDiario
    {
        return AsistenciaResultadoDiario::create(['empresa_id' => $colaborador->empresa_id, 'colaborador_id' => $colaborador->id,
            'fecha' => $fecha, 'procesado_at' => now(), ...$datos]);
    }

    private function registrarConcepto(Colaborador $colaborador, CicloRemunerativo $ciclo, string $codigo, float $monto): void
    {
        app(CicloRemunerativoService::class)->registrarConcepto($colaborador->empresa, $ciclo, $colaborador,
            ['concepto_id' => ConceptoRemuneracion::where('codigo', $codigo)->value('id'), 'monto' => $monto], \App\Models\User::firstOrFail()->id);
    }

    private function calcularDiciembre(Colaborador $colaborador, CicloRemunerativo $ciclo): array
    {
        return app(CalcularReciboHonorarios::class)->calcular($colaborador->fresh(), '2026-12-01', '2026-12-31', '2026-12-31', $ciclo->id);
    }

    public function test_locador_con_honorario_vigente_despues_del_corte_y_dentro_del_mes_pagado_no_se_omite(): void
    {
        $this->seed(DatabaseSeeder::class);
        $colaborador = $this->crearColaborador(atributos: [
            'tipo_contrato' => 'locacion_servicios',
            'regimen_laboral' => 'Locacion de Servicios',
            'fecha_ingreso' => '2026-10-28',
        ]);
        $colaborador->remuneraciones()->update([
            'salario' => 1400,
            'vigencia_desde' => '2026-10-28',
        ]);
        foreach (['renta_4ta_tasa' => 8, 'renta_4ta_umbral' => 3500] as $clave => $valor) {
            ParametroLaboralValor::create([
                'empresa_id' => $colaborador->empresa_id,
                'definicion_id' => ParametroLaboralDefinicion::where('clave', $clave)->value('id'),
                'regimen_laboral' => 'Locacion de Servicios',
                'vigencia_desde' => '2026-10-01',
                'valor' => $valor,
                'motivo' => 'Configuración de prueba',
            ]);
        }

        $resultado = app(CalcularReciboHonorarios::class)->calcular(
            $colaborador, '2026-10-01', '2026-10-31', '2026-10-27',
        );

        $this->assertSame(1400.0, $resultado['sueldo_basico']);
        $this->assertGreaterThan(0, $resultado['ingresos'][0]['monto']);
        $this->assertSame('HONORARIO_BRUTO', $resultado['ingresos'][0]['codigo']);
    }

    public function test_un_locador_por_dias_presentes_cobra_solo_las_asistencias_reales(): void
    {
        $this->seed(DatabaseSeeder::class);
        $colaborador = $this->crearColaborador(atributos: [
            'tipo_contrato' => 'locacion_servicios',
            'regimen_laboral' => 'Locacion de Servicios',
            'fecha_ingreso' => '2026-09-01',
        ]);
        $colaborador->remuneraciones()->update([
            'salario' => 1800,
            'modo_calculo_honorarios' => 'por_dias_presentes',
        ]);
        foreach (['renta_4ta_tasa' => 8, 'renta_4ta_umbral' => 3500] as $clave => $valor) {
            ParametroLaboralValor::create([
                'empresa_id' => $colaborador->empresa_id,
                'definicion_id' => ParametroLaboralDefinicion::where('clave', $clave)->value('id'),
                'regimen_laboral' => 'Locacion de Servicios',
                'vigencia_desde' => '2026-09-01',
                'valor' => $valor,
                'motivo' => 'Configuración de prueba',
            ]);
        }

        foreach (['2026-09-12', '2026-09-18', '2026-09-19'] as $fecha) {
            AsistenciaResultadoDiario::create([
                'empresa_id' => $colaborador->empresa_id,
                'colaborador_id' => $colaborador->id,
                'fecha' => $fecha,
                'tipo_dia' => 'laborable_presencial',
                'estado' => 'presente',
                'procesado_at' => now(),
            ]);
        }
        AsistenciaResultadoDiario::create([
            'empresa_id' => $colaborador->empresa_id,
            'colaborador_id' => $colaborador->id,
            'fecha' => '2026-08-29',
            'tipo_dia' => 'laborable_presencial',
            'estado' => 'presente',
            'procesado_at' => now(),
        ]);
        foreach (['2026-09-01', '2026-09-02', '2026-09-03'] as $fecha) {
            AsistenciaResultadoDiario::create([
                'empresa_id' => $colaborador->empresa_id,
                'colaborador_id' => $colaborador->id,
                'fecha' => $fecha,
                'tipo_dia' => 'laborable_presencial',
                'estado' => 'falta',
                'procesado_at' => now(),
            ]);
        }

        $resultado = app(CalcularReciboHonorarios::class)->calcular(
            $colaborador, '2026-09-01', '2026-09-30', '2026-09-26',
        );

        $this->assertSame(180.0, $resultado['total_ingresos']);
        $this->assertSame(0.0, $resultado['total_egresos']);
        $this->assertSame(180.0, $resultado['neto_a_pagar']);
        $this->assertCount(1, $resultado['ingresos']);
        $this->assertSame('HONORARIO_BRUTO', $resultado['ingresos'][0]['codigo']);
        $this->assertStringContainsString('12/09, 18/09, 19/09', $resultado['ingresos'][0]['formula_texto']);
    }

    private function crearLocadorDeOctubre(): Colaborador
    {
        $this->seed(DatabaseSeeder::class);
        $colaborador = $this->crearColaborador(atributos: [
            'tipo_contrato' => 'locacion_servicios',
            'regimen_laboral' => 'Locacion de Servicios',
            'fecha_ingreso' => '2026-10-01',
        ]);
        $colaborador->remuneraciones()->update(['salario' => 2800, 'vigencia_desde' => '2026-10-01']);
        foreach (['renta_4ta_tasa' => 8, 'renta_4ta_umbral' => 3500] as $clave => $valor) {
            ParametroLaboralValor::create([
                'empresa_id' => $colaborador->empresa_id,
                'definicion_id' => ParametroLaboralDefinicion::where('clave', $clave)->value('id'),
                'regimen_laboral' => 'Locacion de Servicios',
                'vigencia_desde' => '2026-10-01',
                'valor' => $valor,
                'motivo' => 'Configuración de prueba',
            ]);
        }

        return $colaborador;
    }
}
