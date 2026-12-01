<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Concepto de descuento manual para el pago por clases (Firme Studio): clases pagadas que la instructora no brindó
 * (faltas que el cálculo automático no detectó). Solo INSERTA una fila nueva en el catálogo (no toca filas existentes). Es re-ejecutable
 * (insertOrIgnore por código único) y reversible: el down solo lo borra si ninguna boleta ni concepto de período lo usa.
 */
return new class extends Migration
{
    private const CODIGO = 'DESCUENTO_CLASE_NO_BRINDADA';

    public function up(): void
    {
        if (! Schema::hasTable('conceptos_remuneracion')) {
            return;
        }

        DB::table('conceptos_remuneracion')->insertOrIgnore([
            'codigo' => self::CODIGO,
            'nombre' => 'Descuento por clase no brindada',
            'tipo' => 'egreso',
            'es_remunerativo_laboral' => false,
            'afecta_renta_5ta' => false,
            'afecta_afp' => false,
            'afecta_essalud' => false,
            'afecta_cts' => false,
            'afecta_gratificacion' => false,
            'afecta_vacaciones' => false,
            'activo' => true,
            'sunat_motivo_estado' => 'Concepto operativo de descuento; requiere clasificación SUNAT explícita antes de declararse en PLAME.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('conceptos_remuneracion')) {
            return;
        }

        $id = DB::table('conceptos_remuneracion')->where('codigo', self::CODIGO)->value('id');
        if ($id
            && ! DB::table('colaborador_conceptos_periodo')->where('concepto_id', $id)->exists()
            && ! DB::table('boleta_conceptos')->where('concepto_id', $id)->exists()) {
            DB::table('conceptos_remuneracion')->where('id', $id)->delete();
        }
    }
};
