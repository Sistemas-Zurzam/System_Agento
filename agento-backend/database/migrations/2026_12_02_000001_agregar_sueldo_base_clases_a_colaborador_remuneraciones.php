<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sueldo base mensual de la instructora con pago por clases «híbrido»: si tiene valor, su honorario del período es ese
 * sueldo ajustado con lo que informa el sistema externo (faltas, tardanzas, clases cubiertas y clases en que la
 * reemplazaron) en lugar de sumar clase por clase. NULL = pago puro por clases, como hasta ahora. Vive en la
 * remuneración, junto a la tarifa por hora, para tener su propia vigencia e historial.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('colaborador_remuneraciones') && ! Schema::hasColumn('colaborador_remuneraciones', 'sueldo_base_clases')) {
            Schema::table('colaborador_remuneraciones', function (Blueprint $table) {
                $table->decimal('sueldo_base_clases', 12, 2)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('colaborador_remuneraciones', 'sueldo_base_clases')) {
            Schema::table('colaborador_remuneraciones', function (Blueprint $table) {
                $table->dropColumn('sueldo_base_clases');
            });
        }
    }
};
