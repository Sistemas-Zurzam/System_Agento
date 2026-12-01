<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Confirmación manual, dentro de Agento, de clases que el sistema externo informa «sin confirmar» (la instructora sí la
 * dictó pero recepción no marcó su llegada). Se guarda aparte de la clase y por `clase_id` del proveedor, no por la fila
 * del lote: así sobrevive a que el proveedor reenvíe el lote (que reemplaza las filas de clases_externas). Quién la
 * confirmó y por qué queda registrado; revertir la confirmación conserva la fila (revertida_at) como evidencia.
 *
 * Tabla nueva, aditiva y re-ejecutable. No toca datos existentes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('clases_externas_confirmaciones')) {
            return;
        }

        Schema::create('clases_externas_confirmaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->string('clase_id', 60);
            $table->string('motivo', 500);
            $table->foreignId('confirmado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revertida_at')->nullable();
            $table->foreignId('revertida_por')->nullable()->constrained('users')->nullOnDelete();
            $table->string('motivo_reversion', 500)->nullable();
            $table->timestamps();
            $table->unique(['empresa_id', 'clase_id'], 'clases_confirm_empresa_clase_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clases_externas_confirmaciones');
    }
};
