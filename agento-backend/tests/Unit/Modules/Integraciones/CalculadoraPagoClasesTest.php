<?php

namespace Tests\Unit\Modules\Integraciones;

use App\Modules\Integraciones\Domain\CalculadoraPagoClases;
use App\Modules\Integraciones\Domain\CalculadoraRetencion4ta;
use PHPUnit\Framework\TestCase;

class CalculadoraPagoClasesTest extends TestCase
{
    private const LUCHITA = 1;

    private const PEPITA = 2;

    private function clase(string $id, string $estado, ?int $ejecutor, ?string $tarifaHoraTitular, int $minutos = 60): array
    {
        return ['clase_id' => $id, 'estado' => $estado, 'ejecutor_id' => $ejecutor, 'tarifa_hora' => $tarifaHoraTitular, 'minutos' => $minutos];
    }

    public function test_llegar_tarde_descuenta_el_20_por_ciento_de_esa_clase(): void
    {
        $r = (new CalculadoraPagoClases)->calcular([
            array_merge($this->clase('A', 'dictada', self::LUCHITA, '37.50'), ['tarde' => true]),
            $this->clase('B', 'dictada', self::LUCHITA, '37.50'),
        ]);

        $this->assertSame('30.00', $r['clases']['A']['monto']);
        $this->assertSame('7.50', $r['clases']['A']['descuento']);
        $this->assertSame('37.50', $r['clases']['B']['monto']);
        $this->assertArrayNotHasKey('descuento', $r['clases']['B']);
        $this->assertSame(['clases' => 2, 'bruto' => '67.50'], $r['por_colaborador'][self::LUCHITA]);
        $this->assertSame([self::LUCHITA => ['clases' => 1, 'descuento' => '7.50', 'porcentajes' => ['20.00']]], $r['tardanzas']);
    }

    public function test_el_porcentaje_de_descuento_viene_en_cada_clase(): void
    {
        $r = (new CalculadoraPagoClases)->calcular([
            array_merge($this->clase('A', 'dictada', self::LUCHITA, '60.00'), ['tarde' => true, 'descuento_pct' => '10.00']),
            array_merge($this->clase('B', 'dictada', self::LUCHITA, '60.00'), ['tarde' => true, 'descuento_pct' => '50.00']),
            array_merge($this->clase('C', 'dictada', self::LUCHITA, '60.00'), ['tarde' => true, 'descuento_pct' => '0.00']),
        ]);

        $this->assertSame('54.00', $r['clases']['A']['monto']);
        $this->assertSame('30.00', $r['clases']['B']['monto']);
        $this->assertSame('60.00', $r['clases']['C']['monto']);
        $this->assertSame(['clases' => 2, 'descuento' => '36.00', 'porcentajes' => ['10.00', '50.00']], $r['tardanzas'][self::LUCHITA]);
    }

    public function test_la_clase_sin_confirmar_no_se_paga_ni_se_descuenta(): void
    {
        $r = (new CalculadoraPagoClases)->calcular([
            array_merge($this->clase('A', 'sin_confirmar', self::LUCHITA, '60.00'), ['tarde' => true]),
        ]);

        $this->assertSame('0.00', $r['clases']['A']['monto']);
        $this->assertSame([], $r['tardanzas']);
    }

    public function test_la_titular_cobra_su_propia_tarifa(): void
    {
        $r = (new CalculadoraPagoClases)->calcular([$this->clase('A', 'dictada', self::LUCHITA, '80.00')]);

        $this->assertSame('80.00', $r['clases']['A']['monto']);
        $this->assertSame(['clases' => 1, 'bruto' => '80.00'], $r['por_colaborador'][self::LUCHITA]);
    }

    public function test_el_monto_es_la_tarifa_por_hora_por_la_duracion_de_la_clase(): void
    {
        $r = (new CalculadoraPagoClases)->calcular([
            $this->clase('A', 'dictada', self::LUCHITA, '45.00', 90),
            $this->clase('B', 'dictada', self::LUCHITA, '45.00', 45),
            $this->clase('C', 'dictada', self::LUCHITA, '45.00', 60),
        ]);

        $this->assertSame('67.50', $r['clases']['A']['monto']);
        $this->assertSame('33.75', $r['clases']['B']['monto']);
        $this->assertSame('45.00', $r['clases']['C']['monto']);
        $this->assertSame('45.00', $r['clases']['A']['tarifa'], 'Se guarda la tarifa por hora aplicada');
        $this->assertSame(['clases' => 3, 'bruto' => '146.25'], $r['por_colaborador'][self::LUCHITA]);
    }

    public function test_redondea_al_centavo_medio_hacia_arriba(): void
    {
        // 45.00 × 50 / 60 = 37.50; 10.01 × 1 / 60 = 0.1668 → 0.17
        $r = (new CalculadoraPagoClases)->calcular([
            $this->clase('A', 'dictada', self::LUCHITA, '45.00', 50),
            $this->clase('B', 'dictada', self::PEPITA, '10.01', 1),
        ]);

        $this->assertSame('37.50', $r['clases']['A']['monto']);
        $this->assertSame('0.17', $r['clases']['B']['monto']);
    }

    public function test_una_clase_sin_duracion_valida_no_se_paga(): void
    {
        $r = (new CalculadoraPagoClases)->calcular([$this->clase('A', 'dictada', self::LUCHITA, '45.00', 0)]);

        $this->assertSame('0.00', $r['clases']['A']['monto']);
        $this->assertSame(CalculadoraPagoClases::MOTIVO_SIN_DURACION, $r['clases']['A']['motivo']);
        $this->assertSame([], $r['por_colaborador']);
    }

    public function test_la_suplente_cobra_su_propia_tarifa(): void
    {
        // Luchita (80) está enferma y la suple Pepita (60): Pepita cobra 60, su propia tarifa (reemplazar no cambia el monto).
        $r = (new CalculadoraPagoClases)->calcular([$this->clase('A', 'dictada', self::PEPITA, '60.00')]);

        $this->assertSame('60.00', $r['clases']['A']['monto']);
        $this->assertArrayNotHasKey(self::LUCHITA, $r['por_colaborador']);
        $this->assertSame(['clases' => 1, 'bruto' => '60.00'], $r['por_colaborador'][self::PEPITA]);
    }

    public function test_acumula_clases_propias_y_suplencias_de_la_misma_instructora(): void
    {
        $r = (new CalculadoraPagoClases)->calcular([
            $this->clase('A', 'dictada', self::PEPITA, '80.00'),
            $this->clase('B', 'dictada', self::PEPITA, '60.00'),
        ]);

        $this->assertSame(['clases' => 2, 'bruto' => '140.00'], $r['por_colaborador'][self::PEPITA]);
    }

    public function test_las_clases_no_dictadas_o_canceladas_no_se_pagan(): void
    {
        $r = (new CalculadoraPagoClases)->calcular([
            $this->clase('A', 'cancelada_estudio', null, '80.00'),
            $this->clase('B', 'no_dictada', self::LUCHITA, '80.00'),
        ]);

        $this->assertSame('0.00', $r['clases']['A']['monto']);
        $this->assertSame('0.00', $r['clases']['B']['monto']);
        $this->assertSame([], $r['por_colaborador']);
    }

    public function test_sin_tarifa_de_la_titular_la_clase_no_se_paga_y_se_explica(): void
    {
        $r = (new CalculadoraPagoClases)->calcular([$this->clase('A', 'dictada', self::PEPITA, null)]);

        $this->assertSame('0.00', $r['clases']['A']['monto']);
        $this->assertSame(CalculadoraPagoClases::MOTIVO_SIN_TARIFA, $r['clases']['A']['motivo']);
        $this->assertSame([], $r['por_colaborador']);
    }

    public function test_una_clase_dictada_sin_ejecutora_no_se_paga(): void
    {
        $r = (new CalculadoraPagoClases)->calcular([$this->clase('A', 'dictada', null, '80.00')]);

        $this->assertSame('0.00', $r['clases']['A']['monto']);
        $this->assertNotNull($r['clases']['A']['motivo']);
    }

    public function test_los_centavos_suman_exactos_sin_error_de_decimales(): void
    {
        $clases = [];
        for ($i = 0; $i < 10; $i++) {
            $clases[] = $this->clase("C$i", 'dictada', self::PEPITA, '0.10');
        }

        $this->assertSame('1.00', (new CalculadoraPagoClases)->calcular($clases)['por_colaborador'][self::PEPITA]['bruto']);
    }

    public function test_retencion_bajo_o_igual_al_umbral_es_cero(): void
    {
        $c = new CalculadoraRetencion4ta;

        $this->assertSame('0.00', $c->calcular('1500.00', '1500.00', '0.080000', false));
        $this->assertSame('0.00', $c->calcular('140.00', '1500.00', '0.080000', false));
    }

    public function test_retencion_sobre_el_umbral_aplica_la_tasa(): void
    {
        $this->assertSame('128.00', (new CalculadoraRetencion4ta)->calcular('1600.00', '1500.00', '0.080000', false));
    }

    public function test_retencion_redondea_medio_hacia_arriba(): void
    {
        // 1500.07 × 8 % = 120.0056 → 120.01
        $this->assertSame('120.01', (new CalculadoraRetencion4ta)->calcular('1500.07', '1500.00', '0.080000', false));
        // 1500.06 × 8 % = 120.0048 → 120.00
        $this->assertSame('120.00', (new CalculadoraRetencion4ta)->calcular('1500.06', '1500.00', '0.080000', false));
    }

    public function test_con_suspension_de_retenciones_no_se_retiene(): void
    {
        $this->assertSame('0.00', (new CalculadoraRetencion4ta)->calcular('5000.00', '1500.00', '0.080000', true));
    }
}
