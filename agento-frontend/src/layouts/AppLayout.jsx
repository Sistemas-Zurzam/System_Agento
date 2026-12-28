import { App, Layout } from 'antd';
import { useEffect, useState } from 'react';
import BarraNavegacionMovil from '../components/layout/BarraNavegacionMovil';
import Header from '../components/layout/Header';
import Sidebar from '../components/layout/Sidebar';
import GestionEmpresas from '../pages/configuraciones/GestionEmpresas';
import GestionPersonas from '../pages/nominas/GestionPersonas';
import GestionLiquidaciones from '../pages/nominas/GestionLiquidaciones';
import GestionRemuneraciones from '../pages/nominas/GestionRemuneraciones';
import GestionAsistencias from '../modules/asistencia/pages/GestionAsistencias';
import GestionTickets from '../pages/soporte/GestionTickets';
import GestionSeleccion from '../modules/reclutamiento/pages/GestionSeleccion';
import GestionCrm from '../modules/crm/pages/GestionCrm';
import { VISTAS_CRM } from '../modules/crm/constants/crm';
import { useEmpresas } from '../modules/configuracion/hooks/useEmpresas';
import Inicio from '../modules/inicio/pages/Inicio';
import { useResumenInicio } from '../modules/inicio/hooks/useResumenInicio';

const { Content } = Layout;

const SECCIONES = {
  inicio: { title: null, subtitle: null },
  'configuraciones-empresas': { title: 'Configuraciones', subtitle: 'Gestión de empresas' },
  // Personas ya tiene su propio título en la página (Figma 26:1369).
  'nominas-personas': { title: null, subtitle: null },
  // Remuneraciones muestra su propio título («Cierre de planilla · Mes»).
  'nominas-remuneraciones': { title: null, subtitle: null },
  // Asistencias ya tiene su propio título y ruta en la página (Figma 24:1097).
  'nominas-asistencias': { title: null, subtitle: null },
  'nominas-liquidaciones': { title: 'Nóminas', subtitle: 'Liquidaciones' },  'soporte-tickets': { title: 'Soporte', subtitle: 'Gestión de tickets' },
  seleccion: { title: 'Selección y reclutamiento', subtitle: 'Solicitudes, procesos y candidatos' },
  crm: { title: 'CRM', subtitle: 'Conversaciones de WhatsApp' },
};

// Vistas de Selección: /seleccion, /seleccion/<vista> y /seleccion/procesos/:id.
const VISTAS_SELECCION = ['solicitudes', 'procesos', 'candidatos', 'banco-talentos', 'evaluaciones', 'arco', 'publicar-agento'];

const CONFIG_PATHS = {
  'mi-perfil': '/mi-perfil',
  empresas: '/Empresas',
  'usuarios-roles': '/usuarios-roles',
  permisos: '/permisos',
  integraciones: '/integraciones',
  auditoria: '/auditoria',
  'parametros-remunerativos': '/parametros-remunerativos',
  'catalogos-sunat': '/catalogos-sunat',
};

function routeFromPath(pathname) {
  const normalizedPath = pathname.toLowerCase().replace(/\/$/, '') || '/';

  if (normalizedPath === '/' || normalizedPath === '/inicio') {
    return { section: 'inicio' };
  }

  if (normalizedPath === '/nominas/personas') {
    return { section: 'nominas-personas', tab: null, colaboradorId: null };
  }

  if (normalizedPath === '/nominas/remuneraciones') {
    return { section: 'nominas-remuneraciones', tab: null, colaboradorId: null };
  }

  if (normalizedPath === '/nominas/liquidaciones') {
    return { section: 'nominas-liquidaciones', tab: null, colaboradorId: null };
  }

  if (normalizedPath === '/nominas/asistencias') {
    return { section: 'nominas-asistencias', tab: null, colaboradorId: null, asistenciaColaboradorId: null, asistenciaTab: null };
  }

  if (normalizedPath === '/nominas/asistencias/planificacion') {
    return { section: 'nominas-asistencias', tab: null, colaboradorId: null, asistenciaColaboradorId: null, asistenciaTab: 'planificacion' };
  }

  if (normalizedPath === '/seleccion') {
    return { section: 'seleccion', seleccionVista: 'dashboard', procesoId: null };
  }

  const rutaSeleccion = normalizedPath.match(/^\/seleccion\/([a-z-]+)(?:\/(\d+))?$/);
  if (rutaSeleccion && VISTAS_SELECCION.includes(rutaSeleccion[1])) {
    return {
      section: 'seleccion',
      seleccionVista: rutaSeleccion[1],
      procesoId: rutaSeleccion[2] ? Number(rutaSeleccion[2]) : null,
    };
  }

  if (normalizedPath === '/crm') {
    return { section: 'crm', crmVista: 'conversaciones' };
  }

  const rutaCrm = normalizedPath.match(/^\/crm\/([a-z-]+)$/);
  if (rutaCrm && VISTAS_CRM.includes(rutaCrm[1])) {
    return { section: 'crm', crmVista: rutaCrm[1] };
  }

  if (normalizedPath === '/soporte/tickets') {
    return { section: 'soporte-tickets', tab: null, colaboradorId: null };
  }

  const detalleAsistencia = normalizedPath.match(/^\/nominas\/asistencias\/colaboradores\/(\d+)$/);
  if (detalleAsistencia) {
    return { section: 'nominas-asistencias', tab: null, colaboradorId: null, asistenciaColaboradorId: Number(detalleAsistencia[1]) };
  }

  const detalleColaborador = normalizedPath.match(/^\/nominas\/personas\/(\d+)$/);
  if (detalleColaborador) {
    return {
      section: 'nominas-personas',
      tab: null,
      colaboradorId: Number(detalleColaborador[1]),
    };
  }

  const tab = Object.entries(CONFIG_PATHS).find(
    ([, path]) => path.toLowerCase() === normalizedPath,
  )?.[0];

  return { section: 'configuraciones-empresas', tab: tab ?? 'mi-perfil' };
}

export default function AppLayout({
  user,
  onLogout,
  onProfileUpdated,
  onUserRefresh,
}) {
  const [collapsed, setCollapsed] = useState(false);
  const [route, setRoute] = useState(() => routeFromPath(window.location.pathname));
  const { message } = App.useApp();
  const { activarEmpresa } = useEmpresas();
  const resumenInicio = useResumenInicio(user, { incluirSemana: route.section === 'inicio' });

  useEffect(() => {
    const handlePopState = () => setRoute(routeFromPath(window.location.pathname));
    window.addEventListener('popstate', handlePopState);
    return () => window.removeEventListener('popstate', handlePopState);
  }, []);

  const navigate = (path) => {
    if (`${window.location.pathname}${window.location.search}` !== path) {
      window.history.pushState({}, '', path);
    }
    setRoute(routeFromPath(path.split('?')[0]));
  };

  const handleSectionSelect = (key) => {
    if (key.startsWith('seleccion-')) {
      const vista = key.replace('seleccion-', '');
      navigate(vista === 'dashboard' ? '/seleccion' : `/seleccion/${vista}`);
      return;
    }
    if (key.startsWith('crm-')) {
      navigate(`/crm/${key.replace('crm-', '')}`);
      return;
    }
    const paths = {
      inicio: '/',
      'nominas-personas': '/nominas/personas',
      'nominas-remuneraciones': '/nominas/remuneraciones',
      'nominas-asistencias': '/nominas/asistencias',
      'nominas-liquidaciones': '/nominas/liquidaciones',      'soporte-tickets': '/soporte/tickets',
    };
    navigate(paths[key] ?? '/mi-perfil');
  };

  // Acciones del Inicio: si el pendiente es de otra empresa, primero se activa
  // esa empresa (mismo cambio que el selector del encabezado) y luego se abre
  // la pantalla, para no aterrizar viendo los datos de la empresa equivocada.
  const irDesdeInicio = async (ruta, empresaId) => {
    if (empresaId && empresaId !== user?.empresa?.id) {
      try {
        await activarEmpresa(empresaId);
        await onUserRefresh?.();
      } catch {
        message.error('No se pudo cambiar a la empresa del pendiente');
        return;
      }
    }
    navigate(ruta);
  };

  const handleTabSelect = (tab) => navigate(CONFIG_PATHS[tab] ?? '/mi-perfil');

  const seccion = SECCIONES[route.section] ?? SECCIONES['configuraciones-empresas'];

  return (
    <Layout className="min-h-svh!">
      <Sidebar
        collapsed={collapsed}
        onCollapse={setCollapsed}
        selectedKey={route.section === 'seleccion'
          ? `seleccion-${route.seleccionVista}`
          : route.section === 'crm' ? `crm-${route.crmVista}` : route.section}
        onSelect={handleSectionSelect}
        user={user}
        contadores={resumenInicio.contadores}
      />
      <Layout>
        <Header
          title={seccion.title}
          subtitle={seccion.subtitle}
          user={user}
          onUserRefresh={onUserRefresh}
          onLogout={onLogout}
          onVerTickets={() => navigate('/soporte/tickets')}
        />
        <Content className={`px-4 py-5 pb-24 sm:px-6 sm:py-6 lg:pb-6 ${route.section === 'inicio' ? 'bg-gray-100 lg:px-7' : 'bg-gray-50'}`}>
          {route.section === 'inicio' && (
            <Inicio user={user} resumen={resumenInicio} onIr={irDesdeInicio} />
          )}
          {route.section === 'configuraciones-empresas' && (
            <GestionEmpresas
              user={user}
              onProfileUpdated={onProfileUpdated}
              activeTab={route.tab}
              onTabSelect={handleTabSelect}
            />
          )}
          {route.section === 'nominas-personas' && (
            <GestionPersonas
              user={user}
              onUserRefresh={onUserRefresh}
              colaboradorId={route.colaboradorId}
              onAbrirColaborador={(id) => navigate(`/nominas/personas/${id}`)}
              onVolverColaboradores={() => navigate('/nominas/personas')}
              onIrAPlanificacion={() => navigate('/nominas/asistencias/planificacion')}
            />
          )}
          {route.section === 'nominas-remuneraciones' && (
            <GestionRemuneraciones user={user} onUserRefresh={onUserRefresh} />
          )}
          {route.section === 'nominas-asistencias' && (
            <GestionAsistencias
              user={user}
              onUserRefresh={onUserRefresh}
              colaboradorId={route.asistenciaColaboradorId}
              initialTab={route.asistenciaTab}
              onVerColaborador={(id) => navigate(`/nominas/asistencias/colaboradores/${id}`)}
              onVolver={() => navigate('/nominas/asistencias')}
            />
          )}
          {route.section === 'nominas-liquidaciones' && <GestionLiquidaciones user={user} />}          {route.section === 'soporte-tickets' && <GestionTickets />}
          {route.section === 'seleccion' && (
            <GestionSeleccion
              user={user}
              vista={route.seleccionVista}
              procesoId={route.procesoId}
              navigate={navigate}
            />
          )}
          {route.section === 'crm' && <GestionCrm user={user} vista={route.crmVista} />}
        </Content>
        <BarraNavegacionMovil
          user={user}
          seccion={route.section}
          onSelect={handleSectionSelect}
          onMas={() => setCollapsed(false)}
        />
      </Layout>
    </Layout>
  );
}
