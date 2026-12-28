<?php

namespace App\Modules\Nominas\Http\Resources;

use App\Modules\Configuracion\Http\Resources\EmpresaResource;
use App\Modules\Personas\Support\VinculoLaboral;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BoletaResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $vinculo = $this->fechasDelVinculo();

        return [
            'id' => $this->id,
            'ciclo_id' => $this->ciclo_id,
            'colaborador' => [
                'id' => $this->colaborador?->id,
                'nombre_completo' => trim(($this->colaborador?->nombres ?? '').' '.($this->colaborador?->apellidos ?? '')),
                'legajo' => $this->colaborador?->legajo,
                'cargo' => $this->colaborador?->cargo,
                'empresa' => $this->colaborador?->empresa?->nombre_comercial,
                // Necesarios para precargar ConfiguracionNominaModal desde
                // Planilla mensual — sin estos, el modal siempre mostraba sus
                // valores por defecto (ej. la suspensión de renta de 4ta
                // aparecía desmarcada aunque estuviera guardada).
                'regimen_laboral' => $this->colaborador?->regimen_laboral,
                'sistema_previsional' => $this->colaborador?->sistema_previsional,
                'afp_id' => $this->colaborador?->afp_id,
                'tipo_comision' => $this->colaborador?->tipo_comision,
                'cuspp' => $this->colaborador?->cuspp,
                'tiene_hijos_asignacion_familiar' => $this->colaborador?->tiene_hijos_asignacion_familiar,
                'tiene_suspension_renta_4ta' => $this->colaborador?->tiene_suspension_renta_4ta,
                // Años con la constancia de 4ta ya confirmada (Personas). Solo
                // cuando viene eager-loaded (listado de planilla).
                'suspension_renta_4ta_confirmada_anios' => $this->colaborador?->relationLoaded('suspensionesRenta4ta')
                    ? $this->colaborador->suspensionesRenta4ta->pluck('anio')->values()
                    : null,
                // Para la boleta imprimible (diseño oficial) — DNI, área y
                // fecha de ingreso del trabajador. 'area' se deja en null si
                // la relación no viene eager-loaded (ej. en listar(), que no
                // la necesita) para no generar un lazy-load por fila.
                'numero_documento' => $this->colaborador?->numero_documento,
                'area' => $this->colaborador?->relationLoaded('area') ? $this->colaborador->area?->nombre : null,
                'sede' => $this->colaborador?->relationLoaded('sede') ? $this->colaborador->sede?->nombre : null,
                'categoria_trabajador' => $this->colaborador?->categoria_trabajador,
                'fecha_ingreso' => $vinculo['ingreso'],
                'fecha_cese' => $vinculo['cese'],
            ],
            // Detalle completo de la empresa (RUC, dirección, logo) para el
            // encabezado de la boleta imprimible — no reemplaza
            // colaborador.empresa (string), que ya consume otro código.
            'empresa' => $this->colaborador?->empresa ? new EmpresaResource($this->colaborador->empresa) : null,
            'ciclo' => $this->whenLoaded('ciclo', fn () => $this->ciclo ? [
                'nombre' => $this->ciclo->nombre,
                'fecha_inicio' => $this->ciclo->fecha_inicio?->toDateString(),
                'fecha_fin' => $this->ciclo->fecha_fin?->toDateString(),
                'fecha_pago' => $this->ciclo->fecha_pago?->toDateString(),
            ] : null),
            // Correlativo de auditoría persistido (columna real, no
            // calculado) — ver BoletaService::generarNumeroBoleta().
            'numero_boleta' => $this->numero_boleta,
            // Solo se resuelve cuando 'datosPago' viene eager-loaded
            // (BoletaService::ver()) — nunca en listar().
            'datos_pago' => $this->whenLoaded('datosPago', fn () => $this->resolverDatosPago()),
            // Adjuntado por BoletaService::ver() — no es una relación Eloquent.
            'ausencias_periodo' => $this->ausencias_periodo,
            // Reintegros de planillas complementarias ya PAGADOS sobre esta
            // boleta — ver BoletaService::resolverReintegros(). La boleta en
            // sí no se modifica; esto es solo para que el colaborador vea el
            // efecto combinado en su documento.
            'reintegros' => $this->reintegros ?? [],
            // Desglose "de remuneración" vs "de reintegros" por cada concepto
            // previsional (AFP/ONP) — ver BoletaService::resolverDesglosePrevisional().
            'desglose_previsional' => $this->desglose_previsional ?? [],
            'version' => $this->version,
            'regimen_laboral' => $this->regimen_laboral_snapshot,
            'sueldo_basico' => $this->sueldo_basico_snapshot,
            'dias_pagados' => $this->dias_pagados,
            'asistencia_procesada' => $this->asistencia_procesada,
            'dias_falta' => $this->dias_falta,
            'minutos_tardanza' => $this->minutos_tardanza,
            'total_ingresos' => $this->total_ingresos,
            'total_egresos' => $this->total_egresos,
            'total_aportaciones' => $this->total_aportaciones,
            // Solo en el listado de planilla (BoletaController::adjuntarDesgloseCosto).
            'total_retenciones' => $this->total_retenciones ?? null,
            'aporte_empleador' => $this->aporte_empleador ?? null,
            'provisiones' => $this->provisiones ?? null,
            'neto_a_pagar' => $this->neto_a_pagar,
            'estado' => $this->estado,
            'snapshot_parametros_version' => $this->snapshot_parametros_version,
            'snapshot_reglas_version' => $this->snapshot_reglas_version,
            'alertas' => $this->alertas ?? [],
            'motivo_recalculo' => $this->motivo_recalculo,
            'calculado_at' => $this->calculado_at?->toDateTimeString(),
            'aprobado_at' => $this->aprobado_at?->toDateTimeString(),
            'pagado_at' => $this->pagado_at?->toDateTimeString(),
            'referencia_pago' => $this->referencia_pago,
            // Último envío de la boleta por correo (solo en el listado de la planilla, ver BoletaController::index).
            'envio_correo' => $this->envio_correo,
            'comprobante_rh' => $this->whenLoaded('comprobanteRh', fn () => $this->comprobanteRh ? [
                // Suma los conceptos de ingreso ya calculados — nunca se duplica como columna propia
                // en boleta_comprobantes_rh (ver BoletaService::montoTotalServicioRh).
                'monto_total_servicio' => $this->whenLoaded('conceptos', fn () => (float) $this->conceptos
                    ->where('tipo', 'ingreso')
                    ->sum('monto')),
                'tipo_comprobante' => $this->comprobanteRh->tipo_comprobante,
                'serie' => $this->comprobanteRh->serie,
                'numero' => $this->comprobanteRh->numero,
                'fecha_emision' => $this->comprobanteRh->fecha_emision?->toDateString(),
                'fecha_pago' => $this->comprobanteRh->fecha_pago?->toDateString(),
                'indicador_retencion_4ta' => $this->comprobanteRh->indicador_retencion_4ta,
                'indicador_retencion_regimen_pensionario' => $this->comprobanteRh->indicador_retencion_regimen_pensionario,
                'importe_aporte_regimen_pensionario' => $this->comprobanteRh->importe_aporte_regimen_pensionario,
            ] : null),
            'conceptos' => BoletaConceptoResource::collection($this->whenLoaded('conceptos')),
        ];
    }

    /**
     * Ingreso y cese del vínculo laboral que corresponde al período de la
     * boleta (un reingresado conserva los de su vínculo anterior en sus
     * boletas antiguas). El cese solo se informa si ya había ocurrido al
     * cierre del período: un cese posterior no altera boletas previas.
     *
     * @return array{ingreso: ?string, cese: ?string}
     */
    private function fechasDelVinculo(): array
    {
        $colaborador = $this->colaborador;
        $ciclo = $this->resource->relationLoaded('ciclo') ? $this->ciclo : null;

        if (! $colaborador || ! $ciclo?->fecha_inicio || ! $ciclo->fecha_fin) {
            return ['ingreso' => $colaborador?->fecha_ingreso?->toDateString(), 'cese' => null];
        }

        $fin = $ciclo->fecha_fin->toDateString();
        $colaborador = VinculoLaboral::proyectar($colaborador, $ciclo->fecha_inicio->toDateString(), $fin);
        $cese = $colaborador->fecha_cese?->toDateString();

        return [
            'ingreso' => $colaborador->fecha_ingreso?->toDateString(),
            'cese' => $cese !== null && $cese <= $fin ? $cese : null,
        ];
    }

    /**
     * Snapshot bancario congelado (BoletaDatosPago, ver migración
     * crear_boleta_datos_pago) si el ciclo ya se cerró; si no existe aún
     * (ciclo abierto / previsualización), cae a los datos vigentes del
     * colaborador. Nunca mezcla ambas fuentes en un mismo campo.
     *
     * @return array{banco: ?string, tipo_cuenta: ?string, moneda: ?string, numero_cuenta: ?string, cci: ?string}
     */
    private function resolverDatosPago(): array
    {
        if ($this->datosPago) {
            return [
                'banco' => $this->datosPago->banco?->nombre,
                'tipo_cuenta' => $this->datosPago->tipo_cuenta_snapshot,
                'moneda' => $this->datosPago->moneda_snapshot,
                'numero_cuenta' => $this->datosPago->numero_cuenta_snapshot,
                'cci' => $this->datosPago->cci_snapshot,
            ];
        }

        $colaborador = $this->colaborador;

        return [
            'banco' => $colaborador?->relationLoaded('banco') ? $colaborador->banco?->nombre : null,
            'tipo_cuenta' => $colaborador?->tipo_cuenta,
            'moneda' => $colaborador?->moneda_cuenta,
            'numero_cuenta' => $colaborador?->numero_cuenta,
            'cci' => $colaborador?->cci,
        ];
    }
}
