import { Alert, App, Button, Input, InputNumber, Modal, Table, Tag, Typography } from 'antd';
import { useEffect, useMemo, useState } from 'react';

const { Text } = Typography;

const soles = (valor) => `S/ ${Number(valor ?? 0).toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

// Una línea por colaborador, copiada de Excel: «DNI<tab>monto» (también
// acepta ; o espacios). En el monto se ignoran «S/» y separadores de miles.
const leerPegado = (texto) => texto.split(/\r?\n/)
  .map((linea) => linea.trim())
  .filter(Boolean)
  .map((linea) => {
    const [documento, ...resto] = linea.split(/[\t;\s]+/);
    return { documento: (documento ?? '').replace(/\D/g, ''), monto: Number(resto.join('').replace(/[^\d.]/g, '')) };
  });

/**
 * «Generar comisiones» para varios colaboradores. El destino lo decide el
 * backend por el estado del ciclo: calculado → entra a la boleta y se
 * recalcula; pagado → planilla complementaria de comisiones (con su TXT).
 * Se monta solo mientras está abierto, así cada apertura empieza limpia.
 */
export default function GenerarComisionesModal({ ciclo, fetchCandidatos, generar, onCerrar, onGenerado }) {
  const { message } = App.useApp();
  const [cargando, setCargando] = useState(true);
  const [error, setError] = useState(null);
  const [destino, setDestino] = useState(null);
  const [candidatos, setCandidatos] = useState([]);
  const [seleccion, setSeleccion] = useState([]);
  const [montos, setMontos] = useState({});
  const [busqueda, setBusqueda] = useState('');
  const [montoComun, setMontoComun] = useState(null);
  const [motivo, setMotivo] = useState('');
  const [pegado, setPegado] = useState('');
  const [enviando, setEnviando] = useState(false);

  useEffect(() => {
    fetchCandidatos(ciclo.id)
      .then((data) => { setDestino(data.destino); setCandidatos(data.candidatos); })
      .catch((e) => setError(e.response?.data?.errors ? Object.values(e.response.data.errors)[0][0] : (e.response?.data?.message ?? 'No se pudo cargar la lista de colaboradores.')))
      .finally(() => setCargando(false));
  }, [ciclo.id, fetchCandidatos]);

  const filtrados = useMemo(() => {
    const termino = busqueda.trim().toLowerCase();
    if (!termino) return candidatos;
    return candidatos.filter((c) => `${c.nombre_completo} ${c.numero_documento ?? ''} ${c.cargo ?? ''}`.toLowerCase().includes(termino));
  }, [candidatos, busqueda]);

  const total = seleccion.reduce((suma, id) => suma + (Number(montos[id]) || 0), 0);

  const aplicarMontoComun = () => {
    if (!montoComun || montoComun <= 0) return message.warning('Ingresa un monto mayor a cero.');
    if (!seleccion.length) return message.warning('Selecciona al menos un colaborador.');
    setMontos((previos) => ({ ...previos, ...Object.fromEntries(seleccion.map((id) => [id, montoComun])) }));
  };

  const aplicarPegado = () => {
    const filas = leerPegado(pegado);
    if (!filas.length) return message.warning('Pega al menos una línea con DNI y monto.');
    const porDocumento = new Map(candidatos.filter((c) => c.disponible).map((c) => [String(c.numero_documento ?? '').replace(/\D/g, ''), c]));
    const encontrados = {};
    const noEncontrados = [];
    filas.forEach(({ documento, monto }) => {
      const candidato = porDocumento.get(documento);
      if (candidato && monto > 0) encontrados[candidato.boleta_id] = monto;
      else noEncontrados.push(documento || '(vacío)');
    });
    setMontos((previos) => ({ ...previos, ...encontrados }));
    setSeleccion((previa) => [...new Set([...previa, ...Object.keys(encontrados).map(Number)])]);
    if (noEncontrados.length) {
      message.warning(`Sin coincidencia o sin monto válido: ${noEncontrados.slice(0, 5).join(', ')}${noEncontrados.length > 5 ? ` y ${noEncontrados.length - 5} más` : ''}.`);
    } else {
      message.success(`${Object.keys(encontrados).length} colaborador(es) cargados.`);
    }
    setPegado('');
  };

  const confirmar = async () => {
    if (!seleccion.length) return message.warning('Selecciona al menos un colaborador.');
    const comisiones = seleccion.map((id) => ({ boleta_id: id, monto: Number(montos[id]) || 0 }));
    if (comisiones.some((c) => c.monto <= 0)) return message.warning('Ingresa la comisión de cada colaborador seleccionado.');
    if (motivo.trim().length < 5) return message.warning('Ingresa el motivo (mínimo 5 caracteres).');
    setEnviando(true);
    try {
      const resultado = await generar(ciclo.id, comisiones, motivo.trim());
      message.success(resultado.destino === 'planilla'
        ? `Comisiones registradas en ${resultado.cantidad} boleta(s) y recalculadas. Total: ${soles(resultado.total)}.`
        : `Lote de comisiones creado para ${resultado.cantidad} colaborador(es). Total: ${soles(resultado.total)}. Apruébalo para descargar su TXT.`);
      onGenerado();
    } catch (e) {
      message.error(e.response?.data?.errors ? Object.values(e.response.data.errors)[0][0] : (e.response?.data?.message ?? 'No se pudieron generar las comisiones.'));
    } finally {
      setEnviando(false);
    }
  };

  const columnas = [
    {
      title: 'Colaborador',
      render: (_, c) => (
        <div>
          <div className="font-medium">{c.nombre_completo}</div>
          <Text type="secondary" className="text-xs">{c.numero_documento ?? '—'}{c.cargo ? ` · ${c.cargo}` : ''}</Text>
        </div>
      ),
    },
    { title: 'Tipo', width: 110, render: (_, c) => (c.es_honorarios ? <Tag>Honorarios</Tag> : <Tag color="blue">Planilla</Tag>) },
    { title: 'Neto actual', width: 120, align: 'right', render: (_, c) => soles(c.neto_a_pagar) },
    {
      title: 'Comisión',
      width: 150,
      render: (_, c) => (
        <InputNumber
          className="w-full"
          min={0.01}
          precision={2}
          prefix="S/"
          disabled={!c.disponible || !seleccion.includes(c.boleta_id)}
          value={montos[c.boleta_id]}
          onChange={(valor) => setMontos((previos) => ({ ...previos, [c.boleta_id]: valor }))}
        />
      ),
    },
  ];

  return (
    <Modal
      open
      title={`Generar comisiones — ${ciclo.nombre}`}
      width={{ xs: '95%', md: 900 }}
      okText={destino === 'complementaria' ? 'Crear lote de comisiones' : 'Registrar y recalcular'}
      okButtonProps={{ disabled: cargando || !!error || !seleccion.length }}
      confirmLoading={enviando}
      onOk={confirmar}
      onCancel={onCerrar}
      cancelText="Cancelar"
      destroyOnHidden
    >
      {error && <Alert type="warning" showIcon message={error} className="mb-3" />}
      {destino === 'planilla' && (
        <Alert
          type="info"
          showIcon
          className="mb-3"
          message="Las comisiones entran a la boleta de este ciclo"
          description="Se recalcula solo la boleta de cada colaborador elegido: AFP/ONP, EsSalud, renta de 5ta y provisiones incluyen la comisión. Se pagan junto con el sueldo, en el mismo TXT del ciclo. Solo aparecen boletas aún no aprobadas."
        />
      )}
      {destino === 'complementaria' && (
        <Alert
          type="info"
          showIcon
          className="mb-3"
          message="El ciclo ya está pagado: las comisiones se pagan aparte, en un lote propio"
          description="Paga solo la diferencia neta (con AFP/ONP, EsSalud y 5ta recalculados). Después la apruebas y descargas su TXT de Telecrédito BCP o BBVA Net Cash desde «Comisiones»."
        />
      )}

      {!error && (
        <>
          <div className="mb-3 flex flex-wrap items-center gap-2">
            <Input.Search allowClear placeholder="Buscar por nombre, DNI o cargo" className="w-full sm:w-72" value={busqueda} onChange={(e) => setBusqueda(e.target.value)} />
            <InputNumber min={0.01} precision={2} prefix="S/" placeholder="Mismo monto" value={montoComun} onChange={setMontoComun} />
            <Button onClick={aplicarMontoComun}>Aplicar a seleccionados</Button>
          </div>

          <Table
            size="small"
            rowKey="boleta_id"
            loading={cargando}
            columns={columnas}
            dataSource={filtrados}
            pagination={{ pageSize: 10, size: 'small', showSizeChanger: false }}
            rowSelection={{
              selectedRowKeys: seleccion,
              preserveSelectedRowKeys: true,
              onChange: (claves) => setSeleccion(claves),
              getCheckboxProps: (c) => ({ disabled: !c.disponible }),
            }}
            locale={{ emptyText: 'No hay boletas disponibles para comisiones en este ciclo' }}
            scroll={{ x: 640 }}
          />

          <div className="mt-3 grid grid-cols-1 gap-3 md:grid-cols-2">
            <div>
              <Text type="secondary" className="text-xs">Pegar desde Excel (una fila por colaborador: DNI y monto)</Text>
              <Input.TextArea rows={3} value={pegado} onChange={(e) => setPegado(e.target.value)} placeholder={'70492980\t350.00\n75905552\t120.50'} />
              <Button size="small" className="mt-2" onClick={aplicarPegado} disabled={!pegado.trim()}>Cargar montos</Button>
            </div>
            <div>
              <Text type="secondary" className="text-xs">Motivo (obligatorio)</Text>
              <Input.TextArea rows={3} maxLength={255} value={motivo} onChange={(e) => setMotivo(e.target.value)} placeholder="Ej. Comisión de ventas de noviembre" />
            </div>
          </div>

          <div className="mt-3 text-right">
            <Text>{seleccion.length} colaborador(es) · Total: <Text strong>{soles(total)}</Text></Text>
          </div>
        </>
      )}
    </Modal>
  );
}
