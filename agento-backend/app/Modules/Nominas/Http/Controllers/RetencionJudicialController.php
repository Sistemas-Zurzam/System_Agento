<?php

namespace App\Modules\Nominas\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Nominas\Models\RetencionJudicial;
use App\Modules\Personas\Models\Colaborador;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Órdenes judiciales de retención (pensión de alimentos) de un colaborador.
 * El cálculo de la boleta las aplica en el período en que están vigentes.
 */
class RetencionJudicialController extends Controller
{
    public function index(Request $request, Colaborador $colaborador): JsonResponse
    {
        $this->autorizar($request, $colaborador);

        return response()->json(['data' => RetencionJudicial::where('colaborador_id', $colaborador->id)
            ->orderByDesc('vigencia_desde')->get()->map(fn (RetencionJudicial $r) => $this->recurso($r))]);
    }

    public function store(Request $request, Colaborador $colaborador): JsonResponse
    {
        $this->autorizar($request, $colaborador);
        if ($colaborador->esHonorarios()) {
            throw ValidationException::withMessages(['colaborador' => 'La retención judicial se registra para trabajadores en planilla; a un locador se le retiene desde su recibo por honorarios.']);
        }
        $datos = $this->validar($request);
        $retencion = RetencionJudicial::create($datos + [
            'empresa_id' => $colaborador->empresa_id,
            'colaborador_id' => $colaborador->id,
            'creado_por' => $request->user('api')->id,
        ]);

        return response()->json(['data' => $this->recurso($retencion)], 201);
    }

    public function update(Request $request, RetencionJudicial $retencion): JsonResponse
    {
        $this->autorizar($request, $retencion->colaborador);
        $retencion->update($this->validar($request));

        return response()->json(['data' => $this->recurso($retencion->fresh())]);
    }

    public function destroy(Request $request, RetencionJudicial $retencion): JsonResponse
    {
        $this->autorizar($request, $retencion->colaborador);
        $retencion->delete();

        return response()->json(null, 204);
    }

    /** @return array<string, mixed> */
    private function validar(Request $request): array
    {
        $datos = $request->validate([
            'tipo' => ['required', Rule::in(RetencionJudicial::TIPOS)],
            'valor' => ['required', 'numeric', 'gt:0'],
            'beneficiario' => ['required', 'string', 'max:160'],
            'documento_beneficiario' => ['nullable', 'string', 'max:20'],
            'expediente' => ['required', 'string', 'max:80'],
            'juzgado' => ['nullable', 'string', 'max:160'],
            'vigencia_desde' => ['required', 'date'],
            'vigencia_hasta' => ['nullable', 'date', 'after_or_equal:vigencia_desde'],
            'banco_cuenta' => ['nullable', 'string', 'max:60'],
            'tipo_documento_beneficiario' => ['nullable', Rule::in(['DNI', 'CE', 'PASAPORTE'])],
            'banco_id' => ['nullable', 'integer', 'exists:bancos,id'],
            'tipo_cuenta' => ['nullable', Rule::in(['ahorro', 'corriente', 'maestra'])],
            'numero_cuenta' => ['nullable', 'string', 'regex:/^[0-9-]{8,30}$/'],
            'cci' => ['nullable', 'string', 'regex:/^[0-9]{20}$/'],
            'observaciones' => ['nullable', 'string', 'max:1000'],
        ]);
        if ($datos['tipo'] === 'porcentaje' && (float) $datos['valor'] > 60) {
            throw ValidationException::withMessages(['valor' => 'Por alimentos se puede retener hasta el 60% de la remuneración neta (art. 648 del Código Procesal Civil).']);
        }

        $datos['tipo_documento_beneficiario'] ??= 'DNI';

        return $datos;
    }

    private function autorizar(Request $request, ?Colaborador $colaborador): void
    {
        abort_unless($colaborador && $request->user('api')->tieneAccesoA($colaborador->empresa), 403, 'No tienes acceso a la empresa de este colaborador.');
    }

    /** @return array<string, mixed> */
    private function recurso(RetencionJudicial $r): array
    {
        return [
            'id' => $r->id,
            'colaborador_id' => $r->colaborador_id,
            'tipo' => $r->tipo,
            'valor' => (float) $r->valor,
            'beneficiario' => $r->beneficiario,
            'documento_beneficiario' => $r->documento_beneficiario,
            'expediente' => $r->expediente,
            'juzgado' => $r->juzgado,
            'vigencia_desde' => $r->vigencia_desde?->toDateString(),
            'vigencia_hasta' => $r->vigencia_hasta?->toDateString(),
            'banco_cuenta' => $r->banco_cuenta,
            'tipo_documento_beneficiario' => $r->tipo_documento_beneficiario,
            'banco_id' => $r->banco_id,
            'banco' => $r->banco?->nombre,
            'tipo_cuenta' => $r->tipo_cuenta,
            'numero_cuenta' => $r->numero_cuenta,
            'cci' => $r->cci,
            'listo_para_abono' => (bool) ($r->banco_id && ($r->numero_cuenta || $r->cci) && $r->documento_beneficiario),
            'observaciones' => $r->observaciones,
            'vigente' => $r->vigencia_desde?->lte(now()) && (! $r->vigencia_hasta || $r->vigencia_hasta->gte(now()->startOfDay())),
        ];
    }
}
