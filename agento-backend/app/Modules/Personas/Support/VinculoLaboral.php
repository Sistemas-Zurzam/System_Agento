<?php

namespace App\Modules\Personas\Support;

use App\Modules\Personas\Models\Colaborador;
use App\Modules\Personas\Models\ColaboradorVinculoAnterior;

/**
 * Qué vínculo laboral del colaborador corresponde a un periodo.
 *
 * La ficha (colaboradores) guarda solo el vínculo VIGENTE; los terminados
 * por un reingreso viven en colaborador_vinculos_anteriores. Quien trabaje
 * sobre un periodo (cálculo de planilla, AFPnet, PLAME) pide aquí al
 * colaborador "visto" en ese periodo.
 *
 * Para un colaborador sin reingresos, o cuando el periodo cae en el vínculo
 * vigente, devuelve EL MISMO objeto sin consultar nada: el comportamiento es
 * idéntico al de siempre. Ver docs/decisiones/ADR-reingreso-colaborador.md.
 */
final class VinculoLaboral
{
    /** Atributos que cambian entre vínculos y se reemplazan al proyectar. */
    private const ATRIBUTOS_DEL_VINCULO = [
        'fecha_ingreso', 'fecha_cese', 'motivo_cese', 'causal_cese',
        'cargo', 'regimen_laboral', 'tipo_contrato', 'tipo_trabajador', 'categoria_trabajador',
    ];

    /**
     * Colaborador tal como era en el vínculo que cubre [desde, hasta].
     *
     * Si el periodo cae en un vínculo anterior, devuelve una COPIA en memoria
     * con las fechas y datos contractuales de ese vínculo. La copia no queda
     * "sucia": guardarla nunca escribe esos valores en la ficha.
     */
    public static function proyectar(Colaborador $colaborador, string $desde, string $hasta): Colaborador
    {
        $desde = substr($desde, 0, 10);
        $hasta = substr($hasta, 0, 10);

        if (self::vigenteSeSolapa($colaborador, $desde, $hasta)) {
            return $colaborador;
        }

        $vinculo = self::anteriorEn($colaborador->id, $desde, $hasta);
        if (! $vinculo) {
            return $colaborador;
        }

        $atributos = $colaborador->getAttributes();
        foreach (self::ATRIBUTOS_DEL_VINCULO as $campo) {
            $valor = $vinculo->getRawOriginal($campo);
            // Vínculos archivados antes de guardar tipo/categoría conservan el
            // dato de la ficha (no había otro).
            if ($valor !== null || in_array($campo, ['fecha_cese', 'motivo_cese', 'causal_cese', 'categoria_trabajador'], true)) {
                $atributos[$campo] = $valor;
            }
        }
        $atributos['activo'] = false;

        $copia = clone $colaborador;
        $copia->setRawAttributes($atributos, true);

        return $copia;
    }

    /** Vínculo anterior (archivado) que se superpone con [desde, hasta]; el más reciente si hay varios. */
    public static function anteriorEn(int $colaboradorId, string $desde, string $hasta): ?ColaboradorVinculoAnterior
    {
        return ColaboradorVinculoAnterior::query()
            ->where('colaborador_id', $colaboradorId)
            ->whereDate('fecha_ingreso', '<=', $hasta)
            ->whereDate('fecha_cese', '>=', $desde)
            ->orderByDesc('fecha_ingreso')
            ->first();
    }

    /** ¿El periodo que termina en $finPeriodo es anterior al vínculo vigente (pertenece a uno archivado)? */
    public static function esDeVinculoAnterior(Colaborador $colaborador, string $finPeriodo): bool
    {
        return $colaborador->fecha_ingreso !== null
            && substr($finPeriodo, 0, 10) < $colaborador->fecha_ingreso->toDateString()
            && ColaboradorVinculoAnterior::query()->where('colaborador_id', $colaborador->id)->exists();
    }

    /** ¿Ese cese corresponde a un vínculo ya archivado por un reingreso? */
    public static function esCeseDeVinculoAnterior(int $colaboradorId, string $fechaCese): bool
    {
        return ColaboradorVinculoAnterior::query()
            ->where('colaborador_id', $colaboradorId)
            ->whereDate('fecha_cese', substr($fechaCese, 0, 10))
            ->exists();
    }

    private static function vigenteSeSolapa(Colaborador $colaborador, string $desde, string $hasta): bool
    {
        if ($colaborador->fecha_ingreso === null) {
            return true; // sin datos para decidir: se conserva el comportamiento de siempre
        }

        return $colaborador->fecha_ingreso->toDateString() <= $hasta
            && ($colaborador->fecha_cese === null || $colaborador->fecha_cese->toDateString() >= $desde);
    }
}
