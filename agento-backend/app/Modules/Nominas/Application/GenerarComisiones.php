<?php

namespace App\Modules\Nominas\Application;

use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Nominas\Models\Boleta;
use App\Modules\Nominas\Models\CicloRemunerativo;
use App\Modules\Nominas\Models\ConceptoRemuneracion;
use App\Modules\Nominas\Models\PlanillaComplementariaDetalle;
use App\Modules\Nominas\Services\BoletaService;
use App\Modules\Nominas\Services\CicloRemunerativoService;
use App\Modules\Nominas\Services\PlanillaComplementariaService;
use App\Modules\Personas\Models\Colaborador;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * «Generar comisiones» para varios colaboradores a la vez. El destino lo
 * decide el estado del ciclo, no el usuario:
 *
 *  - ciclo calculado → la comisión entra a la boleta del mes (mismo registro
 *    que el engranaje, colaborador_conceptos_periodo) y se recalcula solo esa
 *    boleta, con AFP/ONP, EsSalud, 5ta y provisiones del motor de siempre;
 *  - ciclo pagado → planilla complementaria de comisiones (ya existente),
 *    que paga solo la diferencia neta y tiene su propio TXT bancario.
 *
 * Todo o nada: si una boleta no se puede recalcular, no se registra ninguna.
 */
final class GenerarComisiones
{
    public function __construct(
        private readonly CicloRemunerativoService $ciclos,
        private readonly BoletaService $boletas,
        private readonly PlanillaComplementariaService $complementarias,
    ) {}

    /**
     * Boletas a las que se les puede generar comisión en el estado actual del ciclo.
     *
     * @return array{destino: string, candidatos: Collection<int, array<string, mixed>>}
     */
    public function candidatos(Empresa $empresa, CicloRemunerativo $ciclo): array
    {
        $destino = $this->destino($empresa, $ciclo);
        $boletas = $this->boletasDelDestino($ciclo, $destino)
            ->with('colaborador:id,nombres,apellidos,numero_documento,cargo')
            ->get();

        $ocupados = $destino === 'complementaria'
            ? PlanillaComplementariaDetalle::whereIn('colaborador_id', $boletas->pluck('colaborador_id'))
                ->whereHas('complementaria', fn ($q) => $q->where('ciclo_id', $ciclo->id)->where('estado', 'calculada'))
                ->pluck('colaborador_id')->flip()
            : collect();

        $candidatos = $boletas
            ->map(fn (Boleta $boleta) => [
                'boleta_id' => $boleta->id,
                'colaborador_id' => $boleta->colaborador_id,
                'nombre_completo' => trim(($boleta->colaborador?->nombres ?? '').' '.($boleta->colaborador?->apellidos ?? '')),
                'numero_documento' => $boleta->colaborador?->numero_documento,
                'cargo' => $boleta->colaborador?->cargo,
                'es_honorarios' => $boleta->regimen_laboral_snapshot === 'Locacion de Servicios',
                'neto_a_pagar' => (float) $boleta->neto_a_pagar,
                // En un borrador de complementaria sin aprobar: agregarColaboradores() lo rechazaría.
                'disponible' => ! $ocupados->has($boleta->colaborador_id),
            ])
            ->sortBy('nombre_completo')
            ->values();

        return ['destino' => $destino, 'candidatos' => $candidatos];
    }

    /**
     * @param  array<int, array{boleta_id: int, monto: float|string}>  $comisiones
     * @return array{destino: string, cantidad: int, total: float, complementaria_id: ?int}
     */
    public function ejecutar(Empresa $empresa, CicloRemunerativo $ciclo, array $comisiones, string $motivo, int $usuarioId): array
    {
        $destino = $this->destino($empresa, $ciclo);
        $montos = collect($comisiones)->mapWithKeys(fn ($c) => [(int) $c['boleta_id'] => round((float) $c['monto'], 2)]);
        if ($montos->count() !== count($comisiones)) {
            throw ValidationException::withMessages(['comisiones' => 'Cada colaborador debe aparecer una sola vez.']);
        }

        $boletas = $this->boletasDelDestino($ciclo, $destino)->whereIn('id', $montos->keys())->get()->keyBy('id');
        if ($boletas->count() !== $montos->count()) {
            throw ValidationException::withMessages(['comisiones' => $destino === 'planilla'
                ? 'Solo se puede agregar comisión a boletas vigentes que aún no fueron aprobadas. Actualiza la lista e inténtalo de nuevo.'
                : 'Solo se puede agregar comisión a boletas vigentes y pagadas. Actualiza la lista e inténtalo de nuevo.']);
        }

        $total = round($montos->sum(), 2);

        if ($destino === 'complementaria') {
            // crearComisiones() crea la cabecera y luego cada línea: en una
            // sola transacción para no dejar una complementaria a medias.
            $item = DB::transaction(fn () => $this->complementarias->crearComisiones(
                $empresa, $ciclo,
                $montos->map(fn ($monto, $boletaId) => ['boleta_id' => $boletaId, 'monto' => $monto])->values()->all(),
                $motivo, $usuarioId,
            ));

            return ['destino' => $destino, 'cantidad' => $montos->count(), 'total' => $total, 'complementaria_id' => $item->id];
        }

        $concepto = ConceptoRemuneracion::where('codigo', 'COMISION')->where('activo', true)->firstOrFail();

        DB::transaction(function () use ($empresa, $ciclo, $boletas, $montos, $concepto, $motivo, $usuarioId) {
            foreach ($boletas as $boleta) {
                $colaborador = Colaborador::findOrFail($boleta->colaborador_id);
                $this->ciclos->registrarConcepto($empresa, $ciclo, $colaborador, [
                    'concepto_id' => $concepto->id,
                    'monto' => $montos[$boleta->id],
                    'motivo' => $motivo,
                ], $usuarioId);

                try {
                    $this->boletas->recalcularBoleta($empresa, $boleta, $usuarioId, "Comisión registrada en lote: {$motivo}");
                } catch (ValidationException $e) {
                    throw $e;
                } catch (Throwable $e) {
                    // Ej. rotativo con rol sin declarar: se informa quién bloqueó el lote.
                    throw ValidationException::withMessages([
                        'comisiones' => trim("{$colaborador->nombres} {$colaborador->apellidos}").': '.$e->getMessage(),
                    ]);
                }
            }
        });

        return ['destino' => $destino, 'cantidad' => $montos->count(), 'total' => $total, 'complementaria_id' => null];
    }

    /**
     * calculado → 'planilla'; pagado → 'complementaria'; cualquier otro estado se rechaza.
     */
    private function destino(Empresa $empresa, CicloRemunerativo $ciclo): string
    {
        if ((int) $ciclo->empresa_id !== (int) $empresa->id) {
            throw new AuthorizationException('El ciclo no pertenece a la empresa.');
        }

        if ($ciclo->estado === 'pagado') {
            return 'complementaria';
        }
        if ($ciclo->estado !== 'calculado') {
            throw ValidationException::withMessages(['estado' => $ciclo->estado === 'cerrado'
                ? 'El ciclo está cerrado: reábrelo para incluir las comisiones en la planilla, o márcalo como pagado para generarlas en una complementaria.'
                : 'Calcula la planilla antes de generar comisiones.']);
        }
        if ($ciclo->calculo_estado === 'en_proceso') {
            throw ValidationException::withMessages(['estado' => 'La planilla se está calculando. Espera a que termine.']);
        }
        if ($ciclo->requiere_recalculo) {
            throw ValidationException::withMessages(['estado' => 'El ciclo tiene cambios pendientes: recalcula la planilla antes de generar comisiones.']);
        }

        return 'planilla';
    }

    private function boletasDelDestino(CicloRemunerativo $ciclo, string $destino)
    {
        return Boleta::where('ciclo_id', $ciclo->id)
            ->where('es_version_vigente', true)
            ->where('estado', $destino === 'planilla' ? 'calculada' : 'pagada');
    }
}
