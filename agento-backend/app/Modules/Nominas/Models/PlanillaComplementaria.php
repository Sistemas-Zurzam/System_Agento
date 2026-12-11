<?php

namespace App\Modules\Nominas\Models;

use App\Modules\Configuracion\Models\Empresa;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['ciclo_id', 'empresa_id', 'nombre', 'motivo', 'estado', 'creado_por', 'aprobado_por', 'aprobado_at', 'pagado_por', 'pagado_at', 'referencia_pago'])]
class PlanillaComplementaria extends Model
{
    protected $table = 'planillas_complementarias';

    protected function casts(): array
    {
        return ['aprobado_at' => 'datetime', 'pagado_at' => 'datetime'];
    }

    public function ciclo(): BelongsTo
    {
        return $this->belongsTo(CicloRemunerativo::class, 'ciclo_id');
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function detalles(): HasMany
    {
        return $this->hasMany(PlanillaComplementariaDetalle::class);
    }

    /** Nombre que PlanillaComplementariaService::crearComisiones() da a los lotes de comisiones. */
    public const PREFIJO_COMISIONES = 'Comisiones pendientes';

    public function esDeComisiones(): bool
    {
        return str_starts_with((string) $this->nombre, self::PREFIJO_COMISIONES);
    }

    private const MESES = ['ENE', 'FEB', 'MAR', 'ABR', 'MAY', 'JUN', 'JUL', 'AGO', 'SET', 'OCT', 'NOV', 'DIC'];

    /**
     * Referencia del lote en los TXT bancarios. Comisiones: «COMISIONES NOV2026 L1»
     * (mes del ciclo y orden del lote; cabe en los 25 caracteres de la cabecera
     * BBVA). Las demás complementarias conservan «COMPLEMENTARIA 186».
     */
    public function etiquetaPago(): string
    {
        if (! $this->esDeComisiones()) {
            return 'COMPLEMENTARIA '.$this->id;
        }
        $inicio = $this->ciclo->fecha_inicio;

        return 'COMISIONES '.self::MESES[$inicio->month - 1].$inicio->year.' L'.$this->numeroLoteComisiones();
    }

    /** Parte variable del nombre del archivo: «2026-11_LOTE1» para comisiones, el id para las demás. */
    public function sufijoArchivo(): string
    {
        return $this->esDeComisiones()
            ? $this->ciclo->fecha_inicio->format('Y-m').'_LOTE'.$this->numeroLoteComisiones()
            : (string) $this->id;
    }

    /** Orden de este lote entre los lotes de comisiones del mismo ciclo (1, 2, …). */
    public function numeroLoteComisiones(): int
    {
        return static::where('ciclo_id', $this->ciclo_id)
            ->where('nombre', 'like', self::PREFIJO_COMISIONES.'%')
            ->where('id', '<=', $this->id)
            ->count();
    }
}
