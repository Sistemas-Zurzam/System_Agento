# Integración Firme Studio: envío de clases dictadas

Contrato para el equipo de Firme Studio y guía de operación para Agento. Estado: las clases se reciben por API y el pago de las instructoras sale del **ciclo mensual de Nóminas** («Ciclos y cálculos»), con el mismo flujo de siempre (recibo por honorarios, retención de 4ta, PLAME, banco, cierre). Lo único que cambia es cómo se calcula su monto: tarifa por hora × clases dictadas. La pestaña «Clases dictadas» (Nóminas → Gestión de remuneraciones) sirve para revisar lo que llegó; no paga.

**Es una característica por empresa.** Cada empresa define cómo paga: el pago por clases solo existe para las empresas que activan «Pago por clases habilitado» en Configuraciones → Empresas (columna `empresas.pago_por_clases_habilitado`, apagada por defecto, igual que el bono de asistencia). Sin ella, la pestaña no se muestra, la API rechaza el envío de clases (403) y no se puede elegir «Por hora» en la ficha (422). Las demás empresas no cambian en nada.

## Qué hace cada sistema

| Dato | Lo envía / lo conoce |
|---|---|
| Qué clases se dictaron, cuándo, quién era la titular y quién la dictó | **Firme Studio** (este envío) |
| Tarifa de cada instructora y monto a pagar | **Agento** (no se envían montos) |
| Cuándo se paga | **Agento** (en el ciclo mensual de Nóminas) |

Suplencia: no hay un campo «es suplencia». Agento la deduce cuando la titular y quien dictó son personas distintas. La tarifa que se paga es la de la **titular**, acreditada a quien dictó.

## Petición

```
POST https://<dominio-agento>/api/integraciones/firme-studio/clases
Content-Type: application/json
Accept: application/json
X-Api-Key: <token entregado por Agento>
```

Un envío por periodo (mensual). Reenviar la misma `referencia` **reemplaza** el lote mientras Agento no lo haya aprobado.

```json
{
  "ruc": "20123456789",
  "referencia": "FIRME-2026-11",
  "periodo_inicio": "2026-11-01",
  "periodo_fin": "2026-11-30",
  "enviado_por": "sistema-firme-studio",
  "clases": [
    {
      "clase_id": "CL-100234",
      "fecha": "2026-11-24",
      "hora_inicio": "07:00",
      "hora_fin": "08:00",
      "tipo_clase": "reformer",
      "sede": "Miraflores",
      "estado": "dictada",
      "motivo_suplencia": "enfermedad",
      "instructora_titular": { "dni": "11111111", "nombre": "Luchita Gómez" },
      "instructora_que_dicto": { "dni": "22222222", "nombre": "Pepita Ríos" }
    }
  ]
}
```

| Campo | Obligatorio | Notas |
|---|---|---|
| `ruc` | No | Verificación cruzada con la empresa de la credencial. **No identifica** a la empresa. Si no coincide: 422 |
| `referencia` | Sí | Única por empresa; letras, números, `.`, `_`, `-` (máx. 60) |
| `periodo_inicio`, `periodo_fin` | Sí | `YYYY-MM-DD` |
| `clases` | Sí | De 1 a 1000 clases por envío |
| `clase_id` | Sí | Identificador único de la clase en Firme Studio (no repetido en el envío ni en otros lotes) |
| `fecha`, `hora_inicio`, `hora_fin` | Sí | `YYYY-MM-DD` y `HH:MM` |
| `tipo_clase`, `sede` | No | Informativos |
| `estado` | Sí | `dictada`, `cancelada_estudio` o `no_dictada` |
| `motivo_suplencia` | No | Informativo |
| `instructora_titular` | Sí | `dni` y `nombre`: quien estaba asignada a la clase |
| `instructora_que_dicto` | Obligatoria si `estado = dictada` | `dni` y `nombre`: quien realmente la dictó (igual a la titular si no hubo suplencia) |

## Respuestas

| Código | Significado |
|---|---|
| 201 | Lote nuevo recibido |
| 200 | Lote existente reemplazado |
| 401 | Credencial inválida, revocada o vencida |
| 409 | El lote ya fue aprobado en Agento; no se puede reemplazar |
| 422 | Formato inválido (`errors` indica el campo) o RUC que no corresponde |
| 429 | Demasiadas peticiones |

El cuerpo de 200/201 trae `lote_id`, `estado` (`recibido` u `observado`), `total_clases`, `total_observadas` y, por clase, `estado` (`ok` u `observada`), `suplencia` y `observacion`.

Una clase queda **observada** (sin bloquear al resto) si: el DNI de la titular o de quien dictó no corresponde a un colaborador de la empresa; una clase `dictada` no indica quién la dictó; la fecha cae fuera del periodo; o el `clase_id` ya llegó en otro lote. Se corrige en Agento o reenviando el lote.

## Formato simple (acordado con Firme Studio)

Además del contrato completo, el endpoint acepta el formato que envía Firme Studio: por clase `dni` y `nombre` planos, `estado` `dictada` o `cancelada`, y campos extra como `asistentes` (se ignoran). Agento lo traduce antes de validar:

- `dni`/`nombre` = la instructora que **realmente dictó** la clase (confirmado por Firme Studio).
- Si la clase la **suplió** otra persona, Firme Studio envía además `dni_titular` y `nombre_titular` (la instructora asignada originalmente). Sin esos campos, la titular es la misma persona y no hay suplencia. El pago es para quien dictó, con **su propia** tarifa por hora (ver «Reglas de pago por clase»).
- En una clase no dictada (`cancelada`/`no_dictada`), `dni` es la instructora asignada.
- `cancelada` se trata como `cancelada_estudio` (no se paga, igual que `no_dictada`).

Ejemplo con suplencia: `{"clase_id":"CL-9","dni":"22222222","nombre":"Pepita Soto","dni_titular":"11111111","nombre_titular":"Luchita Gómez","fecha":"2026-11-10","hora_inicio":"07:00","hora_fin":"08:00","estado":"dictada"}`.

## Credenciales (operación en Agento)

La empresa se determina **solo por el token**.

**Por pantalla (recomendado):** Configuraciones → **Integraciones** (permiso `empresas.editar`, empresa activa). Ahí se ve el catálogo de sistemas, la URL de envío con botón de copiar, y se **crea** una credencial (nombre y vencimiento opcionales) o se **revoca**. El token se muestra una sola vez al crearla. Requiere que la empresa tenga activado «Pago por clases habilitado». API: `GET /api/empresas/{empresa}/integraciones`, `POST .../integraciones/credenciales`, `POST .../integraciones/credenciales/{id}/revocar`. Los sistemas disponibles salen de `config/integraciones.php` → `proveedores`: para otro cliente/sistema se agrega una entrada, su ruta de recepción y su middleware.

**Por comando (alternativa para operación):**

```powershell
php artisan integraciones:crear-credencial <empresa_id> firme_studio --nombre="Firme Studio"
```

El token se muestra una única vez; en la base solo queda su hash SHA-256. Entregarlo por un canal seguro (nunca por correo en texto plano). Para revocar: botón «Revocar» del panel. Para rotar: crear otra credencial y revocar la anterior.

Límite: `INTEGRACIONES_POR_MINUTO` (60 por IP y por token). Tope de clases por envío: `INTEGRACIONES_MAX_CLASES` (1000).

## Seguridad y datos personales

- La empresa nunca se toma del cuerpo; un `empresa_id` enviado se ignora.
- Los logs registran solo identificadores y conteos, sin DNI ni nombres.
- El endpoint no devuelve información del contrato ni de otras empresas ante una credencial inválida.

## Cómo se calcula el pago (en Agento)

Firme Studio **no envía montos**. El pago sale del **ciclo mensual** de la empresa (Nóminas → Gestión de remuneraciones → Ciclos y cálculos), igual que el de cualquier locador:

- La tarifa es **por hora y por instructora** y se registra en la **ficha del colaborador** (Información de contrato → «Cálculo del honorario»: **Por hora**; el «Salario» pasa a ser la tarifa por hora). La instructora es **locadora** (Locación de Servicios) con periodicidad **mensual**. Vive en `colaborador_remuneraciones` (con vigencia; un cambio es una fila nueva y nunca pisa la anterior). La opción «Por hora» solo aparece en empresas con «Pago por clases habilitado».
- Al calcular el ciclo, `CalcularReciboHonorarios` (Nóminas) detecta el modo `por_hora` y pide a Integraciones (`PagoPorClasesDelPeriodo`) lo que valen las clases que la instructora **dictó** en el período. Con ese monto sigue el recibo normal: ingreso `HONORARIO_BRUTO`, **retención de 4ta** (tasa y umbral de los parámetros de la empresa; sin retención con suspensión), neto, boleta/RH, PLAME y exportes bancarios. Sin horas extra, tardanzas, faltas ni feriados: la tarifa no es un sueldo mensual.
- El monto de cada clase es `tarifa por hora × duración (hora_fin − hora_inicio)`, redondeado al centavo (medio hacia arriba).
- Una clase `dictada` se paga a **quien la dictó** con la tarifa por hora de la **titular** vigente a la **fecha de la clase**. Ejemplo: Luchita (S/ 80) está enferma y la suple Pepita (S/ 60): Pepita cobra S/ 80 por esa clase y S/ 60 por las suyas.
- `cancelada_estudio` y `no_dictada` no se pagan.
- **No se pagan** (quedan observadas) las clases con DNI desconocido, fuera del periodo del lote, ya enviadas en otro lote vigente, con hora de fin no posterior a la de inicio, o cuya **titular no tiene tarifa por hora vigente** (en ese caso el recibo muestra una alerta con cuántas clases quedaron sin pagar).
- Un lote **anulado** no se paga y sus clases pueden reenviarse en otro lote.
- Se recalcula en cada cálculo del ciclo con las tarifas vigentes: no depende de montos guardados. Importes con `bcmath` (cadenas), nunca `float`.

La regla de retención definitiva la valida el contador (`docs/legal/pendientes.md` §3).

> **Excepción a la regla de Nóminas:** este es el único cambio en `app/Modules/Nominas` (archivo `CalcularReciboHonorarios.php`), autorizado a propósito para integrar el pago por clases al ciclo. Todo está condicionado a `modo_calculo_honorarios = 'por_hora'`, valor que solo usan las empresas con pago por clases: las demás conservan el comportamiento anterior.

## Panel «Clases dictadas» (Gestión de remuneraciones)

Solo revisión, no paga:

1. **Lotes recibidos:** estado, clases, observadas y monto estimado.
2. **Revisar** un lote: cada clase con titular, quién dictó, suplencia, tarifa por hora aplicada, monto estimado y observación. **Recalcular montos** si se registró una tarifa nueva.
3. **Anular** un lote enviado por error (con motivo): sus clases dejan de pagarse.

Endpoints del panel (JWT): `GET /api/clases-externas/lotes`, `GET /api/clases-externas/lotes/{id}`, `POST .../calcular`, `POST .../anular`. Permisos: los de Nóminas (`nominas.ver`, `.calcular`, `.aprobar`); no se crean permisos nuevos. Ya no existen las acciones de aprobar, pagar, TXT BBVA ni el endpoint de tarifas.

## Limitaciones conocidas
- Las clases cuya fecha cae en un ciclo ya cerrado no se pagan solas: si llegan tarde (o un lote se reemplaza después de cerrar el ciclo), hay que reabrir el ciclo o pagarlas por planilla complementaria.
- Reenviar un lote (misma `referencia`) reemplaza sus clases en cualquier momento mientras no esté anulado; si el ciclo ya se calculó, hay que recalcularlo para que tome el cambio.
- La retención se calcula sobre el honorario total del ciclo de la instructora (las clases de todos sus lotes del mes), como cualquier recibo por honorarios.
- Confirmar con Firme Studio el contrato de suplencias: `dni_titular` solo viaja cuando otra persona dictó la clase (ver «Formato simple»).
- Las tablas `tarifas_clase` y `clases_externas_pagos` (y los modelos `TarifaClase`, `PagoClasesExternas`) quedan sin uso desde esta integración; no se borran para no tocar datos ni migraciones ya aplicadas.

## Reglas de pago por clase (actualización)

- **Hora completa.** Cada clase se paga como mínimo una hora completa a la tarifa por hora de quien la dictó: una clase de 55 minutos (06:00 a 06:55) vale la tarifa entera. Una clase de más de una hora se paga por su duración.
- **Llegada tarde.** Si el envío trae `hora_llegada` (HH:mm) y es posterior a `hora_inicio` por más de la tolerancia, se descuenta un porcentaje de esa clase. Sin `hora_llegada` no se descuenta.
  - **Por empresa** (Configuración → Empresas, con «Pago por clases» activo): `pago_clases_descuento_tardanza` (por defecto 20) y `pago_clases_tolerancia_minutos` (por defecto 5). Llegar a los 5 minutos justos no es tarde; a los 6 sí. Opcionalmente `pago_clases_descuento_desde` (fecha): las clases anteriores a ella no se descuentan por tardanza; vacío = rige para todas.
  - **Por instructora**: «Descuento por tardanza (%)» en su remuneración por hora. Vacío = el de la empresa; 0 = exonerada. Tiene vigencia e historial como la tarifa, y se toma el vigente a la fecha de cada clase.
  - La fórmula de la boleta indica cuántas clases fueron tarde, el porcentaje aplicado y el descuento.
- **Estados.** Se pagan solo las clases `dictada`. `falta`, `programada`, `cancelada` y `sin_confirmar` no se pagan; una clase `sin_confirmar` se paga cuando se reenvía como `dictada` **o cuando se confirma a mano en Agento**. Esa confirmación (panel «Clases externas» → Revisar lote → «Confirmar», permiso `nominas.calcular`, motivo obligatorio) se guarda aparte, por `clase_id`, en `clases_externas_confirmaciones`: sobrevive al reenvío del lote, queda con quién y por qué, y se puede revertir (`DELETE /api/clases-externas/clases/{clase}/confirmacion`) mientras el lote no esté aprobado, pagado ni anulado. La clase se paga a su titular con su tarifa, sin descuento por tardanza (no hay hora de llegada). Si luego Firme la envía como `dictada`, manda lo que informa Firme.
- **Suplencias.** Si una clase llega en dos filas con el mismo `clase_id` (la titular con `falta` y quien la dictó con `dictada`), Agento las une en una sola clase: se paga una vez a quien la dictó **con su propia tarifa** (desde diciembre de 2026: reemplazar no cambia el monto; antes se usaba la de la titular). La titular que faltó no cobra esa clase. Dos filas `dictada` con el mismo `clase_id` se rechazan.

## Pago híbrido: sueldo base ajustado por clases

Si la remuneración vigente de la instructora (modo «Por hora») tiene **Sueldo base mensual**, su honorario del período deja de ser la suma de las clases dictadas y pasa a ser ese sueldo ajustado con lo que informa Firme Studio. Todo se valora con la tarifa por hora de la instructora vigente a la fecha de cada clase (mínimo una hora por clase):

| Situación | Efecto |
|---|---|
| Dictó una clase suya | Ya está en el sueldo base; solo se descuenta su tardanza (regla del 20 %, desde «Descontar desde») |
| Cubrió la clase de otra instructora | Suma (con descuento si llegó tarde) |
| Era la titular y la dictó otra persona | Resta |
| Era la titular y la clase quedó «no dictada» (falta) | Resta |
| Cancelada por el estudio, «sin confirmar» u observada | No ajusta |

El resultado nunca baja de cero. Sin sueldo base, la instructora se paga solo por clases dictadas, como antes. El campo se llena en la ficha del colaborador (Cálculo del honorario «Por hora»). Código: `Integraciones/Application/AjusteSueldoBaseClases.php`.

## Anular descuentos por tardanza o falta

En el detalle del lote («Revisar»), quien tenga el permiso `nominas.calcular` puede **anular** el descuento de una clase:

- **Tardanza** (clase dictada con llegada tarde): la clase se paga completa, sin el descuento.
- **Falta** (clase «no dictada» de una titular): deja de restar del sueldo base. Solo tiene efecto en quien cobra con sueldo base (pago híbrido).

Se exige un motivo (mínimo 5 caracteres) y queda registrado quién y cuándo. La anulación se guarda por el `clase_id` del proveedor, así que **sobrevive a un reenvío del lote**. Se puede restaurar (con motivo): la fila se conserva como evidencia. Solo se puede anular o restaurar mientras el lote esté recibido u observado. Endpoints: `POST /api/clases-externas/clases/{clase}/anular-descuento` y `DELETE /api/clases-externas/clases/{clase}/anulacion-descuento`. Tabla: `clases_externas_anulaciones`.

## Resumen por instructora

En el detalle de un lote hay una pestaña **«Resumen por instructora»** (`GET /api/clases-externas/lotes/{lote}/resumen`, permiso `nominas.ver`). Por cada instructora muestra el sueldo base (o «Por clases»), lo que cubrió y a quién, las clases en que la reemplazaron y quién las dictó, sus faltas, sus tardanzas con su descuento (y las anuladas), las clases canceladas por el estudio o sin confirmar, y el **total estimado**. Es solo lectura y se valora en cada consulta con las tarifas vigentes, igual que el ciclo mensual, así que coincide con la boleta. Código: `Integraciones/Application/ResumenInstructorasDelLote.php`.

## Boleta del pago híbrido y conceptos «Horas extra» / «Clases extra»

> **Excepción autorizada a la regla de Nóminas** (autorizada por el responsable del proyecto, solo para empresas con «Pago por clases», es decir Firme Studio). Cambios en Nóminas: `CalcularReciboHonorarios` (rama con sueldo base) y `CicloRemunerativoService` (ingresos admitidos). No alteran a nadie más: la rama solo corre si la remuneración tiene `sueldo_base_clases` (columna nueva, NULL por defecto) y los ingresos nuevos solo se admiten con `pago_por_clases_habilitado`.

Con sueldo base, la boleta muestra el **bruto acordado** y cada ajuste en su línea; el neto no cambia respecto del honorario ya ajustado (la base de la retención de 4.ª sigue siendo ese honorario):

| Línea | Tipo | Qué es |
|---|---|---|
| Honorario bruto | Ingreso | El sueldo base acordado |
| Clases extra | Ingreso | Clases que cubrió de otra instructora, a su tarifa (sin su tardanza) |
| Descuento por tardanza en clases | Egreso | Tardanzas de sus clases (% de cada clase) |
| Descuento por clase no brindada | Egreso | Faltas y clases en que la reemplazaron, a su tarifa |

Si los descuentos superan al sueldo, el honorario no baja de cero y la última línea se recorta para que la boleta cuadre.

**Horas extra** y **Clases extra** (códigos `HORAS_EXTRA_CLASES` y `CLASES_EXTRA`) también se pueden registrar a mano en «Registrar concepto» para honorarios de estas empresas. Migración: `2026_12_02_000003_agregar_conceptos_horas_y_clases_extra.php` (solo inserta dos filas en el catálogo).

**Falta anulada = la clase se considera dictada por la titular.** Con sueldo base no se le descuenta; **sin sueldo base se le paga la clase** a su tarifa (como si hubiera llegado «dictada»). Sirve cuando Firme marca «falta» una clase que la instructora sí dictó.
