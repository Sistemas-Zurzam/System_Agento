const TONOS = {
  danger: 'bg-agento-danger-bg text-red-600',
  warning: 'bg-amber-100 text-amber-700',
  info: 'bg-agento-brand-soft text-agento-blue',
  neutral: 'bg-gray-100 text-gray-700',
};

/** Etiqueta de impacto de un pendiente (Figma «Inicio · Pendientes»). */
export default function EtiquetaImpacto({ tono = 'neutral', children, redondeada = false }) {
  return (
    <span
      className={`inline-flex px-2 py-[3px] text-[11px] leading-none font-semibold whitespace-nowrap ${
        redondeada ? 'rounded-full' : 'rounded'
      } ${TONOS[tono] ?? TONOS.neutral}`}
    >
      {children}
    </span>
  );
}
