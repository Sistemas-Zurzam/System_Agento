<?php

namespace App\Modules\Nominas\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Nominas\Application\GenerarComisiones;
use App\Modules\Nominas\Models\CicloRemunerativo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Botón «Generar comisiones» de la planilla: varios colaboradores a la vez.
 */
class ComisionesController extends Controller
{
    public function __construct(private readonly GenerarComisiones $generarComisiones) {}

    public function candidatos(Request $request, CicloRemunerativo $ciclo): JsonResponse
    {
        $resultado = $this->generarComisiones->candidatos($this->empresaAutorizadaDelCiclo($request, $ciclo), $ciclo);

        return response()->json(['data' => $resultado]);
    }

    public function generar(Request $request, CicloRemunerativo $ciclo): JsonResponse
    {
        // Pertenencia antes de validar: otra empresa recibe 403, no 422.
        $empresa = $this->empresaAutorizadaDelCiclo($request, $ciclo);
        $datos = $request->validate([
            'motivo' => ['required', 'string', 'min:5', 'max:255'],
            'comisiones' => ['required', 'array', 'min:1', 'max:500'],
            'comisiones.*.boleta_id' => ['required', 'integer', 'distinct'],
            'comisiones.*.monto' => ['required', 'numeric', 'min:0.01', 'max:999999.99'],
        ]);

        $resultado = $this->generarComisiones->ejecutar($empresa, $ciclo, $datos['comisiones'], $datos['motivo'], $request->user('api')->id);

        return response()->json(['data' => $resultado]);
    }

    private function empresaAutorizadaDelCiclo(Request $request, CicloRemunerativo $ciclo): Empresa
    {
        $empresa = $ciclo->empresa;
        abort_unless($request->user('api')->tieneAccesoA($empresa), 403, 'No tienes acceso a la empresa de este ciclo remunerativo.');

        return $empresa;
    }
}
