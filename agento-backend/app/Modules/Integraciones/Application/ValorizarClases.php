<?php

namespace App\Modules\Integraciones\Application;

use App\Modules\Integraciones\Domain\CalculadoraPagoClases;
use App\Modules\Integraciones\Models\ClaseExterna;
use App\Modules\Personas\Models\Colaborador;
use App\Modules\Personas\Models\ColaboradorRemuneracion;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Pone precio a un conjunto de clases dictadas: tarifa por hora de la titular vigente a la fecha de cada clase ×
 * duración de la clase, con un mínimo de una hora, menos el 20% si llegó tarde (reglas en Domain\CalculadoraPagoClases). La tarifa por hora es el «salario» de la remuneración
 * vigente de la titular cuando su modo de cálculo es «por_hora» (se registra en la ficha del colaborador).
 *
 * Lo usan dos consumidores: el panel de clases (para ver el monto estimado de cada clase) y el ciclo mensual de
 * Nóminas, a través de PagoPorClasesDelPeriodo.
 */
class ValorizarClases
{
    /** Cada clase se paga como mínimo una hora completa: las de 55 minutos valen la tarifa entera. */
    private const MINUTOS_HORA_COMPLETA = 60;

    public function __construct(private readonly CalculadoraPagoClases $calculadora) {}

    /**
     * @param  Collection<int, ClaseExterna>  $clases
     * @return array{
     *     clases: array<string, array{monto: string, tarifa: ?string, motivo: ?string}>,
     *     por_colaborador: array<int, array{clases: int, bruto: string}>
     * }
     */
    public function ejecutar(Collection $clases, int $empresaId): array
    {
        // ColaboradorRemuneracion no tiene empresa_id: se limita a colaboradores de la empresa.
        $idsTitulares = Colaborador::where('empresa_id', $empresaId)
            ->whereIn('id', $clases->pluck('titular_colaborador_id')->filter()->unique()->all())
            ->pluck('id')->all();
        $remuneraciones = ColaboradorRemuneracion::whereIn('colaborador_id', $idsTitulares)
            ->orderByDesc('vigencia_desde')->orderByDesc('id')->get()->groupBy('colaborador_id');

        $entrada = [];
        foreach ($clases as $clase) {
            // Una clase observada por otro motivo (DNI desconocido, fuera de periodo, duplicada) no se paga.
            $bloqueada = $clase->observacion !== null && $clase->observacion !== CalculadoraPagoClases::MOTIVO_SIN_TARIFA;
            $entrada[] = [
                'clase_id' => $clase->clase_id,
                'estado' => $bloqueada ? 'no_dictada' : $clase->estado,
                'ejecutor_id' => $clase->ejecutor_colaborador_id,
                'tarifa_hora_titular' => $this->tarifaHoraVigente($remuneraciones->get($clase->titular_colaborador_id), $clase->fecha),
                'minutos' => self::minutosPagados((string) $clase->hora_inicio, (string) $clase->hora_fin),
                'tarde' => self::llegoTarde((string) $clase->hora_inicio, $clase->hora_llegada !== null ? (string) $clase->hora_llegada : null),
            ];
        }

        return $this->calculadora->calcular($entrada);
    }

    /**
     * Tarifa por hora de la titular a la fecha de la clase: el salario de su remuneración vigente ese día, solo si esa
     * remuneración está en modo «por_hora». Si la vigente es de otro tipo (p. ej. mensual) no hay tarifa por hora.
     *
     * @param  Collection<int, ColaboradorRemuneracion>|null  $remuneraciones  de la más reciente a la más antigua
     */
    private function tarifaHoraVigente(?Collection $remuneraciones, $fecha): ?string
    {
        $vigente = $remuneraciones?->first(fn (ColaboradorRemuneracion $r) => $r->vigencia_desde->lte($fecha));

        return $vigente?->modo_calculo_honorarios === 'por_hora' && (float) $vigente->salario > 0
            ? (string) $vigente->salario
            : null;
    }

    /**
     * Minutos que se pagan de una clase: su duración, con un mínimo de una hora completa (0 si la hora de fin no es
     * posterior a la de inicio: es una clase sin duración válida).
     */
    public static function minutosPagados(string $horaInicio, string $horaFin): int
    {
        $minutos = self::minutosEntre($horaInicio, $horaFin);

        return $minutos > 0 ? max(self::MINUTOS_HORA_COMPLETA, $minutos) : 0;
    }

    /**
     * Llegó tarde si marcó su llegada después de la hora de inicio de la clase: sin tolerancia, porque las alumnas no
     * deben esperar. Una llegada más de 12 horas antes se toma como del día anterior, no como tardanza.
     */
    public static function llegoTarde(string $horaInicio, ?string $horaLlegada): bool
    {
        if ($horaLlegada === null || $horaLlegada === '') {
            return false;
        }

        $retraso = self::minutosEntre($horaInicio, $horaLlegada);

        return $retraso > 0 && $retraso <= 12 * 60;
    }

    private static function minutosEntre(string $desde, string $hasta): int
    {
        $inicio = Carbon::createFromFormat('H:i:s', strlen($desde) === 5 ? $desde.':00' : $desde);
        $fin = Carbon::createFromFormat('H:i:s', strlen($hasta) === 5 ? $hasta.':00' : $hasta);

        return (int) $inicio->diffInMinutes($fin, false);
    }
}
