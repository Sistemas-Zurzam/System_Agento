<?php

namespace Tests\Unit\Modules\Personas;

use App\Modules\Personas\Infrastructure\ColaboradorPlantillaGenerator;
use App\Modules\Personas\Infrastructure\ColaboradorXlsxReader;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;

/**
 * La plantilla que se descarga y el lector que la importa deben seguir de acuerdo: la plantilla recién generada
 * se lee sin errores, las columnas de honorarios son opcionales (plantillas antiguas) y «empresa» sigue
 * apuntando a su lista aunque se agreguen columnas al final.
 */
class ColaboradorPlantillaImportacionTest extends TestCase
{
    /** @var list<string> */
    private array $temporales = [];

    protected function tearDown(): void
    {
        foreach ($this->temporales as $ruta) {
            @unlink($ruta);
        }
        parent::tearDown();
    }

    private function guardar(Spreadsheet $libro): string
    {
        $ruta = tempnam(sys_get_temp_dir(), 'plantilla');
        $this->temporales[] = $ruta;
        (new Xlsx($libro))->save($ruta);

        return $ruta;
    }

    /** Letra de la columna cuyo encabezado (fila 1) es $campo. */
    private function columnaDe(Spreadsheet $libro, string $campo): string
    {
        $hoja = $libro->getSheetByName('Colaboradores');
        for ($i = 1; $i <= Coordinate::columnIndexFromString($hoja->getHighestColumn()); $i++) {
            if ($hoja->getCell(Coordinate::stringFromColumnIndex($i).'1')->getValue() === $campo) {
                return Coordinate::stringFromColumnIndex($i);
            }
        }
        $this->fail("No hay columna {$campo}.");
    }

    public function test_la_plantilla_generada_se_puede_leer(): void
    {
        $libro = (new ColaboradorPlantillaGenerator)->generar(['Horario 1'], ['Empresa A']);

        $filas = (new ColaboradorXlsxReader)->leer($this->guardar($libro));

        $this->assertCount(1, $filas);
        $this->assertSame('09876543', $filas[0]['numero_documento']);
        $this->assertNull($filas[0]['modo_calculo_honorarios']);
        $this->assertNull($filas[0]['tiene_suspension_renta_4ta']);
    }

    public function test_incluye_la_hoja_de_instrucciones_y_la_principal_sigue_activa(): void
    {
        $libro = IOFactory::load($this->guardar((new ColaboradorPlantillaGenerator)->generar()));

        $this->assertContains('Instrucciones', $libro->getSheetNames());
        $this->assertSame('Colaboradores', $libro->getActiveSheet()->getTitle());
    }

    public function test_una_plantilla_antigua_sin_las_columnas_de_honorarios_se_sigue_leyendo(): void
    {
        $libro = (new ColaboradorPlantillaGenerator)->generar();
        $hoja = $libro->getSheetByName('Colaboradores');
        $hoja->removeColumn($this->columnaDe($libro, 'modo_calculo_honorarios'), 2);

        $filas = (new ColaboradorXlsxReader)->leer($this->guardar($libro));

        $this->assertNull($filas[0]['modo_calculo_honorarios']);
        $this->assertNull($filas[0]['tiene_suspension_renta_4ta']);
    }

    public function test_lee_el_modo_por_hora_y_la_suspension_de_4ta(): void
    {
        $libro = (new ColaboradorPlantillaGenerator)->generar();
        $hoja = $libro->getSheetByName('Colaboradores');
        $hoja->setCellValueExplicit($this->columnaDe($libro, 'modo_calculo_honorarios').'2', 'POR_HORA', \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        $hoja->setCellValueExplicit($this->columnaDe($libro, 'tiene_suspension_renta_4ta').'2', 'Sí', \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);

        $filas = (new ColaboradorXlsxReader)->leer($this->guardar($libro));

        $this->assertSame('por_hora', $filas[0]['modo_calculo_honorarios']);
        $this->assertTrue($filas[0]['tiene_suspension_renta_4ta']);
    }

    public function test_la_lista_de_empresas_apunta_a_la_columna_empresa_y_no_a_la_ultima(): void
    {
        $libro = (new ColaboradorPlantillaGenerator)->generar([], ['Empresa A', 'Empresa B']);
        $hoja = $libro->getSheetByName('Colaboradores');

        $columnaEmpresa = $this->columnaDe($libro, 'empresa');
        $columnaUltima = $hoja->getHighestColumn();
        $this->assertNotSame($columnaEmpresa, $columnaUltima, 'Hay columnas después de «empresa».');

        $this->assertSame('Listas!$B$1:$B$2', $hoja->getCell($columnaEmpresa.'2')->getDataValidation()->getFormula1());
        $this->assertNotSame('Listas!$B$1:$B$2', $hoja->getCell($columnaUltima.'2')->getDataValidation()->getFormula1());
    }
}
