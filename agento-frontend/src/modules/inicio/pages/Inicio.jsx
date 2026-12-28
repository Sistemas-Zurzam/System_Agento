import { ArrowRightOutlined, CaretDownOutlined, RightOutlined } from '@ant-design/icons';
import { Button, Skeleton } from 'antd';
import { useState } from 'react';
import EtiquetaImpacto from '../components/EtiquetaImpacto';
import { fechaLarga, saludo } from '../utils/fechasInicio';

/**
 * Inicio · Pendientes (Figma «Agento · Rediseño 2026»: 20:303 escritorio,
 * 47:3132 móvil). Todo lo que se muestra sale de `resumen`
 * (useResumenInicio): no hay cifras de ejemplo.
 */

const LIMITE_PENDIENTES = 6;

function Tarjeta({ className = '', children }) {
  return (
    <section className={`overflow-hidden rounded-lg border border-gray-300 bg-white ${className}`}>
      {children}
    </section>
  );
}

function Kpi({ titulo, dato, destacado, borde }) {
  return (
    <div className={`flex min-w-0 flex-1 flex-col gap-1.5 px-5 py-[18px] ${borde ? 'border-gray-300 sm:border-l' : ''}`}>
      <p className="text-[11px] font-bold tracking-[0.66px] text-gray-700 uppercase">{titulo}</p>
      <p className={`text-[28px] leading-tight font-bold ${destacado ? 'text-agento-blue' : 'text-gray-900'}`}>
        {dato?.valor ?? '—'}
      </p>
      <p className="truncate text-xs font-medium text-gray-700">{dato?.detalle ?? 'Sin permiso para ver este dato'}</p>
    </div>
  );
}

function KpiMovil({ titulo, valor }) {
  return (
    <div className="flex min-w-0 flex-1 flex-col gap-0.5 rounded-lg border border-gray-300 bg-white p-3">
      <p className="truncate text-xs leading-4 font-medium text-gray-700">{titulo}</p>
      <p className="text-lg leading-[26px] font-bold text-gray-900">{valor ?? '—'}</p>
    </div>
  );
}

function AccionPendiente({ pendiente, onIr }) {
  return (
    <button
      type="button"
      onClick={() => onIr(pendiente.accion.ruta, pendiente.empresa.id)}
      className="cursor-pointer text-left text-[13px] font-bold whitespace-nowrap text-agento-blue hover:underline"
    >
      {pendiente.accion.texto} <ArrowRightOutlined className="text-xs" />
    </button>
  );
}

function PendientesDeHoy({ pendientes, cargando, onIr }) {
  const [verTodos, setVerTodos] = useState(false);
  const visibles = verTodos ? pendientes : pendientes.slice(0, LIMITE_PENDIENTES);

  return (
    <Tarjeta className="flex min-w-0 flex-1 flex-col">
      <header className="flex items-center border-b border-gray-300 px-5 py-4">
        <h2 className="text-base font-bold text-gray-900">Pendientes de hoy</h2>
        <span className="flex-1" />
        {pendientes.length > LIMITE_PENDIENTES && (
          <button
            type="button"
            onClick={() => setVerTodos((v) => !v)}
            className="cursor-pointer text-[13px] font-semibold text-agento-blue hover:underline"
          >
            {verTodos ? 'Ver menos' : `Ver todos (${pendientes.length})`}
          </button>
        )}
      </header>

      {cargando ? (
        <div className="p-5"><Skeleton active paragraph={{ rows: 4 }} title={false} /></div>
      ) : pendientes.length === 0 ? (
        <p className="px-5 py-10 text-center text-sm text-gray-700">
          No hay pendientes por hoy. Todo está al día.
        </p>
      ) : (
        <div className="overflow-x-auto">
          <table className="w-full min-w-[640px] border-collapse text-left">
            <thead>
              <tr className="border-b border-gray-300 bg-gray-100 text-[11px] font-bold tracking-[0.66px] text-gray-700 uppercase">
                <th className="w-[130px] px-5 py-2.5 font-bold">Empresa</th>
                <th className="px-3 py-2.5 font-bold">Pendiente</th>
                <th className="w-[170px] px-3 py-2.5 font-bold">Impacto</th>
                <th className="w-[150px] px-5 py-2.5"><span className="sr-only">Acción</span></th>
              </tr>
            </thead>
            <tbody>
              {visibles.map((p) => (
                <tr key={p.key} className="border-b border-gray-300 last:border-b-0">
                  <td className="px-5 py-3.5 text-[13px] font-bold text-gray-700 uppercase">{p.empresa.nombre}</td>
                  <td className="px-3 py-3.5 text-sm font-medium text-gray-900">{p.texto}</td>
                  <td className="px-3 py-3.5"><EtiquetaImpacto tono={p.impacto.tono}>{p.impacto.texto}</EtiquetaImpacto></td>
                  <td className="px-5 py-3.5"><AccionPendiente pendiente={p} onIr={onIr} /></td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </Tarjeta>
  );
}

function PendientesMovil({ pendientes, cargando, onIr }) {
  if (cargando) return <Tarjeta className="p-4"><Skeleton active paragraph={{ rows: 3 }} title={false} /></Tarjeta>;
  if (pendientes.length === 0) {
    return <Tarjeta className="px-4 py-8 text-center text-sm text-gray-700">No hay pendientes por hoy.</Tarjeta>;
  }

  return (
    <Tarjeta>
      {pendientes.slice(0, LIMITE_PENDIENTES).map((p) => (
        <button
          key={p.key}
          type="button"
          onClick={() => onIr(p.accion.ruta, p.empresa.id)}
          className="flex w-full cursor-pointer items-center gap-2.5 border-b border-gray-300 px-3.5 py-3 text-left last:border-b-0"
        >
          <span className="flex min-w-0 flex-1 flex-col items-start gap-[3px]">
            <span className="text-xs leading-4 font-medium text-gray-700 uppercase">{p.empresa.nombre}</span>
            <span className="text-sm leading-5 font-medium text-gray-900">{p.texto}</span>
            <EtiquetaImpacto tono={p.impacto.tono} redondeada>{p.impacto.texto}</EtiquetaImpacto>
          </span>
          <RightOutlined className="text-base text-gray-700" />
        </button>
      ))}
    </Tarjeta>
  );
}

function AsistenciaSemana({ semana }) {
  const ALTO = 100;

  return (
    <Tarjeta className="flex flex-col gap-3.5 px-5 py-4">
      <header className="flex items-start">
        <h2 className="text-[15px] font-bold text-gray-900">Asistencia de la semana</h2>
        <span className="flex-1" />
        <span className="text-[15px] font-bold text-agento-blue">
          {semana?.porcentaje != null ? `${semana.porcentaje} %` : '—'}
        </span>
      </header>
      {!semana ? (
        <Skeleton active paragraph={{ rows: 3 }} title={false} />
      ) : (
        <div className="flex items-end gap-3.5" role="img" aria-label="Porcentaje de asistencia por día de la semana">
          {semana.barras.map(({ dia, porcentaje, esHoy }) => (
            <div key={dia.format('YYYY-MM-DD')} className="flex min-w-0 flex-1 flex-col items-center gap-1.5">
              <div className="flex w-full justify-center" style={{ height: ALTO }}>
                <div
                  title={porcentaje != null ? `${dia.format('dddd D')}: ${porcentaje} %` : `${dia.format('dddd D')}: sin datos`}
                  className={`mt-auto w-[18px] rounded-[3px] ${esHoy ? 'bg-agento-blue' : 'bg-agento-chart-bar'} ${porcentaje == null ? 'opacity-30' : ''}`}
                  style={{ height: porcentaje != null ? Math.max(4, Math.round((porcentaje / 100) * ALTO)) : 4 }}
                />
              </div>
              <span className="text-[11px] font-semibold text-gray-700 uppercase">{dia.format('dd').charAt(0)}</span>
            </div>
          ))}
        </div>
      )}
    </Tarjeta>
  );
}

function VencimientosLegales({ vencimientos, cargando }) {
  return (
    <Tarjeta className="flex flex-1 flex-col">
      <header className="border-b border-gray-300 px-5 pt-4 pb-3">
        <h2 className="text-[15px] font-bold text-gray-900">Vencimientos legales</h2>
      </header>
      {cargando ? (
        <div className="p-5"><Skeleton active paragraph={{ rows: 3 }} title={false} /></div>
      ) : vencimientos.length === 0 ? (
        <p className="px-5 py-8 text-center text-sm text-gray-700">Sin vencimientos próximos.</p>
      ) : (
        vencimientos.map((v) => (
          <div
            key={v.key}
            className={`flex items-center gap-3 border-b border-gray-300 px-5 py-2.5 last:border-b-0 ${v.alerta ? 'bg-amber-100' : ''}`}
          >
            <div className="flex w-10 shrink-0 flex-col items-center rounded-md border border-agento-chart-bar bg-agento-brand-subtle px-2 py-1 font-bold">
              <span className="text-[15px] leading-tight text-agento-blue">{v.fecha.format('DD')}</span>
              <span className="text-[9px] leading-tight text-agento-brand-muted uppercase">
                {v.fecha.format('MMM').replace('.', '')}
              </span>
            </div>
            <div className="flex min-w-0 flex-1 flex-col">
              <span className="text-[13px] font-bold text-gray-900">{v.titulo}</span>
              <span className="truncate text-xs text-gray-700">{v.detalle}</span>
            </div>
            {v.alerta && (
              <span className="rounded bg-amber-500 px-2 py-[3px] text-[11px] font-semibold whitespace-nowrap text-gray-900">
                {v.alerta}
              </span>
            )}
          </div>
        ))
      )}
    </Tarjeta>
  );
}

export default function Inicio({ user, resumen, onIr }) {
  const nombre = (user?.name ?? '').trim().split(/\s+/)[0] ?? '';
  const titulo = `${saludo()}${nombre ? `, ${nombre}` : ''}`;
  const { pendientes, kpis, vencimientos, semana, cargando, mes, empresasConPendientes, puedeNomina, puedeAsistencia } = resumen;

  const resumenPendientes = cargando
    ? 'Cargando pendientes…'
    : pendientes.length === 0
      ? 'Sin pendientes'
      : `${pendientes.length} pendiente${pendientes.length === 1 ? '' : 's'} en ${empresasConPendientes} empresa${empresasConPendientes === 1 ? '' : 's'}`;

  const irAlCierre = puedeNomina && (
    <Button type="primary" onClick={() => onIr('/nominas/remuneraciones')} className="!h-auto !rounded-md !px-4 !py-2.5 !text-sm !font-semibold">
      Ir al cierre de {mes}
    </Button>
  );

  return (
    <div className="flex flex-col gap-5 font-manrope">
      {/* Móvil: saludo sobre la franja oscura */}
      <div className="-mx-4 -mt-5 flex items-center gap-2.5 bg-agento-nav px-4 py-2.5 sm:-mx-6 sm:-mt-6 sm:px-6 lg:hidden">
        <div className="flex min-w-0 flex-1 flex-col gap-px">
          <h1 className="truncate text-lg leading-[26px] font-bold text-white">{titulo}</h1>
          <p className="text-xs leading-4 font-medium text-agento-nav-text">{fechaLarga()}</p>
        </div>
        {user?.empresa?.nombre_comercial && (
          <span className="shrink-0 rounded-full border border-agento-nav-section px-2.5 py-[5px] text-xs leading-4 font-medium text-white uppercase">
            {user.empresa.nombre_comercial} <CaretDownOutlined className="text-[10px]" />
          </span>
        )}
      </div>

      {/* Escritorio: saludo y acción principal */}
      <div className="hidden items-end gap-4 lg:flex">
        <div className="flex min-w-0 flex-1 flex-col gap-1">
          <h1 className="text-[26px] font-bold text-gray-900">{titulo}</h1>
          <p className="text-sm text-gray-700">{fechaLarga()} · {resumenPendientes}</p>
        </div>
        {irAlCierre}
      </div>

      {(puedeNomina || puedeAsistencia) && (
        <>
          <Tarjeta className="hidden sm:flex">
            <Kpi titulo="Excepciones de asistencia" dato={kpis.excepciones} destacado />
            <Kpi titulo="Períodos sin cerrar" dato={kpis.periodosSinCerrar} borde />
            <Kpi titulo="Planillas por aprobar" dato={kpis.porAprobar} borde />
            <Kpi titulo="Próximo vencimiento" dato={kpis.vencimiento} borde />
          </Tarjeta>
          <div className="flex gap-2.5 sm:hidden">
            <KpiMovil titulo="Excepciones" valor={kpis.excepciones?.valor} />
            <KpiMovil titulo="Por aprobar" valor={kpis.porAprobar?.valor} />
            <KpiMovil titulo="Vence" valor={kpis.vencimiento?.valor} />
          </div>
        </>
      )}

      <div className="hidden gap-5 lg:flex">
        <PendientesDeHoy pendientes={pendientes} cargando={cargando} onIr={onIr} />
        <div className="flex w-[380px] shrink-0 flex-col gap-5">
          {puedeAsistencia && <AsistenciaSemana semana={semana} />}
          {puedeNomina && <VencimientosLegales vencimientos={vencimientos} cargando={cargando} />}
        </div>
      </div>

      <div className="flex flex-col gap-3 lg:hidden">
        <h2 className="text-[15px] leading-[23px] font-bold text-gray-900">Pendientes de hoy</h2>
        <PendientesMovil pendientes={pendientes} cargando={cargando} onIr={onIr} />
        {irAlCierre && <div className="[&_.ant-btn]:w-full [&_.ant-btn]:justify-start">{irAlCierre}</div>}
      </div>
    </div>
  );
}
