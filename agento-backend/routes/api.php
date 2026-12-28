<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReporteCspController;
use App\Modules\Asistencia\Http\Controllers\AsistenciaController;
use App\Modules\Auditoria\Http\Controllers\AuditoriaController;
use App\Modules\Asistencia\Http\Controllers\ControlAccesoController;
use App\Modules\Asistencia\Http\Controllers\HorarioController;
use App\Modules\Asistencia\Http\Controllers\TipoAusenciaController;
use App\Modules\Configuracion\Http\Controllers\AfpController;
use App\Modules\Configuracion\Http\Controllers\AreaController;
use App\Modules\Configuracion\Http\Controllers\BancoController;
use App\Modules\Configuracion\Http\Controllers\ComisionAfpController;
use App\Modules\Configuracion\Http\Controllers\EmpresaController;
use App\Modules\Configuracion\Http\Controllers\EmpresaCuentaBancariaController;
use App\Modules\Configuracion\Http\Controllers\ParametroLaboralController;
use App\Modules\Configuracion\Http\Controllers\PermissionController;
use App\Modules\Configuracion\Http\Controllers\ReglaDescuentoTardanzaController;
use App\Modules\Configuracion\Http\Controllers\RoleController;
use App\Modules\Configuracion\Http\Controllers\SedeController;
use App\Modules\Configuracion\Http\Controllers\UsuarioController;
use App\Modules\Nominas\Http\Controllers\BeneficioSocialController;
use App\Modules\Nominas\Http\Controllers\BoletaController;
use App\Modules\Nominas\Http\Controllers\CtsController;
use App\Modules\Nominas\Http\Controllers\EnvioBoletaController;
use App\Modules\Nominas\Http\Controllers\BonoAsistenciaController;
use App\Modules\Nominas\Http\Controllers\CicloRemunerativoController;
use App\Modules\Nominas\Http\Controllers\ConceptoDefinicionPlameController;
use App\Modules\Nominas\Http\Controllers\ConceptoRemuneracionController;
use App\Modules\Nominas\Http\Controllers\ConsumoComidaController;
use App\Modules\Nominas\Http\Controllers\HorasExtraMontoController;
use App\Modules\Nominas\Http\Controllers\LiquidacionCeseController;
use App\Modules\Nominas\Http\Controllers\NominaImportacionHistoricaController;
use App\Modules\Nominas\Http\Controllers\PagoSemanalZazuController;
use App\Modules\Nominas\Http\Controllers\PagoMasivoController;
use App\Modules\Nominas\Http\Controllers\PagoSemanalZazuIntegracionController;
use App\Modules\Nominas\Http\Controllers\ComisionesController;
use App\Modules\Nominas\Http\Controllers\PlanillaComplementariaController;
use App\Modules\Nominas\Http\Controllers\PropuestaConceptoController;
use App\Modules\Nominas\Http\Controllers\RetencionJudicialController;
use App\Modules\Nominas\Http\Controllers\SunatCatalogoController;
use App\Modules\Nominas\Http\Controllers\TramoRentaController;
use App\Modules\Nominas\Http\Controllers\VacacionMovimientoController;
use App\Modules\Personas\Http\Controllers\ColaboradorController;
use App\Modules\Personas\Http\Controllers\SolicitudCeseController;
use App\Modules\PortalCliente\Http\Controllers\PortalAsistenciaController;
use App\Modules\PortalCliente\Http\Controllers\PortalAsistenciaListadosController;
use App\Modules\PortalCliente\Http\Controllers\PortalBonosController;
use App\Modules\PortalCliente\Http\Controllers\PortalCesesController;
use App\Modules\PortalCliente\Http\Controllers\PortalContextoController;
use App\Modules\PortalCliente\Http\Controllers\PortalHorasExtraController;
use App\Modules\PortalCliente\Http\Controllers\PortalInicioController;
use App\Modules\PortalCliente\Http\Controllers\PortalPermisosController;
use App\Modules\PortalCliente\Http\Controllers\PortalPersonalController;
use App\Modules\PortalCliente\Http\Controllers\PortalPlanificacionController;
use App\Modules\Reclutamiento\Http\Middleware\ExigirAlgunPermiso;
use Illuminate\Support\Facades\Route;

// Reportes de violación de CSP que envían los navegadores (público, siempre 204).
Route::post('/seguridad/csp-report', ReporteCspController::class)->middleware('throttle:30,1');

// Integración máquina a máquina (sin JWT): plataforma_zazu envía la semana de
// pago de sus motorizados. Se autentica con X-Api-Key en el controlador.
Route::post('/integraciones/zazu/pagos-semanales', [PagoSemanalZazuIntegracionController::class, 'store'])->middleware('throttle:30,1');

Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');

Route::middleware('jwt')->group(function () {
    Route::get('/me', [AuthController::class, 'me'])->middleware('throttle:auth-me');
    Route::put('/me', [ProfileController::class, 'update']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/refresh', [AuthController::class, 'refresh'])->middleware('throttle:auth-refresh');

    // Auditoría: cualquier usuario autenticado puede reportar sus propios
    // clicks/navegación; la consulta de la bitácora requiere permiso.
    Route::post('/auditoria/ui-eventos', [AuditoriaController::class, 'registrarEventosUi'])->middleware('throttle:120,1');
    Route::get('/auditoria/eventos', [AuditoriaController::class, 'index'])->middleware('permiso:auditoria.ver');
    Route::get('/auditoria/eventos/{evento}', [AuditoriaController::class, 'show'])->whereNumber('evento')->middleware('permiso:auditoria.ver');
    Route::get('/auditoria/filtros', [AuditoriaController::class, 'filtros'])->middleware('permiso:auditoria.ver');

    // Portal Cliente: la empresa se resuelve desde el usuario autenticado.
    Route::prefix('portal')->middleware(['portal.habilitado', 'portal.empresa'])->group(function () {
        Route::get('/contexto', [PortalContextoController::class, 'contexto'])->middleware('permiso:portal.acceder');
        Route::get('/inicio', [PortalInicioController::class, 'inicio'])->middleware('permiso:portal.acceder');

        // Reclutamiento: avance de solicitudes de personal (GER crea; el
        // cliente con portal.personal.ver solo consulta).
        Route::get('/personal/solicitudes', [PortalPersonalController::class, 'index'])
            ->middleware(['servicio:reclutamiento', ExigirAlgunPermiso::class.':seleccion.solicitudes.crear,seleccion.seguimiento,portal.personal.ver']);

        // Portal de Empresa (GER): toda operación se limita al alcance
        // (empresa del JWT + áreas autorizadas) dentro de cada caso de uso.
        // Secciones del servicio de planilla.
        Route::middleware('servicio:planilla')->group(function () {
            Route::patch('/horas-extra/{horaExtra}/decision', [PortalHorasExtraController::class, 'decidir'])
                ->whereNumber('horaExtra')->middleware('permiso:portal.horas_extra.aprobar');
            Route::get('/permisos/tipos', [PortalPermisosController::class, 'tipos'])->middleware('permiso:portal.permisos.solicitar');
            Route::post('/permisos', [PortalPermisosController::class, 'solicitar'])->middleware('permiso:portal.permisos.solicitar');
            Route::get('/planificacion', [PortalPlanificacionController::class, 'semana'])->middleware('permiso:portal.planificacion.gestionar');
            Route::put('/planificacion', [PortalPlanificacionController::class, 'guardar'])->middleware('permiso:portal.planificacion.gestionar');
            Route::get('/bonos/ciclos', [PortalBonosController::class, 'ciclos'])->middleware('permiso:portal.bonos.proponer');
            Route::get('/bonos', [PortalBonosController::class, 'index'])->middleware('permiso:portal.bonos.proponer');
            Route::post('/bonos', [PortalBonosController::class, 'store'])->middleware('permiso:portal.bonos.proponer');
            Route::get('/ceses', [PortalCesesController::class, 'index'])->middleware('permiso:portal.ceses.solicitar');
            Route::post('/ceses', [PortalCesesController::class, 'store'])->middleware('permiso:portal.ceses.solicitar');
            Route::get('/ceses/{solicitud}', [PortalCesesController::class, 'show'])->whereNumber('solicitud')->middleware('permiso:portal.ceses.solicitar');
            Route::get('/ceses/{solicitud}/evidencias/{evidencia}', [PortalCesesController::class, 'evidencia'])
                ->whereNumber(['solicitud', 'evidencia'])->middleware('permiso:portal.ceses.solicitar');

            Route::prefix('asistencia')->group(function () {
                Route::get('/resumen', [PortalAsistenciaController::class, 'resumen'])->middleware('permiso:portal.asistencia.ver');
                Route::get('/colaboradores', [PortalAsistenciaController::class, 'colaboradores'])->middleware('permiso:portal.asistencia.ver');
                Route::get('/equipo-mensual', [PortalAsistenciaController::class, 'equipoMensual'])->middleware('permiso:portal.asistencia.ver');
                Route::get('/colaboradores/{colaborador}', [PortalAsistenciaController::class, 'colaborador'])->middleware('permiso:portal.asistencia.ver');
                Route::get('/colaboradores/{colaborador}/calendario', [PortalAsistenciaController::class, 'calendario'])->middleware('permiso:portal.asistencia.ver');
                Route::get('/colaboradores/{colaborador}/marcaciones', [PortalAsistenciaController::class, 'marcaciones'])->middleware('permiso:portal.asistencia.ver');
                Route::get('/colaboradores/{colaborador}/incidencias', [PortalAsistenciaController::class, 'incidencias'])->middleware('permiso:portal.asistencia.ver');
                Route::get('/colaboradores/{colaborador}/horas-extra', [PortalAsistenciaController::class, 'horasExtra'])->middleware('permiso:portal.horas_extra.ver');
                Route::get('/colaboradores/{colaborador}/permisos', [PortalAsistenciaController::class, 'permisos'])->middleware('permiso:portal.permisos.ver');
                Route::get('/colaboradores/{colaborador}/historial', [PortalAsistenciaController::class, 'historial'])->middleware('permiso:portal.asistencia.ver');
                Route::get('/incidencias', [PortalAsistenciaListadosController::class, 'incidencias'])->middleware('permiso:portal.asistencia.ver');
                Route::get('/horas-extra', [PortalAsistenciaListadosController::class, 'horasExtra'])->middleware('permiso:portal.horas_extra.ver');
                Route::get('/permisos', [PortalAsistenciaListadosController::class, 'permisos'])->middleware('permiso:portal.permisos.ver');
            });
        });
    });

    Route::get('/empresas', [EmpresaController::class, 'index']);
    Route::post('/empresas', [EmpresaController::class, 'store'])->middleware('permiso:empresas.crear');
    Route::put('/empresas/{empresa}', [EmpresaController::class, 'update'])->middleware('permiso:empresas.editar');
    Route::patch('/empresas/{empresa}/estado', [EmpresaController::class, 'actualizarEstado'])->middleware('permiso:empresas.editar');
    Route::put('/empresas/{empresa}/activar', [EmpresaController::class, 'activar']);
    Route::post('/empresas/{empresa}/logo', [EmpresaController::class, 'guardarLogo'])->middleware('permiso:empresas.editar');

    Route::get('/empresas/{empresa}/sedes', [SedeController::class, 'index']);
    Route::post('/empresas/{empresa}/sedes', [SedeController::class, 'store'])->middleware('permiso:sedes.crear');
    Route::put('/empresas/{empresa}/sedes/{sede}', [SedeController::class, 'update'])->middleware('permiso:sedes.editar');

    Route::get('/empresas/{empresa}/areas', [AreaController::class, 'index']);
    Route::post('/empresas/{empresa}/areas', [AreaController::class, 'store'])->middleware('permiso:areas.crear');
    Route::patch('/empresas/{empresa}/areas/{area}/responsable', [AreaController::class, 'asignarResponsable'])->middleware('permiso:areas.crear');

    Route::get('/empresas/{empresa}/reglas-tardanza', [ReglaDescuentoTardanzaController::class, 'index'])->middleware('permiso:empresas.editar');
    Route::post('/empresas/{empresa}/reglas-tardanza', [ReglaDescuentoTardanzaController::class, 'store'])->middleware('permiso:empresas.editar');
    Route::delete('/empresas/{empresa}/reglas-tardanza/{regla}', [ReglaDescuentoTardanzaController::class, 'destroy'])->middleware('permiso:empresas.editar');

    Route::get('/bancos', [BancoController::class, 'index']);
    Route::get('/empresas/{empresa}/cuentas-bancarias', [EmpresaCuentaBancariaController::class, 'index'])->middleware('permiso:empresas.editar');
    Route::post('/empresas/{empresa}/cuentas-bancarias', [EmpresaCuentaBancariaController::class, 'store'])->middleware('permiso:empresas.editar');
    Route::put('/empresas/{empresa}/cuentas-bancarias/{cuenta}', [EmpresaCuentaBancariaController::class, 'update'])->middleware('permiso:empresas.editar');
    Route::patch('/empresas/{empresa}/cuentas-bancarias/{cuenta}/estado', [EmpresaCuentaBancariaController::class, 'actualizarEstado'])->middleware('permiso:empresas.editar');

    Route::get('/roles', [RoleController::class, 'index'])->middleware('permiso:usuarios.ver');
    Route::get('/usuarios', [UsuarioController::class, 'index'])->middleware('permiso:usuarios.ver');
    Route::post('/usuarios', [UsuarioController::class, 'store'])->middleware('permiso:usuarios.crear');
    Route::put('/usuarios/{usuario}', [UsuarioController::class, 'update'])->middleware('permiso:usuarios.editar');
    Route::patch('/usuarios/{usuario}/rol', [UsuarioController::class, 'actualizarRol'])->middleware('permiso:usuarios.cambiar_rol');
    Route::patch('/usuarios/{usuario}/estado', [UsuarioController::class, 'actualizarEstado'])->middleware('permiso:usuarios.inactivar');
    Route::delete('/usuarios/{usuario}', [UsuarioController::class, 'destroy'])->middleware('permiso:usuarios.eliminar');

    Route::get('/parametros-laborales', [ParametroLaboralController::class, 'index'])->middleware('permiso:parametros_laborales.ver');
    Route::post('/parametros-laborales', [ParametroLaboralController::class, 'store'])->middleware('permiso:parametros_laborales.editar');
    Route::post('/parametros-laborales/inicializar', [ParametroLaboralController::class, 'inicializar'])->middleware('permiso:parametros_laborales.editar');
    Route::get('/parametros-laborales/{definicion}/historial', [ParametroLaboralController::class, 'historial'])->middleware('permiso:parametros_laborales.ver');

    Route::get('/afps', [AfpController::class, 'index']);
    Route::get('/conceptos-remuneracion', [ConceptoRemuneracionController::class, 'index'])->middleware('permiso:nominas.ver');
    Route::patch('/conceptos-remuneracion/{concepto}/codigo-plame', [ConceptoRemuneracionController::class, 'actualizarCodigoPlame'])->middleware('permiso:parametros_laborales.editar');
    Route::get('/conceptos-remuneracion/{concepto}/codigo-plame/historial', [ConceptoRemuneracionController::class, 'historialCodigoPlame'])->middleware('permiso:parametros_laborales.ver');
    Route::get('/conceptos-remuneracion/{concepto}/definiciones-plame', [ConceptoDefinicionPlameController::class, 'index'])->middleware('permiso:parametros_laborales.ver');
    Route::post('/conceptos-remuneracion/{concepto}/definiciones-plame', [ConceptoDefinicionPlameController::class, 'store'])->middleware('permiso:parametros_laborales.editar');
    Route::put('/concepto-definiciones-plame/{definicion}', [ConceptoDefinicionPlameController::class, 'update'])->middleware('permiso:parametros_laborales.editar');
    Route::get('/tramos-renta', [TramoRentaController::class, 'index'])->middleware('permiso:parametros_laborales.ver');

    // Catálogos SUNAT (Configuraciones → Nóminas) — capa de mapeo Agento →
    // SUNAT, reutiliza los mismos permisos que Parámetros Remunerativos.
    Route::get('/sunat/resumen', [SunatCatalogoController::class, 'resumen'])->middleware('permiso:parametros_laborales.ver');
    Route::get('/sunat/mapeos', [SunatCatalogoController::class, 'mapeos'])->middleware('permiso:parametros_laborales.ver');
    Route::put('/sunat/mapeos/{mapeo}', [SunatCatalogoController::class, 'actualizarMapeo'])->middleware('permiso:parametros_laborales.editar');
    Route::get('/tipos-ausencia', [TipoAusenciaController::class, 'index'])->middleware('permiso:parametros_laborales.ver');
    Route::put('/tipos-ausencia/{tipoAusencia}/codigo-sunat', [TipoAusenciaController::class, 'actualizarCodigoSunat'])->middleware('permiso:parametros_laborales.editar');
    Route::get('/comisiones-afp', [ComisionAfpController::class, 'index'])->middleware('permiso:comisiones_afp.ver');
    Route::post('/comisiones-afp', [ComisionAfpController::class, 'store'])->middleware('permiso:comisiones_afp.editar');
    Route::put('/comisiones-afp/{comision}', [ComisionAfpController::class, 'update'])->middleware('permiso:comisiones_afp.editar');
    Route::delete('/comisiones-afp/{comision}', [ComisionAfpController::class, 'destroy'])->middleware('permiso:comisiones_afp.editar');
    Route::post('/comisiones-afp/cargar-sbs', [ComisionAfpController::class, 'cargarSbs'])->middleware('permiso:comisiones_afp.editar');
    Route::get('/comisiones-afp/{afp}/historial', [ComisionAfpController::class, 'historial'])->middleware('permiso:comisiones_afp.ver');

    Route::get('/horarios', [HorarioController::class, 'index'])->middleware('permiso:horarios.ver');
    Route::post('/horarios', [HorarioController::class, 'store'])->middleware('permiso:horarios.crear');
    Route::put('/horarios/{horario}', [HorarioController::class, 'update'])->middleware('permiso:horarios.editar');
    Route::post('/horarios/{horario}/duplicar', [HorarioController::class, 'duplicar'])->middleware('permiso:horarios.crear');
    Route::patch('/horarios/{horario}/estado', [HorarioController::class, 'cambiarEstado'])->middleware('permiso:horarios.editar');
    Route::get('/horarios/plantilla-importacion', [HorarioController::class, 'plantillaImportacion'])->middleware('permiso:horarios.crear');
    Route::post('/horarios/importar/previsualizar', [HorarioController::class, 'previsualizarImportacion'])->middleware('permiso:horarios.crear');
    Route::post('/horarios/importar', [HorarioController::class, 'importar'])->middleware('permiso:horarios.crear');

    Route::get('/asistencia/resumen', [AsistenciaController::class, 'index'])->middleware('permiso:asistencia.ver');
    Route::get('/asistencia/colaboradores', [AsistenciaController::class, 'colaboradores'])->middleware('permiso:asistencia.ver');
    Route::get('/asistencia/reporte-colaboradores/excel', [AsistenciaController::class, 'reporteColaboradoresExcel'])->middleware('permiso:asistencia.ver');
    Route::get('/asistencia/colaboradores/{colaborador}', [AsistenciaController::class, 'colaborador'])->middleware('permiso:asistencia.ver');
    Route::get('/asistencia/permisos', [AsistenciaController::class, 'permisos'])->middleware('permiso:asistencia.ver');
    Route::post('/asistencia/permisos', [AsistenciaController::class, 'guardarPermiso'])->middleware('permiso:asistencia.permisos');
    Route::patch('/asistencia/permisos/{permiso}', [AsistenciaController::class, 'resolverPermiso'])->middleware('permiso:asistencia.permisos');
    Route::get('/asistencia/gestiones-area', [AsistenciaController::class, 'gestionesArea'])->middleware('permiso:asistencia.ver');
    Route::post('/asistencia/gestiones-area', [AsistenciaController::class, 'guardarGestionArea'])->middleware('permiso:asistencia.gestiones_area');
    Route::post('/asistencia/importar', [AsistenciaController::class, 'importarMarcaciones'])->middleware('permiso:asistencia.importar');
    Route::post('/asistencia/importar/previsualizar', [AsistenciaController::class, 'previsualizarImportacion'])->middleware('permiso:asistencia.importar');
    Route::get('/asistencia/marcaciones-no-asociadas', [AsistenciaController::class, 'marcacionesNoAsociadas'])->middleware('permiso:asistencia.ver');
    Route::post('/asistencia/marcaciones-no-asociadas/{colaborador}/asociar', [AsistenciaController::class, 'asociarPersonId'])->middleware('permiso:asistencia.importar');
    Route::post('/asistencia/reprocesar', [AsistenciaController::class, 'reprocesar'])->middleware('permiso:asistencia.procesar');
    Route::get('/asistencia/dias-ajustados', [AsistenciaController::class, 'diasAjustados'])->middleware('permiso:asistencia.procesar');
    Route::get('/asistencia/planificacion', [AsistenciaController::class, 'planificacion'])->middleware('permiso:asistencia.ver');
    Route::put('/asistencia/planificacion', [AsistenciaController::class, 'guardarPlanificacion'])->middleware('permiso:asistencia.incidencias');
    Route::put('/asistencia/planificacion/masivo', [AsistenciaController::class, 'guardarPlanificacionMasivo'])->middleware('permiso:asistencia.incidencias');
    Route::get('/asistencia/incidencias', [AsistenciaController::class, 'incidencias'])->middleware('permiso:asistencia.ver');
    Route::patch('/asistencia/incidencias/{incidencia}', [AsistenciaController::class, 'resolverIncidencia'])->middleware('permiso:asistencia.incidencias');
    Route::patch('/asistencia/incidencias/{incidencia}/permiso', [AsistenciaController::class, 'resolverIncidenciaConPermiso'])->middleware('permiso:asistencia.incidencias');
    Route::patch('/asistencia/incidencias/{incidencia}/clasificar-dia', [AsistenciaController::class, 'clasificarDiaSinRol'])->middleware('permiso:asistencia.incidencias');
    Route::patch('/asistencia/incidencias/{incidencia}/resolver-trabajo-descanso', [AsistenciaController::class, 'resolverTrabajoEnDescanso'])->middleware('permiso:asistencia.incidencias');
    Route::patch('/asistencia/incidencias/{incidencia}/vincular-salida-siguiente', [AsistenciaController::class, 'vincularSalidaDiaSiguiente'])->middleware('permiso:asistencia.incidencias');
    Route::patch('/asistencia/incidencias', [AsistenciaController::class, 'resolverIncidenciasMasivo'])->middleware('permiso:asistencia.incidencias');
    Route::patch('/asistencia/resultados/{resultado}', [AsistenciaController::class, 'editarDia'])->middleware('permiso:asistencia.incidencias');
    Route::get('/asistencia/horarios-excepcionales', [AsistenciaController::class, 'horariosExcepcionales'])->middleware('permiso:asistencia.ver');
    Route::get('/asistencia/horas-extra', [AsistenciaController::class, 'horasExtra'])->middleware('permiso:asistencia.ver');
    Route::get('/asistencia/horas-extra/excel', [AsistenciaController::class, 'horasExtraExcel'])->middleware('permiso:asistencia.ver');
    Route::get('/asistencia/horas-extra/colaboradores', [AsistenciaController::class, 'colaboradoresConHorasExtra'])->middleware('permiso:asistencia.ver');
    Route::patch('/asistencia/horas-extra/{horaExtra}', [AsistenciaController::class, 'resolverHoraExtra'])->middleware('permiso:asistencia.horas_extra');
    Route::patch('/asistencia/horas-extra', [AsistenciaController::class, 'resolverHorasExtraMasivo'])->middleware('permiso:asistencia.horas_extra');
    Route::patch('/asistencia/gestiones-area/{solicitud}', [AsistenciaController::class, 'resolverGestionArea'])->middleware('permiso:asistencia.gestiones_area');
    Route::get('/asistencia/importaciones', [AsistenciaController::class, 'importaciones'])->middleware('permiso:asistencia.ver');
    Route::get('/asistencia/periodos', [AsistenciaController::class, 'periodos'])->middleware('permiso:asistencia.ver');
    Route::post('/asistencia/periodos', [AsistenciaController::class, 'guardarPeriodo'])->middleware('permiso:asistencia.periodos');
    Route::patch('/asistencia/periodos/{periodo}', [AsistenciaController::class, 'transicionarPeriodo'])->middleware('permiso:asistencia.periodos');
    Route::get('/asistencia/periodos/{periodo}/estado-cobertura', [AsistenciaController::class, 'estadoCoberturaPeriodo'])->middleware('permiso:asistencia.ver');
    Route::post('/asistencia/periodos/{periodo}/verificar', [AsistenciaController::class, 'verificarPeriodo'])->middleware('permiso:asistencia.periodos');
    Route::get('/asistencia/auditoria', [AsistenciaController::class, 'auditoria'])->middleware('permiso:asistencia.ver');

    // Control de Acceso — kiosco de marcación por carnet/código de barras.
    Route::post('/control-acceso/escanear', [ControlAccesoController::class, 'escanear'])->middleware('permiso:control_acceso.marcar');
    // "Olvidó su carnet": el vigilante busca, ve la foto y confirma
    // manualmente — mismo permiso que escanear, ninguno de colaboradores.*.
    Route::get('/control-acceso/colaboradores', [ControlAccesoController::class, 'buscarColaboradores'])->middleware('permiso:control_acceso.marcar');
    Route::get('/control-acceso/colaboradores/{colaborador}/foto', [ControlAccesoController::class, 'fotoColaborador'])->middleware('permiso:control_acceso.marcar');
    Route::post('/control-acceso/colaboradores/{colaborador}/marcar-manual', [ControlAccesoController::class, 'marcarManual'])->middleware('permiso:control_acceso.marcar');

    Route::get('/colaboradores', [ColaboradorController::class, 'index'])->middleware('permiso:colaboradores.ver');
    Route::get('/colaboradores/exportar', [ColaboradorController::class, 'exportar'])->middleware('permiso:colaboradores.ver');
    Route::post('/colaboradores', [ColaboradorController::class, 'store'])->middleware('permiso:colaboradores.crear');
    Route::get('/colaboradores/calendario-defecto', [ColaboradorController::class, 'calendarioDefecto'])->middleware('permiso:colaboradores.crear');
    Route::get('/colaboradores/rotativos-sin-rol', [ColaboradorController::class, 'rotativosSinRol'])->middleware('permiso:colaboradores.ver');
    Route::get('/colaboradores/plantilla-importacion', [ColaboradorController::class, 'plantillaImportacion'])->middleware('permiso:colaboradores.crear');
    Route::post('/colaboradores/importar/previsualizar', [ColaboradorController::class, 'previsualizarImportacion'])->middleware('permiso:colaboradores.crear');
    Route::post('/colaboradores/importar', [ColaboradorController::class, 'importarColaboradores'])->middleware('permiso:colaboradores.crear');
    Route::get('/colaboradores/{colaborador}', [ColaboradorController::class, 'show'])->middleware('permiso:colaboradores.ver');
    Route::get('/colaboradores/{colaborador}/calendario', [ColaboradorController::class, 'calendarioDelMes'])->middleware('permiso:colaboradores.editar');
    Route::put('/colaboradores/{colaborador}/calendario', [ColaboradorController::class, 'actualizarCalendario'])->middleware('permiso:colaboradores.editar');
    Route::put('/colaboradores/{colaborador}/horario', [ColaboradorController::class, 'actualizarHorario'])->middleware('permiso:colaboradores.editar');
    Route::put('/colaboradores/{colaborador}/remuneracion', [ColaboradorController::class, 'actualizarRemuneracion'])->middleware('permiso:colaboradores.editar');
    Route::put('/colaboradores/{colaborador}/configuracion-nomina', [ColaboradorController::class, 'actualizarConfiguracionNomina'])->middleware('permiso:nominas.gestionar_ciclos');
    Route::put('/colaboradores/{colaborador}', [ColaboradorController::class, 'update'])->middleware('permiso:colaboradores.editar');
    Route::patch('/colaboradores/{colaborador}/cesar', [ColaboradorController::class, 'cesar'])->middleware('permiso:colaboradores.cesar');
    // Bandeja de RR. HH.: solicitudes de cese enviadas desde el Portal de Empresa.
    Route::get('/solicitudes-cese', [SolicitudCeseController::class, 'index'])->middleware('permiso:colaboradores.cesar');
    Route::get('/solicitudes-cese/{solicitud}', [SolicitudCeseController::class, 'show'])->whereNumber('solicitud')->middleware('permiso:colaboradores.cesar');
    Route::patch('/solicitudes-cese/{solicitud}/decision', [SolicitudCeseController::class, 'resolver'])->whereNumber('solicitud')->middleware('permiso:colaboradores.cesar');
    Route::post('/solicitudes-cese/{solicitud}/ejecutar', [SolicitudCeseController::class, 'ejecutar'])->whereNumber('solicitud')->middleware('permiso:colaboradores.cesar');
    Route::get('/solicitudes-cese/{solicitud}/evidencias/{evidencia}', [SolicitudCeseController::class, 'evidencia'])
        ->whereNumber(['solicitud', 'evidencia'])->middleware('permiso:colaboradores.cesar');
    Route::patch('/colaboradores/{colaborador}/reactivar', [ColaboradorController::class, 'reactivar'])->middleware('permiso:colaboradores.cesar');
    Route::post('/colaboradores/{colaborador}/reingreso', [ColaboradorController::class, 'reingresar'])->middleware('permiso:colaboradores.crear');
    Route::post('/colaboradores/{colaborador}/suspension-renta-4ta', [ColaboradorController::class, 'confirmarSuspensionRenta4ta'])->middleware('permiso:nominas.gestionar_ciclos');
    Route::get('/colaboradores/{colaborador}/vacacion-movimientos', [VacacionMovimientoController::class, 'index'])->middleware('permiso:colaboradores.ver');
    Route::post('/colaboradores/{colaborador}/vacacion-movimientos', [VacacionMovimientoController::class, 'store'])->middleware('permiso:colaboradores.editar');
    Route::delete('/colaboradores/{colaborador}/vacacion-movimientos/{movimiento}', [VacacionMovimientoController::class, 'destroy'])->middleware('permiso:colaboradores.editar');
    Route::delete('/colaboradores/{colaborador}', [ColaboradorController::class, 'destroy'])->middleware('permiso:colaboradores.eliminar');
    Route::patch('/colaboradores/{colaborador}/restaurar', [ColaboradorController::class, 'restaurar'])->middleware('empresa.admin');
    Route::post('/colaboradores/{colaborador}/documentos', [ColaboradorController::class, 'guardarDocumento'])->middleware('permiso:colaboradores.editar');
    Route::get('/colaboradores/{colaborador}/documentos/{documento}', [ColaboradorController::class, 'verDocumento'])->middleware('permiso:colaboradores.ver');
    Route::post('/colaboradores/{colaborador}/foto-perfil', [ColaboradorController::class, 'guardarFotoPerfil'])->middleware('permiso:colaboradores.editar');
    Route::get('/colaboradores/{colaborador}/foto-perfil', [ColaboradorController::class, 'verFotoPerfil'])->middleware('permiso:colaboradores.ver');
    Route::post('/colaboradores/fotos-perfil/importar-masivo', [ColaboradorController::class, 'importarFotosPerfilMasivo'])->middleware('permiso:colaboradores.editar');

    Route::get('/ciclos-remunerativos', [CicloRemunerativoController::class, 'index'])->middleware('permiso:nominas.ver');
    Route::get('/ciclos-remunerativos-resumen-contable', [CicloRemunerativoController::class, 'resumenContable'])->middleware('permiso:nominas.ver');
    Route::get('/ciclos-remunerativos-reporte-ejecutivo/excel', [CicloRemunerativoController::class, 'exportarReporteEjecutivoExcel'])->middleware('permiso:nominas.ver');
    Route::get('/ciclos-remunerativos-reporte-ejecutivo/datos', [CicloRemunerativoController::class, 'datosReporteEjecutivo'])->middleware('permiso:nominas.ver');
    Route::post('/ciclos-remunerativos', [CicloRemunerativoController::class, 'store'])->middleware('permiso:nominas.gestionar_ciclos');
    Route::get('/ciclos-remunerativos-por-empresa', [CicloRemunerativoController::class, 'porEmpresa'])->middleware('permiso:nominas.ver');
    Route::post('/ciclos-remunerativos-por-empresa', [CicloRemunerativoController::class, 'generarPorEmpresa'])->middleware('permiso:nominas.gestionar_ciclos');
    Route::put('/ciclos-remunerativos/{ciclo}', [CicloRemunerativoController::class, 'actualizar'])->middleware('permiso:nominas.gestionar_ciclos');
    Route::patch('/ciclos-remunerativos/{ciclo}/corte-asistencia', [CicloRemunerativoController::class, 'actualizarCorteAsistencia'])->middleware('permiso:nominas.gestionar_ciclos');
    Route::delete('/ciclos-remunerativos/{ciclo}', [CicloRemunerativoController::class, 'eliminar'])->middleware('permiso:nominas.gestionar_ciclos');
    Route::post('/ciclos-remunerativos/{ciclo}/calcular', [CicloRemunerativoController::class, 'calcular'])->middleware('permiso:nominas.calcular');
    Route::get('/ciclos-remunerativos/{ciclo}/estado-calculo', [CicloRemunerativoController::class, 'estadoCalculo'])->middleware('permiso:nominas.ver');
    Route::get('/ciclos-remunerativos/{ciclo}/incidencias-pendientes-cierre', [CicloRemunerativoController::class, 'incidenciasPendientesCierre'])->middleware('permiso:nominas.cerrar_periodo');
    Route::patch('/ciclos-remunerativos/{ciclo}/incidencias-pendientes-cierre/{incidencia}', [CicloRemunerativoController::class, 'resolverIncidenciaPendienteCierre'])->middleware('permiso:asistencia.incidencias');
    Route::patch('/ciclos-remunerativos/{ciclo}/cerrar', [CicloRemunerativoController::class, 'cerrar'])->middleware('permiso:nominas.cerrar_periodo');
    Route::patch('/ciclos-remunerativos/{ciclo}/reabrir', [CicloRemunerativoController::class, 'reabrir'])->middleware('permiso:nominas.cerrar_periodo');
    Route::patch('/ciclos-remunerativos/{ciclo}/marcar-pagado', [CicloRemunerativoController::class, 'marcarPagado'])->middleware('permiso:nominas.pagar');
    Route::get('/ciclos-remunerativos/{ciclo}/planilla/excel', [CicloRemunerativoController::class, 'exportarPlanillaExcel'])->middleware('permiso:nominas.ver');
    Route::get('/ciclos-remunerativos/{ciclo}/planilla-pagada/excel', [CicloRemunerativoController::class, 'exportarPlanillaPagadaExcel'])->middleware('permiso:nominas.ver');
    Route::get('/ciclos-remunerativos/{ciclo}/plame-validacion', [CicloRemunerativoController::class, 'validarPlame'])->middleware('permiso:nominas.ver');
    Route::post('/ciclos-remunerativos/{ciclo}/plame/exportar/planilla', [CicloRemunerativoController::class, 'exportarPlamePlanilla'])->middleware('permiso:nominas.ver');
    Route::post('/ciclos-remunerativos/{ciclo}/plame/exportar/rh', [CicloRemunerativoController::class, 'exportarPlameRh'])->middleware('permiso:nominas.ver');
    Route::post('/ciclos-remunerativos/{ciclo}/plame/exportar/completo', [CicloRemunerativoController::class, 'exportarPlameCompleto'])->middleware('permiso:nominas.ver');
    Route::post('/ciclos-remunerativos/{ciclo}/comprobantes-rh/importar', [CicloRemunerativoController::class, 'importarComprobantesRh'])->middleware('permiso:nominas.gestionar_ciclos');
    Route::get('/ciclos-remunerativos/{ciclo}/afpnet-validacion', [CicloRemunerativoController::class, 'validarAfpNet'])->middleware('permiso:nominas.ver');
    Route::post('/ciclos-remunerativos/{ciclo}/afpnet/exportar/excel', [CicloRemunerativoController::class, 'exportarAfpNetExcel'])->middleware('permiso:nominas.ver');
    Route::post('/ciclos-remunerativos/{ciclo}/afpnet/exportar/txt', [CicloRemunerativoController::class, 'exportarAfpNetTxt'])->middleware('permiso:nominas.ver');
    Route::post('/ciclos-remunerativos/{ciclo}/telecredito-bcp/validacion', [CicloRemunerativoController::class, 'validarTelecreditoBcp'])->middleware('permiso:nominas.ver');
    Route::post('/ciclos-remunerativos/{ciclo}/telecredito-bcp/exportar', [CicloRemunerativoController::class, 'exportarTelecreditoBcp'])->middleware('permiso:nominas.telecredito_exportar');
    Route::post('/ciclos-remunerativos/{ciclo}/bbva-netcash/validacion', [CicloRemunerativoController::class, 'validarBbvaNetCash'])->middleware('permiso:nominas.ver');
    Route::post('/ciclos-remunerativos/{ciclo}/bbva-netcash/exportar', [CicloRemunerativoController::class, 'exportarBbvaNetCash'])->middleware('permiso:nominas.bbva_netcash_exportar');
    Route::get('/planilla/previsualizar', [BoletaController::class, 'previsualizar'])->middleware('permiso:nominas.ver');
    Route::get('/planilla/previsualizar/excel', [BoletaController::class, 'previsualizarExcel'])->middleware('permiso:nominas.ver');
    Route::get('/planilla/previsualizar/datos-reporte', [BoletaController::class, 'previsualizarDatosReporte'])->middleware('permiso:nominas.ver');
    Route::get('/ciclos-remunerativos/{ciclo}/boletas', [BoletaController::class, 'index'])->middleware('permiso:nominas.ver');
    Route::post('/ciclos-remunerativos/{ciclo}/colaboradores/{colaborador}/horas-extra-manuales', [BoletaController::class, 'registrarHorasExtraManual'])->middleware('permiso:nominas.calcular');
    Route::get('/ciclos-remunerativos/{ciclo}/boletas-exportables/ids', [BoletaController::class, 'idsExportables'])->middleware('permiso:nominas.ver');
    Route::post('/ciclos-remunerativos/{ciclo}/boletas/imprimir-masivo', [BoletaController::class, 'imprimirMasivo'])->middleware('permiso:nominas.ver');
    Route::get('/ciclos-remunerativos/{ciclo}/resumen', [BoletaController::class, 'resumen'])->middleware('permiso:nominas.ver');
    Route::get('/ciclos-remunerativos/{ciclo}/dashboard', [BoletaController::class, 'dashboard'])->middleware('permiso:nominas.ver');
    Route::get('/ciclos-remunerativos/{ciclo}/revision-legal', [BoletaController::class, 'revisionLegal'])->middleware('permiso:nominas.ver');
    Route::get('/ciclos-remunerativos/{ciclo}/aportes-previsionales', [BoletaController::class, 'aportesPrevisionales'])->middleware('permiso:nominas.ver');
    Route::get('/beneficios-sociales/estados', [BeneficioSocialController::class, 'estados'])->middleware('permiso:nominas.ver');
    Route::get('/beneficios-sociales/resumen', [BeneficioSocialController::class, 'resumen'])->middleware('permiso:nominas.ver');
    Route::post('/beneficios-sociales/calcular', [BeneficioSocialController::class, 'calcular'])->middleware('permiso:nominas.calcular');
    Route::patch('/beneficios-sociales/{beneficio}/pagar', [BeneficioSocialController::class, 'marcarPagado'])->middleware('permiso:nominas.pagar');
    Route::post('/beneficios-sociales/detalles/{detalle}/depositos', [BeneficioSocialController::class, 'registrarDeposito'])->middleware('permiso:nominas.pagar');
    Route::post('/beneficios-sociales/detalles/{detalle}/depositos-cts', [BeneficioSocialController::class, 'registrarDepositoCts'])->middleware('permiso:nominas.pagar');
    // TXT del banco para pagar la gratificación calculada (cuenta de haberes de cada colaborador).
    Route::post('/beneficios-sociales/{beneficio}/gratificacion/telecredito-bcp/exportar', [BeneficioSocialController::class, 'exportarTxtGratificacionBcp'])->middleware('permiso:nominas.telecredito_exportar');
    Route::post('/beneficios-sociales/{beneficio}/gratificacion/bbva-netcash/exportar', [BeneficioSocialController::class, 'exportarTxtGratificacionBbva'])->middleware('permiso:nominas.bbva_netcash_exportar');
    // Horas extra y comisiones pagadas fuera de las planillas de Agento (promedio de la gratificación).
    Route::get('/beneficios-sociales/variables-fuera-planilla', [BeneficioSocialController::class, 'variablesFueraPlanilla'])->middleware('permiso:nominas.ver');
    Route::post('/beneficios-sociales/variables-fuera-planilla', [BeneficioSocialController::class, 'registrarVariableFueraPlanilla'])->middleware('permiso:nominas.calcular');
    Route::delete('/beneficios-sociales/variables-fuera-planilla/{variable}', [BeneficioSocialController::class, 'eliminarVariableFueraPlanilla'])->middleware('permiso:nominas.calcular');
    // CTS histórica: el Excel de RR.HH. del primer semestre sin data previa en Agento.
    Route::post('/beneficios-sociales/cts/excel/previsualizar', [CtsController::class, 'previsualizarExcel'])->middleware('permiso:nominas.calcular');
    Route::post('/beneficios-sociales/cts/excel', [CtsController::class, 'importarExcel'])->middleware('permiso:nominas.calcular');
    Route::post('/beneficios-sociales/{beneficio}/cts/depositos', [CtsController::class, 'registrarDepositos'])->middleware('permiso:nominas.pagar');
    Route::get('/beneficios-sociales/detalles/{detalle}/boleta-cts', [CtsController::class, 'boleta'])->middleware('permiso:nominas.ver');
    Route::post('/beneficios-sociales/{beneficio}/cts/boletas', [CtsController::class, 'boletas'])->middleware('permiso:nominas.ver');
    Route::post('/beneficios-sociales/{beneficio}/cts/envio-correo/previsualizar', [CtsController::class, 'previsualizarEnvio'])->middleware('permiso:nominas.pagar');
    Route::post('/beneficios-sociales/{beneficio}/cts/envio-correo', [CtsController::class, 'enviar'])->middleware('permiso:nominas.pagar');
    Route::post('/beneficios-sociales/{beneficio}/cts/txt-bbva/validacion', [CtsController::class, 'validarTxtBbva'])->middleware('permiso:nominas.ver');
    // Mismo permiso que el TXT de haberes BBVA: el archivo mueve dinero al cargarse en el banco.
    Route::post('/beneficios-sociales/{beneficio}/cts/txt-bbva', [CtsController::class, 'exportarTxtBbva'])->middleware('permiso:nominas.bbva_netcash_exportar');
    Route::get('/liquidaciones-cese', [LiquidacionCeseController::class, 'index'])->middleware('permiso:nominas.ver');
    Route::get('/liquidaciones-cese/pendientes', [LiquidacionCeseController::class, 'pendientes'])->middleware('permiso:nominas.ver');
    Route::get('/liquidaciones-cese/catalogo', [LiquidacionCeseController::class, 'catalogo'])->middleware('permiso:nominas.ver');
    Route::match(['get', 'post'], '/liquidaciones-cese/propuesta/{colaborador}', [LiquidacionCeseController::class, 'propuesta'])->middleware('permiso:nominas.calcular');
    Route::post('/liquidaciones-cese', [LiquidacionCeseController::class, 'store'])->middleware('permiso:nominas.calcular');
    Route::get('/liquidaciones-cese/{liquidacion}', [LiquidacionCeseController::class, 'show'])->middleware('permiso:nominas.ver');
    Route::patch('/liquidaciones-cese/{liquidacion}/aprobar', [LiquidacionCeseController::class, 'aprobar'])->middleware('permiso:nominas.aprobar');
    Route::patch('/liquidaciones-cese/{liquidacion}/pagar', [LiquidacionCeseController::class, 'pagar'])->middleware('permiso:nominas.pagar');
    Route::patch('/liquidaciones-cese/{liquidacion}/anular', [LiquidacionCeseController::class, 'anular'])->middleware('permiso:nominas.aprobar');
    Route::get('/nominas/importaciones-historicas', [NominaImportacionHistoricaController::class, 'index'])->middleware('permiso:nominas.ver');
    Route::post('/nominas/importaciones-historicas', [NominaImportacionHistoricaController::class, 'importar'])->middleware('permiso:nominas.gestionar_ciclos');
    Route::get('/nominas/importaciones-historicas/{importacion}', [NominaImportacionHistoricaController::class, 'show'])->middleware('permiso:nominas.ver');
    Route::patch('/nominas/importaciones-historicas/{importacion}/detalles/{detalle}', [NominaImportacionHistoricaController::class, 'corregirDetalle'])->middleware('permiso:nominas.gestionar_ciclos');
    Route::patch('/nominas/importaciones-historicas/{importacion}/detalles/{detalle}/confirmar-cts', [NominaImportacionHistoricaController::class, 'confirmarCtsDepositada'])->middleware('permiso:nominas.aprobar');
    Route::patch('/nominas/importaciones-historicas/{importacion}/detalles/{detalle}/confirmar-gratificacion', [NominaImportacionHistoricaController::class, 'confirmarGratificacionPagada'])->middleware('permiso:nominas.aprobar');
    Route::patch('/nominas/importaciones-historicas/{importacion}/detalles/{detalle}/marcar-ignorado', [NominaImportacionHistoricaController::class, 'marcarIgnorado'])->middleware('permiso:nominas.gestionar_ciclos');
    Route::patch('/nominas/importaciones-historicas/{importacion}/aprobar', [NominaImportacionHistoricaController::class, 'aprobar'])->middleware('permiso:nominas.aprobar');
    Route::post('/nominas/importaciones-historicas/{importacion}/aplicar', [NominaImportacionHistoricaController::class, 'aplicar'])->middleware('permiso:nominas.aprobar');
    Route::get('/boletas/{boleta}/incidencias-pendientes-aprobar', [BoletaController::class, 'incidenciasPendientesAprobar'])->middleware('permiso:nominas.aprobar');
    Route::patch('/boletas/{boleta}/aprobar', [BoletaController::class, 'aprobar'])->middleware('permiso:nominas.aprobar');
    Route::post('/boletas/{boleta}/recalcular', [BoletaController::class, 'recalcular'])->middleware('permiso:nominas.calcular');
    Route::post('/ciclos-remunerativos/{ciclo}/boletas/incidencias-pendientes-aprobar-masivo', [BoletaController::class, 'incidenciasPendientesAprobarMasivo'])->middleware('permiso:nominas.aprobar');
    Route::post('/ciclos-remunerativos/{ciclo}/boletas/envio-correo/previsualizar', [EnvioBoletaController::class, 'previsualizar'])->middleware('permiso:nominas.aprobar');
    Route::post('/ciclos-remunerativos/{ciclo}/boletas/envio-correo', [EnvioBoletaController::class, 'enviar'])->middleware('permiso:nominas.aprobar');
    Route::patch('/ciclos-remunerativos/{ciclo}/boletas/aprobar-masivo', [BoletaController::class, 'aprobarMasivo'])->middleware('permiso:nominas.aprobar');
    Route::patch('/boletas/{boleta}/pagar', [BoletaController::class, 'marcarPagada'])->middleware('permiso:nominas.pagar');
    Route::patch('/ciclos-remunerativos/{ciclo}/boletas/pagar-masivo', [BoletaController::class, 'pagarMasivo'])->middleware('permiso:nominas.pagar');
    Route::get('/boletas/{boleta}', [BoletaController::class, 'show'])->middleware('permiso:nominas.ver');
    Route::patch('/boletas/{boleta}/comprobante-rh', [BoletaController::class, 'guardarComprobanteRh'])->middleware('permiso:nominas.gestionar_ciclos');
    Route::get('/ciclos-remunerativos/{ciclo}/complementarias', [PlanillaComplementariaController::class, 'index'])->middleware('permiso:nominas.ver');
    Route::get('/ciclos-remunerativos/{ciclo}/complementarias/excel', [PlanillaComplementariaController::class, 'exportarExcel'])->middleware('permiso:nominas.ver');
    Route::get('/ciclos-remunerativos/{ciclo}/complementarias/comisiones-horas-extra/excel', [PlanillaComplementariaController::class, 'exportarComisionesHorasExtraExcel'])->middleware('permiso:nominas.ver');
    Route::get('/ciclos-remunerativos/{ciclo}/complementarias/descansos-semanales',[PlanillaComplementariaController::class, 'descansosSemanales'])->middleware('permiso:nominas.calcular');
    Route::post('/ciclos-remunerativos/{ciclo}/complementarias/descansos-semanales', [PlanillaComplementariaController::class, 'reintegrarDescansosSemanales'])->middleware('permiso:nominas.calcular');
    Route::get('/ciclos-remunerativos/{ciclo}/complementarias/descuentos', [PlanillaComplementariaController::class, 'descuentos'])->middleware('permiso:nominas.calcular');
    Route::post('/ciclos-remunerativos/{ciclo}/complementarias/reintegrar-descuentos', [PlanillaComplementariaController::class, 'reintegrarDescuentos'])->middleware('permiso:nominas.calcular');
    Route::post('/ciclos-remunerativos/{ciclo}/complementarias/comisiones', [PlanillaComplementariaController::class, 'comisiones'])->middleware('permiso:nominas.calcular');
    // «Generar comisiones»: a la boleta si el ciclo está calculado, a una complementaria si está pagado.
    Route::get('/ciclos-remunerativos/{ciclo}/comisiones/candidatos', [ComisionesController::class, 'candidatos'])->middleware('permiso:nominas.calcular');
    Route::post('/ciclos-remunerativos/{ciclo}/comisiones', [ComisionesController::class, 'generar'])->middleware('permiso:nominas.calcular');
    Route::get('/ciclos-remunerativos/{ciclo}/complementarias/feriados-historicos', [PlanillaComplementariaController::class, 'feriadosDisponibles'])->middleware('permiso:nominas.calcular');
    Route::get('/ciclos-remunerativos/{ciclo}/complementarias/horas-extra-pendientes', [PlanillaComplementariaController::class, 'horasExtraPendientes'])->middleware('permiso:nominas.calcular');
    Route::post('/ciclos-remunerativos/{ciclo}/complementarias/horas-extra', [PlanillaComplementariaController::class, 'crearConHorasExtra'])->middleware('permiso:nominas.calcular');
    Route::get('/ciclos-remunerativos/{ciclo}/complementarias/colaboradores-por-asistencia', [PlanillaComplementariaController::class, 'colaboradoresPorAsistencia'])->middleware('permiso:nominas.calcular');
    Route::get('/ciclos-remunerativos/{ciclo}/complementarias/bono-asistencia/excel', [PlanillaComplementariaController::class, 'exportarBonoExcel'])->middleware('permiso:nominas.calcular');
    Route::post('/ciclos-remunerativos/{ciclo}/complementarias/bono-asistencia/excel', [PlanillaComplementariaController::class, 'importarBonoExcel'])->middleware('permiso:nominas.calcular');
    Route::post('/ciclos-remunerativos/{ciclo}/complementarias/bono-por-asistencia', [PlanillaComplementariaController::class, 'aplicarBonoPorAsistencia'])->middleware('permiso:nominas.calcular');
    Route::post('/ciclos-remunerativos/{ciclo}/complementarias', [PlanillaComplementariaController::class, 'store'])->middleware('permiso:nominas.calcular');
    Route::post('/ciclos-remunerativos/{ciclo}/complementarias/regularizacion-feriado-historico', [PlanillaComplementariaController::class, 'regularizarFeriadoHistorico'])->middleware('permiso:nominas.calcular');
    Route::post('/planillas-complementarias-detalles/{detalle}/conceptos', [PlanillaComplementariaController::class, 'agregarConcepto'])->middleware('permiso:nominas.calcular');
    Route::delete('/planillas-complementarias-detalles/{detalle}/conceptos/{lineaId}', [PlanillaComplementariaController::class, 'eliminarConcepto'])->middleware('permiso:nominas.calcular');
    Route::get('/planillas-complementarias/{complementaria}/colaboradores-disponibles', [PlanillaComplementariaController::class, 'colaboradoresDisponibles'])->middleware('permiso:nominas.calcular');
    Route::post('/planillas-complementarias/{complementaria}/colaboradores', [PlanillaComplementariaController::class, 'agregarColaboradores'])->middleware('permiso:nominas.calcular');
    Route::post('/planillas-complementarias/{complementaria}/horas-extra', [PlanillaComplementariaController::class, 'agregarHorasExtra'])->middleware('permiso:nominas.calcular');
    Route::delete('/planillas-complementarias/{complementaria}', [PlanillaComplementariaController::class, 'eliminar'])->middleware('permiso:nominas.calcular');
    Route::patch('/planillas-complementarias/{complementaria}/reabrir', [PlanillaComplementariaController::class, 'reabrir'])->middleware('permiso:nominas.aprobar');
    Route::patch('/planillas-complementarias/{complementaria}/aprobar', [PlanillaComplementariaController::class, 'aprobar'])->middleware('permiso:nominas.aprobar');
    Route::patch('/planillas-complementarias/{complementaria}/pagar', [PlanillaComplementariaController::class, 'pagar'])->middleware('permiso:nominas.pagar');
    Route::post('/planillas-complementarias/{complementaria}/telecredito-bcp/exportar', [PlanillaComplementariaController::class, 'exportarBcp'])->middleware('permiso:nominas.telecredito_exportar');
    Route::post('/planillas-complementarias/{complementaria}/bbva-netcash/exportar', [PlanillaComplementariaController::class, 'exportarBbva'])->middleware('permiso:nominas.bbva_netcash_exportar');
    Route::post('/ciclos-remunerativos/{ciclo}/complementarias/telecredito-bcp/exportar-masivo', [PlanillaComplementariaController::class, 'exportarBcpMasivo'])->middleware('permiso:nominas.telecredito_exportar');
    Route::post('/ciclos-remunerativos/{ciclo}/complementarias/bbva-netcash/exportar-masivo', [PlanillaComplementariaController::class, 'exportarBbvaMasivo'])->middleware('permiso:nominas.bbva_netcash_exportar');

    // Pago masivo de planilla: un lote con boletas aprobadas de varias empresas
    // y ciclos, archivos por banco y confirmación con constancia. Ver PagoMasivoService.
    Route::get('/pagos-masivos/preparar', [PagoMasivoController::class, 'preparar'])->middleware('permiso:nominas.pagar');
    Route::get('/pagos-masivos', [PagoMasivoController::class, 'index'])->middleware('permiso:nominas.ver');
    Route::post('/pagos-masivos', [PagoMasivoController::class, 'store'])->middleware(['permiso:nominas.pagar', 'throttle:20,1']);
    Route::get('/pagos-masivos/{lote}', [PagoMasivoController::class, 'show'])->middleware('permiso:nominas.ver');
    Route::get('/pagos-masivos/{lote}/archivos/{archivo}', [PagoMasivoController::class, 'descargarArchivo'])->middleware('permiso:nominas.pagar');
    Route::get('/pagos-masivos/{lote}/zip', [PagoMasivoController::class, 'descargarZip'])->middleware('permiso:nominas.pagar');
    Route::post('/pagos-masivos/{lote}/confirmar', [PagoMasivoController::class, 'confirmar'])->middleware('permiso:nominas.pagar');
    Route::patch('/pagos-masivos/{lote}/anular', [PagoMasivoController::class, 'anular'])->middleware('permiso:nominas.pagar');
    Route::get('/pagos-masivos/{lote}/comprobante', [PagoMasivoController::class, 'comprobante'])->middleware('permiso:nominas.ver');

    // Pagos semanales de motorizados enviados por Zazu (lote aparte del ciclo
    // mensual). Ver PagoSemanalZazuService.
    Route::get('/pagos-semanales', [PagoSemanalZazuController::class, 'index'])->middleware('permiso:nominas.ver');
    Route::get('/pagos-semanales/{lote}', [PagoSemanalZazuController::class, 'show'])->middleware('permiso:nominas.ver');
    Route::get('/pagos-semanales/{lote}/reporte/{formato}', [PagoSemanalZazuController::class, 'reporte'])->whereIn('formato', ['xlsx', 'pdf'])->middleware('permiso:nominas.ver');
    Route::post('/pagos-semanales/{lote}/revalidar', [PagoSemanalZazuController::class, 'revalidar'])->middleware('permiso:nominas.calcular');
    Route::post('/pagos-semanales/{lote}/observar', [PagoSemanalZazuController::class, 'observar'])->middleware('permiso:nominas.aprobar');
    Route::post('/pagos-semanales/{lote}/aprobar', [PagoSemanalZazuController::class, 'aprobar'])->middleware('permiso:nominas.aprobar');
    Route::post('/pagos-semanales/{lote}/anular', [PagoSemanalZazuController::class, 'anular'])->middleware('permiso:nominas.aprobar');
    Route::post('/pagos-semanales/{lote}/pagar', [PagoSemanalZazuController::class, 'pagar'])->middleware('permiso:nominas.pagar');
    Route::post('/pagos-semanales/{lote}/bbva-netcash/exportar', [PagoSemanalZazuController::class, 'exportarBbva'])->middleware('permiso:nominas.bbva_netcash_exportar');

    // Bono de Asistencia (política Livex, personal comercial) — se calcula y
    // aplica DENTRO del ciclo normal de planilla, ANTES de pagarlo. Nunca es
    // Planilla Complementaria (eso es para ciclos YA PAGADOS).
    Route::post('/ciclos-remunerativos/{ciclo}/bono-asistencia', [BonoAsistenciaController::class, 'generar'])->middleware('permiso:nominas.calcular');
    Route::get('/ciclos-remunerativos/{ciclo}/bono-asistencia-lotes', [BonoAsistenciaController::class, 'index'])->middleware('permiso:nominas.calcular');
    Route::get('/bono-asistencia-lotes/{lote}', [BonoAsistenciaController::class, 'show'])->middleware('permiso:nominas.calcular');
    Route::get('/bono-asistencia-lotes/{lote}/exportar', [BonoAsistenciaController::class, 'exportar'])->middleware('permiso:nominas.calcular');
    Route::post('/bono-asistencia-lotes/{lote}/importar', [BonoAsistenciaController::class, 'importar'])->middleware('permiso:nominas.calcular');
    Route::post('/bono-asistencia-lotes/{lote}/aplicar', [BonoAsistenciaController::class, 'aplicar'])->middleware('permiso:nominas.aprobar');
    Route::delete('/bono-asistencia-lotes/{lote}', [BonoAsistenciaController::class, 'anular'])->middleware('permiso:nominas.calcular');
    // Montos referenciales de horas extra (pestaña Asistencia); importes = nominas.ver.
    Route::get('/nominas/horas-extra/montos-aproximados', [HorasExtraMontoController::class, 'index'])->middleware('permiso:nominas.ver');
    Route::get('/nominas/horas-extra/excel', [HorasExtraMontoController::class, 'excel'])->middleware(['permiso:asistencia.ver', 'permiso:nominas.ver']);
    // Consumo de comida: importación de consumos desde la plantilla oficial,
    // aplicados como descuento del ciclo (ConsumoComidaImportacionService).
    // Mismos permisos que los conceptos manuales del período.
    Route::get('/consumos-comida/plantilla', [ConsumoComidaController::class, 'plantilla'])->middleware('permiso:nominas.ver');
    Route::get('/ciclos-remunerativos/{ciclo}/consumos-comida', [ConsumoComidaController::class, 'index'])->middleware('permiso:nominas.ver');
    Route::get('/ciclos-remunerativos/{ciclo}/consumos-comida/colaboradores/{colaboradorId}', [ConsumoComidaController::class, 'consumosColaborador'])->whereNumber('colaboradorId')->middleware('permiso:nominas.ver');
    Route::post('/ciclos-remunerativos/{ciclo}/consumos-comida/importaciones', [ConsumoComidaController::class, 'importar'])->middleware(['permiso:nominas.gestionar_ciclos', 'throttle:20,1']);
    Route::get('/consumos-comida/importaciones/{consumoImportacion}', [ConsumoComidaController::class, 'show'])->middleware('permiso:nominas.ver');
    Route::get('/consumos-comida/importaciones/{consumoImportacion}/archivo', [ConsumoComidaController::class, 'archivo'])->middleware('permiso:nominas.ver');
    Route::get('/consumos-comida/importaciones/{consumoImportacion}/errores', [ConsumoComidaController::class, 'errores'])->middleware('permiso:nominas.ver');
    Route::post('/consumos-comida/importaciones/{consumoImportacion}/admitir-duplicados', [ConsumoComidaController::class, 'admitirDuplicados'])->middleware('permiso:nominas.gestionar_ciclos');
    Route::post('/consumos-comida/importaciones/{consumoImportacion}/aplicar', [ConsumoComidaController::class, 'aplicar'])->middleware('permiso:nominas.gestionar_ciclos');
    Route::post('/consumos-comida/importaciones/{consumoImportacion}/anular', [ConsumoComidaController::class, 'anular'])->middleware('permiso:nominas.gestionar_ciclos');

    // Retención judicial por alimentos (órdenes del juzgado por colaborador).
    Route::get('/colaboradores/{colaborador}/retenciones-judiciales', [RetencionJudicialController::class, 'index'])->middleware('permiso:nominas.ver');
    Route::post('/colaboradores/{colaborador}/retenciones-judiciales', [RetencionJudicialController::class, 'store'])->middleware('permiso:nominas.gestionar_ciclos');
    Route::put('/retenciones-judiciales/{retencion}', [RetencionJudicialController::class, 'update'])->whereNumber('retencion')->middleware('permiso:nominas.gestionar_ciclos');
    Route::delete('/retenciones-judiciales/{retencion}', [RetencionJudicialController::class, 'destroy'])->whereNumber('retencion')->middleware('permiso:nominas.gestionar_ciclos');

    // Carga masiva de bonos, comisiones, descuentos y reintegros por Excel.
    Route::get('/ciclos-remunerativos/{ciclo}/conceptos/plantilla', [CicloRemunerativoController::class, 'plantillaConceptos'])->middleware('permiso:nominas.ver');
    Route::post('/ciclos-remunerativos/{ciclo}/conceptos/importar', [CicloRemunerativoController::class, 'importarConceptos'])->middleware(['permiso:nominas.gestionar_ciclos', 'throttle:20,1']);
    Route::get('/ciclos-remunerativos/{ciclo}/colaboradores/{colaborador}/conceptos', [CicloRemunerativoController::class, 'listarConceptos'])->middleware('permiso:nominas.ver');
    Route::post('/ciclos-remunerativos/{ciclo}/colaboradores/{colaborador}/conceptos', [CicloRemunerativoController::class, 'registrarConcepto'])->middleware('permiso:nominas.gestionar_ciclos');
    // Bandeja de RR. HH.: propuestas de bono/comisión del Portal de Empresa.
    Route::get('/propuestas-conceptos', [PropuestaConceptoController::class, 'index'])->middleware('permiso:nominas.gestionar_ciclos');
    Route::patch('/propuestas-conceptos/{propuesta}', [PropuestaConceptoController::class, 'resolver'])->whereNumber('propuesta')->middleware('permiso:nominas.gestionar_ciclos');
    Route::put('/ciclos-remunerativos/{ciclo}/colaboradores/{colaborador}/conceptos/{conceptoPeriodo}', [CicloRemunerativoController::class, 'actualizarConcepto'])->middleware('permiso:nominas.gestionar_ciclos');
    Route::delete('/ciclos-remunerativos/{ciclo}/colaboradores/{colaborador}/conceptos/{conceptoPeriodo}', [CicloRemunerativoController::class, 'eliminarConcepto'])->middleware('permiso:nominas.gestionar_ciclos');

    Route::middleware('empresa.admin')->group(function () {
        Route::post('/roles', [RoleController::class, 'store']);
        Route::put('/roles/{role}', [RoleController::class, 'update']);
        Route::delete('/roles/{role}', [RoleController::class, 'destroy']);

        Route::get('/permisos', [PermissionController::class, 'index']);
        Route::put('/permisos', [PermissionController::class, 'update']);
    });
});

// Selección y Reclutamiento (/api/seleccion y portal público /api/publico).
require __DIR__.'/seleccion.php';

// Publicación de ofertas en Agento (API pública /api/v1 y pestaña del panel).
require __DIR__.'/agento.php';

// CRM: conversaciones de WhatsApp Cloud API (webhook público y bandeja del panel).
require __DIR__.'/crm.php';

// Integraciones de sistemas externos por API (clases dictadas de Firme Studio).
require __DIR__.'/integraciones.php';
