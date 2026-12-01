<?php

namespace App\Modules\Configuracion\Http\Resources;

use App\Modules\Nominas\Domain\Plame\RequisitoRucPlame;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

class EmpresaResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'nombre_comercial' => $this->nombre_comercial,
            'razon_social' => $this->razon_social,
            'abreviatura' => $this->abreviatura,
            'grupo' => $this->grupo,
            'ruc' => $this->ruc,
            'ruc_valido_para_plame' => RequisitoRucPlame::esValido($this->resource),
            'ruc_motivo_invalidez_plame' => RequisitoRucPlame::motivoInvalidez($this->resource),
            'direccion' => $this->direccion,
            'color' => $this->color,
            'logo_url' => $this->logo_path ? Storage::disk('public')->url($this->logo_path) : null,
            'plantilla_carnet' => $this->plantilla_carnet,
            'regimen_laboral' => $this->regimen_laboral,
            'inscrita_remype' => $this->inscrita_remype,
            'fecha_inscripcion_remype' => $this->fecha_inscripcion_remype?->toDateString(),
            'numero_registro_remype' => $this->numero_registro_remype,
            'seguro_salud' => $this->seguro_salud,
            'activa' => $this->activa,
            'descanso_flexible_automatico' => $this->descanso_flexible_automatico,
            'bono_asistencia_habilitado' => $this->bono_asistencia_habilitado,
            'pago_por_clases_habilitado' => $this->pago_por_clases_habilitado,
            'pago_clases_descuento_tardanza' => $this->pago_clases_descuento_tardanza,
            'pago_clases_tolerancia_minutos' => $this->pago_clases_tolerancia_minutos,
            'pago_clases_descuento_desde' => $this->pago_clases_descuento_desde?->toDateString(),
            'servicio_planilla' => $this->servicio_planilla,
            'servicio_reclutamiento' => $this->servicio_reclutamiento,
            // Un administrador global opera como Administrador en TODAS las
            // empresas, incluidas las que no traen `pivot` cargado (porque
            // vinieron de Empresa::all(), no de $user->empresas()) — ver
            // User::esAdministradorGlobal().
            'role' => $this->pivot?->role?->clave
                ?? ($request->user('api')?->esAdministradorGlobal() ? 'administrador' : null),
            'es_activa' => $this->id === $request->user('api')?->empresa_id,
        ];
    }
}
