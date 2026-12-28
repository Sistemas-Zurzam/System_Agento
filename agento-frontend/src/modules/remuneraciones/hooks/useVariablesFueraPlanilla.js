import { useCallback } from 'react';
import api from '../../../services/api';

/** Horas extra y comisiones pagadas fuera de las planillas de Agento (promedio de la gratificación). */
export function useVariablesFueraPlanilla() {
  const listar = useCallback(async (tipo, anio) => {
    const { data } = await api.get('/beneficios-sociales/variables-fuera-planilla', { params: { tipo, anio } });
    return data.data;
  }, []);

  const registrar = useCallback(async (datos) => {
    const { data } = await api.post('/beneficios-sociales/variables-fuera-planilla', datos);
    return data.data;
  }, []);

  const eliminar = useCallback(async (id) => {
    await api.delete(`/beneficios-sociales/variables-fuera-planilla/${id}`);
  }, []);

  return { listar, registrar, eliminar };
}
