import { ClockCircleFilled, HomeFilled, MenuOutlined, TeamOutlined, WalletFilled } from '@ant-design/icons';

/**
 * Barra inferior en pantallas pequeñas (Figma «Móvil · Inicio», 47:3132).
 * Solo muestra destinos a los que el usuario tiene acceso; «Más» abre el
 * menú lateral completo.
 */
export default function BarraNavegacionMovil({ user, seccion, onSelect, onMas }) {
  const esAdmin = user?.role === 'administrador';
  const p = (clave) => esAdmin || user?.permisos?.includes(clave);

  const destinos = [
    { key: 'inicio', icono: <HomeFilled />, texto: 'Inicio', visible: true },
    { key: 'nominas-personas', icono: <TeamOutlined />, texto: 'Personas', visible: p('horarios.ver') || p('nominas.ver') },
    { key: 'nominas-asistencias', icono: <ClockCircleFilled />, texto: 'Asistencias', visible: p('asistencia.ver') },
    { key: 'nominas-remuneraciones', icono: <WalletFilled />, texto: 'Nómina', visible: p('nominas.ver') },
  ].filter((d) => d.visible);

  return (
    <nav className="fixed inset-x-0 bottom-0 z-20 flex border-t border-gray-300 bg-white p-2 font-manrope lg:hidden">
      {destinos.map((d) => {
        const activo = seccion === d.key;
        return (
          <button
            key={d.key}
            type="button"
            onClick={() => onSelect(d.key)}
            aria-current={activo ? 'page' : undefined}
            className={`flex min-w-0 flex-1 cursor-pointer flex-col items-center gap-0.5 py-1 ${activo ? 'text-agento-blue' : 'text-gray-700'}`}
          >
            <span className="text-sm leading-5">{d.icono}</span>
            <span className="text-xs leading-4 font-medium">{d.texto}</span>
          </button>
        );
      })}
      <button
        type="button"
        onClick={onMas}
        className="flex min-w-0 flex-1 cursor-pointer flex-col items-center gap-0.5 py-1 text-gray-700"
      >
        <span className="text-sm leading-5"><MenuOutlined /></span>
        <span className="text-xs leading-4 font-medium">Más</span>
      </button>
    </nav>
  );
}
