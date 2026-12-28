import { CustomerServiceOutlined, DownOutlined, LogoutOutlined } from '@ant-design/icons';
import { Dropdown, Layout, Tooltip } from 'antd';
import { useState } from 'react';
import EmpresaActivaFiltro from '../../modules/configuracion/components/EmpresaActivaFiltro';
import SoporteDrawer from './SoporteDrawer';

const { Header: AntHeader } = Layout;

/**
 * Barra superior según Figma «Top bar» (Rediseño 2026): contexto único de
 * empresa, ayuda y usuario. Sin botones deshabilitados ni «próximamente».
 * El título de la sección se mantiene en las pantallas que no tienen uno
 * propio (en el Inicio no se muestra: el saludo hace de título).
 */

function iniciales(nombre = '') {
  const partes = nombre.trim().split(/\s+/).filter(Boolean);
  return ((partes[0]?.[0] ?? '') + (partes[1]?.[0] ?? '')).toUpperCase() || '?';
}

function nombreRol(clave) {
  if (!clave) return '';
  const texto = clave.replaceAll('_', ' ');
  return texto.charAt(0).toUpperCase() + texto.slice(1);
}

export default function Header({ title, subtitle, user, onLogout, onVerTickets, onUserRefresh }) {
  const [soporteAbierto, setSoporteAbierto] = useState(false);
  const primerNombre = (user?.name ?? '').trim().split(/\s+/)[0] ?? '';

  const userMenuItems = [
    {
      key: 'logout',
      icon: <LogoutOutlined />,
      label: 'Cerrar sesión',
      onClick: onLogout,
    },
  ];

  return (
    <AntHeader
      className="flex items-center gap-3 border-b border-gray-300 px-4 font-manrope sm:px-7"
      style={{ background: '#fff', height: 62, lineHeight: 'normal' }}
    >
      {title && (
        <div className="hidden min-w-0 pr-2 md:block">
          <h1 className="truncate text-sm leading-5 font-semibold text-gray-900">{title}</h1>
          {subtitle && <p className="truncate text-xs leading-4 text-gray-700">{subtitle}</p>}
        </div>
      )}

      <div className="min-w-0">
        <EmpresaActivaFiltro user={user} onUserRefresh={onUserRefresh} compacto />
      </div>

      <span className="flex-1" />

      <Tooltip title="Soporte">
        <button
          type="button"
          onClick={() => setSoporteAbierto(true)}
          aria-label="Soporte"
          className="flex h-9 w-9 cursor-pointer items-center justify-center rounded-md border border-gray-300 text-agento-blue transition-colors hover:bg-gray-50"
        >
          <CustomerServiceOutlined />
        </button>
      </Tooltip>

      <Dropdown menu={{ items: userMenuItems }} trigger={['click']}>
        <button type="button" className="flex cursor-pointer items-center gap-2 rounded-md py-1 pr-1">
          <span className="flex h-8 w-8 items-center justify-center rounded-md bg-agento-blue text-xs leading-4 font-medium text-white">
            {iniciales(user?.name)}
          </span>
          <span className="hidden text-[13px] leading-[18px] whitespace-nowrap text-gray-700 sm:inline">
            {primerNombre}{user?.role ? ` · ${nombreRol(user.role)}` : ''}
          </span>
          <DownOutlined className="hidden text-[10px] text-gray-700 sm:inline" />
        </button>
      </Dropdown>

      <SoporteDrawer
        open={soporteAbierto}
        onClose={() => setSoporteAbierto(false)}
        onVerTickets={() => {
          setSoporteAbierto(false);
          onVerTickets?.();
        }}
      />
    </AntHeader>
  );
}
