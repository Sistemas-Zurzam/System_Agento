import { DeleteOutlined, PlusOutlined } from '@ant-design/icons';
import { Alert, App, Button, Form, Input, InputNumber, Modal, Popconfirm, Select, Table } from 'antd';
import { useEffect, useMemo, useState } from 'react';
import { useVariablesFueraPlanilla } from '../hooks/useVariablesFueraPlanilla';

const CONCEPTOS = [
  { value: 'HORAS_EXTRA', label: 'Horas extra' },
  { value: 'COMISION', label: 'Comisiones' },
];

const MESES = ['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Setiembre', 'Octubre', 'Noviembre', 'Diciembre'];

function soles(valor) {
  return `S/ ${Number(valor ?? 0).toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
}

function nombreMes(mes) {
  const [anio, numero] = String(mes).split('-');
  return `${MESES[Number(numero) - 1]} ${anio}`;
}

/**
 * Registro de horas extra y comisiones pagadas fuera de las planillas de
 * Agento (p. ej. julio, antes de usar el sistema). Solo cuentan para el
 * promedio de la gratificación: no generan ni modifican boletas.
 */
export default function VariablesFueraPlanillaModal({ open, onCancel, onCambio, tipo, anio, titulo, colaboradores = [], calculada }) {
  const { message } = App.useApp();
  const { listar, registrar, eliminar } = useVariablesFueraPlanilla();
  const [form] = Form.useForm();
  const [guardando, setGuardando] = useState(false);
  const [eliminando, setEliminando] = useState(null);
  const [recarga, setRecarga] = useState(0);
  // La respuesta guarda la clave con la que se pidió: mientras no coincida, está cargando.
  const clave = `${tipo}#${anio}#${recarga}`;
  const [resultado, setResultado] = useState({ clave: null, items: [] });
  const cargando = open && resultado.clave !== clave;
  const items = resultado.items;

  const mesesSemestre = useMemo(() => {
    const inicio = tipo === 'gratificacion_julio' ? 1 : 7;
    return Array.from({ length: 6 }, (_, i) => {
      const mes = `${anio}-${String(inicio + i).padStart(2, '0')}`;
      return { value: mes, label: nombreMes(mes) };
    });
  }, [tipo, anio]);

  const opcionesColaborador = useMemo(
    () => colaboradores.map((c) => ({ value: c.colaborador_id, label: `${c.colaborador}${c.legajo ? ` · ${c.legajo}` : ''}` })),
    [colaboradores],
  );

  useEffect(() => {
    if (!open) return undefined;
    let vigente = true;
    listar(tipo, anio)
      .then((data) => { if (vigente) setResultado({ clave, items: data }); })
      .catch(() => {
        if (!vigente) return;
        setResultado({ clave, items: [] });
        message.error('No se pudieron cargar los montos registrados');
      });
    return () => { vigente = false; };
  }, [open, clave, tipo, anio, listar, message]);

  const error = (err, porDefecto) => {
    const errores = err.response?.data?.errors;
    message.error(errores ? Object.values(errores)[0][0] : err.response?.data?.message ?? porDefecto);
  };

  const agregar = async () => {
    const valores = await form.validateFields();
    setGuardando(true);
    try {
      await registrar({ ...valores, tipo, anio, motivo: valores.motivo.trim() });
      message.success('Monto registrado');
      // El concepto vuelve a «Horas extra»: si se quedaba en el anterior, era fácil
      // registrar unas horas extra como comisión sin notarlo.
      form.resetFields(['codigo', 'monto', 'motivo']);
      setRecarga((n) => n + 1);
      onCambio?.();
    } catch (err) {
      error(err, 'No se pudo registrar el monto');
    } finally {
      setGuardando(false);
    }
  };

  const quitar = async (id) => {
    setEliminando(id);
    try {
      await eliminar(id);
      message.success('Monto eliminado');
      setRecarga((n) => n + 1);
      onCambio?.();
    } catch (err) {
      error(err, 'No se pudo eliminar el monto');
    } finally {
      setEliminando(null);
    }
  };

  const columnas = [
    {
      title: 'Colaborador',
      key: 'colaborador',
      render: (_, fila) => (
        <div className="min-w-0">
          <p className="truncate font-medium text-gray-900">{fila.colaborador}</p>
          <p className="truncate text-xs text-gray-400">{fila.legajo}</p>
        </div>
      ),
    },
    { title: 'Mes', dataIndex: 'mes', render: nombreMes },
    { title: 'Concepto', dataIndex: 'codigo', render: (v) => CONCEPTOS.find((c) => c.value === v)?.label ?? v },
    { title: 'Monto', dataIndex: 'monto', align: 'right', render: soles },
    { title: 'Motivo', dataIndex: 'motivo', render: (v, fila) => <span title={fila.registrado_por ? `Registrado por ${fila.registrado_por}` : undefined}>{v}</span> },
    {
      title: '',
      key: 'acciones',
      width: 48,
      render: (_, fila) => (
        <Popconfirm title="¿Eliminar este monto?" okText="Eliminar" cancelText="Cancelar" okButtonProps={{ danger: true }} onConfirm={() => quitar(fila.id)}>
          <Button type="text" danger size="small" icon={<DeleteOutlined />} loading={eliminando === fila.id} aria-label="Eliminar monto" />
        </Popconfirm>
      ),
    },
  ];

  return (
    <Modal
      open={open}
      title={`Horas extra y comisiones fuera de planilla · ${titulo ?? ''} ${anio}`}
      onCancel={onCancel}
      footer={<Button onClick={onCancel}>Cerrar</Button>}
      width={{ xs: '95%', lg: 960 }}
      destroyOnHidden
    >
      <div className="space-y-4">
        <p className="text-sm text-gray-600">
          Registra lo que se pagó fuera de las planillas de Agento (por ejemplo, julio, antes de usar el sistema) para que entre al promedio de la gratificación.
          Cada monto va en el mes en que se pagó. Una variable con montos registrados aquí entra siempre al promedio (suma del semestre / 6), aunque sean menos de 3 meses. No genera ni modifica boletas.
        </p>
        {calculada && (
          <Alert type="info" showIcon message="La gratificación ya está calculada: después de registrar los montos, pulsa «Recalcular gratificación» para aplicarlos." />
        )}

        <Form form={form} layout="vertical" initialValues={{ mes: mesesSemestre[0]?.value, codigo: 'HORAS_EXTRA' }}>
          <div className="grid grid-cols-1 gap-x-3 sm:grid-cols-2 lg:grid-cols-[2fr_1fr_1fr_1fr]">
            <Form.Item name="colaborador_id" label="Colaborador" rules={[{ required: true, message: 'Elige el colaborador' }]}>
              <Select showSearch optionFilterProp="label" placeholder="Buscar colaborador" options={opcionesColaborador} />
            </Form.Item>
            <Form.Item name="mes" label="Mes" rules={[{ required: true, message: 'Elige el mes' }]}>
              <Select options={mesesSemestre} />
            </Form.Item>
            <Form.Item name="codigo" label="Concepto" rules={[{ required: true, message: 'Elige el concepto' }]}>
              <Select options={CONCEPTOS} />
            </Form.Item>
            <Form.Item name="monto" label="Monto (S/)" rules={[{ required: true, message: 'Ingresa el monto' }]}>
              <InputNumber className="w-full" min={0.01} max={999999} step={0.01} precision={2} />
            </Form.Item>
          </div>
          <div className="flex flex-col gap-x-3 sm:flex-row sm:items-start">
            <Form.Item name="motivo" label="Motivo" className="flex-1" rules={[{ required: true, whitespace: true, message: 'Indica el motivo' }]}>
              <Input maxLength={255} placeholder="Ej. Horas extra de feriados 28 y 29/07, pagadas antes de usar Agento" />
            </Form.Item>
            <Form.Item label=" " className="sm:shrink-0">
              <Button type="primary" icon={<PlusOutlined />} loading={guardando} onClick={agregar}>Agregar</Button>
            </Form.Item>
          </div>
        </Form>

        <Table
          rowKey="id"
          size="small"
          loading={cargando}
          dataSource={items}
          columns={columnas}
          pagination={false}
          scroll={{ x: 720 }}
          locale={{ emptyText: 'Sin montos registrados en este semestre' }}
          summary={(filas) => (filas.length > 0 ? (
            <Table.Summary.Row>
              <Table.Summary.Cell index={0} colSpan={3}><span className="font-medium">Total</span></Table.Summary.Cell>
              <Table.Summary.Cell index={3} align="right"><span className="font-medium">{soles(filas.reduce((t, f) => t + Number(f.monto), 0))}</span></Table.Summary.Cell>
              <Table.Summary.Cell index={4} colSpan={2} />
            </Table.Summary.Row>
          ) : null)}
        />
      </div>
    </Modal>
  );
}
