import { DeleteOutlined, EditOutlined } from '@ant-design/icons';
import { Button, Form, Input, InputNumber, Modal, Select, Table, Tag, Tooltip } from 'antd';
import { useEffect, useState } from 'react';
import { useConceptoDefinicionesPlame } from '../../configuracion/hooks/useConceptoDefinicionesPlame';

const CONCEPTOS_REGISTRABLES = [
  { codigo: 'COMISION', nombre: 'Comisión por ventas', tipo: 'ingreso' },
  { codigo: 'BONIFICACION', nombre: 'Bonificación', tipo: 'ingreso' },
  { codigo: 'BONO_NO_REMUNERATIVO', nombre: 'Bono / liberalidad no remunerativa', tipo: 'ingreso' },
  { codigo: 'ADELANTO_SUELDO', nombre: 'Adelanto de sueldo', tipo: 'egreso' },
  { codigo: 'DESCUENTO_ERROR_OPERATIVO', nombre: 'Descuento por error operativo', tipo: 'egreso' },
  { codigo: 'DESCUENTO_COMPRA_MERCADERIA', nombre: 'Descuento por compra de mercadería', tipo: 'egreso' },
  { codigo: 'DESCUENTO_TARDANZA_CLASES', nombre: 'Descuento por tardanza en clases', tipo: 'egreso' },
  { codigo: 'DESCUENTO_CLASE_NO_BRINDADA', nombre: 'Descuento por clase no brindada', tipo: 'egreso' },
];

// Solo se ofrecen en empresas con «Pago por clases habilitado» (Firme Studio).
const CONCEPTOS_PAGO_POR_CLASES = ['DESCUENTO_TARDANZA_CLASES', 'DESCUENTO_CLASE_NO_BRINDADA'];

// Para honorarios el backend solo admite ingresos de comisión/bonificación. «Horas extra» y «Clases extra» se
// registran como Bonificación (concepto `base`) y la etiqueta queda al inicio del motivo para distinguirlas.
const INGRESOS_PAGO_POR_CLASES = [
  { codigo: 'HORAS_EXTRA_CLASES', nombre: 'Horas extra', tipo: 'ingreso', base: 'BONIFICACION' },
  { codigo: 'CLASES_EXTRA', nombre: 'Clases extra', tipo: 'ingreso', base: 'BONIFICACION' },
];

// Demasiado genéricos para PLAME (Tabla 22) por sí solos — exigen elegir
// una clasificación concreta ya definida en Catálogos SUNAT.
const CONCEPTOS_CON_DEFINICION = ['BONIFICACION', 'BONO_NO_REMUNERATIVO'];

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
  const { definiciones, loading: definicionesLoading, fetchDefiniciones } = useConceptoDefinicionesPlame();

  useEffect(() => {
    if (!open) {
      form.resetFields();
      setTipoSeleccionado(null);
      setEditandoId(null);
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
    form.setFieldsValue({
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
    const ingresoDeClases = INGRESOS_PAGO_POR_CLASES.find((c) => c.codigo === values.codigo);
    const concepto = catalogo.find((c) => c.codigo === (ingresoDeClases?.base ?? values.codigo));
    const payload = {
      concepto_id: concepto.id,
      concepto_definicion_id: values.concepto_definicion_id,
      monto: values.monto,
      motivo: ingresoDeClases ? `${ingresoDeClases.nombre}${values.motivo ? `: ${values.motivo}` : ''}` : values.motivo,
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

  const opcionesDisponibles = CONCEPTOS_REGISTRABLES
    .filter((c) => catalogo.some((k) => k.codigo === c.codigo))
    .filter((c) => pagoPorClases || !CONCEPTOS_PAGO_POR_CLASES.includes(c.codigo))
    .concat(esHonorarios && pagoPorClases && catalogo.some((k) => k.codigo === 'BONIFICACION') ? INGRESOS_PAGO_POR_CLASES : []);
  const codigoSeleccionado = Form.useWatch('codigo', form);
  const esOtroConceptoPlame = codigoSeleccionado === 'BONO_NO_REMUNERATIVO';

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
        <Form.Item name="codigo" label="Concepto" rules={[{ required: true, message: 'Selecciona un concepto' }]}>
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
        <Form.Item name="monto" label="Monto (S/)" rules={[{ required: true, message: 'Ingresa un monto' }]}>
          <InputNumber className="w-full" min={0.01} step={0.01} precision={2} />
        </Form.Item>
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
          { title: 'Concepto', dataIndex: 'nombre' },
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
