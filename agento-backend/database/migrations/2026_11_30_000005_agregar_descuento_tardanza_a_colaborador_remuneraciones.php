<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Porcentaje de descuento por llegar tarde a una clase propio de la instructora (pago por clases). NULL = usa el de la
 * empresa. Vive en la remuneración, junto a la tarifa por hora, para tener su propia vigencia e historial.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('colaborador_remuneraciones') && ! Schema::hasColumn('colaborador_remuneraciones', 'descuento_tardanza_pct')) {
            Schema::table('colaborador_remuneraciones', function (Blueprint $table) {
                $table->decimal('descuento_tardanza_pct', 5, 2)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('colaborador_remuneraciones', 'descuento_tardanza_pct')) {
            Schema::table('colaborador_remuneraciones', function (Blueprint $table) {
                $table->dropColumn('descuento_tardanza_pct');
            });
        }
    }
};
