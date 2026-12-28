/**
 * Reglas de fechas de un ciclo remunerativo (mismas que valida el backend en
 * POST /ciclos-remunerativos-por-empresa): fin posterior al inicio, corte de
 * asistencia dentro del período y pago no antes del fin.
 */
export function reglasFechasCiclo() {
  return {
    fecha_fin: ({ getFieldValue }) => ({
      validator(_, valor) {
        const inicio = getFieldValue('fecha_inicio');
        if (!valor || !inicio || valor.isAfter(inicio, 'day')) return Promise.resolve();
        return Promise.reject(new Error('Debe ser posterior a la fecha de inicio'));
      },
    }),
    fecha_corte_asistencia: ({ getFieldValue }) => ({
      validator(_, valor) {
        const inicio = getFieldValue('fecha_inicio');
        const fin = getFieldValue('fecha_fin');
        if (!valor || !inicio || !fin) return Promise.resolve();
        if (valor.isBefore(inicio, 'day') || valor.isAfter(fin, 'day')) {
          return Promise.reject(new Error('Debe estar dentro del período'));
        }
        return Promise.resolve();
      },
    }),
    fecha_pago: ({ getFieldValue }) => ({
      validator(_, valor) {
        const fin = getFieldValue('fecha_fin');
        if (!valor || !fin || !valor.isBefore(fin, 'day')) return Promise.resolve();
        return Promise.reject(new Error('No puede ser anterior al fin del período'));
      },
    }),
  };
}
