<?php

namespace App\Modules\Integraciones\Models;

use App\Models\User;
use App\Modules\Configuracion\Models\Scopes\EmpresaScope;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una clase «sin confirmar» en el sistema externo que alguien con permiso confirmó en Agento. Está vigente mientras
 * `revertida_at` sea null; entonces la clase se paga a su titular como si hubiera llegado «dictada».
 */
#[ScopedBy([EmpresaScope::class])]
#[Fillable(['empresa_id', 'clase_id', 'motivo', 'confirmado_por', 'revertida_at', 'revertida_por', 'motivo_reversion'])]
class ConfirmacionClaseExterna extends Model
{
    protected $table = 'clases_externas_confirmaciones';

    protected function casts(): array
    {
        return ['revertida_at' => 'datetime'];
    }

    public function confirmador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmado_por');
    }

    public function estaVigente(): bool
    {
        return $this->revertida_at === null;
    }
}
