import {
  BankOutlined,
  CameraOutlined,
  ClockCircleOutlined,
  IdcardOutlined,
  WalletOutlined,
} from '@ant-design/icons';
import { Alert, App, Avatar, Button, Checkbox, ConfigProvider, DatePicker, Form, Input, InputNumber, Modal, Select, Space, Tabs, Tag, Upload } from 'antd';
import dayjs from 'dayjs';
import { useEffect, useState } from 'react';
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

const CREAR_HORARIO = '__crear_horario__';

// Local a este modal (no en constants/opciones.js): "confianza" es un valor
// puramente visual del selector, nunca se guarda como tipo_trabajador real
// — ver el onChange del selector más abajo. TIPO_TRABAJADOR_OPTIONS (la
// lista real de 3 valores) sigue viviendo en opciones.js para todo lo demás
// que sí necesita el valor real de tipo_trabajador (tablas, filtros, etc.).
const TIPO_TRABAJADOR_SELECTOR_OPTIONS = [
  { value: 'trabajador', label: 'Trabajador' },
  { value: 'confianza', label: 'Trabajador de confianza' },
  { value: 'practicante', label: 'Practicante' },
  { value: 'locador', label: 'Locador' },
];

/**
 * A qué pestaña del Paso 1 pertenece cada campo — se usa para saltar
 * automáticamente a la pestaña correcta si "Siguiente" falla por un campo
 * que no está en la pestaña actualmente visible (Tabs solo muestra una a
 * la vez, así que sin esto un error en una pestaña oculta pasaría
 * desapercibido).
 */
const CAMPOS_POR_TAB = {
  personal: [
    'nombres', 'apellido_paterno', 'apellido_materno', 'tipo_documento', 'numero_documento', 'fecha_nacimiento',
    'pais_residencia', 'ciudad_residencia', 'distrito_residencia', 'direccion',
    'email', 'celular_colaborador', 'celular_referencia',
  ],
  contrato: [
    'sede_id', 'area_id', 'cargo', 'tipo_contrato', 'regimen_laboral', 'tipo_trabajador', 'categoria_trabajador',
    'fecha_ingreso', 'fecha_fin_contrato', 'periodicidad_pago', 'modo_calculo_honorarios', 'moneda_salario', 'salario',
    'contabilizar_tardanzas', 'contabilizar_faltas', 'contabilizar_horas_extra', 'es_trabajador_confianza',
  ],
  remunerativa: ['cts_cuenta', 'asignacion_familiar', 'sistema_previsional', 'afp_id', 'tipo_comision', 'cuspp', 'tiene_suspension_renta_4ta', 'banco', 'numero_cuenta', 'tipo_cuenta', 'moneda_cuenta', 'cci'],
  trabajo: ['horario_id', 'modalidad_trabajo', 'tolerancia_particular_minutos', 'dias_descanso_rotativo_por_semana'],
};

/**
 * Valida un TelefonoInput ("+51 999999999"): con el required genérico no
 * alcanza, porque elegir un país sin escribir el número todavía deja un
 * valor no-vacío ("+51 ") que pasaría esa regla sin tener número real.
 */
const reglaTelefonoRequerido = {
  validator: (_, value) => {
    const numero = (value ?? '').split(' ').slice(1).join(' ').trim();
    return numero ? Promise.resolve() : Promise.reject(new Error('Requerido'));
  },
};

/**
 * Todas las labels pasan por acá: en una grilla de 3 columnas, algunas
 * ("Celular del colaborador", "Modalidad de trabajo", etc.) envolvían a 2
 * líneas y desalineaban verticalmente el resto de la fila. Truncar a una
 * sola línea (con el texto completo en el tooltip) garantiza que todas las
 * filas midan lo mismo sin importar el largo de cada label.
 */
function campoLabel(texto) {
  return (
    <span className="block truncate" title={texto}>
      {texto}
    </span>
  );
}

/**
 * Medidas del formulario (espacio entre campos y entre etiqueta y control). Se aplican solo a este modal con los
 * tokens de componente de Ant Design, sin tocar colores ni radios del tema global.
 */
const TEMA_FORMULARIO = {
  components: {
    Form: { itemMarginBottom: 16, verticalLabelPadding: '0 0 6px' },
  },
};

/**
 * Encabezado de sección dentro de una pestaña: agrupa campos relacionados para que
 * la pestaña no sea una sola grilla larga. Usa solo la escala de grises y tamaños
 * que ya usa el formulario (texto pequeño en mayúsculas, sin colores nuevos).
 */
function SeccionTitulo({ children }) {
  return (
    <div className="border-b border-gray-100 pb-1 text-xs font-medium uppercase tracking-wide text-gray-500">
      {children}
    </div>
  );
}

/**
 * Controlado por el Form.Item que lo envuelve (recibe value/onChange como
 * props, igual que AreaSelect): intercepta la opción "+ Crear nuevo
 * horario" internamente en vez de dejar que Form.Item enganche su propio
 * onChange directo sobre el <Select>, que lo sobrescribiría.
 */
function HorarioSelect({ value, onChange, horarios, disabled, puedeCrear, onCrearNuevo }) {
  const handleChange = (seleccionado) => {
    if (seleccionado === CREAR_HORARIO) {
      onCrearNuevo();
      return;
    }
    onChange(seleccionado);
  };

  return (
    <Select
      placeholder={horarios.length ? 'Selecciona un horario' : 'No hay horarios disponibles'}
      value={value}
      onChange={handleChange}
      disabled={disabled}
      options={[
        ...horarios.map((h) => ({ value: h.id, label: h.nombre })),
        ...(puedeCrear ? [{ value: CREAR_HORARIO, label: '+ Crear nuevo horario' }] : []),
      ]}
    />
  );
}

export default function NuevoColaboradorModal({ open, user, onSubmit, onCancel, submitting }) {
  const [form] = Form.useForm();
  const { message } = App.useApp();
  const { horarios, fetchHorarios, crearHorario } = useHorarios();
  const { afps, fetchAfps } = useAfps();
  const { fetchCalendarioDefecto } = useColaboradores();
  const [horarioModalOpen, setHorarioModalOpen] = useState(false);
  const [creandoHorario, setCreandoHorario] = useState(false);
  const [paso, setPaso] = useState(1);
  const [calendarioDias, setCalendarioDias] = useState([]);
  const [calendarioDiasOriginal, setCalendarioDiasOriginal] = useState([]);
  const [cargandoCalendario, setCargandoCalendario] = useState(false);
  const [fotoPerfil, setFotoPerfil] = useState(null);
  const [fotoPreview, setFotoPreview] = useState(null);
  const [tabPaso1, setTabPaso1] = useState('personal');

  const empresaId = user?.empresa?.id;
  const puedeCrearArea = user?.permisos?.includes('areas.crear');
  const puedeCrearSede = user?.permisos?.includes('sedes.crear');
  const puedeCrearHorario = user?.permisos?.includes('horarios.crear');
  const tipoContrato = Form.useWatch('tipo_contrato', form);
  const periodicidadOptions = tipoContrato === 'locacion_servicios'
    ? PERIODICIDAD_OPTIONS
    : PERIODICIDAD_OPTIONS.filter((opcion) => opcion.value === 'mensual');
  const horarioSeleccionado = horarios.find((h) => h.id === form.getFieldValue('horario_id'));
  const horarioIdActivo = Form.useWatch('horario_id', form);
  const esHorarioRotativo = horarios.find((h) => h.id === horarioIdActivo)?.tipo_turno === 'rotativo';
  const tipoTrabajador = Form.useWatch('tipo_trabajador', form);
  // V3 P3 — trabajador de confianza no necesita horario obligatorio: sin
  // horario no hay calendario inicial que generar (paso 2 queda vacío).
  const esConfianza = Form.useWatch('es_trabajador_confianza', form);
  // Valor mostrado en el selector "Tipo de trabajador": "confianza" es
  // puramente visual (combina tipo_trabajador='trabajador' + es_trabajador_confianza=true).
  const selectorTipoTrabajador = tipoTrabajador === 'trabajador' && esConfianza ? 'confianza' : tipoTrabajador;
  // V3 P4/P5 — AFP/tipo de comisión/CUSPP/suspensión de 4ta viajan a
  // actualizarConfiguracionNomina() DESPUÉS de crear() (necesita un id de
  // colaborador que todavía no existe en este formulario) — mismo endpoint
  // que ya usa ConfiguracionNominaModal, gateado por el mismo permiso real
  // que exige el backend (nominas.gestionar_ciclos), para no mostrar
  // campos que igual serían rechazados con 403.
  const puedeGestionarNomina = user?.role === 'administrador' || user?.permisos?.includes('nominas.gestionar_ciclos');
  const regimenLaboral = Form.useWatch('regimen_laboral', form);
  const sistemaPrevisionalActivo = Form.useWatch('sistema_previsional', form);
  const esHonorarios = regimenLaboral === 'Locacion de Servicios';
  const modoCalculo = Form.useWatch('modo_calculo_honorarios', form);
  const esPorHora = esHonorarios && modoCalculo === 'por_hora';
  const modoCalculoOptions = MODO_CALCULO_HONORARIOS_OPTIONS.filter(
    (o) => o.value !== 'por_hora' || user?.empresa?.pago_por_clases_habilitado,
  );
  const esAfp = !esHonorarios && sistemaPrevisionalActivo && sistemaPrevisionalActivo !== 'onp';

  useEffect(() => {
    if (open) {
      form.resetFields();
      form.setFieldsValue({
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
      setPaso(1);
      setTabPaso1('personal');
      setCalendarioDias([]);
      setCalendarioDiasOriginal([]);
      setFotoPerfil(null);
      setFotoPreview(null);
    }
  }, [open, form, fetchHorarios, fetchAfps]);

  useEffect(() => () => { if (fotoPreview) URL.revokeObjectURL(fotoPreview); }, [fotoPreview]);

  const handleSeleccionarFoto = (archivo) => {
    setFotoPreview(URL.createObjectURL(archivo));
    setFotoPerfil(archivo);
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

  const irATabDelPrimerError = (error) => {
    const primerCampo = error.errorFields?.[0]?.name?.[0];
    const tabDelCampo = Object.entries(CAMPOS_POR_TAB).find(([, campos]) => campos.includes(primerCampo))?.[0];
    if (tabDelCampo) setTabPaso1(tabDelCampo);
  };

  const handleSiguiente = async () => {
    let valores;
    try {
      valores = await form.validateFields();
    } catch (error) {
      irATabDelPrimerError(error); // Tabs solo muestra 1 a la vez — si no, el error queda oculto.
      return;
    }

    // Trabajador de confianza sin horario: no hay con qué generar un
    // calendario inicial — se deja vacío en vez de llamar al endpoint
    // (que exige horario_id) y se avanza directo al paso 2.
    if ((valores.es_trabajador_confianza || valores.modo_calculo_honorarios === 'por_hora') && !valores.horario_id) {
      setCalendarioDias([]);
      setCalendarioDiasOriginal([]);
      setPaso(2);
      return;
    }

    // Rotativo Fase 1 — un horario rotativo NUNCA propone un calendario
    // inicial "laborable todos los días" (eso era exactamente la
    // inferencia que la auditoría pidió eliminar: esos días quedaban
    // persistidos como definitivos aunque nadie los hubiera planificado
    // de verdad). Las fechas concretas se declaran después desde
    // Planificación — acá solo se guarda cuántos descansos corresponden
    // (dias_descanso_rotativo_por_semana), sin filas de calendario.
    if (esHorarioRotativo) {
      setCalendarioDias([]);
      setCalendarioDiasOriginal([]);
      setPaso(2);
      return;
    }

    setCargandoCalendario(true);
    try {
      const dias = await fetchCalendarioDefecto(valores.horario_id, valores.fecha_ingreso.format('YYYY-MM-DD'));
      setCalendarioDias(dias);
      setCalendarioDiasOriginal(dias);
      setPaso(2);
    } catch {
      message.error('No se pudo cargar el calendario inicial');
    } finally {
      setCargandoCalendario(false);
    }
  };

  const handleCambiarDia = (fecha) => {
    setCalendarioDias((prev) =>
      prev.map((dia) =>
        dia.fecha === fecha && dia.editable && dia.tipo !== 'feriado'
          ? { ...dia, tipo: siguienteTipoCiclo(dia.tipo) }
          : dia,
      ),
    );
  };

  const handleBulkSet = (tipo) => {
    setCalendarioDias((prev) =>
      prev.map((dia) => (dia.editable && dia.tipo !== 'feriado' ? { ...dia, tipo } : dia)),
    );
  };

  const handleRestablecer = () => setCalendarioDias(calendarioDiasOriginal);

  const handleRegistrar = async () => {
    let valores;
    try {
      valores = await form.validateFields();
    } catch (error) {
      irATabDelPrimerError(error);
      setPaso(1);
      return;
    }

    const calendario = calendarioDias
      .filter((dia) => dia.editable || dia.tipo === 'feriado')
      .map((dia) => ({ fecha: dia.fecha, tipo: dia.tipo }));

    // V3 P4/P5 — afp_id/tipo_comision/cuspp/tiene_suspension_renta_4ta NO
    // van en el payload de creación (StoreColaboradorRequest no los acepta,
    // a propósito — ver actualizarConfiguracionNomina): se separan acá y el
    // padre los envía en un segundo paso, ya con el id del colaborador recién
    // creado. sistema_previsional SÍ sigue viajando en la creación normal.
    const { afp_id, tipo_comision, cuspp, tiene_suspension_renta_4ta, ...datosCreacion } = valores;
    // Solo se dispara la segunda llamada si RR.HH. de verdad completó algo
    // previsional acá — si lo deja vacío (piensa completarlo después desde
    // Remuneraciones, como hoy), actualizarConfiguracionNomina() exigiría
    // sistema_previsional y fallaría sin necesidad.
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

  const footer =
    paso === 1
      ? [
          <Button key="cancelar" onClick={onCancel}>
            Cancelar
          </Button>,
          <Button key="siguiente" type="primary" loading={cargandoCalendario} onClick={handleSiguiente}>
            Siguiente
          </Button>,
        ]
      : [
          <Button key="atras" onClick={() => setPaso(1)}>
            Atrás
          </Button>,
          <Button key="cancelar" onClick={onCancel}>
            Cancelar
          </Button>,
          <Button key="registrar" type="primary" loading={submitting} onClick={handleRegistrar}>
            Registrar colaborador
          </Button>,
        ];

  return (
    <Modal
      title={
        <div className="flex items-center gap-2">
          Nuevo Colaborador
          <Tag>Paso {paso} de 2</Tag>
        </div>
      }
      open={open}
      onCancel={onCancel}
      footer={footer}
      width={paso === 1 ? { xs: '95%', sm: '90%', lg: 900 } : { xs: '92%', sm: 760 }}
      centered
      destroyOnHidden
      styles={{ body: { maxHeight: 'calc(100vh - 220px)', overflowY: 'auto', paddingRight: 4 } }}
    >
      <ConfigProvider theme={TEMA_FORMULARIO}>
      <Form form={form} layout="vertical" size="middle">
        <div style={{ display: paso === 1 ? 'block' : 'none' }}>
          <Tabs
            activeKey={tabPaso1}
            onChange={setTabPaso1}
            items={[
              {
                key: 'personal',
                forceRender: true,
                label: <span><IdcardOutlined /> Información personal</span>,
                children: (
                  <div className="flex flex-col gap-4">
                    <div className="flex items-center gap-3">
                      <Avatar size={56} src={fotoPreview} icon={<IdcardOutlined />} />
                      <Upload accept="image/jpeg,image/png,image/webp" showUploadList={false} beforeUpload={handleSeleccionarFoto}>
                        <Button icon={<CameraOutlined />}>
                          {fotoPreview ? 'Cambiar foto' : 'Foto de perfil (opcional)'}
                        </Button>
                      </Upload>
                    </div>
                    <SeccionTitulo>Datos de identidad</SeccionTitulo>
                    <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-2 lg:grid-cols-4">
                      <Form.Item
                        label={campoLabel('Nombres')}
                        name="nombres"
                        rules={[{ required: true, message: 'Requerido' }]}
                      >
                        <Input placeholder="Ej: JUAN" autoFocus />
                      </Form.Item>
                      <Form.Item
                        label={campoLabel('Apellido paterno')}
                        name="apellido_paterno"
                        rules={[{ required: true, message: 'Requerido' }]}
                      >
                        <Input placeholder="Ej: PÉREZ" />
                      </Form.Item>
                      <Form.Item label={campoLabel('Apellido materno')} name="apellido_materno">
                        <Input placeholder="Ej: RAMÍREZ" />
                      </Form.Item>
                      <Form.Item
                        label={campoLabel('Tipo de documento')}
                        name="tipo_documento"
                        rules={[{ required: true, message: 'Requerido' }]}
                      >
                        <Select
                          placeholder="Selecciona"
                          options={tipoTrabajador === 'locador' ? TIPO_DOCUMENTO_OPTIONS_LOCADOR : TIPO_DOCUMENTO_OPTIONS}
                        />
                      </Form.Item>
                    </div>
                    <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-2 lg:grid-cols-3">
                      <Form.Item
                        label={campoLabel('Número de documento')}
                        name="numero_documento"
                        rules={[{ required: true, message: 'Requerido' }]}
                      >
                        <Input placeholder="12345678" />
                      </Form.Item>
                      <Form.Item label={campoLabel('Fecha de nacimiento')} name="fecha_nacimiento">
                        <DatePicker className="w-full" format="DD/MM/YYYY" />
                      </Form.Item>
                      <Form.Item label={campoLabel('País de residencia')} name="pais_residencia">
                        <Input />
                      </Form.Item>
                    </div>
                    <SeccionTitulo>Residencia y contacto</SeccionTitulo>
                    <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-2 lg:grid-cols-3">
                      <Form.Item label={campoLabel('Ciudad de residencia')} name="ciudad_residencia">
                        <Input placeholder="Ej: Lima" />
                      </Form.Item>
                      <Form.Item label={campoLabel('Distrito de residencia')} name="distrito_residencia">
                        <Input placeholder="Ej: Miraflores" />
                      </Form.Item>
                      <Form.Item label={campoLabel('Dirección')} name="direccion">
                        <Input placeholder="Av. / Calle, número" />
                      </Form.Item>
                    </div>
                    <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-2 lg:grid-cols-3">
                      <Form.Item
                        label={campoLabel('Email')}
                        name="email"
                        rules={[{ type: 'email', message: 'Email inválido' }]}
                      >
                        <Input placeholder="ejemplo@correo.com" />
                      </Form.Item>
                      <Form.Item
                        label={campoLabel('Celular del colaborador')}
                        name="celular_colaborador"
                        rules={[reglaTelefonoRequerido]}
                      >
                        <TelefonoInput placeholder="999999999" />
                      </Form.Item>
                      <Form.Item
                        label={campoLabel('Celular de referencia')}
                        name="celular_referencia"
                        rules={[reglaTelefonoRequerido]}
                      >
                        <TelefonoInput placeholder="999999999" />
                      </Form.Item>
                    </div>
                  </div>
                ),
              },
              {
                key: 'contrato',
                forceRender: true,
                label: <span><BankOutlined /> Información de contrato</span>,
                children: (
                  <div className="flex flex-col gap-4">
                    <p className="-mt-1 text-xs text-gray-400">{user?.empresa?.nombre_comercial}</p>
                    <SeccionTitulo>Puesto y ubicación</SeccionTitulo>
                    <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-2 lg:grid-cols-3">
                      <Form.Item
                        label={campoLabel('Sede')}
                        name="sede_id"
                        rules={[{ required: true, message: 'Requerido' }]}
                      >
                        <SedeSelect key={empresaId} empresaId={empresaId} puedeCrear={puedeCrearSede} />
                      </Form.Item>
                      <Form.Item
                        label={campoLabel('Área')}
                        name="area_id"
                        rules={[{ required: true, message: 'Requerido' }]}
                      >
                        <AreaSelect key={empresaId} empresaId={empresaId} puedeCrear={puedeCrearArea} />
                      </Form.Item>
                      <Form.Item
                        label={campoLabel('Cargo')}
                        name="cargo"
                        rules={[{ required: true, message: 'Requerido' }]}
                      >
                        <Input placeholder="Ej: Analista" />
                      </Form.Item>
                    </div>
                    <SeccionTitulo>Contrato</SeccionTitulo>
                    <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-2 lg:grid-cols-3">
                      <Form.Item
                        label={campoLabel('Tipo de Contrato')}
                        name="tipo_contrato"
                        rules={[{ required: true, message: 'Requerido' }]}
                      >
                        <Select
                          options={TIPO_CONTRATO_OPTIONS}
                          placeholder="Selecciona"
                          onChange={(valor) => {
                            if (valor !== 'locacion_servicios') form.setFieldValue('periodicidad_pago', 'mensual');
                          }}
                        />
                      </Form.Item>
                      <Form.Item label={campoLabel('Régimen laboral')} name="regimen_laboral">
                        <Select allowClear placeholder="Sin especificar" options={REGIMEN_OPTIONS} />
                      </Form.Item>
                      <Form.Item label={campoLabel('Tipo de trabajador')} required>
                        {/* Selector "virtual": no está atado directamente a
                            tipo_trabajador porque "Trabajador de confianza"
                            no es un valor nuevo de esa columna — sigue
                            guardándose como tipo_trabajador="trabajador" +
                            es_trabajador_confianza=true (dos campos reales,
                            ver los Form.Item ocultos debajo). Convertirlo en
                            un 4to valor real de tipo_trabajador rompería en
                            silencio la validación de categoria_trabajador y
                            de PLAME (ambas exigen === 'trabajador' exacto). */}
                        <Select
                          value={selectorTipoTrabajador}
                          placeholder="Selecciona"
                          options={TIPO_TRABAJADOR_SELECTOR_OPTIONS}
                          onChange={(valor) => {
                            const esConfianzaSeleccionada = valor === 'confianza';
                            const tipoReal = esConfianzaSeleccionada ? 'trabajador' : valor;
                            form.setFieldsValue({
                              tipo_trabajador: tipoReal,
                              es_trabajador_confianza: esConfianzaSeleccionada,
                            });
                            if (tipoReal !== 'trabajador') {
                              form.setFieldValue('categoria_trabajador', undefined);
                            }
                          }}
                        />
                      </Form.Item>
                      <Form.Item name="tipo_trabajador" hidden rules={[{ required: true, message: 'Requerido' }]}>
                        <input type="hidden" />
                      </Form.Item>
                      <Form.Item name="es_trabajador_confianza" hidden>
                        <input type="hidden" />
                      </Form.Item>
                      {selectorTipoTrabajador === 'confianza' && (
                        <Alert
                          type="info"
                          showIcon
                          message="No se le descuenta por faltas ni tardanzas, no se le paga horas extra — se le paga su sueldo básico completo cada período. AFP/ONP, EsSalud y renta 5ta se siguen calculando normal."
                          className="sm:col-span-2 lg:col-span-3"
                        />
                      )}
                      {tipoTrabajador === 'trabajador' && (
                        <Form.Item
                          label={campoLabel('Categoría laboral')}
                          name="categoria_trabajador"
                          rules={[{ required: true, message: 'Indica si es Empleado u Obrero' }]}
                          extra="Requerido por SUNAT (Tabla 8) para distinguir Empleado de Obrero."
                        >
                          <Select options={CATEGORIA_TRABAJADOR_OPTIONS} placeholder="Selecciona" />
                        </Form.Item>
                      )}
                    </div>
                    <SeccionTitulo>Vigencia y pago</SeccionTitulo>
                    <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-2 lg:grid-cols-3">
                      <Form.Item
                        label={campoLabel('Fecha de Ingreso')}
                        name="fecha_ingreso"
                        rules={[{ required: true, message: 'Requerido' }]}
                      >
                        <DatePicker className="w-full" format="DD/MM/YYYY" />
                      </Form.Item>
                      <Form.Item
                        label={campoLabel('Fin de contrato')}
                        name="fecha_fin_contrato"
                        rules={[{
                          required: tipoContrato === 'plazo_fijo',
                          message: 'Requerido para contratos a plazo fijo',
                        }]}
                      >
                        <DatePicker className="w-full" format="DD/MM/YYYY" placeholder="Opcional" />
                      </Form.Item>
                      <Form.Item
                        label={campoLabel('Periodicidad')}
                        name="periodicidad_pago"
                        rules={[{ required: true, message: 'Requerido' }]}
                      >
                        <Select placeholder="Selecciona" options={periodicidadOptions} disabled={esPorHora} />
                      </Form.Item>
                      {esHonorarios && (
                        <Form.Item
                          label={campoLabel('Cálculo del honorario')}
                          name="modo_calculo_honorarios"
                          extra={esPorHora
                            ? 'El salario es la tarifa por hora: el pago sale de las clases dictadas en el ciclo mensual.'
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
                      <Form.Item label={campoLabel(esPorHora ? 'Tarifa por hora' : 'Salario')} required>
                        <Space.Compact className="w-full">
                          <Form.Item name="moneda_salario" noStyle rules={[{ required: true }]}>
                            <Select style={{ width: 84, flex: '0 0 auto' }} options={MONEDA_OPTIONS.map((o) => ({ ...o, label: o.value }))} />
                          </Form.Item>
                          <Form.Item name="salario" noStyle rules={[{ required: true, message: 'Requerido' }]}>
                            <InputNumber min={0} step={0.01} precision={2} placeholder="0.00" style={{ flex: '1 1 auto', width: '100%' }} />
                          </Form.Item>
                        </Space.Compact>
                      </Form.Item>
                    </div>
                    <SeccionTitulo>Control de asistencia</SeccionTitulo>
                    <div className="flex flex-wrap gap-x-6">
                      <Form.Item name="contabilizar_tardanzas" valuePropName="checked" className="mb-1">
                        <Checkbox>Contabilizar tardanzas</Checkbox>
                      </Form.Item>
                      <Form.Item name="contabilizar_horas_extra" valuePropName="checked" className="mb-1">
                        <Checkbox>Contabilizar horas extra</Checkbox>
                      </Form.Item>
                      <Form.Item name="contabilizar_faltas" valuePropName="checked" className="mb-1">
                        <Checkbox>Contabilizar faltas</Checkbox>
                      </Form.Item>
                    </div>
                  </div>
                ),
              },
              {
                key: 'remunerativa',
                forceRender: true,
                label: <span><WalletOutlined /> Información remunerativa</span>,
                children: (
                  <div className="flex flex-col gap-4">
                    <SeccionTitulo>Beneficios y previsión</SeccionTitulo>
                    <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-2 lg:grid-cols-3">
                      <Form.Item label={campoLabel('CTS')} name="cts_cuenta">
                        <Input placeholder="Cuenta / entidad CTS" />
                      </Form.Item>
                      <Form.Item label={campoLabel('Asignación Familiar')} name="asignacion_familiar">
                        <InputNumber min={0} step={0.01} className="w-full" placeholder="0.00" />
                      </Form.Item>
                      {!esHonorarios && (
                        <Form.Item label={campoLabel('Sistema previsional')} name="sistema_previsional">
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
                    </div>
                    {puedeGestionarNomina && esHonorarios && (
                      <Form.Item name="tiene_suspension_renta_4ta" valuePropName="checked">
                        <Checkbox>¿Presentó suspensión de retenciones de cuarta categoría?</Checkbox>
                      </Form.Item>
                    )}
                    {puedeGestionarNomina && esAfp && (
                      <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-2 lg:grid-cols-3">
                        <Form.Item label={campoLabel('Administradora AFP')} name="afp_id" rules={[{ required: true, message: 'Requerido' }]}>
                          <Select options={afps.map((afp) => ({ value: afp.id, label: afp.nombre }))} />
                        </Form.Item>
                        <Form.Item label={campoLabel('Tipo de comisión')} name="tipo_comision" rules={[{ required: true, message: 'Requerido' }]}>
                          <Select options={[{ value: 'flujo', label: 'Comisión por flujo' }, { value: 'mixta', label: 'Comisión mixta' }]} />
                        </Form.Item>
                        <Form.Item
                          label={campoLabel('CUSPP')}
                          name="cuspp"
                          rules={[
                            { required: true, message: 'El CUSPP es obligatorio para AFP' },
                            { len: 12, message: 'El CUSPP debe tener exactamente 12 caracteres (requerido por PLAME)' },
                          ]}
                        >
                          <Input placeholder="Código único del SPP (12 caracteres)" maxLength={12} />
                        </Form.Item>
                      </div>
                    )}
                    <SeccionTitulo>Cuenta bancaria</SeccionTitulo>
                    <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-2 lg:grid-cols-3">
                      <Form.Item label={campoLabel('Banco')} name="banco">
                        <Select allowClear placeholder="Selecciona banco" options={BANCO_OPTIONS} />
                      </Form.Item>
                      <Form.Item label={campoLabel('Número de cuenta')} name="numero_cuenta">
                        <Input placeholder="Número de cuenta" />
                      </Form.Item>
                      <Form.Item label={campoLabel('Tipo de cuenta')} name="tipo_cuenta">
                        <Select allowClear placeholder="Selecciona" options={TIPO_CUENTA_OPTIONS} />
                      </Form.Item>
                    </div>
                    <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-2 lg:grid-cols-3">
                      <Form.Item label={campoLabel('Moneda de la cuenta')} name="moneda_cuenta">
                        <Select allowClear placeholder="Selecciona" options={MONEDA_OPTIONS} />
                      </Form.Item>
                      <Form.Item
                        label={campoLabel('CCI (Código de Cuenta Interbancario)')}
                        name="cci"
                        className="sm:col-span-1 lg:col-span-2"
                      >
                        <Input placeholder="20 dígitos" maxLength={20} />
                      </Form.Item>
                    </div>
                  </div>
                ),
              },
              {
                key: 'trabajo',
                forceRender: true,
                label: <span><ClockCircleOutlined /> Información de trabajo</span>,
                children: (
                  <div className="flex flex-col gap-4">
                    <SeccionTitulo>Horario y modalidad</SeccionTitulo>
                    <div className="grid grid-cols-1 gap-x-4 sm:grid-cols-2 lg:grid-cols-3">
                      <Form.Item
                        label={campoLabel('Horario asignado')}
                        name="horario_id"
                        rules={[{ required: !esConfianza && !esPorHora, message: 'Requerido' }]}
                        extra={esPorHora
                          ? 'No aplica a quien cobra por hora: se le paga por las clases que dicta, no por asistencia a un horario.'
                          : esConfianza ? 'Opcional para un trabajador de confianza — puede dejarse sin asignar o conservarse solo como referencia.' : undefined}
                      >
                        <HorarioSelect
                          horarios={horarios}
                          puedeCrear={puedeCrearHorario}
                          onCrearNuevo={() => setHorarioModalOpen(true)}
                        />
                      </Form.Item>
                      <Form.Item
                        label={campoLabel('Modalidad de trabajo')}
                        name="modalidad_trabajo"
                        rules={[{ required: true, message: 'Requerido' }]}
                      >
                        <Select placeholder="Selecciona" options={MODALIDAD_TRABAJO_OPTIONS} />
                      </Form.Item>
                      <Form.Item label={campoLabel('Tolerancia particular (min)')} name="tolerancia_particular_minutos">
                        <InputNumber min={0} className="w-full" placeholder="Usar la del horario" />
                      </Form.Item>
                      {esHorarioRotativo && (
                        <>
                          <Alert
                            type="warning"
                            showIcon
                            className="sm:col-span-2 lg:col-span-3 mb-1"
                            message="Horario rotativo"
                            description="Los días de descanso pueden variar semanalmente. Aquí solo defines cuántos descansos corresponden al colaborador. Las fechas específicas se programarán posteriormente desde Planificación de horarios. Si una fecha llega sin programación, Agento no la considerará automáticamente falta ni descanso; quedará pendiente de clasificación."
                          />
                          <Form.Item
                            label={campoLabel('Días de descanso por semana')}
                            name="dias_descanso_rotativo_por_semana"
                            extra="Cuántos días libres le corresponden por semana (varía por persona)."
                            rules={[{ required: true, message: 'Obligatorio para un horario rotativo' }]}
                          >
                            <InputNumber min={1} max={6} className="w-full" />
                          </Form.Item>
                        </>
                      )}
                    </div>
                  </div>
                ),
              },
            ]}
          />
        </div>
      </Form>
      </ConfigProvider>

      {paso === 2 && calendarioDias.length === 0 && (
        <Alert
          type="info"
          showIcon
          message="Sin calendario inicial"
          description={
            esHorarioRotativo
              ? 'Horario rotativo — las fechas de descanso se planifican después desde Planificación de horarios, nunca al crear el colaborador. Puedes registrarlo directamente.'
              : 'Trabajador de confianza sin horario asignado — no hay un calendario que configurar. Puedes registrar el colaborador directamente.'
          }
        />
      )}
      {paso === 2 && calendarioDias.length > 0 && (
        <CalendarioInicialColaborador
          dias={calendarioDias}
          horario={horarioSeleccionado}
          onCambiarDia={handleCambiarDia}
          onBulkSet={handleBulkSet}
          onRestablecer={handleRestablecer}
        />
      )}

      <HorarioFormModal
        open={horarioModalOpen}
        horario={null}
        onSubmit={handleCrearHorario}
        onCancel={() => setHorarioModalOpen(false)}
        submitting={creandoHorario}
      />
    </Modal>
  );
}
