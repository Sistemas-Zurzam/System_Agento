<?php

namespace Tests\Feature\Modules\Personas;

use App\Models\User;
use App\Modules\Configuracion\Models\Empresa;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\Concerns\CreaColaboradorDePrueba;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Filtros del listado de colaboradores (rediseño 2026): estado, área y
 * búsqueda por DNI o cargo. Sin filtros, el listado se comporta como antes.
 */
class ListadoColaboradoresFiltrosTest extends TestCase
{
    use CreaColaboradorDePrueba, RefreshDatabase;

    private Empresa $empresa;

    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::firstOrFail();
        $usuario = User::where('username', 'test.user')->firstOrFail();
        $usuario->update(['empresa_id' => $this->empresa->id]);
        $this->headers = ['Authorization' => 'Bearer '.JWTAuth::fromUser($usuario)];
        Auth::forgetGuards();
    }

    private function ids(array $params): array
    {
        return collect($this->getJson('/api/colaboradores?'.http_build_query($params + ['per_page' => 50]), $this->headers)
            ->assertOk()->json('data'))->pluck('id')->all();
    }

    public function test_filtra_por_estado(): void
    {
        $activo = $this->crearColaborador($this->empresa);
        $cesado = $this->crearColaborador($this->empresa);
        $cesado->update(['activo' => false, 'fecha_cese' => now()->subDay()->toDateString()]);
        $eliminado = $this->crearColaborador($this->empresa);
        $eliminado->delete();

        $activos = $this->ids(['estado' => 'activos']);
        $this->assertContains($activo->id, $activos);
        $this->assertNotContains($cesado->id, $activos);
        $this->assertNotContains($eliminado->id, $activos);

        $cesados = $this->ids(['estado' => 'cesados']);
        $this->assertContains($cesado->id, $cesados);
        $this->assertNotContains($activo->id, $cesados);

        $this->assertSame([$eliminado->id], array_values(array_intersect(
            $this->ids(['estado' => 'eliminados']), [$activo->id, $cesado->id, $eliminado->id],
        )));

        $todos = $this->ids([]);
        foreach ([$activo, $cesado, $eliminado] as $colaborador) {
            $this->assertContains($colaborador->id, $todos);
        }
    }

    public function test_filtra_por_area_y_busca_por_dni_y_cargo(): void
    {
        $colaborador = $this->crearColaborador($this->empresa);
        $otro = $this->crearColaborador($this->empresa);
        $otro->update(['area_id' => null]);

        if ($colaborador->area_id) {
            $porArea = $this->ids(['area_id' => $colaborador->area_id]);
            $this->assertContains($colaborador->id, $porArea);
            $this->assertNotContains($otro->id, $porArea);
        }

        $colaborador->update(['cargo' => 'Cargo Único De Prueba']);
        $this->assertContains($colaborador->id, $this->ids(['busqueda' => 'Único De Prueba']));
        $this->assertContains($colaborador->id, $this->ids(['busqueda' => $colaborador->numero_documento]));
    }

    public function test_rechaza_un_estado_desconocido(): void
    {
        $this->getJson('/api/colaboradores?estado=vacaciones', $this->headers)->assertStatus(422);
    }

    public function test_un_area_de_otra_empresa_no_devuelve_filas_ajenas(): void
    {
        $otraEmpresa = Empresa::where('id', '!=', $this->empresa->id)->first();
        if (! $otraEmpresa) {
            $this->markTestSkipped('El seeder no trae una segunda empresa.');
        }
        $ajeno = $this->crearColaborador($otraEmpresa);
        if (! $ajeno->area_id) {
            $this->markTestSkipped('El colaborador de prueba no tiene área.');
        }

        $this->assertNotContains($ajeno->id, $this->ids(['area_id' => $ajeno->area_id]));
    }
}
