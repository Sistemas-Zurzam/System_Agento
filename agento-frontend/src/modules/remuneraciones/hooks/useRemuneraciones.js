import { useCallback, useState } from 'react';
import api from '../../../services/api';

export function useRemuneraciones() {
  const [ciclos, setCiclos] = useState([]);
  const [ciclosLoading, setCiclosLoading] = useState(false);

  const [boletas, setBoletas] = useState([]);
  const [boletasLoading, setBoletasLoading] = useState(false);
  const [pagination, setPagination] = useState({ current: 1, pageSize: 25, total: 0 });

  const [resumen, setResumen] = useState(null);
  const [resumenLoading, setResumenLoading] = useState(false);

  const [afps, setAfps] = useState([]);
  const [catalogoConceptos, setCatalogoConceptos] = useState([]);

  const [resumenBeneficio, setResumenBeneficio] = useState(null);
  const [resumenBeneficioLoading, setResumenBeneficioLoading] = useState(false);

  // { fecha_desde, fecha_hasta, dias, empresas, totales, filas } — ver BoletaController::previsualizar().
  const [previsualizacion, setPrevisualizacion] = useState(null);
  const [previsualizacionLoading, setPrevisualizacionLoading] = useState(false);

  const [aportesPrevisionales, setAportesPrevisionales] = useState(null);
  const [aportesPrevisionalesLoading, setAportesPrevisionalesLoading] = useState(false);

  const fetchCiclos = useCallback(async () => {
    setCiclosLoading(true);
    try {
      const { data } = await api.get('/ciclos-remunerativos', { params: { per_page: 50 } });
      setCiclos(data.data);
      return data.data;
    } finally {
      setCiclosLoading(false);
    }
  }, []);

  const crearCiclo = useCallback(async (values) => {
    const { data } = await api.post('/ciclos-remunerativos', values);
    return data.data;
  }, []);

  const actualizarCiclo = useCallback(async (cicloId, values) => {
    const { data } = await api.put(`/ciclos-remunerativos/${cicloId}`, values);
    return data.data;
  }, []);

  const actualizarCorteAsistencia = useCallback(async (cicloId, fecha_corte_asistencia) => {
    const { data } = await api.patch(`/ciclos-remunerativos/${cicloId}/corte-asistencia`, { fecha_corte_asistencia });
    return data.data;
  }, []);

  const eliminarCiclo = useCallback(async (cicloId) => {
    await api.delete(`/ciclos-remunerativos/${cicloId}`);
  }, []);

  const calcularPlanilla = useCallback(async (cicloId, motivoRecalculo) => {
    const { data } = await api.post(`/ciclos-remunerativos/${cicloId}/calcular`, {
      motivo_recalculo: motivoRecalculo || undefined,
    });
    return data;
  }, []);

  const fetchEstadoCalculo = useCallback(async (cicloId) => {
    const { data } = await api.get(`/ciclos-remunerativos/${cicloId}/estado-calculo`);
    return data;
  }, []);

  const cerrarCiclo = useCallback(async (cicloId) => {
    const { data } = await api.patch(`/ciclos-remunerativos/${cicloId}/cerrar`);
    return data.data;
  }, []);

  const fetchIncidenciasPendientesCierre = useCallback(async (cicloId) => {
    const { data } = await api.get(`/ciclos-remunerativos/${cicloId}/incidencias-pendientes-cierre`);
    return data.data;
  }, []);

  const resolverIncidenciaPendiente = useCallback(async (cicloId, incidenciaId, accion, motivo) => {
    const { data } = await api.patch(`/ciclos-remunerativos/${cicloId}/incidencias-pendientes-cierre/${incidenciaId}`, { accion, motivo });
    return data;
  }, []);

  const reabrirCiclo = useCallback(async (cicloId) => {
    const { data } = await api.patch(`/ciclos-remunerativos/${cicloId}/reabrir`);
    return data.data;
  }, []);

  const marcarCicloPagado = useCallback(async (cicloId) => {
    const { data } = await api.patch(`/ciclos-remunerativos/${cicloId}/marcar-pagado`);
    return data.data;
  }, []);

  const fetchBoletas = useCallback(async (cicloId, page = 1, perPage = 25, tipo = null, busqueda = null) => {
    setBoletasLoading(true);
    try {
      const { data } = await api.get(`/ciclos-remunerativos/${cicloId}/boletas`, {
        params: { page, per_page: perPage, tipo: tipo || undefined, busqueda: busqueda || undefined },
      });
      setBoletas(data.data);
      setPagination({
        current: data.meta.current_page,
        pageSize: data.meta.per_page,
        total: data.meta.total,
      });
      return data.data;
    } finally {
      setBoletasLoading(false);
    }
  }, []);

  // estado = 'calculada' trae solo las calculadas ("Aprobar las N calculadas"); sin estado, aprobadas y pagadas.
  const fetchBoletasExportablesIds = useCallback(async (cicloId, tipo = null, busqueda = null, estado = null) => {
    const { data } = await api.get(`/ciclos-remunerativos/${cicloId}/boletas-exportables/ids`, {
      params: { tipo: tipo || undefined, busqueda: busqueda || undefined, estado: estado || undefined },
    });
    return data.data;
  }, []);

  const fetchResumen = useCallback(async (cicloId, tipo = null, busqueda = null) => {
    setResumenLoading(true);
    try {
      const { data } = await api.get(`/ciclos-remunerativos/${cicloId}/resumen`, {
        params: { tipo: tipo || undefined, busqueda: busqueda || undefined },
      });
      setResumen(data);
      return data;
    } finally {
      setResumenLoading(false);
    }
  }, []);

  const fetchResumenContable = useCallback(async (params) => {
    const { data } = await api.get('/ciclos-remunerativos-resumen-contable', { params });
    return data;
  }, []);

  const fetchReporteEjecutivoDatos = useCallback(async (params) => {
    const { data } = await api.get('/ciclos-remunerativos-reporte-ejecutivo/datos', { params });
    return data;
  }, []);

  const fetchComplementarias = useCallback(async (cicloId) => {
    const { data } = await api.get(`/ciclos-remunerativos/${cicloId}/complementarias`);
    return data.data;
  }, []);

  const fetchDescansosSemanales = useCallback(async (cicloId, boletaIds) => {
    const { data } = await api.get(`/ciclos-remunerativos/${cicloId}/complementarias/descansos-semanales`, { params: { boleta_ids: boletaIds } });
    return data.data;
  }, []);
  const reintegrarDescansosSemanales = useCallback(async (cicloId, semanas, motivo) => {
    const { data } = await api.post(`/ciclos-remunerativos/${cicloId}/complementarias/descansos-semanales`, {
      semanas, motivo, sin_descanso_sustitutorio: true, sin_pago_previo: true,
    });
    return data.data;
  }, []);

  const crearComplementaria = useCallback(async (cicloId, boletaIds, motivo) => {
    const { data } = await api.post(`/ciclos-remunerativos/${cicloId}/complementarias`, { boleta_ids: boletaIds, motivo });
    return data.data;
  }, []);

  const crearComisionesComplementaria = useCallback(async (cicloId, comisiones, motivo) => {
    const { data } = await api.post(`/ciclos-remunerativos/${cicloId}/complementarias/comisiones`, { comisiones, motivo });
    return data.data;
  }, []);

  const fetchDescuentosComplementaria = useCallback(async (cicloId, boletaIds) => {
    const { data } = await api.get(`/ciclos-remunerativos/${cicloId}/complementarias/descuentos`, { params: { boleta_ids: boletaIds } });
    return data.data;
  }, []);

  const reintegrarDescuentosComplementaria = useCallback(async (cicloId, descuentos, motivo) => {
    const { data } = await api.post(`/ciclos-remunerativos/${cicloId}/complementarias/reintegrar-descuentos`, { descuentos, motivo });
    return data.data;
  }, []);

  const fetchFeriadosHistoricos = useCallback(async (cicloId) => {
    const { data } = await api.get(`/ciclos-remunerativos/${cicloId}/complementarias/feriados-historicos`);
    return data.data;
  }, []);

  const fetchHorasExtraPendientesComplementaria = useCallback(async (cicloId, boletaIds = []) => {
    const { data } = await api.get(`/ciclos-remunerativos/${cicloId}/complementarias/horas-extra-pendientes`, { params: { boleta_ids: boletaIds } });
    return data.data;
  }, []);

  const crearComplementariaHorasExtra = useCallback(async (cicloId, horasDetectadas, horasManuales, motivo) => {
    const { data } = await api.post(`/ciclos-remunerativos/${cicloId}/complementarias/horas-extra`, {
      horas_detectadas: horasDetectadas, horas_manuales: horasManuales, motivo,
    });
    return data.data;
  }, []);

  const agregarHorasExtraComplementaria = useCallback(async (id, horasDetectadas, horasManuales) => {
    const { data } = await api.post(`/planillas-complementarias/${id}/horas-extra`, {
      horas_detectadas: horasDetectadas, horas_manuales: horasManuales,
    });
    return data.data;
  }, []);

  const fetchColaboradoresPorAsistencia = useCallback(async (cicloId, dias, operador, conceptoId, reporte = {}) => {
    const { data } = await api.get(`/ciclos-remunerativos/${cicloId}/complementarias/colaboradores-por-asistencia`, {
      params: { dias, operador, concepto_id: conceptoId, ...reporte },
    });
    return data.data;
  }, []);

  const aplicarBonoPorAsistencia = useCallback(async (cicloId, payload) => {
    const { data } = await api.post(`/ciclos-remunerativos/${cicloId}/complementarias/bono-por-asistencia`, payload);
    return data.data;
  }, []);

  const exportarExcelBono = useCallback(async (cicloId, mes, montoBase, areaId) => {
    const response = await api.get(`/ciclos-remunerativos/${cicloId}/complementarias/bono-asistencia/excel`,
      { params: { mes, monto_base: montoBase, area_id: areaId }, responseType: 'blob' });
    const url = URL.createObjectURL(response.data);
    const a = document.createElement('a'); a.href = url; a.download = `Bono_asistencia_${mes}.xlsx`;
    document.body.appendChild(a); a.click(); a.remove(); URL.revokeObjectURL(url);
  }, []);

  const importarExcelBono = useCallback(async (cicloId, archivo, opciones = {}) => {
    const form = new FormData(); form.append('archivo', archivo);
    Object.entries(opciones).forEach(([clave, valor]) => { if (valor !== null && valor !== undefined) form.append(clave, String(valor)); });
    const { data } = await api.post(`/ciclos-remunerativos/${cicloId}/complementarias/bono-asistencia/excel`, form);
    return data.data;
  }, []);

  const importarComprobantesRh = useCallback(async (cicloId, archivo, fechaPago, confirmar = false) => {
    const form = new FormData();
    form.append('archivo', archivo); form.append('fecha_pago', fechaPago); form.append('confirmar', confirmar ? '1' : '0');
    const { data } = await api.post(`/ciclos-remunerativos/${cicloId}/comprobantes-rh/importar`, form);
    return data.data;
  }, []);

  const agregarConceptoComplementaria = useCallback(async (detalleId, conceptoId, conceptoDefinicionId, monto, motivo) => {
    const { data } = await api.post(`/planillas-complementarias-detalles/${detalleId}/conceptos`, {
      concepto_id: conceptoId, concepto_definicion_id: conceptoDefinicionId, monto, motivo,
    });
    return data.data;
  }, []);

  const eliminarConceptoComplementaria = useCallback(async (detalleId, lineaId) => {
    const { data } = await api.delete(`/planillas-complementarias-detalles/${detalleId}/conceptos/${lineaId}`);
    return data.data;
  }, []);

  const fetchColaboradoresDisponiblesComplementaria = useCallback(async (id, busqueda = null) => {
    const { data } = await api.get(`/planillas-complementarias/${id}/colaboradores-disponibles`, {
      params: { busqueda: busqueda || undefined },
    });
    return data.data;
  }, []);

  const agregarColaboradoresComplementaria = useCallback(async (id, boletaIds) => {
    const { data } = await api.post(`/planillas-complementarias/${id}/colaboradores`, { boleta_ids: boletaIds });
    return data.data;
  }, []);

  const eliminarComplementaria = useCallback(async (id) => {
    await api.delete(`/planillas-complementarias/${id}`);
  }, []);

  const aprobarComplementaria = useCallback(async (id) => {
    const { data } = await api.patch(`/planillas-complementarias/${id}/aprobar`);
    return data.data;
  }, []);

  const reabrirComplementaria = useCallback(async (id, motivo) => {
    const { data } = await api.patch(`/planillas-complementarias/${id}/reabrir`, { motivo });
    return data.data;
  }, []);

  const pagarComplementaria = useCallback(async (id, referenciaPago) => {
    const { data } = await api.patch(`/planillas-complementarias/${id}/pagar`, { referencia_pago: referenciaPago });
    return data.data;
  }, []);

  const exportarComplementaria = useCallback(async (id, banco, parametros) => {
    const response = await api.post(`/planillas-complementarias/${id}/${banco}/exportar`, parametros, { responseType: 'blob' });
    const contentType = response.headers?.['content-type'] ?? '';
    if (contentType.includes('application/json')) return { descargado: false, ...JSON.parse(await response.data.text()) };
    const nombre = response.headers?.['content-disposition']?.match(/filename="?([^";]+)"?/)?.[1] ?? `COMPLEMENTARIA_${id}.txt`;
    const url = window.URL.createObjectURL(response.data);
    const enlace = document.createElement('a'); enlace.href = url; enlace.download = nombre;
    document.body.appendChild(enlace); enlace.click(); enlace.remove(); window.URL.revokeObjectURL(url);
    return { descargado: true };
  }, []);

  const exportarComplementariasMasivo = useCallback(async (cicloId, banco, complementariaIds, parametros) => {
    const response = await api.post(`/ciclos-remunerativos/${cicloId}/complementarias/${banco}/exportar-masivo`,
      { complementaria_ids: complementariaIds, ...parametros }, { responseType: 'blob' });
    const contentType = response.headers?.['content-type'] ?? '';
    if (contentType.includes('application/json')) return { descargado: false, ...JSON.parse(await response.data.text()) };
    const nombre = response.headers?.['content-disposition']?.match(/filename="?([^";]+)"?/)?.[1] ?? `REINTEGROS_${cicloId}.txt`;
    const url = window.URL.createObjectURL(response.data);
    const enlace = document.createElement('a'); enlace.href = url; enlace.download = nombre;
    document.body.appendChild(enlace); enlace.click(); enlace.remove(); window.URL.revokeObjectURL(url);
    return { descargado: true };
  }, []);

  const verBoleta = useCallback(async (boletaId) => {
    const { data } = await api.get(`/boletas/${boletaId}`);
    return data.data;
  }, []);

  const previsualizarEnvioBoletas = useCallback(async (cicloId, boletaIds, reenviar = false) => {
    const { data } = await api.post(`/ciclos-remunerativos/${cicloId}/boletas/envio-correo/previsualizar`, { boleta_ids: boletaIds, reenviar });
    return data.data;
  }, []);

  const enviarBoletasPorCorreo = useCallback(async (cicloId, boletaIds, reenviar = false) => {
    const { data } = await api.post(`/ciclos-remunerativos/${cicloId}/boletas/envio-correo`, { boleta_ids: boletaIds, reenviar });
    return data.data;
  }, []);

  const imprimirBoletasMasivo = useCallback(async (cicloId, boletaIds) => {
    const { data } = await api.post(`/ciclos-remunerativos/${cicloId}/boletas/imprimir-masivo`, { boleta_ids: boletaIds });
    return data.data;
  }, []);

  const guardarComprobanteRh = useCallback(async (boletaId, valores) => {
    const { data } = await api.patch(`/boletas/${boletaId}/comprobante-rh`, valores);
    return data.data;
  }, []);

  const aprobarBoleta = useCallback(async (boletaId) => {
    const { data } = await api.patch(`/boletas/${boletaId}/aprobar`);
    return data.data;
  }, []);

  const fetchIncidenciasPendientesAprobar = useCallback(async (boletaId) => {
    const { data } = await api.get(`/boletas/${boletaId}/incidencias-pendientes-aprobar`);
    return data.data;
  }, []);

  const aprobarBoletasMasivo = useCallback(async (cicloId, boletaIds) => {
    const { data } = await api.patch(`/ciclos-remunerativos/${cicloId}/boletas/aprobar-masivo`, { ids: boletaIds });
    return data;
  }, []);

  const fetchIncidenciasPendientesAprobarMasivo = useCallback(async (cicloId, boletaIds) => {
    const { data } = await api.post(`/ciclos-remunerativos/${cicloId}/boletas/incidencias-pendientes-aprobar-masivo`, { ids: boletaIds });
    return data.data;
  }, []);

  const pagarBoleta = useCallback(async (boletaId, referenciaPago) => {
    const { data } = await api.patch(`/boletas/${boletaId}/pagar`, { referencia_pago: referenciaPago });
    return data.data;
  }, []);

  const pagarBoletasMasivo = useCallback(async (cicloId, boletaIds, referenciaPago) => {
    const { data } = await api.patch(`/ciclos-remunerativos/${cicloId}/boletas/pagar-masivo`, { ids: boletaIds, referencia_pago: referenciaPago });
    return data;
  }, []);

  const fetchAfps = useCallback(async () => {
    const { data } = await api.get('/afps');
    setAfps(data.data);
    return data.data;
  }, []);

  const fetchCatalogoConceptos = useCallback(async () => {
    const { data } = await api.get('/conceptos-remuneracion');
    setCatalogoConceptos(data.data);
    return data.data;
  }, []);

  const fetchResumenBeneficio = useCallback(async (tipo, anio) => {
    setResumenBeneficioLoading(true);
    try {
      const { data } = await api.get('/beneficios-sociales/resumen', { params: { tipo, anio } });
      setResumenBeneficio(data);
      return data;
    } finally {
      setResumenBeneficioLoading(false);
    }
  }, []);

  const calcularBeneficio = useCallback(async (tipo, anio) => {
    const { data } = await api.post('/beneficios-sociales/calcular', { tipo, anio });
    setResumenBeneficio(data);
    return data;
  }, []);

  const formularioCtsExcel = (tipo, anio, archivo) => {
    const formData = new FormData();
    formData.append('archivo', archivo);
    formData.append('tipo', tipo);
    formData.append('anio', anio);
    return formData;
  };

  const previsualizarCtsExcel = useCallback(async (tipo, anio, archivo) => {
    const { data } = await api.post('/beneficios-sociales/cts/excel/previsualizar', formularioCtsExcel(tipo, anio, archivo));
    return data.data;
  }, []);

  const importarCtsExcel = useCallback(async (tipo, anio, archivo) => {
    const { data } = await api.post('/beneficios-sociales/cts/excel', formularioCtsExcel(tipo, anio, archivo));
    setResumenBeneficio(data);
    return data;
  }, []);

  const pagarBeneficio = useCallback(async (beneficioId, referenciaPago) => {
    const { data } = await api.patch(`/beneficios-sociales/${beneficioId}/pagar`, { referencia_pago: referenciaPago });
    setResumenBeneficio(data);
    return data;
  }, []);

  const registrarDepositoBeneficio = useCallback(async (detalleId, deposito) => {
    const { data } = await api.post(`/beneficios-sociales/detalles/${detalleId}/depositos-cts`, deposito);
    setResumenBeneficio(data);
    return data;
  }, []);

  // CTS: depósito masivo, boleta de CTS (hoja de liquidación) y su envío por correo.
  const registrarDepositosCts = useCallback(async (beneficioId, deposito) => {
    const { data } = await api.post(`/beneficios-sociales/${beneficioId}/cts/depositos`, deposito);
    return data.data;
  }, []);

  const descargarPdf = useCallback(async (peticion, nombreDefecto) => {
    const response = await peticion;
    const nombre = (response.headers?.['content-disposition'] ?? '').match(/filename="?([^";]+)"?/)?.[1] ?? nombreDefecto;
    const url = window.URL.createObjectURL(response.data);
    const enlace = document.createElement('a');
    enlace.href = url;
    enlace.download = nombre;
    document.body.appendChild(enlace);
    enlace.click();
    enlace.remove();
    window.URL.revokeObjectURL(url);
  }, []);

  const descargarBoletaCts = useCallback((detalleId) =>
    descargarPdf(api.get(`/beneficios-sociales/detalles/${detalleId}/boleta-cts`, { responseType: 'blob' }), 'boleta-cts.pdf'),
  [descargarPdf]);

  const descargarBoletasCts = useCallback((beneficioId, detalleIds) =>
    descargarPdf(api.post(`/beneficios-sociales/${beneficioId}/cts/boletas`, { detalle_ids: detalleIds }, { responseType: 'blob' }), 'boletas-cts.pdf'),
  [descargarPdf]);

  const validarTxtCtsBbva = useCallback(async (beneficioId, detalleIds) => {
    const { data } = await api.post(`/beneficios-sociales/${beneficioId}/cts/txt-bbva/validacion`, { detalle_ids: detalleIds });
    return data.data;
  }, []);

  const exportarTxtCtsBbva = useCallback((beneficioId, detalleIds) =>
    descargarPdf(api.post(`/beneficios-sociales/${beneficioId}/cts/txt-bbva`, { detalle_ids: detalleIds }, { responseType: 'blob' }), 'BBVA_CTS.txt'),
  [descargarPdf]);

  const previsualizarEnvioCts = useCallback(async (beneficioId, detalleIds, reenviar = false) => {
    const { data } = await api.post(`/beneficios-sociales/${beneficioId}/cts/envio-correo/previsualizar`, { detalle_ids: detalleIds, reenviar });
    return data.data;
  }, []);

  const enviarBoletasCtsPorCorreo = useCallback(async (beneficioId, detalleIds, reenviar = false) => {
    const { data } = await api.post(`/beneficios-sociales/${beneficioId}/cts/envio-correo`, { detalle_ids: detalleIds, reenviar });
    return data.data;
  }, []);

  // Confirmación anual de la constancia de suspensión de retenciones de 4ta
  // (Personas) y recálculo de una sola boleta (Nóminas).
  const confirmarSuspensionRenta4ta = useCallback(async (colaboradorId, anio, presento) => {
    const { data } = await api.post(`/colaboradores/${colaboradorId}/suspension-renta-4ta`, { anio, presento });
    return data.data;
  }, []);

  const recalcularBoleta = useCallback(async (boletaId) => {
    const { data } = await api.post(`/boletas/${boletaId}/recalcular`);
    return data.data;
  }, []);

  // «Generar comisiones»: el backend decide el destino (boleta o complementaria) según el estado del ciclo.
  const fetchCandidatosComisiones = useCallback(async (cicloId) => {
    const { data } = await api.get(`/ciclos-remunerativos/${cicloId}/comisiones/candidatos`);
    return data.data;
  }, []);

  const generarComisiones = useCallback(async (cicloId, comisiones, motivo) => {
    const { data } = await api.post(`/ciclos-remunerativos/${cicloId}/comisiones`, { comisiones, motivo });
    return data.data;
  }, []);

  const actualizarConfiguracionNomina = useCallback(async (colaboradorId, values) => {
    const { data } = await api.put(`/colaboradores/${colaboradorId}/configuracion-nomina`, values);
    return data.data;
  }, []);

  const fetchConceptosPeriodo = useCallback(async (cicloId, colaboradorId) => {
    const { data } = await api.get(`/ciclos-remunerativos/${cicloId}/colaboradores/${colaboradorId}/conceptos`);
    return data.data;
  }, []);

  const registrarConceptoPeriodo = useCallback(async (cicloId, colaboradorId, values) => {
    const { data } = await api.post(`/ciclos-remunerativos/${cicloId}/colaboradores/${colaboradorId}/conceptos`, values);
    return data.data;
  }, []);

  const registrarHorasExtraEnBoleta = useCallback(async (cicloId, colaboradorId, values) => {
    const { data } = await api.post(`/ciclos-remunerativos/${cicloId}/colaboradores/${colaboradorId}/horas-extra-manuales`, values);
    return data.data;
  }, []);

  const actualizarConceptoPeriodo = useCallback(async (cicloId, colaboradorId, conceptoPeriodoId, values) => {
    const { data } = await api.put(`/ciclos-remunerativos/${cicloId}/colaboradores/${colaboradorId}/conceptos/${conceptoPeriodoId}`, values);
    return data.data;
  }, []);

  const eliminarConceptoPeriodo = useCallback(async (cicloId, colaboradorId, conceptoPeriodoId) => {
    await api.delete(`/ciclos-remunerativos/${cicloId}/colaboradores/${colaboradorId}/conceptos/${conceptoPeriodoId}`);
  }, []);

  const fetchPlameValidacion = useCallback(async (cicloId, boletaIds = []) => {
    const params = boletaIds.length > 0 ? { boleta_ids: boletaIds } : {};
    const { data } = await api.get(`/ciclos-remunerativos/${cicloId}/plame-validacion`, { params });
    return data;
  }, []);

  /**
   * Los 3 endpoints de exportación PLAME responden de dos formas distintas
   * según el caso (Sección 52 del encargo): un ZIP binario cuando se pudo
   * generar, o un JSON de error/estado estructurado (ciclo no pagado,
   * archivos bloqueados, sin registros aplicables) — nunca un 500. Como
   * axios necesita `responseType: 'blob'` para poder recibir el ZIP, el
   * caso JSON llega igual como Blob y hay que decodificarlo a mano
   * mirando el Content-Type real de la respuesta.
   */
  const exportarPlame = useCallback(async (cicloId, tipo, boletaIds = []) => {
    let response;
    try {
      response = await api.post(
        `/ciclos-remunerativos/${cicloId}/plame/exportar/${tipo}`,
        boletaIds.length > 0 ? { boleta_ids: boletaIds } : {},
        { responseType: 'blob' },
      );
    } catch (err) {
      if (err.response) {
        response = err.response;
      } else {
        throw err;
      }
    }

    const contentType = response.headers?.['content-type'] ?? '';
    if (contentType.includes('application/json')) {
      const texto = await response.data.text();
      return { descargado: false, ...JSON.parse(texto) };
    }

    const disposicion = response.headers?.['content-disposition'] ?? '';
    const nombreArchivo = disposicion.match(/filename="?([^"]+)"?/)?.[1] ?? `PLAME_${tipo}.zip`;

    const url = window.URL.createObjectURL(response.data);
    const enlace = document.createElement('a');
    enlace.href = url;
    enlace.download = nombreArchivo;
    document.body.appendChild(enlace);
    enlace.click();
    enlace.remove();
    window.URL.revokeObjectURL(url);

    return { descargado: true };
  }, []);

  const fetchAportesPrevisionales = useCallback(async (cicloId) => {
    setAportesPrevisionalesLoading(true);
    try {
      const { data } = await api.get(`/ciclos-remunerativos/${cicloId}/aportes-previsionales`);
      setAportesPrevisionales(data);
      return data;
    } finally {
      setAportesPrevisionalesLoading(false);
    }
  }, []);

  const fetchAfpNetValidacion = useCallback(async (cicloId) => {
    const { data } = await api.get(`/ciclos-remunerativos/${cicloId}/afpnet-validacion`);
    return data;
  }, []);

  /**
   * Completamente independiente de exportarPlame() (Sección 3 del encargo
   * AFPnet: AFPnet no comparte código con PLAME) — misma estrategia de
   * decodificar ZIP/archivo binario vs. JSON de error mirando el
   * Content-Type real, pero sin ningún import compartido.
   */
  const exportarAfpNet = useCallback(async (cicloId, formato) => {
    let response;
    try {
      response = await api.post(`/ciclos-remunerativos/${cicloId}/afpnet/exportar/${formato}`, {}, { responseType: 'blob' });
    } catch (err) {
      if (err.response) {
        response = err.response;
      } else {
        throw err;
      }
    }

    const contentType = response.headers?.['content-type'] ?? '';
    if (contentType.includes('application/json')) {
      const texto = await response.data.text();
      return { descargado: false, ...JSON.parse(texto) };
    }

    const disposicion = response.headers?.['content-disposition'] ?? '';
    const extension = formato === 'excel' ? 'xlsx' : 'txt';
    const nombreArchivo = disposicion.match(/filename="?([^"]+)"?/)?.[1] ?? `AFPnet.${extension}`;

    const url = window.URL.createObjectURL(response.data);
    const enlace = document.createElement('a');
    enlace.href = url;
    enlace.download = nombreArchivo;
    document.body.appendChild(enlace);
    enlace.click();
    enlace.remove();
    window.URL.revokeObjectURL(url);

    return { descargado: true };
  }, []);

  const crearRegularizacionFeriadoHistorico = useCallback(async (cicloId, boletaIds, fechaFeriado, motivo) => {
    const { data } = await api.post(`/ciclos-remunerativos/${cicloId}/complementarias/regularizacion-feriado-historico`, {
      boleta_ids: boletaIds,
      fecha_feriado: fechaFeriado,
      sin_descanso_sustitutorio: true,
      sin_pago_previo: true,
      motivo,
    });
    return data.data;
  }, []);

  // "Excel de la planilla" (menú Exportar): detalle por colaborador y concepto, desde que el ciclo está calculado.
  const exportarPlanillaExcel = useCallback(async (cicloId) => {
    const response = await api.get(`/ciclos-remunerativos/${cicloId}/planilla/excel`, { responseType: 'blob' });
    const disposicion = response.headers?.['content-disposition'] ?? '';
    const nombreArchivo = disposicion.match(/filename="?([^";]+)"?/)?.[1] ?? 'Planilla.xlsx';
    const url = window.URL.createObjectURL(response.data);
    const enlace = document.createElement('a');
    enlace.href = url;
    enlace.download = nombreArchivo;
    document.body.appendChild(enlace);
    enlace.click();
    enlace.remove();
    window.URL.revokeObjectURL(url);
  }, []);

  const exportarPlanillaPagadaExcel = useCallback(async (cicloId) => {
    const response = await api.get(`/ciclos-remunerativos/${cicloId}/planilla-pagada/excel`, { responseType: 'blob' });
    const disposicion = response.headers?.['content-disposition'] ?? '';
    const nombreArchivo = disposicion.match(/filename="?([^";]+)"?/)?.[1] ?? 'Planilla_pagada.xlsx';
    const url = window.URL.createObjectURL(response.data);
    const enlace = document.createElement('a');
    enlace.href = url;
    enlace.download = nombreArchivo;
    document.body.appendChild(enlace);
    enlace.click();
    enlace.remove();
    window.URL.revokeObjectURL(url);
  }, []);

  const exportarReporteEjecutivoExcel = useCallback(async ({ periodo, estado, categoria, empresaId, cargos }) => {
    const response = await api.get('/ciclos-remunerativos-reporte-ejecutivo/excel', {
      params: {
        periodo,
        estado: estado || undefined,
        categoria: categoria || undefined,
        empresa_id: empresaId || undefined,
        cargos: cargos?.length ? cargos : undefined,
      },
      responseType: 'blob',
    });
    const disposicion = response.headers?.['content-disposition'] ?? '';
    const nombreArchivo = disposicion.match(/filename="?([^";]+)"?/)?.[1] ?? 'Reporte_ejecutivo_remuneraciones.xlsx';
    const url = window.URL.createObjectURL(response.data);
    const enlace = document.createElement('a');
    enlace.href = url;
    enlace.download = nombreArchivo;
    document.body.appendChild(enlace);
    enlace.click();
    enlace.remove();
    window.URL.revokeObjectURL(url);
  }, []);

  const descargarExcelComplementarias = useCallback(async (ruta, nombreDefecto, params) => {
    const response = await api.get(ruta, { responseType: 'blob', params });
    const disposicion = response.headers?.['content-disposition'] ?? '';
    const nombreArchivo = disposicion.match(/filename="?([^";]+)"?/)?.[1] ?? nombreDefecto;
    const url = window.URL.createObjectURL(response.data);
    const enlace = document.createElement('a');
    enlace.href = url;
    enlace.download = nombreArchivo;
    document.body.appendChild(enlace);
    enlace.click();
    enlace.remove();
    window.URL.revokeObjectURL(url);
  }, []);

  const exportarComplementariasExcel = useCallback((cicloId) =>
    descargarExcelComplementarias(`/ciclos-remunerativos/${cicloId}/complementarias/excel`, 'Planillas_complementarias.xlsx'),
  [descargarExcelComplementarias]);

  const exportarComisionesHorasExtraExcel = useCallback((cicloId, rango) =>
    descargarExcelComplementarias(`/ciclos-remunerativos/${cicloId}/complementarias/comisiones-horas-extra/excel`, 'Comisiones_horas_extra.xlsx', rango),
  [descargarExcelComplementarias]);

  /**
   * Completamente independiente de PLAME/AFPnet (Sección 3 del encargo
   * Telecrédito: ni un import ni una función compartida) — la validación
   * es POST porque depende de parámetros (cuenta de cargo, fecha de
   * proceso, subtipo), a diferencia de PLAME/AFPnet que no necesitan
   * ninguno.
   */
  const fetchTelecreditoBcpValidacion = useCallback(async (cicloId, parametros) => {
    const { data } = await api.post(`/ciclos-remunerativos/${cicloId}/telecredito-bcp/validacion`, parametros);
    return data;
  }, []);

  const exportarTelecreditoBcp = useCallback(async (cicloId, parametros) => {
    let response;
    try {
      response = await api.post(`/ciclos-remunerativos/${cicloId}/telecredito-bcp/exportar`, parametros, { responseType: 'blob' });
    } catch (err) {
      if (err.response) {
        response = err.response;
      } else {
        throw err;
      }
    }

    const contentType = response.headers?.['content-type'] ?? '';
    if (contentType.includes('application/json')) {
      const texto = await response.data.text();
      return { descargado: false, ...JSON.parse(texto) };
    }

    const disposicion = response.headers?.['content-disposition'] ?? '';
    const nombreArchivo = disposicion.match(/filename="?([^"]+)"?/)?.[1] ?? 'TELECREDITO_BCP.txt';

    const url = window.URL.createObjectURL(response.data);
    const enlace = document.createElement('a');
    enlace.href = url;
    enlace.download = nombreArchivo;
    document.body.appendChild(enlace);
    enlace.click();
    enlace.remove();
    window.URL.revokeObjectURL(url);

    return { descargado: true };
  }, []);

  /**
   * BBVA Net Cash — completamente independiente de Telecrédito BCP (ni un
   * import ni una función compartida). A diferencia de Telecrédito, el
   * único parámetro operativo es `subtipo`: el backend resuelve solo la
   * cuenta de cargo y la fecha de proceso desde la empresa/ciclo.
   */
  const fetchBbvaNetCashValidacion = useCallback(async (cicloId, parametros) => {
    const { data } = await api.post(`/ciclos-remunerativos/${cicloId}/bbva-netcash/validacion`, parametros);
    return data;
  }, []);

  const exportarBbvaNetCash = useCallback(async (cicloId, parametros) => {
    let response;
    try {
      response = await api.post(`/ciclos-remunerativos/${cicloId}/bbva-netcash/exportar`, parametros, { responseType: 'blob' });
    } catch (err) {
      if (err.response) {
        response = err.response;
      } else {
        throw err;
      }
    }

    const contentType = response.headers?.['content-type'] ?? '';
    if (contentType.includes('application/json')) {
      const texto = await response.data.text();
      return { descargado: false, ...JSON.parse(texto) };
    }

    const disposicion = response.headers?.['content-disposition'] ?? '';
    const nombreArchivo = disposicion.match(/filename="?([^"]+)"?/)?.[1] ?? 'BBVA_NETCASH.txt';

    const url = window.URL.createObjectURL(response.data);
    const enlace = document.createElement('a');
    enlace.href = url;
    enlace.download = nombreArchivo;
    document.body.appendChild(enlace);
    enlace.click();
    enlace.remove();
    window.URL.revokeObjectURL(url);

    return { descargado: true };
  }, []);

  /**
   * Previsualización mensual continua — no requiere ciclo (Sección 5/32 de
   * la documentación funcional). Nunca persiste nada en el backend.
   */
  const fetchPrevisualizacion = useCallback(async (params) => {
    setPrevisualizacionLoading(true);
    try {
      const { data } = await api.get('/planilla/previsualizar', { params });
      setPrevisualizacion(data.data);
      return data.data;
    } finally {
      setPrevisualizacionLoading(false);
    }
  }, []);

  /** Datos del Proyectado para la vista imprimible en PDF (misma forma que fetchReporteEjecutivoDatos). */
  const fetchPrevisualizacionDatosReporte = useCallback(async (params) => {
    const { data } = await api.get('/planilla/previsualizar/datos-reporte', { params });
    return data;
  }, []);

  const exportarPrevisualizacionExcel = useCallback(async (params) => {
    const response = await api.get('/planilla/previsualizar/excel', { params, responseType: 'blob' });
    const disposicion = response.headers?.['content-disposition'] ?? '';
    const nombreArchivo = disposicion.match(/filename="?([^";]+)"?/)?.[1] ?? 'Proyectado_planilla.xlsx';
    const url = window.URL.createObjectURL(response.data);
    const enlace = document.createElement('a');
    enlace.href = url;
    enlace.download = nombreArchivo;
    document.body.appendChild(enlace);
    enlace.click();
    enlace.remove();
    window.URL.revokeObjectURL(url);
    return nombreArchivo;
  }, []);

  return {
    ciclos,
    ciclosLoading,
    fetchCiclos,
    crearCiclo,
    actualizarCiclo, actualizarCorteAsistencia,
    eliminarCiclo,
    calcularPlanilla,
    fetchEstadoCalculo,
    cerrarCiclo,
    fetchIncidenciasPendientesCierre,
    resolverIncidenciaPendiente,
    reabrirCiclo,
    marcarCicloPagado,
    boletas,
    boletasLoading,
    pagination,
    fetchBoletas,
    fetchBoletasExportablesIds,
    resumen,
    resumenLoading,
    fetchResumen,
    fetchResumenContable,
    fetchReporteEjecutivoDatos,
    fetchComplementarias,
    crearComplementaria,
    crearComisionesComplementaria,
    fetchFeriadosHistoricos,
    fetchHorasExtraPendientesComplementaria,
    crearComplementariaHorasExtra,
    agregarHorasExtraComplementaria,
    fetchColaboradoresPorAsistencia,
    exportarExcelBono,
    importarExcelBono, importarComprobantesRh,
    aplicarBonoPorAsistencia,
    crearRegularizacionFeriadoHistorico,
    agregarConceptoComplementaria,
    eliminarConceptoComplementaria,
    fetchColaboradoresDisponiblesComplementaria,
    agregarColaboradoresComplementaria,
    eliminarComplementaria,
    aprobarComplementaria,
    reabrirComplementaria,
    pagarComplementaria,
    exportarComplementaria,
    exportarComplementariasMasivo,
    verBoleta,
    imprimirBoletasMasivo,
    previsualizarEnvioBoletas,
    enviarBoletasPorCorreo,
    aprobarBoleta,
    fetchIncidenciasPendientesAprobar,
    aprobarBoletasMasivo,
    fetchIncidenciasPendientesAprobarMasivo,
    pagarBoleta,
    pagarBoletasMasivo,
    fetchDescuentosComplementaria,
    fetchDescansosSemanales,
    reintegrarDescansosSemanales,
    reintegrarDescuentosComplementaria,
    guardarComprobanteRh,
    afps,
    fetchAfps,
    catalogoConceptos,
    fetchCatalogoConceptos,
    resumenBeneficio,
    resumenBeneficioLoading,
    fetchResumenBeneficio,
    calcularBeneficio,
    pagarBeneficio,
    registrarDepositoBeneficio,
    registrarDepositosCts,
    descargarBoletaCts,
    descargarBoletasCts,
    previsualizarEnvioCts,
    enviarBoletasCtsPorCorreo,
    validarTxtCtsBbva,
    previsualizarCtsExcel,
    importarCtsExcel,
    exportarTxtCtsBbva,
    actualizarConfiguracionNomina,
    confirmarSuspensionRenta4ta,
    recalcularBoleta,
    fetchCandidatosComisiones,
    generarComisiones,
    fetchConceptosPeriodo,
    registrarConceptoPeriodo,
    registrarHorasExtraEnBoleta,
    actualizarConceptoPeriodo,
    eliminarConceptoPeriodo,
    previsualizacion,
    previsualizacionLoading,
    fetchPrevisualizacion,
    exportarPrevisualizacionExcel,
    fetchPrevisualizacionDatosReporte,
    aportesPrevisionales,
    aportesPrevisionalesLoading,
    fetchAportesPrevisionales,
    fetchPlameValidacion,
    exportarPlame,
    fetchAfpNetValidacion,
    exportarAfpNet,
    exportarPlanillaExcel,
    exportarPlanillaPagadaExcel,
    exportarReporteEjecutivoExcel,
    exportarComplementariasExcel,
    exportarComisionesHorasExtraExcel,
    fetchTelecreditoBcpValidacion,
    exportarTelecreditoBcp,
    fetchBbvaNetCashValidacion,
    exportarBbvaNetCash,
  };
}
