import { CameraOutlined, CheckOutlined, IdcardOutlined, RightOutlined, WarningFilled } from '@ant-design/icons';
import { Alert, App, Avatar, Button, Checkbox, ConfigProvider, DatePicker, Form, Input, InputNumber, Modal, Select, Space, Upload } from 'antd';
import dayjs from 'dayjs';
import { useEffect, useRef, useState } from 'react';
import TelefonoInput from '../../../components/TelefonoInput';
import AreaSelect from '../../configuracion/components/AreaSelect';
import SedeSelect from '../../configuracion/components/SedeSelect';
import { REGIMEN_OPTIONS } from '../../configuracion/constants/regimenLaboral';
import { useAfps } from '../../configuracion/hooks/useAfps';
import HorarioFormModal from '../../asistencia/components/HorarioFormModal';
import { useHorarios } from '../../asistencia/hooks/useHorarios';
import CalendarioInicialColaborador, { siguienteTipoCiclo } from './CalendarioInicialColaborador';
import { useColaboradores } from '../hooks/useColaboradores';
import {
  BANCO_OPTIONS,
  CATEGORIA_TRABAJADOR_OPTIONS,
  MODO_CALCULO_HONORARIOS_OPTIONS,
  MODALIDAD_TRABAJO_OPTIONS,
  MONEDA_OPTIONS,
  PERIODICIDAD_OPTIONS,
  TIPO_CONTRATO_OPTIONS,
  TIPO_CUENTA_OPTIONS,
  TIPO_DOCUMENTO_OPTIONS,
  TIPO_DOCUMENTO_OPTIONS_LOCADOR,
} from '../constants/opciones';

/**
 * Alta de colaborador en 5 pasos (Figma «Personas · Nuevo colaborador»:
 * 22:388 paso 1 con errores, 22:587 paso 3, 57:3670 cancelar con datos).
 * Reemplaza al modal de 2 pasos con los mismos campos, reglas y payload
 * (POST /colaboradores + configuración previsional en un segundo paso, que
 * hace el padre en `onSubmit`).
 *
 * Reglas de la vista: cada campo se valida al salir de él; «Siguiente» se
 * habilita cuando el paso no tiene errores; el resumen de errores dice qué
 * corregir y lleva al primero. No hay «Guardar borrador»: el backend no
 * guarda altas a medias y dejar DNI, celular o cuentas en el navegador no es
 * aceptable (Ley 29733).
 */

const CREAR_HORARIO = '__crear_horario__';

// «confianza» es solo visual: se guarda como tipo_trabajador='trabajador' +
// es_trabajador_confianza=true (ver el selector del paso 2).
const TIPO_TRABAJADOR_SELECTOR_OPTIONS = [
  { value: 'trabajador', label: 'Trabajador' },
  { value: 'confianza', label: 'Trabajador de confianza' },
  { value: 'practicante', label: 'Practicante' },
  { value: 'locador', label: 'Locador' },
];

const PASOS = [
  { n: 1, titulo: 'Identidad y contacto', detalle: 'DNI, nombres, celular, correo' },
  { n: 2, titulo: 'Puesto y contrato', detalle: 'Sede, área, cargo, tipo de contrato' },
  { n: 3, titulo: 'Remuneración', detalle: 'Sueldo, pensión, cuenta de pago' },
  { n: 4, titulo: 'Asistencia', detalle: 'Turno, fecha de ingreso, controles' },
  { n: 5, titulo: 'Revisión', detalle: 'Confirma y crea' },
];

const CAMPOS_POR_PASO = {
  1: [
    'tipo_documento', 'numero_documento', 'pais_residencia', 'nombres', 'apellido_paterno', 'apellido_materno',
    'fecha_nacimiento', 'celular_colaborador', 'email', 'celular_referencia', 'ciudad_residencia', 'distrito_residencia', 'direccion',
  ],
  2: [
    'sede_id', 'area_id', 'cargo', 'tipo_contrato', 'regimen_laboral', 'tipo_trabajador', 'es_trabajador_confianza',
    'categoria_trabajador', 'fecha_fin_contrato', 'periodicidad_pago', 'modo_calculo_honorarios',
  ],
  3: [
    'moneda_salario', 'salario', 'asignacion_familiar', 'cts_cuenta', 'sistema_previsional', 'afp_id', 'tipo_comision', 'cuspp',
    'tiene_suspension_renta_4ta', 'banco', 'numero_cuenta', 'tipo_cuenta', 'moneda_cuenta', 'cci',
  ],
  4: [
    'fecha_ingreso', 'horario_id', 'modalidad_trabajo', 'tolerancia_particular_minutos', 'dias_descanso_rotativo_por_semana',
    'contabilizar_tardanzas', 'contabilizar_faltas', 'contabilizar_horas_extra',
  ],
  5: [],
};

const ETIQUETAS = {
  tipo_documento: 'Tipo de documento', numero_documento: 'Número de documento', pais_residencia: 'País',
  nombres: 'Nombres', apellido_paterno: 'Apellido paterno', apellido_materno: 'Apellido materno',
  fecha_nacimiento: 'Fecha de nacimiento', celular_colaborador: 'Celular', email: 'Correo',
  celular_referencia: 'Celular de emergencia', sede_id: 'Sede', area_id: 'Área', cargo: 'Cargo',
  tipo_contrato: 'Tipo de contrato', tipo_trabajador: 'Tipo de trabajador', categoria_trabajador: 'Categoría laboral',
  fecha_fin_contrato: 'Fin de contrato', periodicidad_pago: 'Periodicidad de pago', salario: 'Sueldo',
  moneda_salario: 'Moneda', afp_id: 'AFP', tipo_comision: 'Tipo de comisión', cuspp: 'CUSPP', cci: 'CCI',
  fecha_ingreso: 'Fecha de ingreso', horario_id: 'Horario', modalidad_trabajo: 'Modalidad de trabajo',
  dias_descanso_rotativo_por_semana: 'Días de descanso por semana',
};

const SOLO_LETRAS = /^[A-Za-zÁÉÍÓÚÜÑáéíóúüñ' -]+$/;

function numeroDeTelefono(valor) {
  const [codigo = '', ...resto] = (valor ?? '').split(' ');
  return { codigo, numero: resto.join(' ').replace(/\s/g, '') };
}

/** Celular: obligatorio o no; con código +51, 9 dígitos que empiecen con 9. */
function reglaCelular(obligatorio) {
  return {
    validator: (_, valor) => {
      const { codigo, numero } = numeroDeTelefono(valor);
      if (!numero) {
        return obligatorio ? Promise.reject(new Error('Ingresa el celular.')) : Promise.resolve();
      }
      if (codigo === '+51' && !/^9\d{8}$/.test(numero)) {
        return Promise.reject(new Error('Ingresa 9 dígitos que empiecen con 9. Ej. 987 654 321'));
      }
      return /^\d{6,15}$/.test(numero) ? Promise.resolve() : Promise.reject(new Error('Usa solo dígitos.'));
    },
  };
}

const reglaNombre = (obligatorio, campo) => [
  { required: obligatorio, message: `Ingresa ${campo}.` },
  { pattern: SOLO_LETRAS, message: 'Usa solo letras, espacios, tildes o guiones.' },
];

const TEMA_ASISTENTE = {
  token: {
    fontFamily: "'Manrope', system-ui, 'Segoe UI', Roboto, sans-serif",
    colorBorder: '#d1d5db',
    colorError: '#dc2626',
    borderRadius: 6,
    controlHeight: 40,
  },
  components: {
    Form: { itemMarginBottom: 12, verticalLabelPadding: '0 0 6px', labelFontSize: 12 },
  },
};

function Seccion({ children }) {
  return <p className="mt-1 mb-3 text-xs leading-4 font-medium tracking-[0.72px] text-gray-700 uppercase">{children}</p>;
}

function Etiqueta({ children }) {
  return <span className="text-xs leading-4 font-medium text-gray-900">{children}</span>;
}

function HorarioSelect({ value, onChange, horarios, disabled, puedeCrear, onCrearNuevo }) {
  return (
    <Select
      placeholder={horarios.length ? 'Selecciona un horario' : 'No hay horarios disponibles'}
      value={value}
      onChange={(v) => (v === CREAR_HORARIO ? onCrearNuevo() : onChange(v))}
      disabled={disabled}
      options={[
        ...horarios.map((h) => ({ value: h.id, label: h.nombre })),
        ...(puedeCrear ? [{ value: CREAR_HORARIO, label: '+ Crear nuevo horario' }] : []),
      ]}
    />
  );
}

function PanelPasos({ paso, completados, resumenes, onIr }) {
  return (
    <nav aria-label="Pasos del alta" className="flex w-full flex-col gap-1 rounded-lg border border-gray-300 bg-white p-3 lg:w-[260px] lg:shrink-0 lg:self-start">
      {PASOS.map((p) => {
        const actual = p.n === paso;
        const completo = completados.includes(p.n) && !actual;
        const accesible = completo || p.n <= Math.max(...completados, 0) + 1;
        return (
          <button
            key={p.n}
            type="button"
            disabled={!accesible || actual}
            onClick={() => onIr(p.n)}
            aria-current={actual ? 'step' : undefined}
            className={`flex w-full items-start gap-3 rounded-md p-2.5 text-left ${actual ? 'bg-agento-brand-subtle' : ''} ${accesible && !actual ? 'cursor-pointer hover:bg-gray-50' : 'cursor-default'}`}
          >
            <span
              className={`flex h-[26px] w-[26px] shrink-0 items-center justify-center rounded-full text-xs leading-4 font-medium ${
                completo ? 'bg-green-600 text-white' : actual ? 'bg-agento-blue text-white' : 'border border-gray-300 bg-gray-50 text-gray-700'
              }`}
            >
              {completo ? <CheckOutlined /> : p.n}
            </span>
            <span className="flex min-w-0 flex-1 flex-col gap-0.5 font-medium">
              <span className={`text-sm leading-5 ${completo || actual ? 'text-gray-900' : 'text-gray-700'}`}>{p.titulo}</span>
              <span className={`text-xs leading-4 ${completo ? 'text-green-600' : 'text-gray-700'}`}>
                {completo ? `Completo${resumenes[p.n] ? ` · ${resumenes[p.n]}` : ''}` : p.detalle}
              </span>
            </span>
          </button>
        );
      })}
    </nav>
  );
}

function Fila({ etiqueta, valor }) {
  return (
    <div className="flex flex-col gap-0.5">
      <span className="text-xs leading-4 font-medium text-gray-700">{etiqueta}</span>
      <span className="text-sm leading-5 text-gray-900">{valor || '—'}</span>
    </div>
  );
}

export default function NuevoColaboradorAsistente({ user, onSubmit, onCancel, submitting }) {
  const [form] = Form.useForm();
  const { message } = App.useApp();
  const { horarios, fetchHorarios, crearHorario } = useHorarios();
  const { afps, fetchAfps } = useAfps();
  const { fetchCalendarioDefecto } = useColaboradores();
  const [horarioModalOpen, setHorarioModalOpen] = useState(false);
  const [creandoHorario, setCreandoHorario] = useState(false);
  const [paso, setPaso] = useState(1);
  const [completados, setCompletados] = useState([]);
  const [erroresPaso, setErroresPaso] = useState([]);
  const [tocado, setTocado] = useState(false);
  const [confirmarSalida, setConfirmarSalida] = useState(false);
  const [calendarioDias, setCalendarioDias] = useState([]);
  const [calendarioDiasOriginal, setCalendarioDiasOriginal] = useState([]);
  const [cargandoCalendario, setCargandoCalendario] = useState(false);
  const [fotoPerfil, setFotoPerfil] = useState(null);
  const [fotoPreview, setFotoPreview] = useState(null);
  const tarjetaRef = useRef(null);

  const empresaId = user?.empresa?.id;
  const puedeCrearArea = user?.permisos?.includes('areas.crear');
  const puedeCrearSede = user?.permisos?.includes('sedes.crear');
  const puedeCrearHorario = user?.permisos?.includes('horarios.crear');
  const puedeGestionarNomina = user?.role === 'administrador' || user?.permisos?.includes('nominas.gestionar_ciclos');

  const tipoContrato = Form.useWatch('tipo_contrato', form);
  const tipoTrabajador = Form.useWatch('tipo_trabajador', form);
  const esConfianza = Form.useWatch('es_trabajador_confianza', form);
  const regimenLaboral = Form.useWatch('regimen_laboral', form);
  const sistemaPrevisionalActivo = Form.useWatch('sistema_previsional', form);
  const modoCalculo = Form.useWatch('modo_calculo_honorarios', form);
  const horarioIdActivo = Form.useWatch('horario_id', form);
  const tipoDocumento = Form.useWatch('tipo_documento', form);

  const periodicidadOptions = tipoContrato === 'locacion_servicios'
    ? PERIODICIDAD_OPTIONS
    : PERIODICIDAD_OPTIONS.filter((o) => o.value === 'mensual');
  const horarioSeleccionado = horarios.find((h) => h.id === horarioIdActivo);
  const esHorarioRotativo = horarioSeleccionado?.tipo_turno === 'rotativo';
  const selectorTipoTrabajador = tipoTrabajador === 'trabajador' && esConfianza ? 'confianza' : tipoTrabajador;
  const esHonorarios = regimenLaboral === 'Locacion de Servicios';
  const esPorHora = esHonorarios && modoCalculo === 'por_hora';
  const modoCalculoOptions = MODO_CALCULO_HONORARIOS_OPTIONS.filter(
    (o) => o.value !== 'por_hora' || user?.empresa?.pago_por_clases_habilitado,
  );
  const esAfp = !esHonorarios && sistemaPrevisionalActivo && sistemaPrevisionalActivo !== 'onp';

  useEffect(() => {
    form.setFieldsValue({
      tipo_documento: 'dni',
      pais_residencia: 'Perú',
      contabilizar_tardanzas: true,
      contabilizar_faltas: true,
      contabilizar_horas_extra: true,
      moneda_salario: 'PEN',
      moneda_cuenta: 'PEN',
      periodicidad_pago: 'mensual',
      modo_calculo_honorarios: 'mensual_con_faltas',
      fecha_ingreso: dayjs(),
    });
    fetchHorarios(1, 100, '', 'activo');
    fetchAfps();
  }, [form, fetchHorarios, fetchAfps]);

  useEffect(() => () => { if (fotoPreview) URL.revokeObjectURL(fotoPreview); }, [fotoPreview]);

  const erroresDe = (n) => form.getFieldsError(CAMPOS_POR_PASO[n]).filter((f) => f.errors.length > 0);

  const handleFieldsChange = () => {
    setTocado(true);
    setErroresPaso(erroresDe(paso));
  };

  const irAlPaso = (n) => {
    setPaso(n);
    setErroresPaso(erroresDe(n));
    tarjetaRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' });
  };

  const validarPaso = async (n) => {
    try {
      await form.validateFields(CAMPOS_POR_PASO[n]);
      setErroresPaso([]);
      return true;
    } catch (error) {
      setErroresPaso(error.errorFields ?? []);
      return false;
    }
  };

  const prepararCalendario = async () => {
    const valores = form.getFieldsValue(true);
    // Sin horario (confianza o cobro por hora) o con horario rotativo no hay
    // calendario inicial: las fechas de un rotativo se planifican después.
    if (!valores.horario_id || esHorarioRotativo) {
      setCalendarioDias([]);
      setCalendarioDiasOriginal([]);
      return true;
    }
    setCargandoCalendario(true);
    try {
      const dias = await fetchCalendarioDefecto(valores.horario_id, valores.fecha_ingreso.format('YYYY-MM-DD'));
      setCalendarioDias(dias);
      setCalendarioDiasOriginal(dias);
      return true;
    } catch {
      message.error('No se pudo cargar el calendario inicial');
      return false;
    } finally {
      setCargandoCalendario(false);
    }
  };

  const handleSiguiente = async () => {
    if (!(await validarPaso(paso))) return;
    if (paso === 4 && !(await prepararCalendario())) return;
    setCompletados((prev) => (prev.includes(paso) ? prev : [...prev, paso]));
    irAlPaso(paso + 1);
  };

  const handleSeleccionarFoto = (archivo) => {
    setFotoPreview(URL.createObjectURL(archivo));
    setFotoPerfil(archivo);
    setTocado(true);
    return false;
  };

  const handleCrearHorario = async (values) => {
    setCreandoHorario(true);
    try {
      const nuevoHorario = await crearHorario(values);
      await fetchHorarios(1, 100, '', 'activo');
      form.setFieldValue('horario_id', nuevoHorario.id);
      setHorarioModalOpen(false);
      message.success('Horario creado correctamente');
    } catch {
      message.error('No se pudo crear el horario');
    } finally {
      setCreandoHorario(false);
    }
  };

  const handleCambiarDia = (fecha) => setCalendarioDias((prev) => prev.map((dia) => (
    dia.fecha === fecha && dia.editable && dia.tipo !== 'feriado' ? { ...dia, tipo: siguienteTipoCiclo(dia.tipo) } : dia
  )));
  const handleBulkSet = (tipo) => setCalendarioDias((prev) => prev.map((dia) => (
    dia.editable && dia.tipo !== 'feriado' ? { ...dia, tipo } : dia
  )));

  const handleRegistrar = async () => {
    let valores;
    try {
      valores = await form.validateFields();
    } catch (error) {
      const primero = error.errorFields?.[0]?.name?.[0];
      const pasoDelError = Number(Object.entries(CAMPOS_POR_PASO).find(([, campos]) => campos.includes(primero))?.[0] ?? 1);
      irAlPaso(pasoDelError);
      setErroresPaso(error.errorFields ?? []);
      return;
    }

    const calendario = calendarioDias
      .filter((dia) => dia.editable || dia.tipo === 'feriado')
      .map((dia) => ({ fecha: dia.fecha, tipo: dia.tipo }));

    // AFP, comisión, CUSPP y suspensión de 4ta van en un segundo paso, con el
    // id del colaborador ya creado (StoreColaboradorRequest no los acepta).
    const { afp_id, tipo_comision, cuspp, tiene_suspension_renta_4ta, ...datosCreacion } = valores;
    const previsional = puedeGestionarNomina && (valores.sistema_previsional || valores.tiene_suspension_renta_4ta)
      ? {
          regimen_laboral: valores.regimen_laboral, sistema_previsional: valores.sistema_previsional, afp_id, tipo_comision, cuspp, tiene_suspension_renta_4ta,
          condicion_vigencia_desde: valores.fecha_ingreso.format('YYYY-MM-DD'),
        }
      : null;

    onSubmit(
      {
        ...datosCreacion,
        fecha_nacimiento: valores.fecha_nacimiento ? valores.fecha_nacimiento.format('YYYY-MM-DD') : null,
        fecha_ingreso: valores.fecha_ingreso.format('YYYY-MM-DD'),
        fecha_fin_contrato: valores.fecha_fin_contrato ? valores.fecha_fin_contrato.format('YYYY-MM-DD') : null,
        calendario,
      },
      fotoPerfil,
      previsional,
    );
  };

  const handleCancelar = () => (tocado ? setConfirmarSalida(true) : onCancel());

  const v = Form.useWatch((valores) => valores, { form, preserve: true }) ?? {};
  const etiquetaDe = (opciones, valor) => opciones.find((o) => o.value === valor)?.label ?? valor;
  const resumenes = {
    1: v.numero_documento ? `${etiquetaDe(TIPO_DOCUMENTO_OPTIONS_LOCADOR, v.tipo_documento)} ${v.numero_documento}` : '',
    2: [v.cargo, etiquetaDe(TIPO_CONTRATO_OPTIONS, v.tipo_contrato)].filter(Boolean).join(', '),
    3: v.salario != null ? `${v.moneda_salario ?? ''} ${Number(v.salario).toFixed(2)}` : '',
    4: horarioSeleccionado?.nombre ?? (v.fecha_ingreso ? `Ingreso ${v.fecha_ingreso.format('DD/MM/YYYY')}` : ''),
  };

  const nombresConError = erroresPaso.map((e) => ETIQUETAS[e.name[0]] ?? e.name[0]);
  const listaErrores = nombresConError.length > 1
    ? `${nombresConError.slice(0, -1).join(', ')} y ${nombresConError.at(-1)}`
    : nombresConError[0];
  const empresaNombre = user?.empresa?.nombre_comercial ?? '';
  const pasosHechos = completados.length;

  const visible = (n) => ({ display: paso === n ? 'block' : 'none' });

  return (
    <ConfigProvider theme={TEMA_ASISTENTE}>
      <div className="flex flex-col gap-5 font-manrope">
        <div className="flex flex-wrap items-end gap-3">
          <div className="flex min-w-0 flex-1 flex-col gap-1">
            <p className="text-xs leading-4 font-medium text-gray-700">
              <button type="button" onClick={handleCancelar} className="cursor-pointer hover:underline">Personas</button>
              {' '}<RightOutlined className="text-[10px]" /> Nuevo colaborador
            </p>
            <h1 className="truncate text-[22px] leading-[30px] font-bold text-gray-900 sm:text-[26px] sm:leading-[34px]">
              Nuevo colaborador{empresaNombre ? ` · ${empresaNombre}` : ''}
            </h1>
          </div>
          <Button onClick={handleCancelar} className="!h-[38px] !px-4 !font-medium">Cancelar</Button>
        </div>

        <div className="flex flex-col gap-5 lg:flex-row">
          <PanelPasos paso={paso} completados={completados} resumenes={resumenes} onIr={irAlPaso} />

          <section ref={tarjetaRef} className="flex min-w-0 flex-1 scroll-mt-4 flex-col rounded-lg border border-gray-300 bg-white px-5 py-6 sm:px-7">
            <div className="mb-4 flex flex-col gap-1">
              <h2 className="text-lg leading-[26px] font-bold text-gray-900">{paso}. {PASOS[paso - 1].titulo}</h2>
              <p className="text-[13px] leading-[18px] text-gray-700">
                {paso === 3
                  ? 'El sueldo debe ser mayor a cero. Revisa que no sea menor a la remuneración mínima vigente para jornada completa.'
                  : paso === 5
                    ? 'Revisa los datos antes de crear al colaborador.'
                    : 'Los campos con * son obligatorios. Validamos cada campo al salir de él.'}
              </p>
            </div>

            {erroresPaso.length > 0 && (
              <div role="alert" className="mb-4 flex flex-wrap items-center gap-3 rounded-md border border-red-600 bg-agento-danger-bg px-4 py-3 text-sm leading-5 font-medium text-red-600">
                <p className="min-w-0 flex-1">
                  Corrige {erroresPaso.length} campo{erroresPaso.length === 1 ? '' : 's'} para continuar: {listaErrores}.
                </p>
                <button
                  type="button"
                  className="cursor-pointer whitespace-nowrap hover:underline"
                  onClick={() => form.scrollToField(erroresPaso[0].name, { behavior: 'smooth', block: 'center', focus: true })}
                >
                  Ir al primero ↓
                </button>
              </div>
            )}

            <Form
              form={form}
              layout="vertical"
              requiredMark={(label, { required }) => (
                <>{label}{required && <span className="ml-0.5 text-red-600">*</span>}</>
              )}
              validateTrigger={['onBlur', 'onChange']}
              onFieldsChange={handleFieldsChange}
              scrollToFirstError={false}
            >
              {/* Paso 1 · Identidad y contacto */}
              <div style={visible(1)}>
                <div className="mb-4 flex items-center gap-3">
                  <Avatar size={56} src={fotoPreview} icon={<IdcardOutlined />} />
                  <Upload accept="image/jpeg,image/png,image/webp" showUploadList={false} beforeUpload={handleSeleccionarFoto}>
                    <Button icon={<CameraOutlined />}>{fotoPreview ? 'Cambiar foto' : 'Foto de perfil (opcional)'}</Button>
                  </Upload>
                </div>
                <Seccion>Documento</Seccion>
                <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-3">
                  <Form.Item label={<Etiqueta>Tipo de documento</Etiqueta>} name="tipo_documento" rules={[{ required: true, message: 'Elige el tipo de documento.' }]}>
                    <Select options={tipoTrabajador === 'locador' ? TIPO_DOCUMENTO_OPTIONS_LOCADOR : TIPO_DOCUMENTO_OPTIONS} />
                  </Form.Item>
                  <Form.Item
                    label={<Etiqueta>Número de documento</Etiqueta>}
                    name="numero_documento"
                    rules={[
                      { required: true, message: 'Ingresa el número de documento.' },
                      tipoDocumento === 'dni'
                        ? { pattern: /^\d{8}$/, message: 'El DNI tiene 8 dígitos.' }
                        : tipoDocumento === 'ruc'
                          ? { pattern: /^\d{11}$/, message: 'El RUC tiene 11 dígitos.' }
                          : { pattern: /^[A-Za-z0-9]{6,15}$/, message: 'Usa de 6 a 15 letras o dígitos.' },
                    ]}
                  >
                    <Input placeholder="12345678" inputMode={tipoDocumento === 'dni' || tipoDocumento === 'ruc' ? 'numeric' : undefined} autoFocus />
                  </Form.Item>
                  <Form.Item label={<Etiqueta>País de residencia</Etiqueta>} name="pais_residencia">
                    <Input />
                  </Form.Item>
                </div>
                <Seccion>Datos personales</Seccion>
                <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-3">
                  <Form.Item label={<Etiqueta>Nombres</Etiqueta>} name="nombres" rules={reglaNombre(true, 'los nombres')}>
                    <Input placeholder="Ej: Juan Carlos" />
                  </Form.Item>
                  <Form.Item label={<Etiqueta>Apellido paterno</Etiqueta>} name="apellido_paterno" rules={reglaNombre(true, 'el apellido paterno')}>
                    <Input placeholder="Ej: Pérez" />
                  </Form.Item>
                  <Form.Item label={<Etiqueta>Apellido materno</Etiqueta>} name="apellido_materno" rules={reglaNombre(false, 'el apellido materno')}>
                    <Input placeholder="Ej: Ramírez" />
                  </Form.Item>
                </div>
                <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-2">
                  <Form.Item
                    label={<Etiqueta>Fecha de nacimiento</Etiqueta>}
                    name="fecha_nacimiento"
                    extra="Debe ser mayor de 18 años (salvo practicantes)."
                    rules={[{
                      validator: (_, fecha) => (
                        !fecha || tipoTrabajador === 'practicante' || dayjs().diff(fecha, 'year') >= 18
                          ? Promise.resolve()
                          : Promise.reject(new Error('Debe ser mayor de 18 años.'))
                      ),
                    }]}
                  >
                    <DatePicker className="w-full" format="DD/MM/YYYY" disabledDate={(d) => d.isAfter(dayjs())} />
                  </Form.Item>
                </div>
                <Seccion>Contacto</Seccion>
                <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-3">
                  <Form.Item label={<Etiqueta>Celular</Etiqueta>} name="celular_colaborador" required rules={[reglaCelular(true)]}>
                    <TelefonoInput placeholder="987654321" />
                  </Form.Item>
                  <Form.Item label={<Etiqueta>Correo</Etiqueta>} name="email" rules={[{ type: 'email', message: 'Revisa el formato: nombre@dominio.com' }]}>
                    <Input placeholder="nombre@dominio.com" inputMode="email" />
                  </Form.Item>
                  <Form.Item
                    label={<Etiqueta>Celular de emergencia</Etiqueta>}
                    name="celular_referencia"
                    required
                    rules={[reglaCelular(true)]}
                  >
                    <TelefonoInput placeholder="987654321" />
                  </Form.Item>
                </div>
                <Seccion>Residencia</Seccion>
                <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-3">
                  <Form.Item label={<Etiqueta>Ciudad</Etiqueta>} name="ciudad_residencia"><Input placeholder="Ej: Lima" /></Form.Item>
                  <Form.Item label={<Etiqueta>Distrito</Etiqueta>} name="distrito_residencia"><Input placeholder="Ej: Miraflores" /></Form.Item>
                  <Form.Item label={<Etiqueta>Dirección</Etiqueta>} name="direccion"><Input placeholder="Av. / Calle, número" /></Form.Item>
                </div>
              </div>

              {/* Paso 2 · Puesto y contrato */}
              <div style={visible(2)}>
                <Seccion>Puesto</Seccion>
                <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-3">
                  <Form.Item label={<Etiqueta>Sede</Etiqueta>} name="sede_id" rules={[{ required: true, message: 'Elige la sede.' }]}>
                    <SedeSelect key={empresaId} empresaId={empresaId} puedeCrear={puedeCrearSede} />
                  </Form.Item>
                  <Form.Item label={<Etiqueta>Área</Etiqueta>} name="area_id" rules={[{ required: true, message: 'Elige el área.' }]}>
                    <AreaSelect key={empresaId} empresaId={empresaId} puedeCrear={puedeCrearArea} />
                  </Form.Item>
                  <Form.Item label={<Etiqueta>Cargo</Etiqueta>} name="cargo" rules={[{ required: true, message: 'Ingresa el cargo.' }]}>
                    <Input placeholder="Ej: Analista" />
                  </Form.Item>
                </div>
                <Seccion>Contrato</Seccion>
                <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-3">
                  <Form.Item label={<Etiqueta>Tipo de contrato</Etiqueta>} name="tipo_contrato" rules={[{ required: true, message: 'Elige el tipo de contrato.' }]}>
                    <Select
                      options={TIPO_CONTRATO_OPTIONS}
                      placeholder="Selecciona"
                      onChange={(valor) => {
                        if (valor !== 'locacion_servicios') form.setFieldValue('periodicidad_pago', 'mensual');
                      }}
                    />
                  </Form.Item>
                  <Form.Item label={<Etiqueta>Régimen laboral</Etiqueta>} name="regimen_laboral">
                    <Select allowClear placeholder="Sin especificar" options={REGIMEN_OPTIONS} />
                  </Form.Item>
                  {/* Selector virtual: «confianza» combina dos campos reales (ocultos abajo). */}
                  <Form.Item label={<Etiqueta>Tipo de trabajador</Etiqueta>} required>
                    <Select
                      value={selectorTipoTrabajador}
                      placeholder="Selecciona"
                      options={TIPO_TRABAJADOR_SELECTOR_OPTIONS}
                      onChange={(valor) => {
                        const tipoReal = valor === 'confianza' ? 'trabajador' : valor;
                        form.setFieldsValue({ tipo_trabajador: tipoReal, es_trabajador_confianza: valor === 'confianza' });
                        if (tipoReal !== 'trabajador') form.setFieldValue('categoria_trabajador', undefined);
                        form.validateFields(['tipo_trabajador']).catch(() => {});
                      }}
                    />
                  </Form.Item>
                  <Form.Item name="tipo_trabajador" hidden rules={[{ required: true, message: 'Elige el tipo de trabajador.' }]}>
                    <input type="hidden" />
                  </Form.Item>
                  <Form.Item name="es_trabajador_confianza" hidden>
                    <input type="hidden" />
                  </Form.Item>
                  {selectorTipoTrabajador === 'confianza' && (
                    <Alert
                      type="info"
                      showIcon
                      className="mb-3 sm:col-span-3"
                      message="No se le descuenta por faltas ni tardanzas ni se le pagan horas extra: cobra su sueldo básico completo. AFP/ONP, EsSalud y renta de 5ta se calculan normal."
                    />
                  )}
                  {tipoTrabajador === 'trabajador' && (
                    <Form.Item
                      label={<Etiqueta>Categoría laboral</Etiqueta>}
                      name="categoria_trabajador"
                      rules={[{ required: true, message: 'Indica si es Empleado u Obrero.' }]}
                      extra="SUNAT (Tabla 8) distingue Empleado de Obrero."
                    >
                      <Select options={CATEGORIA_TRABAJADOR_OPTIONS} placeholder="Selecciona" />
                    </Form.Item>
                  )}
                  <Form.Item
                    label={<Etiqueta>Fin de contrato</Etiqueta>}
                    name="fecha_fin_contrato"
                    rules={[{ required: tipoContrato === 'plazo_fijo', message: 'Obligatorio en contratos a plazo fijo.' }]}
                  >
                    <DatePicker className="w-full" format="DD/MM/YYYY" placeholder={tipoContrato === 'plazo_fijo' ? 'DD/MM/AAAA' : 'Opcional'} />
                  </Form.Item>
                  <Form.Item label={<Etiqueta>Periodicidad de pago</Etiqueta>} name="periodicidad_pago" rules={[{ required: true, message: 'Elige la periodicidad.' }]}>
                    <Select options={periodicidadOptions} disabled={esPorHora} />
                  </Form.Item>
                  {esHonorarios && (
                    <Form.Item
                      label={<Etiqueta>Cálculo del honorario</Etiqueta>}
                      name="modo_calculo_honorarios"
                      extra={esPorHora
                        ? 'El monto es la tarifa por hora: se paga por las clases dictadas en el ciclo.'
                        : 'Por días presentes: honorario ÷ 30 × días con asistencia.'}
                    >
                      <Select
                        options={modoCalculoOptions}
                        onChange={(valor) => {
                          if (valor === 'por_hora') form.setFieldValue('periodicidad_pago', 'mensual');
                        }}
                      />
                    </Form.Item>
                  )}
                </div>
              </div>

              {/* Paso 3 · Remuneración */}
              <div style={visible(3)}>
                <Seccion>Sueldo</Seccion>
                <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-3">
                  <Form.Item label={<Etiqueta>{esPorHora ? 'Tarifa por hora' : 'Sueldo básico mensual'}</Etiqueta>} required className="sm:col-span-2">
                    <Space.Compact className="w-full">
                      <Form.Item name="moneda_salario" noStyle rules={[{ required: true }]}>
                        <Select style={{ width: 90, flex: '0 0 auto' }} options={MONEDA_OPTIONS.map((o) => ({ ...o, label: o.value }))} />
                      </Form.Item>
                      <Form.Item
                        name="salario"
                        noStyle
                        rules={[
                          { required: true, message: 'Ingresa el sueldo.' },
                          { type: 'number', min: 0.01, message: 'El sueldo no puede ser negativo ni cero. Ingresa el monto mensual bruto.' },
                        ]}
                      >
                        <InputNumber min={0} step={0.01} precision={2} placeholder="0.00" style={{ flex: '1 1 auto', width: '100%' }} />
                      </Form.Item>
                    </Space.Compact>
                  </Form.Item>
                  <Form.Item label={<Etiqueta>Asignación familiar</Etiqueta>} name="asignacion_familiar">
                    <InputNumber min={0} step={0.01} className="w-full" placeholder="0.00" />
                  </Form.Item>
                </div>
                <Seccion>Pensión y beneficios</Seccion>
                <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-3">
                  {!esHonorarios && (
                    <Form.Item label={<Etiqueta>Sistema pensionario</Etiqueta>} name="sistema_previsional">
                      <Select
                        allowClear
                        placeholder="Sin especificar"
                        options={[
                          { value: 'onp', label: 'ONP' },
                          ...afps.map((afp) => ({ value: afp.clave, label: `AFP ${afp.nombre}` })),
                        ]}
                      />
                    </Form.Item>
                  )}
                  <Form.Item label={<Etiqueta>Cuenta CTS</Etiqueta>} name="cts_cuenta">
                    <Input placeholder="Cuenta / entidad CTS" />
                  </Form.Item>
                </div>
                {puedeGestionarNomina && esHonorarios && (
                  <Form.Item name="tiene_suspension_renta_4ta" valuePropName="checked">
                    <Checkbox>¿Presentó suspensión de retenciones de cuarta categoría?</Checkbox>
                  </Form.Item>
                )}
                {puedeGestionarNomina && esAfp && (
                  <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-3">
                    <Form.Item label={<Etiqueta>Administradora AFP</Etiqueta>} name="afp_id" rules={[{ required: true, message: 'Elige la AFP.' }]}>
                      <Select options={afps.map((afp) => ({ value: afp.id, label: afp.nombre }))} />
                    </Form.Item>
                    <Form.Item label={<Etiqueta>Tipo de comisión</Etiqueta>} name="tipo_comision" rules={[{ required: true, message: 'Elige el tipo de comisión.' }]}>
                      <Select options={[{ value: 'flujo', label: 'Comisión por flujo' }, { value: 'mixta', label: 'Comisión mixta' }]} />
                    </Form.Item>
                    <Form.Item
                      label={<Etiqueta>CUSPP</Etiqueta>}
                      name="cuspp"
                      extra="Lo pide AFPnet en la declaración."
                      rules={[
                        { required: true, message: 'El CUSPP es obligatorio para AFP.' },
                        { len: 12, message: 'El CUSPP tiene 12 caracteres.' },
                      ]}
                    >
                      <Input placeholder="12 caracteres" maxLength={12} />
                    </Form.Item>
                  </div>
                )}
                <Seccion>Cuenta de pago</Seccion>
                <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-3">
                  <Form.Item label={<Etiqueta>Banco</Etiqueta>} name="banco">
                    <Select allowClear placeholder="Selecciona banco" options={BANCO_OPTIONS} />
                  </Form.Item>
                  <Form.Item label={<Etiqueta>Tipo de cuenta</Etiqueta>} name="tipo_cuenta">
                    <Select allowClear placeholder="Selecciona" options={TIPO_CUENTA_OPTIONS} />
                  </Form.Item>
                  <Form.Item label={<Etiqueta>Moneda de la cuenta</Etiqueta>} name="moneda_cuenta">
                    <Select allowClear placeholder="Selecciona" options={MONEDA_OPTIONS} />
                  </Form.Item>
                </div>
                <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-2">
                  <Form.Item label={<Etiqueta>Número de cuenta</Etiqueta>} name="numero_cuenta">
                    <Input placeholder="Número de cuenta" autoComplete="off" />
                  </Form.Item>
                  <Form.Item label={<Etiqueta>CCI</Etiqueta>} name="cci" rules={[{ pattern: /^\d{20}$/, message: 'El CCI tiene 20 dígitos.' }]}>
                    <Input placeholder="20 dígitos" maxLength={20} inputMode="numeric" autoComplete="off" />
                  </Form.Item>
                </div>
              </div>

              {/* Paso 4 · Asistencia */}
              <div style={visible(4)}>
                <Seccion>Ingreso y turno</Seccion>
                <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-3">
                  <Form.Item label={<Etiqueta>Fecha de ingreso</Etiqueta>} name="fecha_ingreso" rules={[{ required: true, message: 'Ingresa la fecha de ingreso.' }]}>
                    <DatePicker className="w-full" format="DD/MM/YYYY" />
                  </Form.Item>
                  <Form.Item
                    label={<Etiqueta>Horario asignado</Etiqueta>}
                    name="horario_id"
                    rules={[{ required: !esConfianza && !esPorHora, message: 'Elige el horario.' }]}
                    extra={esPorHora
                      ? 'No aplica a quien cobra por hora: se le paga por clases dictadas.'
                      : esConfianza ? 'Opcional para un trabajador de confianza.' : undefined}
                  >
                    <HorarioSelect horarios={horarios} puedeCrear={puedeCrearHorario} onCrearNuevo={() => setHorarioModalOpen(true)} />
                  </Form.Item>
                  <Form.Item label={<Etiqueta>Modalidad de trabajo</Etiqueta>} name="modalidad_trabajo" rules={[{ required: true, message: 'Elige la modalidad.' }]}>
                    <Select placeholder="Selecciona" options={MODALIDAD_TRABAJO_OPTIONS} />
                  </Form.Item>
                  <Form.Item label={<Etiqueta>Tolerancia particular (min)</Etiqueta>} name="tolerancia_particular_minutos">
                    <InputNumber min={0} className="w-full" placeholder="La del horario" />
                  </Form.Item>
                  {esHorarioRotativo && (
                    <Form.Item
                      label={<Etiqueta>Días de descanso por semana</Etiqueta>}
                      name="dias_descanso_rotativo_por_semana"
                      extra="Cuántos días libres le corresponden por semana."
                      rules={[{ required: true, message: 'Obligatorio para un horario rotativo.' }]}
                    >
                      <InputNumber min={1} max={6} className="w-full" />
                    </Form.Item>
                  )}
                </div>
                {esHorarioRotativo && (
                  <Alert
                    type="warning"
                    showIcon
                    className="mb-3"
                    message="Horario rotativo"
                    description="Aquí solo defines cuántos descansos le corresponden. Las fechas se programan después desde Planificación; una fecha sin programar queda pendiente de clasificación, no se toma como falta ni descanso."
                  />
                )}
                <Seccion>Controles</Seccion>
                <div className="flex flex-wrap gap-x-6">
                  <Form.Item name="contabilizar_tardanzas" valuePropName="checked" className="!mb-1"><Checkbox>Contabilizar tardanzas</Checkbox></Form.Item>
                  <Form.Item name="contabilizar_horas_extra" valuePropName="checked" className="!mb-1"><Checkbox>Contabilizar horas extra</Checkbox></Form.Item>
                  <Form.Item name="contabilizar_faltas" valuePropName="checked" className="!mb-1"><Checkbox>Contabilizar faltas</Checkbox></Form.Item>
                </div>
              </div>
            </Form>

            {/* Paso 5 · Revisión */}
            {paso === 5 && (
              <div className="flex flex-col gap-5">
                <div className="grid grid-cols-1 gap-4 rounded-md border border-gray-300 p-4 sm:grid-cols-3">
                  <Fila etiqueta="Colaborador" valor={[v.nombres, v.apellido_paterno, v.apellido_materno].filter(Boolean).join(' ')} />
                  <Fila etiqueta="Documento" valor={resumenes[1]} />
                  <Fila etiqueta="Celular" valor={v.celular_colaborador} />
                  <Fila etiqueta="Cargo y contrato" valor={resumenes[2]} />
                  <Fila etiqueta="Sueldo" valor={resumenes[3]} />
                  <Fila etiqueta="Ingreso" valor={v.fecha_ingreso?.format('DD/MM/YYYY')} />
                  <Fila etiqueta="Horario" valor={horarioSeleccionado?.nombre ?? 'Sin horario'} />
                  <Fila etiqueta="Empresa" valor={empresaNombre} />
                </div>
                {calendarioDias.length === 0 ? (
                  <Alert
                    type="info"
                    showIcon
                    message="Sin calendario inicial"
                    description={esHorarioRotativo
                      ? 'Horario rotativo: las fechas de descanso se planifican después desde Planificación de horarios.'
                      : 'Sin horario asignado: no hay un calendario que configurar.'}
                  />
                ) : (
                  <CalendarioInicialColaborador
                    dias={calendarioDias}
                    horario={horarioSeleccionado}
                    onCambiarDia={handleCambiarDia}
                    onBulkSet={handleBulkSet}
                    onRestablecer={() => setCalendarioDias(calendarioDiasOriginal)}
                  />
                )}
              </div>
            )}

            <div className="mt-6 flex flex-wrap items-center gap-3 border-t border-gray-300 pt-4">
              <p className="min-w-0 flex-1 text-[13px] leading-[18px] text-gray-700">
                Paso {paso} de 5{paso < 5 && erroresPaso.length > 0 ? ' · El botón se habilita cuando no quedan errores.' : ''}
              </p>
              <Button disabled={paso === 1} onClick={() => irAlPaso(paso - 1)} className="!h-[38px] !px-4 !font-medium">
                Atrás
              </Button>
              {paso < 5 ? (
                <Button
                  type="primary"
                  disabled={erroresPaso.length > 0}
                  loading={cargandoCalendario}
                  onClick={handleSiguiente}
                  className="!h-[38px] !px-4 !font-medium"
                >
                  Siguiente: {PASOS[paso].titulo}
                </Button>
              ) : (
                <Button type="primary" loading={submitting} onClick={handleRegistrar} className="!h-[38px] !px-4 !font-medium">
                  Crear colaborador
                </Button>
              )}
            </div>
          </section>
        </div>
      </div>

      {/* Cancelar con datos (Figma 57:3670) */}
      <Modal
        open={confirmarSalida}
        onCancel={() => setConfirmarSalida(false)}
        footer={null}
        width={440}
        centered
        closable={false}
      >
        <div className="flex flex-col gap-3.5 font-manrope">
          <div className="flex items-center gap-3">
            <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-amber-100 text-lg text-amber-700">
              <WarningFilled />
            </span>
            <h3 className="text-lg leading-[26px] font-bold text-gray-900">¿Descartar el alta de colaborador?</h3>
          </div>
          <p className="text-sm leading-5 text-gray-700">
            {pasosHechos > 0
              ? `Ya completaste ${pasosHechos} de 5 pasos. `
              : 'Ya ingresaste datos. '}
            Si sales ahora, se pierden: el alta no se guarda a medias.
          </p>
          <div className="flex justify-end gap-2.5">
            <Button onClick={() => setConfirmarSalida(false)} className="!h-[38px] !px-4 !font-medium">Seguir editando</Button>
            <Button danger onClick={onCancel} className="!h-[38px] !px-4 !font-medium">Descartar alta</Button>
          </div>
        </div>
      </Modal>

      <HorarioFormModal
        open={horarioModalOpen}
        horario={null}
        onSubmit={handleCrearHorario}
        onCancel={() => setHorarioModalOpen(false)}
        submitting={creandoHorario}
      />
    </ConfigProvider>
  );
}
