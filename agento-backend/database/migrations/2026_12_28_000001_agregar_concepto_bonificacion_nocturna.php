<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Concepto de ingreso «Bonificación por trabajo nocturno»: monto manual, remunerativo (afecto a AFP/ONP, EsSalud, 5ta y
 * beneficios sociales). Solo INSERTA una fila nueva en el catálogo; es re-ejecutable (insertOrIgnore por código único) y
 * reversible: el down solo la borra si ninguna boleta ni concepto de período la usa.
 */
return new class extends Migration
{
    private const CODIGO = 'BONIFICACION_NOCTURNA';

    public function up(): void
    {
        if (! Schema::hasTable('conceptos_remuneracion')) {
            return;
        }

        DB::table('conceptos_remuneracion')->insertOrIgnore([
            'codigo' => self::CODIGO,
            'nombre' => 'Bonificación por trabajo nocturno',
            'tipo' => 'ingreso',
            'codigo_plame' => '0303',
            'es_remunerativo_laboral' => true,
            'afecta_renta_5ta' => true,
            'afecta_afp' => true,
            'afecta_essalud' => true,
            'afecta_cts' => true,
            'afecta_gratificacion' => true,
            'afecta_vacaciones' => true,
            'activo' => true,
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
