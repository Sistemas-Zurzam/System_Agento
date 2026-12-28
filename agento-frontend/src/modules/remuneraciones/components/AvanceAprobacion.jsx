import { Button } from 'antd';

/**
 * Avance de aprobación de la planilla (Figma sección 20, "Aprobar boletas"):
 * cuántas boletas están aprobadas, qué falta para cerrar el período y un
 * botón para aprobar todas las calculadas del filtro de una vez.
 */
export default function AvanceAprobacion({
  porEstado, total, cicloEstado, puedeAprobar, aprobando, onAprobarTodas,
  puedeSeleccionarExportables, seleccionando, onSeleccionarExportables,
}) {
  const calculadas = Number(porEstado.calculada ?? 0);
  const aprobadas = Number(porEstado.aprobada ?? 0);
  const pagadas = Number(porEstado.pagada ?? 0);
  const listas = aprobadas + pagadas;
  const porcentaje = total > 0 ? Math.round((listas / total) * 100) : 0;
  const otras = Math.max(0, total - calculadas - listas);

  let titulo = `${listas} de ${total} boletas aprobadas`;
  let detalle;
  if (pagadas === total) {
    titulo = `Las ${total} boletas están pagadas`;
    detalle = 'El ciclo está completo.';
  } else if (listas === total) {
    detalle = cicloEstado === 'cerrado'
      ? 'Período cerrado. Falta generar el archivo del banco y marcar el pago.'
      : 'Todas aprobadas: ya puedes cerrar el período.';
  } else {
    const faltan = total - listas;
    detalle = `Faltan ${faltan} para cerrar el período.`;
    if (otras > 0) detalle += ` ${otras} en otro estado (observadas o anuladas) requieren revisión.`;
  }

  return (
    <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-200 bg-white px-4 py-3">
      <div className="min-w-64 flex-1">
        <p className="text-sm font-semibold text-gray-900">{titulo}</p>
        <p className="text-xs text-gray-500">{detalle}</p>
        <div className="mt-2 h-1.5 w-full overflow-hidden rounded-full bg-gray-100" role="progressbar" aria-valuenow={porcentaje} aria-valuemin={0} aria-valuemax={100} aria-label="Boletas aprobadas">
          <div className="h-full rounded-full" style={{ width: `${porcentaje}%`, backgroundColor: '#16a34a' }} />
        </div>
      </div>
      <div className="flex flex-wrap items-center gap-2">
        {puedeSeleccionarExportables && listas > 0 && (
          <Button type="link" size="small" loading={seleccionando} onClick={onSeleccionarExportables}>
            Seleccionar aprobadas y pagadas
          </Button>
        )}
        {puedeAprobar && calculadas > 0 && (
          <Button onClick={onAprobarTodas} loading={aprobando}>
            Aprobar {calculadas === 1 ? 'la calculada' : `las ${calculadas} calculadas`}
          </Button>
        )}
      </div>
    </div>
  );
}
