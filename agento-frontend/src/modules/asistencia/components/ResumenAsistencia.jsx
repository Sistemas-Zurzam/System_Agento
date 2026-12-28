import { ArrowRightOutlined } from '@ant-design/icons';
import { Button } from 'antd';
import dayjs from 'dayjs';
import Insignia from '../../../components/Insignia';

/**
 * Asistencias · Resumen (Figma 24:1097). Todo sale de lo que
 * GestionAsistencias ya cargó para el rango elegido: estadísticas,
 * incidencias, horas extra, permisos, gestiones y períodos.
 */

const diaDe = (valor) => dayjs(valor ? String(valor).slice(0, 10) : valor);
const MESES = (fecha) => fecha.format('MMMM');

const TIPOS_INCIDENCIA = {
  dia_sin_clasificar: 'Rotativo sin planificar',
  marcacion_incompleta: 'Marcación incompleta',
  falta: 'Falta',
  horario_desplazado: 'Horario desplazado',
  horas_incompletas: 'Horas incompletas',
  trabajo_en_descanso: 'Trabajo en descanso',
  sin_descanso_semanal: 'Semana sin descanso',
  descanso_flexible_incompleto: 'Descanso flexible incompleto',
  semana_rotativa_omitida: 'Semana rotativa omitida',
};

/** Meses (del actual hacia atrás, máx. 3) sin ningún período de asistencia que los cubra. */
function mesesSinPeriodo(periodos, hoy) {
  if (!periodos.length) return [];
  const faltantes = [];
  for (let i = 2; i >= 0; i -= 1) {
    const mes = hoy.subtract(i, 'month');
    const inicio = mes.startOf('month');
    const fin = mes.endOf('month');
    const cubierto = periodos.some((p) => !diaDe(p.fecha_inicio).isAfter(fin, 'day') && !diaDe(p.fecha_fin).isBefore(inicio, 'day'));
    if (!cubierto) faltantes.push(mes);
  }
  return faltantes;
}

function Tarjeta({ className = '', children }) {
  return <section className={`overflow-hidden rounded-lg border border-gray-300 bg-white ${className}`}>{children}</section>;
}

function Kpi({ titulo, valor, accion, onClick }) {
  return (
    <Tarjeta className="flex flex-col gap-1 px-3 py-3.5">
      <p className="text-[13px] leading-[18px] text-gray-700">{titulo}</p>
      <p className="text-[26px] leading-[34px] font-bold text-gray-900 tabular-nums">{valor}</p>
      <button type="button" onClick={onClick} className="cursor-pointer self-start text-[13px] leading-[18px] font-medium text-agento-blue hover:underline">
        {accion} <ArrowRightOutlined className="text-[11px]" />
      </button>
    </Tarjeta>
  );
}

function FilaDato({ etiqueta, valor }) {
  return (
    <div className="flex items-center justify-between text-sm leading-5">
      <span className="text-gray-700">{etiqueta}</span>
      <span className="font-medium text-gray-900 tabular-nums">{valor}</span>
    </div>
  );
}

export default function ResumenAsistencia({ rango, stats, incidencias, horasExtra, permisos, gestiones, periodos, puedeGestionarPeriodos, onIr }) {
  const hoy = dayjs();
  const faltantes = mesesSinPeriodo(periodos, hoy);
  const periodoActual = periodos.find((p) => !diaDe(p.fecha_inicio).isAfter(hoy, 'day') && !diaDe(p.fecha_fin).isBefore(hoy, 'day'))
    ?? periodos[0];

  const heporAprobar = horasExtra.filter((h) => h.estado === 'pendiente' || h.estado === 'aprobado_gerencia').length;
  const solicitudesPendientes = permisos.filter((p) => p.estado === 'pendiente').length
    + gestiones.filter((g) => String(g.estado).includes('pendiente')).length;

  // Incidencias por tipo: colaboradores distintos y cuántas siguen pendientes.
  const porTipo = Object.values(incidencias.reduce((acc, inc) => {
    const fila = acc[inc.tipo] ?? { tipo: inc.tipo, colaboradores: new Set(), pendientes: 0, total: 0 };
    fila.colaboradores.add(inc.colaborador?.id ?? inc.colaborador_id);
    fila.total += 1;
    if (inc.estado === 'pendiente') fila.pendientes += 1;
    acc[inc.tipo] = fila;
    return acc;
  }, {})).sort((a, b) => b.pendientes - a.pendientes || b.total - a.total);

  let avance = null;
  if (periodoActual) {
    const inicio = diaDe(periodoActual.fecha_inicio);
    const fin = diaDe(periodoActual.fecha_fin);
    const total = fin.diff(inicio, 'day') + 1;
    const transcurridos = Math.min(total, Math.max(0, hoy.diff(inicio, 'day') + 1));
    avance = { inicio, fin, total, transcurridos, porcentaje: Math.round((transcurridos / total) * 100) };
  }

  const nombresFaltantes = faltantes.map(MESES);
  const textoFaltantes = nombresFaltantes.length > 1
    ? `${nombresFaltantes.slice(0, -1).join(', ')} y ${nombresFaltantes.at(-1)}`
    : nombresFaltantes[0];

  return (
    <div className="flex flex-col gap-4">
      {faltantes.length > 0 && (
        <div role="alert" className="flex flex-wrap items-center gap-3 rounded-md border border-red-600 bg-agento-danger-bg px-3 py-2.5">
          <div className="min-w-0 flex-1">
            <p className="text-[13px] leading-[18px] font-medium text-red-600">
              {faltantes.length === 1 ? `Falta el período de ${textoFaltantes}` : `Faltan los períodos de ${textoFaltantes}`}
            </p>
            <p className="text-xs leading-4 text-gray-700">Sin período de asistencia no se puede cerrar ni enviar ese mes a Nómina.</p>
          </div>
          {puedeGestionarPeriodos && <Button onClick={() => onIr('periodos')} className="!font-medium">Ir a Turnos y periodos</Button>}
        </div>
      )}

      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <Kpi titulo="Excepciones por revisar" valor={stats.incidencias_pendientes ?? 0} accion="Revisar ahora" onClick={() => onIr('incidencias')} />
        <Kpi titulo="Marcaciones incompletas" valor={stats.incompletas ?? 0} accion="Ver colaboradores" onClick={() => onIr('colaboradores')} />
        <Kpi titulo="Horas extra por aprobar" valor={heporAprobar} accion="Aprobar" onClick={() => onIr('horas-extra')} />
        <Kpi titulo="Solicitudes pendientes" valor={solicitudesPendientes} accion="Responder" onClick={() => onIr('permisos')} />
      </div>

      <div className="grid gap-3 lg:grid-cols-2">
        <Tarjeta className="flex flex-col">
          <header className="flex items-start gap-3 border-b border-gray-300 px-3.5 py-3">
            <div className="min-w-0 flex-1">
              <h2 className="text-[15px] leading-[23px] font-bold text-gray-900">
                {periodoActual ? `Período de ${MESES(diaDe(periodoActual.fecha_fin))}` : 'Sin período abierto'}
              </h2>
              <p className="text-xs leading-4 text-gray-700">
                {avance
                  ? `Del ${avance.inicio.format('DD MMM')} al ${avance.fin.format('DD MMM')}`.replaceAll('.', '')
                  : 'Crea un período para poder cerrarlo y enviarlo a Nómina.'}
              </p>
            </div>
            {periodoActual && (
              <Insignia tono={periodoActual.estado === 'abierto' ? 'warning' : periodoActual.estado === 'cerrado' ? 'info' : 'success'}>
                {String(periodoActual.estado).replaceAll('_', ' ').replace(/^./, (c) => c.toUpperCase())}
              </Insignia>
            )}
          </header>
          <div className="flex flex-col gap-3 px-3.5 py-3.5">
            {avance && (
              <>
                <p className="text-sm leading-5 font-medium text-gray-900">
                  Días transcurridos: {avance.transcurridos} de {avance.total}
                </p>
                <div className="h-1.5 w-full overflow-hidden rounded-full bg-gray-100" role="progressbar" aria-valuenow={avance.porcentaje} aria-valuemin={0} aria-valuemax={100}>
                  <div className="h-full rounded-full bg-agento-blue" style={{ width: `${avance.porcentaje}%` }} />
                </div>
              </>
            )}
            <p className="text-xs leading-4 text-gray-700">
              Del {rango[0].format('DD/MM')} al {rango[1].format('DD/MM')} (rango elegido)
            </p>
            <FilaDato etiqueta="Jornadas procesadas" valor={stats.jornadas ?? 0} />
            <FilaDato etiqueta="Presentes" valor={stats.presentes ?? 0} />
            <FilaDato etiqueta="Faltas" valor={stats.faltas ?? 0} />
            <FilaDato etiqueta="Tardanzas" valor={stats.tardanzas ?? 0} />
            <FilaDato etiqueta="Trabajo remoto" valor={stats.home_office ?? 0} />
          </div>
        </Tarjeta>

        <Tarjeta className="flex flex-col">
          <header className="border-b border-gray-300 px-3.5 py-3">
            <h2 className="text-[15px] leading-[23px] font-bold text-gray-900">Incidencias por tipo</h2>
            <p className="text-xs leading-4 text-gray-700">Del {rango[0].format('DD/MM')} al {rango[1].format('DD/MM')}</p>
          </header>
          {porTipo.length === 0 ? (
            <p className="px-3.5 py-8 text-center text-sm text-gray-700">No hay incidencias en el rango.</p>
          ) : (
            <table className="w-full text-left">
              <thead>
                <tr className="border-b border-gray-300 bg-gray-50 text-xs leading-4 font-medium text-gray-700 uppercase">
                  <th className="px-3.5 py-2 font-medium">Tipo</th>
                  <th className="px-2 py-2 text-right font-medium">Colaboradores</th>
                  <th className="px-3.5 py-2 font-medium">Estado</th>
                </tr>
              </thead>
              <tbody>
                {porTipo.map((fila) => (
                  <tr key={fila.tipo} className="border-b border-gray-300 last:border-b-0">
                    <td className="px-3.5 py-2.5 text-sm text-gray-900">
                      <button type="button" onClick={() => onIr('incidencias')} className="cursor-pointer text-left hover:underline">
                        {TIPOS_INCIDENCIA[fila.tipo] ?? String(fila.tipo).replaceAll('_', ' ')}
                      </button>
                    </td>
                    <td className="px-2 py-2.5 text-right text-sm text-gray-900 tabular-nums">{fila.colaboradores.size}</td>
                    <td className="px-3.5 py-2.5">
                      {fila.pendientes > 0
                        ? <Insignia tono={fila.tipo === 'falta' ? 'danger' : 'warning'}>{fila.pendientes} por revisar</Insignia>
                        : <Insignia tono="success">Resuelto</Insignia>}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
        </Tarjeta>
      </div>
    </div>
  );
}
