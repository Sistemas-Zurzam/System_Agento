<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fecha desde la cual rige el descuento por tardanza del pago por clases. Las clases anteriores a esa fecha no se
 * descuentan aunque la instructora haya llegado tarde. NULL (por defecto) = rige para todas las clases, así que las
 * empresas existentes no cambian y no hace falta ningún UPDATE.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('empresas', 'pago_clases_descuento_desde')) {
            Schema::table('empresas', function (Blueprint $table) {
                $table->date('pago_clases_descuento_desde')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('empresas', 'pago_clases_descuento_desde')) {
            Schema::table('empresas', function (Blueprint $table) {
                $table->dropColumn('pago_clases_descuento_desde');
            });
        }
    }
};
