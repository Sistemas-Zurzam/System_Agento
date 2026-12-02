<?php

namespace App\Modules\Integraciones\Models;

use App\Models\User;
use App\Modules\Configuracion\Models\Scopes\EmpresaScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Descuento de una clase del sistema externo que alguien con permiso anuló en Agento: la tardanza de una clase dictada o
 * la falta de la titular (pago híbrido con sueldo base). Está vigente mientras `revertida_at` sea null; entonces el cálculo
 * no aplica ese descuento.
 */
#[ScopedBy([EmpresaScope::class])]
#[Fillable(['empresa_id', 'clase_id', 'tipo', 'motivo', 'anulado_por', 'revertida_at', 'revertida_por', 'motivo_reversion'])]
class AnulacionDescuentoClaseExterna extends Model
{
    public const TARDANZA = 'tardanza';

    public const FALTA = 'falta';

    protected $table = 'clases_externas_anulaciones';

    protected function casts(): array
    {
        return ['revertida_at' => 'datetime'];
    }

    public function anulador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'anulado_por');
    }

    public function estaVigente(): bool
    {
        return $this->revertida_at === null;
    }
}
