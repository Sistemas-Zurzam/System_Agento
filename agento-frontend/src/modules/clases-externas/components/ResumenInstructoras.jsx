import { Alert, App, Empty, Skeleton, Table, Tag } from 'antd';
import dayjs from 'dayjs';
import { useEffect, useState } from 'react';
import { clasesExternasApi } from '../services/clasesExternasApi';

const soles = (monto) => `S/ ${Number(monto || 0).toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
const cuando = (i) => `${dayjs(i.fecha).format('DD/MM')} ${i.hora}${i.clase ? ` · ${i.clase}` : ''}`;

/** Una lista corta de eventos (cubrió, la cubrieron, faltas, tardanzas) dentro del detalle de una instructora. */
const Seccion = ({ titulo, color, items, render }) => (items.length === 0 ? null : (
  <div>
    <p className="mb-1 text-sm font-semibold text-gray-700">{titulo} <Tag color={color} bordered={false}>{items.length}</Tag></p>
    <ul className="m-0 list-disc pl-5 text-sm text-gray-600">
      {items.map((i, n) => <li key={`${i.fecha}-${i.hora}-${n}`}>{render(i)}</li>)}
    </ul>
  </div>
));

// Las faltas y los reemplazos solo afectan el pago de quien tiene sueldo base (honorario bruto acordado): para quien se paga
// solo por clases dictadas no restan nada, así que no se muestran.
const tieneSueldoBase = (f) => f.modo === 'sueldo_base';

function Detalle({ f }) {
  return (
    <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
      <Seccion
        titulo="Cubrió a otra instructora" color="green" items={f.cubiertas}
        render={(i) => `${cuando(i)} — a ${i.a}: +${soles(i.monto)}`}
      />
      {tieneSueldoBase(f) && (
        <>
          <Seccion
            titulo="La reemplazaron" color="purple" items={f.reemplazadas}
            render={(i) => `${cuando(i)} — la dictó ${i.por ?? 'otra instructora'}: −${soles(i.valor)}`}
          />
          <Seccion
            titulo="Faltas" color="red" items={f.faltas}
            render={(i) => `${cuando(i)}: −${soles(i.valor)}${i.anulada ? ' (anulada)' : ''}`}
          />
        </>
      )}
      <Seccion
        titulo="Tardanzas" color="orange" items={f.tardanzas}
        render={(i) => `${cuando(i)}: ${i.anulada ? 'anulada' : `−${soles(i.descuento)}`}`}
      />
      <p className="text-sm text-gray-500 md:col-span-2">
        Dictó por su cuenta: {f.propias} · Canceladas por el estudio: {f.canceladas} · Sin confirmar: {f.sin_confirmar}
        {f.sin_tarifa > 0 && ` · Sin tarifa vigente: ${f.sin_tarifa}`}
      </p>
    </div>
  );
}

/**
 * Resumen por instructora de un lote: qué dictó, a quién cubrió, quién la cubrió, faltas, tardanzas y su total estimado. Es solo
 * lectura y se calcula con las tarifas vigentes, igual que el ciclo mensual.
 */
export default function ResumenInstructoras({ loteId }) {
  const { message } = App.useApp();
  const [filas, setFilas] = useState(null);

  useEffect(() => {
    let activo = true;
    clasesExternasApi.resumenLote(loteId)
      .then((datos) => { if (activo) setFilas(datos); })
      .catch((error) => {
        if (activo) setFilas([]);
        message.error(error?.response?.data?.message || 'No se pudo cargar el resumen.');
      });
    return () => { activo = false; };
  }, [loteId, message]);

  if (filas === null) return <Skeleton active />;
  if (filas.length === 0) return <Empty description="Sin instructoras en este lote" />;

  return (
    <div className="flex flex-col gap-3">
      <Alert
        type="info" showIcon
        message="Con sueldo base: sueldo + lo que cubrió − faltas − reemplazos − tardanzas de sus clases (nunca menos de cero). Sin sueldo base: suma de las clases que dictó. Todo a su tarifa por hora."
      />
      <Table
        size="small" rowKey={(f) => f.colaborador_id ?? f.nombre} pagination={false} dataSource={filas} scroll={{ x: 'max-content' }}
        expandable={{ expandedRowRender: (f) => <Detalle f={f} /> }}
        columns={[
          { title: 'Instructora', dataIndex: 'nombre' },
          { title: 'Sueldo base', dataIndex: 'sueldo_base', align: 'right', render: (v) => (v ? soles(v) : <Tag bordered={false}>Por clases</Tag>) },
          { title: 'Cubrió', align: 'right', render: (_, f) => (f.cubiertas.length ? `+${soles(f.totales.cubiertas)} (${f.cubiertas.length})` : '—') },
          { title: 'La reemplazaron', align: 'right', render: (_, f) => (tieneSueldoBase(f) && f.reemplazadas.length ? `−${soles(f.totales.reemplazadas)} (${f.reemplazadas.length})` : '—') },
          { title: 'Faltas', align: 'right', render: (_, f) => (tieneSueldoBase(f) && f.faltas.length ? `−${soles(f.totales.faltas)} (${f.faltas.length})` : '—') },
          { title: 'Tardanzas', align: 'right', render: (_, f) => (f.tardanzas.length ? `−${soles(f.totales.tardanzas)} (${f.tardanzas.length})` : '—') },
          { title: 'Total estimado', dataIndex: 'estimado', align: 'right', render: (v) => <strong>{soles(v)}</strong> },
        ]}
      />
    </div>
  );
}
