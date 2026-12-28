<?php

namespace App\Modules\Nominas\Models;

use App\Modules\Personas\Models\Colaborador;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Orden judicial de retención (pensión de alimentos) sobre la remuneración de
 * un colaborador en planilla. Sin EmpresaScope a propósito: siempre se
 * consulta por colaborador_id, que ya pertenece a una empresa.
 */
#[Fillable([
    'empresa_id', 'colaborador_id', 'tipo', 'valor', 'beneficiario', 'documento_beneficiario', 'tipo_documento_beneficiario',
    'expediente', 'juzgado', 'vigencia_desde', 'vigencia_hasta', 'banco_cuenta', 'banco_id', 'tipo_cuenta', 'numero_cuenta', 'cci', 'observaciones', 'creado_por',
])]
class RetencionJudicial extends Model
{
    public const TIPOS = ['porcentaje', 'monto_fijo'];

    protected $table = 'retenciones_judiciales';

    protected function casts(): array
    {
        return [
            'valor' => 'decimal:2',
            'vigencia_desde' => 'date',
            'vigencia_hasta' => 'date',
        ];
    }

    public function banco(): BelongsTo
    {
        return $this->belongsTo(\App\Modules\Configuracion\Models\Banco::class);
    }

    public function colaborador(): BelongsTo
    {
        return $this->belongsTo(Colaborador::class);
    }

    /** Órdenes vigentes en algún día del período [desde, hasta]. */
    public function scopeVigentesEntre(Builder $query, string $desde, string $hasta): Builder
    {
        return $query->whereDate('vigencia_desde', '<=', $hasta)
            ->where(fn (Builder $q) => $q->whereNull('vigencia_hasta')->orWhereDate('vigencia_hasta', '>=', $desde));
    }
}
