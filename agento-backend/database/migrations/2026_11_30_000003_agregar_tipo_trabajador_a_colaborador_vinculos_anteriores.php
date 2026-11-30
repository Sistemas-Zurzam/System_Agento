<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tipo de trabajador y categoría del vínculo terminado: un reingreso puede
 * pasar de planilla a Recibos por Honorarios (o al revés), y Nóminas los
 * necesita para reconstruir periodos del vínculo anterior (PLAME).
 * Aditiva y nullable: no toca filas existentes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('colaborador_vinculos_anteriores', function (Blueprint $table) {
            if (! Schema::hasColumn('colaborador_vinculos_anteriores', 'tipo_trabajador')) {
                $table->string('tipo_trabajador')->nullable()->after('tipo_contrato');
            }
            if (! Schema::hasColumn('colaborador_vinculos_anteriores', 'categoria_trabajador')) {
                $table->string('categoria_trabajador')->nullable()->after('tipo_trabajador');
            }
        });
    }

    public function down(): void
    {
        Schema::table('colaborador_vinculos_anteriores', function (Blueprint $table) {
            foreach (['categoria_trabajador', 'tipo_trabajador'] as $columna) {
                if (Schema::hasColumn('colaborador_vinculos_anteriores', $columna)) {
                    $table->dropColumn($columna);
                }
            }
        });
    }
};
