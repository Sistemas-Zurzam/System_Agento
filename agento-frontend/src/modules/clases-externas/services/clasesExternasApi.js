import api from '../../../services/api';

/**
 * Clases dictadas que informan sistemas externos como Firme Studio. Aquí solo se revisan los lotes (ver, recalcular montos
 * estimados, anular): el pago se calcula en el ciclo mensual de Nóminas con las clases del período.
 */
const datos = (respuesta) => respuesta.data.data;

export const clasesExternasApi = {
  listarLotes: (params = {}) => api.get('/clases-externas/lotes', { params }).then((r) => r.data),
  obtenerLote: (id) => api.get(`/clases-externas/lotes/${id}`).then(datos),
  calcular: (id) => api.post(`/clases-externas/lotes/${id}/calcular`).then(datos),
  anular: (id, motivo) => api.post(`/clases-externas/lotes/${id}/anular`, { motivo }).then(datos),
};
