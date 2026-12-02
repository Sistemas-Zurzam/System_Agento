<?php

namespace App\Modules\Integraciones\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Configuracion\Support\EmpresaContext;
use App\Modules\Integraciones\Application\CalcularPagoClases;
use App\Modules\Integraciones\Application\AnularDescuentoClaseExterna;
use App\Modules\Integraciones\Application\ConfirmarClaseExterna;
use App\Modules\Integraciones\Application\ResumenInstructorasDelLote;
use App\Modules\Integraciones\Application\ValorizarClases;
use App\Modules\Integraciones\Models\ClaseExterna;
use App\Modules\Integraciones\Models\LoteClasesExternas;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Panel: revisión de los lotes de clases que envían los sistemas externos (Firme Studio). Aquí NO se paga: el pago de las
 * instructoras se calcula en el ciclo mensual de Nóminas con las clases del período («Ciclos y cálculos»). Este panel
 * sirve para ver qué llegó, qué quedó observado y cuánto vale cada clase, y para descartar un lote enviado por error.
 */
class LotesClasesExternasController extends Controller
{
    public function __construct(
        private readonly CalcularPagoClases $calcular,
        private readonly ConfirmarClaseExterna $confirmaciones,
        private readonly AnularDescuentoClaseExterna $anulaciones,
        private readonly ResumenInstructorasDelLote $resumen,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $filtros = $request->validate(['estado' => ['nullable', 'in:recibido,observado,aprobado,pagado,anulado']]);

        $lotes = LoteClasesExternas::with('empresa:id,nombre_comercial,razon_social')
            ->whereIn('empresa_id', $request->user('api')->empresaIdsAutorizadas())
            ->when($filtros['estado'] ?? null, fn ($q, $estado) => $q->where('estado', $estado))
            ->orderByDesc('periodo_inicio')->orderByDesc('id')
            ->paginate(min(100, max(1, (int) $request->query('per_page', 20))));

        return response()->json([
            'data' => collect($lotes->items())->map(fn (LoteClasesExternas $l) => $this->lote($l))->values(),
            'meta' => ['total' => $lotes->total(), 'current_page' => $lotes->currentPage(), 'last_page' => $lotes->lastPage()],
        ]);
    }

    public function show(Request $request, LoteClasesExternas $lote): JsonResponse
    {
        $this->autorizar($request, $lote);
        $lote->load(['empresa:id,nombre_comercial,razon_social', 'clases.confirmacion.confirmador:id,name', 'clases.anulaciones.anulador:id,name']);

        return response()->json(['data' => [
            ...$this->lote($lote),
            'clases' => $lote->clases->map(fn (ClaseExterna $c) => $this->clase($c))->values(),
        ]]);
    }

    /** Resumen por instructora del lote: lo que dictó, a quién cubrió, quién la cubrió, faltas, tardanzas y su total estimado. */
    public function resumen(Request $request, LoteClasesExternas $lote): JsonResponse
    {
        $this->autorizar($request, $lote);

        return response()->json(['data' => $this->resumen->ejecutar($lote)]);
    }

    public function calcular(Request $request, LoteClasesExternas $lote): JsonResponse
    {
        $this->autorizar($request, $lote);

        return response()->json([
            'message' => 'Montos estimados con las tarifas actuales.',
            'data' => $this->lote($this->calcular->ejecutar($lote)),
        ]);
    }

    public function anular(Request $request, LoteClasesExternas $lote): JsonResponse
    {
        $this->autorizar($request, $lote);
        $datos = $request->validate(['motivo' => ['required', 'string', 'max:500']]);

        if (! in_array($lote->estado, [LoteClasesExternas::RECIBIDO, LoteClasesExternas::OBSERVADO], true)) {
            throw ValidationException::withMessages(['estado' => "El lote está {$lote->estado}; esta acción no aplica."]);
        }
        $lote->update(['estado' => LoteClasesExternas::ANULADO, 'observacion' => $datos['motivo']]);

        return response()->json(['message' => 'Lote anulado: sus clases ya no se pagan en el ciclo.', 'data' => $this->lote($lote->fresh())]);
    }

    /** Confirma en Agento una clase «sin confirmar» del sistema externo (motivo obligatorio). */
    public function confirmarClase(Request $request, ClaseExterna $clase): JsonResponse
    {
        $this->autorizarClase($request, $clase);
        $datos = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:500']]);

        $this->confirmaciones->confirmar($clase, $request->user('api'), trim($datos['motivo']));

        return response()->json(['message' => 'Clase confirmada: se pagará en el ciclo.', 'data' => $this->loteRecalculado($clase)]);
    }

    /** Deja la clase otra vez sin confirmar (no se paga). */
    public function revertirConfirmacion(Request $request, ClaseExterna $clase): JsonResponse
    {
        $this->autorizarClase($request, $clase);
        $datos = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:500']]);

        $this->confirmaciones->revertir($clase, $request->user('api'), trim($datos['motivo']));

        return response()->json(['message' => 'Confirmación revertida: la clase ya no se paga.', 'data' => $this->loteRecalculado($clase)]);
    }

    /** Anula el descuento de una clase (tardanza o falta) con motivo obligatorio; la clase se paga sin ese descuento. */
    public function anularDescuento(Request $request, ClaseExterna $clase): JsonResponse
    {
        $this->autorizarClase($request, $clase);
        $datos = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:500']]);

        $this->anulaciones->anular($clase, $request->user('api'), trim($datos['motivo']));

        return response()->json(['message' => 'Descuento anulado: se aplicará al recalcular el ciclo.', 'data' => $this->loteRecalculado($clase)]);
    }

    /** Vuelve a aplicar el descuento de la clase. */
    public function revertirAnulacionDescuento(Request $request, ClaseExterna $clase): JsonResponse
    {
        $this->autorizarClase($request, $clase);
        $datos = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:500']]);

        $this->anulaciones->revertir($clase, $request->user('api'), trim($datos['motivo']));

        return response()->json(['message' => 'Anulación revertida: el descuento vuelve a aplicarse.', 'data' => $this->loteRecalculado($clase)]);
    }

    /** Recalcula los montos estimados del lote para que el panel muestre lo que valen las clases ya confirmadas. */
    private function loteRecalculado(ClaseExterna $clase): array
    {
        $lote = EmpresaContext::como($clase->empresa_id, fn () => LoteClasesExternas::findOrFail($clase->lote_id));

        return $this->lote($this->calcular->ejecutar($lote));
    }

    private function autorizarClase(Request $request, ClaseExterna $clase): void
    {
        abort_unless($request->user('api')->tieneAccesoA(Empresa::findOrFail($clase->empresa_id)), 403);
    }

    private function autorizar(Request $request, LoteClasesExternas $lote): Empresa
    {
        $empresa = Empresa::findOrFail($lote->empresa_id);
        abort_unless($request->user('api')->tieneAccesoA($empresa), 403);

        return $empresa;
    }

    private function lote(LoteClasesExternas $l): array
    {
        return [
            'id' => $l->id,
            'empresa' => $l->empresa?->nombre_comercial ?? $l->empresa?->razon_social,
            'proveedor' => $l->proveedor,
            'referencia' => $l->referencia,
            'periodo_inicio' => $l->periodo_inicio->toDateString(),
            'periodo_fin' => $l->periodo_fin->toDateString(),
            'estado' => $l->estado,
            'total_clases' => $l->total_clases,
            'total_observadas' => $l->total_observadas,
            // Estimado de las clases del lote; el pago real sale del ciclo mensual de Nóminas.
            'total_estimado' => (float) $l->total_bruto,
            'enviado_por' => $l->enviado_por,
            'envios' => $l->envios,
            'recibido_at' => $l->recibido_at?->toIso8601String(),
            'observacion' => $l->observacion,
        ];
    }

    /** @return array{tipo: string, motivo: string, por: ?string, fecha: ?string}|null */
    private function anulacionVigente(ClaseExterna $c): ?array
    {
        $anulacion = $c->anulaciones->first(fn ($a) => $a->estaVigente());

        return $anulacion ? [
            'tipo' => $anulacion->tipo,
            'motivo' => $anulacion->motivo,
            'por' => $anulacion->anulador?->name,
            'fecha' => $anulacion->updated_at?->toIso8601String(),
        ] : null;
    }

    /** Lo que la tardanza le restó a la clase: lo que valía a su tarifa menos lo que se pagó. */
    private function descuentoTardanza(ClaseExterna $c): float
    {
        if ($c->estado !== ClaseExterna::DICTADA || $c->tarifa_aplicada === null) {
            return 0.0;
        }
        $minutos = ValorizarClases::minutosPagados((string) $c->hora_inicio, (string) $c->hora_fin);
        $bruto = bcadd(bcdiv(bcmul((string) $c->tarifa_aplicada, (string) $minutos, 6), '60', 6), '0.005', 2);

        return max(0.0, (float) bcsub($bruto, (string) $c->monto, 2));
    }

    private function clase(ClaseExterna $c): array
    {
        return [
            'id' => $c->id,
            'clase_id' => $c->clase_id,
            'fecha' => $c->fecha->toDateString(),
            'hora_inicio' => substr((string) $c->hora_inicio, 0, 5),
            'hora_fin' => substr((string) $c->hora_fin, 0, 5),
            'tipo_clase' => $c->tipo_clase,
            'sede' => $c->sede,
            'estado' => $c->estado,
            'titular' => $c->titular_nombre,
            'dicto' => $c->ejecutor_nombre,
            'suplencia' => $c->esSuplencia(),
            'tarifa_aplicada' => $c->tarifa_aplicada !== null ? (float) $c->tarifa_aplicada : null,
            'monto' => (float) $c->monto,
            'observacion' => $c->observacion,
            // Descuento por llegar tarde ya aplicado en el monto (0 si no hubo o si se anuló).
            'descuento_tardanza' => $this->descuentoTardanza($c),
            // Falta de la titular (clase no dictada): descuenta solo a quien cobra con sueldo base.
            'falta_anulable' => $c->estado === ClaseExterna::NO_DICTADA && $c->titular_colaborador_id !== null,
            'anulacion' => $this->anulacionVigente($c),
            // Confirmación manual en Agento de una clase «sin confirmar» (vigente, no revertida).
            'confirmada_en_agento' => $c->estaConfirmadaEnAgento(),
            'confirmacion' => $c->estaConfirmadaEnAgento() ? [
                'motivo' => $c->confirmacion->motivo,
                'por' => $c->confirmacion->confirmador?->name,
                'fecha' => $c->confirmacion->updated_at?->toIso8601String(),
            ] : null,
        ];
    }
}
