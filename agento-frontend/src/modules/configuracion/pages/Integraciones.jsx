import { ApiOutlined, CopyOutlined, PlusOutlined, StopOutlined } from '@ant-design/icons';
import { Alert, App, Button, DatePicker, Empty, Form, Input, Modal, Popconfirm, Select, Table, Tag, Tooltip } from 'antd';
import dayjs from 'dayjs';
import { useEffect, useState } from 'react';
import { useIntegraciones } from '../hooks/useIntegraciones';

const ESTADOS = {
  activa: { color: 'green', label: 'Activa' },
  revocada: { color: 'default', label: 'Revocada' },
  vencida: { color: 'orange', label: 'Vencida' },
};

const formatoFecha = (valor) => (valor ? dayjs(valor).format('DD/MM/YYYY HH:mm') : null);
const mensajeDe = (error, porDefecto) =>
  error?.response?.data?.message
  || Object.values(error?.response?.data?.errors ?? {})?.[0]?.[0]
  || porDefecto;

/** Texto en una caja de solo lectura con botón para copiarlo. */
function CampoCopiable({ valor, etiqueta, onCopiar }) {
  return (
    <div>
      <p className="mb-1 text-xs font-medium text-gray-500">{etiqueta}</p>
      <div className="flex items-center gap-2 rounded-lg border border-gray-200 bg-gray-50 px-3 py-2">
        <code className="min-w-0 flex-1 break-all text-sm text-gray-800">{valor}</code>
        <Tooltip title="Copiar">
          <Button type="text" size="small" icon={<CopyOutlined />} onClick={() => onCopiar(valor, etiqueta)} />
        </Tooltip>
      </div>
    </div>
  );
}

/**
 * Configuraciones → Integraciones. Una empresa conecta un sistema externo (por ahora Firme Studio) generando una
 * credencial por pantalla: se muestra el endpoint y el token UNA sola vez para entregarlos al proveedor, y se puede
 * revocar en cualquier momento. La empresa es siempre la activa del usuario; el backend vuelve a validar el acceso.
 */
export default function Integraciones({ user }) {
  const empresaId = user?.empresa?.id;
  const { proveedores, credenciales, loading, fetchIntegraciones, crearCredencial, revocarCredencial } = useIntegraciones(empresaId);
  const { message } = App.useApp();
  const [form] = Form.useForm();
  const [creando, setCreando] = useState(false);
  const [guardando, setGuardando] = useState(false);
  const [resultado, setResultado] = useState(null);
  const [revocandoId, setRevocandoId] = useState(null);

  useEffect(() => {
    fetchIntegraciones().catch(() => message.error('No se pudieron cargar las integraciones.'));
  }, [fetchIntegraciones, message]);

  const copiar = async (texto, etiqueta) => {
    try {
      await navigator.clipboard.writeText(texto);
      message.success(`${etiqueta} copiado.`);
    } catch {
      message.warning('No se pudo copiar automáticamente: selecciónalo y cópialo a mano.');
    }
  };

  const abrirCrear = (proveedorClave) => {
    form.resetFields();
    form.setFieldsValue({ proveedor: proveedorClave });
    setCreando(true);
  };

  const crear = async (valores) => {
    setGuardando(true);
    try {
      const creado = await crearCredencial({
        proveedor: valores.proveedor,
        nombre: valores.nombre?.trim() || undefined,
        expira_at: valores.expira_at ? valores.expira_at.format('YYYY-MM-DD') : undefined,
      });
      setCreando(false);
      setResultado(creado);
    } catch (error) {
      message.error(mensajeDe(error, 'No se pudo crear la credencial.'));
    } finally {
      setGuardando(false);
    }
  };

  const revocar = async (credencial) => {
    setRevocandoId(credencial.id);
    try {
      await revocarCredencial(credencial.id);
      message.success('Credencial revocada. Su token ya no funciona.');
    } catch (error) {
      message.error(mensajeDe(error, 'No se pudo revocar la credencial.'));
    } finally {
      setRevocandoId(null);
    }
  };

  const opcionesProveedor = proveedores.map((p) => ({ value: p.clave, label: p.nombre, disabled: !p.habilitado }));

  return (
    <div className="flex flex-col gap-6">
      <div>
        <h2 className="text-lg font-semibold text-gray-900">Integraciones</h2>
        <p className="text-sm text-gray-500">
          Conecta sistemas externos con {user?.empresa?.nombre_comercial ?? 'tu empresa'}. Cada conexión usa su propio token:
          puedes revocarlo cuando quieras sin afectar a las demás.
        </p>
      </div>

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
        {proveedores.map((p) => (
          <div key={p.clave} className="flex flex-col gap-3 rounded-xl border border-gray-200 p-4">
            <div className="flex items-start justify-between gap-3">
              <div className="flex items-center gap-2">
                <ApiOutlined className="text-lg text-agento-blue-dark" />
                <span className="font-medium text-gray-900">{p.nombre}</span>
              </div>
              <Tag color={p.habilitado ? 'green' : 'orange'} bordered={false}>
                {p.habilitado ? 'Disponible' : 'Falta activar'}
              </Tag>
            </div>
            <p className="text-sm text-gray-500">{p.descripcion}</p>
            {!p.habilitado && <Alert type="warning" showIcon message={p.requisito_texto} />}
            <CampoCopiable valor={p.endpoint} etiqueta="URL de envío (POST)" onCopiar={copiar} />
            <div>
              <Button type="primary" icon={<PlusOutlined />} disabled={!p.habilitado} onClick={() => abrirCrear(p.clave)}>
                Crear credencial
              </Button>
            </div>
          </div>
        ))}
      </div>

      <div>
        <h3 className="mb-2 text-sm font-semibold text-gray-700">Credenciales</h3>
        <Table
          size="middle"
          rowKey="id"
          loading={loading}
          dataSource={credenciales}
          pagination={{ pageSize: 10, hideOnSinglePage: true }}
          locale={{ emptyText: <Empty description="Aún no creaste ninguna credencial" /> }}
          columns={[
            {
              title: 'Nombre',
              dataIndex: 'nombre',
              render: (nombre, c) => (
                <div>
                  {nombre}
                  <div className="text-xs text-gray-500">{c.proveedor_nombre}</div>
                </div>
              ),
            },
            { title: 'Token', dataIndex: 'token_prefijo', render: (prefijo) => <code className="text-xs text-gray-600">{prefijo}••••••••</code> },
            {
              title: 'Estado',
              dataIndex: 'estado',
              render: (estado) => <Tag color={ESTADOS[estado]?.color} bordered={false}>{ESTADOS[estado]?.label ?? estado}</Tag>,
            },
            { title: 'Último uso', dataIndex: 'ultimo_uso_at', render: (f) => formatoFecha(f) ?? <span className="text-gray-400">Nunca</span> },
            { title: 'Vence', dataIndex: 'expira_at', render: (f) => formatoFecha(f) ?? <span className="text-gray-400">No vence</span> },
            {
              title: '',
              align: 'right',
              render: (_, c) => c.estado === 'activa' && (
                <Popconfirm
                  title="¿Revocar esta credencial?"
                  description="El sistema que la usa dejará de poder enviar datos. No se puede deshacer: tendrás que crear otra."
                  okText="Revocar"
                  cancelText="Cancelar"
                  okButtonProps={{ danger: true }}
                  onConfirm={() => revocar(c)}
                >
                  <Button size="small" danger icon={<StopOutlined />} loading={revocandoId === c.id}>Revocar</Button>
                </Popconfirm>
              ),
            },
          ]}
        />
      </div>

      <Modal
        title="Crear credencial"
        open={creando}
        onCancel={() => setCreando(false)}
        onOk={() => form.submit()}
        okText="Crear credencial"
        cancelText="Cancelar"
        confirmLoading={guardando}
        destroyOnHidden
      >
        <Form form={form} layout="vertical" onFinish={crear} className="pt-2">
          <Form.Item label="Sistema" name="proveedor" rules={[{ required: true, message: 'Elige el sistema' }]}>
            <Select options={opcionesProveedor} />
          </Form.Item>
          <Form.Item label="Nombre (opcional)" name="nombre" extra="Para reconocerla después, por ejemplo «Producción» o «Pruebas».">
            <Input maxLength={100} placeholder="Ej: Firme Studio producción" />
          </Form.Item>
          <Form.Item
            label="Vence el (opcional)"
            name="expira_at"
            extra="Si lo dejas vacío, la credencial no vence hasta que la revoques."
          >
            <DatePicker className="w-full" format="DD/MM/YYYY" disabledDate={(d) => d && d.isBefore(dayjs().add(1, 'day'), 'day')} />
          </Form.Item>
        </Form>
      </Modal>

      <Modal
        title="Credencial creada"
        open={resultado !== null}
        onCancel={() => setResultado(null)}
        footer={<Button type="primary" onClick={() => setResultado(null)}>Ya lo copié</Button>}
        maskClosable={false}
        destroyOnHidden
      >
        {resultado && (
          <div className="flex flex-col gap-4">
            <Alert
              type="warning"
              showIcon
              message="Copia el token ahora"
              description="Por seguridad solo se muestra esta vez. Si lo pierdes, revoca esta credencial y crea otra. Envíaselo al proveedor por un canal seguro."
            />
            <CampoCopiable valor={resultado.endpoint} etiqueta="URL de envío (POST)" onCopiar={copiar} />
            <CampoCopiable valor={resultado.token} etiqueta="Token" onCopiar={copiar} />
            <p className="text-xs text-gray-500">
              El proveedor debe enviar el token en el encabezado <code>X-Api-Key</code> de cada petición.
            </p>
          </div>
        )}
      </Modal>
    </div>
  );
}
