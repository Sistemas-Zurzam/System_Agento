<?php

namespace App\Modules\Nominas\Services;

use App\Modules\Configuracion\Models\Empresa;
use App\Modules\Nominas\Models\Boleta;
use App\Modules\Nominas\Models\BoletaDatosPago;
use App\Modules\Nominas\Models\CicloRemunerativo;
use App\Modules\Nominas\Models\ColaboradorConceptoPeriodo;
use App\Modules\Nominas\Models\ConceptoRemuneracion;
use App\Modules\Nominas\Models\ConsumoComidaAplicacion;
use App\Modules\Personas\Models\Colaborador;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CicloRemunerativoService
{
    public function __construct(
        private readonly IncidenciasPendientesNominaService $incidenciasPendientes,
    ) {}

    /**
     * Lista los ciclos de TODAS las empresas autorizadas del usuario (no
     * solo la empresa activa) — el selector de "Planilla mensual" del
     * frontend los agrupa por empresa. $empresaIds ya viene resuelto y
     * autorizado por el controller (ver CicloRemunerativoController::
     * resolverEmpresaIds), este método nunca decide autorización.
     *
     * @param  array<int, int>  $empresaIds
     * @return LengthAwarePaginator<int, CicloRemunerativo>
     */
    public function listar(array $empresaIds, int $perPage = 15): LengthAwarePaginator
    {
        return CicloRemunerativo::whereIn('empresa_id', $empresaIds)
            ->with('empresa:id,nombre_comercial')
            ->withCount([
                'boletas' => fn ($query) => $query->where('es_version_vigente', true),
                'boletas as boletas_pendientes_aprobacion_count' => fn ($query) => $query
                    ->where('es_version_vigente', true)
                    ->whereNotIn('estado', ['aprobada', 'pagada']),
            ])
            ->orderByDesc('fecha_inicio')
            ->paginate($perPage);
    }

    /**
     * Fase A.2 (endurecimiento Asistencia-Nómina) — verificarNoSolapa() por
     * sí sola no evita que dos solicitudes casi simultáneas pasen ambas el
     * chequeo antes de que cualquiera inserte. Bloquear la fila de la
     * empresa (lockForUpdate, liberado al terminar la transacción) serializa
     * toda creación/edición de ciclos de esa empresa: la segunda solicitud
     * espera a que la primera termine (cree o falle) antes de poder siquiera
     * evaluar el solapamiento, así que ya lo hace contra el estado real y
     * final de la base de datos, nunca contra una foto obsoleta.
     *
     * @throws ValidationException si el rango se solapa con un ciclo existente de la misma empresa
     */
    public function crear(Empresa $empresa, array $datos, int $usuarioId): CicloRemunerativo
    {
        return DB::transaction(function () use ($empresa, $datos, $usuarioId) {
            Empresa::query()->lockForUpdate()->findOrFail($empresa->id);

            $this->verificarNoSolapa($empresa, $datos['fecha_inicio'], $datos['fecha_fin']);

            return CicloRemunerativo::create([
                'empresa_id' => $empresa->id,
                'nombre' => $datos['nombre'],
                'periodicidad' => $datos['periodicidad'] ?? 'mensual',
                'fecha_inicio' => $datos['fecha_inicio'],
                'fecha_fin' => $datos['fecha_fin'],
                'fecha_corte_asistencia' => $datos['fecha_corte_asistencia'],
                'fecha_pago' => $datos['fecha_pago'],
                'estado' => 'abierto',
                'creado_por' => $usuarioId,
            ]);
        });
    }

    /**
     * Edita nombre/fechas de un ciclo que TODAVÍA no tiene ninguna boleta
     * (ni siquiera una versión ya reemplazada) — una vez existe una boleta,
     * esas fechas ya se usaron para calcular; cambiarlas después dejaría el
     * cálculo desalineado con el período declarado. Para corregir un ciclo
     * ya calculado hay que recalcular o crear uno nuevo, nunca reescribir
     * sus fechas por debajo.
     *
     * @throws ValidationException
     */
    public function actualizar(Empresa $empresa, CicloRemunerativo $ciclo, array $datos): CicloRemunerativo
    {
        $this->verificarPertenencia($empresa, $ciclo);
        $this->verificarSinBoletas($ciclo, 'editar');

        return DB::transaction(function () use ($empresa, $ciclo, $datos) {
            Empresa::query()->lockForUpdate()->findOrFail($empresa->id);

            $this->verificarNoSolapa($empresa, $datos['fecha_inicio'], $datos['fecha_fin'], $ciclo->id);

            $ciclo->update([
                'nombre' => $datos['nombre'],
                'fecha_inicio' => $datos['fecha_inicio'],
                'fecha_fin' => $datos['fecha_fin'],
                'fecha_corte_asistencia' => $datos['fecha_corte_asistencia'],
                'fecha_pago' => $datos['fecha_pago'],
            ]);

            return $ciclo;
        });
    }

    public function actualizarCorteAsistencia(Empresa $empresa, CicloRemunerativo $ciclo, string $fechaCorte): CicloRemunerativo
    {
        $this->verificarPertenencia($empresa, $ciclo);

        if (! in_array($ciclo->estado, ['abierto', 'calculado', 'reabierto'], true)) {
            throw ValidationException::withMessages(['estado' => 'Solo se puede cambiar el corte de un ciclo abierto, calculado o reabierto.']);
        }
        if ($ciclo->boletas()->where('es_version_vigente', true)->where('estado', 'pagada')->exists()) {
            throw ValidationException::withMessages(['estado' => 'No se puede cambiar el corte porque el ciclo tiene boletas pagadas.']);
        }

        $ciclo->update([
            'fecha_corte_asistencia' => $fechaCorte,
            'requiere_recalculo' => true,
            'recalculo_motivo' => 'Se modificó la fecha de corte de asistencia.',
            'recalculo_detectado_at' => now(),
        ]);

        return $ciclo->fresh();
    }

    /**
     * Elimina un ciclo que todavía no tiene ninguna boleta — mismo criterio
     * que actualizar(): boletas.ciclo_id tiene cascadeOnDelete a nivel de
     * BD, así que borrar un ciclo YA calculado se llevaría en cascada
     * boletas reales (aprobadas/pagadas incluso) sin ningún aviso. Bloquear
     * esto aquí es lo único que evita perder ese historial por accidente.
     *
     * @throws ValidationException
     */
    public function eliminar(Empresa $empresa, CicloRemunerativo $ciclo): void
    {
        $this->verificarPertenencia($empresa, $ciclo);
        $this->verificarSinBoletas($ciclo, 'eliminar');

        $ciclo->delete();
    }

    /**
     * @throws ValidationException
     */
    private function verificarSinBoletas(CicloRemunerativo $ciclo, string $accion): void
    {
        if ($ciclo->boletas()->exists()) {
            throw ValidationException::withMessages([
                'estado' => "No se puede {$accion} un ciclo que ya tiene boletas calculadas. Si necesitas corregirlo, recalcula la planilla o crea un ciclo nuevo.",
            ]);
        }
    }

    /**
     * Reglas de cierre (Sección 58): no se permite cerrar sin boletas
     * calculadas ni con boletas vigentes que todavía no estén aprobadas.
     * La cobertura y el cierre del período de asistencia no bloquean el
     * cierre de nómina: RR. HH. puede emitir el archivo bancario usando las
     * boletas aprobadas mientras termina de revisar asistencia.
     * Las incidencias pendientes tampoco impiden el cierre.
     *
     * @throws ValidationException
     */
    public function cerrar(Empresa $empresa, CicloRemunerativo $ciclo): CicloRemunerativo
    {
        $this->verificarPertenencia($empresa, $ciclo);

        $totalVigentes = $ciclo->boletas()->where('es_version_vigente', true)->count();
        if ($totalVigentes === 0) {
            throw ValidationException::withMessages([
                'estado' => 'No se puede cerrar un período sin boletas calculadas.',
            ]);
        }

        $sinAprobar = $ciclo->boletas()->where('es_version_vigente', true)
            ->whereNotIn('estado', ['aprobada', 'pagada'])->exists();
        if ($sinAprobar) {
            throw ValidationException::withMessages([
                'estado' => 'No se puede cerrar el período: hay boletas sin aprobar.',
            ]);
        }

        // Con el ciclo bloqueado: una importación de consumos de comida que se
        // esté aplicando (también bloquea el ciclo) termina antes de que esta
        // verificación la vea, y no puede aplicarse después del cierre.
        return DB::transaction(function () use ($ciclo) {
            $ciclo = CicloRemunerativo::query()->lockForUpdate()->findOrFail($ciclo->id);

            if (ConsumoComidaAplicacion::where('ciclo_id', $ciclo->id)->pendientesDeRecalculo()->exists()) {
                throw ValidationException::withMessages([
                    'estado' => 'No se puede cerrar el período: hay descuentos por consumo de comida aplicados o anulados que las boletas todavía no reflejan. Recalcula la planilla primero.',
                ]);
            }

            $this->congelarDatosPago($ciclo);

            $ciclo->update(['estado' => 'cerrado']);

            return $ciclo;
        });
    }

    /**
     * Lista, con nombre del colaborador incluido, las incidencias pendientes
     * del ciclo para consulta y resolución desde Nómina. Ya no bloquean el
     * cierre del período.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, \App\Modules\Asistencia\Models\AsistenciaIncidencia>
     */
    public function incidenciasPendientesCierre(Empresa $empresa, CicloRemunerativo $ciclo)
    {
        $this->verificarPertenencia($empresa, $ciclo);

        return $this->incidenciasPendientesCierreQuery($empresa, $ciclo)
            ->with('colaborador:id,nombres,apellidos,legajo')
            ->orderBy('fecha')
            ->get();
    }

    private function incidenciasPendientesCierreQuery(Empresa $empresa, CicloRemunerativo $ciclo)
    {
        $colaboradorIds = $ciclo->boletas()->where('es_version_vigente', true)->pluck('colaborador_id');

        return $this->incidenciasPendientes->query($empresa, $colaboradorIds, $ciclo->fecha_inicio, $ciclo->fecha_fin);
    }

    /**
     * Congela los datos bancarios de cada boleta vigente EN EL MOMENTO del
     * cierre (preparación Telecrédito, Sección 22/23/25) — a partir de acá
     * la boleta ya no se puede recalcular, así que su instrucción de pago
     * tampoco debe cambiar si el colaborador actualiza su cuenta después.
     * `firstOrCreate` por boleta_id: idempotente, nunca sobrescribe un
     * snapshot que ya existía (ej. si cerrar() se reintenta).
     */
    private function congelarDatosPago(CicloRemunerativo $ciclo): void
    {
        $ahora = Carbon::now();

        $ciclo->boletas()
            ->where('es_version_vigente', true)
            ->with('colaborador')
            ->each(function (Boleta $boleta) use ($ahora) {
                $colaborador = $boleta->colaborador;
                if (! $colaborador) {
                    return;
                }

                BoletaDatosPago::firstOrCreate(
                    ['boleta_id' => $boleta->id],
                    [
                        'banco_id' => $colaborador->banco_id,
                        'tipo_cuenta_snapshot' => $colaborador->tipo_cuenta,
                        'moneda_snapshot' => $colaborador->moneda_cuenta,
                        'numero_cuenta_snapshot' => $colaborador->numero_cuenta,
                        'cci_snapshot' => $colaborador->cci,
                        'fecha_snapshot' => $ahora,
                    ],
                );
            });
    }

    /**
     * Reapertura controlada (Sección 59): un ciclo cerrado no se recalcula
     * libremente — hay que reabrirlo explícitamente primero, dejando rastro
     * de quién y cuándo (queda en la auditoría del controller, no acá).
     */
    public function reabrir(Empresa $empresa, CicloRemunerativo $ciclo): CicloRemunerativo
    {
        $this->verificarPertenencia($empresa, $ciclo);

        if ($ciclo->estado === 'pagado') {
            throw ValidationException::withMessages([
                'estado' => 'No se puede reabrir un período ya pagado.',
            ]);
        }

        // Un ciclo puede seguir en estado 'cerrado' (nunca pasó por
        // marcarPagado()) aunque TODAS sus boletas vigentes ya estén
        // 'pagada' — cada boleta se paga individualmente, no en bloque. Sin
        // este chequeo, reabrir() dejaba recalcular un período cuyo dinero
        // ya salió, deshaciendo boletas ya pagadas.
        $tienePagadas = $ciclo->boletas()->where('es_version_vigente', true)
            ->where('estado', 'pagada')->exists();
        if ($tienePagadas) {
            throw ValidationException::withMessages([
                'estado' => 'No se puede reabrir el período: ya tiene boletas pagadas.',
            ]);
        }

        // El snapshot bancario del cierre anterior queda obsoleto (Sección
        // 0 de la preparación Telecrédito): reabrir habilita recalcular, y
        // el colaborador pudo cambiar de cuenta mientras tanto. Se elimina
        // acá — nunca se conserva en silencio — para que el PRÓXIMO
        // cerrar() lo regenere con los datos vigentes en ESE momento. Ya
        // se verificó arriba que ninguna boleta está pagada, así que borrar
        // esto es seguro (no hay ninguna instrucción de pago ya ejecutada).
        BoletaDatosPago::whereIn('boleta_id', $ciclo->boletas()->select('id'))->delete();

        $ciclo->update(['estado' => 'reabierto']);

        return $ciclo;
    }

    /**
     * Cierra la transición Cerrado → Pagado (Sección 10 de la documentación
     * funcional): un período cerrado con todas sus boletas vigentes ya
     * pagadas queda formalizado como pagado. Antes de esto no existía
     * ningún camino de código que asignara 'pagado' a un ciclo — solo
     * reabrir() lo verificaba para bloquear la reapertura.
     *
     * @throws ValidationException
     */
    public function marcarPagado(Empresa $empresa, CicloRemunerativo $ciclo): CicloRemunerativo
    {
        $this->verificarPertenencia($empresa, $ciclo);

        // Incremento 3 (A.4, "evitar carreras") -- entre este chequeo previo
        // y el guardado real puede colarse una notificarCambioAsistencia()
        // que marque requiere_recalculo. lockForUpdate() + re-verificar
        // DENTRO de la misma transacción es lo único que cierra esa ventana
        // -- volver a leer $ciclo->requiere_recalculo del objeto en memoria
        // (ya cargado antes del lock) no serviría de nada.
        return DB::transaction(function () use ($ciclo) {
            $ciclo = CicloRemunerativo::query()->lockForUpdate()->findOrFail($ciclo->id);

            if ($ciclo->estado !== 'cerrado') {
                throw ValidationException::withMessages([
                    'estado' => 'Solo se puede marcar como pagado un período cerrado.',
                ]);
            }

            $sinPagar = $ciclo->boletas()->where('es_version_vigente', true)
                ->where('estado', '!=', 'pagada')->exists();
            if ($sinPagar) {
                throw ValidationException::withMessages([
                    'estado' => 'No se puede marcar el período como pagado: hay boletas aprobadas pendientes de pago.',
                ]);
            }

            $ciclo->update(['estado' => 'pagado']);

            return $ciclo;
        });
    }

    /**
     * Registra una comisión/bono/adelanto/descuento operativo que RR.HH.
     * quiere que el motor incluya al calcular la boleta de este colaborador
     * en este ciclo (Sección 46). También aplica a locadores (Recibos por
     * Honorarios): los descuentos y los adicionales por comisión/bonificación
     * forman parte del servicio de 4ta categoría y no requieren Tabla 22.
     * No se permite si el período ya
     * está cerrado/pagado — en ese estado ya no habrá un recálculo que lo
     * recoja, y dejaría un registro huérfano que sugiere falsamente que fue
     * considerado.
     *
     * @throws ValidationException
     */
    public function registrarConcepto(Empresa $empresa, CicloRemunerativo $ciclo, Colaborador $colaborador, array $datos, int $usuarioId): ColaboradorConceptoPeriodo
    {
        $concepto = $this->verificarPuedeGestionarConcepto($empresa, $ciclo, $colaborador, $datos);

        return ColaboradorConceptoPeriodo::create([
            'empresa_id' => $empresa->id,
            'ciclo_id' => $ciclo->id,
            'colaborador_id' => $colaborador->id,
            'concepto_id' => $concepto->id,
            'concepto_definicion_id' => $datos['concepto_definicion_id'] ?? null,
            'monto' => $datos['monto'],
            'motivo' => $datos['motivo'] ?? null,
            'periodo_origen' => $datos['periodo_origen'] ?? null,
            'creado_por' => $usuarioId,
        ]);
    }

    /**
     * Edita un concepto manual ya registrado — mismas reglas que
     * registrarConcepto (Sección 46/47): no se permite si el período ya
     * está cerrado/pagado, y valida que el registro realmente pertenezca al
     * ciclo/colaborador de la URL (evita que alguien edite un concepto de
     * otro colaborador/ciclo cambiando solo el id en la ruta).
     *
     * @throws ValidationException
     */
    public function actualizarConcepto(Empresa $empresa, CicloRemunerativo $ciclo, Colaborador $colaborador, ColaboradorConceptoPeriodo $item, array $datos): ColaboradorConceptoPeriodo
    {
        $this->verificarPertenenciaConcepto($ciclo, $colaborador, $item);
        $concepto = $this->verificarPuedeGestionarConcepto($empresa, $ciclo, $colaborador, $datos);

        $item->update([
            'concepto_id' => $concepto->id,
            'concepto_definicion_id' => $datos['concepto_definicion_id'] ?? null,
            'monto' => $datos['monto'],
            'motivo' => $datos['motivo'] ?? null,
            'periodo_origen' => $datos['periodo_origen'] ?? null,
        ]);

        return $item;
    }

    /**
     * Elimina un concepto manual ya registrado — mismas reglas que
     * registrar/actualizar: bloqueado si el período está cerrado/pagado.
     *
     * @throws ValidationException
     */
    public function eliminarConcepto(Empresa $empresa, CicloRemunerativo $ciclo, Colaborador $colaborador, ColaboradorConceptoPeriodo $item): void
    {
        $this->verificarPertenenciaConcepto($ciclo, $colaborador, $item);
        $this->verificarPeriodoEditable($empresa, $ciclo, $colaborador, 'eliminar');

        $item->delete();
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, ColaboradorConceptoPeriodo>
     */
    public function listarConceptos(Empresa $empresa, CicloRemunerativo $ciclo, Colaborador $colaborador)
    {
        $this->verificarPertenencia($empresa, $ciclo);

        return ColaboradorConceptoPeriodo::where('ciclo_id', $ciclo->id)
            ->where('colaborador_id', $colaborador->id)
            ->with('concepto')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Reglas comunes a registrar/actualizar un concepto manual (Sección
     * 46/47): el período no puede estar cerrado/pagado, el colaborador debe
     * pertenecer a la empresa del ciclo, el concepto elegido debe existir y
     * estar activo. Para locadores se permiten descuentos y los ingresos
     * registrables de comisión y bonificación.
     *
     * @throws ValidationException
     */
    private function verificarPuedeGestionarConcepto(Empresa $empresa, CicloRemunerativo $ciclo, Colaborador $colaborador, array $datos): ConceptoRemuneracion
    {
        $this->verificarPeriodoEditable($empresa, $ciclo, $colaborador, 'registrar ni editar');

        // El tipo (ingreso/egreso) siempre se toma del catálogo — nunca se
        // decide aquí — por eso basta con que el concepto exista y esté
        // activo; CalcularBoletaColaborador/CalcularReciboHonorarios enrutan
        // la línea según ese tipo.
        $concepto = ConceptoRemuneracion::where('id', $datos['concepto_id'])->where('activo', true)->firstOrFail();

        $esHonorarios = $colaborador->tipo_contrato === 'locacion_servicios' || $colaborador->regimen_laboral === 'Locacion de Servicios';
        $ingresosHonorariosPermitidos = ['COMISION', 'BONIFICACION', 'BONIFICACION_NOCTURNA', 'BONO_NO_REMUNERATIVO'];
        // Empresas con «Pago por clases» (Firme Studio): además, horas extra y clases extra de las instructoras.
        if ($empresa->pago_por_clases_habilitado) {
            array_push($ingresosHonorariosPermitidos, 'HORAS_EXTRA_CLASES', 'CLASES_EXTRA');
        }
        if (! empty($datos['periodo_origen'])) {
            if ($esHonorarios) {
                throw ValidationException::withMessages(['periodo_origen' => 'Los reintegros de meses anteriores son para trabajadores en planilla.']);
            }
            if (! in_array($concepto->codigo, ColaboradorConceptoPeriodo::REINTEGRABLES, true)) {
                throw ValidationException::withMessages(['concepto_id' => 'Como reintegro solo se pagan sueldo, asignación familiar, horas extra, comisiones o bonificaciones.']);
            }
            if ($datos['periodo_origen'] >= $ciclo->fecha_inicio->format('Y-m')) {
                throw ValidationException::withMessages(['periodo_origen' => 'El mes de origen debe ser anterior al ciclo que lo paga.']);
            }
        }
        if ($esHonorarios && $concepto->tipo === 'ingreso' && ! in_array($concepto->codigo, $ingresosHonorariosPermitidos, true)) {
            throw ValidationException::withMessages([
                'concepto_id' => 'Para recibos por honorarios solo se permiten ingresos adicionales de comisión o bonificación, además de descuentos.',
            ]);
        }

        return $concepto;
    }

    private function verificarPertenenciaConcepto(CicloRemunerativo $ciclo, Colaborador $colaborador, ColaboradorConceptoPeriodo $item): void
    {
        if ($item->ciclo_id !== $ciclo->id || $item->colaborador_id !== $colaborador->id) {
            throw new AuthorizationException('Este concepto no pertenece a este colaborador/ciclo.');
        }

        // El descuento de una importación de consumos solo se retira anulando
        // la importación: editarlo aquí rompería su trazabilidad.
        if (ConsumoComidaAplicacion::where('colaborador_concepto_periodo_id', $item->id)->exists()) {
            throw ValidationException::withMessages([
                'concepto_id' => 'Este descuento proviene de una importación de consumo de comida: gestiónalo (o anúlalo) desde "Consumo de comida".',
            ]);
        }
    }

    /**
     * @throws ValidationException
     */
    private function verificarPeriodoEditable(Empresa $empresa, CicloRemunerativo $ciclo, Colaborador $colaborador, string $accion): void
    {
        $this->verificarPertenencia($empresa, $ciclo);

        if ($colaborador->empresa_id !== $empresa->id) {
            throw new AuthorizationException('Este colaborador no pertenece a la empresa activa.');
        }

        if (in_array($ciclo->estado, ['cerrado', 'pagado'], true)) {
            throw ValidationException::withMessages([
                'estado' => "Este período está cerrado — no se pueden {$accion} conceptos. Reábrelo primero si es necesario.",
            ]);
        }
    }

    private function verificarNoSolapa(Empresa $empresa, string $fechaInicio, string $fechaFin, ?int $excluirCicloId = null): void
    {
        $solapa = CicloRemunerativo::where('empresa_id', $empresa->id)
            ->where('fecha_inicio', '<=', $fechaFin)
            ->where('fecha_fin', '>=', $fechaInicio)
            ->when($excluirCicloId, fn ($q) => $q->where('id', '!=', $excluirCicloId))
            ->exists();

        if ($solapa) {
            throw ValidationException::withMessages([
                'fecha_inicio' => 'Ya existe un ciclo remunerativo de esta empresa que se solapa con ese rango de fechas.',
            ]);
        }
    }

    private function verificarPertenencia(Empresa $empresa, CicloRemunerativo $ciclo): void
    {
        if ($ciclo->empresa_id !== $empresa->id) {
            throw new AuthorizationException('Este ciclo remunerativo no pertenece a la empresa activa.');
        }
    }
}
