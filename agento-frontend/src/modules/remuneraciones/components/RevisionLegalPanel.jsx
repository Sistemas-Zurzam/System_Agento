import { useCallback, useEffect, useState } from 'react';
import { Button, Skeleton, Tag, Tooltip } from 'antd';
import {
  CheckCircleFilled,
  CloseCircleFilled,
  ExclamationCircleFilled,
  InfoCircleOutlined,
  ReloadOutlined,
  SafetyCertificateOutlined,
  UpOutlined,
  DownOutlined,
} from '@ant-design/icons';
import api from '../../../services/api';

/**
 * Revisión legal "antes de calcular" del ciclo (GET /ciclos-remunerativos/:id/revision-legal).
 *
 * Muestra los parámetros que rigen a la fecha de corte (RMV, UIT, EsSalud,
 * ONP) y las revisiones que harían que la planilla incumpla la norma o no se
 * pueda declarar: sueldo por debajo de la RMV, afiliado a AFP sin CUSPP,
 * feriados trabajados sin aprobar, retenciones judiciales vigentes, conceptos
 * sin código PLAME y qué regla de renta de 5ta se aplica este mes. Nunca bloquea el cálculo:
 * los mismos avisos quedan en cada boleta. Diseño: Figma sección 20,
 * "Planilla · Revisión legal antes de calcular".
 */

const ICONO = {
  ok: <CheckCircleFilled style={{ color: '#16A34A' }} />,
  aviso: <ExclamationCircleFilled style={{ color: '#F97316' }} />,
  error: <CloseCircleFilled style={{ color: '#DC2626' }} />,
};

function irA(path) {
  // La app no usa react-router: AppLayout escucha popstate.
  window.history.pushState({}, '', path);
  window.dispatchEvent(new PopStateEvent('popstate'));
}

function soles(valor) {
  return `S/ ${Number(valor ?? 0).toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
}

function porcentaje(tasa) {
  return `${Number((Number(tasa ?? 0) * 100).toFixed(2))}%`;
}

function AccionRevision({ revision }) {
  if (revision.accion === 'parametros') {
    return <Button size="small" onClick={() => irA('/parametros-remunerativos')}>Ir a Parámetros</Button>;
  }
  if (revision.accion === 'asistencias') {
    return <Button size="small" onClick={() => irA('/nominas/asistencias')}>Revisar en Asistencias</Button>;
  }
  if (revision.accion === 'conceptos') {
    return <Button size="small" onClick={() => irA('/catalogos-sunat')}>Asignar código PLAME</Button>;
  }
  if (revision.accion === 'colaborador' && revision.colaboradores?.length) {
    const primero = revision.colaboradores[0];
    const texto = revision.clave === 'sueldo_bajo_rmv' ? 'Actualizar sueldo' : 'Completar datos';
    return (
      <Tooltip title={revision.colaboradores.length > 1 ? `Abre la ficha de ${primero.nombre}; hay ${revision.colaboradores.length} en total` : `Abre la ficha de ${primero.nombre}`}>
        <Button size="small" onClick={() => irA(`/nominas/personas/${primero.id}`)}>{texto}</Button>
      </Tooltip>
    );
  }
  return null;
}

export default function RevisionLegalPanel({ cicloId, cicloNombre, refrescarCon }) {
  const [datos, setDatos] = useState(null);
  const [cargadoPara, setCargadoPara] = useState(null);
  const [error, setError] = useState(false);
  const [abierto, setAbierto] = useState(true);
  const [recarga, setRecarga] = useState(0);

  const clave = `${cicloId}|${refrescarCon ?? ''}|${recarga}`;
  const loading = Boolean(cicloId) && cargadoPara !== clave;

  useEffect(() => {
    if (!cicloId) return undefined;
    let activo = true;
    api.get(`/ciclos-remunerativos/${cicloId}/revision-legal`)
      .then(({ data }) => {
        if (!activo) return;
        setDatos(data);
        setError(false);
        // Si todo está en orden, el panel queda cerrado para no ocupar espacio.
        setAbierto((data?.por_resolver ?? 0) > 0);
      })
      .catch(() => activo && setError(true))
      .finally(() => activo && setCargadoPara(clave));
    return () => { activo = false; };
  }, [cicloId, clave]);

  const cargar = useCallback(() => setRecarga((n) => n + 1), []);

  if (!cicloId) return null;

  const porResolver = datos?.por_resolver ?? 0;
  const revisiones = datos?.revisiones ?? [];
  const listas = revisiones.filter((r) => r.estado === 'ok').length;
  const p = datos?.parametros;

  return (
    <section className="overflow-hidden rounded-lg border border-gray-300 bg-white" aria-label="Revisión legal antes de calcular">
      <header className="flex flex-wrap items-center gap-3 px-4 py-3">
        <SafetyCertificateOutlined style={{ color: '#004693', fontSize: 18 }} aria-hidden />
        <div className="min-w-0 flex-1">
          <h3 className="text-sm font-semibold text-gray-900">
            Revisión legal antes de calcular{cicloNombre ? ` · ${cicloNombre}` : ''}
          </h3>
          <p className="text-xs text-gray-500">
            {loading && !datos ? 'Revisando…' : `${listas} de ${revisiones.length} revisiones listas. Puedes calcular igual: los avisos también quedan en cada boleta.`}
          </p>
        </div>
        {datos && (porResolver > 0
          ? <Tag color="orange">{porResolver} por resolver</Tag>
          : <Tag color="green">Todo en orden</Tag>)}
        <Tooltip title="Volver a revisar">
          <Button size="small" type="text" icon={<ReloadOutlined />} loading={loading} onClick={cargar} aria-label="Volver a revisar" />
        </Tooltip>
        <Button size="small" type="text" icon={abierto ? <UpOutlined /> : <DownOutlined />} onClick={() => setAbierto((v) => !v)} aria-expanded={abierto}>
          {abierto ? 'Ocultar' : 'Ver detalle'}
        </Button>
      </header>

      {abierto && (
        <div className="border-t border-gray-200">
          {error && (
            <p className="px-4 py-3 text-xs text-red-600">No se pudo cargar la revisión legal. Puedes calcular igual; los avisos se verán en cada boleta.</p>
          )}
          {loading && !datos && <div className="px-4 py-3"><Skeleton active paragraph={{ rows: 3 }} title={false} /></div>}
          {revisiones.map((r) => (
            <div key={r.clave} className="flex items-start gap-3 border-b border-gray-100 px-4 py-2.5 last:border-b-0">
              <span className="mt-0.5 text-base" aria-label={r.estado}>{ICONO[r.estado] ?? ICONO.ok}</span>
              <div className="min-w-0 flex-1">
                <p className="text-sm font-semibold text-gray-900">{r.titulo}</p>
                <p className="text-xs text-gray-600">{r.detalle}</p>
              </div>
              <AccionRevision revision={r} />
            </div>
          ))}
          {p && (
            <div className="flex flex-wrap items-center gap-x-4 gap-y-1 bg-gray-50 px-4 py-2 text-[11px] text-gray-500">
              <InfoCircleOutlined aria-hidden />
              <span>RMV {soles(p.rmv)}</span>
              <span>Asig. familiar {soles(p.asignacion_familiar)}</span>
              <span>UIT {soles(p.uit)}</span>
              <span>EsSalud {porcentaje(p.tasa_essalud)}</span>
              <span>ONP {porcentaje(p.tasa_onp)}</span>
              <span>Deducción 5ta {p.deduccion_5ta_uit} UIT</span>
              <span>Régimen {p.regimen}</span>
              <span className="text-gray-400">Fuentes: DS 015-2026-TR (RMV), UIT del año, TUO LIR y SBS.</span>
            </div>
          )}
        </div>
      )}
    </section>
  );
}
