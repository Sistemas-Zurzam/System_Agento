import {
  ArrowLeftOutlined,
  BankOutlined,
  CalendarOutlined,
  CameraOutlined,
  CheckOutlined,
  ClockCircleOutlined,
  DeleteOutlined,
  DollarOutlined,
  EllipsisOutlined,
  FileOutlined,
  FileTextOutlined,
  PlusOutlined,
  SolutionOutlined,
  UserOutlined,
} from '@ant-design/icons';
import { App, Avatar, Button, Card, ConfigProvider, DatePicker, Dropdown, Empty, Form, Input, InputNumber, Modal, Select, Spin, Table, Tabs, Tag, Upload } from 'antd';
import dayjs from 'dayjs';
import { useEffect, useMemo, useState } from 'react';
import Insignia from '../../../components/Insignia';
import { initialsForName } from '../../../utils/avatarColor';
import { TIPO_CONTRATO_OPTIONS } from '../constants/opciones';
import { useColaboradores } from '../hooks/useColaboradores';
import EditarCalendarioModal from './EditarCalendarioModal';
import EditarHorarioColaboradorModal from './EditarHorarioColaboradorModal';
import EditarColaboradorModal from './EditarColaboradorModal';
import CesarColaboradorModal from './CesarColaboradorModal';
import ReingresoColaboradorModal from './ReingresoColaboradorModal';
import SuspensionRenta4taModal from '../../remuneraciones/components/SuspensionRenta4taModal';
import VerCarnetModal from './VerCarnetModal';

export const DOCUMENTOS_REQUERIDOS = [
  { tipo: 'documento_identidad', nombre: 'Copia de documento de identidad', ayuda: 'PDF, JPG o PNG · ambas caras' },
  { tipo: 'recibo_servicio', nombre: 'Recibo de luz o agua', ayuda: 'PDF, JPG o PNG · sustenta la dirección' },
  { tipo: 'contrato_firmado', nombre: 'Contrato firmado', ayuda: 'PDF, JPG o PNG · máx. 10 MB' },
  { tipo: 'certificado_unico_laboral', nombre: 'Certificado Único Laboral (CUL)', ayuda: 'PDF · se descarga gratis en la web del MTPE' },
  { tipo: 'curriculum_vitae', nombre: 'Currículum vitae (CV)', ayuda: 'PDF, JPG o PNG · máx. 10 MB' },
];

// Pestañas y botones con la marca del rediseño (Figma 105:5765).
const TEMA_FICHA = {
  token: {
    fontFamily: "'Manrope', system-ui, 'Segoe UI', Roboto, sans-serif",
    colorPrimary: '#014693',
    colorBorder: '#d1d5db',
    borderRadius: 6,
  },
  components: {
    Tabs: {
      itemColor: '#374151',
      itemSelectedColor: '#014693',
      itemHoverColor: '#014693',
      inkBarColor: '#014693',
      horizontalItemGutter: 24,
      horizontalItemPadding: '10px 0',
      titleFontSize: 14,
    },
    Button: { controlHeight: 38, fontWeight: 500 },
    Table: { headerBg: '#f9fafb', headerColor: '#374151', headerSplitColor: 'transparent', borderColor: '#d1d5db' },
  },
};

function etiquetaContrato(valor) {
  return TIPO_CONTRATO_OPTIONS.find((opcion) => opcion.value === valor)?.label ?? valor ?? '—';
}

function fecha(fechaValor) {
  return fechaValor ? dayjs(String(fechaValor).slice(0, 10)).format('DD/MM/YYYY') : '—';
}

function tamano(bytes) {
  if (!bytes) return null;
  if (bytes < 1024 * 1024) return `${Math.max(1, Math.round(bytes / 1024))} KB`;
  return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

function capitalizar(texto) {
  return texto ? `${texto.charAt(0).toUpperCase()}${texto.slice(1)}` : texto;
}

function previsionDe(colaborador) {
  if (colaborador.es_honorarios) return 'Sin régimen previsional (4ta categoría)';
  const partes = [colaborador.sistema_previsional?.toUpperCase(), colaborador.tipo_comision && `comisión ${colaborador.tipo_comision}`].filter(Boolean);
  return partes.length ? partes.join(' · ') : null;
}

/** Cuenta enmascarada: solo los 4 últimos dígitos hasta que se pida verla. */
function enmascarar(numero) {
  if (!numero) return null;
  const limpio = String(numero);
  return limpio.length > 4 ? `···${limpio.slice(-4)}` : limpio;
}

function dinero(valor, moneda = 'PEN') {
  if (valor === null || valor === undefined) return '—';
  return new Intl.NumberFormat('es-PE', { style: 'currency', currency: moneda }).format(Number(valor));
}

function antiguedad(fechaIngreso) {
  if (!fechaIngreso) return '—';
  const meses = Math.max(0, dayjs().diff(dayjs(fechaIngreso), 'month'));
  if (meses < 12) return `${meses} ${meses === 1 ? 'mes' : 'meses'}`;
  const anios = Math.floor(meses / 12);
  const resto = meses % 12;
  return resto ? `${anios} a ${resto} m` : `${anios} ${anios === 1 ? 'año' : 'años'}`;
}

function edad(fechaNacimiento) {
  return fechaNacimiento ? `${dayjs().diff(dayjs(fechaNacimiento), 'year')} años` : '—';
}

/** Tarjeta blanca del rediseño: borde gris, radio 8, título de tarjeta 15/23. */
function Tarjeta({ icono, titulo, subtitulo, extra, children, className = '' }) {
  return (
    <section className={`flex flex-col gap-3.5 rounded-lg border border-gray-300 bg-white px-5 pt-4 pb-5 ${className}`}>
      {(titulo || extra) && (
        <div className="flex items-center gap-2">
          {icono && <span className="text-[13px] text-gray-700">{icono}</span>}
          <div className="flex min-w-0 flex-1 flex-col gap-0.5">
            <h3 className="text-[15px] leading-[23px] font-bold text-gray-900">{titulo}</h3>
            {subtitulo && <p className="text-[13px] leading-[18px] text-gray-700">{subtitulo}</p>}
          </div>
          {extra}
        </div>
      )}
      {children}
    </section>
  );
}

/** Etiqueta + valor. Sin valor se muestra apagado y, si hay, con su acción. */
function Dato({ label, children, vacio = '—', accion }) {
  const tieneValor = children !== null && children !== undefined && children !== '';
  return (
    <div className="flex min-w-0 flex-col gap-0.5">
      <p className="text-[13px] leading-[18px] text-gray-700">{label}</p>
      <p className={`text-sm leading-5 font-medium break-words ${tieneValor ? 'text-gray-900' : 'text-gray-500'}`}>{tieneValor ? children : vacio}</p>
      {!tieneValor && accion}
    </div>
  );
}

function Enlace({ onClick, children }) {
  return (
    <button type="button" onClick={onClick} className="w-fit cursor-pointer text-left text-[13px] leading-[18px] text-agento-blue hover:underline">
      {children}
    </button>
  );
}

const TONO_ICONO = {
  brand: 'bg-agento-brand-subtle text-agento-blue',
  success: 'bg-agento-success-bg text-green-600',
  warning: 'bg-amber-100 text-amber-700',
  neutral: 'bg-gray-100 text-gray-700',
};

function Indicador({ icono, tono = 'brand', label, valor, detalle, detalleTono }) {
  return (
    <div className="flex items-center gap-3 rounded-lg border border-gray-300 bg-white px-4 pt-3 pb-4">
      <span className={`flex size-9 shrink-0 items-center justify-center rounded-md text-sm ${TONO_ICONO[tono]}`}>{icono}</span>
      <div className="flex min-w-0 flex-1 flex-col gap-0.5">
        <p className="text-[13px] leading-[18px] text-gray-700">{label}</p>
        <p className="truncate text-[15px] leading-[23px] font-bold text-gray-900">{valor}</p>
        {detalle && <p className={`truncate text-[13px] leading-[18px] ${detalleTono === 'warning' ? 'text-amber-700' : 'text-gray-700'}`}>{detalle}</p>}
      </div>
    </div>
  );
}

function CuentaBancaria({ label, valor, detalle }) {
  const [visible, setVisible] = useState(false);
  if (!valor) return <Dato label={label} vacio="Sin registrar" />;
  const mascara = enmascarar(valor);
  return (
    <div className="flex min-w-0 flex-col gap-0.5">
      <p className="text-[13px] leading-[18px] text-gray-700">{label}</p>
      <p className="text-sm leading-5 font-medium break-all text-gray-900">{[detalle, visible ? valor : mascara].filter(Boolean).join(' · ')}</p>
      {mascara !== valor && <Enlace onClick={() => setVisible((v) => !v)}>{visible ? 'Ocultar' : 'Mostrar'}</Enlace>}
    </div>
  );
}

function Resumen({ colaborador, onEditar }) {
  const documento = `${colaborador.tipo_documento?.toUpperCase() ?? ''} ${colaborador.numero_documento ?? ''}`.trim();
  const nacimiento = colaborador.fecha_nacimiento ? `${fecha(colaborador.fecha_nacimiento)} · ${edad(colaborador.fecha_nacimiento)}` : null;
  const ubicacion = [colaborador.direccion, colaborador.distrito_residencia, colaborador.ciudad_residencia].filter(Boolean).join(', ');
  const contrato = [
    etiquetaContrato(colaborador.tipo_contrato),
    colaborador.fecha_fin_contrato
      ? `${fecha(colaborador.fecha_ingreso)} al ${fecha(colaborador.fecha_fin_contrato)}`
      : colaborador.fecha_ingreso && `desde el ${fecha(colaborador.fecha_ingreso)}`,
  ].filter(Boolean).join(' · ');
  const remuneracion = colaborador.remuneracion;
  const sueldo = remuneracion?.salario != null
    ? [dinero(remuneracion.salario, remuneracion.moneda_salario), remuneracion.periodicidad_pago].filter(Boolean).join(' ')
    : null;
  const modalidad = [capitalizar(colaborador.modalidad_trabajo), colaborador.tolerancia_particular_minutos != null && `tolerancia ${colaborador.tolerancia_particular_minutos} min`].filter(Boolean).join(' · ');
  const cuenta = [colaborador.banco, colaborador.tipo_cuenta, colaborador.moneda_cuenta].filter(Boolean).join(' · ');

  return (
    <div className="flex flex-col gap-4 lg:flex-row lg:items-start">
      <div className="flex min-w-0 flex-1 flex-col gap-4">
        <Tarjeta icono={<UserOutlined />} titulo="Datos personales">
          <div className="grid gap-x-6 gap-y-3.5 sm:grid-cols-2">
            <Dato label="Nombre completo">{colaborador.nombre_completo}</Dato>
            <Dato label="Documento">{documento}</Dato>
            <Dato label="Fecha de nacimiento">{nacimiento}</Dato>
            <Dato label="Celular">{colaborador.celular_colaborador}</Dato>
            <Dato label="Email" vacio="Sin email" accion={onEditar && <Enlace onClick={onEditar}>Agregar email</Enlace>}>{colaborador.email}</Dato>
            <Dato label="Dirección" vacio="Sin dirección">{ubicacion}</Dato>
          </div>
        </Tarjeta>
        <Tarjeta icono={<SolutionOutlined />} titulo="Datos laborales">
          <div className="grid gap-x-6 gap-y-3.5 sm:grid-cols-2">
            <Dato label="Cargo">{colaborador.cargo}</Dato>
            <Dato label="Área y sede">{[colaborador.area?.nombre, colaborador.sede?.nombre].filter(Boolean).join(' · ')}</Dato>
            <Dato label="Tipo de contrato">{contrato}</Dato>
            <Dato label="Régimen laboral">{capitalizar(colaborador.regimen_laboral)}</Dato>
            <Dato label="Tipo de trabajador">{capitalizar(colaborador.tipo_trabajador)}</Dato>
            <Dato label="Empresa">{colaborador.empresa?.nombre_comercial}</Dato>
          </div>
        </Tarjeta>
      </div>
      <div className="flex w-full shrink-0 flex-col gap-4 lg:w-[380px]">
        <Tarjeta icono={<ClockCircleOutlined />} titulo="Horario">
          <Dato label="Horario vigente" vacio={colaborador.es_trabajador_confianza ? 'Sin horario (trabajador de confianza)' : 'Sin horario asignado'}>{colaborador.horario?.nombre}</Dato>
          <Dato label="Modalidad">{modalidad}</Dato>
        </Tarjeta>
        <Tarjeta icono={<DollarOutlined />} titulo="Remuneración">
          <Dato label="Sueldo base" vacio="Sin remuneración registrada">{sueldo}</Dato>
          <Dato label="Previsión">{previsionDe(colaborador)}</Dato>
          <Dato label="Asignación familiar">{colaborador.tiene_hijos_asignacion_familiar ? 'Sí' : 'No'}</Dato>
        </Tarjeta>
        <Tarjeta icono={<BankOutlined />} titulo="Datos bancarios">
          <CuentaBancaria label="Cuenta de haberes" valor={colaborador.numero_cuenta} detalle={cuenta} />
          <CuentaBancaria label="Cuenta CTS" valor={colaborador.cts_cuenta} />
        </Tarjeta>
      </div>
    </div>
  );
}

function HistorialRemunerativo({ colaborador }) {
  const historial = colaborador.historial_remunerativo ?? [];
  return (
    <Tarjeta titulo="Historial remunerativo" subtitulo="Cada cambio de sueldo queda registrado con su fecha de vigencia.">
      {historial.length === 0
        ? <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Sin historial remunerativo" />
        : (
          <Table
            rowKey="id"
            size="middle"
            pagination={false}
            dataSource={historial}
            scroll={{ x: true }}
            className="rounded-md border border-gray-300 [&_.ant-table-thead_th]:!text-xs [&_.ant-table-thead_th]:!font-medium [&_.ant-table-thead_th]:!uppercase"
            columns={[
              { title: 'Vigente desde', dataIndex: 'vigencia_desde', render: (v) => fecha(v) },
              { title: 'Sueldo', dataIndex: 'salario', render: (v, item) => <span className="font-medium text-gray-900">{dinero(v, item.moneda_salario)}</span> },
              { title: 'Periodicidad', dataIndex: 'periodicidad_pago', render: (v) => capitalizar(v) ?? '—' },
              { title: 'Asignación familiar', dataIndex: 'asignacion_familiar', render: (v) => (v ? 'Sí' : 'No') },
            ]}
          />
        )}
    </Tarjeta>
  );
}

function Asistencia() {
  return (
    <Tarjeta titulo="Asistencia">
      <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Aún no hay marcaciones de asistencia registradas para este colaborador." />
    </Tarjeta>
  );
}

function Nominas() {
  return (
    <Tarjeta titulo="Nóminas">
      <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Aún no existen nóminas calculadas para este colaborador." />
    </Tarjeta>
  );
}

/**
 * Agento aún no tiene un módulo de onboarding (Reclutamiento solo deja una
 * tarea de seguimiento al contratar). La pestaña lo dice con honestidad en
 * vez de mostrar tareas que no existen.
 */
function Onboarding({ colaborador }) {
  return (
    <Tarjeta titulo="Onboarding" subtitulo={colaborador.fecha_ingreso ? `Ingresó el ${fecha(colaborador.fecha_ingreso)}` : undefined}>
      <div className="flex flex-col items-center gap-2 rounded-md border border-dashed border-gray-300 px-6 py-10 text-center">
        <span className="flex size-10 items-center justify-center rounded-md bg-agento-brand-subtle text-agento-blue"><CheckOutlined /></span>
        <p className="text-sm leading-5 font-medium text-gray-900">Sin plantilla de onboarding</p>
        <p className="max-w-md text-[13px] leading-[18px] text-gray-700">
          Las tareas de inducción (accesos, equipo, capacitación) todavía no se gestionan en Agento. Si la persona llegó por Selección, su seguimiento aparece como tarea en ese módulo.
        </p>
      </div>
    </Tarjeta>
  );
}

const TIPOS_MOVIMIENTO_VACACIONES = [
  { value: 'devengo_inicial', label: 'Devengo inicial', color: 'blue' },
  { value: 'goce', label: 'Goce', color: 'orange' },
  { value: 'pago', label: 'Pago', color: 'red' },
  { value: 'ajuste', label: 'Ajuste', color: 'purple' },
];

/**
 * Kardex de ajustes vacacionales manuales — la única forma de registrar
 * saldos que no se derivan de asistencia (devengo inicial al migrar de otro
 * sistema, goces/pagos ya liquidados fuera de Agento). Estos movimientos
 * alimentan directamente el cálculo de "Vacaciones pendientes y truncas" de
 * la liquidación por cese (VacacionMovimiento en el backend).
 */
function Vacaciones({ colaborador, listarVacacionMovimientos, crearVacacionMovimiento, eliminarVacacionMovimiento }) {
  const { message, modal } = App.useApp();
  const [form] = Form.useForm();
  const [movimientos, setMovimientos] = useState([]);
  const [loading, setLoading] = useState(true);
  const [modalOpen, setModalOpen] = useState(false);
  const [guardando, setGuardando] = useState(false);

  const cargar = () => {
    setLoading(true);
    listarVacacionMovimientos(colaborador.id).then(setMovimientos).finally(() => setLoading(false));
  };

  useEffect(cargar, [colaborador.id]); // eslint-disable-line react-hooks/exhaustive-deps

  const guardar = async (values) => {
    setGuardando(true);
    try {
      await crearVacacionMovimiento(colaborador.id, { ...values, fecha: values.fecha.format('YYYY-MM-DD') });
      message.success('Movimiento registrado correctamente');
      setModalOpen(false);
      form.resetFields();
      cargar();
    } catch (error) {
      const errors = error.response?.data?.errors;
      message.error(errors ? Object.values(errors)[0]?.[0] : error.response?.data?.message ?? 'No se pudo registrar el movimiento');
    } finally {
      setGuardando(false);
    }
  };

  const eliminar = (movimiento) => {
    modal.confirm({
      title: 'Eliminar movimiento',
      content: `¿Eliminar el ajuste de ${movimiento.dias} día(s) del ${dayjs(movimiento.fecha).format('DD/MM/YYYY')}?`,
      okText: 'Eliminar', okButtonProps: { danger: true },
      onOk: async () => {
        await eliminarVacacionMovimiento(colaborador.id, movimiento.id);
        message.success('Movimiento eliminado');
        cargar();
      },
    });
  };

  const columns = [
    { title: 'Fecha', dataIndex: 'fecha', render: (v) => fecha(v) },
    { title: 'Tipo', dataIndex: 'tipo', render: (v) => {
      const opcion = TIPOS_MOVIMIENTO_VACACIONES.find((o) => o.value === v);
      return <Tag color={opcion?.color}>{opcion?.label ?? v}</Tag>;
    } },
    { title: 'Días', dataIndex: 'dias', render: (v) => <span className={Number(v) < 0 ? 'text-red-500' : 'text-green-600'}>{Number(v) > 0 ? '+' : ''}{Number(v)}</span> },
    { title: 'Descripción', dataIndex: 'descripcion' },
    { title: '', render: (_, m) => colaborador.activo && <Button size="small" danger type="text" icon={<DeleteOutlined />} onClick={() => eliminar(m)} /> },
  ];

  return <Tarjeta
    titulo="Vacaciones"
    subtitulo="Kardex de ajustes vacacionales: alimenta el cálculo de vacaciones truncas al momento del cese."
    extra={colaborador.activo && <Button icon={<PlusOutlined />} onClick={() => setModalOpen(true)}>Registrar ajuste</Button>}
  >
    <Table rowKey="id" size="middle" loading={loading} dataSource={movimientos} columns={columns} pagination={false} scroll={{ x: true }} locale={{ emptyText: 'Sin movimientos registrados' }} className="rounded-md border border-gray-300 [&_.ant-table-thead_th]:!text-xs [&_.ant-table-thead_th]:!font-medium [&_.ant-table-thead_th]:!uppercase" />

    <Modal title="Registrar ajuste vacacional" open={modalOpen} onCancel={() => setModalOpen(false)} onOk={() => form.submit()} okText="Registrar" confirmLoading={guardando} destroyOnHidden centered>
      <Form form={form} layout="vertical" onFinish={guardar} initialValues={{ tipo: 'ajuste' }}>
        <Form.Item label="Fecha" name="fecha" rules={[{ required: true, message: 'Selecciona la fecha' }]}>
          <DatePicker className="w-full" format="DD/MM/YYYY" maxDate={dayjs()} />
        </Form.Item>
        <Form.Item label="Tipo" name="tipo" rules={[{ required: true }]}>
          <Select options={TIPOS_MOVIMIENTO_VACACIONES.map(({ value, label }) => ({ value, label }))} />
        </Form.Item>
        <Form.Item label="Días (positivo suma saldo, negativo lo reduce)" name="dias" rules={[{ required: true, message: 'Ingresa los días' }, { validator: (_, v) => (v === 0 ? Promise.reject('Los días no pueden ser 0') : Promise.resolve()) }]}>
          <InputNumber className="w-full" step={0.5} />
        </Form.Item>
        <Form.Item label="Descripción" name="descripcion" rules={[{ required: true, message: 'Indica el motivo del ajuste' }]}>
          <Input.TextArea rows={2} maxLength={255} showCount />
        </Form.Item>
      </Form>
    </Modal>
  </Tarjeta>;
}

export function Legajo({ colaborador, subiendo, viendo, onImportar, onVer, soloLectura = false }) {
  const cargados = colaborador.documentos ?? [];
  const totalCargados = DOCUMENTOS_REQUERIDOS.filter(({ tipo }) => cargados.some((documento) => documento.tipo === tipo)).length;
  const porcentaje = Math.round((totalCargados / DOCUMENTOS_REQUERIDOS.length) * 100);

  const completo = totalCargados === DOCUMENTOS_REQUERIDOS.length;

  return <Tarjeta
    titulo="Documentos del legajo"
    subtitulo={`${totalCargados} de ${DOCUMENTOS_REQUERIDOS.length} subidos · PDF, JPG, PNG o WEBP, máx. 10 MB por archivo.`}
  >
    <div className="h-2 overflow-hidden rounded bg-gray-100" role="progressbar" aria-valuenow={porcentaje} aria-valuemin={0} aria-valuemax={100} aria-label="Avance del legajo">
      <div className={`h-2 rounded ${completo ? 'bg-green-600' : 'bg-amber-700'}`} style={{ width: `${porcentaje}%` }} />
    </div>
    {DOCUMENTOS_REQUERIDOS.map(({ tipo, nombre, ayuda }) => {
      const documento = cargados.find((item) => item.tipo === tipo);
      const subirBoton = (texto, tipoBoton) => (
        <Upload accept=".pdf,.jpg,.jpeg,.png,.webp" showUploadList={false} beforeUpload={(archivo) => { onImportar(tipo, archivo); return false; }}>
          <Button type={tipoBoton} loading={subiendo === tipo}>{texto}</Button>
        </Upload>
      );
      return (
        <div key={tipo} className={`flex flex-wrap items-center gap-3 rounded-md border border-gray-300 bg-white px-3.5 py-3 ${documento ? '' : 'border-dashed'}`}>
          <span className={`flex size-9 shrink-0 items-center justify-center rounded-md text-sm ${documento ? 'bg-agento-success-bg text-green-600' : 'bg-agento-brand-subtle text-agento-blue'}`}>
            {documento ? <CheckOutlined /> : <FileOutlined />}
          </span>
          <div className="flex min-w-0 flex-1 flex-col gap-0.5">
            <p className="text-sm leading-5 font-medium text-gray-900">{nombre}</p>
            <p className="truncate text-[13px] leading-[18px] text-gray-700">
              {documento
                ? [documento.created_at && `Subido el ${fecha(documento.created_at)}`, tamano(documento.tamano_bytes)].filter(Boolean).join(' · ') || documento.nombre_original
                : ayuda}
            </p>
          </div>
          {!soloLectura && (documento
            ? <div className="flex items-center gap-1">
              <Button type="text" className="!text-agento-blue" loading={viendo === documento.id} onClick={() => onVer(documento)}>Ver</Button>
              {subirBoton('Reemplazar', 'text')}
            </div>
            : subirBoton('Subir', 'default'))}
        </div>
      );
    })}
  </Tarjeta>;
}

export default function FichaColaborador({ colaboradorId, user, onVolver }) {
  const { message, modal } = App.useApp();
  const {
    fetchColaborador, actualizarCalendario, actualizarHorario,
    actualizarColaborador, actualizarConfiguracionNomina, actualizarRemuneracion, cesarColaborador, reactivarColaborador, registrarReingreso, confirmarSuspensionRenta4ta, eliminarColaborador, subirDocumento, verDocumento,
    subirFotoPerfil, fetchFotoPerfil, listarVacacionMovimientos, crearVacacionMovimiento, eliminarVacacionMovimiento,
  } = useColaboradores();
  const [colaborador, setColaborador] = useState(null);
  const [loading, setLoading] = useState(true);
  const [fotoUrl, setFotoUrl] = useState(null);
  const [subiendoFoto, setSubiendoFoto] = useState(false);
  const [calendarioOpen, setCalendarioOpen] = useState(false);
  const [guardandoCalendario, setGuardandoCalendario] = useState(false);
  const [horarioOpen, setHorarioOpen] = useState(false);
  const [guardandoHorario, setGuardandoHorario] = useState(false);
  const [editarOpen, setEditarOpen] = useState(false);
  const [guardandoEdicion, setGuardandoEdicion] = useState(false);
  const [ceseOpen, setCeseOpen] = useState(false);
  const [guardandoCese, setGuardandoCese] = useState(false);
  const [suspensionOpen, setSuspensionOpen] = useState(false);
  const [guardandoSuspension, setGuardandoSuspension] = useState(false);
  const [reingresoOpen, setReingresoOpen] = useState(false);
  const [guardandoReingreso, setGuardandoReingreso] = useState(false);
  const [subiendoDocumento, setSubiendoDocumento] = useState(null);
  const [viendoDocumento, setViendoDocumento] = useState(null);
  const [documentoVista, setDocumentoVista] = useState(null);
  const [carnetOpen, setCarnetOpen] = useState(false);

  useEffect(() => {
    setLoading(true);
    setFotoUrl(null);
    fetchColaborador(colaboradorId)
      .then(setColaborador)
      .catch(() => setColaborador(null))
      .finally(() => setLoading(false));
  }, [colaboradorId, fetchColaborador]);

  useEffect(() => {
    if (!colaborador?.documentos?.some((d) => d.tipo === 'foto_perfil')) return;
    let cancelado = false;
    fetchFotoPerfil(colaborador.id).then((blob) => {
      if (!cancelado && blob) setFotoUrl(URL.createObjectURL(blob));
    });
    return () => { cancelado = true; };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [colaborador?.id]);

  useEffect(() => () => { if (fotoUrl) URL.revokeObjectURL(fotoUrl); }, [fotoUrl]);

  const subirFoto = async (archivo) => {
    setSubiendoFoto(true);
    try {
      const actualizado = await subirFotoPerfil(colaborador.id, archivo);
      setColaborador(actualizado);
      const blob = await fetchFotoPerfil(colaborador.id);
      setFotoUrl(blob ? URL.createObjectURL(blob) : null);
      message.success('Foto de perfil actualizada correctamente');
    } catch {
      message.error('No se pudo subir la foto de perfil');
    } finally {
      setSubiendoFoto(false);
    }
    return false;
  };

  const importarDocumento = async (tipo, archivo) => {
    setSubiendoDocumento(tipo);
    try {
      const actualizado = await subirDocumento(colaborador.id, tipo, archivo);
      setColaborador(actualizado);
      message.success('Documento cargado correctamente');
    } catch (error) {
      const errors = error.response?.data?.errors;
      message.error(errors ? Object.values(errors)[0]?.[0] : error.response?.data?.message ?? 'No se pudo cargar el documento');
    } finally {
      setSubiendoDocumento(null);
    }
  };

  const abrirDocumento = async (documento) => {
    setViendoDocumento(documento.id);
    try {
      const archivo = await verDocumento(colaborador.id, documento.id);
      const url = URL.createObjectURL(archivo);
      setDocumentoVista({
        url,
        nombre: documento.nombre_original,
        mimeType: documento.mime_type || archivo.type,
      });
    } catch {
      message.error('No se pudo abrir el documento');
    } finally {
      setViendoDocumento(null);
    }
  };

  const cerrarDocumento = () => {
    // La foto de perfil reutiliza este mismo visor, pero su URL la maneja
    // el otro efecto (se revoca cuando cambia o se sube una nueva) — acá
    // NUNCA hay que revocarla, o el avatar se quedaría con una imagen rota.
    if (documentoVista?.url && documentoVista.url !== fotoUrl) URL.revokeObjectURL(documentoVista.url);
    setDocumentoVista(null);
  };

  const documentosCargados = colaborador
    ? DOCUMENTOS_REQUERIDOS.filter(({ tipo }) => (colaborador.documentos ?? []).some((d) => d.tipo === tipo)).length
    : 0;
  const esNuevo = Boolean(colaborador?.activo && colaborador?.fecha_ingreso && dayjs().diff(dayjs(colaborador.fecha_ingreso), 'day') <= 30);

  const tabs = useMemo(() => colaborador ? [
    { key: 'resumen', label: 'Resumen', children: <Resumen colaborador={colaborador} onEditar={() => setEditarOpen(true)} /> },
    {
      key: 'legajo',
      label: <span className="flex items-center gap-1.5">Legajo <Insignia tono={documentosCargados === DOCUMENTOS_REQUERIDOS.length ? 'success' : 'warning'}>{documentosCargados}/{DOCUMENTOS_REQUERIDOS.length}</Insignia></span>,
      children: <Legajo colaborador={colaborador} subiendo={subiendoDocumento} viendo={viendoDocumento} onImportar={importarDocumento} onVer={abrirDocumento} />,
    },
    {
      key: 'onboarding',
      label: <span className="flex items-center gap-1.5">Onboarding {esNuevo && <Insignia tono="brand">Nuevo</Insignia>}</span>,
      children: <Onboarding colaborador={colaborador} />,
    },
    { key: 'remuneraciones', label: 'Historial remunerativo', children: <HistorialRemunerativo colaborador={colaborador} /> },
    { key: 'asistencia', label: 'Asistencia', children: <Asistencia /> },
    { key: 'nominas', label: 'Nóminas', children: <Nominas /> },
    { key: 'vacaciones', label: 'Vacaciones', children: <Vacaciones colaborador={colaborador} listarVacacionMovimientos={listarVacacionMovimientos} crearVacacionMovimiento={crearVacacionMovimiento} eliminarVacacionMovimiento={eliminarVacacionMovimiento} /> },
    // eslint-disable-next-line react-hooks/exhaustive-deps
  ] : [], [colaborador, subiendoDocumento, viendoDocumento, documentosCargados, esNuevo]);

  const guardarCalendario = async (dias) => {
    setGuardandoCalendario(true);
    try {
      const actualizado = await actualizarCalendario(colaborador.id, dias);
      setColaborador(actualizado);
      setCalendarioOpen(false);
      message.success('Calendario actualizado correctamente');
    } catch (error) {
      message.error(error.response?.data?.message ?? 'No se pudo actualizar el calendario');
    } finally {
      setGuardandoCalendario(false);
    }
  };

  /**
   * Fase 4C — si el cambio de horario afectaría fechas planificadas a mano
   * o con origen histórico desconocido, el backend NO aplica nada todavía:
   * responde 409 con el detalle exacto (nunca se confía en una
   * confirmación puramente de frontend). Acá se traduce ese detalle a
   * lenguaje llano (nunca "origen"/"NULL"/nombres de columna) y, si RR.HH.
   * confirma, se reenvía con la intención explícita que el backend exige.
   */
  const confirmarPlanificacionExistente = (datosHorario, impacto) => {
    const partes = [
      impacto.resultados_procesados > 0 ? `${impacto.resultados_procesados} día(s) con asistencia ya calculada se reprocesarán con el nuevo horario. Las marcaciones originales se conservarán.` : null,
      impacto.automaticas > 0 ? `${impacto.automaticas} fecha(s) generadas automáticamente por el horario anterior se recalcularán con el horario nuevo.` : null,
      impacto.humanas > 0 ? `${impacto.humanas} fecha(s) planificadas manualmente se conservarán tal cual, sin tocarlas.` : null,
      impacto.legacy > 0 ? `${impacto.legacy} fecha(s) históricas (de antes de este control) se conservarán tal cual, sin tocarlas.` : null,
    ].filter(Boolean);

    modal.confirm({
      title: 'Confirmar corrección del horario y la asistencia',
      content: (
        <div>
          <ul className="list-disc pl-4">
            {partes.map((parte, indice) => <li key={indice}>{parte}</li>)}
          </ul>
          <p className="mt-2">Las decisiones manuales o históricas se conservan. Si la planilla ya fue calculada, quedará señalada para revisión y recálculo; una planilla pagada no se modifica automáticamente. Revisa también las incidencias y horas extra después del reprocesamiento. ¿Deseas continuar?</p>
        </div>
      ),
      okText: 'Continuar',
      cancelText: 'Cancelar',
      onOk: async () => {
        setGuardandoHorario(true);
        try {
          const actualizado = await actualizarHorario(colaborador.id, { ...datosHorario, confirmar_planificacion_existente: true, confirmar_reproceso_asistencia: true });
          setColaborador(actualizado);
          setHorarioOpen(false);
          message.success('Horario actualizado correctamente');
        } catch (error) {
          message.error(error.response?.data?.message ?? 'No se pudo actualizar el horario');
        } finally {
          setGuardandoHorario(false);
        }
      },
    });
  };

  const guardarHorario = (values) => {
    const { horario_nombre: horarioNombre, ...datosHorario } = values;

    modal.confirm({
      title: 'Confirmar cambio de horario',
      content: `¿Confirmas asignar el horario "${horarioNombre}" a ${colaborador?.nombre_completo} a partir del ${dayjs(datosHorario.vigencia_desde).format('DD/MM/YYYY')}? Esto cambia cómo se procesa su asistencia desde esa fecha en adelante.`,
      okText: 'Confirmar cambio',
      cancelText: 'Cancelar',
      onOk: async () => {
        setGuardandoHorario(true);
        try {
          const actualizado = await actualizarHorario(colaborador.id, datosHorario);
          setColaborador(actualizado);
          setHorarioOpen(false);
          message.success('Horario actualizado correctamente');
        } catch (error) {
          if (error.response?.status === 409 && error.response?.data?.requiere_confirmacion) {
            confirmarPlanificacionExistente(datosHorario, error.response.data.impacto);
            return;
          }
          message.error(error.response?.data?.message ?? 'No se pudo actualizar el horario');
        } finally {
          setGuardandoHorario(false);
        }
      },
    });
  };

  /**
   * onGuardar(datosBasicos, remuneracion, previsional) — EditarColaboradorModal
   * decide si `remuneracion` viene o no según si el usuario realmente tocó
   * el sueldo/moneda/periodicidad/asignación familiar (comparado contra lo
   * que ya estaba cargado). Si no viene, NO se toca colaborador_remuneraciones
   * — no tiene sentido crear una fila de historial cuando nada cambió.
   *
   * V3 P4/P5 — `previsional` (CUSPP/AFP/tipo de comisión/suspensión de 4ta)
   * viaja al MISMO endpoint que ya usa ConfiguracionNominaModal
   * (actualizarConfiguracionNomina) — nunca se reimplementa esa validación
   * acá. Viene null si el usuario no tiene permiso de nómina (la pestaña ni
   * se mostró).
   */
  const guardarEdicion = async (values, remuneracion, previsional) => {
    setGuardandoEdicion(true);
    try {
      let actualizado = await actualizarColaborador(colaborador.id, values);

      if (previsional) {
        try {
          actualizado = await actualizarConfiguracionNomina(colaborador.id, previsional);
        } catch (error) {
          setColaborador(actualizado);
          message.warning(error.response?.data?.message ?? 'Los datos básicos se guardaron, pero no se pudo actualizar la configuración previsional.');
        }
      }

      if (remuneracion) {
        try {
          actualizado = await actualizarRemuneracion(colaborador.id, remuneracion);
        } catch (error) {
          setColaborador(actualizado);
          setEditarOpen(false);
          message.warning(
            error.response?.data?.errors?.vigencia_desde?.[0] ??
              error.response?.data?.message ??
              'Los datos se guardaron, pero no se pudo actualizar la remuneración.',
          );
          return;
        }
      }

      setColaborador(actualizado);
      setEditarOpen(false);
      message.success('Colaborador actualizado correctamente');
    } catch (error) {
      const errors = error.response?.data?.errors;
      message.error(errors ? Object.values(errors)[0]?.[0] : error.response?.data?.message ?? 'No se pudo actualizar el colaborador');
    } finally {
      setGuardandoEdicion(false);
    }
  };

  const guardarCese = async (values) => {
    setGuardandoCese(true);
    try {
      const actualizado = await cesarColaborador(colaborador.id, values);
      setColaborador(actualizado);
      setCeseOpen(false);
      message.success('Cese registrado correctamente');
    } catch (error) {
      const errors = error.response?.data?.errors;
      message.error(errors ? Object.values(errors)[0]?.[0] : error.response?.data?.message ?? 'No se pudo registrar el cese');
    } finally {
      setGuardandoCese(false);
    }
  };

  const confirmarEliminacion = () => modal.confirm({
    title: 'Eliminar colaborador',
    content: `¿Confirmas la eliminación de ${colaborador.nombre_completo}? El registro dejará de aparecer, pero su historial se conservará.`,
    okText: 'Eliminar',
    cancelText: 'Cancelar',
    okButtonProps: { danger: true },
    onOk: async () => {
      await eliminarColaborador(colaborador.id);
      message.success('Colaborador eliminado correctamente');
      onVolver();
    },
  });

  const anioActual = dayjs().year();
  const guardarSuspension = async (presento) => {
    setGuardandoSuspension(true);
    try {
      const actualizado = await confirmarSuspensionRenta4ta(colaborador.id, anioActual, presento);
      setColaborador(actualizado);
      setSuspensionOpen(false);
      message.success('Suspensión de 4ta confirmada. Si su boleta del mes ya está calculada, recalcúlala desde Remuneraciones.');
    } catch (error) {
      const errors = error.response?.data?.errors;
      message.error(errors ? Object.values(errors)[0]?.[0] : error.response?.data?.message ?? 'No se pudo guardar la confirmación');
    } finally {
      setGuardandoSuspension(false);
    }
  };

  const guardarReingreso = async (values) => {
    setGuardandoReingreso(true);
    try {
      const actualizado = await registrarReingreso(colaborador.id, values);
      setColaborador(actualizado);
      setReingresoOpen(false);
      message.success('Reingreso registrado. Revisa sus datos previsionales y bancarios en la ficha.');
    } catch (error) {
      const errors = error.response?.data?.errors;
      message.error(errors ? Object.values(errors)[0]?.[0] : error.response?.data?.message ?? 'No se pudo registrar el reingreso');
    } finally {
      setGuardandoReingreso(false);
    }
  };

  // Revertir cese: solo para un cese registrado POR ERROR (borra el cese y
  // conserva la fecha de ingreso original). Un reingreso real es otro flujo.
  const confirmarReactivacion = () => {
    let motivo = '';
    modal.confirm({
      title: 'Revertir cese registrado por error',
      content: <div>
        <p className="mb-2 text-sm text-gray-600">Usa esta opción solo si el cese se registró por error: se borra el cese y el colaborador continúa con su fecha de ingreso original. Si la persona volvió a trabajar después de su cese, usa «Registrar reingreso».</p>
        <Input.TextArea rows={3} placeholder="Motivo de la reversión" onChange={(e) => { motivo = e.target.value; }} />
      </div>,
      okText: 'Revertir cese',
      onOk: async () => {
        if (!motivo.trim()) { message.warning('Ingresa el motivo de la reversión'); throw new Error('motivo requerido'); }
        try {
          const actualizado = await reactivarColaborador(colaborador.id, motivo.trim());
          setColaborador(actualizado);
          message.success('Cese revertido. Ahora puedes cambiar su contrato a RH.');
        } catch (error) {
          const errors = error.response?.data?.errors;
          message.error(errors ? Object.values(errors)[0]?.[0] : error.response?.data?.message ?? 'No se pudo reactivar al colaborador');
          throw error;
        }
      },
    });
  };

  if (loading) return <div className="flex min-h-96 items-center justify-center"><Spin size="large" /></div>;
  if (!colaborador) return <Empty description="No se pudo cargar el colaborador"><Button onClick={onVolver}>Volver</Button></Empty>;

  const subtitulo = [colaborador.cargo, colaborador.area?.nombre, colaborador.sede?.nombre, colaborador.empresa?.nombre_comercial, colaborador.legajo].filter(Boolean).join(' · ');
  const estado = colaborador.eliminado
    ? { texto: 'Eliminado', tono: 'neutral' }
    : colaborador.activo
      ? { texto: 'Activo', tono: 'success' }
      : { texto: colaborador.fecha_cese ? `Cesado el ${fecha(colaborador.fecha_cese)}` : 'Inactivo', tono: 'neutral' };

  // Fin de contrato: indeterminado si no hay fecha; ámbar a 30 días o menos.
  const diasFin = colaborador.fecha_fin_contrato ? dayjs(colaborador.fecha_fin_contrato).startOf('day').diff(dayjs().startOf('day'), 'day') : null;
  const finContrato = colaborador.fecha_fin_contrato
    ? {
      valor: fecha(colaborador.fecha_fin_contrato),
      detalle: diasFin < 0 ? `Venció hace ${Math.abs(diasFin)} ${Math.abs(diasFin) === 1 ? 'día' : 'días'}` : diasFin === 0 ? 'Vence hoy' : `Vence en ${diasFin} ${diasFin === 1 ? 'día' : 'días'}`,
      tono: colaborador.activo && diasFin <= 30 ? 'warning' : undefined,
    }
    : { valor: 'Indeterminado', detalle: 'Sin fecha de término', tono: undefined };
  const documentosPendientes = DOCUMENTOS_REQUERIDOS.length - documentosCargados;

  const accionesMas = [
    { key: 'calendario', label: 'Ver calendario', onClick: () => setCalendarioOpen(true) },
    { type: 'divider' },
    ...(colaborador.activo
      ? [{ key: 'cese', label: <span className="text-amber-700">Registrar cese…</span>, onClick: () => setCeseOpen(true) }]
      : [
        { key: 'reingreso', label: 'Registrar reingreso…', onClick: () => setReingresoOpen(true) },
        { key: 'revertir', label: 'Revertir cese registrado por error…', onClick: confirmarReactivacion },
      ]),
    { type: 'divider' },
    { key: 'eliminar', label: 'Eliminar registro…', danger: true, onClick: confirmarEliminacion },
  ];

  return <ConfigProvider theme={TEMA_FICHA}><div className="flex flex-col gap-4 font-manrope">
    <button type="button" onClick={onVolver} className="flex w-fit cursor-pointer items-center gap-1.5 text-sm leading-5 font-medium text-agento-blue hover:underline">
      <ArrowLeftOutlined className="text-[11px]" /> Personas
    </button>

    {/* Encabezado: identidad y acciones (Figma 105:6096) */}
    <div className="rounded-lg border border-gray-300 bg-white px-5 pt-4 pb-5">
      <div className="flex flex-col gap-4 lg:flex-row lg:items-center">
        <div className="flex min-w-0 flex-1 items-center gap-4">
          <div className="relative shrink-0">
            <Avatar
              size={64}
              src={fotoUrl}
              onClick={() => fotoUrl && setDocumentoVista({ url: fotoUrl, nombre: 'Foto de perfil', mimeType: 'image/webp' })}
              className={`!bg-agento-brand-subtle text-lg font-bold !text-agento-blue ${fotoUrl ? 'cursor-pointer' : ''}`}
            >
              {initialsForName(colaborador.nombre_completo)}
            </Avatar>
            <Upload accept="image/jpeg,image/png,image/webp" showUploadList={false} beforeUpload={subirFoto}>
              <Button
                shape="circle"
                size="small"
                icon={<CameraOutlined />}
                loading={subiendoFoto}
                className="!absolute -right-1 -bottom-1 shadow-sm"
                aria-label="Cambiar foto de perfil"
                title="Foto de perfil (opcional)"
              />
            </Upload>
          </div>
          <div className="flex min-w-0 flex-1 flex-col gap-1.5">
            <div className="flex flex-wrap items-center gap-2.5">
              <h1 className="text-[22px] leading-[30px] font-bold text-gray-900 sm:text-[26px] sm:leading-[34px]">{colaborador.nombre_completo}</h1>
              <Insignia tono={estado.tono}>{estado.texto}</Insignia>
              <Insignia tono="info">{etiquetaContrato(colaborador.tipo_contrato)}</Insignia>
              {colaborador.es_trabajador_confianza && (
                <span title="No se le descuenta por faltas/tardanzas ni se le paga horas extra"><Insignia tono="warning">Trabajador de confianza</Insignia></span>
              )}
            </div>
            <p className="text-sm leading-5 text-gray-700">{subtitulo}</p>
          </div>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <Button onClick={() => setHorarioOpen(true)}>Horario</Button>
          <Button onClick={() => setCarnetOpen(true)}>Carnet</Button>
          <Button type="primary" onClick={() => setEditarOpen(true)}>Editar datos</Button>
          <Dropdown menu={{ items: accionesMas }} trigger={['click']} placement="bottomRight">
            <Button icon={<EllipsisOutlined />} aria-label="Más acciones" />
          </Dropdown>
        </div>
      </div>
    </div>

    {/* Indicadores (Figma 105:6117) */}
    <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
      <Indicador icono={<ClockCircleOutlined />} label="Antigüedad" valor={antiguedad(colaborador.fecha_ingreso)} detalle={colaborador.fecha_ingreso ? `Desde el ${fecha(colaborador.fecha_ingreso)}` : null} />
      <Indicador
        icono={<DollarOutlined />}
        tono="success"
        label="Sueldo base"
        valor={dinero(colaborador.remuneracion?.salario, colaborador.remuneracion?.moneda_salario)}
        detalle={[capitalizar(colaborador.remuneracion?.periodicidad_pago), colaborador.es_honorarios ? null : colaborador.sistema_previsional?.toUpperCase()].filter(Boolean).join(' · ') || null}
      />
      <Indicador icono={<CalendarOutlined />} tono={finContrato.tono === 'warning' ? 'warning' : 'neutral'} label="Fin de contrato" valor={finContrato.valor} detalle={finContrato.detalle} detalleTono={finContrato.tono} />
      <Indicador
        icono={<FileTextOutlined />}
        tono={documentosPendientes > 0 ? 'warning' : 'success'}
        label="Legajo"
        valor={`${documentosCargados} de ${DOCUMENTOS_REQUERIDOS.length}`}
        detalle={documentosPendientes > 0 ? `${documentosPendientes} ${documentosPendientes === 1 ? 'documento pendiente' : 'documentos pendientes'}` : 'Completo'}
      />
    </div>

    {colaborador.es_honorarios && (
      <Card
        size="small"
        title="Suspensión de retenciones de 4ta categoría"
        extra={!(colaborador.suspensiones_renta_4ta ?? []).some((s) => s.anio === anioActual) && (
          <Button size="small" type="primary" onClick={() => setSuspensionOpen(true)}>Confirmar {anioActual}</Button>
        )}
      >
        {(colaborador.suspensiones_renta_4ta ?? []).length === 0
          ? <p className="text-sm text-amber-700">Aún no se confirmó si presentó la constancia de suspensión para ningún año.</p>
          : <div className="flex flex-wrap gap-2">
            {colaborador.suspensiones_renta_4ta.map((s) => (
              <Tag key={s.anio} color={s.presento ? 'green' : 'default'}>
                {s.anio}: {s.presento ? 'presentó constancia' : 'no presentó'}
              </Tag>
            ))}
          </div>}
      </Card>
    )}
    {colaborador.vinculos_anteriores?.length > 0 && (
      <Card size="small" title="Vínculos laborales anteriores">
        <Table
          size="small"
          rowKey="id"
          pagination={false}
          dataSource={colaborador.vinculos_anteriores}
          scroll={{ x: true }}
          columns={[
            { title: 'Ingreso', dataIndex: 'fecha_ingreso', render: (v) => (v ? dayjs(v).format('DD/MM/YYYY') : '—') },
            { title: 'Cese', dataIndex: 'fecha_cese', render: (v) => (v ? dayjs(v).format('DD/MM/YYYY') : '—') },
            { title: 'Cargo', dataIndex: 'cargo', render: (v) => v ?? '—' },
            { title: 'Motivo del cese', dataIndex: 'motivo_cese', render: (v) => v ?? '—' },
            { title: 'Reingresó', dataIndex: 'reingreso_fecha', render: (v) => (v ? dayjs(v).format('DD/MM/YYYY') : '—') },
          ]}
        />
      </Card>
    )}
    <Tabs items={tabs} className="[&_.ant-tabs-nav]:!mb-4 [&_.ant-tabs-nav::before]:!border-gray-300" />
    <EditarHorarioColaboradorModal open={horarioOpen} colaborador={colaborador} submitting={guardandoHorario} onGuardar={guardarHorario} onCancel={() => setHorarioOpen(false)} />
    <EditarCalendarioModal open={calendarioOpen} colaborador={colaborador} submitting={guardandoCalendario} onGuardar={guardarCalendario} onCancel={() => setCalendarioOpen(false)} />
    <EditarColaboradorModal open={editarOpen} colaborador={colaborador} user={user} submitting={guardandoEdicion} onGuardar={guardarEdicion} onCancel={() => setEditarOpen(false)} />
    <CesarColaboradorModal open={ceseOpen} colaborador={colaborador} submitting={guardandoCese} onGuardar={guardarCese} onCancel={() => setCeseOpen(false)} />
    <SuspensionRenta4taModal open={suspensionOpen} colaborador={colaborador} anio={anioActual} recalcula={false} submitting={guardandoSuspension} onConfirmar={guardarSuspension} onCancel={() => setSuspensionOpen(false)} />
    <ReingresoColaboradorModal open={reingresoOpen} colaborador={colaborador} submitting={guardandoReingreso} onGuardar={guardarReingreso} onCancel={() => setReingresoOpen(false)} />
    <VerCarnetModal colaborador={carnetOpen ? colaborador : null} onClose={() => setCarnetOpen(false)} />
    <Modal title={documentoVista?.nombre ?? 'Ver documento'} open={Boolean(documentoVista)} onCancel={cerrarDocumento} footer={null} width={{ xs: '95%', sm: '90%', lg: 900 }} centered destroyOnHidden>
      {documentoVista?.mimeType?.startsWith('image/') ? (
        <div className="flex max-h-[72vh] justify-center overflow-auto rounded-lg bg-gray-50 p-3">
          <img src={documentoVista.url} alt={documentoVista.nombre} className="max-w-full object-contain" />
        </div>
      ) : documentoVista ? (
        <iframe title={documentoVista.nombre} src={documentoVista.url} className="h-[72vh] w-full rounded-lg border border-gray-200" />
      ) : null}
    </Modal>
  </div></ConfigProvider>;
}
