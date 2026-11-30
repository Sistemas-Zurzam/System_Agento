<?php

namespace App\Modules\Personas\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Vínculo laboral terminado de un colaborador que luego reingresó a la
 * misma empresa. El vínculo vigente vive en la ficha (colaboradores).
 *
 * Sin EmpresaScope, igual que el resto de tablas hijas del colaborador
 * (remuneraciones, condiciones, periodos de prueba): solo se lee a través de
 * Colaborador::vinculosAnteriores() después de verificar la pertenencia del
 * colaborador. Un scope por empresa ACTIVA ocultaría los vínculos a un
 * administrador que opera otra de sus empresas autorizadas.
 */
#[Fillable([
    'empresa_id', 'colaborador_id', 'fecha_ingreso', 'fecha_cese', 'motivo_cese', 'causal_cese',
    'cargo', 'regimen_laboral', 'tipo_contrato', 'tipo_trabajador', 'categoria_trabajador', 'reingreso_fecha', 'reingreso_motivo', 'registrado_por',
])]
class ColaboradorVinculoAnterior extends Model
{
    protected $table = 'colaborador_vinculos_anteriores';

    protected function casts(): array
    {
        return ['fecha_ingreso' => 'date', 'fecha_cese' => 'date', 'reingreso_fecha' => 'date'];
    }

    public function colaborador(): BelongsTo
    {
        return $this->belongsTo(Colaborador::class)->withTrashed();
    }
}
