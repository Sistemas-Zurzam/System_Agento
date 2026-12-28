const TONOS = {
  success: 'bg-agento-success-bg text-green-600',
  warning: 'bg-amber-100 text-amber-700',
  info: 'bg-agento-info-bg text-blue-600',
  danger: 'bg-agento-danger-bg text-red-600',
  neutral: 'bg-gray-50 text-gray-700',
  brand: 'bg-agento-brand-subtle text-agento-blue',
};

/** Badge del Design System (Figma «Badge», 2:11): pastilla de estado. */
export default function Insignia({ tono = 'neutral', children, className = '' }) {
  return (
    <span
      className={`inline-flex items-center rounded-full px-2 py-0.5 text-xs leading-4 font-medium whitespace-nowrap ${TONOS[tono] ?? TONOS.neutral} ${className}`}
    >
      {children}
    </span>
  );
}
