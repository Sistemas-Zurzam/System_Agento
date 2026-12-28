<?php

namespace App\Modules\Nominas\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'lote_pago_id', 'lote_pago_archivo_id', 'empresa_id', 'ciclo_id', 'boleta_id', 'colaborador_id', 'tipo',
    'retencion_judicial_id', 'beneficiario_nombre', 'beneficiario_documento', 'banco', 'cuenta_enmascarada',
    'monto', 'estado', 'motivo_rechazo',
])]
class LotePagoItem extends Model
{
    public const HABER = 'haber';

    public const RETENCION = 'retencion_judicial';

    public const PENDIENTE = 'pendiente';

    public const PAGADO = 'pagado';

    public const RECHAZADO = 'rechazado';

    public const MOTIVOS_RECHAZO = [
        'Cuenta inexistente o cerrada',
        'Documento no coincide con el titular',
        'Cuenta bloqueada o embargada',
        'CCI inválido',
        'Otro',
    ];

    protected $table = 'lote_pago_items';

    protected function casts(): array
    {
        return ['monto' => 'decimal:2'];
    }

    public function lote(): BelongsTo
    {
        return $this->belongsTo(LotePago::class, 'lote_pago_id');
    }

    public function archivo(): BelongsTo
    {
        return $this->belongsTo(LotePagoArchivo::class, 'lote_pago_archivo_id');
    }
}
