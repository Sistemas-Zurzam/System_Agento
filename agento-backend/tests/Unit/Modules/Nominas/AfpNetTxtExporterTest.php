<?php

namespace Tests\Unit\Modules\Nominas;

use App\Modules\Nominas\Infrastructure\AfpNet\Export\AfpNetTxtExporter;
use App\Modules\Nominas\Infrastructure\AfpNet\Export\AfpNetTxtFormatter;
use PHPUnit\Framework\TestCase;

/**
 * Las líneas del TXT AFPnet miden 141 caracteres aunque los nombres
 * lleven Ñ o tildes (antes el relleno contaba bytes y la línea salía corta).
 */
class AfpNetTxtExporterTest extends TestCase
{
    public function test_rellena_por_caracteres_con_enie_y_tildes(): void
    {
        $campo = AfpNetTxtFormatter::texto('BRICEÑO', 20, 'apellido_paterno');

        $this->assertSame(20, mb_strlen($campo));
        $this->assertSame('BRICEÑO', rtrim($campo));
    }

    public function test_genera_lineas_de_141_caracteres_con_nombres_acentuados(): void
    {
        $texto = AfpNetTxtExporter::generar([
            $this->fila(['apellido_paterno' => 'BRICEÑO', 'apellido_materno' => 'ROMERO', 'nombres' => 'EROS VALENTIN']),
            $this->fila(['secuencia' => 2, 'apellido_paterno' => 'MUÑOZ', 'apellido_materno' => 'PEÑA', 'nombres' => 'JOSÉ']),
        ]);

        $lineas = explode("\r\n", rtrim($texto, "\r\n"));
        $this->assertCount(2, $lineas);
        foreach ($lineas as $linea) {
            $this->assertSame(141, mb_strlen($linea));
        }
        $this->assertSame('BRICEÑO', rtrim(mb_substr($lineas[0], 38, 20)));
        $this->assertSame('PEÑA', rtrim(mb_substr($lineas[1], 58, 20)));
    }

    private function fila(array $datos): array
    {
        return array_merge([
            'secuencia' => 1, 'cuspp' => '123456ABCDE1', 'tipo_documento' => '0', 'numero_documento' => '12345678',
            'apellido_paterno' => 'PEREZ', 'apellido_materno' => 'LOPEZ', 'nombres' => 'ANA',
            'relacion_laboral' => 'S', 'inicio_relacion_laboral' => 'N', 'cese_relacion_laboral' => 'N', 'excepcion_aportar' => ' ',
            'remuneracion_asegurable' => '1400.00', 'aporte_voluntario_con_fin' => '0.00', 'aporte_voluntario_sin_fin' => '0.00',
            'aporte_voluntario_empleador' => '0.00', 'tipo_trabajo' => 'N', 'afp' => 'IN',
        ], $datos);
    }
}
