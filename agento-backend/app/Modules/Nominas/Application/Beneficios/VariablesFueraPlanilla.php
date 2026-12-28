<?php

namespace App\Modules\Nominas\Application\Beneficios;

use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Nominas\Models\BeneficioSocial;
use App\Modules\Nominas\Models\VariableFueraPlanilla;
use App\Modules\Nominas\Services\BeneficioSocialService;
use App\Modules\Personas\Models\Colaborador;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Registro de horas extra y comisiones pagadas fuera de las planillas de
 * Agento, para que el promedio de la gratificación cuente meses que el
 * sistema no procesó (primer semestre en Agento) o comisiones pagadas por
 * otra vía. No toca boletas: solo lo lee BeneficioSocialService.
 */
class VariablesFueraPlanilla
{
    /** @return array<int, array<string, mixed>> */
    public function listar(Empresa $empresa, string $tipo, int $anio): array
    {
        $rango = BeneficioSocialService::rango($tipo, $anio);

        return VariableFueraPlanilla::where('empresa_id', $empresa->id)
            ->whereDate('periodo', '>=', $rango['inicio'])->whereDate('periodo', '<=', $rango['fin'])
            ->with('colaborador:id,nombres,apellidos,legajo', 'registradoPor:id,name')
            ->orderBy('periodo')->orderBy('id')->get()
            ->map(fn (VariableFueraPlanilla $v) => $this->fila($v))
            ->all();
    }

    /** @param  array{tipo: string, anio: int, colaborador_id: int, mes: string, codigo: string, monto: float|string, motivo: string}  $datos */
    public function registrar(Empresa $empresa, array $datos, int $usuarioId): array
    {
        $rango = BeneficioSocialService::rango($datos['tipo'], (int) $datos['anio']);
        $periodo = Carbon::createFromFormat('Y-m-d', $datos['mes'].'-01')->startOfDay();
        if ($periodo->lt(Carbon::parse($rango['inicio'])) || $periodo->gt(Carbon::parse($rango['fin']))) {
            throw ValidationException::withMessages(['mes' => 'El mes debe estar dentro del semestre de la gratificación.']);
        }
        $this->exigirNoPagada($empresa, $datos['tipo'], (int) $datos['anio']);

        $colaborador = Colaborador::where('empresa_id', $empresa->id)->find($datos['colaborador_id']);
        if (! $colaborador) {
            throw ValidationException::withMessages(['colaborador_id' => 'El colaborador no pertenece a la empresa activa.']);
        }
        if ($colaborador->fecha_ingreso && $periodo->copy()->endOfMonth()->lt($colaborador->fecha_ingreso)) {
            throw ValidationException::withMessages(['mes' => 'El colaborador ingresó el '.$colaborador->fecha_ingreso->format('d/m/Y').': no puede tener pagos de un mes anterior.']);
        }

        $variable = VariableFueraPlanilla::create([
            'empresa_id' => $empresa->id, 'colaborador_id' => $colaborador->id, 'periodo' => $periodo->toDateString(),
            'codigo' => $datos['codigo'], 'monto' => round((float) $datos['monto'], 2), 'motivo' => trim($datos['motivo']),
            'registrado_por' => $usuarioId,
        ]);

        return $this->fila($variable->load('colaborador:id,nombres,apellidos,legajo', 'registradoPor:id,name'));
    }

    public function eliminar(Empresa $empresa, VariableFueraPlanilla $variable): void
    {
        if ((int) $variable->empresa_id !== (int) $empresa->id) {
            abort(404);
        }
        $semestre = $variable->periodo->month <= 6 ? 'gratificacion_julio' : 'gratificacion_diciembre';
        $this->exigirNoPagada($empresa, $semestre, $variable->periodo->year);
        $variable->delete();
    }

    private function exigirNoPagada(Empresa $empresa, string $tipo, int $anio): void
    {
        $pagada = BeneficioSocial::where('empresa_id', $empresa->id)->where('tipo', $tipo)->where('anio', $anio)
            ->where('es_version_vigente', true)->where('estado', 'pagado')->exists();
        if ($pagada) {
            throw ValidationException::withMessages(['estado' => 'La gratificación de ese semestre ya está pagada; no se pueden cambiar sus montos.']);
        }
    }

    /** @return array<string, mixed> */
    private function fila(VariableFueraPlanilla $v): array
    {
        return [
            'id' => $v->id,
            'colaborador_id' => $v->colaborador_id,
            'colaborador' => trim(($v->colaborador?->nombres ?? '').' '.($v->colaborador?->apellidos ?? '')),
            'legajo' => $v->colaborador?->legajo,
            'mes' => $v->periodo->format('Y-m'),
            'codigo' => $v->codigo,
            'monto' => (float) $v->monto,
            'motivo' => $v->motivo,
            'registrado_por' => $v->registradoPor?->name,
            'registrado_at' => $v->created_at?->toDateTimeString(),
        ];
    }
}
