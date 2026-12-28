<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pago masivo de planilla.
 *
 * 1. lotes_pago: un pago masivo que puede abarcar varias empresas y ciclos.
 * 2. lote_pago_archivos: un archivo por empresa, cuenta de cargo y tipo de
 *    planilla (Telecrédito BCP, BBVA Net Cash o Excel para otros bancos).
 * 3. lote_pago_items: cada abono (neto del trabajador o retención judicial al
 *    beneficiario) con su estado: pendiente, pagado o rechazado.
 * 4. Datos bancarios estructurados del beneficiario de la retención judicial,
 *    necesarios para abonarle por archivo.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('lotes_pago')) {
            Schema::create('lotes_pago', function (Blueprint $table) {
                $table->id();
                $table->string('nombre', 120);
                $table->date('fecha_proceso');
                // generado | pagado | pagado_con_rechazos | anulado
                $table->string('estado', 30)->default('generado');
                $table->unsignedInteger('total_abonos')->default(0);
                $table->decimal('monto_total', 14, 2)->default(0);
                $table->string('comprobante_ruta')->nullable();
                $table->string('comprobante_nombre')->nullable();
                $table->string('referencia_banco', 120)->nullable();
                $table->foreignId('creado_por')->nullable()->constrained('users');
                $table->foreignId('confirmado_por')->nullable()->constrained('users');
                $table->timestamp('confirmado_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('lote_pago_archivos')) {
            Schema::create('lote_pago_archivos', function (Blueprint $table) {
                $table->id();
                $table->foreignId('lote_pago_id')->constrained('lotes_pago')->cascadeOnDelete();
                $table->foreignId('empresa_id')->constrained('empresas');
                $table->foreignId('cuenta_cargo_id')->nullable()->constrained('empresa_cuentas_bancarias');
                $table->string('formato', 30); // telecredito_bcp | bbva_netcash | excel_otros_bancos
                $table->string('tipo_planilla', 20); // planilla | honorarios
                $table->string('nombre_archivo');
                $table->longText('contenido_base64');
                $table->unsignedInteger('abonos')->default(0);
                $table->decimal('monto', 14, 2)->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('lote_pago_items')) {
            Schema::create('lote_pago_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('lote_pago_id')->constrained('lotes_pago')->cascadeOnDelete();
                $table->foreignId('lote_pago_archivo_id')->nullable()->constrained('lote_pago_archivos')->nullOnDelete();
                $table->foreignId('empresa_id')->constrained('empresas');
                $table->foreignId('ciclo_id')->constrained('ciclos_remunerativos');
                $table->foreignId('boleta_id')->constrained('boletas');
                $table->foreignId('colaborador_id')->constrained('colaboradores');
                $table->string('tipo', 30); // haber | retencion_judicial
                $table->foreignId('retencion_judicial_id')->nullable()->constrained('retenciones_judiciales');
                $table->string('beneficiario_nombre', 200);
                $table->string('beneficiario_documento', 20)->nullable();
                $table->string('banco', 60)->nullable();
                $table->string('cuenta_enmascarada', 40)->nullable();
                $table->decimal('monto', 12, 2);
                $table->string('estado', 20)->default('pendiente'); // pendiente | pagado | rechazado
                $table->string('motivo_rechazo', 255)->nullable();
                $table->timestamps();
                $table->index(['boleta_id', 'tipo', 'estado']);
            });
        }

        Schema::table('retenciones_judiciales', function (Blueprint $table) {
            if (! Schema::hasColumn('retenciones_judiciales', 'banco_id')) {
                $table->foreignId('banco_id')->nullable()->after('banco_cuenta')->constrained('bancos');
                $table->string('tipo_cuenta', 20)->nullable()->after('banco_id'); // ahorro | corriente | maestra
                $table->string('numero_cuenta', 30)->nullable()->after('tipo_cuenta');
                $table->string('cci', 20)->nullable()->after('numero_cuenta');
                $table->string('tipo_documento_beneficiario', 20)->default('DNI')->after('documento_beneficiario');
            }
        });
    }

    public function down(): void
    {
        Schema::table('retenciones_judiciales', function (Blueprint $table) {
            if (Schema::hasColumn('retenciones_judiciales', 'banco_id')) {
                $table->dropConstrainedForeignId('banco_id');
                $table->dropColumn(['tipo_cuenta', 'numero_cuenta', 'cci', 'tipo_documento_beneficiario']);
            }
        });
        Schema::dropIfExists('lote_pago_items');
        Schema::dropIfExists('lote_pago_archivos');
        Schema::dropIfExists('lotes_pago');
    }
};
