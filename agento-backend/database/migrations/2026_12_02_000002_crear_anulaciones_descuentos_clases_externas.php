<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Anulación manual, dentro de Agento, del descuento que el cálculo aplica a una clase del sistema externo: la tardanza de
 * una clase dictada («tardanza») o la falta de una titular en el pago híbrido con sueldo base («falta»). Se guarda aparte
 * de la clase y por `clase_id` del proveedor, no por la fila del lote, para sobrevivir a que el proveedor reenvíe el lote.
 * Quién la anuló y por qué queda registrado; revertirla conserva la fila (revertida_at) como evidencia.
 *
 * Tabla nueva, aditiva y re-ejecutable. No toca datos existentes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('clases_externas_anulaciones')) {
            return;
        }

        Schema::create('clases_externas_anulaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->string('clase_id', 60);
            $table->string('tipo', 20);
            $table->string('motivo', 500);
            $table->foreignId('anulado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revertida_at')->nullable();
            $table->foreignId('revertida_por')->nullable()->constrained('users')->nullOnDelete();
            $table->string('motivo_reversion', 500)->nullable();
            $table->timestamps();
            $table->unique(['empresa_id', 'clase_id', 'tipo'], 'clases_anul_empresa_clase_tipo_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clases_externas_anulaciones');
    }
};
