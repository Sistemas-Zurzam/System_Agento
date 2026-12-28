import { useEffect, useState } from 'react';
import { Alert, App, Button, DatePicker, Empty, Form, Input, InputNumber, Modal, Popconfirm, Segmented, Select, Tag } from 'antd';
import { DeleteOutlined, PlusOutlined } from '@ant-design/icons';
import dayjs from 'dayjs';
import api from '../../../services/api';

/**
 * Retención judicial por alimentos de un colaborador (Figma sección 20,
 * "Planilla · Retención judicial"). Lista las órdenes del juzgado y permite
 * registrar una nueva. El cálculo de la boleta la aplica en los períodos en
 * que está vigente: % sobre la remuneración neta (ingresos − AFP/ONP − 5ta),
 * o monto fijo, con tope del 60% (art. 648 del Código Procesal Civil).
 */

const fecha = (v) => (v ? dayjs(v).format('DD/MM/YYYY') : null);
const soles = (v) => `S/ ${Number(v ?? 0).toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

export default function RetencionJudicialModal({ colaborador, open, onClose, puedeEditar }) {
  const { message } = App.useApp();
  const [form] = Form.useForm();
  const [ordenes, setOrdenes] = useState([]);
  const [cargadoPara, setCargadoPara] = useState(null);
  const [recarga, setRecarga] = useState(0);
  const [formAbierto, setFormAbierto] = useState(false);
  const [guardando, setGuardando] = useState(false);
  const tipo = Form.useWatch('tipo', form) ?? 'porcentaje';
  const [bancos, setBancos] = useState([]);

  useEffect(() => {
    if (!open || bancos.length) return;
    api.get('/bancos').then(({ data }) => setBancos(data.data ?? [])).catch(() => {});
  }, [open, bancos.length]);

  const clave = open && colaborador ? `${colaborador.id}|${recarga}` : null;
  const cargando = Boolean(clave) && cargadoPara !== clave;

  useEffect(() => {
    if (!clave) return undefined;
    let activo = true;
    api.get(`/colaboradores/${colaborador.id}/retenciones-judiciales`)
      .then(({ data }) => {
        if (!activo) return;
        setOrdenes(data.data ?? []);
        setFormAbierto((data.data ?? []).length === 0 && puedeEditar);
      })
      .catch(() => activo && setOrdenes([]))
      .finally(() => activo && setCargadoPara(clave));
    return () => { activo = false; };
  }, [clave, colaborador, puedeEditar]);

  const guardar = async () => {
    const valores = await form.validateFields();
    setGuardando(true);
    try {
      await api.post(`/colaboradores/${colaborador.id}/retenciones-judiciales`, {
        ...valores,
        vigencia_desde: valores.vigencia_desde.format('YYYY-MM-DD'),
        vigencia_hasta: valores.vigencia_hasta ? valores.vigencia_hasta.format('YYYY-MM-DD') : null,
      });
      message.success('Retención judicial registrada. Se aplicará al recalcular la planilla.');
      form.resetFields();
      setFormAbierto(false);
      setRecarga((n) => n + 1);
    } catch (e) {
      const errores = e?.response?.data?.errors;
      message.error(errores ? Object.values(errores).flat()[0] : 'No se pudo registrar la retención.');
    } finally {
      setGuardando(false);
    }
  };

  const eliminar = async (orden) => {
    try {
      await api.delete(`/retenciones-judiciales/${orden.id}`);
      message.success('Retención eliminada.');
      setRecarga((n) => n + 1);
    } catch {
      message.error('No se pudo eliminar la retención.');
    }
  };

  const nombre = colaborador ? (colaborador.nombre_completo ?? `${colaborador.nombres ?? ''} ${colaborador.apellidos ?? ''}`).trim() : '';

  return (
    <Modal
      open={open}
      onCancel={onClose}
      title={`Retención judicial · ${nombre}`}
      width={620}
      destroyOnHidden
      footer={formAbierto
        ? [<Button key="c" onClick={() => (ordenes.length ? setFormAbierto(false) : onClose())}>Cancelar</Button>, <Button key="g" type="primary" loading={guardando} onClick={guardar}>Registrar retención</Button>]
        : [<Button key="x" onClick={onClose}>Cerrar</Button>]}
    >
      <Alert
        type="info"
        showIcon
        className="mb-4"
        message="Se descuenta cada mes sobre la remuneración neta (ingresos − AFP/ONP − 5ta), con tope del 60%. Sale en la boleta como concepto PLAME 0703."
      />

      {cargando ? null : ordenes.length === 0 && !formAbierto ? (
        <Empty description="Sin órdenes de retención" />
      ) : (
        <div className="space-y-2 mb-4">
          {ordenes.map((o) => (
            <div key={o.id} className="flex items-start justify-between rounded-lg border border-gray-200 px-4 py-3">
              <div>
                <div className="font-medium text-gray-900">
                  {o.tipo === 'porcentaje' ? `${o.valor}% de la remuneración neta` : `${soles(o.valor)} fijos al mes`}
                  <Tag className="ml-2" color={o.vigente ? 'green' : 'default'}>{o.vigente ? 'Vigente' : 'No vigente'}</Tag>
                </div>
                <div className="text-xs text-gray-500 mt-0.5">
                  Exp. {o.expediente}{o.juzgado ? ` · ${o.juzgado}` : ''} · Beneficiario: {o.beneficiario}
                </div>
                <div className="text-xs text-gray-500">
                  Desde {fecha(o.vigencia_desde)}{o.vigencia_hasta ? ` hasta ${fecha(o.vigencia_hasta)}` : ' · sin fecha de fin'}
                </div>
                <div className="text-xs text-gray-500 mt-0.5">
                  {o.banco ? `Abono: ${o.banco} ${o.numero_cuenta ?? ''}${o.cci ? ` · CCI ${o.cci}` : ''}` : (o.banco_cuenta ? `Cuenta ${o.banco_cuenta}` : 'Sin cuenta del beneficiario')}
                  <Tag className="ml-2" color={o.listo_para_abono ? 'blue' : 'orange'}>{o.listo_para_abono ? 'Lista para pago masivo' : 'Falta cuenta para el pago masivo'}</Tag>
                </div>
              </div>
              {puedeEditar && (
                <Popconfirm title="¿Eliminar esta retención?" description="Las boletas ya calculadas no cambian hasta recalcular." okText="Eliminar" cancelText="Cancelar" onConfirm={() => eliminar(o)}>
                  <Button size="small" type="text" danger icon={<DeleteOutlined />} aria-label="Eliminar retención" />
                </Popconfirm>
              )}
            </div>
          ))}
          {puedeEditar && !formAbierto && (
            <Button icon={<PlusOutlined />} onClick={() => setFormAbierto(true)}>Agregar otra orden</Button>
          )}
        </div>
      )}

      {formAbierto && (
        <Form form={form} layout="vertical" initialValues={{ tipo: 'porcentaje', vigencia_desde: dayjs().startOf('month') }} requiredMark="optional">
          <Form.Item name="tipo" label="Cómo lo fija el juzgado">
            <Segmented options={[{ label: 'Porcentaje', value: 'porcentaje' }, { label: 'Monto fijo', value: 'monto_fijo' }]} />
          </Form.Item>
          <div className="grid grid-cols-2 gap-x-4">
            <Form.Item
              name="valor"
              label={tipo === 'porcentaje' ? 'Porcentaje' : 'Monto mensual'}
              rules={[{ required: true, message: 'Requerido' }, ...(tipo === 'porcentaje' ? [{ type: 'number', max: 60, message: 'Máximo 60% (art. 648 CPC)' }] : [])]}
            >
              <InputNumber className="w-full" min={0.01} precision={2} addonAfter={tipo === 'porcentaje' ? '%' : undefined} addonBefore={tipo === 'monto_fijo' ? 'S/' : undefined} />
            </Form.Item>
            <Form.Item name="expediente" label="N.° de expediente" rules={[{ required: true, message: 'Requerido' }]}>
              <Input placeholder="00123-2026-0-1801-JP-FC-01" />
            </Form.Item>
            <Form.Item name="beneficiario" label="Beneficiario" rules={[{ required: true, message: 'Requerido' }]}>
              <Input placeholder="Nombre de quien recibe la pensión" />
            </Form.Item>
            <Form.Item name="documento_beneficiario" label="DNI del beneficiario" extra="Necesario para abonarle por el banco">
              <Input maxLength={20} />
            </Form.Item>
            <Form.Item name="juzgado" label="Juzgado">
              <Input placeholder="Juzgado de Paz Letrado de…" />
            </Form.Item>
            <Form.Item name="banco_id" label="Banco del beneficiario">
              <Select allowClear placeholder="Selecciona el banco" options={bancos.map((b) => ({ value: b.id, label: b.nombre }))} />
            </Form.Item>
            <Form.Item name="tipo_cuenta" label="Tipo de cuenta">
              <Select allowClear options={[{ value: 'ahorro', label: 'Ahorros' }, { value: 'corriente', label: 'Corriente' }]} />
            </Form.Item>
            <Form.Item name="numero_cuenta" label="N.° de cuenta" rules={[{ pattern: /^[0-9-]{8,30}$/, message: 'Solo números' }]}>
              <Input maxLength={30} />
            </Form.Item>
            <Form.Item name="cci" label="CCI (20 dígitos)" extra="Obligatorio si el banco del beneficiario es distinto al de la empresa" rules={[{ pattern: /^[0-9]{20}$/, message: 'Debe tener 20 dígitos' }]}>
              <Input maxLength={20} />
            </Form.Item>
            <Form.Item name="vigencia_desde" label="Retener desde" rules={[{ required: true, message: 'Requerido' }]}>
              <DatePicker className="w-full" format="DD/MM/YYYY" />
            </Form.Item>
            <Form.Item name="vigencia_hasta" label="Hasta">
              <DatePicker className="w-full" format="DD/MM/YYYY" />
            </Form.Item>
          </div>
        </Form>
      )}
    </Modal>
  );
}
