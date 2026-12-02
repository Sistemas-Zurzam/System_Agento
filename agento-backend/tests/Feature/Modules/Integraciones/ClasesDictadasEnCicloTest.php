<?php

namespace Tests\Feature\Modules\Integraciones;

use App\Models\User;
use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Configuracion\Models\ParametroLaboralDefinicion;
use App\Modules\Configuracion\Models\ParametroLaboralValor;
use App\Modules\Configuracion\Models\Permission;
use App\Modules\Configuracion\Models\Role;
use App\Modules\Integraciones\Application\CredencialesIntegracion;
use App\Modules\Integraciones\Models\ClaseExterna;
use App\Modules\Integraciones\Models\CredencialIntegracion;
use App\Modules\Integraciones\Models\LoteClasesExternas;
use App\Modules\Nominas\Application\CalcularReciboHonorarios;
use App\Modules\Personas\Models\Colaborador;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\Concerns\CreaColaboradorDePrueba;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Clases dictadas (Firme Studio) pagadas desde el ciclo mensual de Nóminas: la tarifa por hora es el salario de la
 * remuneración «Por hora» de la instructora; el honorario del período es la suma de lo que valen las clases que
 * dictó (su propia tarifa × duración, también cuando suple a otra). El panel de clases solo revisa lotes: no paga.
 */
class ClasesDictadasEnCicloTest extends TestCase
{
    use CreaColaboradorDePrueba, RefreshDatabase;

    private Empresa $empresa;

    private string $token;

    private Colaborador $luchita;

    private Colaborador $pepita;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->empresa = Empresa::firstOrFail();
        $this->empresa->update(['pago_por_clases_habilitado' => true]);
        $this->token = app(CredencialesIntegracion::class)->crear($this->empresa->id, CredencialIntegracion::FIRME_STUDIO, 'Firme')['token'];

        $this->luchita = $this->instructora('11111111', 'Luchita');
        $this->pepita = $this->instructora('22222222', 'Pepita');

        foreach (['renta_4ta_tasa' => 8, 'renta_4ta_umbral' => 1500] as $clave => $valor) {
            ParametroLaboralValor::create([
                'empresa_id' => $this->empresa->id,
                'definicion_id' => ParametroLaboralDefinicion::where('clave', $clave)->value('id'),
                'regimen_laboral' => 'Locacion de Servicios',
                'vigencia_desde' => '2026-01-01',
                'valor' => $valor,
                'motivo' => 'Configuración de prueba',
            ]);
        }
    }

    private function instructora(string $dni, string $nombre): Colaborador
    {
        $c = $this->crearColaborador($this->empresa, [
            'nombres' => $nombre, 'apellido_paterno' => 'Prueba', 'apellido_materno' => 'Firme', 'numero_documento' => $dni,
            'cargo' => 'Instructora', 'tipo_contrato' => 'locacion_servicios', 'regimen_laboral' => 'Locacion de Servicios',
            'tipo_trabajador' => 'locador',
        ]);
        $c->remuneraciones()->update(['salario' => 0, 'periodicidad_pago' => 'mensual']);

        return $c;
    }

    private function headers(): array
    {
        $usuario = User::where('username', 'test.user')->firstOrFail();
        $usuario->update(['empresa_id' => $this->empresa->id]);

        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($usuario)];
    }

    /** Usuario común de la empresa (NO administrador global) con todos los permisos: ejercita el aislamiento por empresa. */
    private function headersUsuarioComun(): array
    {
        $rol = Role::create(['clave' => 'prueba_clases', 'nombre' => 'Prueba clases']);
        $rol->permissions()->sync(Permission::query()->pluck('id'));
        $usuario = User::factory()->create(['empresa_id' => $this->empresa->id, 'activo' => true, 'token_version' => 0]);
        $usuario->empresas()->updateExistingPivot($this->empresa->id, ['role_id' => $rol->id]);
        $usuario->refresh();
        $this->assertFalse($usuario->esAdministradorGlobal());

        JWTAuth::unsetToken();
        app('tymon.jwt')->unsetToken();
        Auth::forgetGuards();

        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($usuario)];
    }

    /**
     * Tarifa por hora de la instructora: es el «salario» de su remuneración en modo «por_hora». La primera tarifa
     * ajusta la remuneración inicial (para que sea la vigente desde el ingreso); las siguientes agregan una fila
     * de historial con su vigencia, conservando la periodicidad de la última.
     */
    private function tarifa(Colaborador $c, string $monto, string $desde = '2026-01-01'): void
    {
        $actual = $c->remuneraciones()->orderByDesc('vigencia_desde')->orderByDesc('id')->firstOrFail();

        if ($actual->modo_calculo_honorarios !== 'por_hora') {
            $actual->update(['salario' => $monto, 'modo_calculo_honorarios' => 'por_hora']);

            return;
        }

        $c->remuneraciones()->create([
            'salario' => $monto, 'moneda_salario' => 'PEN', 'periodicidad_pago' => $actual->periodicidad_pago,
            'modo_calculo_honorarios' => 'por_hora', 'vigencia_desde' => $desde,
        ]);
    }

    private function clase(string $id, string $titular, string $dicto, string $estado = 'dictada', string $fecha = '2026-11-10'): array
    {
        $dni = ['luchita' => '11111111', 'pepita' => '22222222'];
        $clase = [
            'clase_id' => $id, 'fecha' => $fecha, 'hora_inicio' => '07:00', 'hora_fin' => '08:00', 'estado' => $estado,
            'instructora_titular' => ['dni' => $dni[$titular], 'nombre' => ucfirst($titular)],
        ];
        if ($estado === 'dictada') {
            $clase['instructora_que_dicto'] = ['dni' => $dni[$dicto], 'nombre' => ucfirst($dicto)];
        }

        return $clase;
    }

    private function recibir(array $clases, string $referencia = 'FIRME-2026-11', string $inicio = '2026-11-01', string $fin = '2026-11-30'): LoteClasesExternas
    {
        $this->withHeaders(['X-Api-Key' => $this->token])->postJson('/api/integraciones/firme-studio/clases', [
            'referencia' => $referencia, 'periodo_inicio' => $inicio, 'periodo_fin' => $fin, 'clases' => $clases,
        ])->assertSuccessful();

        return LoteClasesExternas::where('referencia', $referencia)->firstOrFail();
    }

    private function loteBasico(): LoteClasesExternas
    {
        $this->tarifa($this->luchita, '80.00');
        $this->tarifa($this->pepita, '60.00');

        return $this->recibir([
            $this->clase('CL-1', 'luchita', 'pepita'),   // suplencia: Pepita cobra 60 (su propia tarifa, no la de Luchita)
            $this->clase('CL-2', 'pepita', 'pepita'),    // propia: 60
            $this->clase('CL-3', 'luchita', 'luchita', 'cancelada_estudio'),
        ]);
    }

    /** Recibo por honorarios del ciclo de noviembre de 2026. */
    private function recibo(Colaborador $c): array
    {
        return app(CalcularReciboHonorarios::class)->calcular($c->fresh('empresa'), '2026-11-01', '2026-11-30', '2026-11-27');
    }

    private function linea(array $lineas, string $codigo): ?array
    {
        return collect($lineas)->firstWhere('codigo', $codigo);
    }

    // ----- Ciclo mensual de Nóminas -----

    public function test_el_recibo_de_la_instructora_suma_las_clases_dictadas_con_la_tarifa_de_la_titular(): void
    {
        $this->loteBasico();

        $recibo = $this->recibo($this->pepita);

        $honorario = $this->linea($recibo['ingresos'], 'HONORARIO_BRUTO');
        $this->assertEquals(120.0, $honorario['monto']);   // 60 (suplencia, su propia tarifa) + 60 (propia)
        $this->assertStringContainsString('2 clase(s)', $honorario['formula_texto']);
        $this->assertEquals(0.0, $this->linea($recibo['egresos'], 'RETENCION_RENTA_4TA')['monto']);
        $this->assertEquals(120.0, $recibo['neto_a_pagar']);
        $this->assertSame('recibos-honorarios-v4-por-hora', $recibo['snapshot_reglas_version']);
    }

    public function test_una_clase_de_55_minutos_paga_la_hora_completa_y_llegar_tarde_descuenta_el_20(): void
    {
        $this->tarifa($this->luchita, '60.00');
        $puntual = array_replace($this->clase('CL-1', 'luchita', 'luchita'), ['hora_inicio' => '07:00', 'hora_fin' => '07:55', 'hora_llegada' => '06:55']);
        $tarde = array_replace($this->clase('CL-2', 'luchita', 'luchita'), ['hora_inicio' => '08:00', 'hora_fin' => '08:55', 'hora_llegada' => '08:10']);
        $sinLlegada = array_replace($this->clase('CL-3', 'luchita', 'luchita'), ['hora_inicio' => '09:00', 'hora_fin' => '09:55']);
        $this->recibir([$puntual, $tarde, $sinLlegada]);

        $recibo = $this->recibo($this->luchita);

        // 60 (puntual, hora completa) + 48 (60 − 20%) + 60 (sin hora de llegada: no se descuenta)
        $honorario = $this->linea($recibo['ingresos'], 'HONORARIO_BRUTO');
        $this->assertEquals(168.0, $honorario['monto']);
        $this->assertStringContainsString('1 clase(s) con llegada tarde', $honorario['formula_texto']);
        $this->assertStringContainsString('12.00', $honorario['formula_texto']);
    }

    public function test_la_tolerancia_de_la_empresa_y_el_porcentaje_propio_de_la_instructora_mandan_sobre_el_descuento(): void
    {
        $this->tarifa($this->luchita, '60.00');
        $this->tarifa($this->pepita, '60.00');
        $enTolerancia = array_replace($this->clase('CL-1', 'luchita', 'luchita'), ['hora_inicio' => '07:00', 'hora_fin' => '07:55', 'hora_llegada' => '07:05']);
        $tarde = array_replace($this->clase('CL-2', 'luchita', 'luchita'), ['hora_inicio' => '08:00', 'hora_fin' => '08:55', 'hora_llegada' => '08:06']);
        $tardePepita = array_replace($this->clase('CL-3', 'pepita', 'pepita'), ['hora_inicio' => '09:00', 'hora_fin' => '09:55', 'hora_llegada' => '09:06']);
        $this->recibir([$enTolerancia, $tarde, $tardePepita]);

        // Empresa: 20% y 5 minutos. Llegar a los 5 minutos justos no es tarde; a los 6 sí.
        $this->assertEquals(108.0, $this->linea($this->recibo($this->luchita)['ingresos'], 'HONORARIO_BRUTO')['monto']);

        // Luchita tiene su propio porcentaje (50%); Pepita sigue con el de la empresa, que ahora es 10%.
        $this->luchita->remuneraciones()->update(['descuento_tardanza_pct' => '50']);
        $this->empresa->update(['pago_clases_descuento_tardanza' => 10]);

        $luchita = $this->linea($this->recibo($this->luchita)['ingresos'], 'HONORARIO_BRUTO');
        $this->assertEquals(90.0, $luchita['monto']);   // 60 + (60 − 50%)
        $this->assertStringContainsString('−50%', $luchita['formula_texto']);
        $pepita = $this->linea($this->recibo($this->pepita)['ingresos'], 'HONORARIO_BRUTO');
        $this->assertEquals(54.0, $pepita['monto']);   // 60 − 10%

        // Una tolerancia mayor deja sin descuento la llegada de 6 minutos.
        $this->empresa->update(['pago_clases_tolerancia_minutos' => 10]);
        $this->assertEquals(120.0, $this->linea($this->recibo($this->luchita)['ingresos'], 'HONORARIO_BRUTO')['monto']);
    }

    public function test_las_clases_anteriores_a_la_fecha_de_inicio_del_descuento_no_se_descuentan(): void
    {
        $this->tarifa($this->luchita, '60.00');
        $antes = array_replace($this->clase('CL-1', 'luchita', 'luchita'), ['fecha' => '2026-11-14', 'hora_llegada' => '07:30']);
        $desde = array_replace($this->clase('CL-2', 'luchita', 'luchita'), ['fecha' => '2026-11-16', 'hora_llegada' => '07:30']);
        $this->recibir([$antes, $desde]);

        // Sin fecha de inicio el descuento rige para ambas: 48 + 48.
        $this->assertEquals(96.0, $this->linea($this->recibo($this->luchita)['ingresos'], 'HONORARIO_BRUTO')['monto']);

        // Desde el 16: la del 14 no se descuenta (60) y la del 16 sí (48).
        $this->empresa->update(['pago_clases_descuento_desde' => '2026-11-16']);
        $this->assertEquals(108.0, $this->linea($this->recibo($this->luchita)['ingresos'], 'HONORARIO_BRUTO')['monto']);
    }

    public function test_un_porcentaje_de_cero_exonera_a_la_instructora_del_descuento(): void
    {
        $this->tarifa($this->luchita, '60.00');
        $this->luchita->remuneraciones()->update(['descuento_tardanza_pct' => '0']);
        $this->recibir([array_replace($this->clase('CL-1', 'luchita', 'luchita'), ['hora_llegada' => '07:30'])]);

        $honorario = $this->linea($this->recibo($this->luchita)['ingresos'], 'HONORARIO_BRUTO');

        $this->assertEquals(60.0, $honorario['monto']);
        $this->assertStringNotContainsString('llegada tarde', $honorario['formula_texto']);
    }

    public function test_las_clases_sin_confirmar_no_se_pagan(): void
    {
        $this->tarifa($this->luchita, '60.00');
        $sinConfirmar = array_replace($this->clase('CL-1', 'luchita', 'luchita', 'sin_confirmar'), []);
        $this->recibir([$sinConfirmar, $this->clase('CL-2', 'luchita', 'luchita')]);

        $this->assertEquals(60.0, $this->linea($this->recibo($this->luchita)['ingresos'], 'HONORARIO_BRUTO')['monto']);
    }

    public function test_una_clase_sin_confirmar_confirmada_en_agento_se_paga_a_la_titular_y_se_puede_revertir(): void
    {
        $this->tarifa($this->luchita, '60.00');
        $this->recibir([
            $this->clase('CL-1', 'luchita', 'luchita', 'sin_confirmar'),
            $this->clase('CL-2', 'luchita', 'luchita'),
        ]);
        $claseId = ClaseExterna::where('clase_id', 'CL-1')->value('id');
        $monto = fn () => $this->linea($this->recibo($this->luchita)['ingresos'], 'HONORARIO_BRUTO')['monto'];

        $this->assertEquals(60.0, $monto());   // la sin confirmar no se paga

        $this->postJson("/api/clases-externas/clases/{$claseId}/confirmar", ['motivo' => 'Recepción olvidó marcar'], $this->headers())->assertOk();
        $this->assertEquals(120.0, $monto());

        $this->deleteJson("/api/clases-externas/clases/{$claseId}/confirmacion", ['motivo' => 'Se confirmó por error'], $this->headers())->assertOk();
        $this->assertEquals(60.0, $monto());
    }

    public function test_la_confirmacion_en_agento_sobrevive_al_reenvio_del_lote(): void
    {
        $this->tarifa($this->luchita, '60.00');
        $clases = [$this->clase('CL-1', 'luchita', 'luchita', 'sin_confirmar')];
        $this->recibir($clases);
        $claseId = ClaseExterna::where('clase_id', 'CL-1')->value('id');
        $this->postJson("/api/clases-externas/clases/{$claseId}/confirmar", ['motivo' => 'Sí asistió'], $this->headers())->assertOk();

        $this->recibir($clases);   // Firme reenvía el lote y las filas se reemplazan

        $this->assertEquals(60.0, $this->linea($this->recibo($this->luchita)['ingresos'], 'HONORARIO_BRUTO')['monto']);
    }

    public function test_confirmar_exige_motivo_y_una_clase_sin_confirmar(): void
    {
        $this->tarifa($this->luchita, '60.00');
        $this->recibir([
            $this->clase('CL-1', 'luchita', 'luchita', 'sin_confirmar'),
            $this->clase('CL-2', 'luchita', 'luchita'),
        ]);
        $sin = ClaseExterna::where('clase_id', 'CL-1')->value('id');
        $dictada = ClaseExterna::where('clase_id', 'CL-2')->value('id');

        $this->postJson("/api/clases-externas/clases/{$sin}/confirmar", [], $this->headers())->assertUnprocessable();
        $this->postJson("/api/clases-externas/clases/{$dictada}/confirmar", ['motivo' => 'No corresponde'], $this->headers())->assertUnprocessable();
        $this->deleteJson("/api/clases-externas/clases/{$sin}/confirmacion", ['motivo' => 'Sin confirmación previa'], $this->headers())->assertUnprocessable();
    }

    public function test_quien_titular_no_dicto_ninguna_clase_cobra_cero(): void
    {
        $this->loteBasico();

        $this->assertEquals(0.0, $this->linea($this->recibo($this->luchita)['ingresos'], 'HONORARIO_BRUTO')['monto']);
    }

    public function test_el_monto_depende_de_la_duracion_de_cada_clase(): void
    {
        $this->tarifa($this->luchita, '45.00');
        $larga = $this->clase('CL-1', 'luchita', 'luchita');
        $larga['hora_fin'] = '08:30';
        $this->recibir([$larga]);

        $this->assertEquals(67.5, $this->linea($this->recibo($this->luchita)['ingresos'], 'HONORARIO_BRUTO')['monto']);
    }

    public function test_usa_la_tarifa_vigente_a_la_fecha_de_cada_clase(): void
    {
        $this->tarifa($this->luchita, '80.00', '2026-01-01');
        $this->tarifa($this->luchita, '95.00', '2026-11-15');
        $this->recibir([
            $this->clase('CL-1', 'luchita', 'luchita', 'dictada', '2026-11-10'),  // 80
            $this->clase('CL-2', 'luchita', 'luchita', 'dictada', '2026-11-20'),  // 95
        ]);

        $this->assertEquals(175.0, $this->linea($this->recibo($this->luchita)['ingresos'], 'HONORARIO_BRUTO')['monto']);
    }

    public function test_retiene_4ta_en_el_ciclo_cuando_el_honorario_supera_el_umbral(): void
    {
        $this->tarifa($this->pepita, '800.00');
        $this->recibir([$this->clase('CL-1', 'pepita', 'pepita'), $this->clase('CL-2', 'pepita', 'pepita')]);

        $recibo = $this->recibo($this->pepita);

        $this->assertEquals(1600.0, $this->linea($recibo['ingresos'], 'HONORARIO_BRUTO')['monto']);
        $this->assertEquals(128.0, $this->linea($recibo['egresos'], 'RETENCION_RENTA_4TA')['monto']);
        $this->assertEquals(1472.0, $recibo['neto_a_pagar']);
    }

    public function test_no_retiene_con_suspension_de_retenciones(): void
    {
        $this->pepita->update(['tiene_suspension_renta_4ta' => true]);
        $this->tarifa($this->pepita, '800.00');
        $this->recibir([$this->clase('CL-1', 'pepita', 'pepita'), $this->clase('CL-2', 'pepita', 'pepita')]);

        $recibo = $this->recibo($this->pepita);

        $this->assertEquals(0.0, $this->linea($recibo['egresos'], 'RETENCION_RENTA_4TA')['monto']);
        $this->assertEquals(1600.0, $recibo['neto_a_pagar']);
    }

    public function test_solo_cuentan_las_clases_del_periodo(): void
    {
        $this->tarifa($this->pepita, '60.00');
        $this->recibir([
            $this->clase('CL-1', 'pepita', 'pepita', 'dictada', '2026-10-28'),   // octubre
            $this->clase('CL-2', 'pepita', 'pepita', 'dictada', '2026-11-10'),   // noviembre
        ], 'FIRME-MIXTO', '2026-10-25', '2026-11-30');

        $this->assertEquals(60.0, $this->linea($this->recibo($this->pepita)['ingresos'], 'HONORARIO_BRUTO')['monto']);
    }

    public function test_un_lote_anulado_no_se_paga_y_sus_clases_pueden_reenviarse(): void
    {
        $lote = $this->loteBasico();
        $this->postJson("/api/clases-externas/lotes/{$lote->id}/anular", ['motivo' => 'Enviado por error'], $this->headers())->assertOk();

        $this->assertEquals(0.0, $this->linea($this->recibo($this->pepita)['ingresos'], 'HONORARIO_BRUTO')['monto']);

        // Las mismas clases en otro lote ya no se marcan como «enviada en otro lote».
        $nuevo = $this->recibir([$this->clase('CL-2', 'pepita', 'pepita')], 'FIRME-REENVIO');
        $this->assertNull(ClaseExterna::where('lote_id', $nuevo->id)->firstOrFail()->observacion);
        $this->assertEquals(60.0, $this->linea($this->recibo($this->pepita)['ingresos'], 'HONORARIO_BRUTO')['monto']);
    }

    public function test_una_clase_enviada_en_dos_lotes_vigentes_se_paga_una_sola_vez(): void
    {
        $this->tarifa($this->pepita, '60.00');
        $this->recibir([$this->clase('CL-2', 'pepita', 'pepita')], 'FIRME-A');
        $this->recibir([$this->clase('CL-2', 'pepita', 'pepita')], 'FIRME-B');

        $this->assertEquals(60.0, $this->linea($this->recibo($this->pepita)['ingresos'], 'HONORARIO_BRUTO')['monto']);
    }

    public function test_la_suplente_cobra_su_tarifa_aunque_la_titular_no_tenga_tarifa_por_hora(): void
    {
        $this->tarifa($this->pepita, '60.00');   // Luchita (titular) SIN tarifa por hora: no hace falta, cobra quien dictó
        $this->recibir([$this->clase('CL-1', 'luchita', 'pepita'), $this->clase('CL-2', 'pepita', 'pepita')]);

        $recibo = $this->recibo($this->pepita);

        $this->assertEquals(120.0, $this->linea($recibo['ingresos'], 'HONORARIO_BRUTO')['monto']);
        $this->assertStringNotContainsString('sin tarifa', mb_strtolower(implode(' ', $recibo['alertas'])));
    }

    public function test_cada_suplente_cobra_su_propia_tarifa_y_no_la_de_la_titular(): void
    {
        $this->tarifa($this->luchita, '80.00');
        $this->tarifa($this->pepita, '60.00');
        $this->recibir([
            $this->clase('CL-1', 'luchita', 'pepita'),   // Pepita cubre a Luchita: 60
            $this->clase('CL-2', 'pepita', 'luchita'),   // Luchita cubre a Pepita: 80
        ]);

        $this->assertEquals(60.0, $this->linea($this->recibo($this->pepita)['ingresos'], 'HONORARIO_BRUTO')['monto']);
        $this->assertEquals(80.0, $this->linea($this->recibo($this->luchita)['ingresos'], 'HONORARIO_BRUTO')['monto']);
    }

    public function test_por_hora_no_genera_descuentos_ni_horas_extra_sobre_la_tarifa(): void
    {
        $this->loteBasico();

        $recibo = $this->recibo($this->pepita);

        foreach (['HE_25', 'HE_35', 'HE_100'] as $codigo) {
            $this->assertNull($this->linea($recibo['ingresos'], $codigo));
        }
        $this->assertNull($this->linea($recibo['egresos'], 'DESCUENTO_FALTA'));
        $this->assertNull($this->linea($recibo['egresos'], 'DESCUENTO_TARDANZA'));
    }

    public function test_un_locador_normal_no_cambia_con_la_integracion(): void
    {
        $locador = $this->instructora('33333333', 'Locador');
        $locador->remuneraciones()->update(['salario' => 2000, 'periodicidad_pago' => 'mensual']);

        $recibo = $this->recibo($locador);

        $this->assertEquals(2000.0, $this->linea($recibo['ingresos'], 'HONORARIO_BRUTO')['monto']);
        $this->assertSame('recibos-honorarios-v2-asistencia-configurable', $recibo['snapshot_reglas_version']);
    }

    // ----- Reglas de la ficha del colaborador -----

    public function test_por_hora_solo_se_acepta_para_locadores_de_empresas_habilitadas_con_periodicidad_mensual(): void
    {
        $h = $this->headers();
        $url = "/api/colaboradores/{$this->luchita->id}/remuneracion";
        $cuerpo = ['salario' => 45, 'moneda_salario' => 'PEN', 'periodicidad_pago' => 'mensual', 'modo_calculo_honorarios' => 'por_hora', 'vigencia_desde' => '2026-11-01'];

        $this->putJson($url, $cuerpo, $h)->assertOk();

        $this->putJson($url, [...$cuerpo, 'periodicidad_pago' => 'semanal'], $h)->assertStatus(422)->assertJsonValidationErrors('periodicidad_pago');

        $this->empresa->update(['pago_por_clases_habilitado' => false]);
        $this->putJson($url, [...$cuerpo, 'salario' => 50], $h)->assertStatus(422)->assertJsonValidationErrors('modo_calculo_honorarios');
    }

    // ----- Panel de lotes (solo revisión) -----

    public function test_el_panel_calcula_montos_estimados_pero_no_paga(): void
    {
        $lote = $this->loteBasico();

        $this->postJson("/api/clases-externas/lotes/{$lote->id}/calcular", [], $this->headers())->assertOk()
            ->assertJsonPath('data.estado', 'recibido')
            ->assertJsonPath('data.total_estimado', 120);

        $suplida = ClaseExterna::where('clase_id', 'CL-1')->firstOrFail();
        $this->assertSame('60.00', $suplida->monto);
        $this->assertSame('60.00', $suplida->tarifa_aplicada);
        $this->assertSame('0.00', ClaseExterna::where('clase_id', 'CL-3')->firstOrFail()->monto);
    }

    public function test_el_panel_marca_observada_una_clase_sin_tarifa_y_la_corrige_al_cargarla(): void
    {
        $this->tarifa($this->pepita, '60.00');   // Luchita (quien dicta CL-1) SIN tarifa
        $lote = $this->recibir([$this->clase('CL-1', 'luchita', 'luchita'), $this->clase('CL-2', 'pepita', 'pepita')]);
        $h = $this->headers();

        $this->postJson("/api/clases-externas/lotes/{$lote->id}/calcular", [], $h)->assertOk()->assertJsonPath('data.estado', 'observado');
        $this->assertStringContainsString('tarifa por hora', ClaseExterna::where('clase_id', 'CL-1')->firstOrFail()->observacion);

        $this->tarifa($this->luchita, '80.00');
        $this->postJson("/api/clases-externas/lotes/{$lote->id}/calcular", [], $h)->assertOk()->assertJsonPath('data.estado', 'recibido');
        $this->assertNull(ClaseExterna::where('clase_id', 'CL-1')->firstOrFail()->observacion);
    }

    public function test_un_lote_anulado_no_se_recalcula_ni_se_reactiva(): void
    {
        $lote = $this->loteBasico();
        $h = $this->headers();
        $this->postJson("/api/clases-externas/lotes/{$lote->id}/anular", [], $h)->assertStatus(422);
        $this->postJson("/api/clases-externas/lotes/{$lote->id}/anular", ['motivo' => 'Enviado por error'], $h)
            ->assertOk()->assertJsonPath('data.estado', 'anulado');

        $this->postJson("/api/clases-externas/lotes/{$lote->id}/calcular", [], $h)->assertStatus(422);
        $this->assertSame('anulado', $lote->fresh()->estado);
    }

    public function test_el_panel_ya_no_tiene_acciones_de_pago(): void
    {
        $lote = $this->loteBasico();

        foreach (['aprobar', 'pagar', 'bbva-netcash/exportar'] as $accion) {
            $this->postJson("/api/clases-externas/lotes/{$lote->id}/{$accion}", [], $this->headers())->assertStatus(404);
        }
        $this->getJson('/api/clases-externas/tarifas', $this->headers())->assertStatus(404);
    }

    public function test_el_listado_y_el_detalle_muestran_las_clases(): void
    {
        $lote = $this->loteBasico();
        $h = $this->headers();
        $this->postJson("/api/clases-externas/lotes/{$lote->id}/calcular", [], $h)->assertOk();

        $this->getJson('/api/clases-externas/lotes', $h)->assertOk()->assertJsonPath('data.0.referencia', 'FIRME-2026-11');
        $this->getJson("/api/clases-externas/lotes/{$lote->id}", $h)->assertOk()
            ->assertJsonCount(3, 'data.clases')
            ->assertJsonPath('data.clases.0.suplencia', true);
    }

    public function test_un_lote_de_otra_empresa_no_es_accesible_ni_aparece_en_el_listado(): void
    {
        $otra = Empresa::factory()->create();
        $ajeno = LoteClasesExternas::withoutGlobalScopes()->create([
            'empresa_id' => $otra->id, 'proveedor' => 'firme_studio', 'referencia' => 'AJENO',
            'periodo_inicio' => '2026-11-01', 'periodo_fin' => '2026-11-30',
        ]);
        $propio = $this->loteBasico();
        $h = $this->headersUsuarioComun();

        $estado = $this->getJson("/api/clases-externas/lotes/{$ajeno->id}", $h)->getStatusCode();
        $this->assertContains($estado, [403, 404], "ver lote ajeno → {$estado}");
        foreach (['calcular', 'anular'] as $accion) {
            $estado = $this->postJson("/api/clases-externas/lotes/{$ajeno->id}/{$accion}", ['motivo' => 'x'], $h)->getStatusCode();
            $this->assertContains($estado, [403, 404], "{$accion} lote ajeno → {$estado}");
        }

        $this->getJson('/api/clases-externas/lotes', $h)->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $propio->id);
    }

    public function test_el_usuario_y_la_empresa_exponen_si_el_pago_por_clases_esta_habilitado(): void
    {
        $this->getJson('/api/me', $this->headers())->assertOk()->assertJsonPath('data.empresa.pago_por_clases_habilitado', true);
    }

    // ----- Pago híbrido: sueldo base ajustado con faltas, tardanzas y reemplazos -----

    private function sueldoBase(Colaborador $c, string $monto): void
    {
        $c->remuneraciones()->orderByDesc('vigencia_desde')->orderByDesc('id')->firstOrFail()->update(['sueldo_base_clases' => $monto]);
    }

    /** Lo que se le paga por el período (neto; en estos casos el honorario no supera el umbral de retención). */
    private function honorario(Colaborador $c): float
    {
        return (float) $this->recibo($c)['neto_a_pagar'];
    }

    public function test_con_sueldo_base_una_falta_de_la_titular_descuenta_una_hora_a_su_tarifa(): void
    {
        $this->tarifa($this->luchita, '60.00');
        $this->sueldoBase($this->luchita, '1000.00');
        $this->recibir([
            $this->clase('CL-1', 'luchita', 'luchita'),            // la dictó ella: ya está en el sueldo base
            $this->clase('CL-2', 'luchita', 'luchita', 'no_dictada'),   // faltó: −60
        ]);

        $this->assertEquals(940.0, $this->honorario($this->luchita));
    }

    public function test_con_sueldo_base_quien_cubre_suma_su_tarifa_y_la_reemplazada_resta_la_suya(): void
    {
        $this->tarifa($this->luchita, '80.00');
        $this->tarifa($this->pepita, '60.00');
        $this->sueldoBase($this->luchita, '1000.00');
        $this->sueldoBase($this->pepita, '500.00');
        $this->recibir([$this->clase('CL-1', 'luchita', 'pepita')]);   // Pepita cubre a Luchita

        $this->assertEquals(920.0, $this->honorario($this->luchita));   // 1000 − 80 (su tarifa)
        $this->assertEquals(560.0, $this->honorario($this->pepita));    // 500 + 60 (su propia tarifa)
    }

    public function test_con_sueldo_base_la_tardanza_en_una_clase_propia_descuenta_el_porcentaje(): void
    {
        $this->tarifa($this->luchita, '60.00');
        $this->sueldoBase($this->luchita, '1000.00');
        $tarde = array_replace($this->clase('CL-1', 'luchita', 'luchita'), ['hora_inicio' => '08:00', 'hora_fin' => '08:55', 'hora_llegada' => '08:10']);
        $this->recibir([$tarde]);

        $recibo = $this->recibo($this->luchita);
        $this->assertEquals(988.0, $recibo['neto_a_pagar']);   // 1000 − 20% de 60
        $this->assertStringContainsString('1 clase(s) con llegada tarde', $this->linea($recibo['egresos'], 'DESCUENTO_TARDANZA_CLASES')['formula_texto']);
    }

    public function test_con_sueldo_base_las_clases_canceladas_y_sin_confirmar_no_ajustan_nada(): void
    {
        $this->tarifa($this->luchita, '60.00');
        $this->sueldoBase($this->luchita, '1000.00');
        $this->recibir([
            $this->clase('CL-1', 'luchita', 'luchita', 'cancelada_estudio'),
            $this->clase('CL-2', 'luchita', 'luchita', 'sin_confirmar'),
        ]);

        $this->assertEquals(1000.0, $this->honorario($this->luchita));
    }

    public function test_con_sueldo_base_el_honorario_nunca_baja_de_cero(): void
    {
        $this->tarifa($this->luchita, '60.00');
        $this->sueldoBase($this->luchita, '50.00');
        $this->recibir([
            $this->clase('CL-1', 'luchita', 'luchita', 'no_dictada'),
            $this->clase('CL-2', 'luchita', 'luchita', 'no_dictada'),
        ]);

        $this->assertEquals(0.0, $this->honorario($this->luchita));
    }

    public function test_sin_sueldo_base_se_sigue_pagando_solo_por_clases_dictadas(): void
    {
        $this->tarifa($this->luchita, '60.00');
        $this->recibir([
            $this->clase('CL-1', 'luchita', 'luchita'),
            $this->clase('CL-2', 'luchita', 'luchita', 'no_dictada'),
        ]);

        $this->assertEquals(60.0, $this->honorario($this->luchita));
    }

    // ----- Anular descuentos (tardanza y falta) -----

    private function claseTarde(string $id): array
    {
        return array_replace($this->clase($id, 'luchita', 'luchita'), ['hora_inicio' => '08:00', 'hora_fin' => '08:55', 'hora_llegada' => '08:10']);
    }

    public function test_anular_la_tardanza_paga_la_clase_completa_y_se_puede_restaurar(): void
    {
        $this->tarifa($this->luchita, '60.00');
        $this->recibir([$this->claseTarde('CL-1')]);
        $claseId = ClaseExterna::where('clase_id', 'CL-1')->value('id');
        $monto = fn () => $this->linea($this->recibo($this->luchita)['ingresos'], 'HONORARIO_BRUTO')['monto'];

        $this->assertEquals(48.0, $monto());

        $this->postJson("/api/clases-externas/clases/{$claseId}/anular-descuento", ['motivo' => 'Tráfico justificado'], $this->headers())->assertOk();
        $this->assertEquals(60.0, $monto());

        $this->deleteJson("/api/clases-externas/clases/{$claseId}/anulacion-descuento", ['motivo' => 'Se anuló por error'], $this->headers())->assertOk();
        $this->assertEquals(48.0, $monto());
    }

    public function test_la_anulacion_de_la_tardanza_sobrevive_al_reenvio_del_lote(): void
    {
        $this->tarifa($this->luchita, '60.00');
        $this->recibir([$this->claseTarde('CL-1')]);
        $claseId = ClaseExterna::where('clase_id', 'CL-1')->value('id');
        $this->postJson("/api/clases-externas/clases/{$claseId}/anular-descuento", ['motivo' => 'Tráfico justificado'], $this->headers())->assertOk();

        $this->recibir([$this->claseTarde('CL-1')]);

        $this->assertEquals(60.0, $this->honorario($this->luchita));
    }

    public function test_anular_la_falta_no_resta_al_sueldo_base(): void
    {
        $this->tarifa($this->luchita, '60.00');
        $this->sueldoBase($this->luchita, '1000.00');
        $this->recibir([$this->clase('CL-1', 'luchita', 'luchita', 'no_dictada')]);
        $claseId = ClaseExterna::where('clase_id', 'CL-1')->value('id');

        $this->assertEquals(940.0, $this->honorario($this->luchita));

        $this->postJson("/api/clases-externas/clases/{$claseId}/anular-descuento", ['motivo' => 'Permiso autorizado'], $this->headers())->assertOk();
        $this->assertEquals(1000.0, $this->honorario($this->luchita));

        $this->deleteJson("/api/clases-externas/clases/{$claseId}/anulacion-descuento", ['motivo' => 'Se anuló por error'], $this->headers())->assertOk();
        $this->assertEquals(940.0, $this->honorario($this->luchita));
    }

    public function test_anular_descuento_exige_motivo_y_una_clase_con_tardanza_o_falta(): void
    {
        $this->tarifa($this->luchita, '60.00');
        $this->recibir([$this->clase('CL-1', 'luchita', 'luchita'), $this->claseTarde('CL-2')]);
        $puntual = ClaseExterna::where('clase_id', 'CL-1')->value('id');
        $tarde = ClaseExterna::where('clase_id', 'CL-2')->value('id');

        $this->postJson("/api/clases-externas/clases/{$tarde}/anular-descuento", [], $this->headers())->assertUnprocessable();
        $this->postJson("/api/clases-externas/clases/{$puntual}/anular-descuento", ['motivo' => 'No corresponde'], $this->headers())->assertUnprocessable();
        $this->deleteJson("/api/clases-externas/clases/{$tarde}/anulacion-descuento", ['motivo' => 'Sin anulación previa'], $this->headers())->assertUnprocessable();
    }

    public function test_el_detalle_del_lote_informa_el_descuento_y_su_anulacion(): void
    {
        $this->tarifa($this->luchita, '60.00');
        $lote = $this->recibir([$this->claseTarde('CL-1')]);
        $claseId = ClaseExterna::where('clase_id', 'CL-1')->value('id');
        $this->postJson("/api/clases-externas/lotes/{$lote->id}/calcular", [], $this->headers())->assertOk();

        $this->getJson("/api/clases-externas/lotes/{$lote->id}", $this->headers())
            ->assertOk()
            ->assertJsonPath('data.clases.0.descuento_tardanza', 12)
            ->assertJsonPath('data.clases.0.anulacion', null);

        $this->postJson("/api/clases-externas/clases/{$claseId}/anular-descuento", ['motivo' => 'Tráfico justificado'], $this->headers())->assertOk();

        $this->getJson("/api/clases-externas/lotes/{$lote->id}", $this->headers())
            ->assertOk()
            ->assertJsonPath('data.clases.0.descuento_tardanza', 0)
            ->assertJsonPath('data.clases.0.anulacion.tipo', 'tardanza')
            ->assertJsonPath('data.clases.0.anulacion.motivo', 'Tráfico justificado');
    }

    // ----- Resumen por instructora -----

    public function test_el_resumen_por_instructora_muestra_reemplazos_faltas_tardanzas_y_el_total_estimado(): void
    {
        $this->tarifa($this->luchita, '80.00');
        $this->tarifa($this->pepita, '60.00');
        $this->sueldoBase($this->luchita, '1000.00');
        $lote = $this->recibir([
            $this->clase('CL-1', 'luchita', 'pepita'),                      // Pepita cubre a Luchita
            $this->clase('CL-2', 'luchita', 'luchita', 'no_dictada'),       // Luchita faltó
            array_replace($this->clase('CL-3', 'pepita', 'pepita'), ['hora_inicio' => '08:00', 'hora_fin' => '08:55', 'hora_llegada' => '08:10']),
        ]);

        $respuesta = $this->getJson("/api/clases-externas/lotes/{$lote->id}/resumen", $this->headers())->assertOk()->json('data');
        $luchita = collect($respuesta)->firstWhere('nombre', 'Luchita');
        $pepita = collect($respuesta)->firstWhere('nombre', 'Pepita');

        $this->assertSame('sueldo_base', $luchita['modo']);
        $this->assertCount(1, $luchita['reemplazadas']);
        $this->assertSame('Pepita', $luchita['reemplazadas'][0]['por']);
        $this->assertSame('80.00', $luchita['totales']['reemplazadas']);
        $this->assertCount(1, $luchita['faltas']);
        $this->assertSame('840.00', $luchita['estimado']);   // 1000 − 80 (la cubrieron) − 80 (falta)

        $this->assertSame('por_clases', $pepita['modo']);
        $this->assertCount(1, $pepita['cubiertas']);
        $this->assertSame('Luchita', $pepita['cubiertas'][0]['a']);
        $this->assertSame('60.00', $pepita['totales']['cubiertas']);
        $this->assertSame(1, $pepita['propias']);
        $this->assertSame('12.00', $pepita['totales']['tardanzas']);
        $this->assertSame('108.00', $pepita['estimado']);   // 60 (cubrió) + 48 (propia con 20 % de tardanza)
    }

    public function test_el_resumen_por_instructora_coincide_con_el_recibo_del_ciclo(): void
    {
        $this->tarifa($this->luchita, '80.00');
        $this->tarifa($this->pepita, '60.00');
        $this->sueldoBase($this->luchita, '1000.00');
        $lote = $this->recibir([
            $this->clase('CL-1', 'luchita', 'pepita'),
            $this->clase('CL-2', 'luchita', 'luchita', 'no_dictada'),
        ]);

        $resumen = collect($this->getJson("/api/clases-externas/lotes/{$lote->id}/resumen", $this->headers())->json('data'));

        $this->assertEquals((float) $resumen->firstWhere('nombre', 'Luchita')['estimado'], $this->honorario($this->luchita));
        $this->assertEquals((float) $resumen->firstWhere('nombre', 'Pepita')['estimado'], $this->honorario($this->pepita));
    }
    // ----- Boleta del pago híbrido: bruto acordado y ajustes en líneas -----

    public function test_la_boleta_con_sueldo_base_muestra_el_bruto_acordado_y_cada_ajuste_en_su_linea(): void
    {
        $this->tarifa($this->luchita, '80.00');
        $this->tarifa($this->pepita, '60.00');
        $this->sueldoBase($this->luchita, '1000.00');
        $this->sueldoBase($this->pepita, '500.00');
        $this->recibir([
            $this->clase('CL-1', 'luchita', 'pepita'),                      // Pepita cubre a Luchita
            $this->clase('CL-2', 'luchita', 'luchita', 'no_dictada'),       // Luchita faltó
            array_replace($this->clase('CL-3', 'pepita', 'pepita'), ['hora_inicio' => '08:00', 'hora_fin' => '08:55', 'hora_llegada' => '08:10']),
        ]);

        $luchita = $this->recibo($this->luchita);
        $this->assertEquals(1000.0, $this->linea($luchita['ingresos'], 'HONORARIO_BRUTO')['monto']);   // el sueldo acordado
        $noBrindadas = $this->linea($luchita['egresos'], 'DESCUENTO_CLASE_NO_BRINDADA');
        $this->assertEquals(160.0, $noBrindadas['monto']);   // 1 falta + 1 reemplazo, a 80
        $this->assertStringContainsString('1 falta(s) y 1 clase(s) en que la reemplazaron', $noBrindadas['formula_texto']);
        $this->assertEquals(840.0, $luchita['neto_a_pagar']);

        $pepita = $this->recibo($this->pepita);
        $this->assertEquals(500.0, $this->linea($pepita['ingresos'], 'HONORARIO_BRUTO')['monto']);
        $this->assertEquals(60.0, $this->linea($pepita['ingresos'], 'CLASES_EXTRA')['monto']);   // lo que cubrió, sin su tardanza
        $this->assertEquals(12.0, $this->linea($pepita['egresos'], 'DESCUENTO_TARDANZA_CLASES')['monto']);
        $this->assertEquals(548.0, $pepita['neto_a_pagar']);   // 500 + 60 − 12
    }

    public function test_la_boleta_con_sueldo_base_cuadra_cuando_los_descuentos_superan_al_sueldo(): void
    {
        $this->tarifa($this->luchita, '60.00');
        $this->sueldoBase($this->luchita, '50.00');
        $this->recibir([
            $this->clase('CL-1', 'luchita', 'luchita', 'no_dictada'),
            $this->clase('CL-2', 'luchita', 'luchita', 'no_dictada'),
        ]);

        $recibo = $this->recibo($this->luchita);

        $this->assertEquals(0.0, $recibo['neto_a_pagar']);
        $this->assertEquals(50.0, $this->linea($recibo['egresos'], 'DESCUENTO_CLASE_NO_BRINDADA')['monto']);   // recortado al sueldo
    }

    public function test_la_boleta_sin_sueldo_base_no_agrega_lineas_de_ajuste(): void
    {
        $this->tarifa($this->luchita, '60.00');
        $this->recibir([$this->clase('CL-1', 'luchita', 'luchita'), $this->clase('CL-2', 'luchita', 'luchita', 'no_dictada')]);

        $recibo = $this->recibo($this->luchita);

        $this->assertNull($this->linea($recibo['egresos'], 'DESCUENTO_CLASE_NO_BRINDADA'));
        $this->assertNull($this->linea($recibo['ingresos'], 'CLASES_EXTRA'));
        $this->assertEquals(60.0, $this->linea($recibo['ingresos'], 'HONORARIO_BRUTO')['monto']);
    }

    public function test_sin_sueldo_base_anular_la_falta_paga_la_clase_a_la_titular(): void
    {
        $this->tarifa($this->luchita, '60.00');
        $lote = $this->recibir([
            $this->clase('CL-1', 'luchita', 'luchita'),
            $this->clase('CL-2', 'luchita', 'luchita', 'no_dictada'),   // Firme la marcó falta, pero sí la dictó
        ]);
        $claseId = ClaseExterna::where('clase_id', 'CL-2')->value('id');

        $this->assertEquals(60.0, $this->honorario($this->luchita));

        $this->postJson("/api/clases-externas/clases/{$claseId}/anular-descuento", ['motivo' => 'Sí dictó la clase'], $this->headers())->assertOk();
        $this->assertEquals(120.0, $this->honorario($this->luchita));

        $resumen = collect($this->getJson("/api/clases-externas/lotes/{$lote->id}/resumen", $this->headers())->json('data'))->firstWhere('nombre', 'Luchita');
        $this->assertSame('120.00', $resumen['estimado']);   // el resumen coincide con la boleta

        $this->deleteJson("/api/clases-externas/clases/{$claseId}/anulacion-descuento", ['motivo' => 'Se anuló por error'], $this->headers())->assertOk();
        $this->assertEquals(60.0, $this->honorario($this->luchita));
    }
}
