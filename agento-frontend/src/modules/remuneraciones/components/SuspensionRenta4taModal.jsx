import { Alert, Modal, Radio } from 'antd';
import { useState } from 'react';

/**
 * Confirmación anual: ¿el locador presentó su constancia de suspensión de
 * retenciones de 4ta para este ejercicio? Se guarda por año en Personas. Si
 * la boleta indicada sigue «calculada», se recalcula con esa respuesta.
 */
export default function SuspensionRenta4taModal({ open, colaborador, anio, recalcula, submitting, onConfirmar, onCancel }) {
  const [presento, setPresento] = useState(null);

  // La respuesta se limpia al cerrar (cancelar o confirmar): cada apertura
  // empieza sin elegir, sin depender de un efecto.
  const cerrar = () => {
    setPresento(null);
    onCancel();
  };
  const confirmar = async () => {
    await onConfirmar(presento);
    setPresento(null);
  };

  return (
    <Modal
      title={`Suspensión de retenciones de 4ta — ${colaborador?.nombre_completo ?? ''}`}
      open={open}
      onCancel={cerrar}
      onOk={confirmar}
      okText={recalcula ? 'Confirmar y recalcular' : 'Confirmar'}
      okButtonProps={{ disabled: presento === null }}
      cancelText="Cancelar"
      confirmLoading={submitting}
      width={{ xs: '95%', sm: 520 }}
      centered
      destroyOnHidden
    >
      <p className="mb-3 text-sm text-gray-700">¿Presentó la constancia de suspensión de retenciones de renta de 4ta categoría para el ejercicio <strong>{anio}</strong>?</p>
      <Radio.Group value={presento} onChange={(e) => setPresento(e.target.value)} className="mb-4 flex flex-col gap-2">
        <Radio value>Sí, la presentó (no se le retiene 4ta)</Radio>
        <Radio value={false}>No la presentó (se retiene 4ta si supera el monto mínimo)</Radio>
      </Radio.Group>
      <Alert
        type="info"
        showIcon
        message={recalcula
          ? 'Al confirmar se recalcula su boleta de este ciclo. La confirmación vale para todo el año y deja de pedirse hasta el siguiente.'
          : 'La confirmación vale para todo el año y deja de pedirse hasta el siguiente. Esta boleta ya no está «calculada»: no se recalcula.'}
      />
    </Modal>
  );
}
