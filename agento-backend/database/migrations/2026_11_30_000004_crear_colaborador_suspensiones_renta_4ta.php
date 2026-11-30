<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Confirmación por ejercicio (año) de si un locador presentó la constancia de
 * suspensión de retenciones de renta de 4ta categoría (dominio Personas).
 * La constancia vale por ejercicio: cada año se confirma de nuevo, y la fila
 * de cada año queda como historial. Tabla nueva y aditiva, sin backfill.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('colaborador_suspensiones_renta_4ta')) {
            return;
        }

        Schema::create('colaborador_suspensiones_renta_4ta', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->foreignId('colaborador_id')->constrained('colaboradores')->cascadeOnDelete();
            $table->unsignedSmallInteger('anio');
            $table->boolean('presento');
            $table->foreignId('confirmado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['colaborador_id', 'anio'], 'colab_susp_4ta_colab_anio_unique');
            $table->index(['empresa_id', 'anio'], 'colab_susp_4ta_empresa_anio_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('colaborador_suspensiones_renta_4ta');
    }
};
