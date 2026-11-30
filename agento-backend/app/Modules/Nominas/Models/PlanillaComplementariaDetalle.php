<?php

namespace App\Modules\Nominas\Models;

use App\Modules\Personas\Models\Colaborador;
use App\Modules\Personas\Support\VinculoLaboral;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

#[Fillable(['planilla_complementaria_id', 'boleta_original_id', 'colaborador_id', 'banco_id', 'tipo_cuenta_snapshot', 'moneda_snapshot', 'numero_cuenta_snapshot', 'cci_snapshot', 'neto_original', 'neto_recalculado', 'diferencia_ingresos', 'diferencia_egresos', 'diferencia_aportaciones', 'diferencia_neta', 'calculo_snapshot'])]
class PlanillaComplementariaDetalle extends Model
{
    protected $table = 'planilla_complementaria_detalles';

    /**
     * Reingreso: una boleta de un vínculo anterior no admite complementarias
     * nuevas (se recalcularían con la ficha del vínculo vigente). Un solo
     * punto para los cinco flujos que crean detalles. No-op para quien no
     * reingresó.
     */
    protected static function booted(): void
    {
        static::creating(function (self $detalle) {
            $boleta = Boleta::with('ciclo:id,fecha_fin')->find($detalle->boleta_original_id);
            $colaborador = $boleta ? Colaborador::withTrashed()->find($boleta->colaborador_id) : null;
            if ($boleta?->ciclo && $colaborador && VinculoLaboral::esDeVinculoAnterior($colaborador, $boleta->ciclo->fecha_fin->toDateString())) {
                throw ValidationException::withMessages([
                    'boleta_ids' => "{$colaborador->nombres} {$colaborador->apellidos} reingresó después de este ciclo: la boleta es de un vínculo anterior y no admite planillas complementarias.",
                ]);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'neto_original' => 'decimal:2', 'neto_recalculado' => 'decimal:2',
            'diferencia_ingresos' => 'decimal:2', 'diferencia_egresos' => 'decimal:2',
            'diferencia_aportaciones' => 'decimal:2', 'diferencia_neta' => 'decimal:2',
            'calculo_snapshot' => 'array',
        ];
    }

    public function complementaria(): BelongsTo { return $this->belongsTo(PlanillaComplementaria::class, 'planilla_complementaria_id'); }
    public function boletaOriginal(): BelongsTo { return $this->belongsTo(Boleta::class, 'boleta_original_id'); }
    public function colaborador(): BelongsTo { return $this->belongsTo(Colaborador::class)->withTrashed(); }

    /**
     * Infiere el tipo de reintegro desde las claves que ya usa el motor de
     * cálculo — mismo criterio en todos los consumidores (Excel de
     * reintegros, boleta imprimible) para que nunca diverjan.
     */
    public function tipoReintegro(): string
    {
        $snapshot = $this->calculo_snapshot ?? [];

        return match (true) {
            isset($snapshot['feriado_regularizado']) => 'Feriado trabajado',
            ! empty($snapshot['descansos_semanales']) => 'Descanso semanal trabajado',
            ! empty($snapshot['reintegros_descuentos']) => 'Reintegro de descuentos',
            ! empty($snapshot['bonos_masivos']) => 'Bono por asistencia',
            collect($snapshot['ingresos'] ?? [])->contains(fn (array $linea) =>
                ($linea['codigo'] ?? null) === 'COMISION' && isset($linea['agregado_por'])
            ) => 'Comisión por ventas',
            collect($snapshot['ingresos'] ?? [])->contains(fn (array $linea) =>
                ($linea['codigo'] ?? null) === 'BONIFICACION' && isset($linea['agregado_por'])
            ) => 'Bonificación',
            ! empty($snapshot['horas_extra_regularizadas']) => 'Horas extra',
            default => 'Diferencia de ciclo',
        };
    }
}
