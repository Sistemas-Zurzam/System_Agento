<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Normativa vigente (revisión del 12/12/2026):
 *
 * 1. RMV S/ 1,230 desde el 01/10/2026 (DS 015-2026-TR). Las empresas que se
 *    inicializaron con S/ 1,130 y nunca registraron el cambio siguen
 *    calculando EsSalud mínimo, asignación familiar y la alerta de sueldo
 *    mínimo con el valor viejo. Se agrega el tramo nuevo con su fecha real
 *    solo donde falta (no toca valores ya registrados ni boletas emitidas:
 *    las boletas de octubre y noviembre cambian solo si se recalculan).
 * 2. El parámetro horas_extra_tasa_nocturna se usa solo para el concepto
 *    HE_100 (feriado o día de descanso trabajado sin descanso sustitutorio,
 *    sobretasa de 100% del DL 713). El nombre "Tasa nocturna/feriado"
 *    llevaba a configurar ahí el recargo nocturno, que no es hora extra.
 */
return new class extends Migration
{
    private const VIGENCIA = '2026-10-01';

    private const RMV = 1230;

    private const MOTIVO = 'RMV S/ 1,230 desde 01/10/2026 (DS 015-2026-TR) — migración normativa';

    public function up(): void
    {
        DB::table('parametro_laboral_definiciones')
            ->where('clave', 'horas_extra_tasa_nocturna')
            ->update(['nombre' => 'Tasa feriado o descanso trabajado (sobretasa 100%)']);

        $definicionId = DB::table('parametro_laboral_definiciones')->where('clave', 'rmv')->value('id');
        if (! $definicionId) {
            return;
        }

        $grupos = DB::table('parametro_laboral_valores')
            ->where('definicion_id', $definicionId)
            ->select('empresa_id', 'regimen_laboral')
            ->distinct()
            ->get();

        foreach ($grupos as $g) {
            $base = DB::table('parametro_laboral_valores')
                ->where('definicion_id', $definicionId)
                ->where('empresa_id', $g->empresa_id)
                ->where('regimen_laboral', $g->regimen_laboral);

            if ((clone $base)->whereDate('vigencia_desde', '>=', self::VIGENCIA)->exists()) {
                continue; // la empresa ya registró una RMV desde octubre
            }

            $vigente = (clone $base)->whereDate('vigencia_desde', '<', self::VIGENCIA)->orderByDesc('vigencia_desde')->value('valor');
            if ($vigente === null || (float) $vigente >= self::RMV) {
                continue;
            }

            DB::table('parametro_laboral_valores')->insert([
                'empresa_id' => $g->empresa_id,
                'definicion_id' => $definicionId,
                'regimen_laboral' => $g->regimen_laboral,
                'vigencia_desde' => self::VIGENCIA,
                'valor' => self::RMV,
                'motivo' => self::MOTIVO,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('parametro_laboral_valores')->where('motivo', self::MOTIVO)->delete();
        DB::table('parametro_laboral_definiciones')
            ->where('clave', 'horas_extra_tasa_nocturna')
            ->update(['nombre' => 'Tasa nocturna/feriado']);
    }
};
