<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Horas extra y comisiones pagadas fuera de las planillas de Agento (meses
 * anteriores a usar el sistema o comisiones pagadas por otra vía), por
 * colaborador y mes. Solo alimentan el promedio de remuneraciones variables
 * de la gratificación; no generan boletas ni modifican las existentes.
 * Tabla nueva y aditiva.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('variables_fuera_planilla')) {
            return;
        }

        Schema::create('variables_fuera_planilla', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->foreignId('colaborador_id')->constrained('colaboradores');
            $table->date('periodo'); // primer día del mes al que corresponde el monto
            $table->string('codigo', 20); // HORAS_EXTRA | COMISION
            $table->decimal('monto', 12, 2);
            $table->string('motivo', 255);
            $table->foreignId('registrado_por')->nullable()->constrained('users');
            $table->timestamps();
            $table->index(['empresa_id', 'colaborador_id', 'periodo'], 'vfp_empresa_colaborador_periodo_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('variables_fuera_planilla');
    }
};
