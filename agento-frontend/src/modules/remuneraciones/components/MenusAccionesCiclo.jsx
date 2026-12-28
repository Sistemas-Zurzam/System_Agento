import { Button, Dropdown } from 'antd';
import {
  BankOutlined,
  BarChartOutlined,
  CreditCardOutlined,
  DownOutlined,
  EllipsisOutlined,
  FileExcelOutlined,
  FilePdfOutlined,
  FileProtectOutlined,
  FileTextOutlined,
  PlusOutlined,
  SendOutlined,
  UploadOutlined,
} from '@ant-design/icons';

/**
 * Menús de acciones del ciclo (Figma sección 20, "Aprobar boletas"). Reemplaza
 * la barra de 13 botones del MVP por cuatro menús: Exportar, Declaraciones,
 * Pagos al banco y Más. Cada opción dice qué genera y, si no está disponible,
 * por qué (en lugar de un botón gris sin explicación).
 *
 * `acciones` trae los manejadores que ya existían en GestionRemuneraciones;
 * este componente solo decide qué se muestra y cuándo se puede usar.
 */

function opcion(key, icono, titulo, detalle, { disabled = false, onClick } = {}) {
  return {
    key,
    disabled,
    icon: icono,
    onClick: () => onClick?.(),
    label: (
      <div className="py-0.5 max-w-72">
        <div className={disabled ? 'text-gray-400' : 'text-gray-800'}>{titulo}</div>
        <div className="text-xs text-gray-400 whitespace-normal">{detalle}</div>
      </div>
    ),
  };
}

function Menu({ texto, icono, items, tipo }) {
  return (
    <Dropdown
      trigger={['click']}
      placement="bottomLeft"
      menu={{ items }}
    >
      <Button type={tipo} icon={icono}>
        {texto}
        {texto && <DownOutlined className="text-xs" />}
      </Button>
    </Dropdown>
  );
}

export default function MenusAccionesCiclo({ ciclo, totalBoletas, seleccionadas, acciones, exportando }) {
  const sinCiclo = !ciclo;
  const sinBoletas = !totalBoletas;
  const pagado = ciclo?.estado === 'pagado';
  const motivoSinCiclo = 'Elige un ciclo primero';
  const motivoCalcular = 'Calcula la planilla primero';
  const motivoPagado = 'Disponible cuando el ciclo esté pagado';

  const exportar = [
    opcion('excel', <FileExcelOutlined />, exportando ? 'Generando Excel…' : 'Excel de la planilla',
      sinCiclo ? motivoSinCiclo : sinBoletas ? motivoCalcular : 'Detalle por colaborador y concepto',
      { disabled: sinCiclo || sinBoletas || exportando, onClick: acciones.excelPlanilla }),
    opcion('pdf', <FilePdfOutlined />, 'Boletas en PDF',
      sinCiclo ? motivoSinCiclo : seleccionadas > 0
        ? `${seleccionadas} seleccionada${seleccionadas === 1 ? '' : 's'}, una por página`
        : 'Aprobadas y pagadas, una por página',
      { disabled: sinCiclo || sinBoletas, onClick: acciones.boletasPdf }),
    opcion('comisiones', <FileExcelOutlined />, 'Comisiones y horas extra', sinCiclo ? motivoSinCiclo : 'Por rango de meses',
      { disabled: sinCiclo, onClick: acciones.comisionesHe }),
    opcion('contable', <BarChartOutlined />, 'Resumen contable', 'Asiento por cuenta, PDF o Excel',
      { onClick: acciones.resumenContable }),
    { type: 'divider' },
    opcion('pagada', <FileExcelOutlined />, 'Excel de la planilla pagada', pagado ? 'Con banco y cuenta de cada colaborador' : motivoPagado,
      { disabled: !pagado, onClick: acciones.excelPagada }),
    opcion('reintegros', <FileExcelOutlined />, 'Excel de reintegros', pagado ? 'Planillas complementarias del ciclo' : motivoPagado,
      { disabled: !pagado, onClick: acciones.excelReintegros }),
  ];

  const declaraciones = [
    opcion('plame', <FileTextOutlined />, 'PDT PLAME', sinCiclo ? motivoSinCiclo : 'Archivos para SUNAT: planilla, RH o completo',
      { disabled: sinCiclo, onClick: acciones.plame }),
    opcion('afpnet', <FileProtectOutlined />, 'AFPnet', sinCiclo ? motivoSinCiclo : 'Aportes a la AFP en Excel o TXT',
      { disabled: sinCiclo, onClick: acciones.afpnet }),
  ];

  const bancos = [
    opcion('masivo', <SendOutlined />, 'Pago masivo', acciones.pagoMasivo ? 'Todas tus empresas en un lote, con conciliación' : 'Necesitas permiso para marcar pagos',
      { disabled: !acciones.pagoMasivo, onClick: acciones.pagoMasivo }),
    { type: 'divider' },
    opcion('bcp', <CreditCardOutlined />, 'Telecrédito BCP', sinCiclo ? motivoSinCiclo : 'Archivo de pago masivo del BCP',
      { disabled: sinCiclo, onClick: acciones.telecredito }),
    opcion('bbva', <BankOutlined />, 'BBVA Net Cash', sinCiclo ? motivoSinCiclo : 'Archivo de pago masivo del BBVA',
      { disabled: sinCiclo, onClick: acciones.bbva }),
  ];

  const mas = [
    opcion('rh', <UploadOutlined />, 'Importar recibos por honorarios', sinCiclo ? motivoSinCiclo : 'Comprobantes RH de esta empresa y ciclo',
      { disabled: sinCiclo, onClick: acciones.importarRh }),
    opcion('complementaria', <PlusOutlined />, 'Planilla complementaria', pagado ? 'Regulariza diferencias sin tocar la planilla pagada' : motivoPagado,
      { disabled: !pagado, onClick: acciones.complementaria }),
  ];

  return (
    <div className="flex flex-wrap items-center gap-2">
      <Menu texto="Exportar" items={exportar} />
      <Menu texto="Declaraciones" items={declaraciones} />
      <Menu texto="Pagos al banco" items={bancos} />
      <Menu icono={<EllipsisOutlined />} items={mas} />
    </div>
  );
}
