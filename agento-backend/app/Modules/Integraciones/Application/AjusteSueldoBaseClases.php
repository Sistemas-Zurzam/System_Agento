<?php

namespace App\Modules\Integraciones\Application;

use App\Modules\Integraciones\Domain\CalculadoraPagoClases;
use App\Modules\Integraciones\Models\AnulacionDescuentoClaseExterna;
use App\Modules\Integraciones\Models\ClaseExterna;
use App\Modules\Integraciones\Models\LoteClasesExternas;
use App\Modules\Personas\Models\Colaborador;
use Illuminate\Database\Eloquent\Collection;

/**
 * Pago «híbrido» de una instructora: parte de su sueldo base mensual y lo ajusta con lo que informa el sistema externo.
 * Todo se valora con la tarifa por hora de la instructora vigente a la fecha de cada clase (una hora completa como
 * mínimo por clase, como en el pago por clases):
 *
 *  - dictó una clase suya (es la titular): ya está en el sueldo base; solo se descuenta su tardanza, si la hubo;
 *  - cubrió la clase de otra instructora: se SUMA (con descuento si llegó tarde);
 *  - era la titular y la dictó otra persona: se RESTA (la clase la cobra quien la cubrió);
 *  - era la titular y la clase quedó «no dictada» (falta): se RESTA.
 *
 * Las clases canceladas por el estudio y las «sin confirmar» no ajustan nada. Las observadas (duplicadas, fuera de
 * periodo, DNI desconocido) tampoco: no son evidencia fiable de una falta. El resultado nunca baja de cero.
 */
class AjusteSueldoBaseClases
{
    public function __construct(private readonly ValorizarClases $valorizar) {}

    /**
     * Misma forma que PagoPorClasesDelPeriodo::ejecutar() (Nóminas la consume tal cual), más el detalle del ajuste.
     *
     * @return array{monto: string, clases: int, minutos: int, tarifas: list<string>, sin_tarifa: int, clases_tarde: int, descuento_tardanza: string, porcentajes_tardanza: list<string>, sueldo_base: string, ajuste: array{cubiertas: array{clases: int, monto: string, bruto: string}, reemplazadas: array{clases: int, monto: string}, faltas: array{clases: int, monto: string}}}
     */
    public function ejecutar(Colaborador $colaborador, string $fechaInicio, string $fechaFin, string $sueldoBase): array
    {
        $id = (int) $colaborador->id;

        $clases = ClaseExterna::where(fn ($q) => $q->where('titular_colaborador_id', $id)->orWhere('ejecutor_colaborador_id', $id))
            ->whereBetween('fecha', [$fechaInicio, $fechaFin])
            ->where(fn ($q) => $q->whereNull('observacion')->orWhereIn('observacion', CalculadoraPagoClases::MOTIVOS_SIN_TARIFA))
            ->whereHas('lote', fn ($q) => $q->where('estado', '!=', LoteClasesExternas::ANULADO))
            ->orderBy('fecha')->orderBy('hora_inicio')
            ->get();

        $dictadas = $clases->filter(fn (ClaseExterna $c) => $c->estado === ClaseExterna::DICTADA && (int) $c->ejecutor_colaborador_id === $id)->values();
        $aDescontar = $clases->filter(fn (ClaseExterna $c) => (int) $c->titular_colaborador_id === $id && (
            $c->estado === ClaseExterna::NO_DICTADA
            || ($c->estado === ClaseExterna::DICTADA && $c->ejecutor_colaborador_id !== null && (int) $c->ejecutor_colaborador_id !== $id)
        ))->values();

        // Faltas anuladas a mano en Agento: esa clase no resta al sueldo base.
        $faltasAnuladas = AnulacionDescuentoClaseExterna::where('empresa_id', $colaborador->empresa_id)
            ->where('tipo', AnulacionDescuentoClaseExterna::FALTA)->whereNull('revertida_at')
            ->whereIn('clase_id', $clases->pluck('clase_id')->all())
            ->pluck('clase_id')->flip();
        $aDescontar = $aDescontar->reject(fn (ClaseExterna $c) => $c->estado === ClaseExterna::NO_DICTADA && $faltasAnuladas->has($c->clase_id))->values();

        $propias = $this->valorizar->ejecutar($dictadas, $colaborador->empresa_id);
        // Lo que valían, a su tarifa, las clases que dejó de dictar: se valoran como si las hubiera dictado ella, sin tardanza.
        $comoSiLasDictara = new Collection($aDescontar->map(function (ClaseExterna $c) use ($id) {
            $copia = $c->replicate();
            $copia->estado = ClaseExterna::DICTADA;
            $copia->ejecutor_colaborador_id = $id;
            $copia->hora_llegada = null;
            $copia->observacion = null;

            return $copia;
        })->all());
        $perdidas = $this->valorizar->ejecutar($comoSiLasDictara, $colaborador->empresa_id);

        $cubiertas = ['clases' => 0, 'monto' => '0.00', 'bruto' => '0.00'];
        $minutos = 0;
        $tarifas = [];
        $sinTarifa = 0;
        $tardanzaDescuento = '0.00';
        $tardanzaClases = 0;
        $porcentajes = [];
        $ajuste = '0.00';

        foreach ($dictadas as $clase) {
            $fila = $propias['clases'][$clase->clase_id];
            if (CalculadoraPagoClases::esMotivoSinTarifa($fila['motivo'])) {
                $sinTarifa++;

                continue;
            }
            if ($fila['tarifa'] === null) {
                continue;
            }
            $minutos += ValorizarClases::minutosPagados((string) $clase->hora_inicio, (string) $clase->hora_fin);
            $tarifas[$fila['tarifa']] = true;

            $descuento = $fila['descuento'] ?? '0.00';
            if (bccomp($descuento, '0', 2) > 0) {
                $tardanzaClases++;
                $tardanzaDescuento = bcadd($tardanzaDescuento, $descuento, 2);
            }
            if ((int) $clase->titular_colaborador_id === $id) {
                $ajuste = bcsub($ajuste, $descuento, 2);
            } else {
                $ajuste = bcadd($ajuste, $fila['monto'], 2);
                $cubiertas = [
                    'clases' => $cubiertas['clases'] + 1,
                    'monto' => bcadd($cubiertas['monto'], $fila['monto'], 2),
                    // Lo que valían a su tarifa, sin el descuento por tardanza (la boleta lo muestra aparte).
                    'bruto' => bcadd($cubiertas['bruto'], bcadd($fila['monto'], $descuento, 2), 2),
                ];
            }
        }

        $reemplazadas = ['clases' => 0, 'monto' => '0.00'];
        $faltas = ['clases' => 0, 'monto' => '0.00'];
        foreach ($aDescontar as $clase) {
            $fila = $perdidas['clases'][$clase->clase_id];
            if (CalculadoraPagoClases::esMotivoSinTarifa($fila['motivo'])) {
                $sinTarifa++;

                continue;
            }
            if ($fila['tarifa'] === null) {
                continue;
            }
            $ajuste = bcsub($ajuste, $fila['monto'], 2);
            if ($clase->estado === ClaseExterna::NO_DICTADA) {
                $faltas = ['clases' => $faltas['clases'] + 1, 'monto' => bcadd($faltas['monto'], $fila['monto'], 2)];
            } else {
                $reemplazadas = ['clases' => $reemplazadas['clases'] + 1, 'monto' => bcadd($reemplazadas['monto'], $fila['monto'], 2)];
            }
        }

        $monto = bcadd($sueldoBase, $ajuste, 2);
        if (bccomp($monto, '0', 2) < 0) {
            $monto = '0.00';
        }

        foreach ($propias['tardanzas'][$id]['porcentajes'] ?? [] as $porcentaje) {
            $porcentajes[] = rtrim(rtrim($porcentaje, '0'), '.');
        }

        return [
            'monto' => $monto,
            'clases' => $dictadas->count(),
            'minutos' => $minutos,
            'tarifas' => array_map('strval', array_keys($tarifas)),
            'sin_tarifa' => $sinTarifa,
            'clases_tarde' => $tardanzaClases,
            'descuento_tardanza' => $tardanzaDescuento,
            'porcentajes_tardanza' => $porcentajes,
            'sueldo_base' => bcadd($sueldoBase, '0', 2),
            'ajuste' => ['cubiertas' => $cubiertas, 'reemplazadas' => $reemplazadas, 'faltas' => $faltas],
        ];
    }
}
