import { useCallback, useEffect, useMemo, useState } from 'react';
import {
  Alert, App, Button, Checkbox, DatePicker, Empty, Input, Modal, Select, Spin, Steps, Switch, Table, Tag, Upload,
} from 'antd';
import {
  ArrowLeftOutlined, CheckCircleOutlined, DownloadOutlined, FileExcelOutlined, FileTextOutlined, InboxOutlined, PlusOutlined,
} from '@ant-design/icons';
import dayjs from 'dayjs';
import api from '../../../services/api';

/**
 * Pago masivo de planilla (Figma sección 20, "Pagos masivos"). Un lote junta
 * las boletas aprobadas de una o varias empresas y genera un archivo por
 * empresa y banco: Telecrédito BCP, BBVA Net Cash o un Excel para otros bancos.
 * La retención judicial va como un abono más al beneficiario. Cuando el banco
 * responde se registra el resultado: constancia, abonos rechazados con su
 * motivo y el resto queda pagado. Nada de esto mueve dinero: los archivos se
 * cargan en la banca por internet de cada empresa.
 */

const soles = (v) => `S/ ${Number(v ?? 0).toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

const FORMATOS = {
  telecredito_bcp: { texto: 'Telecrédito BCP', icono: <FileTextOutlined />, ext: 'TXT' },
  bbva_netcash: { texto: 'BBVA Net Cash', icono: <FileTextOutlined />, ext: 'TXT' },
  excel_otros_bancos: { texto: 'Excel para carga manual', icono: <FileExcelOutlined />, ext: 'Excel' },
};

const ESTADOS_LOTE = {
  generado: { color: 'gold', texto: 'Esperando al banco' },
  pagado: { color: 'green', texto: 'Pagado' },
  pagado_con_rechazos: { color: 'orange', texto: 'Pagado con rechazos' },
  anulado: { color: 'default', texto: 'Anulado' },
};

const ESTADOS_ITEM = {
  pendiente: { color: 'gold', texto: 'Pendiente' },
  pagado: { color: 'green', texto: 'Pagado' },
  rechazado: { color: 'red', texto: 'Rechazado' },
};

async function descargar(url, nombre) {
  const r = await api.get(url, { responseType: 'blob' });
  const href = window.URL.createObjectURL(r.data);
  const a = document.createElement('a');
  a.href = href;
  a.download = nombre;
  document.body.appendChild(a);
  a.click();
  a.remove();
  window.URL.revokeObjectURL(href);
}

const errorDe = (e, porDefecto) => {
  const errores = e?.response?.data?.errors;
  return errores ? Object.values(errores).flat()[0] : (e?.response?.data?.message ?? porDefecto);
};

export default function PagoMasivoModal({ open, onClose, onCambio }) {
  const { message } = App.useApp();
  const [vista, setVista] = useState('lotes');
  const [loteId, setLoteId] = useState(null);
  const [preseleccion, setPreseleccion] = useState([]);

  const irA = (v, id = null) => { setVista(v); setLoteId(id); };
  const cerrar = () => { irA('lotes'); setPreseleccion([]); onClose(); };

  return (
    <Modal open={open} onCancel={cerrar} footer={null} width={1120} destroyOnHidden
      title={(
        <div className="flex items-center gap-2">
          {vista !== 'lotes' && <Button type="text" size="small" icon={<ArrowLeftOutlined />} onClick={() => irA('lotes')} aria-label="Volver a los lotes" />}
          <span>{vista === 'nuevo' ? 'Nuevo pago masivo' : vista === 'detalle' ? `Lote de pago #${loteId}` : 'Pagos masivos'}</span>
        </div>
      )}>
      {vista === 'lotes' && <ListaLotes onNuevo={() => { setPreseleccion([]); irA('nuevo'); }} onAbrir={(id) => irA('detalle', id)} />}
      {vista === 'nuevo' && (
        <NuevoLote preseleccion={preseleccion} message={message}
          onCreado={(id) => { onCambio?.(); irA('detalle', id); }} />
      )}
      {vista === 'detalle' && (
        <DetalleLote loteId={loteId} message={message} onCambio={onCambio}
          onReintentar={(ids) => { setPreseleccion(ids); irA('nuevo'); }} />
      )}
    </Modal>
  );
}

function ListaLotes({ onNuevo, onAbrir }) {
  const [lotes, setLotes] = useState(null);
  useEffect(() => { api.get('/pagos-masivos').then(({ data }) => setLotes(data.data)).catch(() => setLotes([])); }, []);

  return (
    <div className="space-y-3">
      <div className="flex items-center justify-between">
        <p className="text-sm text-gray-500">Paga en un solo lote las boletas aprobadas de todas tus empresas. Se genera un archivo por empresa y banco.</p>
        <Button type="primary" icon={<PlusOutlined />} onClick={onNuevo}>Nuevo pago masivo</Button>
      </div>
      {lotes === null ? <div className="flex justify-center py-10"><Spin /></div> : (
        <Table rowKey="id" size="middle" dataSource={lotes} pagination={false}
          locale={{ emptyText: <Empty description="Todavía no hay pagos masivos" /> }}
          onRow={(r) => ({ onClick: () => onAbrir(r.id), className: 'cursor-pointer' })}
          columns={[
            { title: 'Lote', dataIndex: 'nombre', render: (v, r) => <div><p className="font-medium">{v}</p><p className="text-xs text-gray-500">#{r.id} · proceso {dayjs(r.fecha_proceso).format('DD/MM/YYYY')}</p></div> },
            { title: 'Empresas', dataIndex: 'empresas', render: (v) => v.join(', ') },
            { title: 'Abonos', dataIndex: 'total_abonos', align: 'right' },
            { title: 'Monto', dataIndex: 'monto_total', align: 'right', render: soles },
            { title: 'Resultado', render: (_, r) => (r.estado === 'generado' ? '—' : `${r.pagados} pagados${r.rechazados ? ` · ${r.rechazados} rechazados` : ''}`) },
            { title: 'Estado', dataIndex: 'estado', render: (v) => <Tag color={ESTADOS_LOTE[v]?.color}>{ESTADOS_LOTE[v]?.texto ?? v}</Tag> },
          ]} />
      )}
    </div>
  );
}

function NuevoLote({ preseleccion, message, onCreado }) {
  const [paso, setPaso] = useState(0);
  const [empresas, setEmpresas] = useState(null);
  const [config, setConfig] = useState({});
  const [nombre, setNombre] = useState(() => { const m = dayjs().format('MMMM YYYY'); return `Planilla ${m.charAt(0).toUpperCase()}${m.slice(1)}`; });
  const [fecha, setFecha] = useState(dayjs());
  const [hallazgos, setHallazgos] = useState([]);
  const [generando, setGenerando] = useState(false);

  useEffect(() => {
    api.get('/pagos-masivos/preparar').then(({ data }) => {
      setEmpresas(data.data);
      const inicial = {};
      data.data.forEach((e) => {
        const ids = e.boletas.map((b) => b.id);
        inicial[e.empresa.id] = {
          cuenta: e.cuentas[0]?.id ?? null,
          boletas: preseleccion.length ? ids.filter((id) => preseleccion.includes(id)) : ids,
          retenciones: true,
          reintentos: [],
        };
      });
      setConfig(inicial);
    }).catch(() => setEmpresas([]));
  }, [preseleccion]);

  const actualizar = (empresaId, cambio) => setConfig((c) => ({ ...c, [empresaId]: { ...c[empresaId], ...cambio } }));

  const resumen = useMemo(() => (empresas ?? []).map((e) => {
    const c = config[e.empresa.id] ?? { boletas: [], reintentos: [] };
    const elegidas = e.boletas.filter((b) => c.boletas.includes(b.id));
    const retenciones = c.retenciones ? elegidas.flatMap((b) => b.retenciones) : [];
    const reintentos = e.retenciones_por_reintentar.filter((r) => c.reintentos.includes(r.item_id));
    const cuenta = e.cuentas.find((x) => x.id === c.cuenta);
    return {
      empresa: e.empresa,
      cuenta,
      boletas: elegidas.length,
      abonos: elegidas.length + retenciones.length + reintentos.length,
      monto: elegidas.reduce((s, b) => s + b.neto, 0) + retenciones.reduce((s, r) => s + r.monto, 0) + reintentos.reduce((s, r) => s + r.monto, 0),
      sinCuenta: retenciones.filter((r) => !r.listo_para_abono).length,
      incompletas: elegidas.filter((b) => !b.datos_bancarios_completos).length,
    };
  }).filter((r) => r.abonos > 0), [empresas, config]);

  const total = resumen.reduce((s, r) => s + r.monto, 0);
  const abonos = resumen.reduce((s, r) => s + r.abonos, 0);
  const faltaCuenta = resumen.some((r) => !r.cuenta);

  const generar = async () => {
    setGenerando(true);
    setHallazgos([]);
    try {
      const { data } = await api.post('/pagos-masivos', {
        nombre,
        fecha_proceso: fecha.format('YYYY-MM-DD'),
        empresas: resumen.map((r) => ({
          empresa_id: r.empresa.id,
          cuenta_cargo_id: r.cuenta.id,
          boleta_ids: config[r.empresa.id].boletas,
          incluir_retenciones: config[r.empresa.id].retenciones,
          retencion_item_ids: config[r.empresa.id].reintentos,
        })),
      });
      message.success('Lote generado. Descarga los archivos y cárgalos en la banca por internet.');
      onCreado(data.data.id);
    } catch (e) {
      if (e?.response?.data?.hallazgos) setHallazgos(e.response.data.hallazgos);
      message.error(errorDe(e, 'No se pudo generar el lote.'));
    } finally {
      setGenerando(false);
    }
  };

  if (empresas === null) return <div className="flex justify-center py-10"><Spin /></div>;
  if (empresas.length === 0) {
    return <Empty description="No hay boletas aprobadas por pagar. Solo entran boletas aprobadas de ciclos cerrados que no estén en otro lote." />;
  }

  return (
    <div className="space-y-4">
      <Steps size="small" current={paso} items={[{ title: 'Qué pagar' }, { title: 'Revisar y generar archivos' }]} />

      {paso === 0 && (
        <div className="space-y-4">
          {empresas.map((e) => (
            <EmpresaSeleccion key={e.empresa.id} datos={e} config={config[e.empresa.id]} onCambio={(c) => actualizar(e.empresa.id, c)} />
          ))}
        </div>
      )}

      {paso === 1 && (
        <div className="space-y-4">
          <div className="grid grid-cols-2 gap-3">
            <label className="text-sm">
              <span className="mb-1 block text-gray-600">Nombre del lote</span>
              <Input value={nombre} onChange={(ev) => setNombre(ev.target.value)} maxLength={120} />
            </label>
            <label className="text-sm">
              <span className="mb-1 block text-gray-600">Fecha de proceso en el banco</span>
              <DatePicker className="w-full" value={fecha} onChange={(v) => setFecha(v ?? dayjs())} format="DD/MM/YYYY"
                disabledDate={(d) => d && d.isBefore(dayjs().startOf('day'))} allowClear={false} />
            </label>
          </div>
          <Table rowKey={(r) => r.empresa.id} size="middle" pagination={false} dataSource={resumen}
            columns={[
              { title: 'Empresa', render: (_, r) => r.empresa.nombre },
              { title: 'Cuenta de cargo', render: (_, r) => (r.cuenta ? `${r.cuenta.banco} ${r.cuenta.numero_enmascarado}` : <Tag color="red">Sin cuenta</Tag>) },
              { title: 'Archivo', render: (_, r) => (r.cuenta ? <span className="inline-flex items-center gap-1">{FORMATOS[r.cuenta.formato].icono}{FORMATOS[r.cuenta.formato].texto}</span> : '—') },
              { title: 'Abonos', dataIndex: 'abonos', align: 'right' },
              { title: 'Monto', dataIndex: 'monto', align: 'right', render: soles },
            ]}
            summary={() => (
              <Table.Summary.Row>
                <Table.Summary.Cell index={0} colSpan={3}><span className="font-semibold">Total del lote</span></Table.Summary.Cell>
                <Table.Summary.Cell index={3} align="right"><span className="font-semibold">{abonos}</span></Table.Summary.Cell>
                <Table.Summary.Cell index={4} align="right"><span className="font-semibold">{soles(total)}</span></Table.Summary.Cell>
              </Table.Summary.Row>
            )} />
          {resumen.some((r) => r.cuenta?.formato === 'excel_otros_bancos') && (
            <Alert type="info" showIcon message="Para Interbank, Scotiabank y otros bancos se entrega un Excel con los abonos para cargarlo en su banca por internet." />
          )}
          {hallazgos.length > 0 && (
            <Alert type="error" showIcon message={`No se generó el lote: ${hallazgos.length} problema(s) por corregir`}
              description={(
                <ul className="mt-1 list-disc space-y-1 pl-4 text-sm">
                  {hallazgos.slice(0, 12).map((h, i) => (
                    <li key={i}><b>{[h.empresa, h.colaborador].filter(Boolean).join(' · ')}</b>{h.empresa || h.colaborador ? ': ' : ''}{h.message} <span className="text-gray-500">{h.action}</span></li>
                  ))}
                  {hallazgos.length > 12 && <li>y {hallazgos.length - 12} más.</li>}
                </ul>
              )} />
          )}
        </div>
      )}

      <div className="flex items-center justify-between border-t border-gray-100 pt-3">
        <p className="text-sm text-gray-600"><b>{abonos}</b> abonos · <b>{soles(total)}</b> · {resumen.length} empresa(s)</p>
        <div className="flex gap-2">
          {paso === 1 && <Button onClick={() => setPaso(0)}>Atrás</Button>}
          {paso === 0 && <Button type="primary" disabled={abonos === 0 || faltaCuenta} onClick={() => setPaso(1)}>Revisar</Button>}
          {paso === 1 && <Button type="primary" loading={generando} disabled={!nombre.trim()} onClick={generar}>Generar archivos</Button>}
        </div>
      </div>
    </div>
  );
}

function EmpresaSeleccion({ datos, config, onCambio }) {
  if (!config) return null;
  const { empresa, cuentas, ciclos, boletas, retenciones_por_reintentar: reintentos } = datos;
  const nombreCiclo = Object.fromEntries(ciclos.map((c) => [c.id, c.nombre]));
  const retencionesSinCuenta = boletas.filter((b) => config.boletas.includes(b.id)).flatMap((b) => b.retenciones).filter((r) => !r.listo_para_abono);

  return (
    <section className="rounded-xl border border-gray-200">
      <header className="flex flex-wrap items-center justify-between gap-3 border-b border-gray-100 px-4 py-3">
        <div>
          <p className="font-semibold text-gray-900">{empresa.nombre}</p>
          <p className="text-xs text-gray-500">{ciclos.map((c) => c.nombre).join(', ')} · {config.boletas.length} de {boletas.length} boletas</p>
        </div>
        <div className="flex items-center gap-3">
          <Checkbox checked={config.retenciones} onChange={(e) => onCambio({ retenciones: e.target.checked })}>Incluir retenciones judiciales</Checkbox>
          <Select className="min-w-[260px]" placeholder="Cuenta de cargo" value={config.cuenta} onChange={(v) => onCambio({ cuenta: v })}
            status={config.cuenta ? undefined : 'error'}
            notFoundContent="La empresa no tiene cuentas de haberes activas"
            options={cuentas.map((c) => ({ value: c.id, label: `${c.banco} ${c.tipo_cuenta ?? ''} ${c.numero_enmascarado} · ${FORMATOS[c.formato].ext}` }))} />
        </div>
      </header>
      <Table rowKey="id" size="small" pagination={false} dataSource={boletas} scroll={{ y: 260 }}
        rowSelection={{ selectedRowKeys: config.boletas, onChange: (keys) => onCambio({ boletas: keys }) }}
        columns={[
          { title: 'Colaborador', dataIndex: 'colaborador', render: (v, b) => <div><p>{v}</p><p className="text-xs text-gray-500">{nombreCiclo[b.ciclo_id]}{b.tipo_planilla === 'honorarios' ? ' · Honorarios' : ''}</p></div> },
          { title: 'Banco', render: (_, b) => (b.datos_bancarios_completos ? `${b.banco} ${b.cuenta ?? ''}` : <Tag color="red">Sin datos bancarios</Tag>) },
          { title: 'Retención judicial', render: (_, b) => (b.retenciones.length === 0 ? <span className="text-gray-400">—</span> : b.retenciones.map((r) => (
            <div key={r.retencion_id} className="text-xs">
              {soles(r.monto)} a {r.beneficiario} {!r.listo_para_abono && <Tag color="orange" className="ml-1">Falta cuenta</Tag>}
            </div>
          ))) },
          { title: 'Neto', dataIndex: 'neto', align: 'right', render: soles },
        ]} />
      {config.retenciones && retencionesSinCuenta.length > 0 && (
        <Alert className="m-3" type="warning" showIcon
          message={`${retencionesSinCuenta.length} retención(es) judicial(es) sin cuenta del beneficiario`}
          description="Complétala en el colaborador (⋯ › Retención judicial) o desmarca “Incluir retenciones judiciales” y págala aparte." />
      )}
      {reintentos.length > 0 && (
        <div className="border-t border-gray-100 px-4 py-3">
          <p className="mb-2 text-sm font-medium text-gray-700">Retenciones rechazadas por el banco</p>
          <Checkbox.Group value={config.reintentos} onChange={(v) => onCambio({ reintentos: v })}
            options={reintentos.map((r) => ({ value: r.item_id, label: `${r.beneficiario} · ${soles(r.monto)} · ${r.motivo_rechazo}` }))} />
        </div>
      )}
    </section>
  );
}

function DetalleLote({ loteId, message, onCambio, onReintentar }) {
  const [lote, setLote] = useState(null);
  const [motivos, setMotivos] = useState([]);
  const [rechazos, setRechazos] = useState({});
  const [comprobante, setComprobante] = useState(null);
  const [referencia, setReferencia] = useState('');
  const [guardando, setGuardando] = useState(false);

  const cargar = useCallback(() => api.get(`/pagos-masivos/${loteId}`).then(({ data }) => {
    setLote(data.data);
    setMotivos(data.motivos_rechazo);
  }), [loteId]);
  useEffect(() => { cargar(); }, [cargar]);

  if (!lote) return <div className="flex justify-center py-10"><Spin /></div>;

  const abierto = lote.estado === 'generado';
  const nRechazos = Object.keys(rechazos).length;
  const rechazosSinMotivo = Object.values(rechazos).some((m) => !m);

  const confirmar = async () => {
    setGuardando(true);
    try {
      const datos = new FormData();
      datos.append('comprobante', comprobante);
      if (referencia) datos.append('referencia_banco', referencia);
      Object.entries(rechazos).forEach(([id, motivo], i) => {
        datos.append(`rechazos[${i}][item_id]`, id);
        datos.append(`rechazos[${i}][motivo]`, motivo);
      });
      await api.post(`/pagos-masivos/${loteId}/confirmar`, datos, { headers: { 'Content-Type': 'multipart/form-data' } });
      message.success(nRechazos ? `Pago registrado. ${nRechazos} abono(s) quedaron rechazados.` : 'Pago registrado. Las boletas quedaron pagadas.');
      setRechazos({});
      onCambio?.();
      cargar();
    } catch (e) {
      message.error(errorDe(e, 'No se pudo registrar el pago.'));
    } finally {
      setGuardando(false);
    }
  };

  const anular = () => Modal.confirm({
    title: '¿Anular este lote?',
    content: 'Sus archivos ya no deben cargarse en el banco y las boletas vuelven a estar disponibles para otro pago.',
    okText: 'Anular lote', okButtonProps: { danger: true }, cancelText: 'Cancelar',
    onOk: async () => { await api.patch(`/pagos-masivos/${loteId}/anular`); onCambio?.(); cargar(); },
  });

  const rechazadas = lote.items.filter((i) => i.estado === 'rechazado' && i.tipo === 'haber').map((i) => i.boleta_id);

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <p className="text-lg font-semibold">{lote.nombre} <Tag color={ESTADOS_LOTE[lote.estado]?.color} className="ml-2 align-middle">{ESTADOS_LOTE[lote.estado]?.texto}</Tag></p>
          <p className="text-sm text-gray-500">{lote.empresas.join(', ')} · proceso {dayjs(lote.fecha_proceso).format('DD/MM/YYYY')} · {lote.total_abonos} abonos · {soles(lote.monto_total)}</p>
        </div>
        <div className="flex gap-2">
          {lote.tiene_comprobante && <Button icon={<DownloadOutlined />} onClick={() => descargar(`/pagos-masivos/${loteId}/comprobante`, lote.comprobante_nombre ?? 'constancia')}>Constancia</Button>}
          {lote.estado !== 'anulado' && <Button icon={<DownloadOutlined />} onClick={() => descargar(`/pagos-masivos/${loteId}/zip`, `LOTE_PAGO_${loteId}.zip`).catch((e) => message.error(errorDe(e, 'No se pudo descargar.')))}>Descargar todo (.zip)</Button>}
          {abierto && <Button danger onClick={anular}>Anular</Button>}
        </div>
      </div>

      <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
        {lote.archivos.map((a) => (
          <div key={a.id} className="flex items-center justify-between rounded-xl border border-gray-200 px-4 py-3">
            <div className="min-w-0">
              <p className="flex items-center gap-2 font-medium">{FORMATOS[a.formato].icono}{FORMATOS[a.formato].texto}{a.tipo_planilla === 'honorarios' ? ' · Honorarios' : ''}</p>
              <p className="truncate text-xs text-gray-500">{a.empresa} · {a.abonos} abonos · {soles(a.monto)}{a.rechazados ? ` · ${a.rechazados} rechazados` : ''}</p>
            </div>
            <Button size="small" icon={<DownloadOutlined />} disabled={lote.estado === 'anulado'}
              onClick={() => descargar(`/pagos-masivos/${loteId}/archivos/${a.id}`, a.nombre_archivo).catch((e) => message.error(errorDe(e, 'No se pudo descargar.')))}>
              {FORMATOS[a.formato].ext}
            </Button>
          </div>
        ))}
      </div>

      {abierto && (
        <Alert type="info" showIcon message="Carga cada archivo en la banca por internet de su empresa. Cuando el banco procese el pago, registra aquí el resultado." />
      )}

      <Table rowKey="id" size="small" pagination={false} dataSource={lote.items} scroll={{ y: 300 }}
        columns={[
          { title: 'Beneficiario', dataIndex: 'beneficiario', render: (v, i) => <div><p>{v}</p><p className="text-xs text-gray-500">{i.empresa}{i.tipo === 'retencion_judicial' ? ' · Retención judicial' : ''}</p></div> },
          { title: 'Banco', render: (_, i) => `${i.banco ?? ''} ${i.cuenta ?? ''}` },
          { title: 'Monto', dataIndex: 'monto', align: 'right', render: soles },
          abierto
            ? {
              title: 'Resultado del banco', width: 330, render: (_, i) => (
                <div className="flex items-center gap-2">
                  <Switch size="small" checked={i.id in rechazos} aria-label={`Marcar rechazado ${i.beneficiario}`}
                    onChange={(v) => setRechazos((r) => { const n = { ...r }; if (v) n[i.id] = null; else delete n[i.id]; return n; })} />
                  {i.id in rechazos
                    ? <Select size="small" className="flex-1" placeholder="Motivo del rechazo" value={rechazos[i.id]} status={rechazos[i.id] ? undefined : 'error'}
                      onChange={(m) => setRechazos((r) => ({ ...r, [i.id]: m }))} options={motivos.map((m) => ({ value: m, label: m }))} />
                    : <span className="text-xs text-gray-500">Pagado</span>}
                </div>
              ),
            }
            : { title: 'Estado', render: (_, i) => <div><Tag color={ESTADOS_ITEM[i.estado]?.color}>{ESTADOS_ITEM[i.estado]?.texto}</Tag>{i.motivo_rechazo && <p className="text-xs text-gray-500">{i.motivo_rechazo}</p>}</div> },
        ]} />

      {abierto && (
        <div className="grid grid-cols-1 gap-3 rounded-xl border border-gray-200 p-4 md:grid-cols-[1fr_240px_auto] md:items-end">
          <Upload.Dragger maxCount={1} accept=".pdf,.jpg,.jpeg,.png" beforeUpload={(f) => { setComprobante(f); return false; }}
            onRemove={() => setComprobante(null)} fileList={comprobante ? [comprobante] : []}>
            <p className="text-sm"><InboxOutlined /> Constancia del banco (PDF o imagen)</p>
          </Upload.Dragger>
          <label className="text-sm">
            <span className="mb-1 block text-gray-600">N.° de operación (opcional)</span>
            <Input value={referencia} onChange={(e) => setReferencia(e.target.value)} maxLength={120} />
          </label>
          <Button type="primary" icon={<CheckCircleOutlined />} loading={guardando} disabled={!comprobante || rechazosSinMotivo} onClick={confirmar}>
            {nRechazos ? `Registrar pago (${nRechazos} rechazado${nRechazos > 1 ? 's' : ''})` : 'Registrar pago'}
          </Button>
        </div>
      )}

      {!abierto && rechazadas.length > 0 && (
        <Alert type="warning" showIcon message={`${rechazadas.length} boleta(s) rechazadas siguen aprobadas`}
          description="Corrige la cuenta en la ficha del colaborador y vuelve a pagarlas en un lote nuevo."
          action={<Button size="small" onClick={() => onReintentar(rechazadas)}>Pagar rechazados</Button>} />
      )}
    </div>
  );
}
