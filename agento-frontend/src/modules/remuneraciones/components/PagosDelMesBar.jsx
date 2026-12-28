import { useEffect, useState } from 'react';
import { Button } from 'antd';
import { FileExcelOutlined, PlusOutlined } from '@ant-design/icons';
import api from '../../../services/api';

/**
 * Franja de la pestaña Planilla para pagar bonos, comisiones, descuentos,
 * reintegros y feriados (Figma sección 20). Mientras el ciclo está abierto,
 * se cargan en la planilla del mes (uno por uno desde ⋯ o todos por Excel).
 * Cuando ya está pagado, se pagan con una planilla complementaria, que antes
 * quedaba escondida en el menú ⋯ del ciclo.
 */
export default function PagosDelMesBar({ ciclo, puedeGestionar, onCargarExcel, onAbrirComplementarias }) {
  const pagado = ciclo?.estado === 'pagado';
  const [complementarias, setComplementarias] = useState(null);
  const [cargadoPara, setCargadoPara] = useState(null);

  useEffect(() => {
    if (!pagado || !ciclo?.id) return undefined;
    let activo = true;
    api.get(`/ciclos-remunerativos/${ciclo.id}/complementarias`)
      .then(({ data }) => activo && setComplementarias(data.data ?? []))
      .catch(() => activo && setComplementarias([]))
      .finally(() => activo && setCargadoPara(ciclo.id));
    return () => { activo = false; };
  }, [pagado, ciclo?.id]);

  if (!ciclo || !puedeGestionar) return null;

  if (!pagado) {
    return (
      <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-gray-200 bg-white px-4 py-3">
        <div>
          <p className="m-0 text-sm font-semibold text-gray-900">Bonos, descuentos y reintegros del mes</p>
          <p className="m-0 text-xs text-gray-500">Uno por uno desde ⋯ en cada fila, o todos juntos con la plantilla. Los reintegros de meses anteriores se pagan aquí con su mes de origen.</p>
        </div>
        <Button icon={<FileExcelOutlined />} onClick={onCargarExcel}>Cargar por Excel</Button>
      </div>
    );
  }

  const lista = cargadoPara === ciclo.id ? complementarias ?? [] : [];
  const pendientes = lista.filter((c) => !['pagada', 'anulada'].includes(c.estado)).length;

  return (
    <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-purple-200 bg-purple-50 px-4 py-3">
      <div>
        <p className="m-0 text-sm font-semibold text-purple-900">Este ciclo ya está pagado</p>
        <p className="m-0 text-xs text-purple-800">
          Para pagar reintegros, feriados o descansos trabajados, bonos o devolver descuentos de este mes, usa una planilla complementaria.
          {lista.length > 0 && ` Hay ${lista.length} (${pendientes} por pagar).`}
        </p>
      </div>
      <div className="flex gap-2">
        {lista.length > 0 && <Button onClick={onAbrirComplementarias}>Ver complementarias ({lista.length})</Button>}
        <Button type="primary" icon={<PlusOutlined />} onClick={onAbrirComplementarias}>Nueva complementaria</Button>
      </div>
    </div>
  );
}
