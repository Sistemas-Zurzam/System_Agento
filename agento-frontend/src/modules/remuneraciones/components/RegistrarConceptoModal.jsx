import { DeleteOutlined, EditOutlined } from '@ant-design/icons';
import { Button, DatePicker, Form, Input, InputNumber, Modal, Segmented, Select, Table, Tag, Tooltip } from 'antd';
import dayjs from 'dayjs';
import { useEffect, useState } from 'react';
import { useConceptoDefinicionesPlame } from '../../configuracion/hooks/useConceptoDefinicionesPlame';

const CONCEPTOS_REGISTRABLES = [
  { codigo: 'HORAS_EXTRA_FERIADOS', nombre: 'Horas Extra / Feriados', tipo: 'ingreso' },
  { codigo: 'COMISION', nombre: 'Comisión por ventas', tipo: 'ingreso' },
  { codigo: 'BONIFICACION', nombre: 'Bonificación', tipo: 'ingreso' },
  { codigo: 'BONIFICACION_NOCTURNA', nombre: 'Bonificación por trabajo nocturno', tipo: 'ingreso' },
  { codigo: 'BONO_NO_REMUNERATIVO', nombre: 'Bono / liberalidad no remunerativa', tipo: 'ingreso' },
  { codigo: 'ADELANTO_SUELDO', nombre: 'Adelanto de sueldo', tipo: 'egreso' },
  { codigo: 'DESCUENTO_ERROR_OPERATIVO', nombre: 'Descuento por error operativo', tipo: 'egreso' },
  { codigo: 'DESCUENTO_COMPRA_MERCADERIA', nombre: 'Descuento por compra de mercadería', tipo: 'egreso' },
  { codigo: 'DESCUENTO_TARDANZA_CLASES', nombre: 'Descuento por tardanza en clases', tipo: 'egreso' },
  { codigo: 'DESCUENTO_CLASE_NO_BRINDADA', nombre: 'Descuento por clase no brindada', tipo: 'egreso' },
  { codigo: 'HORAS_EXTRA_CLASES', nombre: 'Horas extra', tipo: 'ingreso' },
  { codigo: 'CLASES_EXTRA', nombre: 'Clases extra', tipo: 'ingreso' },
];

// Solo se ofrecen en empresas con «Pago por clases habilitado» (Firme Studio).
const CONCEPTOS_PAGO_POR_CLASES = ['DESCUENTO_TARDANZA_CLASES', 'DESCUENTO_CLASE_NO_BRINDADA', 'HORAS_EXTRA_CLASES', 'CLASES_EXTRA'];

// Ingresos de las instructoras: solo para honorarios (el backend no los admite en planilla).
const INGRESOS_SOLO_HONORARIOS = ['HORAS_EXTRA_CLASES', 'CLASES_EXTRA'];

// Demasiado genéricos para PLAME (Tabla 22) por sí solos — exigen elegir
// una clasificación concreta ya definida en Catálogos SUNAT.
const CONCEPTOS_CON_DEFINICION = ['BONIFICACION', 'BONO_NO_REMUNERATIVO'];
const CONCEPTO_HORAS_EXTRA_FERIADOS = 'HORAS_EXTRA_FERIADOS';

// Reintegro de un mes anterior: se paga en este ciclo con el mismo concepto
// (y código PLAME) que tuvo en su mes de origen. Solo planilla.
const CONCEPTOS_REINTEGRABLES = ['SUELDO_BASICO', 'ASIGNACION_FAMILIAR', 'HE_25', 'HE_35', 'HE_100', 'COMISION', 'BONIFICACION'];

const MESES = ['ene.', 'feb.', 'mar.', 'abr.', 'may.', 'jun.', 'jul.', 'ago.', 'set.', 'oct.', 'nov.', 'dic.'];
const etiquetaMes = (periodo) => {
  const [anio, mes] = String(periodo).split('-').map(Number);
  return `${MESES[mes - 1] ?? ''} ${anio}`;
};

/**
 * Registra un concepto manual (comisión/bono/adelanto/descuento) para UN
 * colaborador en el ciclo activo — el motor lo recoge automáticamente al
 * calcular. No permite elegir un código libre: solo los del catálogo, y el
 * tipo (ingreso/egreso) que decide dónde aparece en la boleta lo determina
 * siempre el catálogo, nunca este formulario.
 *
 * Para locadores, el backend limita los ingresos a adicionales de servicio`r`n * (comisiones/bonificaciones) y permite también los descuentos operativos.`r`n * Los conceptos exclusivos de planilla dependiente siguen sujetos a sus`r`n * reglas y clasificaciones PLAME.`r`n */
export default function RegistrarConceptoModal({ open, onCancel, onSubmit, onUpdate, onDelete, loading, colaborador, conceptos, conceptosLoading, catalogo, esHonorarios, pagoPorClases = false }) {
  const [form] = Form.useForm();
  const [tipoSeleccionado, setTipoSeleccionado] = useState(null);
  const [editandoId, setEditandoId] = useState(null);
  const [modo, setModo] = useState('mes');
  const { definiciones, loading: definicionesLoading, fetchDefiniciones } = useConceptoDefinicionesPlame();

  useEffect(() => {
    if (!open) {
      form.resetFields();
      setTipoSeleccionado(null);
      setEditandoId(null);
      setModo('mes');
    }
  }, [open, form]);

  const handleCambioConcepto = (value) => {
    setTipoSeleccionado(opcionesDisponibles.find((c) => c.codigo === value)?.tipo);
    form.setFieldValue('concepto_definicion_id', undefined);
    if (CONCEPTOS_CON_DEFINICION.includes(value)) {
      const concepto = catalogo.find((c) => c.codigo === value);
      if (concepto) fetchDefiniciones(concepto.id, concepto.codigo);
    }
  };

  const handleEditar = (item) => {
    setEditandoId(item.id);
    setTipoSeleccionado(item.tipo);
    setModo(item.periodo_origen ? 'reintegro' : 'mes');
    form.setFieldsValue({
      periodo_origen: item.periodo_origen ? dayjs(`${item.periodo_origen}-01`) : undefined,
      codigo: item.codigo,
      concepto_definicion_id: item.concepto_definicion_id ?? undefined,
      monto: Number(item.monto),
      motivo: item.motivo ?? undefined,
    });
    if (CONCEPTOS_CON_DEFINICION.includes(item.codigo)) {
      const concepto = catalogo.find((c) => c.codigo === item.codigo);
      if (concepto) fetchDefiniciones(concepto.id, concepto.codigo);
    }
  };

  const handleCancelarEdicion = () => {
    setEditandoId(null);
    form.resetFields();
    setTipoSeleccionado(null);
  };

  const handleOk = async () => {
    const values = await form.validateFields();
    const concepto = catalogo.find((c) => c.codigo === values.codigo);
    const payload = {
      concepto_id: concepto.id,
      concepto_definicion_id: values.concepto_definicion_id,
      monto: values.monto,
      motivo: values.motivo,
      periodo_origen: modo === 'reintegro' && values.periodo_origen ? values.periodo_origen.format('YYYY-MM') : null,
    };
    if (editandoId) {
      await onUpdate(colaborador.id, editandoId, payload);
      setEditandoId(null);
    } else {
      await onSubmit(colaborador.id, payload);
    }
    form.resetFields();
    setTipoSeleccionado(null);
  };

  const opcionesReintegro = CONCEPTOS_REINTEGRABLES
    .map((codigo) => catalogo.find((k) => k.codigo === codigo))
    .filter(Boolean)
    .map((k) => ({ codigo: k.codigo, nombre: k.nombre, tipo: 'ingreso' }));
  const opcionesDisponibles = modo === 'reintegro' ? opcionesReintegro : CONCEPTOS_REGISTRABLES
    .filter((c) => catalogo.some((k) => k.codigo === c.codigo))
    .filter((c) => !esHonorarios || c.codigo !== CONCEPTO_HORAS_EXTRA_FERIADOS)
    .filter((c) => pagoPorClases || !CONCEPTOS_PAGO_POR_CLASES.includes(c.codigo))
    .filter((c) => esHonorarios || !INGRESOS_SOLO_HONORARIOS.includes(c.codigo));
  const codigoSeleccionado = Form.useWatch('codigo', form);
  const esOtroConceptoPlame = codigoSeleccionado === 'BONO_NO_REMUNERATIVO';
  const esHorasExtraFeriados = codigoSeleccionado === CONCEPTO_HORAS_EXTRA_FERIADOS;

  return (
    <Modal
      title={`Registrar concepto — ${colaborador?.nombre_completo ?? ''}`}
      open={open}
      onCancel={onCancel}
      onOk={handleOk}
      confirmLoading={loading}
      okText={editandoId ? 'Actualizar' : 'Registrar'}
      cancelText="Cancelar"
      width={{ xs: '95%', sm: '85%', md: 640 }}
      destroyOnHidden
    >
      <Form form={form} layout="vertical" className="mb-4">
        {!esHonorarios && (
          <Form.Item label="Qué vas a registrar">
            <Segmented
              value={modo}
              onChange={(v) => { setModo(v); form.setFieldsValue({ codigo: undefined, concepto_definicion_id: undefined, periodo_origen: undefined }); setTipoSeleccionado(null); }}
              options={[{ label: 'Concepto de este mes', value: 'mes' }, { label: 'Reintegro de un mes anterior', value: 'reintegro' }]}
            />
          </Form.Item>
        )}
        {modo === 'reintegro' && (
          <Form.Item
            name="periodo_origen"
            label="Mes en que se debió pagar"
            rules={[{ required: true, message: 'Elige el mes de origen' }]}
            extra="Se paga en esta planilla con el mismo concepto y código PLAME del mes de origen. La 5ta se retiene ahora; EsSalud y AFP/ONP corresponden a ese mes."
          >
            <DatePicker picker="month" format="MMMM YYYY" className="w-full" disabledDate={(d) => d && d.isAfter(dayjs().subtract(1, 'month').endOf('month'))} />
          </Form.Item>
        )}
        <Form.Item name="codigo" label={modo === 'reintegro' ? 'Concepto a reintegrar' : 'Concepto'} rules={[{ required: true, message: 'Selecciona un concepto' }]}>
          <Select
            placeholder="Selecciona un concepto"
            options={opcionesDisponibles.map((c) => ({
              value: c.codigo,
              label: (
                <span>
                  {c.nombre} <Tag color={c.tipo === 'egreso' ? 'red' : 'green'} className="ml-1">{c.tipo === 'egreso' ? 'Descuento' : 'Ingreso'}</Tag>
                </span>
              ),
            }))}
            onChange={handleCambioConcepto}
          />
        </Form.Item>
        {CONCEPTOS_CON_DEFINICION.includes(codigoSeleccionado) && !esHonorarios && (
          <Form.Item
            name="concepto_definicion_id"
            label="Clasificación PLAME"
            rules={[{ required: true, message: 'Selecciona la clasificación específica' }]}
            extra={esOtroConceptoPlame
              ? 'Los códigos 1001–1020 son definiciones propias del empleador. Registra primero el nombre y código que usará la empresa en Configuración → Catálogos SUNAT → Conceptos PLAME.'
              : 'Selecciona la bonificación oficial que corresponda según la Tabla 22 de SUNAT.'}
          >
            <Select
              placeholder="Selecciona una clasificación"
              loading={definicionesLoading}
              disabled={definicionesLoading}
              notFoundContent={definicionesLoading
                ? 'Cargando clasificaciones...'
                : esOtroConceptoPlame
                  ? 'Configura una definición 1001–1020 en Catálogos SUNAT'
                  : 'No hay clasificaciones PLAME cargadas; verifica las migraciones'}
              options={definiciones.filter((d) => d.activo).map((d) => ({ value: d.id, label: `${d.nombre} (${d.codigo_plame})` }))}
            />
          </Form.Item>
        )}
        <Form.Item name="monto" label={esHorasExtraFeriados ? 'Monto bruto (S/)' : 'Monto (S/)'} rules={[{ required: true, message: 'Ingresa un monto' }]}>
          <InputNumber className="w-full" min={0.01} step={0.01} precision={2} />
        </Form.Item>
        {esHorasExtraFeriados && (
          <p className="text-xs text-gray-500">Ingresa el monto bruto total, sin seleccionar porcentajes. Se sumará a los ingresos al recalcular la boleta. Si ya hay horas extra calculadas desde asistencia, comprueba que no se duplique el pago.</p>
        )}
        <Form.Item name="motivo" label="Motivo / referencia">
          <Input.TextArea rows={2} maxLength={255} placeholder="Ej. Comisión ventas julio, adelanto solicitado el 05/08..." />
        </Form.Item>
        {tipoSeleccionado === 'egreso' && (
          <p className="text-xs text-gray-400">Este concepto se descontará del neto a pagar (no se suma a los ingresos).</p>
        )}
        {esHonorarios && tipoSeleccionado === 'ingreso' && (
          <p className="text-xs text-gray-500">Se sumará como adicional al servicio de honorarios; no usa clasificación PLAME.</p>
        )}
        {editandoId && (
          <p className="text-xs text-blue-500">
            Editando un concepto ya registrado. <a onClick={handleCancelarEdicion}>Cancelar edición</a>
          </p>
        )}
      </Form>

      <p className="mb-2 text-sm font-semibold text-gray-700">Conceptos ya registrados en este período</p>
      <Table
        size="small"
        rowKey="id"
        loading={conceptosLoading}
        dataSource={conceptos}
        pagination={false}
        locale={{ emptyText: 'Sin conceptos registrados todavía' }}
        columns={[
          {
            title: 'Concepto',
            dataIndex: 'nombre',
            render: (nombre, item) => (
              <span>{nombre}{item.periodo_origen && <Tag color="purple" className="ml-1">Reintegro {etiquetaMes(item.periodo_origen)}</Tag>}</span>
            ),
          },
          { title: 'Clasificación', dataIndex: 'concepto_definicion_nombre', render: (v) => v ?? <span className="text-gray-300">—</span> },
          {
            title: 'Tipo',
            dataIndex: 'tipo',
            width: 100,
            render: (tipo) => <Tag color={tipo === 'egreso' ? 'red' : 'green'}>{tipo === 'egreso' ? 'Descuento' : 'Ingreso'}</Tag>,
          },
          { title: 'Monto', dataIndex: 'monto', width: 110, render: (m) => `S/ ${Number(m).toFixed(2)}` },
          { title: 'Motivo', dataIndex: 'motivo', ellipsis: true },
          {
            title: 'Acciones',
            key: 'acciones',
            width: 90,
            render: (_, item) => (
              <div className="flex items-center gap-1">
                <Tooltip title="Editar">
                  <Button size="small" type="text" icon={<EditOutlined />} onClick={() => handleEditar(item)} />
                </Tooltip>
                <Tooltip title="Eliminar">
                  <Button size="small" type="text" danger icon={<DeleteOutlined />} onClick={() => onDelete(item)} />
                </Tooltip>
              </div>
            ),
          },
        ]}
      />
    </Modal>
  );
}
