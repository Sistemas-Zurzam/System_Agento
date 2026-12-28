import { useState } from 'react';
import { Alert, Checkbox, DatePicker, Form, Input, Modal, Tag } from 'antd';
import { ExclamationCircleFilled } from '@ant-design/icons';
import dayjs from 'dayjs';
import api from '../../../services/api';
import { reglasFechasCiclo } from '../utils/validacionFechasCiclo';

const REGLAS = reglasFechasCiclo();

/**
 * Generar ciclos (Figma sección 20, "Nuevo ciclo" multiempresa). Crea un ciclo
 * por empresa con las mismas fechas en un solo paso. Solo se pueden elegir
 * empresas que aún no tienen ciclo en el mes. Si se abre desde "Generar" de
 * una fila, esa empresa viene marcada.
 * Datos: POST /ciclos-remunerativos-por-empresa (todo o nada).
 *
 * El padre lo monta con una key distinta cada vez que se abre, así el
 * formulario arranca con los valores del mes sin efectos.
 */
export default function GenerarCiclosModal({ open, datos, empresaInicial, onCancel, onGenerado }) {
  const [form] = Form.useForm();
  const [guardando, setGuardando] = useState(false);
  const [errores, setErrores] = useState([]);

  const filas = datos?.empresas ?? [];
  const disponibles = filas.filter((f) => !f.ciclo);
  const sugeridas = datos?.fechas_sugeridas ?? {};
  const seleccion = Form.useWatch('empresa_ids', form) ?? [];
  const conPendiente = filas.filter((f) => seleccion.includes(f.empresa.id) && f.ciclo_anterior_pendiente);
  const colaboradores = filas
    .filter((f) => seleccion.includes(f.empresa.id))
    .reduce((t, f) => t + f.colaboradores_activos, 0);

  const valoresIniciales = {
    empresa_ids: empresaInicial ? [empresaInicial] : disponibles.map((f) => f.empresa.id),
    nombre: datos?.nombre_sugerido,
    fecha_inicio: sugeridas.fecha_inicio ? dayjs(sugeridas.fecha_inicio) : null,
    fecha_fin: sugeridas.fecha_fin ? dayjs(sugeridas.fecha_fin) : null,
    fecha_corte_asistencia: sugeridas.fecha_corte_asistencia ? dayjs(sugeridas.fecha_corte_asistencia) : null,
    fecha_pago: sugeridas.fecha_pago ? dayjs(sugeridas.fecha_pago) : null,
  };

  const handleOk = async () => {
    const v = await form.validateFields();
    setGuardando(true);
    setErrores([]);
    try {
      const { data } = await api.post('/ciclos-remunerativos-por-empresa', {
        empresa_ids: v.empresa_ids,
        nombre: v.nombre,
        fecha_inicio: v.fecha_inicio.format('YYYY-MM-DD'),
        fecha_fin: v.fecha_fin.format('YYYY-MM-DD'),
        fecha_corte_asistencia: v.fecha_corte_asistencia.format('YYYY-MM-DD'),
        fecha_pago: v.fecha_pago.format('YYYY-MM-DD'),
      });
      onGenerado(data.data);
    } catch (err) {
      const e = err.response?.data?.errors;
      setErrores(e ? Object.values(e).flat() : ['No se pudieron generar los ciclos. Intenta de nuevo.']);
    } finally {
      setGuardando(false);
    }
  };

  const unaSola = seleccion.length === 1;

  return (
    <Modal
      title="Generar ciclo remunerativo"
      open={open}
      onCancel={onCancel}
      onOk={handleOk}
      confirmLoading={guardando}
      okText={unaSola ? 'Generar ciclo' : `Generar ${seleccion.length} ciclos`}
      okButtonProps={{ disabled: seleccion.length === 0 }}
      cancelText="Cancelar"
      width={{ xs: '95%', sm: '85%', md: 640 }}
      destroyOnHidden
    >
      <p className="text-sm text-gray-500 mb-4">
        Se crea un ciclo por empresa, con las mismas fechas. Cada empresa calcula, aprueba y paga su planilla por separado.
      </p>
      <Form form={form} layout="vertical" initialValues={valoresIniciales}>
        <Form.Item
          name="empresa_ids"
          label="Empresas"
          rules={[{ required: true, type: 'array', min: 1, message: 'Elige al menos una empresa' }]}
          extra={seleccion.length > 0 ? `${seleccion.length} ${unaSola ? 'empresa' : 'empresas'} · ${colaboradores} colaboradores activos` : null}
        >
          <Checkbox.Group className="w-full">
            <div className="w-full rounded-lg border border-gray-200 divide-y divide-gray-100 max-h-64 overflow-y-auto">
              {filas.map((f) => (
                <label
                  key={f.empresa.id}
                  className={`flex items-center gap-3 px-3 py-2 ${f.ciclo ? 'bg-gray-50' : 'cursor-pointer hover:bg-gray-50'}`}
                >
                  <Checkbox value={f.empresa.id} disabled={!!f.ciclo} />
                  <div className="flex-1 min-w-0">
                    <div className="font-medium text-gray-800 truncate">{f.empresa.nombre}</div>
                    <div className="text-xs text-gray-500">
                      {f.empresa.ruc ? `RUC ${f.empresa.ruc} · ` : ''}{f.colaboradores_activos} colaboradores
                    </div>
                  </div>
                  {f.ciclo
                    ? <Tag>Ya tiene ciclo</Tag>
                    : f.ciclo_anterior_pendiente && <Tag color="warning">Ciclo anterior sin pagar</Tag>}
                </label>
              ))}
            </div>
          </Checkbox.Group>
        </Form.Item>

        <Form.Item name="nombre" label="Nombre del ciclo" rules={[{ required: true, message: 'Ingresa un nombre' }]}>
          <Input placeholder="Ej. Planilla Diciembre 2026" />
        </Form.Item>
        <div className="grid grid-cols-1 sm:grid-cols-2 gap-x-4">
          <Form.Item name="fecha_inicio" label="Inicio del período" rules={[{ required: true, message: 'Requerido' }]}>
            <DatePicker className="w-full" format="DD/MM/YYYY" />
          </Form.Item>
          <Form.Item name="fecha_fin" label="Fin del período" dependencies={['fecha_inicio']} rules={[{ required: true, message: 'Requerido' }, REGLAS.fecha_fin]}>
            <DatePicker className="w-full" format="DD/MM/YYYY" />
          </Form.Item>
          <Form.Item
            name="fecha_corte_asistencia"
            label="Corte de asistencia"
            tooltip="Último día de asistencia que entra en esta planilla. Lo posterior pasa al ciclo siguiente."
            dependencies={['fecha_inicio', 'fecha_fin']}
            rules={[{ required: true, message: 'Requerido' }, REGLAS.fecha_corte_asistencia]}
          >
            <DatePicker className="w-full" format="DD/MM/YYYY" />
          </Form.Item>
          <Form.Item name="fecha_pago" label="Fecha de pago" dependencies={['fecha_fin']} rules={[{ required: true, message: 'Requerido' }, REGLAS.fecha_pago]}>
            <DatePicker className="w-full" format="DD/MM/YYYY" />
          </Form.Item>
        </div>
      </Form>

      {conPendiente.length > 0 && (
        <Alert
          type="warning"
          showIcon
          icon={<ExclamationCircleFilled />}
          className="mb-3"
          message="Hay ciclos anteriores sin pagar"
          description={conPendiente.map((f) => `${f.empresa.nombre}: ${f.ciclo_anterior_pendiente.nombre}`).join(' · ')}
        />
      )}
      {errores.length > 0 && (
        <Alert
          type="error"
          showIcon
          message="No se generó ningún ciclo"
          description={<ul className="list-disc pl-4 m-0">{errores.map((e) => <li key={e}>{e}</li>)}</ul>}
        />
      )}
    </Modal>
  );
}
