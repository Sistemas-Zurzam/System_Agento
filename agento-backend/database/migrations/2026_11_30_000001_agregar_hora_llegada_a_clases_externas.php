<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hora a la que llegó la instructora que dictó la clase, según el sistema externo. Se guarda tal cual la informa el
 * proveedor; si llegó después de la hora de inicio, el pago de esa clase lleva el descuento por tardanza. Columna nueva,
 * nula por defecto: las clases ya recibidas quedan sin hora de llegada y no se descuentan.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('clases_externas') && ! Schema::hasColumn('clases_externas', 'hora_llegada')) {
            Schema::table('clases_externas', function (Blueprint $table) {
                $table->time('hora_llegada')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('clases_externas') && Schema::hasColumn('clases_externas', 'hora_llegada')) {
            Schema::table('clases_externas', function (Blueprint $table) {
                $table->dropColumn('hora_llegada');
            });
        }
    }
};
