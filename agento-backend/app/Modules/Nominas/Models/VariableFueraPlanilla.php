<?php

namespace App\Modules\Nominas\Models;

use App\Models\User;
use App\Modules\Configuracion\Models\Scopes\EmpresaScope;
use App\Modules\Personas\Models\Colaborador;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Hora extra o comisión pagada fuera de las planillas de Agento (p. ej. un
 * mes anterior a usar el sistema). Solo cuenta para el promedio de
 * remuneraciones variables de la gratificación.
 */
#[ScopedBy([EmpresaScope::class])]
#[Fillable(['empresa_id', 'colaborador_id', 'periodo', 'codigo', 'monto', 'motivo', 'registrado_por'])]
class VariableFueraPlanilla extends Model
{
    public const CODIGOS = ['HORAS_EXTRA', 'COMISION'];

    protected $table = 'variables_fuera_planilla';

    protected function casts(): array
    {
        return [
            'periodo' => 'date',
            'monto' => 'decimal:2',
        ];
    }

    public function colaborador(): BelongsTo
    {
        return $this->belongsTo(Colaborador::class)->withTrashed();
    }

    public function registradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrado_por');
    }
}
