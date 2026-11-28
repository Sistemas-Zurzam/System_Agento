import { useCallback, useState } from 'react';
import api from '../../../services/api';

/**
 * Integraciones de la empresa (Configuraciones → Integraciones): catálogo de sistemas externos que Agento sabe
 * recibir y las credenciales (tokens) que la empresa ya generó. El token en claro solo llega al crear una
 * credencial: el listado nunca lo incluye.
 */
export function useIntegraciones(empresaId) {
  const [proveedores, setProveedores] = useState([]);
  const [credenciales, setCredenciales] = useState([]);
  const [loading, setLoading] = useState(false);

  const fetchIntegraciones = useCallback(async () => {
    if (!empresaId) return;
    setLoading(true);
    try {
      const { data } = await api.get(`/empresas/${empresaId}/integraciones`);
      setProveedores(data.data.proveedores);
      setCredenciales(data.data.credenciales);
    } finally {
      setLoading(false);
    }
  }, [empresaId]);

  const crearCredencial = useCallback(
    async (values) => {
      const { data } = await api.post(`/empresas/${empresaId}/integraciones/credenciales`, values);
      await fetchIntegraciones();
      return data.data; // { credencial, token, endpoint }
    },
    [empresaId, fetchIntegraciones],
  );

  const revocarCredencial = useCallback(
    async (credencialId) => {
      await api.post(`/empresas/${empresaId}/integraciones/credenciales/${credencialId}/revocar`);
      await fetchIntegraciones();
    },
    [empresaId, fetchIntegraciones],
  );

  return { proveedores, credenciales, loading, fetchIntegraciones, crearCredencial, revocarCredencial };
}
