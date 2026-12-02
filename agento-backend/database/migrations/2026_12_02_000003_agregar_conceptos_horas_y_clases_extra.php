<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Conceptos de ingreso «Horas extra» y «Clases extra» para las instructoras de empresas con pago por clases (Firme Studio).
 * Solo INSERTA dos filas nuevas en el catálogo (no toca filas existentes). Son re-ejecutables (insertOrIgnore por código
 * único) y reversibles: el down solo las borra si ninguna boleta ni concepto de período las usa. Solo se ofrecen y aceptan
 * para honorarios de empresas con el pago por clases habilitado (ver CicloRemunerativoService).
 */
return new class extends Migration
{
    private const CONCEPTOS = [
        'HORAS_EXTRA_CLASES' => 'Horas extra',
        'CLASES_EXTRA' => 'Clases extra',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('conceptos_remuneracion')) {
            return;
        }

        foreach (self::CONCEPTOS as $codigo => $nombre) {
            DB::table('conceptos_remuneracion')->insertOrIgnore([
                'codigo' => $codigo,
                'nombre' => $nombre,
                'tipo' => 'ingreso',
                'es_remunerativo_laboral' => false,
                'afecta_renta_5ta' => false,
                'afecta_afp' => false,
                'afecta_essalud' => false,
                'afecta_cts' => false,
                'afecta_gratificacion' => false,
                'afecta_vacaciones' => false,
                'activo' => true,
                'sunat_motivo_estado' => 'Ingreso de honorarios (recibo por honorarios): no se declara en PLAME como remuneración.',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('conceptos_remuneracion')) {
            return;
        }

        foreach (array_keys(self::CONCEPTOS) as $codigo) {
            $id = DB::table('conceptos_remuneracion')->where('codigo', $codigo)->value('id');
            if ($id
                && ! DB::table('colaborador_conceptos_periodo')->where('concepto_id', $id)->exists()
                && ! DB::table('boleta_conceptos')->where('concepto_id', $id)->exists()) {
                DB::table('conceptos_remuneracion')->where('id', $id)->delete();
            }
        }
    }
};
