import { App, Select } from 'antd';
import { useEffect, useState } from 'react';
import { useEmpresas } from '../hooks/useEmpresas';

/**
 * Selector de empresa activa. Mismo mecanismo de cambio de empresa que
 * Header.jsx (PUT /empresas/{id}/activar y refresco del usuario).
 *
 * Props de presentación (todas opcionales):
 *  - className: ancho del selector (por defecto w-56, para áreas de filtros).
 *  - etiqueta: texto pequeño sobre el selector (p. ej. en el panel lateral).
 *  - ocultarSiUnica: no se dibuja si el usuario solo puede elegir una empresa.
 */
export default function EmpresaActivaFiltro({ user, onUserRefresh, className = 'w-56', etiqueta, ocultarSiUnica = false, compacto = false }) {
  const { message } = App.useApp();
  const { empresas, fetchEmpresas, activarEmpresa } = useEmpresas();
  const [switching, setSwitching] = useState(false);

  useEffect(() => {
    fetchEmpresas();
  }, [fetchEmpresas]);

  const handleChange = async (empresaId) => {
    // Bloquea selecciones mientras la anterior sigue en vuelo — dos cambios
    // de empresa disparados casi juntos podían resolverse en cualquier
    // orden (activar B, activar C, pero la respuesta de B llega última) y
    // dejaban al usuario viendo la empresa equivocada o el selector vacío.
    if (switching || empresaId === user?.empresa?.id) return;

    setSwitching(true);
    try {
      await activarEmpresa(empresaId);
      await Promise.all([fetchEmpresas(), onUserRefresh?.()]);
    } catch {
      message.error('No se pudo cambiar de empresa');
    } finally {
      setSwitching(false);
    }
  };

  const opciones = empresas
    .filter((empresa) => empresa.activa)
    .map((empresa) => ({ value: empresa.id, label: empresa.nombre_comercial }));

  // Variante del encabezado (Figma «Top bar», context/Empresa): pastilla con
  // la etiqueta «Empresa» y la empresa activa. Con una sola empresa se
  // muestra el nombre sin desplegable.
  if (compacto) {
    return (
      <div className="flex h-9 items-center gap-2 rounded-md border border-gray-300 bg-white pl-3 whitespace-nowrap">
        <span className="text-xs leading-4 font-medium text-gray-700">Empresa</span>
        {opciones.length <= 1 ? (
          <span className="pr-3 text-sm leading-5 font-medium text-gray-900">{user?.empresa?.nombre_comercial}</span>
        ) : (
          <Select
            value={user?.empresa?.id}
            onChange={handleChange}
            loading={switching}
            disabled={switching}
            variant="borderless"
            popupMatchSelectWidth={false}
            className="min-w-32 font-medium [&_.ant-select-selector]:!pl-0"
            showSearch
            optionFilterProp="label"
            options={opciones}
          />
        )}
      </div>
    );
  }

  if (ocultarSiUnica && opciones.length <= 1) return null;

  const selector = (
    <Select
      value={user?.empresa?.id}
      onChange={handleChange}
      loading={switching}
      disabled={switching}
      className={className}
      showSearch
      optionFilterProp="label"
      options={opciones}
    />
  );

  if (!etiqueta) return selector;

  return (
    <div>
      <p className="mb-1.5 text-xs text-white/50">{etiqueta}</p>
      {selector}
    </div>
  );
}
