<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Retención judicial (pensión de alimentos).
 *
 * 1. Tabla retenciones_judiciales: la orden del juzgado por colaborador
 *    (porcentaje o monto fijo, expediente, beneficiario, vigencia).
 * 2. Concepto RETENCION_JUDICIAL (egreso, PLAME 0703 "Descuento autorizado u
 *    ordenado por mandato judicial"). No afecta ninguna base de cálculo.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('retenciones_judiciales')) {
            Schema::create('retenciones_judiciales', function (Blueprint $table) {
                $table->id();
                $table->foreignId('empresa_id')->constrained('empresas');
                $table->foreignId('colaborador_id')->constrained('colaboradores');
                $table->string('tipo', 20); // porcentaje | monto_fijo
                $table->decimal('valor', 12, 2);
                $table->string('beneficiario', 160);
                $table->string('documento_beneficiario', 20)->nullable();
                $table->string('expediente', 80);
                $table->string('juzgado', 160)->nullable();
                $table->date('vigencia_desde');
                $table->date('vigencia_hasta')->nullable();
                $table->string('banco_cuenta', 60)->nullable();
                $table->text('observaciones')->nullable();
                $table->foreignId('creado_por')->nullable()->constrained('users');
                $table->timestamps();
                $table->index(['colaborador_id', 'vigencia_desde']);
            });
        }

        if (Schema::hasTable('conceptos_remuneracion')) {
            DB::table('conceptos_remuneracion')->insertOrIgnore([
                'codigo' => 'RETENCION_JUDICIAL',
                'nombre' => 'Retención judicial (alimentos)',
                'tipo' => 'egreso',
                'codigo_plame' => '0703',
                'es_remunerativo_laboral' => false,
                'afecta_renta_5ta' => false,
                'afecta_afp' => false,
                'afecta_essalud' => false,
                'afecta_cts' => false,
                'afecta_gratificacion' => false,
                'afecta_vacaciones' => false,
                'activo' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('retenciones_judiciales');
        if (Schema::hasTable('conceptos_remuneracion')) {
            $id = DB::table('conceptos_remuneracion')->where('codigo', 'RETENCION_JUDICIAL')->value('id');
            if ($id && ! DB::table('boleta_conceptos')->where('concepto_id', $id)->exists()) {
                DB::table('conceptos_remuneracion')->where('id', $id)->delete();
            }
        }
    }
};
