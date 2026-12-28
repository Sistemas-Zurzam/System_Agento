import { useState } from 'react';
import { Alert, App, Button, Modal, Table, Tag, Upload } from 'antd';
import { DownloadOutlined, InboxOutlined } from '@ant-design/icons';
import api from '../../../services/api';

/**
 * Carga masiva de bonos, comisiones, descuentos y reintegros del ciclo
 * (Figma sección 20, "Planilla · Cargar conceptos por Excel"). Paso 1: subir
 * el Excel y revisar fila por fila (no guarda nada). Paso 2: registrar todo
 * o nada. Mismas reglas que el registro manual (PLAME obligatorio en bonos,
 * reintegros solo de meses anteriores).
 */

const MESES = ['ene.', 'feb.', 'mar.', 'abr.', 'may.', 'jun.', 'jul.', 'ago.', 'set.', 'oct.', 'nov.', 'dic.'];
const etiquetaMes = (p) => { const [a, m] = String(p).split('-').map(Number); return `${MESES[m - 1] ?? ''} ${a}`; };
const soles = (v) => `S/ ${Number(v ?? 0).toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

export default function ImportarConceptosModal({ open, ciclo, onClose, onAplicado }) {
  const { message } = App.useApp();
  const [archivo, setArchivo] = useState(null);
  const [resultado, setResultado] = useState(null);
  const [validando, setValidando] = useState(false);
  const [aplicando, setAplicando] = useState(false);

  const cerrar = () => { setArchivo(null); setResultado(null); onClose(); };

  const descargarPlantilla = async () => {
    const r = await api.get(`/ciclos-remunerativos/${ciclo.id}/conceptos/plantilla`, { responseType: 'blob' });
    const url = window.URL.createObjectURL(r.data);
    const a = document.createElement('a');
    a.href = url;
    a.download = `conceptos_${(ciclo.nombre ?? 'ciclo').toLowerCase().replace(/\s+/g, '-')}.xlsx`;
    document.body.appendChild(a);
    a.click();
    a.remove();
    window.URL.revokeObjectURL(url);
  };

  const enviar = (file, aplicar) => {
    const datos = new FormData();
    datos.append('archivo', file);
    if (aplicar) datos.append('aplicar', '1');
    return api.post(`/ciclos-remunerativos/${ciclo.id}/conceptos/importar`, datos, { headers: { 'Content-Type': 'multipart/form-data' } });
  };

  const validar = async (file) => {
    setArchivo(file);
    setValidando(true);
    try {
      const { data } = await enviar(file, false);
      setResultado(data.data);
    } catch (e) {
      const errores = e?.response?.data?.errors;
      message.error(errores ? Object.values(errores).flat()[0] : 'No se pudo leer el archivo.');
      setArchivo(null);
    } finally {
      setValidando(false);
    }
    return false;
  };

  const aplicar = async () => {
    setAplicando(true);
    try {
      const { data } = await enviar(archivo, true);
      message.success(`${data.data.validas} concepto(s) registrados. Recalcula la planilla para verlos en las boletas.`);
      onAplicado?.();
      cerrar();
    } catch (e) {
      const errores = e?.response?.data?.errors;
      message.error(errores ? Object.values(errores).flat()[0] : 'No se pudo registrar.');
    } finally {
      setAplicando(false);
    }
  };

  const hayErrores = (resultado?.con_error ?? 0) > 0;

  return (
    <Modal
      open={open}
      onCancel={cerrar}
      width={920}
      title="Cargar bonos, descuentos y reintegros por Excel"
      destroyOnHidden
      footer={[
        <Button key="c" onClick={cerrar}>Cancelar</Button>,
        <Button key="a" type="primary" disabled={!resultado || hayErrores || resultado.validas === 0} loading={aplicando} onClick={aplicar}>
          {resultado ? `Registrar ${resultado.validas} concepto(s)` : 'Registrar'}
        </Button>,
      ]}
    >
      <div className="mb-3 flex items-center justify-between gap-3">
        <p className="text-sm text-gray-600 m-0">
          Usa la plantilla: ya trae a los colaboradores de {ciclo?.nombre}. Llena concepto y monto; para bonos agrega su código PLAME y para reintegros el mes de origen.
        </p>
        <Button icon={<DownloadOutlined />} onClick={descargarPlantilla}>Descargar plantilla</Button>
      </div>

      {!resultado && (
        <Upload.Dragger accept=".xlsx" maxCount={1} showUploadList={false} beforeUpload={validar} disabled={validando}>
          <p className="ant-upload-drag-icon"><InboxOutlined /></p>
          <p className="ant-upload-text">{validando ? 'Revisando el archivo…' : 'Arrastra el Excel o haz clic para elegirlo'}</p>
          <p className="ant-upload-hint">Primero se revisa fila por fila. No se guarda nada hasta que confirmes.</p>
        </Upload.Dragger>
      )}

      {resultado && (
        <>
          <Alert
            className="mb-3"
            showIcon
            type={hayErrores ? 'warning' : 'success'}
            message={hayErrores
              ? `${resultado.con_error} fila(s) con error y ${resultado.validas} lista(s). Corrige el Excel y vuelve a cargarlo: se registra todo o nada.`
              : `${resultado.validas} fila(s) listas: ${soles(resultado.total_ingresos)} en ingresos y ${soles(resultado.total_descuentos)} en descuentos.`}
            action={<Button size="small" onClick={() => { setResultado(null); setArchivo(null); }}>Cargar otro archivo</Button>}
          />
          <Table
            size="small"
            rowKey="fila"
            dataSource={resultado.filas}
            pagination={{ pageSize: 8, hideOnSinglePage: true }}
            columns={[
              { title: 'Fila', dataIndex: 'fila', width: 56 },
              { title: 'Colaborador', dataIndex: 'colaborador', render: (v, f) => <span>{v}<span className="block text-xs text-gray-400">{f.dni}</span></span> },
              {
                title: 'Concepto',
                dataIndex: 'concepto',
                render: (v, f) => (
                  <span>
                    {v ?? f.codigo}
                    {f.periodo_origen && <Tag color="purple" className="ml-1">Reintegro {etiquetaMes(f.periodo_origen)}</Tag>}
                  </span>
                ),
              },
              { title: 'Tipo', dataIndex: 'tipo', width: 96, render: (t) => (t ? <Tag color={t === 'egreso' ? 'red' : 'green'}>{t === 'egreso' ? 'Descuento' : 'Ingreso'}</Tag> : null) },
              { title: 'Monto', dataIndex: 'monto', width: 110, align: 'right', render: (m) => (m == null ? '—' : soles(m)) },
              {
                title: 'Revisión',
                dataIndex: 'errores',
                render: (errores) => (errores.length
                  ? <span className="text-xs text-red-600">{errores.join(' · ')}</span>
                  : <Tag color="green">Lista</Tag>),
              },
            ]}
          />
        </>
      )}
    </Modal>
  );
}
