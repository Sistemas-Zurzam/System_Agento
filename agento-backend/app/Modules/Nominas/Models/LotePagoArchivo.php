<?php

namespace App\Modules\Nominas\Models;

use App\Modules\Configuracion\Models\Empresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'lote_pago_id', 'empresa_id', 'cuenta_cargo_id', 'formato', 'tipo_planilla', 'nombre_archivo',
    'contenido_base64', 'abonos', 'monto',
])]
class LotePagoArchivo extends Model
{
    public const TELECREDITO_BCP = 'telecredito_bcp';

    public const BBVA_NETCASH = 'bbva_netcash';

    public const EXCEL_OTROS_BANCOS = 'excel_otros_bancos';

    protected $table = 'lote_pago_archivos';

    protected $hidden = ['contenido_base64'];

    protected function casts(): array
    {
        return ['monto' => 'decimal:2'];
    }

    public function lote(): BelongsTo
    {
        return $this->belongsTo(LotePago::class, 'lote_pago_id');
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(LotePagoItem::class);
    }
}
