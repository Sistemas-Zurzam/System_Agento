<?php

namespace App\Modules\Nominas\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Configuracion\Models\EmpresaCuentaBancaria;
use App\Modules\Nominas\Application\Beneficios\EstadoBeneficiosDelAnio;
use App\Modules\Nominas\Application\Beneficios\ExportarTxtGratificacion;
use App\Modules\Nominas\Application\Beneficios\VariablesFueraPlanilla;
use App\Modules\Nominas\Models\BeneficioSocial;
use App\Modules\Nominas\Models\BeneficioSocialDetalle;
use App\Modules\Nominas\Models\VariableFueraPlanilla;
use App\Modules\Nominas\Services\BeneficioSocialService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class BeneficioSocialController extends Controller
{
    public function __construct(private readonly BeneficioSocialService $beneficios) {}

    private function validarTipoAnio(Request $request): array
    {
        return $request->validate([
            'tipo' => ['required', 'in:gratificacion_julio,gratificacion_diciembre,cts_mayo,cts_noviembre'],
            'anio' => ['required', 'integer', 'min:2020', 'max:2100'],
        ]);
    }

    public function resumen(Request $request): JsonResponse
    {
        $datos = $this->validarTipoAnio($request);
        $empresa = $request->user('api')->empresa;
        if (!$empresa || !$request->user('api')->tieneAccesoA($empresa)) abort(404);

        return response()->json($this->beneficios->resumen($empresa, $datos['tipo'], $datos['anio']));
    }

    /** Estado de los 4 beneficios del año, el más próximo a vencer y el régimen de la empresa. */
    public function estados(Request $request, EstadoBeneficiosDelAnio $estados): JsonResponse
    {
        $datos = $request->validate(['anio' => ['nullable', 'integer', 'min:2020', 'max:2100']]);
        $empresa = $request->user('api')->empresa;
        if (!$empresa || !$request->user('api')->tieneAccesoA($empresa)) abort(404);

        $anio = (int) ($datos['anio'] ?? now()->year);
        $respuesta = $estados->paraEmpresa($empresa, $anio);

        // Sin año pedido y todo el año al día después del 15/12: abre el primero del año siguiente.
        if (! isset($datos['anio']) && collect($respuesta['beneficios'])->every(fn ($b) => in_array($b['estado'], ['pagado', 'depositado'], true) || $b['dias_para_vencer'] < 0)
            && ! collect($respuesta['beneficios'])->contains('vencido', true)) {
            $respuesta = $estados->paraEmpresa($empresa, $anio + 1);
        }

        return response()->json($respuesta);
    }

    public function calcular(Request $request): JsonResponse
    {
        $datos = $this->validarTipoAnio($request);
        $empresa = $request->user('api')->empresa;
        if (!$empresa || !$request->user('api')->tieneAccesoA($empresa)) abort(404);

        $this->beneficios->calcular($empresa, $datos['tipo'], $datos['anio'], $request->user('api')->id);

        return response()->json($this->beneficios->resumen($empresa, $datos['tipo'], $datos['anio']));
    }

    public function marcarPagado(Request $request, BeneficioSocial $beneficio): JsonResponse
    {
        $datos = $request->validate([
            'referencia_pago' => ['required', 'string', 'max:255'],
        ]);

        $empresa = $request->user('api')->empresa;
        if (!$empresa || !$request->user('api')->tieneAccesoA($empresa)) abort(404);
        if (str_starts_with($beneficio->tipo, 'cts_')) {
            return response()->json(['message'=>'Para CTS registre y concilie cada depósito por trabajador.','errors'=>['estado'=>['El pago global de CTS está deshabilitado.']]],422);
        }
        $this->beneficios->marcarPagado($empresa, $beneficio, $request->user('api')->id, $datos['referencia_pago']);

        return response()->json($this->beneficios->resumen($empresa, $beneficio->tipo, $beneficio->anio));
    }

    public function registrarDeposito(Request $request, BeneficioSocialDetalle $detalle): JsonResponse
    {
        $datos=$request->validate(['fecha_deposito'=>['required','date'],'importe'=>['required','numeric','gt:0'],'entidad'=>['required','string','max:160'],'referencia'=>['required','string','max:160'],'constancia'=>['nullable','string','max:2048']]);
        $empresa=$request->user('api')->empresa;
        if (!$empresa || !$request->user('api')->tieneAccesoA($empresa)) abort(404);
        $this->beneficios->registrarDeposito($empresa,$detalle,$request->user('api')->id,$datos);
        return response()->json($this->beneficios->resumen($empresa,$detalle->beneficioSocial->tipo,$detalle->beneficioSocial->anio));
    }

    public function registrarDepositoCts(Request $request, BeneficioSocialDetalle $detalle): JsonResponse
    {
        return $this->registrarDeposito($request,$detalle);
    }

    /** TXT Telecrédito BCP para pagar la gratificación calculada (5ta categoría). */
    public function exportarTxtGratificacionBcp(Request $request, BeneficioSocial $beneficio, ExportarTxtGratificacion $exportador): Response
    {
        $datos = $request->validate([
            'cuenta_cargo_id' => ['required', 'integer'],
            'fecha_proceso' => ['required', 'date'],
        ]);
        $empresa = $request->user('api')->empresa;
        if (!$empresa || !$request->user('api')->tieneAccesoA($empresa) || (int) $beneficio->empresa_id !== (int) $empresa->id) abort(404);
        $cuenta = EmpresaCuentaBancaria::with('banco')->where('empresa_id', $empresa->id)->whereKey($datos['cuenta_cargo_id'])->where('activo', true)->firstOrFail();
        abort_unless($cuenta->banco?->codigo === 'bcp', 422, 'La cuenta de cargo debe ser BCP.');

        $contenido = $exportador->exportarBcp($empresa, $beneficio, $cuenta, $datos['fecha_proceso']);

        return response($contenido, 200, ['Content-Type' => 'text/plain; charset=Windows-1252', 'Content-Disposition' => 'attachment; filename="'.$exportador->nombreArchivo(ExportarTxtGratificacion::TELECREDITO, $empresa, $beneficio).'"']);
    }

    /** TXT BBVA Net Cash para pagar la gratificación calculada (5ta categoría), con la cuenta BBVA de haberes de la empresa. */
    public function exportarTxtGratificacionBbva(Request $request, BeneficioSocial $beneficio, ExportarTxtGratificacion $exportador): Response
    {
        $empresa = $request->user('api')->empresa;
        if (!$empresa || !$request->user('api')->tieneAccesoA($empresa) || (int) $beneficio->empresa_id !== (int) $empresa->id) abort(404);
        $cuenta = EmpresaCuentaBancaria::with('banco')->where('empresa_id', $empresa->id)->where('activo', true)->where('uso', 'haberes')
            ->whereHas('banco', fn ($q) => $q->where('codigo', 'bbva'))->orderByDesc('es_predeterminada')->first();
        abort_unless($cuenta, 422, 'La empresa no tiene una cuenta BBVA activa para haberes.');

        $contenido = $exportador->exportarBbva($empresa, $beneficio, $cuenta);

        return response($contenido, 200, ['Content-Type' => 'text/plain; charset=Windows-1252', 'Content-Disposition' => 'attachment; filename="'.$exportador->nombreArchivo(ExportarTxtGratificacion::NETCASH, $empresa, $beneficio).'"']);
    }

    /** Horas extra y comisiones pagadas fuera de las planillas de Agento, del semestre de una gratificación. */
    public function variablesFueraPlanilla(Request $request, VariablesFueraPlanilla $variables): JsonResponse
    {
        $datos = $request->validate([
            'tipo' => ['required', 'in:gratificacion_julio,gratificacion_diciembre'],
            'anio' => ['required', 'integer', 'min:2020', 'max:2100'],
        ]);
        $empresa = $request->user('api')->empresa;
        if (!$empresa || !$request->user('api')->tieneAccesoA($empresa)) abort(404);

        return response()->json(['data' => $variables->listar($empresa, $datos['tipo'], (int) $datos['anio'])]);
    }

    public function registrarVariableFueraPlanilla(Request $request, VariablesFueraPlanilla $variables): JsonResponse
    {
        $datos = $request->validate([
            'tipo' => ['required', 'in:gratificacion_julio,gratificacion_diciembre'],
            'anio' => ['required', 'integer', 'min:2020', 'max:2100'],
            'colaborador_id' => ['required', 'integer'],
            'mes' => ['required', 'date_format:Y-m'],
            'codigo' => ['required', 'in:'.implode(',', VariableFueraPlanilla::CODIGOS)],
            'monto' => ['required', 'numeric', 'gt:0', 'max:999999'],
            'motivo' => ['required', 'string', 'max:255'],
        ]);
        $empresa = $request->user('api')->empresa;
        if (!$empresa || !$request->user('api')->tieneAccesoA($empresa)) abort(404);

        return response()->json(['data' => $variables->registrar($empresa, $datos, $request->user('api')->id)], 201);
    }

    public function eliminarVariableFueraPlanilla(Request $request, VariableFueraPlanilla $variable, VariablesFueraPlanilla $variables): JsonResponse
    {
        $empresa = $request->user('api')->empresa;
        if (!$empresa || !$request->user('api')->tieneAccesoA($empresa)) abort(404);
        $variables->eliminar($empresa, $variable);

        return response()->json(null, 204);
    }
}
