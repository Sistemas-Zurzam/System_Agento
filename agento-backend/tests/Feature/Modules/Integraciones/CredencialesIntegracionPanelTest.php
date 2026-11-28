<?php

namespace Tests\Feature\Modules\Integraciones;

use App\Models\User;
use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Configuracion\Models\Permission;
use App\Modules\Configuracion\Models\Role;
use App\Modules\Integraciones\Application\CredencialesIntegracion;
use App\Modules\Integraciones\Models\CredencialIntegracion;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Configuraciones → Integraciones: la empresa crea y revoca por pantalla las credenciales de los sistemas externos.
 * El token en claro solo existe en la respuesta de «crear»; nunca en el listado.
 */
class CredencialesIntegracionPanelTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::firstOrFail();
    }

    private function headers(): array
    {
        $usuario = User::where('username', 'test.user')->firstOrFail();
        $usuario->update(['empresa_id' => $this->empresa->id]);

        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($usuario)];
    }

    /** Usuario de la empresa SIN el permiso empresas.editar. */
    private function headersSinPermiso(): array
    {
        $rol = Role::firstOrCreate(['clave' => 'sin_empresas_editar'], ['nombre' => 'Sin empresas.editar']);
        $rol->permissions()->sync(Permission::query()->where('clave', '!=', 'empresas.editar')->pluck('id'));
        $usuario = User::factory()->create(['empresa_id' => $this->empresa->id, 'activo' => true, 'token_version' => 0]);
        $usuario->empresas()->updateExistingPivot($this->empresa->id, ['role_id' => $rol->id]);
        $usuario->refresh();

        JWTAuth::unsetToken();
        app('tymon.jwt')->unsetToken();
        Auth::forgetGuards();

        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($usuario)];
    }

    private function url(string $ruta = ''): string
    {
        return "/api/empresas/{$this->empresa->id}/integraciones{$ruta}";
    }

    private function habilitar(): void
    {
        $this->empresa->update(['pago_por_clases_habilitado' => true]);
    }

    public function test_lista_el_catalogo_y_las_credenciales_sin_exponer_ningun_token(): void
    {
        $this->habilitar();
        ['token' => $token] = app(CredencialesIntegracion::class)->crear($this->empresa->id, 'firme_studio', 'Firme');

        $respuesta = $this->getJson($this->url(), $this->headers())->assertOk();

        $respuesta->assertJsonPath('data.proveedores.0.clave', 'firme_studio')
            ->assertJsonPath('data.proveedores.0.habilitado', true)
            ->assertJsonPath('data.credenciales.0.estado', 'activa');
        $this->assertStringContainsString('/api/integraciones/firme-studio/clases', $respuesta->json('data.proveedores.0.endpoint'));
        $this->assertStringNotContainsString($token, $respuesta->getContent());
        $this->assertStringNotContainsString('token_hash', $respuesta->getContent());
    }

    public function test_crea_una_credencial_y_el_token_funciona(): void
    {
        $this->habilitar();

        $respuesta = $this->postJson($this->url('/credenciales'), ['proveedor' => 'firme_studio', 'nombre' => 'Producción'], $this->headers())
            ->assertCreated();

        $token = $respuesta->json('data.token');
        $this->assertStringStartsWith('agt_', $token);
        $respuesta->assertJsonPath('data.credencial.nombre', 'Producción')->assertJsonPath('data.credencial.estado', 'activa');

        $verificada = app(CredencialesIntegracion::class)->verificar($token, 'firme_studio');
        $this->assertNotNull($verificada);
        $this->assertSame($this->empresa->id, $verificada->empresa_id, 'La empresa sale de la credencial, no del cuerpo.');
        // El token no queda guardado en claro.
        $this->assertNotSame($token, CredencialIntegracion::firstOrFail()->token_hash);
    }

    public function test_no_crea_la_credencial_si_la_empresa_no_activo_el_pago_por_clases(): void
    {
        $this->postJson($this->url('/credenciales'), ['proveedor' => 'firme_studio'], $this->headers())->assertStatus(422);

        $this->assertSame(0, CredencialIntegracion::count());
    }

    public function test_valida_el_proveedor_y_la_fecha_de_vencimiento(): void
    {
        $this->habilitar();
        $h = $this->headers();

        $this->postJson($this->url('/credenciales'), ['proveedor' => 'otro_sistema'], $h)->assertStatus(422);
        $this->postJson($this->url('/credenciales'), ['proveedor' => 'firme_studio', 'expira_at' => '2020-01-01'], $h)->assertStatus(422);
        $this->assertSame(0, CredencialIntegracion::count());
    }

    public function test_una_credencial_con_vencimiento_deja_de_valer_al_vencer(): void
    {
        $this->habilitar();
        $manana = now()->addDay()->toDateString();

        $token = $this->postJson($this->url('/credenciales'), ['proveedor' => 'firme_studio', 'expira_at' => $manana], $this->headers())
            ->assertCreated()->json('data.token');

        $this->assertNotNull(app(CredencialesIntegracion::class)->verificar($token, 'firme_studio'));
        $this->travelTo(now()->addDays(2));
        $this->assertNull(app(CredencialesIntegracion::class)->verificar($token, 'firme_studio'));
    }

    public function test_revocar_deja_el_token_sin_efecto(): void
    {
        $this->habilitar();
        $creada = $this->postJson($this->url('/credenciales'), ['proveedor' => 'firme_studio'], $this->headers())->assertCreated();
        $id = $creada->json('data.credencial.id');
        $token = $creada->json('data.token');

        $this->postJson($this->url("/credenciales/{$id}/revocar"), [], $this->headers())
            ->assertOk()->assertJsonPath('data.estado', 'revocada');

        $this->assertNull(app(CredencialesIntegracion::class)->verificar($token, 'firme_studio'));
        $this->withHeaders(['X-Api-Key' => $token])->postJson('/api/integraciones/firme-studio/clases', [])->assertStatus(401);
    }

    public function test_exige_autenticacion_y_el_permiso_empresas_editar(): void
    {
        $this->habilitar();

        $this->getJson($this->url())->assertStatus(401);
        $this->getJson($this->url(), $this->headersSinPermiso())->assertStatus(403);
        $this->postJson($this->url('/credenciales'), ['proveedor' => 'firme_studio'], $this->headersSinPermiso())->assertStatus(403);
        $this->assertSame(0, CredencialIntegracion::count());
    }
}
