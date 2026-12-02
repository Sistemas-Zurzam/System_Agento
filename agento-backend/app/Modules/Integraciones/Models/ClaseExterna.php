<?php

namespace App\Modules\Integraciones\Models;

use App\Modules\Configuracion\Models\Scopes\EmpresaScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Clase dictada informada por un sistema externo. Guarda quién era la titular y quién la dictó: la
 * suplencia es que sean distintas (se paga a quien la dictó con su propia tarifa; el cálculo está en
 * ValorizarClases, aquí solo se recibe y se identifica a las personas por DNI).
 */
#[ScopedBy([EmpresaScope::class])]
#[Fillable([
    'lote_id', 'empresa_id', 'clase_id', 'fecha', 'hora_inicio', 'hora_fin', 'tipo_clase', 'sede', 'estado',
    'motivo_suplencia', 'titular_dni', 'titular_nombre', 'titular_colaborador_id',
    'ejecutor_dni', 'ejecutor_nombre', 'ejecutor_colaborador_id', 'observacion', 'tarifa_aplicada', 'monto', 'hora_llegada',
])]
class ClaseExterna extends Model
{
    public const DICTADA = 'dictada';

    public const CANCELADA_ESTUDIO = 'cancelada_estudio';

    public const NO_DICTADA = 'no_dictada';

    /** La clase figura pero aún no se confirmó que se dictó: no se paga hasta que llegue como «dictada». */
    public const SIN_CONFIRMAR = 'sin_confirmar';

    public const ESTADOS = [self::DICTADA, self::CANCELADA_ESTUDIO, self::NO_DICTADA, self::SIN_CONFIRMAR];

    protected $table = 'clases_externas';

    protected function casts(): array
    {
        return ['fecha' => 'date', 'tarifa_aplicada' => 'decimal:2', 'monto' => 'decimal:2'];
    }

    public function lote(): BelongsTo
    {
        return $this->belongsTo(LoteClasesExternas::class, 'lote_id');
    }

    /** Confirmación manual en Agento (por clase_id del proveedor, no por esta fila: sobrevive al reenvío del lote). */
    public function confirmacion(): HasOne
    {
        return $this->hasOne(ConfirmacionClaseExterna::class, 'clase_id', 'clase_id');
    }

    /** Clase «sin confirmar» con confirmación vigente en Agento: se paga a la titular como dictada. */
    public function estaConfirmadaEnAgento(): bool
    {
        return $this->estado === self::SIN_CONFIRMAR && $this->confirmacion?->estaVigente() === true;
    }

    /** Anulaciones manuales de descuento (tardanza o falta) de esta clase, por clase_id del proveedor. */
    public function anulaciones(): HasMany
    {
        return $this->hasMany(AnulacionDescuentoClaseExterna::class, 'clase_id', 'clase_id');
    }

    public function esSuplencia(): bool
    {
        return $this->estado === self::DICTADA
            && $this->ejecutor_dni !== null
            && $this->ejecutor_dni !== $this->titular_dni;
    }
}
