import api from '../../../services/api';

/**
 * Lecturas del Inicio. Solo endpoints existentes:
 *  - Nómina (todas las empresas autorizadas): /ciclos-remunerativos-por-empresa
 *  - Asistencia (empresa activa del token): incidencias, períodos y resumen
 * Cada uno exige su propio permiso en el backend; quien no lo tiene recibe
 * 403 y el Inicio simplemente omite ese bloque.
 */
export const inicioApi = {
  ciclosPorEmpresa: (periodo) =>
    api.get('/ciclos-remunerativos-por-empresa', { params: { periodo } }).then(({ data }) => data),

  incidenciasPendientes: (fechaDesde, fechaHasta) =>
    api.get('/asistencia/incidencias', {
      params: { fecha_desde: fechaDesde, fecha_hasta: fechaHasta, estado: 'pendiente', per_page: 1 },
    }).then(({ data }) => data.total ?? 0),

  periodosAsistencia: (fechaDesde, fechaHasta) =>
    api.get('/asistencia/periodos', {
      params: { fecha_desde: fechaDesde, fecha_hasta: fechaHasta, per_page: 25 },
    }).then(({ data }) => data.data ?? []),

  estadisticasDia: (fecha) =>
    api.get('/asistencia/resumen', {
      params: { fecha_desde: fecha, fecha_hasta: fecha, per_page: 1 },
    }).then(({ data }) => data.stats ?? {}),
};
