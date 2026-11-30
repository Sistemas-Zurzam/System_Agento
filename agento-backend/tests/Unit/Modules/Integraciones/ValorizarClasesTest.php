<?php

namespace Tests\Unit\Modules\Integraciones;

use App\Modules\Integraciones\Application\ValorizarClases;
use PHPUnit\Framework\TestCase;

class ValorizarClasesTest extends TestCase
{
    public function test_una_clase_de_55_minutos_se_paga_como_hora_completa(): void
    {
        $this->assertSame(60, ValorizarClases::minutosPagados('06:00:00', '06:55:00'));
        $this->assertSame(60, ValorizarClases::minutosPagados('06:00', '07:00'));
    }

    public function test_una_clase_mas_larga_que_una_hora_se_paga_por_su_duracion(): void
    {
        $this->assertSame(90, ValorizarClases::minutosPagados('06:00:00', '07:30:00'));
    }

    public function test_sin_duracion_valida_no_se_paga(): void
    {
        $this->assertSame(0, ValorizarClases::minutosPagados('06:00:00', '06:00:00'));
        $this->assertSame(0, ValorizarClases::minutosPagados('07:00:00', '06:00:00'));
    }

    public function test_llega_tarde_si_marca_despues_de_la_hora_de_inicio_sin_tolerancia(): void
    {
        $this->assertTrue(ValorizarClases::llegoTarde('07:00:00', '07:01:00'));
        $this->assertTrue(ValorizarClases::llegoTarde('17:00:00', '17:14:00'));
        $this->assertFalse(ValorizarClases::llegoTarde('07:00:00', '07:00:00'));
        $this->assertFalse(ValorizarClases::llegoTarde('07:00:00', '06:40:00'));
    }

    public function test_la_tolerancia_permite_llegar_unos_minutos_despues_sin_contar_como_tarde(): void
    {
        $this->assertFalse(ValorizarClases::llegoTarde('07:00:00', '07:05:00', 5));
        $this->assertTrue(ValorizarClases::llegoTarde('07:00:00', '07:06:00', 5));
        $this->assertFalse(ValorizarClases::llegoTarde('07:00:00', '07:10:00', 10));
    }

    public function test_sin_hora_de_llegada_no_hay_tardanza(): void
    {
        $this->assertFalse(ValorizarClases::llegoTarde('07:00:00', null));
        $this->assertFalse(ValorizarClases::llegoTarde('07:00:00', ''));
    }

    public function test_una_llegada_de_la_noche_anterior_no_cuenta_como_tardanza(): void
    {
        $this->assertFalse(ValorizarClases::llegoTarde('00:30:00', '23:50:00'));
    }
}
