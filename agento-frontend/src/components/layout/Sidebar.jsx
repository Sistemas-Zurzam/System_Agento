import {
  ClockCircleFilled,
  CustomerServiceOutlined,
  FileDoneOutlined,
  HomeFilled,
  MessageFilled,
  ScanOutlined,
  SettingFilled,
  TeamOutlined,
  UserOutlined,
} from '@ant-design/icons';
import { ConfigProvider, Layout, Menu } from 'antd';
import { useMemo } from 'react';
import agentoLogo from '../../assets/agento-logo-sidebar-blanco.svg';
import FileInvoiceDollarIcon from '../icons/FileInvoiceDollarIcon';

const { Sider } = Layout;

/**
 * Menú lateral según Figma «App sidebar» (Rediseño 2026): fondo nav,
 * secciones NÓMINA / TALENTO Y CLIENTES / SISTEMA y contadores de
 * pendientes. Regla del diseño: sin opciones deshabilitadas ni
 * «próximamente»; lo que el usuario no puede usar no se muestra.
 *
 * Gestión de horarios no tiene entrada propia: es un botón dentro de
 * Personas. El kiosco de Control de acceso (`/control-acceso`) es una
 * pantalla aparte sin layout: se abre con navegación real de página (ver el
 * onClick del Menu).
 *
 * El cambio de empresa activa vive en el encabezado (contexto único).
 */

const ESTILO_CONTADOR = {
  suave: 'text-agento-nav-section',
  activo: 'bg-white text-agento-blue',
  alerta: 'bg-red-600 text-white',
};

function Etiqueta({ texto, contador, tono = 'suave' }) {
  if (!contador) return texto;
  return (
    <span className="flex items-center gap-2">
      <span className="flex-1 truncate">{texto}</span>
      <span className={`rounded-md px-1.5 py-px text-xs leading-4 font-medium ${ESTILO_CONTADOR[tono]}`}>
        {contador}
      </span>
    </span>
  );
}

function buildMenuItems({ isAdmin, puede, permisosSeleccion, permisosCrm, contadores, selectedKey }) {
  const tono = (key, base = 'suave') => (selectedKey === key ? 'activo' : base);
  const items = [
    {
      key: 'inicio',
      icon: <HomeFilled />,
      label: <Etiqueta texto="Inicio" contador={contadores?.inicio} tono={tono('inicio', 'alerta')} />,
    },
  ];

  const nomina = [];
  if (isAdmin || puede.horarios || puede.nominas) {
    nomina.push({ key: 'nominas-personas', icon: <TeamOutlined />, label: 'Personas' });
  }
  if (isAdmin || puede.asistencia) {
    nomina.push({
      key: 'nominas-asistencias',
      icon: <ClockCircleFilled />,
      label: <Etiqueta texto="Asistencias" contador={contadores?.asistencias} tono={tono('nominas-asistencias')} />,
    });
  }
  if (isAdmin || puede.nominas) {
    nomina.push(
      {
        key: 'nominas-remuneraciones',
        icon: <FileInvoiceDollarIcon />,
        label: <Etiqueta texto="Remuneraciones" contador={contadores?.remuneraciones} tono={tono('nominas-remuneraciones')} />,
      },
      { key: 'nominas-liquidaciones', icon: <FileDoneOutlined />, label: 'Liquidaciones' },
    );
  }
  if (puede.controlAcceso) {
    nomina.push({ key: 'control-acceso', icon: <ScanOutlined />, label: 'Control de acceso' });
  }
  if (nomina.length > 0) {
    items.push({ key: 'grupo-nomina', type: 'group', label: 'Nómina', children: nomina });
  }

  const talento = [];
  // Selección y reclutamiento: cada vista aparece según los permisos
  // seleccion.* reales del usuario (el backend vuelve a validarlos).
  const seleccion = [
    { key: 'seleccion-dashboard', label: 'Dashboard', visible: permisosSeleccion.seguimiento || permisosSeleccion.algun },
    { key: 'seleccion-solicitudes', label: 'Solicitudes', visible: permisosSeleccion.solicitudes },
    { key: 'seleccion-procesos', label: 'Procesos de selección', visible: permisosSeleccion.procesos },
    { key: 'seleccion-publicar-agento', label: 'Publicar en Agento', visible: permisosSeleccion.procesos },
    { key: 'seleccion-candidatos', label: 'Candidatos', visible: permisosSeleccion.candidatos },
    { key: 'seleccion-banco-talentos', label: 'Banco de talentos', visible: permisosSeleccion.banco },
    { key: 'seleccion-evaluaciones', label: 'Evaluaciones', visible: permisosSeleccion.evaluaciones },
    { key: 'seleccion-arco', label: 'Derechos ARCO', visible: permisosSeleccion.banco },
  ].filter((item) => isAdmin || item.visible).map(({ key, label }) => ({ key, label }));

  // Sin el servicio de reclutamiento contratado por la empresa activa no hay
  // destino al que ir (el backend responde 403), así que no se muestra.
  if (seleccion.length > 0 && permisosSeleccion.servicioContratado) {
    talento.push({ key: 'seleccion', icon: <UserOutlined />, label: 'Selección', children: seleccion });
  }

  const crm = [
    { key: 'crm-conversaciones', label: 'Conversaciones', visible: permisosCrm.conversaciones },
    { key: 'crm-canales', label: 'Canales de WhatsApp', visible: permisosCrm.canales },
  ].filter((item) => isAdmin || item.visible).map(({ key, label }) => ({ key, label }));
  if (crm.length > 0) {
    talento.push({ key: 'crm', icon: <MessageFilled />, label: 'CRM', children: crm });
  }
  if (talento.length > 0) {
    items.push({ key: 'grupo-talento', type: 'group', label: 'Talento y clientes', children: talento });
  }

  // Configuración es una sola pantalla con pestañas internas. Soporte
  // (gestión de tickets) es una vista de triage solo para administradores;
  // crear un ticket está en el encabezado, para todos.
  const sistema = [{ key: 'configuraciones-empresas', icon: <SettingFilled />, label: 'Configuración' }];
  if (isAdmin) {
    sistema.push({ key: 'soporte-tickets', icon: <CustomerServiceOutlined />, label: 'Soporte' });
  }
  items.push({ key: 'grupo-sistema', type: 'group', label: 'Sistema', children: sistema });

  return items;
}

const TEMA_MENU = {
  token: {
    fontFamily: "'Manrope', system-ui, 'Segoe UI', Roboto, sans-serif",
    colorText: '#c2daff',
    colorIcon: '#c2daff',
    colorIconHover: '#ffffff',
  },
  components: {
    Menu: {
      itemBg: 'transparent',
      subMenuItemBg: 'transparent',
      popupBg: '#001b38',
      itemColor: '#c2daff',
      itemHoverColor: '#ffffff',
      itemHoverBg: 'rgba(255, 255, 255, 0.08)',
      itemSelectedColor: '#ffffff',
      itemSelectedBg: '#014693',
      itemActiveBg: 'rgba(255, 255, 255, 0.08)',
      groupTitleColor: '#6fa0e0',
      groupTitleFontSize: 12,
      itemBorderRadius: 6,
      itemHeight: 36,
      itemMarginBlock: 2,
      itemMarginInline: 0,
      itemPaddingInline: 12,
      iconSize: 15,
      iconMarginInlineEnd: 10,
      fontSize: 14,
    },
  },
};

export default function Sidebar({ collapsed, onCollapse, selectedKey, onSelect, user, contadores }) {
  const isAdmin = user?.role === 'administrador';
  const permisos = user?.permisos;
  const servicioReclutamiento = Boolean(user?.empresa?.servicios?.reclutamiento);

  const menuItems = useMemo(() => {
    const p = (...claves) => claves.some((clave) => permisos?.includes(clave));
    const puede = {
      horarios: p('horarios.ver'),
      asistencia: p('asistencia.ver'),
      nominas: p('nominas.ver'),
      controlAcceso: p('control_acceso.marcar'),
    };
    const permisosSeleccion = {
      servicioContratado: servicioReclutamiento,
      algun: (permisos ?? []).some((clave) => clave.startsWith('seleccion.')),
      seguimiento: p('seleccion.seguimiento', 'seleccion.vacantes.gestionar'),
      solicitudes: p('seleccion.solicitudes.crear', 'seleccion.solicitudes.decidir', 'seleccion.seguimiento', 'seleccion.vacantes.gestionar'),
      procesos: p('seleccion.seguimiento', 'seleccion.vacantes.gestionar', 'seleccion.candidatos.gestionar', 'seleccion.evaluaciones.gestionar'),
      candidatos: p('seleccion.candidatos.gestionar', 'seleccion.evaluaciones.gestionar'),
      banco: p('seleccion.candidatos.gestionar'),
      evaluaciones: p('seleccion.evaluaciones.gestionar'),
    };
    const permisosCrm = {
      conversaciones: p('crm.conversaciones.ver', 'crm.conversaciones.responder'),
      canales: p('crm.canales.gestionar'),
    };
    return buildMenuItems({ isAdmin, puede, permisosSeleccion, permisosCrm, contadores, selectedKey });
  }, [isAdmin, permisos, servicioReclutamiento, contadores, selectedKey]);

  return (
    <Sider
      theme="light"
      collapsible
      collapsed={collapsed}
      onCollapse={onCollapse}
      width={240}
      breakpoint="lg"
      collapsedWidth={0}
      zeroWidthTriggerStyle={{ top: 12 }}
      className="font-manrope"
      style={{ background: '#001b38' }}
    >
      <div className="px-[26px] pt-5 pb-4">
        <img src={agentoLogo} alt="Agento" width="110.775" height="30" className="h-[30px] w-auto" />
      </div>

      {/* Tokens propios solo para este Menu (ConfigProvider anidado): fondo
          transparente sobre el nav, texto nav y pastilla activa brand. */}
      <ConfigProvider theme={TEMA_MENU}>
        <Menu
          mode="inline"
          selectedKeys={[selectedKey]}
          items={menuItems}
          onClick={({ key }) => {
            if (key === 'control-acceso') {
              window.location.assign('/control-acceso');
              return;
            }
            onSelect(key);
          }}
          style={{ borderInlineEnd: 'none', background: 'transparent' }}
          className="agento-sidebar-menu px-3.5 pb-4"
        />
      </ConfigProvider>

      {/* Títulos de sección en mayúsculas y estado activo en blanco aunque
          algún elemento interno de AntD no tome los tokens. */}
      <style>{`
        .agento-sidebar-menu .ant-menu-item-group-title {
          padding: 12px 0 4px 12px;
          font-weight: 500;
          text-transform: uppercase;
        }
        .agento-sidebar-menu .ant-menu-item-selected,
        .agento-sidebar-menu .ant-menu-item-selected .ant-menu-item-icon {
          color: #ffffff !important;
          font-weight: 500;
        }
        .agento-sidebar-menu .ant-menu-sub .ant-menu-item {
          padding-inline-start: 40px !important;
        }
      `}</style>
    </Sider>
  );
}
