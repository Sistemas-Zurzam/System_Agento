import { useState } from 'react';
import { Button, ConfigProvider, Form, Input, Popover } from 'antd';
import logoBlanco from '../assets/agento-logo-horizontal-blanco.svg';
import logoAzul from '../assets/agento-logo-horizontal-azul.svg';
import { useAuth } from '../hooks/useAuth';

/**
 * Login según Figma «Agento · Rediseño 2026 (look and feel)»:
 *   - 29:1466  formulario (estado por defecto, campo con foco)
 *   - 29:1492  escritorio con panel de marca y error de credenciales
 *   - 47:3106  móvil (sin panel de marca, logo azul arriba)
 *
 * Panel de marca: 620/1440 del ancho (43 %), fondo nav, 56×48 de margen.
 * Columna del formulario: 400px, centrada, 20px entre bloques.
 *
 * El campo «login» acepta usuario o correo (LoginRequest::credentials()).
 * «Recordar este equipo» se omite: no hay sesión extendida en el backend y
 * un checkbox sin efecto engañaría. «¿Olvidaste tu contraseña?» no tiene
 * flujo de recuperación, así que explica que la restablece el administrador.
 * El texto del error lo da el backend (no revela si el usuario existe).
 */

const PILDORAS = ['Nómina', 'Asistencias', 'Selección', 'Control de acceso'];

const TEMA_LOGIN = {
  token: {
    fontFamily: "'Manrope', system-ui, 'Segoe UI', Roboto, sans-serif",
    colorPrimary: '#014693',
    colorText: '#111827',
    colorBorder: '#d1d5db',
    colorError: '#dc2626',
    borderRadius: 6,
    controlHeightLG: 42,
    fontSizeLG: 14,
  },
  components: {
    Form: { labelFontSize: 12, verticalLabelPadding: '0 0 6px', itemMarginBottom: 0 },
    Input: { activeBorderColor: '#014693', hoverBorderColor: '#014693', paddingInlineLG: 12 },
  },
};

function Etiqueta({ children }) {
  return <span className="text-xs leading-4 font-medium text-gray-900">{children}</span>;
}

function PanelMarca() {
  const anio = new Date().getFullYear();

  return (
    <aside className="hidden min-h-svh w-[43%] shrink-0 flex-col bg-agento-nav px-14 py-12 lg:flex">
      <img src={logoBlanco} alt="Agento" width="132.93" height="36" className="h-9 w-auto self-start" />

      <div className="flex-1" />

      <h1 className="text-[40px] leading-[1.18] font-bold text-white">
        Gestiona tu planilla, tu talento y tu cultura en un solo lugar.
      </h1>
      <p className="mt-4 text-base leading-5 text-agento-nav-text">
        Nómina, asistencias, selección y reclutamiento para simplificar la gestión de tu gente.
      </p>
      <ul className="mt-10 flex flex-wrap gap-2">
        {PILDORAS.map((texto) => (
          <li
            key={texto}
            className="rounded-full border border-agento-nav-section px-3 py-1.5 text-xs leading-4 font-medium text-agento-nav-text"
          >
            {texto}
          </li>
        ))}
      </ul>

      <div className="flex-1" />

      <p className="text-xs leading-4 font-medium text-agento-nav-section">
        © {anio} Out Sourcing Zurzam S.A.C.
      </p>
    </aside>
  );
}

export default function LoginForm({ onSuccess }) {
  const { login, loading, error } = useAuth();
  const [errorVisible, setErrorVisible] = useState(false);
  const [bloqMayus, setBloqMayus] = useState(false);

  const handleFinish = async (values) => {
    const ok = await login(values);
    if (ok) {
      onSuccess?.();
    } else {
      setErrorVisible(true);
    }
  };

  const detectarBloqMayus = (e) => setBloqMayus(e.getModifierState?.('CapsLock') ?? false);

  const conError = errorVisible && !!error;
  const claseError = conError ? '!bg-agento-danger-bg' : '';
  const ayudaPassword = bloqMayus
    ? 'Bloq Mayús está activado'
    : conError
      ? 'Revisa mayúsculas y Bloq Mayús'
      : null;

  return (
    <ConfigProvider theme={TEMA_LOGIN}>
      <div className="flex min-h-svh w-full bg-white font-manrope">
        <PanelMarca />

        <main className="flex flex-1 flex-col px-6 py-16 lg:items-center lg:justify-center lg:px-10 lg:py-12">
          <div className="flex w-full flex-col gap-5 lg:max-w-[400px]">
            <img src={logoAzul} alt="Agento" width="125.545" height="34" className="mb-6 h-[34px] w-auto self-start lg:hidden" />

            <div className="flex flex-col gap-1.5">
              <h2 className="text-[26px] leading-[34px] font-bold text-gray-900">Iniciar sesión</h2>
              <p className="text-sm leading-5 text-gray-700">
                Ingresa con tu usuario o correo de Agento.
              </p>
            </div>

            {conError && (
              <div
                role="alert"
                className="rounded-md border border-red-600 bg-agento-danger-bg px-3.5 py-3 text-[13px] leading-[18px] text-red-600"
              >
                {error}
              </div>
            )}

            <Form
              layout="vertical"
              requiredMark={false}
              onFinish={handleFinish}
              onValuesChange={() => setErrorVisible(false)}
              disabled={loading}
              className="flex flex-col gap-5"
            >
              <Form.Item
                label={<Etiqueta>Usuario o correo electrónico</Etiqueta>}
                name="login"
                validateStatus={conError ? 'error' : undefined}
                rules={[{ required: true, message: 'Ingresa tu usuario o correo electrónico' }]}
              >
                <Input
                  placeholder="usuario o nombre@empresa.com"
                  autoComplete="username"
                  size="large"
                  className={claseError}
                  autoFocus
                />
              </Form.Item>

              <Form.Item
                label={<Etiqueta>Contraseña</Etiqueta>}
                name="password"
                validateStatus={conError ? 'error' : undefined}
                help={ayudaPassword ?? undefined}
                rules={[{ required: true, message: 'Ingresa tu contraseña' }]}
              >
                <Input.Password
                  autoComplete="current-password"
                  size="large"
                  className={claseError}
                  onKeyUp={detectarBloqMayus}
                  onKeyDown={detectarBloqMayus}
                />
              </Form.Item>

              <div className="flex">
                <Popover
                  trigger="click"
                  placement="bottomLeft"
                  content={
                    <p className="max-w-64 text-[13px] leading-[18px] text-gray-700">
                      Pide al administrador de tu empresa que restablezca tu contraseña.
                    </p>
                  }
                >
                  <button
                    type="button"
                    className="cursor-pointer text-sm leading-5 font-medium text-agento-blue hover:underline"
                  >
                    ¿Olvidaste tu contraseña?
                  </button>
                </Popover>
              </div>

              <Button
                type="primary"
                htmlType="submit"
                loading={loading}
                block
                className="!h-[38px] !justify-start !px-4 !text-sm !font-medium"
              >
                Iniciar sesión
              </Button>
            </Form>

            <p className="mt-5 text-xs leading-4 font-medium text-gray-700 lg:mt-0">
              ¿Problemas para entrar? Contacta al administrador de tu empresa.
            </p>
          </div>
        </main>
      </div>
    </ConfigProvider>
  );
}
