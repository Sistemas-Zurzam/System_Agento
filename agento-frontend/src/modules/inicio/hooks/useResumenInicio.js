import dayjs from 'dayjs';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { inicioApi } from '../services/inicioApi';
import { diasDeLaSemana, fechaCorta, proximoVencimientoAfpNet } from '../utils/fechasInicio';

const RUTA_REMUNERACIONES = '/nominas/remuneraciones';
const RUTA_ASISTENCIAS = '/nominas/asistencias';

function nombreMes(fecha) {
  return dayjs(fecha).format('MMMM');
}

/** Pendientes de Nómina de una empresa, a partir de /ciclos-remunerativos-por-empresa. */
function pendientesDeNomina(fila, mes) {
  const empresa = { id: fila.empresa.id, nombre: fila.empresa.nombre };
  const lista = [];
  const anterior = fila.ciclo_anterior_pendiente;

  if (anterior) {
    lista.push({
      key: `anterior-${anterior.id}`,
      empresa,
      texto: `${anterior.nombre} sigue sin pagar`,
      impacto: { texto: 'Ciclo anterior abierto', tono: 'danger' },
      accion: { texto: 'Ver planilla', ruta: RUTA_REMUNERACIONES },
    });
  }

  const ciclo = fila.ciclo;
  if (!ciclo) {
    if (fila.colaboradores_activos > 0) {
      lista.push({
        key: `sin-ciclo-${empresa.id}`,
        empresa,
        texto: `Planilla de ${mes} sin crear`,
        impacto: { texto: `${fila.colaboradores_activos} colaboradores`, tono: 'neutral' },
        accion: { texto: 'Crear ciclo', ruta: RUTA_REMUNERACIONES },
      });
    }
    return lista;
  }

  if (ciclo.avance === 'por_calcular') {
    lista.push({
      key: `calcular-${ciclo.id}`,
      empresa,
      texto: `Planilla de ${mes} sin calcular`,
      impacto: { texto: 'Por calcular', tono: 'warning' },
      accion: { texto: 'Calcular', ruta: RUTA_REMUNERACIONES },
    });
  } else if (ciclo.avance === 'por_aprobar') {
    lista.push({
      key: `aprobar-${ciclo.id}`,
      empresa,
      texto: `Planilla de ${mes} lista para aprobar`,
      impacto: { texto: `${ciclo.boletas_aprobadas} de ${ciclo.boletas} aprobadas`, tono: 'info' },
      accion: { texto: 'Ir al cierre', ruta: RUTA_REMUNERACIONES },
    });
  } else if (ciclo.avance === 'por_pagar') {
    lista.push({
      key: `pagar-${ciclo.id}`,
      empresa,
      texto: `Planilla de ${mes} aprobada, falta pagar`,
      impacto: {
        texto: ciclo.fecha_pago ? `Pago ${fechaCorta(ciclo.fecha_pago)}` : 'Por pagar',
        tono: 'warning',
      },
      accion: { texto: 'Pagar', ruta: RUTA_REMUNERACIONES },
    });
  }

  return lista;
}

/** Vencimientos: AFPnet (referencia) + fechas de pago de planilla aún no pagadas. */
function armarVencimientos(nomina, hoy) {
  const lista = [];

  if (nomina) {
    const pagosPorFecha = new Map();
    nomina.empresas.forEach((fila) => {
      const ciclo = fila.ciclo;
      if (!ciclo?.fecha_pago || ciclo.avance === 'pagado') return;
      if (dayjs(ciclo.fecha_pago).isBefore(hoy, 'day')) return;
      const nombres = pagosPorFecha.get(ciclo.fecha_pago) ?? [];
      nombres.push(fila.empresa.nombre);
      pagosPorFecha.set(ciclo.fecha_pago, nombres);
    });
    pagosPorFecha.forEach((nombres, fecha) => {
      lista.push({
        key: `pago-${fecha}`,
        fecha: dayjs(fecha),
        titulo: 'Pago de planilla',
        detalle: nombres.join(', '),
        alerta: nombres.length >= 3 ? `${nombres.length} el mismo día` : null,
      });
    });

    const empresasConPlanilla = nomina.empresas.filter((fila) => fila.colaboradores_activos > 0).length;
    lista.push({
      key: 'afpnet',
      fecha: proximoVencimientoAfpNet(hoy),
      titulo: 'AFPnet',
      detalle: `${empresasConPlanilla} empresa${empresasConPlanilla === 1 ? '' : 's'} · quinto día hábil`,
      alerta: null,
    });
  }

  return lista.sort((a, b) => a.fecha.valueOf() - b.fecha.valueOf()).slice(0, 5);
}

/**
 * Resumen del Inicio: pendientes de hoy, indicadores y vencimientos, armados
 * con datos reales. Nómina cubre todas las empresas autorizadas; Asistencia,
 * solo la empresa activa (así funcionan esos endpoints). `incluirSemana`
 * carga además el gráfico de la semana (7 lecturas pequeñas), solo cuando
 * se está viendo el Inicio.
 */
export function useResumenInicio(user, { incluirSemana = false } = {}) {
  const esAdmin = user?.role === 'administrador';
  const puedeNomina = esAdmin || Boolean(user?.permisos?.includes('nominas.ver'));
  const puedeAsistencia = esAdmin || Boolean(user?.permisos?.includes('asistencia.ver'));
  const empresaActivaId = user?.empresa?.id;
  const empresaActivaNombre = user?.empresa?.nombre_comercial ?? '';

  const [respuesta, setRespuesta] = useState({ clave: null, nomina: null, incidencias: null, periodos: [] });
  const [semana, setSemana] = useState(null);
  const [recarga, setRecarga] = useState(0);

  const recargar = useCallback(() => setRecarga((n) => n + 1), []);

  // La clave cambia con la empresa activa, los permisos o una recarga; mientras
  // la respuesta guardada no corresponda a la clave vigente, se está cargando.
  const clave = `${empresaActivaId}#${puedeNomina}#${puedeAsistencia}#${recarga}`;
  const cargando = respuesta.clave !== clave;
  const datos = respuesta;

  useEffect(() => {
    let vigente = true;
    const hoy = dayjs();
    const desde = hoy.subtract(1, 'month').startOf('month').format('YYYY-MM-DD');
    const hasta = hoy.format('YYYY-MM-DD');

    Promise.allSettled([
      puedeNomina ? inicioApi.ciclosPorEmpresa(hoy.format('YYYY-MM')) : Promise.resolve(null),
      puedeAsistencia ? inicioApi.incidenciasPendientes(desde, hasta) : Promise.resolve(null),
      puedeAsistencia ? inicioApi.periodosAsistencia(desde, hasta) : Promise.resolve([]),
    ]).then(([nomina, incidencias, periodos]) => {
      if (!vigente) return;
      setRespuesta({
        clave,
        nomina: nomina.status === 'fulfilled' ? nomina.value : null,
        incidencias: incidencias.status === 'fulfilled' ? incidencias.value : null,
        periodos: periodos.status === 'fulfilled' ? periodos.value : [],
      });
    });

    return () => { vigente = false; };
  }, [clave, puedeNomina, puedeAsistencia]);

  useEffect(() => {
    if (!incluirSemana || !puedeAsistencia) return undefined;
    let vigente = true;
    const hoy = dayjs();
    const dias = diasDeLaSemana(hoy);

    Promise.allSettled(dias.map((dia) => (
      dia.isAfter(hoy, 'day') ? Promise.resolve(null) : inicioApi.estadisticasDia(dia.format('YYYY-MM-DD'))
    ))).then((respuestas) => {
      if (!vigente) return;
      let asistidosSemana = 0;
      let esperadosSemana = 0;
      const barras = dias.map((dia, i) => {
        const stats = respuestas[i].status === 'fulfilled' ? respuestas[i].value : null;
        if (!stats) return { dia, porcentaje: null, esHoy: dia.isSame(hoy, 'day') };
        const asistidos = (stats.presentes ?? 0) + (stats.home_office ?? 0) + (stats.incompletas ?? 0);
        const esperados = asistidos + (stats.faltas ?? 0);
        asistidosSemana += asistidos;
        esperadosSemana += esperados;
        return {
          dia,
          porcentaje: esperados > 0 ? Math.round((asistidos / esperados) * 100) : null,
          esHoy: dia.isSame(hoy, 'day'),
        };
      });
      setSemana({
        barras,
        porcentaje: esperadosSemana > 0 ? Math.round((asistidosSemana / esperadosSemana) * 100) : null,
      });
    });

    return () => { vigente = false; };
  }, [incluirSemana, puedeAsistencia, empresaActivaId, recarga]);

  const resumen = useMemo(() => {
    const hoy = dayjs();
    const mes = nombreMes(hoy);
    const { nomina, incidencias, periodos } = datos;
    const empresaActiva = { id: empresaActivaId, nombre: empresaActivaNombre };

    const periodosSinCerrar = periodos.filter(
      (p) => p.estado === 'abierto' && dayjs(String(p.fecha_fin).slice(0, 10)).isBefore(hoy, 'day'),
    );

    const pendientesAsistencia = [
      ...periodosSinCerrar.map((p) => ({
        key: `periodo-${p.id}`,
        empresa: empresaActiva,
        texto: `Asistencia de ${nombreMes(String(p.fecha_fin).slice(0, 10))} sin cerrar`,
        impacto: { texto: 'Bloquea la planilla', tono: 'danger' },
        accion: { texto: 'Cerrar período', ruta: RUTA_ASISTENCIAS },
      })),
      ...(incidencias > 0 ? [{
        key: 'incidencias',
        empresa: empresaActiva,
        texto: `${incidencias} excepcion${incidencias === 1 ? '' : 'es'} de asistencia por revisar`,
        impacto: { texto: 'Antes del cálculo', tono: 'warning' },
        accion: { texto: 'Revisar', ruta: RUTA_ASISTENCIAS },
      }] : []),
    ];

    const pendientesNomina = (nomina?.empresas ?? []).flatMap((fila) => pendientesDeNomina(fila, mes));
    const orden = { danger: 0, warning: 1, info: 2, neutral: 3 };
    const pendientes = [...pendientesAsistencia, ...pendientesNomina]
      .sort((a, b) => orden[a.impacto.tono] - orden[b.impacto.tono]);

    const porAprobar = (nomina?.empresas ?? []).filter((f) => f.ciclo?.avance === 'por_aprobar');
    const vencimientos = armarVencimientos(nomina, hoy);
    const empresasConPendientes = new Set(pendientes.map((p) => p.empresa.id)).size;

    return {
      mes,
      pendientes,
      empresasConPendientes,
      vencimientos,
      contadores: {
        inicio: pendientes.length,
        asistencias: incidencias ?? 0,
        remuneraciones: porAprobar.length,
      },
      kpis: {
        excepciones: puedeAsistencia ? {
          valor: incidencias ?? 0,
          detalle: empresaActivaNombre ? `En ${empresaActivaNombre}` : 'Empresa activa',
        } : null,
        periodosSinCerrar: puedeAsistencia ? {
          valor: periodosSinCerrar.length,
          detalle: periodosSinCerrar.length ? `${empresaActivaNombre} bloquea la planilla` : 'Todo al día',
        } : null,
        porAprobar: puedeNomina ? {
          valor: porAprobar.length,
          detalle: porAprobar.length
            ? porAprobar.map((f) => f.empresa.nombre).slice(0, 2).join(', ') + (porAprobar.length > 2 ? '…' : '')
            : 'Nada por aprobar',
        } : null,
        vencimiento: vencimientos[0] ? {
          valor: fechaCorta(vencimientos[0].fecha),
          detalle: `${vencimientos[0].titulo} · ${vencimientos[0].detalle}`,
        } : null,
      },
    };
  }, [datos, empresaActivaId, empresaActivaNombre, puedeAsistencia, puedeNomina]);

  return { ...resumen, semana, cargando, recargar, puedeNomina, puedeAsistencia };
}
