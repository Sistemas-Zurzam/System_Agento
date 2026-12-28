<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('conceptos_remuneracion')->insertOrIgnore([
            'codigo' => 'HORAS_EXTRA_FERIADOS',
            'nombre' => 'Horas Extra / Feriados',
            'tipo' => 'ingreso',
            'es_remunerativo_laboral' => true,
            'afecta_renta_5ta' => true,
            'afecta_afp' => true,
            'afecta_essalud' => true,
            'afecta_cts' => true,
            'afecta_gratificacion' => true,
            'afecta_vacaciones' => true,
            'activo' => true,
            'sunat_motivo_estado' => 'El importe manual agrupa horas extra y feriados sin desglose de tasas; requiere clasificación PLAME antes de exportar.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $conceptoId = DB::table('conceptos_remuneracion')->where('codigo', 'HORAS_EXTRA_FERIADOS')->value('id');
        if ($conceptoId
            && ! DB::table('colaborador_conceptos_periodo')->where('concepto_id', $conceptoId)->exists()
            && ! DB::table('boleta_conceptos')->where('concepto_id', $conceptoId)->exists()) {
            DB::table('conceptos_remuneracion')->where('id', $conceptoId)->delete();
        }
    }
};
