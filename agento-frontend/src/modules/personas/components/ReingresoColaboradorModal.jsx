import { Alert, Checkbox, DatePicker, Form, Input, InputNumber, Modal, Select } from 'antd';
import dayjs from 'dayjs';
import { useEffect } from 'react';
import AreaSelect from '../../configuracion/components/AreaSelect';
import SedeSelect from '../../configuracion/components/SedeSelect';
import { REGIMEN_OPTIONS } from '../../configuracion/constants/regimenLaboral';
import { useHorarios } from '../../asistencia/hooks/useHorarios';
import { CATEGORIA_TRABAJADOR_OPTIONS, MODO_CALCULO_HONORARIOS_OPTIONS, PERIODICIDAD_OPTIONS, TIPO_CONTRATO_OPTIONS } from '../constants/opciones';

const REGIMEN_LOCACION = 'Locacion de Servicios';
const REGIMEN_PLANILLA_OPTIONS = REGIMEN_OPTIONS.filter((opcion) => opcion.value !== REGIMEN_LOCACION);
const esLocacion = (tipoContrato) => tipoContrato === 'locacion_servicios';
// Misma regla que Colaborador::tipoTrabajadorParaContrato() en el backend.
const tipoTrabajadorPara = (tipoContrato) => (esLocacion(tipoContrato) ? 'locador' : tipoContrato === 'practicas' ? 'practicante' : 'trabajador');

/**
 * Reingreso: vínculo laboral NUEVO con la misma persona. Se conserva la
 * ficha y su historial; el vínculo anterior queda archivado. Los datos
 * personales, previsionales y bancarios se editan después en la ficha.
 */
export default function ReingresoColaboradorModal({ open, colaborador, submitting, onGuardar, onCancel }) {
  const [form] = Form.useForm();
  const { horarios, fetchHorarios, loading: cargandoHorarios } = useHorarios();
  const horarioId = Form.useWatch('horario_id', form);
  const tipoContrato = Form.useWatch('tipo_contrato', form);
  const conPrueba = Form.useWatch('con_periodo_prueba', form);
  const fechaIngreso = Form.useWatch('fecha_ingreso', form);
  const esRotativo = horarios.find((h) => h.id === horarioId)?.tipo_turno === 'rotativo';
  const fechaCese = colaborador?.fecha_cese ? dayjs(colaborador.fecha_cese) : null;
  const nuevoEsRh = esLocacion(tipoContrato);
  const nuevoTipoTrabajador = tipoContrato ? tipoTrabajadorPara(tipoContrato) : null;
  const anteriorEsRh = colaborador?.tipo_contrato === 'locacion_servicios' || colaborador?.regimen_laboral === REGIMEN_LOCACION;
  // Los motores son distintos: al cambiar de planilla a RH (o al revés) se
  // fija el régimen y la forma de pago que corresponden.
  useEffect(() => {
    if (!open || !tipoContrato) return;
    if (nuevoEsRh) {
      form.setFieldsValue({ regimen_laboral: REGIMEN_LOCACION, categoria_trabajador: undefined });
    } else {
      if (form.getFieldValue('regimen_laboral') === REGIMEN_LOCACION) form.setFieldsValue({ regimen_laboral: undefined });
      form.setFieldsValue({ periodicidad_pago: 'mensual', modo_calculo_honorarios: 'mensual_con_faltas' });
    }
  }, [open, tipoContrato, nuevoEsRh, form]);

  useEffect(() => {
    if (!open || !colaborador) return;
    fetchHorarios(1, 50, '', 'activo');
    form.setFieldsValue({
      fecha_ingreso: dayjs(),
      motivo: '',
      sede_id: colaborador.sede?.id,
      area_id: colaborador.area?.id,
      horario_id: colaborador.horario?.id,
      dias_descanso_rotativo_por_semana: colaborador.dias_descanso_rotativo_por_semana ?? undefined,
      cargo: colaborador.cargo,
      tipo_contrato: colaborador.tipo_contrato,
      fecha_fin_contrato: null,
      regimen_laboral: colaborador.regimen_laboral,
      categoria_trabajador: colaborador.categoria_trabajador ?? undefined,
      es_trabajador_confianza: Boolean(colaborador.es_trabajador_confianza),
      salario: colaborador.remuneracion?.salario != null ? Number(colaborador.remuneracion.salario) : undefined,
      asignacion_familiar: colaborador.remuneracion?.asignacion_familiar != null ? Number(colaborador.remuneracion.asignacion_familiar) : 0,
      con_periodo_prueba: false,
      fecha_fin_prueba: null,
      periodicidad_pago: colaborador.remuneracion?.periodicidad_pago ?? 'mensual',
      modo_calculo_honorarios: colaborador.remuneracion?.modo_calculo_honorarios ?? 'mensual_con_faltas',
      tiene_suspension_renta_4ta: Boolean(colaborador.tiene_suspension_renta_4ta),
    });
  }, [open, colaborador, form, fetchHorarios]);

  const fecha = (valor) => (valor ? valor.format('YYYY-MM-DD') : null);

  const guardar = ({ con_periodo_prueba: conPeriodo, ...values }) => {
    const rh = esLocacion(values.tipo_contrato);
    return onGuardar({
      ...values,
      fecha_ingreso: fecha(values.fecha_ingreso),
      fecha_fin_contrato: fecha(values.fecha_fin_contrato),
      fecha_fin_prueba: conPeriodo ? fecha(values.fecha_fin_prueba) : null,
      horario_id: values.horario_id ?? null,
      regimen_laboral: rh ? REGIMEN_LOCACION : values.regimen_laboral ?? null,
      categoria_trabajador: tipoTrabajadorPara(values.tipo_contrato) === 'trabajador' ? values.categoria_trabajador : null,
      periodicidad_pago: rh ? values.periodicidad_pago : 'mensual',
      modo_calculo_honorarios: rh ? values.modo_calculo_honorarios : 'mensual_con_faltas',
      tiene_suspension_renta_4ta: rh ? Boolean(values.tiene_suspension_renta_4ta) : undefined,
    });
  };

  return (
    <Modal title="Registrar reingreso" open={open} onCancel={onCancel} onOk={() => form.submit()} okText="Registrar reingreso" confirmLoading={submitting} width={720} centered destroyOnHidden>
      <Alert
        className="mb-4"
        type="info"
        showIcon
        message="El reingreso es un vínculo laboral nuevo."
        description={`Se conserva la ficha y su historial; el vínculo anterior${fechaCese ? ` (cesado el ${fechaCese.format('DD/MM/YYYY')})` : ''} queda archivado. Para registrarlo, el ciclo del mes del cese debe estar cerrado y, si estaba en planilla, su liquidación aprobada o pagada (no aplica a recibos por honorarios). Los datos personales, previsionales y bancarios se revisan después en la ficha.`}
      />
      <Form form={form} layout="vertical" onFinish={guardar} requiredMark="optional">
        <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-2">
          <Form.Item label="Fecha de reingreso" name="fecha_ingreso" rules={[{ required: true, message: 'Selecciona la fecha de reingreso' }]}>
            <DatePicker className="w-full" format="DD/MM/YYYY" minDate={fechaCese ? fechaCese.add(1, 'day') : undefined} />
          </Form.Item>
          <Form.Item label="Cargo" name="cargo" rules={[{ required: true, message: 'Ingresa el cargo' }]}>
            <Input maxLength={255} />
          </Form.Item>
          <Form.Item label="Sede" name="sede_id" rules={[{ required: true, message: 'Selecciona la sede' }]}>
            <SedeSelect key={colaborador?.empresa?.id} empresaId={colaborador?.empresa?.id} />
          </Form.Item>
          <Form.Item label="Área" name="area_id" rules={[{ required: true, message: 'Selecciona el área' }]}>
            <AreaSelect key={colaborador?.empresa?.id} empresaId={colaborador?.empresa?.id} />
          </Form.Item>
          <Form.Item label="Tipo de contrato" name="tipo_contrato" rules={[{ required: true, message: 'Selecciona el tipo de contrato' }]}>
            <Select options={TIPO_CONTRATO_OPTIONS} />
          </Form.Item>
          <Form.Item
            label="Fin de contrato"
            name="fecha_fin_contrato"
            extra={tipoContrato === 'plazo_fijo' ? 'Puedes completarlo después en la ficha.' : undefined}
          >
            <DatePicker className="w-full" format="DD/MM/YYYY" minDate={fechaIngreso ?? undefined} />
          </Form.Item>
          <Form.Item label="Régimen laboral" name="regimen_laboral" extra={nuevoEsRh ? 'Fijado por el contrato de locación de servicios.' : undefined}>
            <Select options={nuevoEsRh ? REGIMEN_OPTIONS : REGIMEN_PLANILLA_OPTIONS} disabled={nuevoEsRh} allowClear />
          </Form.Item>
          {nuevoTipoTrabajador === 'trabajador' ? (
            <Form.Item label="Categoría (Empleado / Obrero)" name="categoria_trabajador" rules={[{ required: true, message: 'Indica si es Empleado u Obrero' }]}>
              <Select options={CATEGORIA_TRABAJADOR_OPTIONS} />
            </Form.Item>
          ) : <div className="hidden sm:block" />}
          {nuevoEsRh && (
            <>
              <Form.Item label="Periodicidad de pago" name="periodicidad_pago" rules={[{ required: true, message: 'Selecciona la periodicidad' }]}>
                <Select options={PERIODICIDAD_OPTIONS} />
              </Form.Item>
              <Form.Item label="Cálculo del honorario" name="modo_calculo_honorarios" rules={[{ required: true, message: 'Selecciona el modo de cálculo' }]}>
                <Select options={MODO_CALCULO_HONORARIOS_OPTIONS} />
              </Form.Item>
            </>
          )}
          <Form.Item label="Horario" name="horario_id">
            <Select loading={cargandoHorarios} allowClear placeholder="Selecciona un horario" options={horarios.map((h) => ({ value: h.id, label: h.nombre }))} />
          </Form.Item>
          {esRotativo ? (
            <Form.Item label="Días de descanso por semana" name="dias_descanso_rotativo_por_semana" rules={[{ required: true, message: 'Indica los días de descanso' }]}>
              <InputNumber className="w-full" min={1} max={6} />
            </Form.Item>
          ) : <div className="hidden sm:block" />}
          <Form.Item label="Salario" name="salario" rules={[{ required: true, message: 'Ingresa el salario' }]}>
            <InputNumber className="w-full" min={0} precision={2} prefix="S/" />
          </Form.Item>
          <Form.Item label="Asignación familiar" name="asignacion_familiar">
            <InputNumber className="w-full" min={0} precision={2} prefix="S/" />
          </Form.Item>
        </div>
        {nuevoEsRh && (
          <Form.Item name="tiene_suspension_renta_4ta" valuePropName="checked" className="mb-2">
            <Checkbox>Tiene suspensión de retenciones de 4ta categoría</Checkbox>
          </Form.Item>
        )}
        {tipoContrato && nuevoEsRh !== anteriorEsRh && (
          <Alert
            className="mb-3"
            type="warning"
            showIcon
            message={nuevoEsRh ? 'Pasa de planilla a Recibos por Honorarios' : 'Pasa de Recibos por Honorarios a planilla'}
            description={nuevoEsRh
              ? 'Quedará como locador: sin ONP/AFP ni EsSalud, con retención de 4ta según su suspensión. Si cumplirá las mismas funciones que en planilla, valida con el área legal el riesgo de desnaturalización.'
              : 'Quedará como trabajador en planilla con pago mensual. Revisa en la ficha su sistema previsional (ONP/AFP) antes de calcular la planilla.'}
          />
        )}
        <Form.Item name="es_trabajador_confianza" valuePropName="checked" className="mb-2">
          <Checkbox>Trabajador de confianza (sin horario obligatorio)</Checkbox>
        </Form.Item>
        <Form.Item name="con_periodo_prueba" valuePropName="checked" className="mb-2">
          <Checkbox>Registrar periodo de prueba</Checkbox>
        </Form.Item>
        {conPrueba && (
          <Form.Item label="Fin del periodo de prueba" name="fecha_fin_prueba" rules={[{ required: true, message: 'Selecciona el fin del periodo de prueba' }]}>
            <DatePicker className="w-full" format="DD/MM/YYYY" minDate={fechaIngreso ?? undefined} />
          </Form.Item>
        )}
        <Form.Item label="Motivo del reingreso" name="motivo" rules={[{ required: true, min: 5, message: 'Describe el motivo (mínimo 5 caracteres)' }]}>
          <Input.TextArea rows={3} maxLength={1000} showCount />
        </Form.Item>
      </Form>
    </Modal>
  );
}
