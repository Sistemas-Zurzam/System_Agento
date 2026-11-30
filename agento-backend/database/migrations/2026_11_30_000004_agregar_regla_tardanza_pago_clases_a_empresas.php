<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Regla de tardanza del pago por clases, por empresa: porcentaje que se descuenta de la clase a la que la instructora
 * llegó tarde y minutos de tolerancia antes de contarla como tardanza. Las filas existentes toman el DEFAULT de la
 * columna (20% y 5 minutos), sin ningún UPDATE; la instructora puede tener su propio porcentaje en su remuneración.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('empresas', 'pago_clases_descuento_tardanza')) {
            Schema::table('empresas', function (Blueprint $table) {
                $table->decimal('pago_clases_descuento_tardanza', 5, 2)->default(20);
            });
        }
        if (! Schema::hasColumn('empresas', 'pago_clases_tolerancia_minutos')) {
            Schema::table('empresas', function (Blueprint $table) {
                $table->unsignedSmallInteger('pago_clases_tolerancia_minutos')->default(5);
            });
        }
    }

    public function down(): void
    {
        foreach (['pago_clases_descuento_tardanza', 'pago_clases_tolerancia_minutos'] as $columna) {
            if (Schema::hasColumn('empresas', $columna)) {
                Schema::table('empresas', function (Blueprint $table) use ($columna) {
                    $table->dropColumn($columna);
                });
            }
        }
    }
};
