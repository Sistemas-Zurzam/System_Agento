import { ReloadOutlined, StopOutlined } from '@ant-design/icons';
import { Alert, App, Button, Descriptions, Drawer, Empty, Input, Select, Skeleton, Space, Table, Tabs, Tag, Tooltip } from 'antd';
import dayjs from 'dayjs';
import { useCallback, useEffect, useState } from 'react';
import ResumenInstructoras from '../components/ResumenInstructoras';
import { clasesExternasApi } from '../services/clasesExternasApi';

const ESTADOS = {
  recibido: { color: 'blue', label: 'Recibido' },
  observado: { color: 'orange', label: 'Con observaciones' },
  anulado: { color: 'default', label: 'Anulado' },
};

const soles = (monto) => `S/ ${Number(monto || 0).toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
const periodo = (l) => `${dayjs(l.periodo_inicio).format('DD/MM')} – ${dayjs(l.periodo_fin).format('DD/MM/YYYY')}`;
const mensajeDe = (error, porDefecto) => error?.response?.data?.message || porDefecto;

const TagEstado = ({ estado }) => {
  const e = ESTADOS[estado] ?? { color: 'default', label: estado };
  return <Tag color={e.color} bordered={false}>{e.label}</Tag>;
};

function DetalleLote({ loteId, abierto, onCerrar, onCambio, permisos }) {
  const { message, modal } = App.useApp();
  const [lote, setLote] = useState(null);
  const [cargando, setCargando] = useState(false);
  const [trabajando, setTrabajando] = useState(false);

  const cargar = useCallback(async () => {
    if (!loteId) return;
    setCargando(true);
    try {
      setLote(await clasesExternasApi.obtenerLote(loteId));
    } catch (error) {
      message.error(mensajeDe(error, 'No se pudo cargar el lote.'));
    } finally {
      setCargando(false);
    }
  }, [loteId, message]);

  useEffect(() => {
    if (!abierto) return undefined;
    const timer = window.setTimeout(cargar, 0);
    return () => window.clearTimeout(timer);
  }, [abierto, cargar]);

  const ejecutar = async (accion, exito) => {
    setTrabajando(true);
    try {
      await accion();
      message.success(exito);
      onCambio();
      await cargar();
    } catch (error) {
      message.error(mensajeDe(error, 'No se pudo completar la acción.'));
    } finally {
      setTrabajando(false);
    }
  };

  const anular = () => {
    let motivo = '';
    modal.confirm({
      title: 'Anular lote',
      content: (
        <div className="flex flex-col gap-2">
          <p className="text-sm text-gray-500">Sus clases dejarán de pagarse en el ciclo mensual.</p>
          <Input.TextArea rows={3} placeholder="Motivo de la anulación" onChange={(e) => { motivo = e.target.value; }} />
        </div>
      ),
      okText: 'Anular',
      okButtonProps: { danger: true },
      cancelText: 'Cancelar',
      onOk: () => {
        if (!motivo.trim()) {
          message.warning('Indica el motivo.');
          return Promise.reject(new Error('motivo'));
        }
        return ejecutar(() => clasesExternasApi.anular(lote.id, motivo.trim()), 'Lote anulado.');
      },
    });
  };

  // Confirmar a mano una clase «sin confirmar» (la instructora sí la dictó) o revertir esa confirmación.
  const pedirMotivo = ({ titulo, descripcion, okText, danger, accion, exito }) => {
    let motivo = '';
    modal.confirm({
      title: titulo,
      content: (
        <div className="flex flex-col gap-2">
          <p className="text-sm text-gray-500">{descripcion}</p>
          <Input.TextArea rows={3} maxLength={500} placeholder="Motivo (obligatorio, mínimo 5 caracteres)" onChange={(e) => { motivo = e.target.value; }} />
        </div>
      ),
      okText,
      okButtonProps: { danger },
      cancelText: 'Cancelar',
      onOk: () => {
        if (motivo.trim().length < 5) {
          message.warning('Indica el motivo (mínimo 5 caracteres).');
          return Promise.reject(new Error('motivo'));
        }
        return ejecutar(() => accion(motivo.trim()), exito);
      },
    });
  };

  const confirmarClase = (c) => pedirMotivo({
    titulo: `Confirmar clase del ${dayjs(c.fecha).format('DD/MM')} ${c.hora_inicio}`,
    descripcion: `${c.titular} dictó esta clase aunque recepción no marcó su llegada. Se pagará a su tarifa, sin descuento por tardanza.`,
    okText: 'Confirmar clase',
    accion: (motivo) => clasesExternasApi.confirmarClase(c.id, motivo),
    exito: 'Clase confirmada.',
  });

  const revertirClase = (c) => pedirMotivo({
    titulo: 'Revertir confirmación',
    descripcion: 'La clase volverá a estar sin confirmar y dejará de pagarse.',
    okText: 'Revertir',
    danger: true,
    accion: (motivo) => clasesExternasApi.revertirConfirmacion(c.id, motivo),
    exito: 'Confirmación revertida.',
  });

  const anularDescuento = (c) => pedirMotivo({
    titulo: c.falta_anulable ? `Anular falta del ${dayjs(c.fecha).format('DD/MM')} ${c.hora_inicio}` : `Anular tardanza del ${dayjs(c.fecha).format('DD/MM')} ${c.hora_inicio}`,
    descripcion: c.falta_anulable
      ? `${c.titular} no dictó esta clase. Con la falta anulada se considera dictada por ella: con sueldo base no se le descontará y sin sueldo base se le pagará la clase.`
      : `${c.dicto} llegó tarde a esta clase. Con la tardanza anulada se le pagará completa, sin descuento.`,
    okText: 'Anular descuento',
    accion: (motivo) => clasesExternasApi.anularDescuento(c.id, motivo),
    exito: 'Descuento anulado.',
  });

  const restaurarDescuento = (c) => pedirMotivo({
    titulo: 'Restaurar descuento',
    descripcion: 'El descuento de esta clase volverá a aplicarse al recalcular.',
    okText: 'Restaurar',
    danger: true,
    accion: (motivo) => clasesExternasApi.revertirAnulacionDescuento(c.id, motivo),
    exito: 'Descuento restaurado.',
  });

  const editable = lote && ['recibido', 'observado'].includes(lote.estado);
  const sinConfirmar = lote ? lote.clases.filter((c) => c.estado === 'sin_confirmar' && !c.confirmada_en_agento).length : 0;

  return (
    <Drawer title={lote ? `Lote ${lote.referencia}` : 'Lote'} open={abierto} onClose={onCerrar} width={920} destroyOnHidden>
      {cargando && !lote ? <Skeleton active /> : !lote ? <Empty /> : (
        <Space direction="vertical" size="middle" className="w-full">
          <Space wrap>
            {editable && permisos.calcular && (
              <Button icon={<ReloadOutlined />} loading={trabajando} onClick={() => ejecutar(() => clasesExternasApi.calcular(lote.id), 'Montos recalculados.')}>
                Recalcular montos
              </Button>
            )}
            {editable && permisos.anular && (
              <Button danger icon={<StopOutlined />} onClick={anular}>Anular lote</Button>
            )}
          </Space>

          {lote.total_observadas > 0 && (
            <Alert type="warning" showIcon message={`${lote.total_observadas} clase(s) con observaciones: no se pagan hasta corregirlas (por ejemplo, registrando la tarifa por hora de la instructora que dictó la clase) y recalcular.`} />
          )}

          {sinConfirmar > 0 && (
            <Alert type="info" showIcon message={`${sinConfirmar} clase(s) sin confirmar: no se pagan. Si la instructora sí la dictó, confírmala con su motivo (o pide a recepción que la confirme en el sistema externo y reenvíen el lote).`} />
          )}

          <Descriptions size="small" column={3} bordered>
            <Descriptions.Item label="Periodo">{periodo(lote)}</Descriptions.Item>
            <Descriptions.Item label="Estado"><TagEstado estado={lote.estado} /></Descriptions.Item>
            <Descriptions.Item label="Envíos">{lote.envios}</Descriptions.Item>
            <Descriptions.Item label="Monto estimado">{soles(lote.total_estimado)}</Descriptions.Item>
          </Descriptions>

          <Tabs
            destroyOnHidden
            items={[
              {
                key: 'clases',
                label: 'Clases',
                children: (
          <Table
            size="small" rowKey="id" pagination={{ pageSize: 15 }} dataSource={lote.clases} scroll={{ x: 'max-content' }}
            columns={[
              { title: 'Fecha', dataIndex: 'fecha', render: (f, c) => `${dayjs(f).format('DD/MM')} ${c.hora_inicio}–${c.hora_fin}` },
              { title: 'Clase', dataIndex: 'tipo_clase', render: (v, c) => `${v ?? '—'}${c.sede ? ` · ${c.sede}` : ''}` },
              { title: 'Titular', dataIndex: 'titular' },
              { title: 'Dictó', dataIndex: 'dicto', render: (v, c) => (v ? <>{v}{c.suplencia && <Tag color="purple" className="ml-1">Suplencia</Tag>}</> : '—') },
              {
                title: 'Estado',
                dataIndex: 'estado',
                render: (v, c) => (c.confirmada_en_agento ? (
                  <Tooltip title={`${c.confirmacion?.por ?? 'Usuario'}: ${c.confirmacion?.motivo ?? ''}`}>
                    <Tag color="green" bordered={false}>Confirmada en Agento</Tag>
                  </Tooltip>
                ) : (
                  <>
                    {v}
                    {c.anulacion && (
                      <Tooltip title={`${c.anulacion.por ?? 'Usuario'}: ${c.anulacion.motivo}`}>
                        <Tag color="gold" bordered={false} className="ml-1">{c.anulacion.tipo === 'falta' ? 'Falta anulada' : 'Tardanza anulada'}</Tag>
                      </Tooltip>
                    )}
                  </>
                )),
              },
              { title: 'Tarifa por hora', dataIndex: 'tarifa_aplicada', align: 'right', render: (v) => (v === null ? '—' : soles(v)) },
              { title: 'Monto estimado', dataIndex: 'monto', align: 'right', render: soles },
              { title: 'Descuento', dataIndex: 'descuento_tardanza', align: 'right', render: (v) => (v > 0 ? <span className="text-red-500">−{soles(v)}</span> : '—') },
              { title: 'Observación', dataIndex: 'observacion', render: (v) => (v ? <Tag color="orange" bordered={false}>{v}</Tag> : '—') },
              ...(editable && permisos.calcular ? [{
                title: '',
                render: (_, c) => {
                  if (c.confirmada_en_agento) return <Button size="small" danger onClick={() => revertirClase(c)}>Revertir</Button>;
                  if (c.estado === 'sin_confirmar') return <Button size="small" type="primary" onClick={() => confirmarClase(c)}>Confirmar</Button>;
                  if (c.anulacion) return <Button size="small" danger onClick={() => restaurarDescuento(c)}>Restaurar descuento</Button>;
                  if (c.descuento_tardanza > 0) return <Button size="small" onClick={() => anularDescuento(c)}>Anular tardanza</Button>;
                  if (c.falta_anulable) return <Tooltip title="La clase se considera dictada por la titular: no se descuenta (con sueldo base) o se le paga (sin sueldo base)"><Button size="small" onClick={() => anularDescuento(c)}>Anular falta</Button></Tooltip>;
                  return null;
                },
              }] : []),
            ]}
          />
                ),
              },
              { key: 'resumen', label: 'Resumen por instructora', children: <ResumenInstructoras loteId={lote.id} /> },
            ]}
          />
        </Space>
      )}
    </Drawer>
  );
}

/**
 * Clases dictadas que llegan de sistemas externos (Firme Studio): qué llegó en cada lote, qué quedó observado y cuánto vale
 * cada clase. Aquí NO se paga: el pago de las instructoras se calcula en «Ciclos y cálculos» con las clases dictadas en el
 * período. Los permisos son los de Nóminas; el backend vuelve a validarlos en cada acción.
 */
export default function GestionClasesExternas({ user }) {
  const { message } = App.useApp();
  const tiene = (permiso) => user?.role === 'administrador' || user?.permisos?.includes(permiso);
  const permisos = { calcular: tiene('nominas.calcular'), anular: tiene('nominas.aprobar') };

  const [lotes, setLotes] = useState([]);
  const [cargando, setCargando] = useState(true);
  const [estado, setEstado] = useState(null);
  const [abierto, setAbierto] = useState(null);

  const cargar = useCallback(async () => {
    setCargando(true);
    try {
      setLotes((await clasesExternasApi.listarLotes({ per_page: 50, ...(estado ? { estado } : {}) })).data ?? []);
    } catch (error) {
      message.error(mensajeDe(error, 'No se pudieron cargar los lotes.'));
    } finally {
      setCargando(false);
    }
  }, [estado, message]);

  useEffect(() => {
    const timer = window.setTimeout(cargar, 0);
    return () => window.clearTimeout(timer);
  }, [cargar]);

  return (
    <Space direction="vertical" className="w-full" size="middle">
      <Alert
        type="info" showIcon
        message="Aquí ves las clases que envía el sistema externo. El pago de las instructoras se calcula en «Ciclos y cálculos»: tarifa por hora × duración de cada clase dictada en el período. La tarifa se registra en la ficha del colaborador (Cálculo del honorario «Por hora»)."
      />
      <Space>
        <Select
          allowClear placeholder="Estado" className="w-52" value={estado} onChange={setEstado}
          options={Object.entries(ESTADOS).map(([value, e]) => ({ value, label: e.label }))}
        />
        <Button icon={<ReloadOutlined />} onClick={cargar}>Actualizar</Button>
      </Space>
      <Table
        size="middle" rowKey="id" loading={cargando} dataSource={lotes} pagination={false}
        locale={{ emptyText: <Empty description="Aún no se recibió ningún lote" /> }}
        columns={[
          { title: 'Periodo', render: (_, l) => periodo(l) },
          { title: 'Referencia', dataIndex: 'referencia' },
          { title: 'Estado', dataIndex: 'estado', render: (e) => <TagEstado estado={e} /> },
          { title: 'Clases', dataIndex: 'total_clases', align: 'right' },
          { title: 'Observadas', dataIndex: 'total_observadas', align: 'right', render: (v) => (v > 0 ? <Tag color="orange">{v}</Tag> : 0) },
          { title: 'Monto estimado', dataIndex: 'total_estimado', align: 'right', render: soles },
          { title: '', render: (_, l) => <Button size="small" onClick={() => setAbierto(l.id)}>Revisar</Button> },
        ]}
      />
      <DetalleLote loteId={abierto} abierto={abierto !== null} onCerrar={() => setAbierto(null)} onCambio={cargar} permisos={permisos} />
    </Space>
  );
}
