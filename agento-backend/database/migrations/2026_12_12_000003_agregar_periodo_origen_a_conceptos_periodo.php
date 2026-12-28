<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reintegro en la planilla del mes: un concepto manual puede indicar el mes
 * en que se devengó (periodo_origen, 'YYYY-MM'). Se paga en el ciclo actual
 * con el mismo concepto (y por tanto la misma naturaleza y código PLAME) que
 * tuvo en su mes de origen, y la boleta lo muestra como reintegro.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('colaborador_conceptos_periodo') && ! Schema::hasColumn('colaborador_conceptos_periodo', 'periodo_origen')) {
            Schema::table('colaborador_conceptos_periodo', function (Blueprint $table) {
                $table->string('periodo_origen', 7)->nullable()->after('motivo');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('colaborador_conceptos_periodo', 'periodo_origen')) {
            Schema::table('colaborador_conceptos_periodo', function (Blueprint $table) {
                $table->dropColumn('periodo_origen');
            });
        }
    }
};
