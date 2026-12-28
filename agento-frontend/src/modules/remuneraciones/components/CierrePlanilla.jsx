import { ArrowRightOutlined, CheckOutlined } from '@ant-design/icons';
import { Button, Checkbox } from 'antd';
import dayjs from 'dayjs';
import { useState } from 'react';
import Insignia from '../../../components/Insignia';
import { proximoVencimientoAfpNet } from '../../inicio/utils/fechasInicio';
import AvanceAprobacion from './AvanceAprobacion';
import RevisionLegalPanel from './RevisionLegalPanel';

/**
 * Cierre de planilla en 7 etapas (Figma «Remuneraciones»: 23:598 verificar,
 * 3:61 revisar y aprobar, 23:762 pagar, 23:943 liberar boletas, 23:1163
 * declarar, 23:1339 cerrar). Solo frontend: monta el diseño sobre el flujo
 * REAL de Nóminas, sin cambiar su orden ni sus reglas, que hoy es
 *   calcular → aprobar boletas → cerrar período → marcar pagado → enviar
 *   boletas → exportar PLAME/AFPnet.
 * Por eso «Cerrar» va en la etapa 4 (el backend exige cerrar antes de
 * pagar) y las etapas 6 y 7 no guardan «enviado/presentado»: el backend de
 * Nóminas no tiene esos registros. Cada etapa usa los manejadores que
 * GestionRemuneraciones ya tenía (`acciones`).
 */

const ETAPAS = [
  { n: 1, clave: 'verificar', titulo: 'Verificar' },
  { n: 2, clave: 'calcular', titulo: 'Calcular' },
  { n: 3, clave: 'aprobar', titulo: 'Revisar y aprobar' },
  { n: 4, clave: 'cerrar', titulo: 'Cerrar período' },
  { n: 5, clave: 'pagar', titulo: 'Pagar' },
  { n: 6, clave: 'boletas', titulo: 'Liberar boletas' },
  { n: 7, clave: 'declarar', titulo: 'Declarar' },
];

const ABIERTOS = ['abierto', 'calculado', 'reabierto'];
const CERRADOS = ['cerrado', 'pagado'];

function soles(valor) {
  return `S/ ${Number(valor ?? 0).toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
}

function Tarjeta({ className = '', children }) {
  return <section className={`overflow-hidden rounded-lg border border-gray-300 bg-white ${className}`}>{children}</section>;
}

function Kpi({ titulo, valor, detalle, onDetalle }) {
  return (
    <Tarjeta className="flex flex-col gap-1 px-3 py-3.5">
      <p className="text-[13px] leading-[18px] text-gray-700">{titulo}</p>
      <p className="text-[22px] leading-[30px] font-bold text-gray-900 tabular-nums sm:text-[26px] sm:leading-[34px]">{valor}</p>
      {detalle && (onDetalle
        ? <button type="button" onClick={onDetalle} className="cursor-pointer self-start text-[13px] font-medium text-agento-blue hover:underline">{detalle}</button>
        : <p className="text-[13px] font-medium text-agento-blue">{detalle}</p>)}
    </Tarjeta>
  );
}

function Aviso({ tono, titulo, detalle, accion }) {
  const estilos = {
    danger: 'border-red-600 bg-agento-danger-bg [&_.titulo]:text-red-600',
    warning: 'border-amber-500 bg-amber-50 [&_.titulo]:text-amber-700',
    info: 'border-blue-500 bg-agento-info-bg [&_.titulo]:text-blue-600',
    success: 'border-green-600 bg-agento-success-bg [&_.titulo]:text-green-600',
  };
  return (
    <div role={tono === 'danger' ? 'alert' : 'status'} className={`flex flex-wrap items-center gap-3 rounded-md border px-3 py-2.5 ${estilos[tono]}`}>
      <div className="min-w-0 flex-1">
        <p className="titulo text-[13px] leading-[18px] font-medium">{titulo}</p>
        {detalle && <p className="text-xs leading-4 text-gray-700">{detalle}</p>}
      </div>
      {accion}
    </div>
  );
}

function PieEtapa({ texto, children }) {
  return (
    <div className="flex flex-wrap items-center gap-3 border-t border-gray-300 pt-3">
      <p className="min-w-0 flex-1 text-[13px] leading-[18px] text-gray-700">{texto}</p>
      {children}
    </div>
  );
}

export default function CierrePlanilla({ ciclo, resumen, calculando, permisos, acciones }) {
  const total = resumen?.total_colaboradores ?? 0;
  const porEstado = resumen?.por_estado ?? {};
  const calculadas = porEstado.calculada ?? 0;
  const estado = ciclo?.estado;
  const calculado = total > 0 && estado !== 'abierto';
  const aprobado = calculado && calculadas === 0;
  const cerrado = CERRADOS.includes(estado);
  const pagado = estado === 'pagado';

  const hecho = { verificar: calculado, calcular: calculado, aprobar: aprobado, cerrar: cerrado, pagar: pagado, boletas: false, declarar: false };
  const primeraPendiente = ETAPAS.find((e) => !hecho[e.clave])?.clave ?? 'declarar';
  const [elegida, setElegida] = useState(null);
  const [confirmoPagos, setConfirmoPagos] = useState(false);
  // La etapa sigue al ciclo: al cambiar de ciclo o de estado vuelve a la primera pendiente.
  const claveCiclo = `${ciclo?.id}-${estado}-${calculadas}`;
  const [claveVista, setClaveVista] = useState(claveCiclo);
  if (claveVista !== claveCiclo) {
    setClaveVista(claveCiclo);
    setElegida(null);
    setConfirmoPagos(false);
  }
  const etapa = elegida ?? primeraPendiente;

  if (!ciclo) return null;

  const finCiclo = dayjs(String(ciclo.fecha_fin).slice(0, 10));
  const mes = finCiclo.format('MMMM YYYY').replace(/^./, (c) => c.toUpperCase());
  const mesCorto = finCiclo.format('MMMM');
  const venceAfp = proximoVencimientoAfpNet(finCiclo.add(1, 'month').startOf('month'));

  const detalleEtapa = {
    verificar: calculado ? 'Chequeos previos' : 'Revisión legal',
    calcular: calculado ? `${total} colaboradores` : 'Por calcular',
    aprobar: calculado ? (calculadas > 0 ? `${calculadas} por aprobar` : 'Aprobada') : 'Variaciones',
    cerrar: cerrado ? 'Cerrado' : 'Bloquea recálculo',
    pagar: pagado ? 'Pagado' : 'BCP · BBVA',
    boletas: `${total} boletas`,
    declarar: 'PLAME · AFPnet',
  };

  const kpis = resumen && (
    <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
      <Kpi titulo={`Ingresos · ${mesCorto}`} valor={soles(resumen.total_ingresos)} />
      <Kpi titulo={`Descuentos · ${mesCorto}`} valor={soles(resumen.total_egresos)} />
      <Kpi titulo={`Aportes empleador · ${mesCorto}`} valor={soles(resumen.total_aportaciones)} />
      <Kpi titulo={`Neto a pagar · ${mesCorto}`} valor={soles(resumen.neto_a_pagar)} detalle="Ver planilla" onDetalle={acciones.verPlanilla} />
    </div>
  );

  const paneles = {
    verificar: (
      <div className="flex flex-col gap-3">
        <RevisionLegalPanel cicloId={ciclo.id} cicloNombre={ciclo.nombre} refrescarCon={`${estado}-${ciclo.calculo_estado ?? ''}-${total}`} />
        <PieEtapa texto="Las advertencias no bloquean; revisa las observaciones antes de calcular.">
          <Button type="primary" onClick={() => setElegida('calcular')}>Siguiente: Calcular</Button>
        </PieEtapa>
      </div>
    ),
    calcular: (
      <Tarjeta className="flex flex-col gap-3 px-3.5 py-3.5">
        <div>
          <h3 className="text-[15px] leading-[23px] font-bold text-gray-900">{calculado ? 'Planilla calculada' : 'Calcular planilla'}</h3>
          <p className="text-[13px] leading-[18px] text-gray-700">
            {calculado
              ? `${total} colaboradores calculados. Si cambió la asistencia o un concepto, recalcula: las versiones anteriores quedan en el historial.`
              : 'Se calcula la boleta de cada colaborador elegible del ciclo, en segundo plano.'}
          </p>
        </div>
        {!ABIERTOS.includes(estado) && <p className="text-[13px] text-gray-700">El período está {estado}: no se puede recalcular.</p>}
        <PieEtapa texto={calculado ? 'Al terminar, revisa las variaciones y aprueba.' : 'El cálculo puede tardar unos segundos.'}>
          {permisos.calcular && ABIERTOS.includes(estado) && (
            <Button type={calculado ? 'default' : 'primary'} loading={calculando} onClick={acciones.calcular}>
              {calculado ? 'Recalcular planilla' : 'Calcular planilla'}
            </Button>
          )}
          {calculado && <Button type="primary" onClick={() => setElegida('aprobar')}>Siguiente: Revisar y aprobar</Button>}
        </PieEtapa>
      </Tarjeta>
    ),
    aprobar: (
      <div className="flex flex-col gap-3">
        {calculadas > 0 && (
          <Aviso
            tono="warning"
            titulo={`${calculadas} boleta${calculadas === 1 ? '' : 's'} por aprobar`}
            detalle="Revisa las variaciones en la planilla antes de aprobar. El aviso se queda hasta que las apruebes."
            accion={<Button onClick={acciones.verPlanilla}>Ver planilla</Button>}
          />
        )}
        {kpis}
        {total > 0 && (
          <AvanceAprobacion
            porEstado={porEstado}
            total={total}
            cicloEstado={estado}
            puedeAprobar={permisos.aprobar}
            aprobando={acciones.aprobandoTodas}
            onAprobarTodas={acciones.aprobarTodas}
            puedeSeleccionarExportables={false}
          />
        )}
        <PieEtapa texto="Al aprobar todas, se habilita cerrar el período.">
          {permisos.calcular && ABIERTOS.includes(estado) && <Button onClick={() => setElegida('calcular')}>Volver a calcular</Button>}
          <Button type="primary" disabled={!aprobado} onClick={() => setElegida('cerrar')}>Siguiente: Cerrar período</Button>
        </PieEtapa>
      </div>
    ),
    cerrar: (
      <Tarjeta className="flex flex-col gap-3 px-3.5 py-3.5">
        <div>
          <h3 className="text-[15px] leading-[23px] font-bold text-gray-900">{cerrado ? `Período de ${mesCorto} cerrado` : `¿Cerrar la planilla de ${mesCorto}?`}</h3>
          <p className="text-[13px] leading-[18px] text-gray-700">
            {cerrado
              ? 'Ya no se puede recalcular ni editar conceptos. Si necesitas corregir algo, reabre el período (queda en Auditoría).'
              : `${ciclo.empresa?.nombre_comercial ?? ''} · ${total} colaboradores · Neto ${soles(resumen?.neto_a_pagar)}. Después de cerrar ya no se puede recalcular; se requiere para pagar.`}
          </p>
        </div>
        <ul className="flex flex-col gap-1 rounded-md bg-gray-50 px-3 py-2.5 text-[13px] text-gray-900">
          <li className="flex items-center gap-2">{calculado ? <CheckOutlined className="text-green-600" /> : <span className="w-3.5" />} Planilla calculada</li>
          <li className="flex items-center gap-2">{aprobado ? <CheckOutlined className="text-green-600" /> : <span className="w-3.5" />} {aprobado ? 'Todas las boletas aprobadas' : `${calculadas} boletas sin aprobar`}</li>
        </ul>
        <PieEtapa texto={cerrado ? 'Siguiente paso: pagar.' : 'Cerrar se habilita cuando todas las boletas están aprobadas.'}>
          {permisos.cerrar && estado === 'cerrado' && <Button onClick={acciones.reabrir}>Reabrir período</Button>}
          {permisos.cerrar && ABIERTOS.includes(estado) && <Button type="primary" disabled={!aprobado} onClick={acciones.cerrar}>Cerrar período</Button>}
          {cerrado && <Button type="primary" onClick={() => setElegida('pagar')}>Siguiente: Pagar</Button>}
        </PieEtapa>
      </Tarjeta>
    ),
    pagar: (
      <div className="flex flex-col gap-3">
        <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
          <Kpi titulo={`Neto a pagar · ${mesCorto}`} valor={soles(resumen?.neto_a_pagar)} detalle={`${total} colaboradores`} />
          <Kpi titulo="Fecha de pago" valor={ciclo.fecha_pago ? dayjs(String(ciclo.fecha_pago).slice(0, 10)).format('DD MMM YYYY').replace('.', '') : '—'} detalle="Según el ciclo" />
          <Kpi titulo="Boletas pagadas" valor={`${porEstado.pagada ?? 0} de ${total}`} />
          <Kpi titulo="Estado" valor={pagado ? 'Pagado' : cerrado ? 'Por pagar' : 'Sin cerrar'} />
        </div>
        <Tarjeta>
          <header className="px-3.5 py-3">
            <h3 className="text-[15px] leading-[23px] font-bold text-gray-900">Archivos de pago de esta etapa</h3>
            <p className="text-xs leading-4 text-gray-700">Solo los exportes que sirven para pagar. PLAME y AFPnet están en Declarar.</p>
          </header>
          {[
            { clave: 'bcp', nombre: 'BCP · Telecrédito', permiso: permisos.telecredito, onClick: acciones.telecredito },
            { clave: 'bbva', nombre: 'BBVA · Net Cash', permiso: permisos.bbva, onClick: acciones.bbva },
            { clave: 'masivo', nombre: 'Pago masivo (varias empresas)', permiso: permisos.pagar, onClick: acciones.pagoMasivo },
          ].map((fila) => (
            <div key={fila.clave} className="flex items-center gap-3 border-t border-gray-300 px-3.5 py-2.5">
              <span className="min-w-0 flex-1 text-sm text-gray-900">{fila.nombre}</span>
              {fila.permiso
                ? <Button onClick={fila.onClick}>Generar archivo</Button>
                : <span className="text-xs text-gray-700">Sin permiso</span>}
            </div>
          ))}
        </Tarjeta>
        {!pagado && (
          <Tarjeta className="px-3.5 py-3">
            <Checkbox checked={confirmoPagos} onChange={(e) => setConfirmoPagos(e.target.checked)} disabled={!cerrado}>
              Confirmo que los pagos se ejecutaron en la banca por internet de cada banco
            </Checkbox>
          </Tarjeta>
        )}
        <PieEtapa texto={pagado ? 'Período pagado: ya puedes liberar boletas y declarar.' : 'Marcar como pagado requiere el período cerrado y todas las boletas pagadas.'}>
          {permisos.pagar && !pagado && (
            <Button type="primary" disabled={!cerrado || !confirmoPagos} onClick={acciones.marcarPagado}>Marcar como pagado</Button>
          )}
          {pagado && <Button type="primary" onClick={() => setElegida('boletas')}>Siguiente: Liberar boletas</Button>}
        </PieEtapa>
      </div>
    ),
    boletas: (
      <Tarjeta className="flex flex-col gap-3 px-3.5 py-3.5">
        <div>
          <h3 className="text-[15px] leading-[23px] font-bold text-gray-900">Boletas de {mesCorto}</h3>
          <p className="text-[13px] leading-[18px] text-gray-700">
            {pagado
              ? `${porEstado.pagada ?? 0} boletas pagadas. Se envían por correo a quien tiene correo registrado; el resto se imprime. El estado de cada envío se ve en la planilla.`
              : 'Las boletas oficiales se liberan cuando el período está pagado.'}
          </p>
        </div>
        <PieEtapa texto="Enviar no se puede deshacer: el colaborador recibe la boleta. Si hay un error, se emite una boleta rectificada.">
          <Button onClick={acciones.boletasPdf}>Descargar PDF</Button>
          {permisos.aprobar && <Button type="primary" disabled={!pagado} loading={acciones.preparandoEnvio} onClick={acciones.enviarBoletas}>Enviar boletas por correo</Button>}
        </PieEtapa>
      </Tarjeta>
    ),
    declarar: (
      <div className="flex flex-col gap-3">
        <Aviso
          tono="info"
          titulo={`AFPnet vence el ${venceAfp.format('dddd DD [de] MMMM')} (quinto día hábil)`}
          detalle="El PDT PLAME vence según el cronograma de SUNAT por el último dígito del RUC. Agento no registra todavía la presentación: guarda la constancia en tus archivos."
        />
        <div className="grid gap-3 lg:grid-cols-2">
          {[
            { clave: 'afp', titulo: 'AFPnet', detalle: 'Aportes, comisiones y primas de AFP', vence: `Vence ${venceAfp.format('ddd DD MMM').replaceAll('.', '')} · quinto día hábil`, onClick: acciones.afpnet },
            { clave: 'plame', titulo: 'PDT PLAME (0601)', detalle: 'Remuneraciones, EsSalud, renta de 5ta', vence: 'Vence según cronograma SUNAT (último dígito del RUC)', onClick: acciones.plame },
          ].map((d) => (
            <Tarjeta key={d.clave}>
              <header className="flex items-start gap-3 border-b border-gray-300 px-3.5 py-3">
                <div className="min-w-0 flex-1">
                  <h3 className="text-[15px] leading-[23px] font-bold text-gray-900">{d.titulo}</h3>
                  <p className="text-xs leading-4 text-gray-700">{d.detalle}</p>
                </div>
                <Insignia tono="warning">Por presentar</Insignia>
              </header>
              <div className="flex flex-col gap-2.5 px-3.5 py-3">
                <p className="text-sm text-gray-900">{d.vence}</p>
                <ol className="flex list-decimal flex-col gap-1 pl-5 text-[13px] text-gray-700">
                  <li>Genera y descarga los archivos</li>
                  <li>Preséntalos en el portal ({d.clave === 'afp' ? 'AFPnet' : 'SUNAT Operaciones en Línea'})</li>
                  <li>Guarda la constancia de presentación</li>
                </ol>
                <div><Button onClick={d.onClick}>Generar archivos <ArrowRightOutlined /></Button></div>
              </div>
            </Tarjeta>
          ))}
        </div>
      </div>
    ),
  };

  return (
    <div className="flex flex-col gap-3 font-manrope">
      <div className="flex min-w-0 flex-col gap-1">
        <p className="text-xs leading-4 font-medium text-gray-700">Remuneraciones › Cierre del período</p>
        <h1 className="text-[22px] leading-[30px] font-bold text-gray-900 sm:text-[26px] sm:leading-[34px]">Cierre de planilla · {mes}</h1>
        <div className="flex flex-wrap gap-2">
          <Insignia tono="info">{ciclo.empresa?.nombre_comercial ?? ''} · {total} colaboradores</Insignia>
          <Insignia tono="warning">AFPnet vence {venceAfp.format('DD MMM').replace('.', '')}</Insignia>
          <Insignia>{ciclo.nombre}</Insignia>
        </div>
      </div>

      <nav aria-label="Etapas del cierre" className="overflow-x-auto rounded-lg border border-gray-300 bg-white p-1.5">
        <ol className="flex min-w-max gap-1">
          {ETAPAS.map((e) => {
            const actual = e.clave === etapa;
            const listo = hecho[e.clave];
            return (
              <li key={e.clave} className="flex-1">
                <button
                  type="button"
                  onClick={() => setElegida(e.clave)}
                  aria-current={actual ? 'step' : undefined}
                  className={`flex w-full cursor-pointer items-center gap-2.5 rounded-md px-2.5 py-2 text-left ${actual ? 'bg-agento-brand-subtle' : 'hover:bg-gray-50'}`}
                >
                  <span className={`flex h-[22px] w-[22px] shrink-0 items-center justify-center rounded-full text-[11px] font-medium ${
                    listo && !actual ? 'bg-agento-success-bg text-green-600' : actual ? 'bg-agento-blue text-white' : 'bg-gray-50 text-gray-700'
                  }`}
                  >
                    {listo && !actual ? <CheckOutlined /> : e.n}
                  </span>
                  <span className="flex min-w-0 flex-col">
                    <span className="text-sm leading-5 font-medium whitespace-nowrap text-gray-900">{e.titulo}</span>
                    <span className="text-xs leading-4 whitespace-nowrap text-gray-700">{detalleEtapa[e.clave]}</span>
                  </span>
                </button>
              </li>
            );
          })}
        </ol>
      </nav>

      {paneles[etapa]}
    </div>
  );
}
