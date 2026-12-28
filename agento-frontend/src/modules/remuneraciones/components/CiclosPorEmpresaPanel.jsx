import { useEffect, useState } from 'react';
import { Alert, App, Button, DatePicker, Table, Tag, Tooltip } from 'antd';
import { ExclamationCircleFilled, PlusOutlined, ReloadOutlined } from '@ant-design/icons';
import dayjs from 'dayjs';
import api from '../../../services/api';
import GenerarCiclosModal from './GenerarCiclosModal';

/**
 * Ciclos › Por empresa (Figma sección 20). Pedido del stakeholder: generar el
 * ciclo remunerativo por empresa. Muestra, para un mes, cada empresa con su
 * ciclo y en qué paso va, o la falta de él.
 *   - Ver: abre el Resumen del ciclo de esa empresa.
 *   - Generar: abre el modal con esa empresa ya elegida.
 *   - Generar ciclos: un ciclo por empresa con las mismas fechas.
 * Datos: GET /ciclos-remunerativos-por-empresa?periodo=YYYY-MM.
 */

const ESTADO = {
  abierto: { texto: 'Abierto', color: 'blue' },
  calculado: { texto: 'Calculado', color: 'geekblue' },
  reabierto: { texto: 'Reabierto', color: 'orange' },
  cerrado: { texto: 'Cerrado', color: 'default' },
  pagado: { texto: 'Pagado', color: 'green' },
};

const AVANCE = {
  por_calcular: 'Por calcular',
  por_aprobar: 'Por aprobar',
  por_pagar: 'Por pagar',
  pagado: 'Pagado',
};

function soles(valor) {
  return `S/ ${Number(valor ?? 0).toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
}

function fechaCorta(iso) {
  if (!iso) return '';
  const [, m, d] = iso.split('-');
  return `${d}/${m}`;
}

export default function CiclosPorEmpresaPanel({ puedeGestionar, onVerCiclo, onCiclosGenerados }) {
  const { message } = App.useApp();
  const [periodo, setPeriodo] = useState(() => dayjs().startOf('month'));
  const [recarga, setRecarga] = useState(0);
  const [respuesta, setRespuesta] = useState({ clave: null, datos: null, error: false });
  const [modal, setModal] = useState({ abierto: false, empresa: null, n: 0 });

  const clave = `${periodo.format('YYYY-MM')}#${recarga}`;
  const cargando = respuesta.clave !== clave;
  const datos = respuesta.datos;

  useEffect(() => {
    let vigente = true;
    api.get('/ciclos-remunerativos-por-empresa', { params: { periodo: periodo.format('YYYY-MM') } })
      .then(({ data }) => { if (vigente) setRespuesta({ clave, datos: data, error: false }); })
      .catch(() => { if (vigente) setRespuesta({ clave, datos: null, error: true }); });
    return () => { vigente = false; };
  }, [clave, periodo]);

  const abrirModal = (empresaId = null) => setModal((m) => ({ abierto: true, empresa: empresaId, n: m.n + 1 }));

  const handleGenerado = (ciclos) => {
    setModal((m) => ({ ...m, abierto: false }));
    setRecarga((r) => r + 1);
    onCiclosGenerados?.(ciclos);
    const primero = ciclos[0];
    message.success({
      content: (
        <span>
          {ciclos.length === 1
            ? `Ciclo creado para ${primero?.empresa?.nombre_comercial ?? 'la empresa'}.`
            : `${ciclos.length} ciclos creados, uno por empresa.`}
          {primero && (
            <Button type="link" size="small" onClick={() => onVerCiclo(primero.id)}>Ver ciclo</Button>
          )}
        </span>
      ),
      duration: 6,
    });
  };

  const columnas = [
    {
      title: 'Empresa',
      key: 'empresa',
      render: (_, f) => (
        <div>
          <div className="font-medium text-gray-800">{f.empresa.nombre}</div>
          <div className="text-xs text-gray-500">{f.empresa.ruc ? `RUC ${f.empresa.ruc}` : f.empresa.razon_social}</div>
        </div>
      ),
    },
    {
      title: 'Colaboradores',
      dataIndex: 'colaboradores_activos',
      align: 'right',
      width: 120,
    },
    {
      title: 'Ciclo',
      key: 'ciclo',
      render: (_, f) => (f.ciclo ? (
        <div>
          <div className="text-gray-800">{f.ciclo.nombre}</div>
          <div className="text-xs text-gray-500">
            {fechaCorta(f.ciclo.fecha_inicio)} al {fechaCorta(f.ciclo.fecha_fin)} · pago {fechaCorta(f.ciclo.fecha_pago)}
          </div>
        </div>
      ) : (
        <span className="text-gray-400">Sin ciclo este mes</span>
      )),
    },
    {
      title: 'Estado',
      key: 'estado',
      width: 200,
      render: (_, f) => {
        if (!f.ciclo) {
          return f.ciclo_anterior_pendiente ? (
            <Tooltip title={`${f.ciclo_anterior_pendiente.nombre} sigue ${ESTADO[f.ciclo_anterior_pendiente.estado]?.texto.toLowerCase() ?? f.ciclo_anterior_pendiente.estado}`}>
              <Tag color="warning" icon={<ExclamationCircleFilled />}>Anterior sin pagar</Tag>
            </Tooltip>
          ) : <Tag>Pendiente</Tag>;
        }
        const e = ESTADO[f.ciclo.estado] ?? { texto: f.ciclo.estado, color: 'default' };
        return (
          <div>
            <Tag color={e.color}>{e.texto}</Tag>
            <div className="text-xs text-gray-500 mt-1">
              {AVANCE[f.ciclo.avance]}
              {f.ciclo.boletas > 0 && ` · ${f.ciclo.boletas_aprobadas}/${f.ciclo.boletas} boletas aprobadas`}
            </div>
          </div>
        );
      },
    },
    {
      title: 'Neto a pagar',
      key: 'neto',
      align: 'right',
      width: 140,
      render: (_, f) => (f.ciclo && f.ciclo.boletas > 0 ? soles(f.ciclo.neto) : <span className="text-gray-400">—</span>),
    },
    {
      title: '',
      key: 'acciones',
      align: 'right',
      width: 110,
      render: (_, f) => (f.ciclo ? (
        <Button size="small" onClick={() => onVerCiclo(f.ciclo.id)}>Ver</Button>
      ) : puedeGestionar && (
        <Button size="small" type="primary" ghost onClick={() => abrirModal(f.empresa.id)}>Generar</Button>
      )),
    },
  ];

  const totales = datos?.totales;
  const kpis = totales ? [
    { titulo: 'Empresas', valor: totales.empresas },
    { titulo: 'Con ciclo', valor: totales.con_ciclo },
    { titulo: 'Sin ciclo', valor: totales.sin_ciclo, alerta: totales.sin_ciclo > 0 },
    { titulo: 'Neto calculado', valor: soles(totales.neto) },
  ] : [];

  return (
    <div>
      <div className="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div className="flex items-center gap-2">
          <DatePicker
            picker="month"
            value={periodo}
            onChange={(v) => v && setPeriodo(v.startOf('month'))}
            format="MMMM YYYY"
            allowClear={false}
          />
          <Tooltip title="Actualizar">
            <Button icon={<ReloadOutlined />} onClick={() => setRecarga((r) => r + 1)} />
          </Tooltip>
        </div>
        {puedeGestionar && (
          <Button type="primary" icon={<PlusOutlined />} disabled={!totales?.sin_ciclo} onClick={() => abrirModal()}>
            Generar ciclos
          </Button>
        )}
      </div>

      {kpis.length > 0 && (
        <div className="grid grid-cols-2 md:grid-cols-4 gap-3 mb-4">
          {kpis.map((k) => (
            <div key={k.titulo} className="rounded-lg border border-gray-200 bg-white px-4 py-3">
              <div className="text-xs text-gray-500">{k.titulo}</div>
              <div className="text-xl font-semibold" style={{ color: k.alerta ? '#d46b08' : '#1f2937' }}>{k.valor}</div>
            </div>
          ))}
        </div>
      )}

      {respuesta.error && !cargando && (
        <Alert type="error" showIcon className="mb-4" message="No se pudo cargar la vista por empresa." />
      )}

      <Table
        rowKey={(f) => f.empresa.id}
        loading={cargando}
        dataSource={datos?.empresas ?? []}
        columns={columnas}
        pagination={false}
        scroll={{ x: 900 }}
        locale={{ emptyText: 'No tienes empresas asignadas' }}
      />

      {modal.n > 0 && (
        <GenerarCiclosModal
          key={modal.n}
          open={modal.abierto}
          datos={datos}
          empresaInicial={modal.empresa}
          onCancel={() => setModal((m) => ({ ...m, abierto: false }))}
          onGenerado={handleGenerado}
        />
      )}
    </div>
  );
}
