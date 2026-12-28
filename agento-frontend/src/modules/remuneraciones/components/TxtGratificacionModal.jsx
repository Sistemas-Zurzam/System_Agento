import { DownloadOutlined } from '@ant-design/icons';
import { Alert, App, Button, DatePicker, Form, Modal, Radio, Select } from 'antd';
import dayjs from 'dayjs';
import { useEffect, useState } from 'react';
import api from '../../../services/api';
import { useCuentasBancariasEmpresa } from '../../configuracion/hooks/useCuentasBancariasEmpresa';

/** Lee el mensaje de error de una respuesta pedida como blob. */
async function mensajeDeError(error, porDefecto) {
  let datos = error.response?.data;
  if (datos instanceof Blob) {
    try { datos = JSON.parse(await datos.text()); } catch { datos = null; }
  }
  return Object.values(datos?.errors ?? {})?.[0]?.[0] ?? datos?.message ?? porDefecto;
}

/**
 * TXT del banco para pagar la gratificación calculada: el neto de cada
 * colaborador a su cuenta de haberes. Telecrédito BCP pide la cuenta de
 * cargo y la fecha de proceso; BBVA Net Cash usa la cuenta BBVA de haberes
 * de la empresa. No marca nada como pagado.
 */
export default function TxtGratificacionModal({ open, onCancel, beneficioId, empresaId, puedeBcp, puedeBbva }) {
  const { message } = App.useApp();
  const [form] = Form.useForm();
  const { cuentas, fetchCuentas } = useCuentasBancariasEmpresa(empresaId);
  const [descargando, setDescargando] = useState(false);
  const banco = Form.useWatch('banco', form);
  const cuentasBcp = cuentas.filter((c) => c.activo && c.uso === 'haberes' && c.banco?.codigo === 'bcp');

  useEffect(() => {
    if (open && puedeBcp) fetchCuentas().catch(() => message.error('No se pudieron cargar las cuentas de la empresa'));
  }, [open, puedeBcp, fetchCuentas, message]);

  const descargar = async () => {
    const valores = await form.validateFields();
    const esBcp = valores.banco === 'telecredito-bcp';
    const cuerpo = esBcp ? { cuenta_cargo_id: valores.cuenta_cargo_id, fecha_proceso: valores.fecha_proceso.format('YYYY-MM-DD') } : {};
    setDescargando(true);
    try {
      const respuesta = await api.post(`/beneficios-sociales/${beneficioId}/gratificacion/${valores.banco}/exportar`, cuerpo, { responseType: 'blob' });
      const nombre = respuesta.headers?.['content-disposition']?.match(/filename="?([^";]+)"?/)?.[1] ?? 'GRATIFICACION.txt';
      const url = window.URL.createObjectURL(respuesta.data);
      const enlace = document.createElement('a');
      enlace.href = url;
      enlace.download = nombre;
      document.body.appendChild(enlace);
      enlace.click();
      enlace.remove();
      window.URL.revokeObjectURL(url);
      message.success('Archivo del banco descargado');
      onCancel();
    } catch (error) {
      message.error(await mensajeDeError(error, 'No se pudo generar el archivo del banco'));
    } finally {
      setDescargando(false);
    }
  };

  const bancoInicial = puedeBbva ? 'bbva-netcash' : 'telecredito-bcp';

  return (
    <Modal
      open={open}
      title="TXT del banco para la gratificación"
      onCancel={onCancel}
      destroyOnHidden
      footer={[
        <Button key="cancelar" onClick={onCancel}>Cancelar</Button>,
        <Button key="descargar" type="primary" icon={<DownloadOutlined />} loading={descargando} onClick={descargar}>Descargar TXT</Button>,
      ]}
    >
      <p className="mb-3 text-sm text-gray-600">
        Paga el neto de la gratificación de cada colaborador a su cuenta de haberes. Revisa los montos antes de generarlo;
        cuando el banco procese el pago, usa «Marcar como pagado».
      </p>
      <Form form={form} layout="vertical" initialValues={{ banco: bancoInicial, fecha_proceso: dayjs() }}>
        <Form.Item name="banco" label="Banco">
          <Radio.Group>
            {puedeBbva && <Radio value="bbva-netcash">BBVA Net Cash</Radio>}
            {puedeBcp && <Radio value="telecredito-bcp">Telecrédito BCP</Radio>}
          </Radio.Group>
        </Form.Item>
        {banco === 'telecredito-bcp' && (
          <>
            <Form.Item name="cuenta_cargo_id" label="Cuenta de cargo BCP" rules={[{ required: true, message: 'Elige la cuenta de cargo' }]}>
              <Select
                placeholder={cuentasBcp.length ? 'Elige la cuenta' : 'La empresa no tiene cuentas BCP de haberes'}
                options={cuentasBcp.map((c) => ({ value: c.id, label: `${c.banco?.nombre ?? 'BCP'} • ${c.numero_cuenta}` }))}
              />
            </Form.Item>
            <Form.Item name="fecha_proceso" label="Fecha de proceso" rules={[{ required: true, message: 'Indica la fecha de proceso' }]}>
              <DatePicker className="w-full" format="DD/MM/YYYY" />
            </Form.Item>
          </>
        )}
        {banco === 'bbva-netcash' && (
          <Alert type="info" showIcon message="Se usa la cuenta BBVA de haberes predeterminada de la empresa." />
        )}
      </Form>
    </Modal>
  );
}
