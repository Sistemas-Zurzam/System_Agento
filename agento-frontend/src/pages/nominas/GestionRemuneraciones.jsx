import {
  BankOutlined,
  CalendarOutlined,
  CheckCircleOutlined,
  ClockCircleOutlined,
  DeleteOutlined,
  DollarCircleOutlined,
  DownloadOutlined,
  EditOutlined,
  EllipsisOutlined,
  EyeOutlined,
  FileProtectOutlined,
  FileTextOutlined,
  LockOutlined,
  MailOutlined,
  PlusOutlined,
  PrinterOutlined,
  ReloadOutlined,
  SettingOutlined,
  UnlockOutlined,
  WalletOutlined,
  AuditOutlined,
} from '@ant-design/icons';
import { App, Avatar, Badge, Button, Dropdown, Empty, Input, Segmented, Select, Table, Tabs, Tag, Tooltip } from 'antd';
import { useEffect, useMemo, useState } from 'react';
import CierrePlanilla from '../../modules/remuneraciones/components/CierrePlanilla';
import BoletaImprimibleModal from '../../modules/remuneraciones/components/BoletaImprimibleModal';
import BoletasImprimirMasivoModal from '../../modules/remuneraciones/components/BoletasImprimirMasivoModal';
import ComprobanteRhModal from '../../modules/remuneraciones/components/ComprobanteRhModal';
import ConfiguracionNominaModal from '../../modules/remuneraciones/components/ConfiguracionNominaModal';
import SuspensionRenta4taModal from '../../modules/remuneraciones/components/SuspensionRenta4taModal';
import GenerarComisionesModal from '../../modules/remuneraciones/components/GenerarComisionesModal';
import ConsumoComidaTab from '../../modules/remuneraciones/components/ConsumoComidaTab';
import CtsGratificacionesTab from '../../modules/remuneraciones/components/CtsGratificacionesTab';
import AfpNetModal from '../../modules/remuneraciones/components/AfpNetModal';
import AportesPrevisionalesTab from '../../modules/remuneraciones/components/AportesPrevisionalesTab';
import BbvaNetCashModal from '../../modules/remuneraciones/components/BbvaNetCashModal';
import NuevoCicloModal from '../../modules/remuneraciones/components/NuevoCicloModal';
import AvanceAprobacion from '../../modules/remuneraciones/components/AvanceAprobacion';
import MenusAccionesCiclo from '../../modules/remuneraciones/components/MenusAccionesCiclo';
import CiclosPorEmpresaPanel from '../../modules/remuneraciones/components/CiclosPorEmpresaPanel';
import EditarCorteAsistenciaModal from '../../modules/remuneraciones/components/EditarCorteAsistenciaModal';
import PdtPlameModal from '../../modules/remuneraciones/components/PdtPlameModal';
import ImportarComprobantesRhModal from '../../modules/remuneraciones/components/ImportarComprobantesRhModal';
import PlanillasComplementariasModal from '../../modules/remuneraciones/components/PlanillasComplementariasModal';
import RetencionJudicialModal from '../../modules/remuneraciones/components/RetencionJudicialModal';
import ImportarConceptosModal from '../../modules/remuneraciones/components/ImportarConceptosModal';
import PagoMasivoModal from '../../modules/remuneraciones/components/PagoMasivoModal';
import PagosDelMesBar from '../../modules/remuneraciones/components/PagosDelMesBar';
import ProyectadoPlanillaTab from '../../modules/remuneraciones/components/ProyectadoPlanillaTab';
import PropuestasPortalPanel from '../../modules/remuneraciones/components/PropuestasPortalPanel';
import RegistrarConceptoModal from '../../modules/remuneraciones/components/RegistrarConceptoModal';
import AgregarHorasExtraBoletaModal from '../../modules/remuneraciones/components/AgregarHorasExtraBoletaModal';
import ResumenContableModal from '../../modules/remuneraciones/components/ResumenContableModal';
import ReporteComisionesHeModal from '../../modules/remuneraciones/components/ReporteComisionesHeModal';
import EnviarBoletasCorreoModal from '../../modules/remuneraciones/components/EnviarBoletasCorreoModal';
import TelecreditoBcpModal from '../../modules/remuneraciones/components/TelecreditoBcpModal';
import PagosSemanalesZazuTab from '../../modules/remuneraciones/components/PagosSemanalesZazuTab';
import GestionClasesExternas from '../../modules/clases-externas/pages/GestionClasesExternas';
import ResumenCicloTab from '../../modules/remuneraciones/components/ResumenCicloTab';
import { useRemuneraciones } from '../../modules/remuneraciones/hooks/useRemuneraciones';
import { colorForName, initialsForName } from '../../utils/avatarColor';

const ESTADO_COLOR = {
  calculada: 'blue',
  observada: 'orange',
  aprobada: 'geekblue',
  pagada: 'green',
  anulada: 'red',
};

const CICLO_ESTADO_COLOR = {
  abierto: 'blue',
  calculado: 'gold',
  validado: 'cyan',
  cerrado: 'default',
  reabierto: 'orange',
  pagado: 'green',
};

/** "Validado" no es un estado persistido — es una lectura derivada de que
 * todas las boletas vigentes del ciclo ya fueron aprobadas/pagadas, la
 * misma señal que ya exige cerrar() para permitir el cierre. Evita crear
 * una segunda fuente de verdad que habría que mantener sincronizada. */
const estadoVisualCiclo = (ciclo) => {
  if (
    ['calculado', 'reabierto'].includes(ciclo.estado)
    && ciclo.boletas_count > 0
    && ciclo.boletas_pendientes_aprobacion_count === 0
  ) {
    return 'validado';
  }
  return ciclo.estado;
};

// Último envío de la boleta por correo en este ciclo (ver BoletaController::index).
function EstadoEnvioCorreo({ envio, boleta }) {
  if (!envio) {
    // Solo se envían boletas pagadas; los locadores tienen recibo por honorarios, no boleta.
    const aplica = boleta.estado === 'pagada' && boleta.regimen_laboral !== 'Locacion de Servicios';
    return <span className="text-xs text-gray-400">{aplica ? 'Sin enviar' : '—'}</span>;
  }
  if (envio.estado === 'pendiente') return <Tag color="blue">En cola</Tag>;
  if (envio.estado === 'fallido') {
    return <Tooltip title={envio.error}><Tag color="red">Fallido</Tag></Tooltip>;
  }
  const fecha = envio.enviado_at ? new Date(envio.enviado_at.replace(' ', 'T')).toLocaleString('es-PE', { dateStyle: 'short', timeStyle: 'short' }) : '';
  if (envio.desactualizada) {
    return (
      <Tooltip title={`Se envió el ${fecha} y la boleta cambió después. Vuelve a enviarla.`}>
        <Tag color="orange">Desactualizada</Tag>
      </Tooltip>
    );
  }
  return <Tooltip title={`Enviada el ${fecha}`}><Tag color="green">Enviada</Tag></Tooltip>;
}

function soles(valor) {
  return `S/ ${Number(valor ?? 0).toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
}

/**
 * Nunca renderiza un 0 de asistencia como si fuera un resultado confirmado
 * cuando el período todavía no fue procesado por Asistencia (Sección 36).
 */
const ETIQUETA_ESTADO_BOLETA = { calculada: 'Calculada', aprobada: 'Aprobada', pagada: 'Pagada', observada: 'Observada', anulada: 'Anulada' };

/** Faltas y tardanzas en una línea bajo el nombre (antes eran dos columnas). */
function resumenAsistencia(boleta) {
  if (!boleta.asistencia_procesada) return 'asistencia sin procesar';
  const partes = [];
  const faltas = Number(boleta.dias_falta ?? 0);
  const tardanza = Number(boleta.minutos_tardanza ?? 0);
  if (faltas > 0) partes.push(`${faltas} falta${faltas === 1 ? '' : 's'}`);
  if (tardanza > 0) partes.push(`${tardanza} min de tardanza`);
  return partes.join(' · ');
}

/**
 * Avisos legales que el cálculo deja en la boleta (ver CalcularBoletaColaborador):
 * se muestran como etiqueta en la fila y separados del resto en el detalle.
 */
const AVISOS_LEGALES = [
  { clave: 'rmv', etiqueta: 'Bajo la RMV', prueba: (a) => a.startsWith('Sueldo S/') && a.includes('RMV') },
  { clave: 'cuspp', etiqueta: 'Sin CUSPP', prueba: (a) => a.startsWith('Afiliado a AFP sin CUSPP') },
];

function avisosLegales(alertas) {
  return (alertas ?? []).flatMap((alerta) => {
    const tipo = AVISOS_LEGALES.find((t) => t.prueba(alerta));
    return tipo ? [{ ...tipo, texto: alerta }] : [];
  });
}

/** Partes legibles de la fórmula de renta de 5ta que arma el backend. */
function DetalleQuinta({ formula }) {
  const [abierto, setAbierto] = useState(false);
  if (!formula) return null;
  const [proyeccion, retencion] = formula.split(' → ');
  return (
    <div className="mt-0.5">
      <button type="button" className="text-[10px] font-medium text-[#004693] hover:underline" onClick={() => setAbierto((v) => !v)} aria-expanded={abierto}>
        {abierto ? 'Ocultar cálculo' : 'Ver cómo se calculó'}
      </button>
      {abierto && (
        <dl className="mt-1 space-y-0.5 rounded border border-gray-100 bg-gray-50 px-2 py-1.5 text-[10px] leading-snug text-gray-600">
          <div><dt className="inline font-semibold">Proyección: </dt><dd className="inline">{proyeccion}</dd></div>
          {retencion && <div><dt className="inline font-semibold">Retención del mes: </dt><dd className="inline">{retencion}</dd></div>}
          <div className="text-gray-400">Procedimiento del Reglamento de la Ley del Impuesto a la Renta, art. 40 (divisores 12, 9, 8, 5, 4 y ajuste en diciembre).</div>
        </dl>
      )}
    </div>
  );
}

const CODIGOS_RETENCION = ['AFP_APORTE_OBLIGATORIO', 'AFP_PRIMA_SEGURO', 'AFP_COMISION', 'ONP', 'RENTA_5TA', 'RETENCION_RENTA_4TA'];
const CODIGOS_PROVISION = ['CTS_PROVISION', 'GRATIFICACION_LEGAL', 'BONIFICACION_EXTRAORDINARIA', 'VACACIONES_PROVISION'];

function BloqueConceptos({ titulo, lineas, tono, total = false, nota = null }) {
  if (!lineas?.length) {
    return null;
  }

  return (
    <div className="rounded-lg border border-gray-100 bg-white p-2.5">
      <p className={`mb-1.5 text-[11px] font-semibold uppercase tracking-wide ${tono}`}>{titulo}</p>
      <div className="divide-y divide-gray-50">
        {lineas.map((linea) => (
          <div key={linea.id} className="flex items-baseline justify-between gap-2 py-1 first:pt-0 last:pb-0">
            <div className="min-w-0">
              <span className="text-xs font-medium text-gray-800">{linea.nombre}</span>
              {linea.codigo === 'RENTA_5TA' ? <DetalleQuinta formula={linea.formula_texto} /> : linea.formula_texto && (
                <span className="block truncate text-[10px] leading-tight text-gray-400" title={linea.formula_texto}>
                  {linea.formula_texto}
                </span>
              )}
            </div>
            <span className="shrink-0 text-xs font-semibold text-gray-900">{soles(linea.monto)}</span>
          </div>
        ))}
      </div>
      {total && lineas.length > 1 && (
        <div className="mt-1 flex justify-between border-t border-gray-100 pt-1 text-xs font-semibold">
          <span className="text-gray-700">Total</span>
          <span className={tono}>{soles(lineas.reduce((t, l) => t + Number(l.monto || 0), 0))}</span>
        </div>
      )}
      {nota && <p className="mt-1 text-[10px] text-gray-400">{nota}</p>}
    </div>
  );
}

function DetalleBoleta({ boletaId, verBoleta }) {
  const [detalle, setDetalle] = useState(null);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    let activo = true;
    setLoading(true);
    verBoleta(boletaId).then((data) => {
      if (activo) setDetalle(data);
    }).finally(() => activo && setLoading(false));
    return () => { activo = false; };
  }, [boletaId, verBoleta]);

  if (loading) {
    return <p className="p-4 text-sm text-gray-400">Cargando detalle...</p>;
  }

  if (!detalle) {
    return <p className="p-4 text-sm text-gray-400">No se pudo cargar el detalle de esta boleta.</p>;
  }

  const conceptos = detalle.conceptos ?? [];
  const ingresos = conceptos.filter((c) => c.tipo === 'ingreso');
  const egresos = conceptos.filter((c) => c.tipo === 'egreso');
  const diasFalta = Number(detalle.dias_falta ?? 0);
  const descuentoFalta = diasFalta > 0
    ? Number(detalle.sueldo_basico ?? 0) / 30 * diasFalta
    : 0;
  const egresosVisibles = diasFalta > 0
    ? [{
        id: 'descuento-falta-informativo',
        nombre: 'Descuento por falta (aplicado en el básico)',
        monto: descuentoFalta,
        formula_texto: `(${detalle.sueldo_basico}/30) × ${diasFalta} día(s) — ya descontado de la remuneración básica; no se resta nuevamente`,
      }, ...egresos]
    : egresos;
  const aportaciones = conceptos.filter((c) => c.tipo === 'aportacion');
  // Figma sección 20: retenciones legales separadas de otros descuentos, y el
  // aporte del empleador (EsSalud) separado de las provisiones referenciales.
  const retenciones = egresosVisibles.filter((c) => CODIGOS_RETENCION.includes(c.codigo));
  const otrosDescuentos = egresosVisibles.filter((c) => !CODIGOS_RETENCION.includes(c.codigo));
  const aporteEmpleador = aportaciones.filter((c) => !CODIGOS_PROVISION.includes(c.codigo));
  const provisiones = aportaciones.filter((c) => CODIGOS_PROVISION.includes(c.codigo));

  return (
    <div className="space-y-2 bg-gray-50 p-2.5">
      {avisosLegales(detalle.alertas).length > 0 && (
        <div className="rounded-lg border border-red-200 bg-red-50 px-2.5 py-1.5 text-[11px] text-red-700" role="alert">
          <p className="mb-0.5 font-semibold">Revisión legal</p>
          {avisosLegales(detalle.alertas).map((aviso) => <p key={aviso.clave}>{aviso.texto}</p>)}
        </div>
      )}
      {(detalle.alertas ?? []).filter((a) => !avisosLegales([a]).length).length > 0 && (
        <div className="rounded-lg border border-orange-200 bg-orange-50 px-2.5 py-1.5 text-[11px] text-orange-700">
          {detalle.alertas.filter((a) => !avisosLegales([a]).length).map((alerta, i) => <p key={i}>⚠ {alerta}</p>)}
        </div>
      )}
      <div className="grid grid-cols-1 gap-2 md:grid-cols-2 xl:grid-cols-4">
        <BloqueConceptos titulo="Ingresos" lineas={ingresos} tono="text-green-600" total />
        <div className="space-y-2">
          <BloqueConceptos titulo="Retenciones al trabajador" lineas={retenciones} tono="text-red-600" total />
          <BloqueConceptos titulo="Otros descuentos" lineas={otrosDescuentos} tono="text-red-500" total />
        </div>
        <BloqueConceptos titulo="Aporte del empleador" lineas={aporteEmpleador} tono="text-blue-600" total nota="Se paga a SUNAT con el PLAME." />
        <BloqueConceptos titulo="Provisiones · referencial" lineas={provisiones} tono="text-gray-500" total nota="No forma parte del pago del mes." />
      </div>
      <div className="flex flex-wrap gap-x-4 gap-y-0.5 rounded-lg border border-gray-100 bg-white px-2.5 py-1.5 text-[10px] text-gray-400">
        <span>Versión {detalle.version}</span>
        <span>Régimen: {detalle.regimen_laboral}</span>
        <span>Parámetros: {detalle.snapshot_parametros_version}</span>
        <span>Reglas: {detalle.snapshot_reglas_version}</span>
        {detalle.motivo_recalculo && <span>Motivo recálculo: {detalle.motivo_recalculo}</span>}
      </div>
    </div>
  );
}

export default function GestionRemuneraciones({ user, onUserRefresh }) {
  const { message, modal } = App.useApp();
  const {
    ciclos, ciclosLoading, fetchCiclos, crearCiclo, actualizarCiclo, actualizarCorteAsistencia, eliminarCiclo, calcularPlanilla, fetchEstadoCalculo, cerrarCiclo, reabrirCiclo, marcarCicloPagado,
    boletas, boletasLoading, pagination, fetchBoletas, fetchBoletasExportablesIds,
    resumen, fetchResumen, fetchResumenContable, fetchReporteEjecutivoDatos,
    verBoleta, imprimirBoletasMasivo, previsualizarEnvioBoletas, enviarBoletasPorCorreo, aprobarBoleta, aprobarBoletasMasivo, pagarBoleta, pagarBoletasMasivo, guardarComprobanteRh,
    afps, fetchAfps,
    catalogoConceptos, fetchCatalogoConceptos,
    resumenBeneficio, resumenBeneficioLoading, fetchResumenBeneficio, calcularBeneficio, pagarBeneficio,
    registrarDepositosCts, descargarBoletaCts, descargarBoletasCts, previsualizarEnvioCts, enviarBoletasCtsPorCorreo,
    validarTxtCtsBbva, exportarTxtCtsBbva, previsualizarCtsExcel, importarCtsExcel,
    actualizarConfiguracionNomina, confirmarSuspensionRenta4ta, recalcularBoleta, fetchCandidatosComisiones, generarComisiones,
    fetchConceptosPeriodo, registrarConceptoPeriodo, registrarHorasExtraEnBoleta, actualizarConceptoPeriodo, eliminarConceptoPeriodo,
    previsualizacion, previsualizacionLoading, fetchPrevisualizacion, exportarPrevisualizacionExcel, fetchPrevisualizacionDatosReporte,
    aportesPrevisionales, aportesPrevisionalesLoading, fetchAportesPrevisionales,
    fetchPlameValidacion, exportarPlame,
    fetchAfpNetValidacion, exportarAfpNet,
    exportarPlanillaExcel,
    exportarPlanillaPagadaExcel,
    exportarReporteEjecutivoExcel,
    exportarComplementariasExcel,
    exportarComisionesHorasExtraExcel,
    fetchTelecreditoBcpValidacion, exportarTelecreditoBcp,
    fetchBbvaNetCashValidacion, exportarBbvaNetCash,
    exportarExcelBono, importarExcelBono, importarComprobantesRh, crearComisionesComplementaria,
    fetchComplementarias, crearComplementaria, fetchDescansosSemanales, reintegrarDescansosSemanales, fetchDescuentosComplementaria, reintegrarDescuentosComplementaria, fetchFeriadosHistoricos, crearRegularizacionFeriadoHistorico, fetchHorasExtraPendientesComplementaria, crearComplementariaHorasExtra, agregarHorasExtraComplementaria, fetchColaboradoresPorAsistencia, aplicarBonoPorAsistencia, agregarConceptoComplementaria, eliminarConceptoComplementaria, fetchColaboradoresDisponiblesComplementaria, agregarColaboradoresComplementaria, eliminarComplementaria, aprobarComplementaria, reabrirComplementaria, pagarComplementaria, exportarComplementaria, exportarComplementariasMasivo,
  } = useRemuneraciones();

  const [cicloId, setCicloId] = useState(null);
  const [tabActiva, setTabActiva] = useState('resumen');
  // Ciclos: "Por empresa" (pedido del stakeholder) o la lista de todos los ciclos del MVP.
  const [vistaCiclos, setVistaCiclos] = useState('empresa');
  // Planilla: la del ciclo elegido o el Proyectado de todas las empresas (antes pestaña aparte).
  const [vistaPlanilla, setVistaPlanilla] = useState('ciclo');
  // Ajustes agrupa lo que antes eran 4 pestañas sueltas (propuestas, consumo de comida, pagos semanales y clases).
  const [vistaAjustes, setVistaAjustes] = useState(null);
  const [nuevoCicloOpen, setNuevoCicloOpen] = useState(false);
  const [cicloEditar, setCicloEditar] = useState(null);
  const [cicloCorteEditar, setCicloCorteEditar] = useState(null);
  const [creandoCiclo, setCreandoCiclo] = useState(false);
  const [calculando, setCalculando] = useState(false);
  const [exportandoPlanilla, setExportandoPlanilla] = useState(false);
  const [exportandoComplementarias, setExportandoComplementarias] = useState(false);
  const [reporteComisionesHeOpen, setReporteComisionesHeOpen] = useState(false);
  const [generarComisionesOpen, setGenerarComisionesOpen] = useState(false);
  // Lista de comisiones de un ciclo pagado (complementarias de comisiones); la versión fuerza a recargarla.
  const [comisionesModalOpen, setComisionesModalOpen] = useState(false);
  const [comisionesVersion, setComisionesVersion] = useState(0);
  const [enviarBoletasCorreoOpen, setEnviarBoletasCorreoOpen] = useState(false);

  const [configuracionColaborador, setConfiguracionColaborador] = useState(null);
  const [suspensionBoleta, setSuspensionBoleta] = useState(null);
  const [guardandoSuspension, setGuardandoSuspension] = useState(false);
  const [guardandoConfiguracion, setGuardandoConfiguracion] = useState(false);

  const [conceptoColaborador, setConceptoColaborador] = useState(null);
  const [conceptoCicloId, setConceptoCicloId] = useState(null);
  const [conceptoEsHonorarios, setConceptoEsHonorarios] = useState(false);
  const [conceptosPeriodo, setConceptosPeriodo] = useState([]);
  const [conceptosPeriodoLoading, setConceptosPeriodoLoading] = useState(false);
  const [registrandoConcepto, setRegistrandoConcepto] = useState(false);
  const [boletaHorasExtra, setBoletaHorasExtra] = useState(null);
  const [guardandoHorasExtra, setGuardandoHorasExtra] = useState(false);

  const [tipoFiltro, setTipoFiltro] = useState(null);
  const [busquedaPlanilla, setBusquedaPlanilla] = useState('');
  const [boletasSeleccionadas, setBoletasSeleccionadas] = useState([]);
  const [boletasSeleccionadasDatos, setBoletasSeleccionadasDatos] = useState([]);
  const [seleccionandoTodas, setSeleccionandoTodas] = useState(false);
  const [boletaImprimirId, setBoletaImprimirId] = useState(null);
  const [imprimirMasivoOpen, setImprimirMasivoOpen] = useState(false);
  // Boletas que imprime el modal masivo: las seleccionadas o, desde Exportar › Boletas en PDF, todas las aprobadas y pagadas.
  const [boletasImprimirIds, setBoletasImprimirIds] = useState([]);
  // Filas con el detalle abierto (ícono ojo o flecha de la fila).
  const [filasAbiertas, setFilasAbiertas] = useState([]);
  const alternarDetalle = (id) => setFilasAbiertas((abiertas) => (abiertas.includes(id) ? abiertas.filter((x) => x !== id) : [...abiertas, id]));
  const [aprobandoTodas, setAprobandoTodas] = useState(false);
  // Boletas que envía el modal de correo: las seleccionadas o la de una fila.
  const [boletasCorreoIds, setBoletasCorreoIds] = useState([]);
  const [retencionColaborador, setRetencionColaborador] = useState(null);
  const abrirEnvioCorreo = (ids) => { setBoletasCorreoIds(ids); setEnviarBoletasCorreoOpen(true); };
  const [preparandoEnvio, setPreparandoEnvio] = useState(false);
  const [exportandoPlanillaCiclo, setExportandoPlanillaCiclo] = useState(false);
  const [comprobanteRhBoletaId, setComprobanteRhBoletaId] = useState(null);
  const [guardandoComprobanteRh, setGuardandoComprobanteRh] = useState(false);
  const [plameModalOpen, setPlameModalOpen] = useState(false);
  const [importarRhOpen, setImportarRhOpen] = useState(false);
  const [afpNetModalOpen, setAfpNetModalOpen] = useState(false);
  const [telecreditoBcpModalOpen, setTelecreditoBcpModalOpen] = useState(false);
  const [bbvaNetCashModalOpen, setBbvaNetCashModalOpen] = useState(false);
  const [resumenContableModalOpen, setResumenContableModalOpen] = useState(false);
  const [complementariasModalOpen, setComplementariasModalOpen] = useState(false);
  const [importarConceptosOpen, setImportarConceptosOpen] = useState(false);
  const [pagoMasivoOpen, setPagoMasivoOpen] = useState(false);

  const puedeVer = user?.permisos?.includes('nominas.ver');
  const puedeGestionarCiclos = user?.permisos?.includes('nominas.gestionar_ciclos');
  const puedeCalcular = user?.permisos?.includes('nominas.calcular');
  const puedeCerrarPeriodo = user?.permisos?.includes('nominas.cerrar_periodo');
  const puedeAprobar = user?.permisos?.includes('nominas.aprobar');
  const puedePagar = user?.permisos?.includes('nominas.pagar');
  const puedeExportarTelecredito = user?.permisos?.includes('nominas.telecredito_exportar');
  const puedeExportarBbvaNetCash = user?.permisos?.includes('nominas.bbva_netcash_exportar');
  const puedeExportarBanco = puedeExportarTelecredito || puedeExportarBbvaNetCash;
  const puedeSeleccionarBoletas = puedeAprobar || puedePagar || puedeExportarTelecredito || puedeExportarBbvaNetCash;
  const boletasCalculadasSeleccionadas = boletas
    .filter((boleta) => boleta.estado === 'calculada' && boletasSeleccionadas.includes(boleta.id))
    .map((boleta) => boleta.id);
  const boletasAprobadasSeleccionadas = boletas
    .filter((boleta) => boleta.estado === 'aprobada' && boletasSeleccionadas.includes(boleta.id))
    .map((boleta) => boleta.id);
  // Envío por correo: seleccionadas pagadas de cualquier página (el backend omite locadores y sin correo).
  const boletasCorreoSeleccionadas = useMemo(() => boletasSeleccionadasDatos
    .filter((boleta) => boleta.estado === 'pagada')
    .map((boleta) => boleta.id), [boletasSeleccionadasDatos]);

  /**
   * El backend lista los ciclos de TODAS las empresas que el usuario
   * administra (ver CicloRemunerativoController::empresaIdsAutorizadas),
   * agrupados por empresa en el selector — pero al cambiar la empresa
   * activa (arriba, mismo selector que el resto del sistema) el ciclo
   * seleccionado debe seguirla, igual que en cualquier otro módulo: se
   * salta automáticamente al ciclo más reciente de la empresa recién
   * activada. El selector de ciclo sigue permitiendo elegir a mano uno de
   * OTRA empresa autorizada sin cambiar la activa, para una consulta rápida.
   */
  useEffect(() => {
    if (!puedeVer) return;
    fetchCiclos().then((data) => {
      const cicloDeEmpresaActiva = data.find((c) => c.empresa?.id === user?.empresa?.id);
      setCicloId((cicloDeEmpresaActiva ?? data[0])?.id ?? null);
    });
    fetchAfps();
    fetchCatalogoConceptos();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [puedeVer, user?.empresa?.id]);

  useEffect(() => {
    if (!cicloId) return;
    fetchBoletas(cicloId, 1, pagination.pageSize, tipoFiltro, busquedaPlanilla);
    fetchResumen(cicloId, tipoFiltro, busquedaPlanilla);
    // Evita arrastrar ids seleccionados de otro ciclo/filtro al aprobar masivo.
    setBoletasSeleccionadas([]);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [cicloId, tipoFiltro, busquedaPlanilla]);

  const cicloActivo = ciclos.find((c) => c.id === cicloId);
  const opcionesAjustes = [
    ...(puedeGestionarCiclos ? [{ label: 'Propuestas de gerencia', value: 'propuestas' }] : []),
    ...(puedeVer ? [{ label: 'Consumo de comida', value: 'consumo' }] : []),
    { label: 'Pagos semanales', value: 'pagos-semanales' },
    // Pago por clases: opt-in por empresa (Configuraciones → Empresas → «Pago por clases habilitado»).
    ...(user?.empresa?.pago_por_clases_habilitado ? [{ label: 'Clases dictadas', value: 'clases' }] : []),
  ];
  const vistaAjustesValida = opcionesAjustes.some((o) => o.value === vistaAjustes) ? vistaAjustes : opcionesAjustes[0]?.value;

  /**
   * El selector de ciclo lista los de TODAS las empresas que el usuario
   * administra (no solo la empresa activa), agrupados por empresa — así se
   * puede operar sobre la planilla de cualquiera de ellas sin tener que
   * cambiar de empresa activa primero.
   */
  const opcionesCiclo = useMemo(() => {
    const grupos = new Map();
    for (const c of ciclos) {
      const nombreEmpresa = c.empresa?.nombre_comercial ?? 'Sin empresa';
      if (!grupos.has(nombreEmpresa)) grupos.set(nombreEmpresa, []);
      grupos.get(nombreEmpresa).push({
        value: c.id,
        title: `${nombreEmpresa} ${c.nombre}`,
        label: (
          <span className="flex items-center gap-2">
            {c.nombre}
            <Tag color={CICLO_ESTADO_COLOR[estadoVisualCiclo(c)] ?? 'default'} className="!m-0">{estadoVisualCiclo(c)}</Tag>
          </span>
        ),
      });
    }
    return Array.from(grupos.entries())
      .sort(([a], [b]) => a.localeCompare(b))
      .map(([nombreEmpresa, options]) => ({ label: nombreEmpresa, title: nombreEmpresa, options }));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [ciclos]);

  const recargar = () => {
    if (cicloId) {
      fetchBoletas(cicloId, pagination.current, pagination.pageSize, tipoFiltro, busquedaPlanilla);
      fetchResumen(cicloId, tipoFiltro, busquedaPlanilla);
    }
  };

  const handleSeleccionarTodasExportables = async () => {
    setSeleccionandoTodas(true);
    try {
      const ids = await fetchBoletasExportablesIds(cicloId, tipoFiltro, busquedaPlanilla);
      setBoletasSeleccionadas(ids);
      if (ids.length === 0) message.info('No hay boletas aprobadas o pagadas con el filtro actual');
    } catch {
      message.error('No se pudo seleccionar todas las boletas del filtro');
    } finally {
      setSeleccionandoTodas(false);
    }
  };

  const handleCrearCiclo = async (values) => {
    setCreandoCiclo(true);
    try {
      const ciclo = await crearCiclo(values);
      message.success('Ciclo remunerativo creado correctamente');
      setNuevoCicloOpen(false);
      await fetchCiclos();
      setCicloId(ciclo.id);
    } catch (err) {
      message.error(err.response?.data?.errors ? Object.values(err.response.data.errors)[0][0] : 'No se pudo crear el ciclo');
    } finally {
      setCreandoCiclo(false);
    }
  };

  const handleActualizarCiclo = async (values) => {
    setCreandoCiclo(true);
    try {
      await actualizarCiclo(cicloEditar.id, values);
      message.success('Ciclo remunerativo actualizado');
      setCicloEditar(null);
      fetchCiclos();
    } catch (err) {
      message.error(err.response?.data?.errors ? Object.values(err.response.data.errors)[0][0] : 'No se pudo actualizar el ciclo');
    } finally {
      setCreandoCiclo(false);
    }
  };

  const handleActualizarCorteAsistencia = async (fechaCorte) => {
    setCreandoCiclo(true);
    try {
      await actualizarCorteAsistencia(cicloCorteEditar.id, fechaCorte);
      message.success('Corte actualizado. La planilla quedó marcada para recálculo.');
      setCicloCorteEditar(null);
      await fetchCiclos();
    } catch (err) {
      message.error(err.response?.data?.errors ? Object.values(err.response.data.errors)[0][0] : 'No se pudo actualizar el corte');
    } finally {
      setCreandoCiclo(false);
    }
  };

  const handleEliminarCiclo = (ciclo) => {
    modal.confirm({
      title: 'Eliminar ciclo remunerativo',
      content: `¿Eliminar "${ciclo.nombre}"? Esta acción no se puede deshacer. Solo es posible mientras el ciclo no tenga boletas calculadas.`,
      okText: 'Eliminar',
      okButtonProps: { danger: true },
      cancelText: 'Cancelar',
      onOk: async () => {
        try {
          await eliminarCiclo(ciclo.id);
          message.success('Ciclo remunerativo eliminado');
          if (cicloId === ciclo.id) setCicloId(null);
          await fetchCiclos();
        } catch (err) {
          message.error(err.response?.data?.errors ? Object.values(err.response.data.errors)[0][0] : 'No se pudo eliminar el ciclo');
        }
      },
    });
  };

  /**
   * El cálculo ahora corre en una cola (CalcularPlanillaJob) en vez de
   * bloquear el request — con una planilla grande, esperar la respuesta en
   * vivo dejaría de ser viable. Aquí solo se dispara y se hace polling del
   * estado hasta que el worker termine.
   */
  const pollEstadoCalculo = async (ciclo, intentos = 0) => {
    const estado = await fetchEstadoCalculo(ciclo.id);

    if (estado.calculo_estado === 'en_proceso') {
      if (intentos > 100) {
        message.info('El cálculo sigue en proceso. La planilla se actualizará automáticamente cuando termine — puedes seguir usando el sistema mientras tanto.');
        setCalculando(false);
        return;
      }
      setTimeout(() => pollEstadoCalculo(ciclo, intentos + 1), 3000);
      return;
    }

    setCalculando(false);

    if (estado.calculo_estado === 'error') {
      message.error(`No se pudo calcular la planilla: ${estado.calculo_resultado?.error ?? 'error desconocido'}`);
      return;
    }

    const resultado = estado.calculo_resultado ?? { procesadas: 0, omitidas: [] };
    message.success(`${resultado.procesadas} boletas calculadas. ${resultado.omitidas.length} omitidas.`);
    if (resultado.omitidas.length > 0) {
      modal.warning({
        title: 'Colaboradores omitidos',
        content: (
          <ul className="list-disc pl-4 text-xs">
            {resultado.omitidas.map((o) => (
              <li key={o.colaborador_id}>
                Colaborador: {o.colaborador_nombre || `#${o.colaborador_id}`} — {o.motivo}
              </li>
            ))}
          </ul>
        ),
      });
    }
    await fetchCiclos();
    if (ciclo.id === cicloId) {
      recargar();
    } else {
      setCicloId(ciclo.id);
      setTabActiva('planilla');
    }
  };

  const handleCalcular = (ciclo, motivoRecalculo) => {
    modal.confirm({
      title: motivoRecalculo ? 'Recalcular planilla' : 'Calcular planilla',
      content: 'Se calculará (o recalculará) la boleta de cada colaborador elegible de este ciclo, en segundo plano. Las versiones anteriores se conservan en el historial.',
      okText: 'Confirmar',
      cancelText: 'Cancelar',
      onOk: async () => {
        setCalculando(true);
        try {
          await calcularPlanilla(ciclo.id, motivoRecalculo);
          message.info('Cálculo iniciado — esto puede tardar unos segundos según el tamaño de la planilla.');
          pollEstadoCalculo(ciclo);
        } catch (err) {
          message.error(err.response?.data?.errors ? Object.values(err.response.data.errors)[0][0] : 'No se pudo iniciar el cálculo de la planilla');
          setCalculando(false);
        }
      },
    });
  };

  // Si el ciclo activo ya estaba "en_proceso" (ej. lo disparó otro usuario,
  // o se recargó la página), retoma el polling en vez de dejarlo huérfano.
  useEffect(() => {
    if (cicloActivo?.calculo_estado === 'en_proceso' && !calculando) {
      setCalculando(true);
      pollEstadoCalculo(cicloActivo);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [cicloActivo?.id, cicloActivo?.calculo_estado]);

  const handleCerrar = async (ciclo) => {
    modal.confirm({
      title: 'Cerrar período',
      content: 'No se podrá recalcular la planilla mientras el período esté cerrado. Requiere que todas las boletas estén aprobadas o pagadas.',
      okText: 'Cerrar período',
      cancelText: 'Cancelar',
      onOk: async () => {
        try {
          await cerrarCiclo(ciclo.id);
          message.success('Período cerrado correctamente');
          fetchCiclos();
        } catch (err) {
          message.error(err.response?.data?.errors ? Object.values(err.response.data.errors)[0][0] : 'No se pudo cerrar el período');
        }
      },
    });
  };

  const handleReabrir = (ciclo) => {
    modal.confirm({
      title: 'Reabrir período',
      content: 'Esto permitirá volver a recalcular la planilla de este ciclo.',
      okText: 'Reabrir',
      cancelText: 'Cancelar',
      onOk: async () => {
        try {
          await reabrirCiclo(ciclo.id);
          message.success('Período reabierto');
          fetchCiclos();
        } catch (err) {
          message.error('No se pudo reabrir el período');
        }
      },
    });
  };

  const handleMarcarPagado = (ciclo) => {
    modal.confirm({
      title: 'Marcar período como pagado',
      content: 'Esto formaliza el período como pagado y ya no se podrá reabrir. Requiere que todas las boletas del ciclo estén pagadas.',
      okText: 'Marcar como pagado',
      cancelText: 'Cancelar',
      onOk: async () => {
        try {
          await marcarCicloPagado(ciclo.id);
          message.success('Período marcado como pagado');
          fetchCiclos();
        } catch (err) {
          message.error(err.response?.data?.errors ? Object.values(err.response.data.errors)[0][0] : 'No se pudo marcar el período como pagado');
        }
      },
    });
  };

  const handleExportarPlanillaCiclo = async () => {
    if (!cicloActivo) return;
    setExportandoPlanillaCiclo(true);
    try {
      await exportarPlanillaExcel(cicloActivo.id);
      message.success('Excel de la planilla generado');
    } catch {
      message.error('No se pudo generar el Excel de la planilla');
    } finally {
      setExportandoPlanillaCiclo(false);
    }
  };

  const handleBoletasPdf = async () => {
    if (!cicloActivo) return;
    if (boletasSeleccionadas.length > 0) {
      setBoletasImprimirIds(boletasSeleccionadas);
      setImprimirMasivoOpen(true);
      return;
    }
    try {
      const ids = await fetchBoletasExportablesIds(cicloActivo.id, tipoFiltro, busquedaPlanilla);
      if (ids.length === 0) {
        message.info('Todavía no hay boletas aprobadas o pagadas. Aprueba las boletas o márcalas en la tabla.');
        return;
      }
      setBoletasImprimirIds(ids);
      setImprimirMasivoOpen(true);
    } catch {
      message.error('No se pudieron preparar las boletas');
    }
  };

  const handleExportarPlanillaPagada = async () => {
    if (!cicloActivo) return;

    setExportandoPlanilla(true);
    try {
      await exportarPlanillaPagadaExcel(cicloActivo.id);
      message.success('Excel de la planilla pagada generado');
    } catch {
      message.error('No se pudo generar el Excel de la planilla pagada');
    } finally {
      setExportandoPlanilla(false);
    }
  };

  const handleExportarComplementarias = async () => {
    if (!cicloActivo) return;

    setExportandoComplementarias(true);
    try {
      await exportarComplementariasExcel(cicloActivo.id);
      message.success('Excel de planillas complementarias generado');
    } catch {
      message.error('No se pudo generar el Excel de planillas complementarias');
    } finally {
      setExportandoComplementarias(false);
    }
  };

  const handleAprobar = async (boleta) => {
    try {
      await aprobarBoleta(boleta.id);
      message.success('Boleta aprobada');
      recargar();
    } catch (err) {
      message.error(err.response?.data?.errors ? Object.values(err.response.data.errors)[0][0] : 'No se pudo aprobar la boleta');
    }
  };

  const handleAprobarMasivo = async () => {
    const idsAprobar = boletasCalculadasSeleccionadas;
    const cantidad = idsAprobar.length;
    modal.confirm({
      title: 'Aprobar boletas seleccionadas',
      content: `Se aprobarán ${cantidad} boleta(s) en estado "calculada". Esto ayuda a completar la aprobación antes de cerrar el ciclo.`,
      okText: 'Aprobar',
      cancelText: 'Cancelar',
      onOk: async () => {
        try {
          const resultado = await aprobarBoletasMasivo(cicloId, idsAprobar);
          message.success(`${resultado.procesadas} boleta(s) aprobada(s).`);
          setBoletasSeleccionadas([]);
          recargar();
          fetchCiclos();
        } catch (err) {
          message.error(err.response?.data?.errors ? Object.values(err.response.data.errors)[0][0] : 'No se pudieron aprobar las boletas seleccionadas');
        }
      },
    });
  };

  // "Aprobar las N calculadas" del avance: todas las calculadas del filtro, no solo la página.
  const handleAprobarTodasCalculadas = async () => {
    setAprobandoTodas(true);
    let ids = [];
    try {
      ids = await fetchBoletasExportablesIds(cicloId, tipoFiltro, busquedaPlanilla, 'calculada');
    } catch {
      message.error('No se pudieron obtener las boletas calculadas');
      setAprobandoTodas(false);
      return;
    }
    setAprobandoTodas(false);
    if (ids.length === 0) {
      message.info('No hay boletas calculadas por aprobar');
      return;
    }
    modal.confirm({
      title: `Aprobar ${ids.length} boleta(s) calculada(s)`,
      content: 'Revisa antes la revisión legal y el detalle de las boletas. Una vez aprobadas, se pueden pagar y cerrar el período.',
      okText: 'Aprobar',
      cancelText: 'Cancelar',
      onOk: async () => {
        try {
          const resultado = await aprobarBoletasMasivo(cicloId, ids);
          message.success(`${resultado.procesadas} boleta(s) aprobada(s).`);
          setBoletasSeleccionadas([]);
          recargar();
          fetchCiclos();
        } catch (err) {
          message.error(err.response?.data?.errors ? Object.values(err.response.data.errors)[0][0] : 'No se pudieron aprobar las boletas');
        }
      },
    });
  };

  const handlePagarMasivo = async () => {
    const idsPagar = boletasAprobadasSeleccionadas;
    const cantidad = idsPagar.length;
    modal.confirm({
      title: 'Marcar como pagadas las boletas seleccionadas',
      content: `Se marcarán ${cantidad} boleta(s) en estado "aprobada" como pagadas.`,
      okText: 'Marcar pagadas',
      cancelText: 'Cancelar',
      onOk: async () => {
        try {
          const resultado = await pagarBoletasMasivo(cicloId, idsPagar);
          message.success(`${resultado.procesadas} boleta(s) marcada(s) como pagada(s).`);
          setBoletasSeleccionadas([]);
          recargar();
          fetchCiclos();
        } catch (err) {
          message.error(err.response?.data?.errors ? Object.values(err.response.data.errors)[0][0] : 'No se pudieron marcar las boletas seleccionadas como pagadas');
        }
      },
    });
  };

  const handlePagar = async (boleta) => {
    try {
      await pagarBoleta(boleta.id);
      message.success('Boleta marcada como pagada');
      recargar();
    } catch (err) {
      message.error(err.response?.data?.errors ? Object.values(err.response.data.errors)[0][0] : 'No se pudo marcar la boleta como pagada');
    }
  };

  const abrirConfiguracion = (boleta) => setConfiguracionColaborador(boleta.colaborador);

  // Año del ciclo de ESTA boleta (boleta.ciclo_id, no el selector): la
  // constancia de suspensión de 4ta se confirma por ejercicio.
  const anioDeLaBoleta = (boleta) => {
    const ciclo = ciclos.find((c) => c.id === boleta.ciclo_id);
    return ciclo?.fecha_inicio ? Number(String(ciclo.fecha_inicio).slice(0, 4)) : null;
  };

  const handleConfirmarSuspension = async (presento) => {
    const boleta = suspensionBoleta;
    setGuardandoSuspension(true);
    try {
      await confirmarSuspensionRenta4ta(boleta.colaborador.id, anioDeLaBoleta(boleta), presento);
      if (boleta.estado === 'calculada') {
        try {
          await recalcularBoleta(boleta.id);
          message.success('Suspensión de 4ta confirmada y boleta recalculada');
        } catch (err) {
          message.warning(err.response?.data?.errors ? `Confirmación guardada, pero no se recalculó: ${Object.values(err.response.data.errors)[0][0]}` : 'Confirmación guardada, pero no se pudo recalcular la boleta');
        }
      } else {
        message.success('Suspensión de 4ta confirmada');
      }
      setSuspensionBoleta(null);
      recargar();
    } catch (err) {
      message.error(err.response?.data?.errors ? Object.values(err.response.data.errors)[0][0] : 'No se pudo guardar la confirmación');
    } finally {
      setGuardandoSuspension(false);
    }
  };

  const handleGuardarConfiguracion = async (colaboradorId, values) => {
    setGuardandoConfiguracion(true);
    try {
      await actualizarConfiguracionNomina(colaboradorId, values);
      message.success('Configuración de planilla actualizada');
      setConfiguracionColaborador(null);
    } catch (err) {
      message.error(err.response?.data?.errors ? Object.values(err.response.data.errors)[0][0] : 'No se pudo guardar la configuración');
    } finally {
      setGuardandoConfiguracion(false);
    }
  };

  /**
   * Usa boleta.ciclo_id (el ciclo real al que pertenece ESTA boleta), nunca
   * el `cicloId` del selector superior: `columnas` está memoizado con deps
   * que no incluyen `cicloId`, así que una función que capturara ese estado
   * por clausura quedaría congelada con su valor inicial (null, antes de
   * que se cargue el primer ciclo) — eso hacía que la petición siempre
   * fuera a ".../ciclos-remunerativos/null/..." y devolviera 404.
   */
  const abrirConceptos = async (boleta) => {
    setConceptoColaborador(boleta.colaborador);
    setConceptoCicloId(boleta.ciclo_id);
    setConceptoEsHonorarios(boleta.regimen_laboral === 'Locacion de Servicios');
    setConceptosPeriodoLoading(true);
    try {
      const data = await fetchConceptosPeriodo(boleta.ciclo_id, boleta.colaborador.id);
      setConceptosPeriodo(data);
    } catch {
      message.error('No se pudieron cargar los conceptos ya registrados de este colaborador');
    } finally {
      setConceptosPeriodoLoading(false);
    }
  };

  const handleRegistrarHorasExtraBoleta = async (values) => {
    if (!boletaHorasExtra) return;
    setGuardandoHorasExtra(true);
    try {
      await registrarHorasExtraEnBoleta(boletaHorasExtra.ciclo_id, boletaHorasExtra.colaborador.id, values);
      message.success('Horas extra registradas. Se recalculó esta boleta y la versión previa quedó en el historial.');
      setBoletaHorasExtra(null);
      recargar();
      fetchCiclos();
    } catch (err) {
      message.error(err.response?.data?.errors ? Object.values(err.response.data.errors)[0][0] : 'No se pudieron agregar las horas extra');
    } finally {
      setGuardandoHorasExtra(false);
    }
  };

  const handleRegistrarConcepto = async (colaboradorId, values) => {
    setRegistrandoConcepto(true);
    try {
      await registrarConceptoPeriodo(conceptoCicloId, colaboradorId, values);
      message.success('Concepto registrado. Se incluirá en el próximo cálculo de la planilla.');
      const data = await fetchConceptosPeriodo(conceptoCicloId, colaboradorId);
      setConceptosPeriodo(data);
    } catch (err) {
      message.error(err.response?.data?.errors ? Object.values(err.response.data.errors)[0][0] : 'No se pudo registrar el concepto');
    } finally {
      setRegistrandoConcepto(false);
    }
  };

  const handleActualizarConcepto = async (colaboradorId, conceptoPeriodoId, values) => {
    setRegistrandoConcepto(true);
    try {
      await actualizarConceptoPeriodo(conceptoCicloId, colaboradorId, conceptoPeriodoId, values);
      message.success('Concepto actualizado. Se reflejará en el próximo cálculo de la planilla.');
      const data = await fetchConceptosPeriodo(conceptoCicloId, colaboradorId);
      setConceptosPeriodo(data);
    } catch (err) {
      message.error(err.response?.data?.errors ? Object.values(err.response.data.errors)[0][0] : 'No se pudo actualizar el concepto');
    } finally {
      setRegistrandoConcepto(false);
    }
  };

  const handleEliminarConcepto = (item) => {
    modal.confirm({
      title: 'Eliminar concepto',
      content: `¿Eliminar "${item.nombre}" por S/ ${Number(item.monto).toFixed(2)}? Esta acción no se puede deshacer.`,
      okText: 'Eliminar',
      okButtonProps: { danger: true },
      cancelText: 'Cancelar',
      onOk: async () => {
        try {
          await eliminarConceptoPeriodo(conceptoCicloId, conceptoColaborador.id, item.id);
          message.success('Concepto eliminado.');
          const data = await fetchConceptosPeriodo(conceptoCicloId, conceptoColaborador.id);
          setConceptosPeriodo(data);
        } catch (err) {
          message.error(err.response?.data?.errors ? Object.values(err.response.data.errors)[0][0] : 'No se pudo eliminar el concepto');
        }
      },
    });
  };

  const handleGuardarComprobanteRh = async (boletaId, values) => {
    setGuardandoComprobanteRh(true);
    try {
      await guardarComprobanteRh(boletaId, values);
      message.success('Comprobante de honorarios guardado');
      setComprobanteRhBoletaId(null);
    } catch (err) {
      message.error(err.response?.data?.errors ? Object.values(err.response.data.errors)[0][0] : 'No se pudo guardar el comprobante');
    } finally {
      setGuardandoComprobanteRh(false);
    }
  };

  const columnasCiclos = useMemo(() => [
    { title: 'Nombre', dataIndex: 'nombre', width: 200 },
    {
      title: 'Empresa',
      key: 'empresa',
      width: 160,
      render: (_, c) => <span className="font-semibold text-gray-700">{c.empresa?.nombre_comercial ?? '—'}</span>,
    },
    {
      title: 'Período',
      key: 'periodo',
      width: 200,
      render: (_, c) => `${c.fecha_inicio} — ${c.fecha_fin}`,
    },
    {
      title: 'Corte de asistencia',
      dataIndex: 'fecha_corte_asistencia',
      width: 170,
      render: (fecha) => fecha ?? '—',
    },
    { title: 'Fecha de pago', dataIndex: 'fecha_pago', width: 130 },
    {
      title: 'Estado',
      dataIndex: 'estado',
      width: 150,
      render: (estado, ciclo) => (
        <div className="flex items-center gap-1">
          <Tag color={CICLO_ESTADO_COLOR[estadoVisualCiclo(ciclo)] ?? 'default'}>{estadoVisualCiclo(ciclo)}</Tag>
          {ciclo.calculo_estado === 'en_proceso' && <Tag icon={<ReloadOutlined spin />} color="processing">calculando</Tag>}
        </div>
      ),
    },
    {
      title: 'Boletas',
      dataIndex: 'boletas_count',
      width: 90,
      render: (v) => v ?? 0,
    },
    {
      title: 'Acciones',
      key: 'acciones',
      width: 320,
      render: (_, ciclo) => (
        <div className="flex flex-wrap items-center gap-1">
          <Button size="small" onClick={() => { setCicloId(ciclo.id); setTabActiva('planilla'); }}>Ver planilla</Button>
          {puedeGestionarCiclos && (ciclo.boletas_count ?? 0) === 0 && (
            <Tooltip title="Editar fechas del ciclo">
              <Button size="small" icon={<EditOutlined />} onClick={() => setCicloEditar(ciclo)} />
            </Tooltip>
          )}
          {puedeGestionarCiclos && ['abierto', 'calculado', 'reabierto'].includes(ciclo.estado) && (
            <Tooltip title="Cambiar corte de asistencia">
              <Button size="small" icon={<CalendarOutlined />} onClick={() => setCicloCorteEditar(ciclo)} />
            </Tooltip>
          )}
          {puedeGestionarCiclos && (ciclo.boletas_count ?? 0) === 0 && (
            <Tooltip title="Eliminar ciclo">
              <Button size="small" danger icon={<DeleteOutlined />} onClick={() => handleEliminarCiclo(ciclo)} />
            </Tooltip>
          )}
          {puedeCalcular && ['abierto', 'calculado', 'reabierto'].includes(ciclo.estado) && (
            <Tooltip title={ciclo.calculo_estado === 'en_proceso' ? 'Ya hay un cálculo en curso' : (ciclo.estado !== 'abierto' ? 'Recalcular planilla' : 'Calcular planilla')}>
              <Button
                size="small"
                icon={<ReloadOutlined spin={ciclo.calculo_estado === 'en_proceso'} />}
                disabled={ciclo.calculo_estado === 'en_proceso'}
                onClick={() => handleCalcular(ciclo, ciclo.estado !== 'abierto' ? 'Recálculo de planilla' : undefined)}
              />
            </Tooltip>
          )}
          {puedeCerrarPeriodo && ['abierto', 'calculado', 'reabierto'].includes(ciclo.estado) && (
            <Tooltip title="Cerrar período">
              <Button size="small" icon={<LockOutlined />} onClick={() => handleCerrar(ciclo)} />
            </Tooltip>
          )}
          {puedeCerrarPeriodo && ciclo.estado === 'cerrado' && (
            <Tooltip title="Reabrir período">
              <Button size="small" icon={<UnlockOutlined />} onClick={() => handleReabrir(ciclo)} />
            </Tooltip>
          )}
          {puedePagar && ciclo.estado === 'cerrado' && (
            <Tooltip title="Marcar como pagado">
              <Button size="small" icon={<DollarCircleOutlined />} onClick={() => handleMarcarPagado(ciclo)} />
            </Tooltip>
          )}
        </div>
      ),
    },
    // eslint-disable-next-line react-hooks/exhaustive-deps
  ], [puedeGestionarCiclos, puedeCalcular, puedeCerrarPeriodo, puedePagar, cicloId]);

  const columnas = useMemo(() => [
    {
      title: 'Colaborador',
      key: 'colaborador',
      width: 240,
      render: (_, boleta) => (
        <div className="flex items-center gap-3">
          <Avatar style={{ backgroundColor: colorForName(boleta.colaborador?.nombre_completo) }}>
            {initialsForName(boleta.colaborador?.nombre_completo)}
          </Avatar>
          <div className="min-w-0">
            <p className="truncate font-semibold text-gray-900">{boleta.colaborador?.nombre_completo}</p>
            <p className="truncate text-xs text-gray-400">
              {boleta.colaborador?.cargo ?? boleta.colaborador?.legajo}
              {boleta.regimen_laboral === 'Locacion de Servicios' && ' · Recibo por honorarios'}
              {resumenAsistencia(boleta) && ` · ${resumenAsistencia(boleta)}`}
            </p>
            {boleta.colaborador?.fecha_cese && (
              <p className="text-xs font-semibold text-red-600">Cesado el {boleta.colaborador.fecha_cese.split('-').reverse().join('/')}</p>
            )}
            {avisosLegales(boleta.alertas).map((aviso) => (
              <Tooltip key={aviso.clave} title={aviso.texto}>
                <Tag color="red" className="mt-0.5 text-[10px]">{aviso.etiqueta}</Tag>
              </Tooltip>
            ))}
          </div>
        </div>
      ),
    },
    {
      title: 'Ingresos',
      dataIndex: 'total_ingresos',
      width: 130,
      align: 'right',
      render: (v) => <span className="text-gray-800">{soles(v)}</span>,
    },
    {
      title: 'Retenciones',
      key: 'retenciones',
      width: 150,
      align: 'right',
      render: (_, b) => {
        const retenciones = b.total_retenciones ?? b.total_egresos;
        const otros = Math.max(0, Number(b.total_egresos ?? 0) - Number(retenciones ?? 0));
        return (
          <div>
            <span className="text-red-500">{soles(retenciones)}</span>
            {otros > 0.004 && <p className="text-[11px] text-gray-400">+ {soles(otros)} otros desc.</p>}
          </div>
        );
      },
    },
    { title: 'Neto', dataIndex: 'neto_a_pagar', width: 130, align: 'right', render: (v) => <span className="font-semibold text-gray-900">{soles(v)}</span> },
    {
      title: <Tooltip title="Aporte del empleador (EsSalud o SIS). No se descuenta al trabajador.">EsSalud</Tooltip>,
      key: 'essalud',
      width: 110,
      align: 'right',
      render: (_, b) => <span className="text-blue-600">{b.aporte_empleador == null ? '—' : soles(b.aporte_empleador)}</span>,
    },
    {
      title: 'Estado',
      dataIndex: 'estado',
      width: 110,
      render: (estado) => <Tag color={ESTADO_COLOR[estado] ?? 'default'}>{ETIQUETA_ESTADO_BOLETA[estado] ?? estado}</Tag>,
    },
    {
      title: 'Correo',
      key: 'envio_correo',
      width: 120,
      render: (_, b) => <EstadoEnvioCorreo envio={b.envio_correo} boleta={b} />,
    },
    {
      title: 'Acciones',
      key: 'acciones',
      width: 210,
      // Jerarquía (pedido de Pieri): 1) la acción principal según el estado,
      // visible con texto; 2) las frecuentes como íconos (ver detalle y
      // descargar); 3) el resto en ⋯, agrupado y ordenado por uso.
      render: (_, boleta) => {
        const esRh = boleta.regimen_laboral === 'Locacion de Servicios';
        const anio = anioDeLaBoleta(boleta);
        const suspensionPendiente = esRh && puedeGestionarCiclos && anio && !(boleta.colaborador?.suspension_renta_4ta_confirmada_anios ?? []).includes(anio);
        // Correo: solo boletas pagadas de planilla (los locadores tienen RH). "Al día" = enviada o en cola y sin cambios después.
        const aplicaCorreo = boleta.estado === 'pagada' && !esRh && puedeAprobar;
        const correoEnviado = Boolean(boleta.envio_correo) && boleta.envio_correo.estado !== 'fallido' && !boleta.envio_correo.desactualizada;
        const principal = (() => {
          if (boleta.estado === 'calculada' && puedeAprobar) return { texto: 'Aprobar', icono: <CheckCircleOutlined />, onClick: () => handleAprobar(boleta) };
          if (boleta.estado === 'aprobada' && puedePagar) return { texto: 'Marcar pagada', icono: <BankOutlined />, onClick: () => handlePagar(boleta) };
          if (aplicaCorreo && !correoEnviado) return { texto: 'Enviar', icono: <MailOutlined />, onClick: () => abrirEnvioCorreo([boleta.id]), clave: 'correo' };
          return null;
        })();
        const grupos = [
          {
            key: 'ajustar',
            type: 'group',
            label: 'Ajustar esta boleta',
            children: [
              ...(boleta.estado === 'calculada' && puedeCalcular ? [{ key: 'he', icon: <ClockCircleOutlined />, label: 'Agregar horas extra y recalcular', onClick: () => setBoletaHorasExtra(boleta) }] : []),
              { key: 'conceptos', icon: <WalletOutlined />, label: esRh ? 'Registrar descuento' : 'Bono, descuento o reintegro', disabled: !puedeGestionarCiclos, onClick: () => abrirConceptos(boleta) },
            ],
          },
          {
            key: 'documentos',
            type: 'group',
            label: 'Documentos y envío',
            children: [
              ...(aplicaCorreo && principal?.clave !== 'correo'
                ? [{ key: 'correo', icon: <MailOutlined />, label: correoEnviado ? 'Reenviar por correo' : 'Enviar por correo', onClick: () => abrirEnvioCorreo([boleta.id]) }]
                : []),
              ...(!esRh && puedeAprobar && boleta.estado !== 'pagada'
                ? [{ key: 'correo-pendiente', icon: <MailOutlined />, disabled: true, label: <span title="Disponible cuando la boleta esté pagada">Enviar por correo <span className="text-xs">(al pagar)</span></span> }]
                : []),
              ...(esRh ? [{ key: 'rh', icon: <FileTextOutlined />, label: 'Comprobante de honorarios (RH)', disabled: !puedeGestionarCiclos, onClick: () => setComprobanteRhBoletaId(boleta.id) }] : []),
            ],
          },
          {
            key: 'colaborador',
            type: 'group',
            label: 'Datos del colaborador',
            children: esRh
              ? (suspensionPendiente ? [{ key: 'suspension', icon: <FileProtectOutlined />, label: `Confirmar suspensión de 4ta (${anio})`, onClick: () => setSuspensionBoleta(boleta) }] : [])
              : [
                { key: 'config', icon: <SettingOutlined />, label: 'Configuración de planilla', disabled: !puedeGestionarCiclos, onClick: () => abrirConfiguracion(boleta) },
                { key: 'retencion', icon: <AuditOutlined />, label: 'Retención judicial', onClick: () => setRetencionColaborador(boleta.colaborador) },
              ],
          },
        ].filter((g) => g.children.length > 0);
        const items = grupos.flatMap((g, i) => (i === 0 ? [g] : [{ type: 'divider', key: `d-${g.key}` }, g]));
        return (
          <div className="flex items-center justify-end gap-0.5">
            {principal && (
              <Button size="small" icon={principal.icono} onClick={principal.onClick} className="mr-1">
                {principal.texto}
              </Button>
            )}
            <Tooltip title={filasAbiertas.includes(boleta.id) ? 'Ocultar detalle' : 'Ver detalle'}>
              <Button size="small" type="text" icon={<EyeOutlined />} aria-label="Ver detalle" onClick={() => alternarDetalle(boleta.id)} />
            </Tooltip>
            <Tooltip title={boleta.estado === 'pagada' ? 'Descargar boleta oficial' : 'Vista previa (no oficial hasta que esté pagada)'}>
              <Button size="small" type="text" icon={<DownloadOutlined />} aria-label="Descargar boleta" onClick={() => setBoletaImprimirId(boleta.id)} />
            </Tooltip>
            <Dropdown trigger={['click']} placement="bottomRight" menu={{ items }}>
              <Badge dot={Boolean(suspensionPendiente)} offset={[-4, 4]}>
                <Button size="small" type="text" icon={<EllipsisOutlined />} aria-label="Más acciones" />
              </Badge>
            </Dropdown>
          </div>
        );
      },
    },
    // eslint-disable-next-line react-hooks/exhaustive-deps
  ], [puedeGestionarCiclos, puedeCalcular, puedeAprobar, puedePagar, ciclos, filasAbiertas]);

  if (!puedeVer) {
    return <Empty description="No tienes permiso para ver Gestión de Remuneraciones" className="mt-16" />;
  }

  return (
    <div className="space-y-4 font-manrope">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="flex flex-wrap items-center gap-2">
          <Select
            size="middle"
            className="w-72"
            loading={ciclosLoading}
            placeholder="Selecciona un ciclo remunerativo"
            showSearch={{
              optionFilterProp: 'title',
              filterOption: (input, option) =>
                option?.options ? undefined : `${option?.title ?? ''}`.toLowerCase().includes(input.toLowerCase()),
            }}
            value={cicloId}
            onChange={setCicloId}
            options={opcionesCiclo}
          />
          {puedeGestionarCiclos && (
            <Button icon={<PlusOutlined />} onClick={() => setNuevoCicloOpen(true)}>Nuevo ciclo</Button>
          )}
          <Select
            size="middle"
            className="w-44"
            value={tipoFiltro ?? 'todos'}
            onChange={(value) => setTipoFiltro(value === 'todos' ? null : value)}
            options={[
              { value: 'todos', label: 'Todos' },
              { value: 'planilla', label: 'Planilla dependiente' },
              { value: 'honorarios', label: 'Recibos por honorarios' },
            ]}
          />
        </div>
      </div>

      <div className="flex flex-wrap items-center gap-2">
        <MenusAccionesCiclo
          ciclo={cicloActivo}
          totalBoletas={resumen?.total_colaboradores ?? 0}
          seleccionadas={boletasSeleccionadas.length}
          exportando={exportandoPlanillaCiclo || exportandoPlanilla || exportandoComplementarias}
          acciones={{
            excelPlanilla: handleExportarPlanillaCiclo,
            boletasPdf: handleBoletasPdf,
            comisionesHe: () => setReporteComisionesHeOpen(true),
            resumenContable: () => setResumenContableModalOpen(true),
            excelPagada: handleExportarPlanillaPagada,
            excelReintegros: handleExportarComplementarias,
            plame: () => setPlameModalOpen(true),
            afpnet: () => setAfpNetModalOpen(true),
            telecredito: () => setTelecreditoBcpModalOpen(true),
            bbva: () => setBbvaNetCashModalOpen(true),
            pagoMasivo: puedePagar ? () => setPagoMasivoOpen(true) : null,
            importarRh: () => setImportarRhOpen(true),
            complementaria: () => setComplementariasModalOpen(true),
          }}
        />
        <Tooltip
          title={!cicloActivo ? 'Selecciona un ciclo remunerativo primero'
            : cicloActivo.estado === 'calculado' ? 'Comisiones para varios colaboradores: entran a la boleta y se pagan con el sueldo'
              : cicloActivo.estado === 'pagado' ? 'Comisiones del ciclo pagado: genera, aprueba y descarga su TXT'
              : cicloActivo.estado === 'cerrado' ? 'Ciclo cerrado: reábrelo, o márcalo como pagado para generar una complementaria'
                : 'Calcula la planilla primero'}
        >
          <Button
            icon={<DollarCircleOutlined />}
            disabled={!puedeCalcular || !['calculado', 'pagado'].includes(cicloActivo?.estado)}
            onClick={() => (cicloActivo?.estado === 'pagado' ? setComisionesModalOpen(true) : setGenerarComisionesOpen(true))}
          >
            Comisiones
          </Button>
        </Tooltip>
      </div>

      {cicloActivo && (
        <CierrePlanilla
          ciclo={cicloActivo}
          resumen={resumen}
          calculando={calculando}
          permisos={{
            calcular: puedeCalcular,
            aprobar: puedeAprobar,
            cerrar: puedeCerrarPeriodo,
            pagar: puedePagar,
            telecredito: puedeExportarTelecredito,
            bbva: puedeExportarBbvaNetCash,
          }}
          acciones={{
            calcular: () => handleCalcular(cicloActivo, cicloActivo.estado !== 'abierto' ? 'Recálculo de planilla' : undefined),
            cerrar: () => handleCerrar(cicloActivo),
            reabrir: () => handleReabrir(cicloActivo),
            marcarPagado: () => handleMarcarPagado(cicloActivo),
            verPlanilla: () => setTabActiva('planilla'),
            aprobarTodas: handleAprobarTodasCalculadas,
            aprobandoTodas,
            telecredito: () => setTelecreditoBcpModalOpen(true),
            bbva: () => setBbvaNetCashModalOpen(true),
            pagoMasivo: () => setPagoMasivoOpen(true),
            afpnet: () => setAfpNetModalOpen(true),
            plame: () => setPlameModalOpen(true),
            boletasPdf: handleBoletasPdf,
            preparandoEnvio,
            // Todas las boletas del ciclo (aprobadas o pagadas); el modal de
            // envío y el backend omiten locadores y a quien no tiene correo.
            enviarBoletas: async () => {
              setPreparandoEnvio(true);
              try {
                const ids = await fetchBoletasExportablesIds(cicloId, null, '');
                if (ids.length === 0) message.info('No hay boletas pagadas para enviar');
                else abrirEnvioCorreo(ids);
              } catch {
                message.error('No se pudieron preparar las boletas para el envío');
              } finally {
                setPreparandoEnvio(false);
              }
            },
          }}
        />
      )}

      <Tabs
        activeKey={tabActiva}
        onChange={setTabActiva}
        items={[
          {
            key: 'resumen',
            label: 'Resumen',
            children: (
              <ResumenCicloTab
                cicloId={cicloId}
                refrescarCon={`${cicloActivo?.estado ?? ''}-${cicloActivo?.calculo_estado ?? ''}-${resumen?.total_colaboradores ?? 0}-${resumen?.neto_a_pagar ?? 0}`}
                onIrATab={setTabActiva}
              />
            ),
          },          {
            key: 'planilla',
            label: 'Planilla',
            children: (
              <div>
                <Segmented
                  className="mb-4"
                  value={vistaPlanilla}
                  onChange={setVistaPlanilla}
                  options={[{ label: 'Planilla del ciclo', value: 'ciclo' }, { label: 'Proyectado de todas las empresas', value: 'proyectado' }]}
                />
                {vistaPlanilla === 'proyectado' ? (
                  <ProyectadoPlanillaTab
                    previsualizacion={previsualizacion}
                    previsualizacionLoading={previsualizacionLoading}
                    fetchPrevisualizacion={fetchPrevisualizacion}
                    exportarPrevisualizacionExcel={exportarPrevisualizacionExcel}
                    fetchPrevisualizacionDatosReporte={fetchPrevisualizacionDatosReporte}
                  />
                ) : cicloId ? (
                  <div className="space-y-3">
                    <PagosDelMesBar
                      ciclo={cicloActivo}
                      puedeGestionar={puedeGestionarCiclos}
                      onCargarExcel={() => setImportarConceptosOpen(true)}
                      onAbrirComplementarias={() => setComplementariasModalOpen(true)}
                    />
                    <Input.Search
                      allowClear
                      placeholder="Buscar colaborador por nombre o cargo"
                      className="w-72"
                      value={busquedaPlanilla}
                      onChange={(e) => setBusquedaPlanilla(e.target.value)}
                    />
                    {resumen && resumen.total_colaboradores > 0 && (
                      <AvanceAprobacion
                        porEstado={resumen.por_estado ?? {}}
                        total={resumen.total_colaboradores}
                        cicloEstado={cicloActivo?.estado}
                        puedeAprobar={puedeAprobar}
                        aprobando={aprobandoTodas}
                        onAprobarTodas={handleAprobarTodasCalculadas}
                        puedeSeleccionarExportables={puedeExportarBanco}
                        seleccionando={seleccionandoTodas}
                        onSeleccionarExportables={handleSeleccionarTodasExportables}
                      />
                    )}
                    {boletasSeleccionadas.length > 0 && (
                      <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-blue-200 bg-blue-50 px-4 py-2.5">
                        <span className="text-sm font-medium text-blue-900">
                          {boletasSeleccionadas.length} boleta{boletasSeleccionadas.length === 1 ? '' : 's'} seleccionada{boletasSeleccionadas.length === 1 ? '' : 's'}
                        </span>
                        <div className="flex flex-wrap gap-2">
                          <Button size="small" type="link" onClick={() => setBoletasSeleccionadas([])}>Limpiar</Button>

                          {boletasSeleccionadas.length > 0 && (
                            <Button size="small" icon={<PrinterOutlined />} onClick={() => { setBoletasImprimirIds(boletasSeleccionadas); setImprimirMasivoOpen(true); }}>
                              Imprimir {boletasSeleccionadas.length} boleta(s)
                            </Button>
                          )}
                          {puedeAprobar && boletasCorreoSeleccionadas.length > 0 && (
                            <Button size="small" icon={<MailOutlined />} onClick={() => abrirEnvioCorreo(boletasCorreoSeleccionadas)}>
                              Enviar boleta por correo ({boletasCorreoSeleccionadas.length})
                            </Button>
                          )}
                          {puedeAprobar && boletasCalculadasSeleccionadas.length > 0 && (
                            <Button type="primary" size="small" icon={<CheckCircleOutlined />} onClick={handleAprobarMasivo}>
                              Aprobar {boletasCalculadasSeleccionadas.length} calculada(s)
                            </Button>
                          )}
                          {puedePagar && boletasAprobadasSeleccionadas.length > 0 && (
                            <Button type="primary" size="small" icon={<BankOutlined />} onClick={handlePagarMasivo}>
                              Marcar {boletasAprobadasSeleccionadas.length} pagada(s)
                            </Button>
                          )}
                        </div>
                      </div>
                    )}
                    <Table
                      rowKey="id"
                      loading={boletasLoading}
                      dataSource={boletas}
                      columns={columnas}
                      rowClassName={(boleta) => (boleta.colaborador?.fecha_cese ? '[&>td]:!bg-red-50 hover:[&>td]:!bg-red-100' : '')}
                      scroll={{ x: 1000 }}
                      rowSelection={puedeSeleccionarBoletas ? {
                        selectedRowKeys: boletasSeleccionadas,
                        onChange: (keys, selectedRows) => {
                          setBoletasSeleccionadas(keys);
                          setBoletasSeleccionadasDatos((prev) => {
                            const disponibles = [...prev, ...selectedRows];
                            return keys.map((id) => disponibles.find((b) => b.id === id)).filter(Boolean);
                          });
                        },
                        preserveSelectedRowKeys: true,
                        getCheckboxProps: (boleta) => {
                          if (boleta.estado === 'calculada') return { disabled: !puedeAprobar };
                          if (boleta.estado === 'aprobada') return { disabled: !puedePagar && !puedeExportarBanco };
                          return { disabled: (!puedeExportarBanco && !puedeAprobar) || boleta.estado !== 'pagada' };
                        },
                      } : undefined}
                      pagination={{
                        current: pagination.current,
                        pageSize: pagination.pageSize,
                        total: pagination.total,
                        onChange: (page, pageSize) => fetchBoletas(cicloId, page, pageSize, tipoFiltro, busquedaPlanilla),
                      }}
                      expandable={{
                        expandedRowKeys: filasAbiertas,
                        onExpandedRowsChange: (keys) => setFilasAbiertas([...keys]),
                        expandedRowRender: (boleta) => <DetalleBoleta boletaId={boleta.id} verBoleta={verBoleta} />,
                      }}
                      summary={() => {
                        if (!resumen || boletas.length === 0) return null;

                        // Ant Design agrega columnas técnicas para expandir y
                        // seleccionar filas antes de las columnas declaradas.
                        const columnasTecnicas = 1 + (puedeSeleccionarBoletas ? 1 : 0);
                        const indiceIngresos = columnasTecnicas + 1;

                        return (
                          <Table.Summary fixed>
                            <Table.Summary.Row>
                              <Table.Summary.Cell index={0} colSpan={indiceIngresos}><strong>Totales</strong></Table.Summary.Cell>
                              <Table.Summary.Cell index={indiceIngresos} align="right"><strong className="text-green-600">{soles(resumen.total_ingresos)}</strong></Table.Summary.Cell>
                              <Table.Summary.Cell index={indiceIngresos + 1} align="right"><strong className="text-red-500">{soles(resumen.total_egresos)}</strong></Table.Summary.Cell>
                              <Table.Summary.Cell index={indiceIngresos + 2} align="right"><strong>{soles(resumen.neto_a_pagar)}</strong></Table.Summary.Cell>
                              <Table.Summary.Cell index={indiceIngresos + 3} colSpan={4} />
                            </Table.Summary.Row>
                          </Table.Summary>
                        );
                      }}
                      locale={{ emptyText: 'Este ciclo todavía no tiene boletas calculadas' }}
                    />
                  </div>
                ) : (
                  <Empty description="Selecciona o crea un ciclo remunerativo para comenzar" className="mt-8" />
                )}
              </div>
            ),
          },

          {
            key: 'ciclos',
            label: 'Ciclos',
            children: (
              <div>
                <Segmented
                  className="mb-4"
                  value={vistaCiclos}
                  onChange={setVistaCiclos}
                  options={[{ label: 'Por empresa', value: 'empresa' }, { label: 'Todos los ciclos', value: 'todos' }]}
                />
                {vistaCiclos === 'empresa' ? (
                  <CiclosPorEmpresaPanel
                    puedeGestionar={puedeGestionarCiclos}
                    onVerCiclo={(id) => { fetchCiclos().then(() => { setCicloId(id); setTabActiva('resumen'); }); }}
                    onCiclosGenerados={() => fetchCiclos()}
                  />
                ) : (
                  <Table
                    rowKey="id"
                    loading={ciclosLoading}
                    dataSource={ciclos}
                    columns={columnasCiclos}
                    scroll={{ x: 1060 }}
                    pagination={false}
                    locale={{ emptyText: 'Todavía no hay ciclos remunerativos — crea el primero con "Nuevo ciclo"' }}
                  />
                )}
              </div>
            ),
          },
          {
            key: 'beneficios',
            label: 'Beneficios',
            children: (
              <CtsGratificacionesTab
                fetchResumenBeneficio={fetchResumenBeneficio}
                calcularBeneficio={calcularBeneficio}
                pagarBeneficio={pagarBeneficio}
                registrarDepositosCts={registrarDepositosCts}
                descargarBoletaCts={descargarBoletaCts}
                descargarBoletasCts={descargarBoletasCts}
                previsualizarEnvioCts={previsualizarEnvioCts}
                enviarBoletasCtsPorCorreo={enviarBoletasCtsPorCorreo}
                validarTxtCtsBbva={validarTxtCtsBbva}
                previsualizarCtsExcel={previsualizarCtsExcel}
                importarCtsExcel={importarCtsExcel}
                esAdministrador={user?.role === 'administrador'}
                exportarTxtCtsBbva={exportarTxtCtsBbva}
                puedeExportarTxtBbva={puedeExportarBbvaNetCash}
                puedeExportarTxtBcp={puedeExportarTelecredito}
                empresaId={user?.empresa?.id}
                resumen={resumenBeneficio}
                loading={resumenBeneficioLoading}
                puedeCalcular={puedeCalcular}
                puedePagar={puedePagar}
              />
            ),
          },
          {
            key: 'aportes-previsionales',
            label: 'Aportes y retenciones',
            children: cicloId ? (
              <AportesPrevisionalesTab
                cicloId={cicloId}
                fetchAportesPrevisionales={fetchAportesPrevisionales}
                resumen={aportesPrevisionales}
                loading={aportesPrevisionalesLoading}
              />
            ) : (
              <Empty description="Selecciona o crea un ciclo remunerativo para comenzar" className="mt-8" />
            ),
          },          {
            key: 'ajustes',
            label: 'Ajustes',
            children: (
              <div>
                <Segmented
                  className="mb-4"
                  value={vistaAjustesValida}
                  onChange={setVistaAjustes}
                  options={opcionesAjustes}
                />
                {vistaAjustesValida === 'propuestas' && <PropuestasPortalPanel />}
                {vistaAjustesValida === 'consumo' && (cicloId ? (
                  <ConsumoComidaTab key={cicloId} ciclo={cicloActivo} puedeGestionar={puedeGestionarCiclos} />
                ) : (
                  <Empty description="Selecciona o crea un ciclo remunerativo para comenzar" className="mt-8" />
                ))}
                {vistaAjustesValida === 'pagos-semanales' && (
                  <PagosSemanalesZazuTab
                    puedeAprobar={puedeAprobar}
                    puedePagar={puedePagar}
                    puedeCalcular={puedeCalcular}
                    puedeExportarBbva={puedeExportarBbvaNetCash}
                  />
                )}
                {vistaAjustesValida === 'clases' && <GestionClasesExternas user={user} />}
              </div>
            ),
          },
        ]}
      />

      <NuevoCicloModal
        open={nuevoCicloOpen || !!cicloEditar}
        ciclo={cicloEditar}
        onCancel={() => { setNuevoCicloOpen(false); setCicloEditar(null); }}
        onSubmit={cicloEditar ? handleActualizarCiclo : handleCrearCiclo}
        loading={creandoCiclo}
      />
      <EditarCorteAsistenciaModal
        open={!!cicloCorteEditar}
        ciclo={cicloCorteEditar}
        loading={creandoCiclo}
        onCancel={() => setCicloCorteEditar(null)}
        onSubmit={handleActualizarCorteAsistencia}
      />

      <ConfiguracionNominaModal
        open={!!configuracionColaborador}
        onCancel={() => setConfiguracionColaborador(null)}
        onSubmit={handleGuardarConfiguracion}
        loading={guardandoConfiguracion}
        colaborador={configuracionColaborador}
        afps={afps}
      />

      {generarComisionesOpen && cicloActivo && (
        <GenerarComisionesModal
          ciclo={cicloActivo}
          fetchCandidatos={fetchCandidatosComisiones}
          generar={generarComisiones}
          onCerrar={() => setGenerarComisionesOpen(false)}
          onGenerado={() => {
            setGenerarComisionesOpen(false);
            recargar();
            // Ciclo pagado: se muestra la lista para aprobar el lote y descargar su TXT.
            if (cicloActivo.estado === 'pagado') { setComisionesVersion((v) => v + 1); setComisionesModalOpen(true); }
          }}
        />
      )}

      <SuspensionRenta4taModal
        open={!!suspensionBoleta}
        colaborador={suspensionBoleta?.colaborador}
        anio={suspensionBoleta ? anioDeLaBoleta(suspensionBoleta) : null}
        recalcula={suspensionBoleta?.estado === 'calculada'}
        submitting={guardandoSuspension}
        onConfirmar={handleConfirmarSuspension}
        onCancel={() => setSuspensionBoleta(null)}
      />

      <RegistrarConceptoModal
        open={!!conceptoColaborador}
        onCancel={() => { setConceptoColaborador(null); setConceptoCicloId(null); }}
        onSubmit={handleRegistrarConcepto}
        onUpdate={handleActualizarConcepto}
        onDelete={handleEliminarConcepto}
        loading={registrandoConcepto}
        colaborador={conceptoColaborador}
        conceptos={conceptosPeriodo}
        conceptosLoading={conceptosPeriodoLoading}
        catalogo={catalogoConceptos}
        esHonorarios={conceptoEsHonorarios}
        pagoPorClases={!!user?.empresa?.pago_por_clases_habilitado}
      />

      <AgregarHorasExtraBoletaModal
        open={!!boletaHorasExtra}
        onCancel={() => setBoletaHorasExtra(null)}
        onSubmit={handleRegistrarHorasExtraBoleta}
        loading={guardandoHorasExtra}
        boleta={boletaHorasExtra}
        ciclo={ciclos.find((c) => c.id === boletaHorasExtra?.ciclo_id)}
      />

      <BoletaImprimibleModal
        open={!!boletaImprimirId}
        onCancel={() => setBoletaImprimirId(null)}
        boletaId={boletaImprimirId}
        verBoleta={verBoleta}
      />
      <BoletasImprimirMasivoModal
        open={imprimirMasivoOpen}
        onCancel={() => setImprimirMasivoOpen(false)}
        cicloId={cicloId}
        boletaIds={boletasImprimirIds}
        imprimirBoletasMasivo={imprimirBoletasMasivo}
      />

      <ComprobanteRhModal
        open={!!comprobanteRhBoletaId}
        onCancel={() => setComprobanteRhBoletaId(null)}
        boletaId={comprobanteRhBoletaId}
        verBoleta={verBoleta}
        submitting={guardandoComprobanteRh}
        onGuardar={handleGuardarComprobanteRh}
      />

      <PdtPlameModal
        open={plameModalOpen}
        onCancel={() => setPlameModalOpen(false)}
        ciclo={cicloActivo}
        boletaIds={boletasSeleccionadas}
        fetchValidacion={fetchPlameValidacion}
        exportarPlame={exportarPlame}
      />
      <ImportarComprobantesRhModal open={importarRhOpen} onCancel={() => setImportarRhOpen(false)} ciclo={cicloActivo} importar={importarComprobantesRh} />

      <AfpNetModal
        open={afpNetModalOpen}
        onCancel={() => setAfpNetModalOpen(false)}
        ciclo={cicloActivo}
        fetchValidacion={fetchAfpNetValidacion}
        exportarAfpNet={exportarAfpNet}
      />

      <TelecreditoBcpModal
        open={telecreditoBcpModalOpen}
        onCancel={() => setTelecreditoBcpModalOpen(false)}
        ciclo={cicloActivo}
        boletaIds={boletasSeleccionadas}
        fetchValidacion={fetchTelecreditoBcpValidacion}
        exportarTelecreditoBcp={exportarTelecreditoBcp}
      />

      <BbvaNetCashModal
        open={bbvaNetCashModalOpen}
        onCancel={() => setBbvaNetCashModalOpen(false)}
        ciclo={cicloActivo}
        boletaIds={boletasSeleccionadas}
        fetchValidacion={fetchBbvaNetCashValidacion}
        exportarBbvaNetCash={exportarBbvaNetCash}
      />

      <EnviarBoletasCorreoModal
        open={enviarBoletasCorreoOpen}
        onCancel={() => setEnviarBoletasCorreoOpen(false)}
        onEnviado={() => {
          setEnviarBoletasCorreoOpen(false);
          setBoletasSeleccionadas([]);
          recargar();
        }}
        origenId={cicloId}
        ids={boletasCorreoIds}
        previsualizar={previsualizarEnvioBoletas}
        enviarCorreo={enviarBoletasPorCorreo}
      />

      <ReporteComisionesHeModal
        open={reporteComisionesHeOpen}
        onCancel={() => setReporteComisionesHeOpen(false)}
        ciclo={cicloActivo}
        exportarComisionesHorasExtraExcel={exportarComisionesHorasExtraExcel}
      />

      <ResumenContableModal
        open={resumenContableModalOpen}
        onCancel={() => setResumenContableModalOpen(false)}
        ciclo={cicloActivo}
        fetchResumenContable={fetchResumenContable}
        fetchReporteEjecutivoDatos={fetchReporteEjecutivoDatos}
        exportarReporteEjecutivoExcel={exportarReporteEjecutivoExcel}
        onVerPlanilla={(id) => {
          setCicloId(id);
          setTabActiva('planilla');
          setResumenContableModalOpen(false);
        }}
      />

      <PagoMasivoModal
        open={pagoMasivoOpen}
        onClose={() => setPagoMasivoOpen(false)}
        onCambio={() => { fetchCiclos(); recargar(); }}
      />
      {cicloActivo && (
        <ImportarConceptosModal
          open={importarConceptosOpen}
          ciclo={cicloActivo}
          onClose={() => setImportarConceptosOpen(false)}
        />
      )}
      <RetencionJudicialModal
        open={Boolean(retencionColaborador)}
        colaborador={retencionColaborador}
        puedeEditar={puedeGestionarCiclos}
        onClose={() => setRetencionColaborador(null)}
      />
      <PlanillasComplementariasModal
        open={complementariasModalOpen}
        onCancel={() => setComplementariasModalOpen(false)}
        ciclo={cicloActivo}
        boletaIds={boletasSeleccionadas}
        boletasSeleccionadas={boletasSeleccionadasDatos}
        api={{ exportarExcelBono, importarExcelBono, fetchComplementarias, crearComplementaria, fetchDescansosSemanales, reintegrarDescansosSemanales, fetchDescuentosComplementaria, reintegrarDescuentosComplementaria, fetchFeriadosHistoricos, crearRegularizacionFeriadoHistorico, fetchHorasExtraPendientesComplementaria, crearComplementariaHorasExtra, agregarHorasExtraComplementaria, fetchColaboradoresPorAsistencia, aplicarBonoPorAsistencia, fetchCatalogoConceptos, agregarConceptoComplementaria, eliminarConceptoComplementaria, fetchColaboradoresDisponiblesComplementaria, agregarColaboradoresComplementaria, eliminarComplementaria, aprobarComplementaria, reabrirComplementaria, pagarComplementaria, exportarComplementaria, exportarComplementariasMasivo }}
        permisos={{ calcular: puedeCalcular, aprobar: puedeAprobar, pagar: puedePagar, telecredito: puedeExportarTelecredito, bbva: puedeExportarBbvaNetCash }}
        catalogoConceptos={catalogoConceptos}
        crearComisionesComplementaria={crearComisionesComplementaria}
      />
      <PlanillasComplementariasModal
        key={`comisiones-${comisionesVersion}`}
        soloComisiones
        open={comisionesModalOpen}
        onCancel={() => setComisionesModalOpen(false)}
        onNuevaComision={() => setGenerarComisionesOpen(true)}
        ciclo={cicloActivo}
        boletaIds={[]}
        api={{ exportarExcelBono, importarExcelBono, fetchComplementarias, crearComplementaria, fetchDescansosSemanales, reintegrarDescansosSemanales, fetchDescuentosComplementaria, reintegrarDescuentosComplementaria, fetchFeriadosHistoricos, crearRegularizacionFeriadoHistorico, fetchHorasExtraPendientesComplementaria, crearComplementariaHorasExtra, agregarHorasExtraComplementaria, fetchColaboradoresPorAsistencia, aplicarBonoPorAsistencia, fetchCatalogoConceptos, agregarConceptoComplementaria, eliminarConceptoComplementaria, fetchColaboradoresDisponiblesComplementaria, agregarColaboradoresComplementaria, eliminarComplementaria, aprobarComplementaria, reabrirComplementaria, pagarComplementaria, exportarComplementaria, exportarComplementariasMasivo }}
        permisos={{ calcular: puedeCalcular, aprobar: puedeAprobar, pagar: puedePagar, telecredito: puedeExportarTelecredito, bbva: puedeExportarBbvaNetCash }}
        catalogoConceptos={catalogoConceptos}
      />
    </div>
  );
}
