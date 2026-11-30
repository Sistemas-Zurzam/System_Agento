<?php

namespace App\Modules\Personas\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Confirmación, para un ejercicio, de si el locador presentó su constancia
 * de suspensión de retenciones de 4ta categoría. Sin EmpresaScope, como las
 * demás tablas hijas del colaborador: se lee a través de él.
 */
#[Fillable(['empresa_id', 'colaborador_id', 'anio', 'presento', 'confirmado_por'])]
class ColaboradorSuspensionRenta4ta extends Model
{
    protected $table = 'colaborador_suspensiones_renta_4ta';

    protected function casts(): array
    {
        return ['anio' => 'integer', 'presento' => 'boolean'];
    }

    public function colaborador(): BelongsTo
    {
        return $this->belongsTo(Colaborador::class)->withTrashed();
    }

    public function confirmadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmado_por');
    }
}
