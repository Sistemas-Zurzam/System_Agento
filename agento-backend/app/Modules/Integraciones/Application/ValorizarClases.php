<?php

namespace App\Modules\Integraciones\Application;

use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Integraciones\Domain\CalculadoraPagoClases;
use App\Modules\Integraciones\Models\AnulacionDescuentoClaseExterna;
use App\Modules\Integraciones\Models\ClaseExterna;
use App\Modules\Integraciones\Models\ConfirmacionClaseExterna;
use App\Modules\Personas\Models\Colaborador;
use App\Modules\Personas\Models\ColaboradorRemuneracion;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Pone precio a un conjunto de clases dictadas: tarifa por hora de quien la dictó (aunque haya suplido a otra) vigente a la fecha de cada clase ×
 * duración de la clase, con un mínimo de una hora, menos el % de descuento si llegó tarde (reglas en Domain\CalculadoraPagoClases). La tarifa por hora es el «salario» de la remuneración
 * vigente de la instructora cuando su modo de cálculo es «por_hora» (se registra en la ficha del colaborador).
 *
 * Lo usan dos consumidores: el panel de clases (para ver el monto estimado de cada clase) y el ciclo mensual de
 * Nóminas, a través de PagoPorClasesDelPeriodo.
 */
class ValorizarClases
{
    /** Cada clase se paga como mínimo una hora completa: las de 55 minutos valen la tarifa entera. */
    private const MINUTOS_HORA_COMPLETA = 60;

    /** Tolerancia si la empresa no la tiene definida (el DEFAULT de la columna también es 5). */
    private const TOLERANCIA_DEFECTO_MINUTOS = 5;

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
        // ColaboradorRemuneracion no tiene empresa_id: se limita a colaboradores de la empresa. Hacen falta las de las
        // titulares (tarifa por hora) y las de quienes dictaron (su porcentaje propio de descuento por tardanza).
        $ids = Colaborador::where('empresa_id', $empresaId)
            ->whereIn('id', $clases->pluck('titular_colaborador_id')->merge($clases->pluck('ejecutor_colaborador_id'))->filter()->unique()->all())
            ->pluck('id')->all();
        $remuneraciones = ColaboradorRemuneracion::whereIn('colaborador_id', $ids)
            ->orderByDesc('vigencia_desde')->orderByDesc('id')->get()->groupBy('colaborador_id');

        // Regla de tardanza de la empresa (la instructora puede tener su propio porcentaje en su remuneración).
        $reglaEmpresa = Empresa::whereKey($empresaId)->first(['id', 'pago_clases_descuento_tardanza', 'pago_clases_tolerancia_minutos', 'pago_clases_descuento_desde']);
        // Las clases anteriores a esta fecha no se descuentan por tardanza (null = rige para todas).
        $descuentoDesde = $reglaEmpresa?->pago_clases_descuento_desde;
        $porcentajeEmpresa = (string) ($reglaEmpresa?->pago_clases_descuento_tardanza ?? CalculadoraPagoClases::DESCUENTO_TARDANZA_DEFECTO);
        $tolerancia = (int) ($reglaEmpresa?->pago_clases_tolerancia_minutos ?? self::TOLERANCIA_DEFECTO_MINUTOS);

        // Clases «sin confirmar» que se confirmaron a mano en Agento: se pagan a la titular como dictadas.
        $confirmadas = ConfirmacionClaseExterna::where('empresa_id', $empresaId)
            ->whereNull('revertida_at')
            ->whereIn('clase_id', $clases->pluck('clase_id')->all())
            ->pluck('clase_id')->flip();

        // Tardanzas anuladas a mano en Agento: esa clase se paga sin el descuento por llegar tarde.
        $tardanzasAnuladas = AnulacionDescuentoClaseExterna::where('empresa_id', $empresaId)
            ->where('tipo', AnulacionDescuentoClaseExterna::TARDANZA)->whereNull('revertida_at')
            ->whereIn('clase_id', $clases->pluck('clase_id')->all())
            ->pluck('clase_id')->flip();

        // Faltas anuladas a mano en Agento: la clase «no dictada» se paga a la titular como si la hubiera dictado.
        $faltasAnuladas = AnulacionDescuentoClaseExterna::where('empresa_id', $empresaId)
            ->where('tipo', AnulacionDescuentoClaseExterna::FALTA)->whereNull('revertida_at')
            ->whereIn('clase_id', $clases->pluck('clase_id')->all())
            ->pluck('clase_id')->flip();

        $entrada = [];
        foreach ($clases as $clase) {
            // Se paga a la titular como dictada: la «sin confirmar» confirmada en Agento y la «no dictada» con la falta anulada.
            $confirmada = ($clase->estado === ClaseExterna::SIN_CONFIRMAR && $confirmadas->has($clase->clase_id))
                || ($clase->estado === ClaseExterna::NO_DICTADA && $faltasAnuladas->has($clase->clase_id));
            $ejecutorId = $confirmada ? $clase->titular_colaborador_id : $clase->ejecutor_colaborador_id;
            $propio = $this->vigenteA($remuneraciones->get($ejecutorId), $clase->fecha)?->descuento_tardanza_pct;
            // Una clase observada por otro motivo (DNI desconocido, fuera de periodo, duplicada) no se paga.
            $bloqueada = $clase->observacion !== null && ! CalculadoraPagoClases::esMotivoSinTarifa($clase->observacion);
            $entrada[] = [
                'clase_id' => $clase->clase_id,
                'estado' => $bloqueada ? 'no_dictada' : ($confirmada ? ClaseExterna::DICTADA : $clase->estado),
                'ejecutor_id' => $ejecutorId,
                // Se paga con la tarifa de quien dictó (también si suplió a otra): reemplazar no cambia el monto.
                'tarifa_hora' => $this->tarifaHoraVigente($remuneraciones->get($ejecutorId), $clase->fecha),
                'minutos' => self::minutosPagados((string) $clase->hora_inicio, (string) $clase->hora_fin),
                'tarde' => ! $tardanzasAnuladas->has($clase->clase_id)
                    && ($descuentoDesde === null || $clase->fecha->gte($descuentoDesde))
                    && self::llegoTarde((string) $clase->hora_inicio, $clase->hora_llegada !== null ? (string) $clase->hora_llegada : null, $tolerancia),
                'descuento_pct' => $propio !== null ? (string) $propio : $porcentajeEmpresa,
            ];
        }

        return $this->calculadora->calcular($entrada);
    }

    /**
     * Tarifa por hora de la instructora a la fecha de la clase: el salario de su remuneración vigente ese día, solo si esa
     * remuneración está en modo «por_hora». Si la vigente es de otro tipo (p. ej. mensual) no hay tarifa por hora.
     *
     * @param  Collection<int, ColaboradorRemuneracion>|null  $remuneraciones  de la más reciente a la más antigua
     */
    private function tarifaHoraVigente(?Collection $remuneraciones, $fecha): ?string
    {
        $vigente = $this->vigenteA($remuneraciones, $fecha);

        return $vigente?->modo_calculo_honorarios === 'por_hora' && (float) $vigente->salario > 0
            ? (string) $vigente->salario
            : null;
    }

    /**
     * Remuneración vigente a una fecha.
     *
     * @param  Collection<int, ColaboradorRemuneracion>|null  $remuneraciones  de la más reciente a la más antigua
     */
    private function vigenteA(?Collection $remuneraciones, $fecha): ?ColaboradorRemuneracion
    {
        return $remuneraciones?->first(fn (ColaboradorRemuneracion $r) => $r->vigencia_desde->lte($fecha));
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
     * Llegó tarde si marcó su llegada más de `$toleranciaMinutos` después de la hora de inicio de la clase (con 5 de
     * tolerancia, llegar a los 5 minutos justos no es tarde y a los 6 sí). Una llegada más de 12 horas antes se toma
     * como del día anterior, no como tardanza.
     */
    public static function llegoTarde(string $horaInicio, ?string $horaLlegada, int $toleranciaMinutos = 0): bool
    {
        if ($horaLlegada === null || $horaLlegada === '') {
            return false;
        }

        $retraso = self::minutosEntre($horaInicio, $horaLlegada);

        return $retraso > max(0, $toleranciaMinutos) && $retraso <= 12 * 60;
    }

    private static function minutosEntre(string $desde, string $hasta): int
    {
        $inicio = Carbon::createFromFormat('H:i:s', strlen($desde) === 5 ? $desde.':00' : $desde);
        $fin = Carbon::createFromFormat('H:i:s', strlen($hasta) === 5 ? $hasta.':00' : $hasta);

        return (int) $inicio->diffInMinutes($fin, false);
    }
}
