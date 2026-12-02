<?php

namespace App\Modules\Integraciones\Application;

use App\Modules\Configuracion\Support\EmpresaContext;
use App\Modules\Integraciones\Domain\CalculadoraPagoClases;
use App\Modules\Integraciones\Models\AnulacionDescuentoClaseExterna;
use App\Modules\Integraciones\Models\ClaseExterna;
use App\Modules\Integraciones\Models\LoteClasesExternas;
use App\Modules\Personas\Models\Colaborador;
use App\Modules\Personas\Models\ColaboradorRemuneracion;
use Illuminate\Support\Collection;

/**
 * Resumen por instructora de un lote: qué clases dictó por su cuenta, a quién cubrió, quién la cubrió a ella, sus faltas,
 * sus tardanzas (con su descuento) y lo que esto suma. Solo lectura: no guarda nada. Se valora en cada llamada con las
 * tarifas vigentes, igual que el ciclo mensual, así que coincide con lo que calcularán las boletas.
 *
 * Reglas (las mismas del pago por clases y del pago híbrido con sueldo base, ver AjusteSueldoBaseClases): lo que cubrió se
 * suma a SU tarifa; lo que dejó de dictar (falta o reemplazo) se resta a su tarifa; la tardanza resta el porcentaje de la
 * clase. Con sueldo base el estimado es ese sueldo ajustado (nunca menos de cero); sin él, la suma de las clases dictadas.
 * Las clases observadas (duplicadas, fuera de periodo, DNI desconocido) no cuentan.
 */
class ResumenInstructorasDelLote
{
    public function __construct(private readonly ValorizarClases $valorizar) {}

    /** @return list<array<string, mixed>> */
    public function ejecutar(LoteClasesExternas $lote): array
    {
        return EmpresaContext::como($lote->empresa_id, function () use ($lote): array {
            $clases = ClaseExterna::where('lote_id', $lote->id)->orderBy('fecha')->orderBy('hora_inicio')->get();
            $validas = $clases->filter(fn (ClaseExterna $c) => $c->observacion === null || CalculadoraPagoClases::esMotivoSinTarifa($c->observacion))->values();

            $dictadas = $validas->filter(fn (ClaseExterna $c) => $c->estado === ClaseExterna::DICTADA && $c->ejecutor_colaborador_id !== null)->values();
            $quePierde = $validas->filter(fn (ClaseExterna $c) => $c->titular_colaborador_id !== null && (
                $c->estado === ClaseExterna::NO_DICTADA
                || ($c->estado === ClaseExterna::DICTADA && $c->ejecutor_colaborador_id !== null && (int) $c->ejecutor_colaborador_id !== (int) $c->titular_colaborador_id)
            ))->values();

            $propias = $this->valorizar->ejecutar($dictadas, $lote->empresa_id);
            // Lo que valía, a la tarifa de la titular, lo que dejó de dictar: se valora como si lo hubiera dictado ella.
            $perdidas = $this->valorizar->ejecutar($quePierde->map(function (ClaseExterna $c) {
                $copia = $c->replicate();
                $copia->estado = ClaseExterna::DICTADA;
                $copia->ejecutor_colaborador_id = $c->titular_colaborador_id;
                $copia->hora_llegada = null;
                $copia->observacion = null;

                return $copia;
            }), $lote->empresa_id);

            $anuladas = AnulacionDescuentoClaseExterna::where('empresa_id', $lote->empresa_id)->whereNull('revertida_at')
                ->whereIn('clase_id', $clases->pluck('clase_id')->all())
                ->get()->mapWithKeys(fn ($a) => [$a->clase_id.'|'.$a->tipo => true]);

            $sueldos = $this->sueldosBase($lote, $clases);

            $filas = [];
            $fila = function (?int $colaboradorId, ?string $dni, ?string $nombre) use (&$filas, $sueldos): string {
                $clave = $colaboradorId !== null ? 'c'.$colaboradorId : 'd'.$dni;
                $filas[$clave] ??= [
                    'colaborador_id' => $colaboradorId,
                    'nombre' => $nombre ?? $dni ?? 'Sin identificar',
                    'sueldo_base' => $colaboradorId !== null ? ($sueldos[$colaboradorId] ?? null) : null,
                    'propias' => 0, 'monto_propias' => '0.00', 'cubiertas' => [], 'reemplazadas' => [], 'faltas' => [], 'tardanzas' => [],
                    'canceladas' => 0, 'sin_confirmar' => 0, 'sin_tarifa' => 0,
                ];

                return $clave;
            };
            $cuando = fn (ClaseExterna $c) => ['fecha' => $c->fecha->toDateString(), 'hora' => substr((string) $c->hora_inicio, 0, 5), 'clase' => $c->tipo_clase];

            foreach ($dictadas as $c) {
                $valor = $propias['clases'][$c->clase_id];
                $clave = $fila((int) $c->ejecutor_colaborador_id, $c->ejecutor_dni, $c->ejecutor_nombre);
                if (CalculadoraPagoClases::esMotivoSinTarifa($valor['motivo'])) {
                    $filas[$clave]['sin_tarifa']++;

                    continue;
                }
                if ($valor['tarifa'] === null) {
                    continue;
                }
                $esPropia = (int) $c->titular_colaborador_id === (int) $c->ejecutor_colaborador_id;
                if ($esPropia) {
                    $filas[$clave]['propias']++;
                    $filas[$clave]['monto_propias'] = bcadd($filas[$clave]['monto_propias'], $valor['monto'], 2);
                } else {
                    $filas[$clave]['cubiertas'][] = $cuando($c) + ['a' => $c->titular_nombre, 'monto' => $valor['monto']];
                }
                if (isset($valor['descuento'])) {
                    $filas[$clave]['tardanzas'][] = $cuando($c) + ['descuento' => $valor['descuento'], 'anulada' => false, 'propia' => $esPropia];
                } elseif ($anuladas->has($c->clase_id.'|'.AnulacionDescuentoClaseExterna::TARDANZA)) {
                    $filas[$clave]['tardanzas'][] = $cuando($c) + ['descuento' => '0.00', 'anulada' => true, 'propia' => $esPropia];
                }
            }

            foreach ($quePierde as $c) {
                $valor = $perdidas['clases'][$c->clase_id];
                $clave = $fila((int) $c->titular_colaborador_id, $c->titular_dni, $c->titular_nombre);
                if ($valor['tarifa'] === null) {
                    if (CalculadoraPagoClases::esMotivoSinTarifa($valor['motivo'])) {
                        $filas[$clave]['sin_tarifa']++;
                    }

                    continue;
                }
                if ($c->estado === ClaseExterna::NO_DICTADA) {
                    $anulada = $anuladas->has($c->clase_id.'|'.AnulacionDescuentoClaseExterna::FALTA);
                    $filas[$clave]['faltas'][] = $cuando($c) + ['valor' => $valor['monto'], 'anulada' => $anulada];
                    if ($anulada) {
                        // Con la falta anulada la clase cuenta como dictada por la titular: sin sueldo base se le paga.
                        $filas[$clave]['propias']++;
                        $filas[$clave]['monto_propias'] = bcadd($filas[$clave]['monto_propias'], $valor['monto'], 2);
                    }
                } else {
                    $filas[$clave]['reemplazadas'][] = $cuando($c) + ['por' => $c->ejecutor_nombre, 'valor' => $valor['monto']];
                }
            }

            foreach ($validas as $c) {
                if ($c->titular_colaborador_id === null && $c->titular_dni === null) {
                    continue;
                }
                if ($c->estado === ClaseExterna::CANCELADA_ESTUDIO) {
                    $filas[$fila($c->titular_colaborador_id !== null ? (int) $c->titular_colaborador_id : null, $c->titular_dni, $c->titular_nombre)]['canceladas']++;
                } elseif ($c->estado === ClaseExterna::SIN_CONFIRMAR && ! $c->estaConfirmadaEnAgento()) {
                    $filas[$fila($c->titular_colaborador_id !== null ? (int) $c->titular_colaborador_id : null, $c->titular_dni, $c->titular_nombre)]['sin_confirmar']++;
                }
            }

            $resultado = array_map(fn (array $f) => $this->totalizar($f), array_values($filas));
            usort($resultado, fn (array $a, array $b) => strcmp($a['nombre'], $b['nombre']));

            return $resultado;
        });
    }

    /** @param  array<string, mixed>  $f */
    private function totalizar(array $f): array
    {
        $suma = fn (array $items, string $campo, bool $sinAnuladas = false): string => array_reduce(
            $sinAnuladas ? array_filter($items, fn ($i) => ! ($i['anulada'] ?? false)) : $items,
            fn (string $acc, array $i) => bcadd($acc, (string) $i[$campo], 2),
            '0.00',
        );

        $totales = [
            'cubiertas' => $suma($f['cubiertas'], 'monto'),
            'reemplazadas' => $suma($f['reemplazadas'], 'valor'),
            'faltas' => $suma($f['faltas'], 'valor', true),
            'tardanzas' => $suma($f['tardanzas'], 'descuento'),
        ];

        if ($f['sueldo_base'] !== null) {
            // El monto de una clase cubierta ya viene neto de su tardanza: solo se resta la de las clases propias.
            $tardanzasPropias = $suma(array_filter($f['tardanzas'], fn (array $t) => $t['propia']), 'descuento');
            $estimado = bcsub(bcsub(bcsub(bcadd($f['sueldo_base'], $totales['cubiertas'], 2), $totales['reemplazadas'], 2), $totales['faltas'], 2), $tardanzasPropias, 2);
            $modo = 'sueldo_base';
        } else {
            $estimado = bcadd($f['monto_propias'], $totales['cubiertas'], 2);
            $modo = 'por_clases';
        }

        return $f + ['totales' => $totales, 'modo' => $modo, 'estimado' => bccomp($estimado, '0', 2) < 0 ? '0.00' : $estimado];
    }

    /** @return array<int, string> sueldo base mensual vigente al fin del periodo, por colaborador */
    private function sueldosBase(LoteClasesExternas $lote, Collection $clases): array
    {
        $ids = Colaborador::where('empresa_id', $lote->empresa_id)
            ->whereIn('id', $clases->pluck('titular_colaborador_id')->merge($clases->pluck('ejecutor_colaborador_id'))->filter()->unique()->all())
            ->pluck('id')->all();

        $sueldos = [];
        foreach (ColaboradorRemuneracion::whereIn('colaborador_id', $ids)->whereDate('vigencia_desde', '<=', $lote->periodo_fin->toDateString())
            ->orderByDesc('vigencia_desde')->orderByDesc('id')->get()->groupBy('colaborador_id') as $id => $remuneraciones) {
            $base = $remuneraciones->first()->sueldo_base_clases;
            if ($base !== null && (float) $base > 0) {
                $sueldos[(int) $id] = (string) $base;
            }
        }

        return $sueldos;
    }
}
