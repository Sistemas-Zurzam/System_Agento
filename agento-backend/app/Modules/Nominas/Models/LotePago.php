<?php

namespace App\Modules\Nominas\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Pago masivo de planilla: agrupa abonos de varias empresas y ciclos.
 * Sin EmpresaScope a propósito: un lote puede abarcar varias empresas y el
 * controlador verifica que el usuario tenga acceso a todas las del lote.
 */
#[Fillable([
    'nombre', 'fecha_proceso', 'estado', 'total_abonos', 'monto_total', 'comprobante_ruta', 'comprobante_nombre',
    'referencia_banco', 'creado_por', 'confirmado_por', 'confirmado_at',
])]
class LotePago extends Model
{
    public const GENERADO = 'generado';

    public const PAGADO = 'pagado';

    public const PAGADO_CON_RECHAZOS = 'pagado_con_rechazos';

    public const ANULADO = 'anulado';

    protected $table = 'lotes_pago';

    protected function casts(): array
    {
        return [
            'fecha_proceso' => 'date',
            'monto_total' => 'decimal:2',
            'confirmado_at' => 'datetime',
        ];
    }

    public function archivos(): HasMany
    {
        return $this->hasMany(LotePagoArchivo::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(LotePagoItem::class);
    }

    /** @return list<int> */
    public function empresaIds(): array
    {
        return $this->items()->distinct()->pluck('empresa_id')->map(fn ($id) => (int) $id)->all();
    }
}
