<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vínculos laborales ya terminados de un colaborador que reingresó
 * (dominio Personas). La ficha del colaborador sigue representando el
 * vínculo vigente; aquí se archiva el anterior al registrar un reingreso.
 * Tabla nueva y aditiva: no hay backfill, solo nacen filas con cada
 * reingreso (ver docs/decisiones/ADR-reingreso-colaborador.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('colaborador_vinculos_anteriores')) {
            return;
        }

        Schema::create('colaborador_vinculos_anteriores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->foreignId('colaborador_id')->constrained('colaboradores')->cascadeOnDelete();
            $table->date('fecha_ingreso');
            $table->date('fecha_cese');
            $table->string('motivo_cese')->nullable();
            $table->string('causal_cese')->nullable();
            $table->string('cargo')->nullable();
            $table->string('regimen_laboral')->nullable();
            $table->string('tipo_contrato')->nullable();
            $table->date('reingreso_fecha');
            $table->text('reingreso_motivo');
            $table->foreignId('registrado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['colaborador_id', 'fecha_ingreso'], 'colab_vinculos_ant_colab_ingreso_unique');
            $table->index(['empresa_id', 'colaborador_id'], 'colab_vinculos_ant_empresa_colab_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('colaborador_vinculos_anteriores');
    }
};
