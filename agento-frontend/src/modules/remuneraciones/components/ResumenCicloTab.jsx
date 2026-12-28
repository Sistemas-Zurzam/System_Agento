import { useEffect, useState } from 'react';
import { Button, Empty, Skeleton, Tag, Tooltip } from 'antd';
import {
  ArrowDownOutlined,
  ArrowUpOutlined,
  CalendarOutlined,
  CheckOutlined,
  ExclamationCircleFilled,
  InfoCircleFilled,
  ReloadOutlined,
} from '@ant-design/icons';
import api from '../../../services/api';

/**
 * Resumen del ciclo (pestaña por defecto de Gestión de remuneraciones).
 * Figma sección 20, "Resumen · Dashboard": avance del ciclo, KPIs frente al
 * ciclo anterior, tendencia del costo laboral, pendientes con su acción,
 * composición del costo, costo por área y próximos vencimientos.
 * Datos: GET /ciclos-remunerativos/:id/dashboard.
 */

const PRIMARIO = '#004693';

function soles(valor, decimales = 0) {
  return `S/ ${Number(valor ?? 0).toLocaleString('es-PE', { minimumFractionDigits: decimales, maximumFractionDigits: decimales })}`;
}

function fecha(iso) {
  if (!iso) return 'Según cronograma';
  const [a, m, d] = iso.split('-');
  return `${d}/${m}/${a}`;
}

function diasHasta(iso) {
  if (!iso) return null;
  const hoy = new Date(); hoy.setHours(0, 0, 0, 0);
  const objetivo = new Date(`${iso}T00:00:00`);
  return Math.round((objetivo - hoy) / 86400000);
}

function Tarjeta({ titulo, accion, children, className = '' }) {
  return (
    <section className={`rounded-lg border border-gray-300 bg-white p-4 ${className}`}>
      <header className="mb-3 flex items-center justify-between gap-2">
        <h3 className="text-sm font-semibold text-gray-900">{titulo}</h3>
        {accion}
      </header>
      {children}
    </section>
  );
}

function Variacion({ actual, anterior, invertir = false }) {
  if (anterior === null || anterior === undefined || Number(anterior) === 0) {
    return <span className="text-[11px] text-gray-400">Sin ciclo anterior</span>;
  }
  const delta = ((Number(actual) - Number(anterior)) / Number(anterior)) * 100;
  if (Math.abs(delta) < 0.05) return <span className="text-[11px] text-gray-500">Igual al ciclo anterior</span>;
  const sube = delta > 0;
  const bueno = invertir ? !sube : sube;
  return (
    <span className={`text-[11px] font-medium ${bueno ? 'text-green-700' : 'text-red-600'}`}>
      {sube ? <ArrowUpOutlined /> : <ArrowDownOutlined />} {Math.abs(delta).toFixed(1)}% vs. anterior
    </span>
  );
}

function Kpi({ etiqueta, valor, anterior, ayuda, destacado = false, invertir = false }) {
  return (
    <div className={`rounded-lg border p-3 ${destacado ? 'border-[#004693] bg-[#004693] text-white' : 'border-gray-300 bg-white'}`}>
      <Tooltip title={ayuda}>
        <p className={`text-xs ${destacado ? 'text-blue-100' : 'text-gray-500'}`}>{etiqueta}</p>
      </Tooltip>
      <p className="mt-1 text-xl font-semibold">{soles(valor)}</p>
      {destacado
        ? <span className="text-[11px] text-blue-100">{anterior ? `${(((valor - anterior) / anterior) * 100).toFixed(1)}% vs. anterior` : 'Sin ciclo anterior'}</span>
        : <Variacion actual={valor} anterior={anterior} invertir={invertir} />}
    </div>
  );
}

function Avance({ pasos }) {
  return (
    <ol className="grid grid-cols-2 gap-2 rounded-lg border border-gray-300 bg-white p-3 sm:grid-cols-5" aria-label="Avance del ciclo">
      {pasos.map((paso, i) => (
        <li key={paso.clave} className="flex items-center gap-2">
          <span
            className={`flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-xs font-semibold ${
              paso.estado === 'hecho' ? 'bg-green-600 text-white' : paso.estado === 'actual' ? 'border-2 border-[#004693] text-[#004693]' : 'border border-gray-300 text-gray-400'
            }`}
            aria-hidden
          >
            {paso.estado === 'hecho' ? <CheckOutlined /> : i + 1}
          </span>
          <div className="min-w-0">
            <p className={`truncate text-xs font-semibold ${paso.estado === 'pendiente' ? 'text-gray-400' : 'text-gray-900'}`}>{paso.nombre}</p>
            <p className="truncate text-[11px] text-gray-500">{paso.detalle}</p>
          </div>
        </li>
      ))}
    </ol>
  );
}

function Tendencia({ datos }) {
  const max = Math.max(1, ...datos.map((d) => d.costo_laboral));
  return (
    <div className="flex h-44 items-end gap-3" role="img" aria-label="Costo laboral por ciclo">
      {datos.map((d) => (
        <div key={d.ciclo_id} className="flex h-full flex-1 flex-col items-center justify-end gap-1">
          <span className="text-[10px] text-gray-500">{soles(d.costo_laboral)}</span>
          <div
            className="w-full max-w-12 rounded-t"
            style={{ height: `${Math.max(4, (d.costo_laboral / max) * 120)}px`, backgroundColor: d.actual ? PRIMARIO : '#BFD3EA' }}
            title={`${d.nombre}: ${soles(d.costo_laboral, 2)}`}
          />
          <span className={`text-[11px] capitalize ${d.actual ? 'font-semibold text-gray-900' : 'text-gray-500'}`}>{d.mes}</span>
        </div>
      ))}
    </div>
  );
}

const COLORES = { neto: PRIMARIO, retenciones: '#F97316', otros_descuentos: '#9CA3AF', aporte_empleador: '#16A34A', provisiones: '#7C3AED' };

function Composicion({ partes }) {
  return (
    <div>
      <div className="flex h-3 overflow-hidden rounded-full bg-gray-100" role="img" aria-label="Composición del costo laboral">
        {partes.map((p) => <div key={p.clave} style={{ width: `${p.porcentaje}%`, backgroundColor: COLORES[p.clave] }} title={`${p.nombre}: ${p.porcentaje}%`} />)}
      </div>
      <ul className="mt-3 space-y-1.5">
        {partes.map((p) => (
          <li key={p.clave} className="flex items-center justify-between gap-2 text-xs">
            <span className="flex items-center gap-2 text-gray-700"><span className="h-2.5 w-2.5 rounded-sm" style={{ backgroundColor: COLORES[p.clave] }} />{p.nombre}</span>
            <span className="font-medium text-gray-900">{soles(p.monto)} <span className="text-gray-400">· {p.porcentaje}%</span></span>
          </li>
        ))}
      </ul>
    </div>
  );
}

function CostoPorArea({ areas }) {
  if (!areas.length) return <p className="text-xs text-gray-400">Sin boletas calculadas.</p>;
  const max = Math.max(1, ...areas.map((a) => a.costo));
  return (
    <ul className="space-y-2">
      {areas.map((a) => (
        <li key={a.area}>
          <div className="flex justify-between text-xs"><span className="text-gray-700">{a.area} <span className="text-gray-400">· {a.colaboradores}</span></span><span className="font-medium">{soles(a.costo)}</span></div>
          <div className="mt-1 h-1.5 rounded-full bg-gray-100"><div className="h-1.5 rounded-full" style={{ width: `${(a.costo / max) * 100}%`, backgroundColor: PRIMARIO }} /></div>
        </li>
      ))}
    </ul>
  );
}

export default function ResumenCicloTab({ cicloId, refrescarCon, onIrATab }) {
  const [datos, setDatos] = useState(null);
  const [cargadoPara, setCargadoPara] = useState(null);
  const [error, setError] = useState(false);
  const [recarga, setRecarga] = useState(0);
  const clave = `${cicloId}|${refrescarCon ?? ''}|${recarga}`;
  const loading = Boolean(cicloId) && cargadoPara !== clave;

  useEffect(() => {
    if (!cicloId) return undefined;
    let activo = true;
    api.get(`/ciclos-remunerativos/${cicloId}/dashboard`)
      .then(({ data }) => { if (activo) { setDatos(data); setError(false); } })
      .catch(() => activo && setError(true))
      .finally(() => activo && setCargadoPara(clave));
    return () => { activo = false; };
  }, [cicloId, clave]);

  if (!cicloId) return <Empty description="Elige un ciclo para ver su resumen" />;
  if (loading && !datos) return <Skeleton active paragraph={{ rows: 10 }} />;
  if (error && !datos) return <Empty description="No se pudo cargar el resumen del ciclo" />;
  if (!datos) return null;

  const k = datos.kpis;
  const a = datos.kpis_anterior;

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="text-sm text-gray-600">
          <span className="font-semibold text-gray-900">{datos.ciclo.nombre} · {datos.ciclo.empresa}</span>
          {' · '}{k.colaboradores} colaboradores{datos.ciclo_anterior ? ` · comparado con ${datos.ciclo_anterior}` : ''}
        </p>
        <Button size="small" type="text" icon={<ReloadOutlined />} loading={loading} onClick={() => setRecarga((n) => n + 1)}>Actualizar</Button>
      </div>

      <Avance pasos={datos.avance} />

      <div className="grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-6">
        <Kpi destacado etiqueta="Costo laboral del mes" valor={k.costo_laboral} anterior={a?.costo_laboral} ayuda="Ingresos brutos + EsSalud + provisiones" />
        <Kpi etiqueta="Ingresos brutos" valor={k.ingresos_brutos} anterior={a?.ingresos_brutos} ayuda="Suma de ingresos de las boletas" />
        <Kpi etiqueta="Neto a pagar" valor={k.neto} anterior={a?.neto} ayuda="Lo que reciben los colaboradores" />
        <Kpi etiqueta="Retenciones" valor={k.retenciones} anterior={a?.retenciones} ayuda="AFP, ONP y renta retenidas al trabajador" invertir />
        <Kpi etiqueta="EsSalud (empleador)" valor={k.aporte_empleador} anterior={a?.aporte_empleador} ayuda="Aporte del empleador, se paga con el PLAME" invertir />
        <Kpi etiqueta="Provisiones" valor={k.provisiones} anterior={a?.provisiones} ayuda="CTS, gratificación, bonificación y vacaciones (referencial)" invertir />
      </div>

      <div className="grid grid-cols-1 gap-3 lg:grid-cols-3">
        <Tarjeta titulo="Costo laboral por mes" className="lg:col-span-2">
          <Tendencia datos={datos.tendencia} />
        </Tarjeta>
        <Tarjeta titulo="Pendientes" accion={datos.pendientes.length ? <Tag color="orange">{datos.pendientes.length}</Tag> : <Tag color="green">Al día</Tag>}>
          {datos.pendientes.length === 0 && <p className="text-xs text-gray-500">No hay nada pendiente en este ciclo.</p>}
          <ul className="space-y-2.5">
            {datos.pendientes.map((p) => (
              <li key={p.clave} className="flex items-start gap-2">
                {p.tono === 'aviso' ? <ExclamationCircleFilled style={{ color: '#F97316' }} className="mt-0.5" /> : <InfoCircleFilled style={{ color: PRIMARIO }} className="mt-0.5" />}
                <div className="min-w-0 flex-1">
                  <p className="text-xs font-semibold text-gray-900">{p.titulo}</p>
                  <p className="text-[11px] text-gray-500">{p.detalle}</p>
                </div>
                <Button size="small" onClick={() => onIrATab?.(p.tab)}>{p.accion}</Button>
              </li>
            ))}
          </ul>
        </Tarjeta>
      </div>

      <div className="grid grid-cols-1 gap-3 lg:grid-cols-3">
        <Tarjeta titulo="Composición del costo">
          <Composicion partes={datos.composicion} />
          {datos.retenciones.length > 0 && (
            <p className="mt-3 text-[11px] text-gray-500">Retenciones: {datos.retenciones.map((r) => `${r.nombre} ${soles(r.monto)}`).join(' · ')}</p>
          )}
        </Tarjeta>
        <Tarjeta titulo="Costo por área">
          <CostoPorArea areas={datos.por_area} />
        </Tarjeta>
        <Tarjeta titulo="Próximos vencimientos">
          <ul className="space-y-2.5">
            {datos.vencimientos.map((v) => {
              const dias = diasHasta(v.fecha);
              return (
                <li key={v.nombre} className="flex items-start gap-2">
                  <CalendarOutlined className="mt-0.5 text-gray-400" />
                  <div className="min-w-0 flex-1">
                    <p className="text-xs font-semibold text-gray-900">{v.nombre}</p>
                    <p className="text-[11px] text-gray-500">{v.detalle}</p>
                  </div>
                  <div className="text-right">
                    <p className="text-xs font-medium text-gray-900">{fecha(v.fecha)}</p>
                    {dias !== null && (
                      <p className={`text-[11px] ${dias < 0 ? 'text-red-600' : dias <= 3 ? 'text-orange-600' : 'text-gray-400'}`}>
                        {dias < 0 ? `Venció hace ${-dias} d` : dias === 0 ? 'Hoy' : `En ${dias} d`}
                      </p>
                    )}
                  </div>
                </li>
              );
            })}
          </ul>
        </Tarjeta>
      </div>
    </div>
  );
}
