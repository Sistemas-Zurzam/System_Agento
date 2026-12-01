<?php

namespace App\Http\Resources;

use App\Modules\Configuracion\Models\Permission;
use App\Modules\Configuracion\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $rol = $this->currentRole();

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => $rol?->clave,
            'permisos' => $this->permisos($rol),
            'empresa' => [
                'id' => $this->empresa->id,
                'nombre_comercial' => $this->empresa->nombre_comercial,
                'bono_asistencia_habilitado' => $this->empresa->bono_asistencia_habilitado,
                'pago_por_clases_habilitado' => $this->empresa->pago_por_clases_habilitado,
                'pago_clases_descuento_tardanza' => $this->empresa->pago_clases_descuento_tardanza,
                'pago_clases_tolerancia_minutos' => $this->empresa->pago_clases_tolerancia_minutos,
                'pago_clases_descuento_desde' => $this->empresa->pago_clases_descuento_desde?->toDateString(),
                'servicios' => $this->empresa->servicios(),
            ],
            'area' => $this->area ? [
                'id' => $this->area->id,
                'nombre' => $this->area->nombre,
            ] : null,
            // Fuente de verdad del feature flag del Portal Cliente: el
            // frontend nunca debe decidir esto por su cuenta (una variable
            // local o solo user.role) porque la habilitación real vive en
            // config('portal_cliente.enabled') del backend.
            'portal_cliente_habilitado' => (bool) config('portal_cliente.enabled'),
        ];
    }

    /**
     * El rol administrador siempre tiene acceso total (ver EnsurePermission),
     * así que se le devuelven todas las claves sin depender de que la matriz
     * esté sincronizada — evita que el frontend oculte botones que el
     * backend igual permitiría.
     *
     * @return Collection<int, string>
     */
    private function permisos(?Role $rol): Collection
    {
        if (! $rol) {
            return collect();
        }

        return $rol->clave === Role::ADMINISTRADOR
            ? Permission::pluck('clave')
            : $rol->permissions->pluck('clave');
    }
}
