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
  // Clase «sin confirmar» en el sistema externo que sí se dictó: se confirma en Agento (motivo obligatorio).
  confirmarClase: (claseId, motivo) => api.post(`/clases-externas/clases/${claseId}/confirmar`, { motivo }).then(datos),
  revertirConfirmacion: (claseId, motivo) => api.delete(`/clases-externas/clases/${claseId}/confirmacion`, { data: { motivo } }).then(datos),
  resumenLote: (id) => api.get(`/clases-externas/lotes/${id}/resumen`).then(datos),
  anularDescuento: (claseId, motivo) => api.post(`/clases-externas/clases/${claseId}/anular-descuento`, { motivo }).then(datos),
  revertirAnulacionDescuento: (claseId, motivo) => api.delete(`/clases-externas/clases/${claseId}/anulacion-descuento`, { data: { motivo } }).then(datos),
};
