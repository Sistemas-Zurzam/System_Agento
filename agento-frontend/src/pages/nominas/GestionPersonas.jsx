import {
  ClockCircleOutlined,
  DownOutlined,
  DownloadOutlined,
  EllipsisOutlined,
  SearchOutlined,
  UndoOutlined,
  UploadOutlined,
  UserDeleteOutlined,
  UserOutlined,
} from '@ant-design/icons';
import { Alert, App, Button, ConfigProvider, Dropdown, Input, Pagination, Select, Skeleton, Table } from 'antd';
import Insignia from '../../components/Insignia';
import dayjs from 'dayjs';
import { useEffect, useMemo, useState } from 'react';
import { useAreas } from '../../modules/configuracion/hooks/useAreas';
import GestionHorarios from '../../modules/asistencia/pages/GestionHorarios';
import ImportarColaboradoresModal from '../../modules/personas/components/ImportarColaboradoresModal';
import ImportarFotosPerfilModal from '../../modules/personas/components/ImportarFotosPerfilModal';
import NuevoColaboradorAsistente from '../../modules/personas/components/NuevoColaboradorAsistente';
import VerColaboradorModal from '../../modules/personas/components/VerColaboradorModal';
import VerCarnetModal from '../../modules/personas/components/VerCarnetModal';
import DocumentosFaltantesModal from '../../modules/personas/components/DocumentosFaltantesModal';
import FichaColaborador from '../../modules/personas/components/FichaColaborador';
import SolicitudesCesePanel from '../../modules/personas/components/SolicitudesCesePanel';
import { useColaboradores } from '../../modules/personas/hooks/useColaboradores';
import api from '../../services/api';
import { initialsForName } from '../../utils/avatarColor';

/**
 * Tokens de la tabla de colaboradores (Figma «Personas · Colaboradores»,
 * 26:1369): cabecera gris suave en mayúsculas, bordes #d1d5db y Manrope.
 */
const TEMA_PERSONAS = {
  token: {
    fontFamily: "'Manrope', system-ui, 'Segoe UI', Roboto, sans-serif",
    colorBorder: '#d1d5db',
    borderRadius: 6,
  },
  components: {
    Table: {
      headerBg: '#f9fafb',
      headerColor: '#374151',
      headerSplitColor: 'transparent',
      borderColor: '#d1d5db',
      cellPaddingBlock: 12,
      cellPaddingInline: 12,
      cellFontSize: 13,
      headerBorderRadius: 0,
      rowHoverBg: '#f9fafb',
    },
  },
};

function ListaColaboradores({ user, onVerHorarios, onVerSolicitudesCese, colaboradorId, onAbrirColaborador, onVolverColaboradores, onIrAPlanificacion }) {
  const { colaboradores, stats, loading, pagination, fetchColaboradores, crearColaborador, actualizarConfiguracionNomina, restaurarColaborador, subirFotoPerfil, fetchRotativosSinRol } =
    useColaboradores();
  const { message, modal } = App.useApp();
  const [busqueda, setBusqueda] = useState('');
  const [todasEmpresas, setTodasEmpresas] = useState(false);
  // Figma 26:1369: «Estado: Activos» por defecto. El área solo aplica a la
  // empresa activa (con «Todas» las áreas de cada empresa son distintas).
  const [estado, setEstado] = useState('activos');
  const [areaId, setAreaId] = useState(null);
  const { areas, fetchAreas } = useAreas(user?.empresa?.id);
  // Si cambia la empresa activa, un área elegida de la empresa anterior deja
  // de existir en la lista y el filtro vuelve a «Todas» sin efecto adicional.
  const areaVigente = !todasEmpresas && areas.some((a) => a.id === areaId) ? areaId : null;
  const filtros = useMemo(() => ({ estado, areaId: areaVigente }), [estado, areaVigente]);
  const [modalOpen, setModalOpen] = useState(false);
  const [creando, setCreando] = useState(false);
  const [colaboradorSeleccionado, setColaboradorSeleccionado] = useState(null);
  const [verColaboradorId, setVerColaboradorId] = useState(null);
  const [carnetColaborador, setCarnetColaborador] = useState(null);
  const [importarModalOpen, setImportarModalOpen] = useState(false);
  const [fotosModalOpen, setFotosModalOpen] = useState(false);
  const [rotativosSinRol, setRotativosSinRol] = useState([]);
  const [faltantesColaborador, setFaltantesColaborador] = useState(null);

  const puedeVer = user?.permisos?.includes('colaboradores.ver');
  const puedeCrear = user?.permisos?.includes('colaboradores.crear');
  const puedeEditar = user?.permisos?.includes('colaboradores.editar');
  const puedeVerHorarios = user?.permisos?.includes('horarios.ver');
  const puedeResolverCeses = user?.permisos?.includes('colaboradores.cesar');
  const isAdmin = user?.role === 'administrador';
  const [restaurandoId, setRestaurandoId] = useState(null);
  const [exportando, setExportando] = useState(false);

  const exportarColaboradores = async () => {
    setExportando(true);
    try {
      const { data } = await api.get('/colaboradores/exportar', {
        params: {
          busqueda: busqueda || undefined,
          todas_empresas: todasEmpresas || undefined,
          area_id: areaVigente || undefined,
          estado,
        },
        responseType: 'blob',
      });
      const url = URL.createObjectURL(data);
      const enlace = document.createElement('a');
      enlace.href = url;
      enlace.download = `colaboradores-${todasEmpresas ? 'todas-empresas' : (user?.empresa?.nombre_comercial ?? 'empresa').replace(/[^a-z0-9-]/gi, '-')}-${dayjs().format('YYYY-MM-DD')}.csv`;
      document.body.appendChild(enlace);
      enlace.click();
      enlace.remove();
      setTimeout(() => URL.revokeObjectURL(url), 1000);
    } catch {
      message.error('No se pudo exportar los colaboradores');
    } finally {
      setExportando(false);
    }
  };

  useEffect(() => {
    if (puedeVer) {
      fetchColaboradores(1, pagination.pageSize, busqueda, todasEmpresas, filtros);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [busqueda, user?.empresa?.id, todasEmpresas, puedeVer, filtros]);

  useEffect(() => {
    fetchAreas().catch(() => {});
  }, [fetchAreas]);

  useEffect(() => {
    if (!puedeVer) return;
    const hoy = dayjs();
    fetchRotativosSinRol(hoy.year(), hoy.month() + 1, todasEmpresas)
      .then(setRotativosSinRol)
      .catch(() => setRotativosSinRol([]));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [user?.empresa?.id, todasEmpresas, puedeVer]);

  const handleCrear = async (values, fotoPerfil, previsional) => {
    setCreando(true);
    try {
      const nuevoColaborador = await crearColaborador(values);

      if (fotoPerfil) {
        try {
          await subirFotoPerfil(nuevoColaborador.id, fotoPerfil);
        } catch {
          // La foto es opcional — no revertimos la creación del colaborador
          // por esto, solo avisamos que hay que subirla de nuevo después.
          message.warning('El colaborador se creó, pero no se pudo subir la foto de perfil. Puedes subirla luego desde su ficha.');
        }
      }

      // V3 P4/P5 — mismo endpoint que ConfiguracionNominaModal
      // (actualizarConfiguracionNomina), llamado como segundo paso porque
      // recién acá existe un id de colaborador. Igual que la foto: si falla,
      // no se revierte la creación — solo se avisa que falta completarlo.
      if (previsional) {
        try {
          await actualizarConfiguracionNomina(nuevoColaborador.id, previsional);
        } catch {
          message.warning('El colaborador se creó, pero no se pudo guardar la configuración previsional. Puedes completarla luego desde su ficha o desde Remuneraciones.');
        }
      }

      setModalOpen(false);
      message.success('Colaborador creado correctamente');
      fetchColaboradores(pagination.current, pagination.pageSize, busqueda, todasEmpresas, filtros);
    } catch (err) {
      const colaboradorEliminado = err.response?.status === 409 ? err.response.data?.colaborador_eliminado : null;

      if (colaboradorEliminado) {
        modal.confirm({
          title: 'Este colaborador ya existe, pero está eliminado',
          content: `${colaboradorEliminado.nombre_completo} (legajo ${colaboradorEliminado.legajo}) fue eliminado el ${colaboradorEliminado.eliminado_at}. Puedes restaurarlo con todo su historial en vez de crear uno nuevo.`,
          okText: 'Restaurar',
          cancelText: 'Cancelar',
          onOk: async () => {
            try {
              await restaurarColaborador(colaboradorEliminado.id);
              setModalOpen(false);
              message.success('Colaborador restaurado correctamente');
              fetchColaboradores(pagination.current, pagination.pageSize, busqueda, todasEmpresas, filtros);
            } catch {
              message.error('No se pudo restaurar el colaborador');
            }
          },
        });
        return;
      }

      const fieldErrors = err.response?.data?.errors;
      if (fieldErrors) {
        message.error(Object.values(fieldErrors)[0]?.[0] ?? 'No se pudo crear el colaborador');
      } else {
        message.error('No se pudo crear el colaborador');
      }
    } finally {
      setCreando(false);
    }
  };

  const handleRestaurar = (colaborador) => {
    modal.confirm({
      title: '¿Restaurar este colaborador?',
      content: `${colaborador.nombre_completo} (legajo ${colaborador.legajo}) volverá a estar activo, con todo su historial.`,
      okText: 'Restaurar',
      cancelText: 'Cancelar',
      onOk: async () => {
        setRestaurandoId(colaborador.id);
        try {
          await restaurarColaborador(colaborador.id);
          message.success('Colaborador restaurado correctamente');
          fetchColaboradores(pagination.current, pagination.pageSize, busqueda, todasEmpresas, filtros);
        } catch {
          message.error('No se pudo restaurar el colaborador');
        } finally {
          setRestaurandoId(null);
        }
      },
    });
  };

  const colaboradorActivo = colaboradorId
    ? { id: colaboradorId }
    : colaboradorSeleccionado;

  const abrirColaborador = (colaborador) => {
    if (onAbrirColaborador) {
      onAbrirColaborador(colaborador.id);
    } else {
      setColaboradorSeleccionado(colaborador);
    }
  };

  // Alta en 5 pasos a página completa (Figma 22:388 / 22:587 / 57:3670).
  if (modalOpen) {
    return (
      <NuevoColaboradorAsistente
        user={user}
        onSubmit={handleCrear}
        onCancel={() => setModalOpen(false)}
        submitting={creando}
      />
    );
  }

  if (colaboradorActivo) {
    return (
      <FichaColaborador
        colaboradorId={colaboradorActivo.id}
        user={user}
        onVolver={() => {
          setColaboradorSeleccionado(null);
          onVolverColaboradores?.();
          fetchColaboradores(pagination.current, pagination.pageSize, busqueda, todasEmpresas, filtros);
        }}
      />
    );
  }

  const estadoDe = (colaborador) => {
    if (colaborador.eliminado) return { texto: 'Eliminado', tono: 'neutral' };
    if (!colaborador.activo && colaborador.fecha_cese) {
      return { texto: `Cesado ${dayjs(String(colaborador.fecha_cese).slice(0, 10)).format('DD/MM')}`, tono: 'neutral' };
    }
    return colaborador.activo ? { texto: 'Activo', tono: 'success' } : { texto: 'Inactivo', tono: 'neutral' };
  };

  const menuFila = (colaborador) => {
    if (colaborador.eliminado) {
      return isAdmin
        ? [{ key: 'restaurar', icon: <UndoOutlined />, label: 'Restaurar', onClick: () => handleRestaurar(colaborador) }]
        : [];
    }
    const faltantes = colaborador.documentos_faltantes?.length ?? 0;
    return [
      { key: 'ficha', label: 'Ver ficha', onClick: () => abrirColaborador(colaborador) },
      { key: 'vista', label: 'Vista rápida', onClick: () => setVerColaboradorId(colaborador.id) },
      { key: 'carnet', label: 'Imprimir carnet', onClick: () => setCarnetColaborador(colaborador) },
      ...(faltantes > 0
        ? [{ type: 'divider' }, { key: 'faltantes', label: `Ver documentos faltantes (${faltantes})`, onClick: () => setFaltantesColaborador(colaborador) }]
        : []),
    ];
  };

  const botonMenuFila = (colaborador) => {
    const items = menuFila(colaborador);
    if (items.length === 0) return null;
    return (
      <Dropdown trigger={['click']} placement="bottomRight" menu={{ items }}>
        <button
          type="button"
          aria-label={`Acciones de ${colaborador.nombre_completo}`}
          disabled={restaurandoId === colaborador.id}
          className="flex h-[30px] w-[30px] cursor-pointer items-center justify-center rounded-md border border-gray-300 bg-white text-gray-700 hover:bg-gray-50"
        >
          <EllipsisOutlined />
        </button>
      </Dropdown>
    );
  };

  const avatarIniciales = (colaborador, tamano = 32) => (
    <span
      className={`flex shrink-0 items-center justify-center rounded-full text-xs leading-4 font-medium ${
        colaborador.eliminado ? 'bg-gray-100 text-gray-400' : 'bg-agento-brand-soft text-agento-blue'
      }`}
      style={{ width: tamano, height: tamano }}
    >
      {initialsForName(colaborador.nombre_completo)}
    </span>
  );

  const documentos = (colaborador) => {
    const faltantes = colaborador.documentos_faltantes ?? [];
    if (faltantes.length === 0) return <Insignia tono="success">Completos</Insignia>;
    return (
      <button
        type="button"
        onClick={() => setFaltantesColaborador(colaborador)}
        className="flex max-w-full cursor-pointer flex-col items-start gap-0.5 text-left"
      >
        <Insignia tono="warning">Faltan {faltantes.length}</Insignia>
        <span className="max-w-full truncate text-xs leading-4 font-medium text-gray-700">
          {faltantes.map((f) => f.etiqueta).join(', ')}
        </span>
      </button>
    );
  };

  const columns = [
    {
      title: 'Colaborador',
      key: 'colaborador',
      width: 260,
      render: (_, colaborador) => (
        <button
          type="button"
          onClick={() => abrirColaborador(colaborador)}
          disabled={colaborador.eliminado}
          className="flex max-w-full cursor-pointer items-center gap-2.5 text-left disabled:cursor-default"
        >
          {avatarIniciales(colaborador)}
          <span className="flex min-w-0 flex-col gap-px font-medium">
            <span className={`truncate text-sm leading-5 ${colaborador.eliminado ? 'text-gray-400' : 'text-gray-900'}`}>
              {colaborador.nombre_completo}
            </span>
            <span className="truncate text-xs leading-4 text-gray-700">{colaborador.email || `Legajo ${colaborador.legajo}`}</span>
          </span>
        </button>
      ),
    },
    { title: 'DNI', dataIndex: 'numero_documento', width: 110, render: (v) => v ?? '—' },
    { title: 'Cargo', dataIndex: 'cargo', width: 180, ellipsis: true, render: (v) => v ?? '—' },
    {
      title: 'Empresa',
      key: 'empresa',
      width: 160,
      ellipsis: true,
      render: (_, c) => c.empresa?.nombre_comercial ?? user?.empresa?.nombre_comercial ?? '—',
    },
    {
      title: 'Ingreso',
      dataIndex: 'fecha_ingreso',
      width: 110,
      render: (fecha) => (fecha ? dayjs(String(fecha).slice(0, 10)).format('DD/MM/YYYY') : '—'),
    },
    { title: 'Documentos', key: 'documentos', render: (_, c) => documentos(c) },
    {
      title: 'Estado',
      key: 'estado',
      width: 120,
      render: (_, c) => {
        const estado = estadoDe(c);
        return <Insignia tono={estado.tono}>{estado.texto}</Insignia>;
      },
    },
    {
      title: <span className="sr-only">Acciones</span>,
      key: 'acciones',
      width: 56,
      fixed: 'right',
      render: (_, c) => botonMenuFila(c),
    },
  ];

  const masAcciones = [
    puedeVer && { key: 'exportar', icon: <DownloadOutlined />, label: 'Exportar colaboradores', onClick: exportarColaboradores },
    puedeResolverCeses && { key: 'ceses', icon: <UserDeleteOutlined />, label: 'Solicitudes de cese', onClick: onVerSolicitudesCese },
    puedeVerHorarios && { key: 'horarios', icon: <ClockCircleOutlined />, label: 'Gestión de horarios', onClick: onVerHorarios },
    puedeCrear && { key: 'importar', icon: <UploadOutlined />, label: 'Importar colaboradores', onClick: () => setImportarModalOpen(true) },
    puedeEditar && { key: 'fotos', icon: <UserOutlined />, label: 'Cargar fotos de perfil', onClick: () => setFotosModalOpen(true) },
  ].filter(Boolean);

  const desde = pagination.total === 0 ? 0 : (pagination.current - 1) * pagination.pageSize + 1;
  const hasta = Math.min(pagination.current * pagination.pageSize, pagination.total);
  const inactivos = Math.max(0, (stats.total ?? 0) - (stats.activos ?? 0));
  const resumen = `${stats.activos ?? 0} activos${inactivos ? ` · ${inactivos} inactivos` : ''}${todasEmpresas ? ' · todas tus empresas' : ''}`;
  const cambiarPagina = (pagina, tamano) => fetchColaboradores(pagina, tamano, busqueda, todasEmpresas, filtros);

  return (
    <ConfigProvider theme={TEMA_PERSONAS}>
      <div className="flex flex-col gap-5 font-manrope">
        {/* Móvil: título sobre la franja oscura (Figma 47:3323) */}
        <div className="-mx-4 -mt-5 flex items-center gap-2.5 bg-agento-nav px-4 py-2.5 sm:-mx-6 sm:-mt-6 sm:px-6 md:hidden">
          <div className="flex min-w-0 flex-1 flex-col gap-px">
            <h1 className="text-lg leading-[26px] font-bold text-white">Colaboradores</h1>
            <p className="text-xs leading-4 font-medium text-agento-nav-text">{stats.activos ?? 0} activos</p>
          </div>
        </div>

        {/* Escritorio: título y acciones (Figma 26:1369) */}
        <div className="hidden items-center gap-4 md:flex">
          <div className="flex min-w-0 flex-1 flex-col gap-1">
            <h1 className="text-[26px] leading-[34px] font-bold text-gray-900">Colaboradores</h1>
            <p className="text-sm leading-5 text-gray-700">{resumen}</p>
          </div>
          {masAcciones.length > 0 && (
            <Dropdown trigger={['click']} placement="bottomRight" menu={{ items: masAcciones }}>
              <Button className="!h-10 !px-4 !font-medium">
                Más acciones <DownOutlined className="text-xs" />
              </Button>
            </Dropdown>
          )}
          {puedeCrear && (
            <Button type="primary" onClick={() => setModalOpen(true)} className="!h-[38px] !px-4 !font-medium">
              Nuevo colaborador
            </Button>
          )}
        </div>

        {rotativosSinRol.length > 0 && (
          <Alert
            type="warning"
            showIcon
            closable
            message={`${rotativosSinRol.length} colaborador(es) con horario rotativo sin rol de descanso cargado este mes`}
            description={
              <div className="space-y-2">
                <div className="flex flex-wrap gap-2">
                  {rotativosSinRol.map((c) => (
                    <Button key={c.id} size="small" onClick={() => onAbrirColaborador?.(c.id)}>
                      {c.nombre_completo}
                    </Button>
                  ))}
                </div>
                {onIrAPlanificacion && (
                  <Button type="link" size="small" className="!px-0" onClick={onIrAPlanificacion}>
                    Ir a Asistencias → Planificación para declarar sus descansos por semana
                  </Button>
                )}
              </div>
            }
          />
        )}

        <div className="flex flex-wrap items-center gap-2.5">
          <Input
            placeholder="Buscar por nombre, DNI o cargo"
            value={busqueda}
            onChange={(e) => setBusqueda(e.target.value)}
            allowClear
            prefix={<SearchOutlined className="text-gray-400" />}
            className="!h-[38px] w-full md:!w-[340px]"
          />
          <div className="flex w-full flex-wrap gap-2.5 md:contents">
            <Select
              value={todasEmpresas ? 'todas' : 'activa'}
              onChange={(v) => {
                setTodasEmpresas(v === 'todas');
                setAreaId(null);
              }}
              className="!h-[38px] min-w-0 flex-1 md:!w-[200px] md:flex-none"
              popupMatchSelectWidth={false}
              options={[
                { value: 'activa', label: `Empresa: ${user?.empresa?.nombre_comercial ?? 'activa'}` },
                { value: 'todas', label: 'Empresa: Todas' },
              ]}
            />
            <Select
              value={areaVigente ?? 'todas'}
              onChange={(v) => setAreaId(v === 'todas' ? null : v)}
              disabled={todasEmpresas}
              title={todasEmpresas ? 'Elige una empresa para filtrar por área' : undefined}
              className="!h-[38px] min-w-0 flex-1 md:!w-[180px] md:flex-none"
              popupMatchSelectWidth={false}
              showSearch
              optionFilterProp="label"
              options={[
                { value: 'todas', label: 'Área: Todas' },
                ...areas.map((a) => ({ value: a.id, label: `Área: ${a.nombre}` })),
              ]}
            />
            <Select
              value={estado}
              onChange={setEstado}
              className="!h-[38px] min-w-0 flex-1 md:!w-[170px] md:flex-none"
              popupMatchSelectWidth={false}
              options={[
                { value: 'activos', label: 'Estado: Activos' },
                { value: 'cesados', label: 'Estado: Cesados' },
                ...(isAdmin ? [{ value: 'eliminados', label: 'Estado: Eliminados' }] : []),
                { value: 'todos', label: 'Estado: Todos' },
              ]}
            />
          </div>
          <span className="hidden flex-1 md:block" />
          {puedeVer && (
            <Button icon={<DownloadOutlined />} loading={exportando} onClick={exportarColaboradores} className="!h-[38px]">
              Exportar
            </Button>
          )}
          <span className="hidden text-[13px] leading-[18px] text-gray-700 md:inline">
            Mostrando {desde}–{hasta} de {pagination.total}
          </span>
        </div>

        {puedeVer && (
          <>
            <div className="hidden overflow-hidden rounded-lg border border-gray-300 bg-white shadow-[0_1px_3px_0_#121a260f] md:block">
              <Table
                rowKey="id"
                loading={loading}
                dataSource={colaboradores}
                columns={columns}
                className="[&_.ant-table-thead_th]:!text-xs [&_.ant-table-thead_th]:!font-medium [&_.ant-table-thead_th]:!uppercase"
                rowClassName={(colaborador) => (colaborador.eliminado ? 'bg-gray-50' : '')}
                scroll={{ x: 1100 }}
                pagination={{
                  current: pagination.current,
                  pageSize: pagination.pageSize,
                  total: pagination.total,
                  pageSizeOptions: [10, 15, 25, 50],
                  showSizeChanger: true,
                  className: '!mx-4 !my-3',
                }}
                onChange={(p) => cambiarPagina(p.current, p.pageSize)}
              />
            </div>

            {/* Móvil: lista de tarjetas */}
            <div className="flex flex-col gap-3 md:hidden">
              <div className="overflow-hidden rounded-lg border border-gray-300 bg-white">
                {loading && colaboradores.length === 0 ? (
                  <div className="p-4"><Skeleton active avatar paragraph={{ rows: 2 }} /></div>
                ) : colaboradores.length === 0 ? (
                  <p className="px-4 py-8 text-center text-sm text-gray-700">No hay colaboradores para mostrar.</p>
                ) : (
                  colaboradores.map((c) => {
                    const estado = estadoDe(c);
                    const faltantes = c.documentos_faltantes ?? [];
                    return (
                      <button
                        key={c.id}
                        type="button"
                        disabled={c.eliminado}
                        onClick={() => abrirColaborador(c)}
                        className="flex w-full cursor-pointer items-center gap-2.5 border-b border-gray-300 px-3.5 py-3 text-left last:border-b-0 disabled:cursor-default"
                      >
                        {avatarIniciales(c, 34)}
                        <span className="flex min-w-0 flex-1 flex-col gap-0.5 font-medium">
                          <span className="truncate text-sm leading-5 text-gray-900">{c.nombre_completo}</span>
                          <span className="truncate text-xs leading-4 text-gray-700">
                            {c.cargo ?? 'Sin cargo'}
                            {faltantes.length > 0 && ` · falta ${faltantes[0].etiqueta.toLowerCase()}${faltantes.length > 1 ? ` y ${faltantes.length - 1} más` : ''}`}
                          </span>
                        </span>
                        <Insignia tono={estado.tono}>{estado.texto}</Insignia>
                      </button>
                    );
                  })
                )}
              </div>
              {pagination.total > pagination.pageSize && (
                <Pagination
                  simple
                  align="center"
                  current={pagination.current}
                  pageSize={pagination.pageSize}
                  total={pagination.total}
                  onChange={cambiarPagina}
                />
              )}
              {puedeCrear && (
                <Button type="primary" block onClick={() => setModalOpen(true)} className="!h-[38px] !justify-start !px-4 !font-medium">
                  + Nuevo colaborador
                </Button>
              )}
            </div>
          </>
        )}


      <ImportarColaboradoresModal
        open={importarModalOpen}
        onCancel={() => setImportarModalOpen(false)}
        onImportado={() => {
          setImportarModalOpen(false);
          fetchColaboradores(pagination.current, pagination.pageSize, busqueda, todasEmpresas, filtros);
        }}
      />

      <ImportarFotosPerfilModal
        open={fotosModalOpen}
        todasEmpresas={todasEmpresas}
        onCancel={() => setFotosModalOpen(false)}
        onImportado={() => fetchColaboradores(pagination.current, pagination.pageSize, busqueda, todasEmpresas, filtros)}
      />

      <VerColaboradorModal
        open={Boolean(verColaboradorId)}
        colaboradorId={verColaboradorId}
        onClose={() => setVerColaboradorId(null)}
      />

      <VerCarnetModal colaborador={carnetColaborador} onClose={() => setCarnetColaborador(null)} />

      <DocumentosFaltantesModal colaborador={faltantesColaborador} onClose={() => setFaltantesColaborador(null)} />
      </div>
    </ConfigProvider>
  );
}

/**
 * "Gestión de horarios" no tiene su propia entrada de sidebar a propósito
 * (ver Sidebar.jsx) — es un botón dentro de Gestión de personas.
 */
export default function GestionPersonas({ user, onUserRefresh, colaboradorId, onAbrirColaborador, onVolverColaboradores, onIrAPlanificacion }) {
  const [vista, setVista] = useState('personas');

  if (vista === 'solicitudes-cese') {
    return <SolicitudesCesePanel onVolver={() => setVista('personas')} />;
  }

  if (vista === 'horarios') {
    return (
      <GestionHorarios
        user={user}
        onUserRefresh={onUserRefresh}
        onVolver={() => setVista('personas')}
      />
    );
  }

  return (
    <ListaColaboradores
      user={user}
      onVerHorarios={() => setVista('horarios')}
      onVerSolicitudesCese={() => setVista('solicitudes-cese')}
      colaboradorId={colaboradorId}
      onAbrirColaborador={onAbrirColaborador}
      onVolverColaboradores={onVolverColaboradores}
      onIrAPlanificacion={onIrAPlanificacion}
    />
  );
}
