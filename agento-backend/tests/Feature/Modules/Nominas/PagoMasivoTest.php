<?php

namespace Tests\Feature\Modules\Nominas;

use App\Models\User;
use App\Modules\Configuracion\Models\Banco;
use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Configuracion\Models\EmpresaCuentaBancaria;
use App\Modules\Nominas\Models\Boleta;
use App\Modules\Nominas\Models\CicloRemunerativo;
use App\Modules\Nominas\Models\ConceptoRemuneracion;
use App\Modules\Nominas\Models\RetencionJudicial;
use App\Modules\Personas\Models\Colaborador;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreaColaboradorDePrueba;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class PagoMasivoTest extends TestCase
{
    use RefreshDatabase, CreaColaboradorDePrueba;

    private Empresa $a;

    private Empresa $b;

    private Banco $bcp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-20 10:00'));
        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');

        $this->a = Empresa::firstOrFail();
        $this->b = Empresa::create(['nombre_comercial' => 'Otra empresa', 'razon_social' => 'Otra SAC', 'ruc' => '20999999991', 'activa' => true]);
        $this->bcp = Banco::firstOrCreate(['codigo' => 'bcp'], ['nombre' => 'BCP', 'activo' => true]);
        $interbank = Banco::firstOrCreate(['codigo' => 'interbank'], ['nombre' => 'Interbank', 'activo' => true]);

        EmpresaCuentaBancaria::create(['empresa_id' => $this->a->id, 'banco_id' => $this->bcp->id, 'tipo_cuenta' => 'corriente', 'moneda' => 'PEN',
            'numero_cuenta' => '1931234567012', 'uso' => 'haberes', 'es_predeterminada' => true, 'activo' => true]);
        EmpresaCuentaBancaria::create(['empresa_id' => $this->b->id, 'banco_id' => $interbank->id, 'tipo_cuenta' => 'corriente', 'moneda' => 'PEN',
            'numero_cuenta' => '2003001234567', 'uso' => 'haberes', 'es_predeterminada' => true, 'activo' => true]);

        $usuario = User::where('username', 'test.user')->firstOrFail();
        $this->withHeaders(['Authorization' => 'Bearer '.JWTAuth::fromUser($usuario)]);
    }

    private function boleta(Empresa $empresa, string $dni, string $paterno, float $neto, float $retencion = 0): Boleta
    {
        $colaborador = $this->crearColaborador($empresa, [
            'nombres' => 'Prueba', 'apellidos' => "{$paterno} Ficticio", 'apellido_paterno' => $paterno, 'apellido_materno' => 'Ficticio',
            'numero_documento' => $dni, 'fecha_ingreso' => '2026-01-01',
        ]);
        $ciclo = CicloRemunerativo::firstOrCreate(['empresa_id' => $empresa->id, 'nombre' => 'Diciembre'], [
            'fecha_inicio' => '2026-12-01', 'fecha_fin' => '2026-12-31', 'fecha_corte_asistencia' => '2026-12-27',
            'fecha_pago' => '2026-12-31', 'estado' => 'cerrado',
        ]);
        $boleta = Boleta::create(['empresa_id' => $empresa->id, 'ciclo_id' => $ciclo->id, 'colaborador_id' => $colaborador->id,
            'regimen_laboral_snapshot' => 'General', 'sueldo_basico_snapshot' => 3000, 'dias_pagados' => 30,
            'total_ingresos' => 3000, 'total_egresos' => 3000 - $neto, 'total_aportaciones' => 0, 'neto_a_pagar' => $neto,
            'estado' => 'aprobada', 'es_version_vigente' => true, 'snapshot_parametros_version' => 'test', 'snapshot_reglas_version' => 'test', 'calculado_at' => now()]);
        $boleta->datosPago()->create(['banco_id' => $this->bcp->id, 'tipo_cuenta_snapshot' => 'ahorro', 'moneda_snapshot' => 'PEN',
            'numero_cuenta_snapshot' => '19112345678'.substr($dni, -3), 'cci_snapshot' => '002191'.str_pad($dni, 14, '0', STR_PAD_LEFT), 'fecha_snapshot' => now()]);
        if ($retencion > 0) {
            $boleta->conceptos()->create(['concepto_id' => ConceptoRemuneracion::where('codigo', 'RETENCION_JUDICIAL')->firstOrFail()->id,
                'tipo' => 'egreso', 'monto' => $retencion, 'base_utilizada' => 2500, 'es_remunerativo_laboral' => false, 'afecta_renta_5ta' => false]);
        }

        return $boleta;
    }

    private function retencion(Boleta $boleta, array $extra = []): RetencionJudicial
    {
        return RetencionJudicial::create([
            'empresa_id' => $boleta->empresa_id, 'colaborador_id' => $boleta->colaborador_id, 'tipo' => 'porcentaje', 'valor' => 30,
            'beneficiario' => 'Beneficiaria Ficticia', 'documento_beneficiario' => '45678912', 'tipo_documento_beneficiario' => 'DNI',
            'expediente' => '1-2026', 'vigencia_desde' => '2026-11-01', 'banco_id' => $this->bcp->id, 'tipo_cuenta' => 'ahorro',
            'numero_cuenta' => '19198765432100', ...$extra,
        ]);
    }

    private function pedido(array $porEmpresa): array
    {
        return [
            'nombre' => 'Planilla diciembre',
            'fecha_proceso' => '2026-12-22',
            'empresas' => collect($porEmpresa)->map(fn ($boletas, $empresaId) => [
                'empresa_id' => $empresaId,
                'cuenta_cargo_id' => EmpresaCuentaBancaria::where('empresa_id', $empresaId)->value('id'),
                'boleta_ids' => collect($boletas)->pluck('id')->all(),
            ])->values()->all(),
        ];
    }

    public function test_un_lote_paga_dos_empresas_con_retencion_y_concilia_rechazos(): void
    {
        $diego = $this->boleta($this->a, '40000001', 'Salazar', 1700, 750);
        $this->retencion($diego);
        $lucia = $this->boleta($this->b, '40000002', 'Ramos', 2100);

        $preparar = $this->getJson('/api/pagos-masivos/preparar')->assertOk();
        $this->assertCount(2, $preparar->json('data'));
        $deA = collect($preparar->json('data'))->firstWhere('empresa.id', $this->a->id);
        $this->assertSame(750.0, (float) $deA['boletas'][0]['retenciones'][0]['monto']);
        $this->assertTrue($deA['boletas'][0]['retenciones'][0]['listo_para_abono']);

        $lote = $this->postJson('/api/pagos-masivos', $this->pedido([$this->a->id => [$diego], $this->b->id => [$lucia]]))
            ->assertCreated()
            ->assertJsonPath('data.total_abonos', 3)
            ->assertJsonPath('data.monto_total', 4550)
            ->assertJsonCount(2, 'data.archivos');

        $loteId = $lote->json('data.id');
        $archivos = collect($lote->json('data.archivos'))->keyBy('formato');
        $this->assertSame(2, $archivos['telecredito_bcp']['abonos']);
        $this->assertSame(1, $archivos['excel_otros_bancos']['abonos']);

        $txt = $this->get("/api/pagos-masivos/{$loteId}/archivos/{$archivos['telecredito_bcp']['id']}")->assertOk()->getContent();
        $lineas = explode("\r\n", rtrim($txt, "\r\n"));
        $this->assertCount(3, $lineas); // cabecera + trabajador + beneficiaria
        $this->assertStringContainsString('Beneficiaria Ficticia', $lineas[2]);
        $this->assertStringContainsString('45678912', $lineas[2]);
        $this->assertSame(195, strlen($lineas[2]));

        // La misma boleta no puede ir en otro lote mientras este esté vigente.
        $this->postJson('/api/pagos-masivos', $this->pedido([$this->a->id => [$diego]]))
            ->assertUnprocessable()->assertJsonPath('hallazgos.0.code', 'LOTE_BOLETA_NO_PAGABLE');

        $itemLucia = collect($lote->json('data.items'))->firstWhere('boleta_id', $lucia->id);
        $this->post("/api/pagos-masivos/{$loteId}/confirmar", [
            'comprobante' => UploadedFile::fake()->create('constancia.pdf', 20, 'application/pdf'),
            'referencia_banco' => 'OP 778812',
            'rechazos' => [['item_id' => $itemLucia['id'], 'motivo' => 'Cuenta inexistente o cerrada']],
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.estado', 'pagado_con_rechazos')
            ->assertJsonPath('data.rechazados', 1)->assertJsonPath('data.pagados', 2);

        $this->assertSame('pagada', $diego->fresh()->estado);
        $this->assertStringContainsString("Lote de pago #{$loteId}", $diego->fresh()->referencia_pago);
        $this->assertSame('pagado', CicloRemunerativo::find($diego->ciclo_id)->estado);
        $this->assertSame('aprobada', $lucia->fresh()->estado);

        // La rechazada vuelve a estar disponible para un lote nuevo.
        $ids = collect($this->getJson('/api/pagos-masivos/preparar')->json('data'))->flatMap(fn ($e) => collect($e['boletas'])->pluck('id'));
        $this->assertEquals([$lucia->id], $ids->all());

        $this->postJson("/api/pagos-masivos/{$loteId}/anular")->assertStatus(405);
        $this->patchJson("/api/pagos-masivos/{$loteId}/anular")->assertUnprocessable();
    }

    public function test_bloquea_el_lote_si_la_retencion_no_tiene_cuenta_del_beneficiario(): void
    {
        $diego = $this->boleta($this->a, '40000003', 'Torres', 1700, 750);
        $this->retencion($diego, ['banco_id' => null, 'numero_cuenta' => null]);

        $this->postJson('/api/pagos-masivos', $this->pedido([$this->a->id => [$diego]]))
            ->assertUnprocessable()->assertJsonPath('hallazgos.0.code', 'LOTE_RETENCION_SIN_CUENTA');

        $pedido = $this->pedido([$this->a->id => [$diego]]);
        $pedido['empresas'][0]['incluir_retenciones'] = false;
        $this->postJson('/api/pagos-masivos', $pedido)->assertCreated()->assertJsonPath('data.total_abonos', 1);
    }

    public function test_anular_libera_las_boletas_y_bloquea_la_descarga(): void
    {
        $diego = $this->boleta($this->a, '40000004', 'Quispe', 1700);
        $lote = $this->postJson('/api/pagos-masivos', $this->pedido([$this->a->id => [$diego]]))->assertCreated();
        $loteId = $lote->json('data.id');

        $this->patchJson("/api/pagos-masivos/{$loteId}/anular")->assertOk()->assertJsonPath('data.estado', 'anulado');
        $this->get("/api/pagos-masivos/{$loteId}/zip", ['Accept' => 'application/json'])->assertUnprocessable();
        $this->postJson('/api/pagos-masivos', $this->pedido([$this->a->id => [$diego]]))->assertCreated();
        $this->getJson('/api/pagos-masivos')->assertOk()->assertJsonCount(2, 'data');
    }
}
