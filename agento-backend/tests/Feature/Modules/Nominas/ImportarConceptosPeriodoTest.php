<?php

namespace Tests\Feature\Modules\Nominas;

use App\Models\User;
use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Configuracion\Services\ParametroLaboralService;
use App\Modules\Nominas\Application\CalcularBoletaColaborador;
use App\Modules\Nominas\Models\CicloRemunerativo;
use App\Modules\Nominas\Models\ColaboradorConceptoPeriodo;
use App\Modules\Nominas\Models\ConceptoDefinicionPlame;
use App\Modules\Nominas\Models\ConceptoRemuneracion;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Concerns\CreaColaboradorDePrueba;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class ImportarConceptosPeriodoTest extends TestCase
{
    use RefreshDatabase, CreaColaboradorDePrueba;

    private function excel(array $filas): UploadedFile
    {
        $libro = new Spreadsheet;
        $libro->getActiveSheet()->fromArray([['DNI', 'Colaborador', 'Concepto', 'PLAME', 'Origen', 'Monto', 'Motivo'], ...$filas], null, 'A1', true);
        $ruta = tempnam(sys_get_temp_dir(), 't').'.xlsx';
        (new Xlsx($libro))->save($ruta);

        return new UploadedFile($ruta, 'conceptos.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    public function test_valida_fila_por_fila_y_aplica_todo_o_nada_con_reintegro_en_la_boleta(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20'));
        $this->seed(DatabaseSeeder::class);
        $empresa = Empresa::firstOrFail();
        app(ParametroLaboralService::class)->inicializarValoresPorDefecto($empresa);
        $ciclo = CicloRemunerativo::create(['empresa_id' => $empresa->id, 'nombre' => 'Diciembre', 'fecha_inicio' => '2026-12-01', 'fecha_fin' => '2026-12-31',
            'fecha_corte_asistencia' => '2026-12-27', 'fecha_pago' => '2026-12-31', 'estado' => 'abierto']);
        $colaborador = $this->crearColaborador($empresa, ['nombres' => 'Sofía', 'apellidos' => 'Castillo', 'fecha_ingreso' => '2026-01-01']);
        $dni = (string) $colaborador->numero_documento;
        $bonificacion = ConceptoRemuneracion::where('codigo', 'BONIFICACION')->firstOrFail();
        ConceptoDefinicionPlame::create(['concepto_remuneracion_id' => $bonificacion->id, 'nombre' => 'Bonificación por producción', 'codigo_plame' => '0306', 'activo' => true]);

        $usuario = User::where('username', 'test.user')->firstOrFail();
        $this->withHeaders(['Authorization' => 'Bearer '.JWTAuth::fromUser($usuario)]);
        $this->get("/api/ciclos-remunerativos/{$ciclo->id}/conceptos/plantilla")->assertOk();
        $url = "/api/ciclos-remunerativos/{$ciclo->id}/conceptos/importar";

        $conErrores = $this->excel([
            [$dni, '', 'BONIFICACION', '', '', 300, 'Meta'],          // falta PLAME
            ['99999999', '', 'COMISION', '', '', 100, ''],           // DNI ajeno
            [$dni, '', 'HE_25', '', '', 80, ''],                     // HE solo como reintegro
            [$dni, '', 'DESCUENTO_ERROR_OPERATIVO', '', '', 50, 'Caja'],
        ]);
        $r = $this->post($url, ['archivo' => $conErrores])->assertOk();
        $this->assertSame(1, $r->json('data.validas'));
        $this->assertSame(3, $r->json('data.con_error'));
        $this->post($url, ['archivo' => $this->excel([[$dni, '', 'BONIFICACION', '', '', 300, '']]), 'aplicar' => true])->assertUnprocessable();
        $this->assertSame(0, ColaboradorConceptoPeriodo::count());

        $buenas = $this->excel([
            [$dni, '', 'BONIFICACION', '306', '', 300, 'Meta'],
            [$dni, '', 'HE_25', '', '2026-10', 80, 'HE no pagadas'],
            [$dni, '', 'DESCUENTO_ERROR_OPERATIVO', '', '', 50, 'Caja'],
        ]);
        $this->post($url, ['archivo' => $buenas, 'aplicar' => true])->assertCreated()->assertJsonPath('data.validas', 3);
        $this->assertSame(3, ColaboradorConceptoPeriodo::where('ciclo_id', $ciclo->id)->count());
        $this->assertSame('2026-10', ColaboradorConceptoPeriodo::whereNotNull('periodo_origen')->value('periodo_origen'));

        $calculo = app(CalcularBoletaColaborador::class)->calcular($colaborador->fresh(), '2026-12-01', '2026-12-31', '2026-12-27', $ciclo->id, '2026-12-31');
        $reintegro = collect($calculo['ingresos'])->first(fn ($l) => ($l['periodo_origen'] ?? null) === '2026-10');
        $this->assertSame(80.0, (float) $reintegro['monto']);
        $this->assertStringContainsString('Reintegro de octubre 2026', $reintegro['formula_texto']);
        $this->assertNotEmpty(collect($calculo['alertas'])->filter(fn ($a) => str_contains($a, 'reintegros de octubre 2026')));
    }
}
