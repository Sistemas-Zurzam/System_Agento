import dayjs from 'dayjs';

/** «Buenos días» / «Buenas tardes» / «Buenas noches» según la hora local. */
export function saludo(ahora = dayjs()) {
  const hora = ahora.hour();
  if (hora < 12) return 'Buenos días';
  if (hora < 19) return 'Buenas tardes';
  return 'Buenas noches';
}

/** «Lunes 7 de diciembre». */
export function fechaLarga(fecha = dayjs()) {
  const texto = fecha.format('dddd D [de] MMMM');
  return texto.charAt(0).toUpperCase() + texto.slice(1);
}

/** «08 ene» (sin el punto que agrega el locale es). */
export function fechaCorta(fecha) {
  return dayjs(fecha).format('DD MMM').replace('.', '').toLowerCase();
}

function quintoDiaHabil(mes) {
  let dia = mes.startOf('month');
  let habiles = 0;
  while (true) {
    const semana = dia.day();
    if (semana !== 0 && semana !== 6) {
      habiles += 1;
      if (habiles === 5) return dia;
    }
    dia = dia.add(1, 'day');
  }
}

/**
 * Próximo vencimiento de AFPnet: quinto día hábil del mes siguiente al de
 * los aportes. Cuenta lunes a viernes; no descuenta feriados (si cae un
 * feriado en esos días la fecha real es posterior), por eso la vista lo
 * presenta como referencia.
 */
export function proximoVencimientoAfpNet(hoy = dayjs()) {
  const esteMes = quintoDiaHabil(hoy);
  return esteMes.isBefore(hoy, 'day') ? quintoDiaHabil(hoy.add(1, 'month')) : esteMes;
}

/** Lunes a domingo de la semana de `hoy`. */
export function diasDeLaSemana(hoy = dayjs()) {
  const lunes = hoy.subtract((hoy.day() + 6) % 7, 'day').startOf('day');
  return Array.from({ length: 7 }, (_, i) => lunes.add(i, 'day'));
}
