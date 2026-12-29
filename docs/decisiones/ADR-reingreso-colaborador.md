# ADR: Reingreso de un colaborador cesado

- **Estado:** fases 1 y 2 implementadas (fase 2 autorizada por el responsable de Nóminas el 2026-11-30; detalle en `docs/seguridad/estado-hardening.md`)
- **Fecha:** 2026-11-30
- **Caso que lo origina:** colaboradora de Livex cesada en agosto 2026 que reingresó en noviembre 2026.

## Contexto

Hoy Agento no tiene flujo de reingreso:

- **No se puede registrar como nuevo:** `colaboradores` tiene único `(empresa_id, tipo_documento, numero_documento)`.
- **"Reactivar" no sirve:** `ColaboradorService::reactivar()` revierte un cese hecho **por error**. Exige anular la liquidación vigente, borra fecha/motivo/causal del cese y conserva la `fecha_ingreso` original: trataría el reingreso como un vínculo continuo (CTS, vacaciones y gratificación contarían desde el primer ingreso), lo que es incorrecto.
- **Selección** (`ContratacionService`, resolución `vincular_reingreso`) solo crea una tarea "Gestionar reingreso" y deja dicho en el código que no existe el flujo.

Un reingreso es un **vínculo laboral nuevo** con la misma persona. El vínculo anterior ya terminó y se liquidó.

Nóminas ya razona por vínculo en sus tablas históricas: `BeneficioSocialHistorico`, `SaldoVacacionalHistorico`, `SaldoLaboralPendiente` y `NominaImportacionHistoricaDetalle` se identifican por `colaborador_id + fecha_ingreso_vinculo`. En cambio, el cálculo y los exportes leen **siempre** `colaboradores.fecha_ingreso` / `fecha_cese` (las fechas del vínculo actual), también para ciclos pasados.

## Decisión

### 1. Misma ficha, vínculos anteriores archivados

Se conserva **el mismo registro de colaborador** (mismo id y legajo): su historial (boletas, liquidación, legajo, asistencia) sigue en un solo lugar y no se duplica la persona.

`colaboradores.fecha_ingreso` / `fecha_cese` siguen representando **el vínculo vigente**. Los vínculos terminados se archivan en una tabla nueva del módulo Personas:

`colaborador_vinculos_anteriores`

| Columna | Tipo | Nota |
|---|---|---|
| id | bigint | |
| empresa_id | FK empresas | `EmpresaScope` |
| colaborador_id | FK colaboradores | |
| fecha_ingreso | date | del vínculo terminado |
| fecha_cese | date | del vínculo terminado |
| motivo_cese, causal_cese | string, nullable | copia del cese |
| cargo, regimen_laboral, tipo_contrato | snapshot | para consulta |
| reingreso_fecha | date | fecha de ingreso del vínculo que lo reemplazó |
| reingreso_motivo | text | obligatorio |
| registrado_por | FK users | |
| timestamps | | |

Índice único `(colaborador_id, fecha_ingreso)`; índice `(empresa_id, colaborador_id)`.

- Es **aditiva**: no hay backfill. Los colaboradores existentes no tienen vínculos anteriores; las filas solo nacen al registrar un reingreso. Cumple la regla de no modificar datos existentes.
- No guarda FK a `liquidaciones_cese` (sería una dependencia Personas → Nóminas). La liquidación ya se identifica por `colaborador_id + fecha_cese`.

### 2. Acción "Registrar reingreso" (Personas)

Caso de uso `Personas/Application/RegistrarReingreso`. Tiene reglas propias, así que va separado del CRUD.

Endpoint: `POST /api/colaboradores/{colaborador}/reingreso`, permiso `colaboradores.crear` (o uno nuevo, `colaboradores.reingresar`), pertenencia por empresa del token.

**Precondiciones** (si falla alguna, 422 con mensaje en español):

1. El colaborador pertenece a la empresa activa, está cesado (`activo = false`, `fecha_cese` no nula) y no está eliminado.
2. `fecha_ingreso_nueva > fecha_cese`.
3. **Liquidación del vínculo anterior cerrada:** existe una `LiquidacionCese` vigente para ese `fecha_cese` en estado `aprobada` o `pagada`. Si está en `calculada`, se bloquea, porque se calcula con las fechas del colaborador y tras el reingreso las perdería. **No se exige si el vínculo anterior era de locación de servicios** (recibos por honorarios): no genera beneficios sociales y el sistema no permite liquidarlo.
4. **El ciclo que contiene `fecha_cese` está cerrado o pagado**, para que nada recalcule la boleta del mes del cese con las fechas nuevas.
5. No hay complementarias en borrador (`calculada`) sobre boletas del vínculo anterior.

**Datos que pide** (es el mismo formulario del alta, precargado con la ficha):
- fecha de ingreso nueva y motivo del reingreso;
- sede, área, cargo, horario y días de descanso rotativo;
- régimen, tipo de contrato, categoría, confianza y flags de tardanza, faltas y HE;
- sistema previsional y AFP;
- remuneración (salario, moneda, periodicidad, asignación familiar);
- cuenta bancaria (opcional; si no se envía, se conserva);
- periodo de prueba: si aplica o no (ver Pendientes legales).

**Efectos**, en una transacción con `lockForUpdate` sobre el colaborador:

1. Inserta la fila en `colaborador_vinculos_anteriores` con las fechas y datos del vínculo terminado.
2. Actualiza la ficha: `fecha_ingreso = nueva`, `fecha_cese = null`, `motivo_cese = null`, `causal_cese = null`, `fecha_fin_contrato` según el nuevo contrato, `activo = true`, más los datos laborales enviados.
3. Inserta una nueva `colaborador_remuneraciones` y una nueva `colaborador_condiciones_laborales` con `vigencia_desde = fecha_ingreso_nueva`. Son historiales: no se sobrescribe ninguna fila anterior.
4. Crea la asignación de horario desde la fecha nueva. Las del vínculo anterior ya quedaron cerradas por el cese.
5. Crea el periodo de prueba si se indicó.
6. Registra el evento en Auditoría, solo con identificadores.
7. Marca la tarea `Tarea::REINGRESO` de Selección como resuelta si existe.
8. Después del commit, notifica el cambio al ciclo del mes de reingreso (`NotificarCambioAsistenciaCiclo`), como ya hace el cese.

**No hace:** no anula ni modifica la liquidación, no borra boletas ni asistencia del vínculo anterior y no cambia `legajo`.

### 3. Frontend (Personas → ficha)

- En un colaborador cesado se muestran dos acciones con textos claros:
  - **"Registrar reingreso"** (principal): abre el formulario precargado.
  - **"Revertir cese (registrado por error)"**: es el "Reactivar" actual, renombrado para que no se use en reingresos.
- Nueva sección **"Vínculos anteriores"** en la ficha: ingreso, cese, motivo y enlace a la liquidación.
- La tarea "Gestionar reingreso" de Selección enlaza al formulario.

### 4. Fase 2 — Nóminas (requiere autorización del responsable de Nóminas)

Con la fase 1, el mes del reingreso y los siguientes se calculan bien: `fecha_ingreso` es la nueva, así que el prorrateo por ingreso tardío y la CTS, vacaciones y gratificación del nuevo vínculo arrancan desde ahí. Lo que **no** queda bien es todo lo que vuelve a mirar un **periodo anterior** usando las fechas del colaborador:

| Consumidor | Riesgo tras el reingreso |
|---|---|
| `CalcularBoletaColaborador` / `CalcularReciboHonorarios` (prorrateo por ingreso o cese) | Recalcular un ciclo del vínculo anterior pagaría 0 días: el ingreso ahora es posterior |
| `BoletaService` (selección de colaboradores por ciclo, l. 838-847) | Un ciclo anterior no incluiría a la persona |
| `AfpNetFilaBuilder` / `ResolverExcepcionAfpNet` | Regenerar AFPnet de agosto perdería la marca de cese |
| `VerificarConsistenciaAsistenciaCiclo` | Ventanas de vigencia erróneas en ciclos anteriores |
| `LiquidacionCeseController` (datos de la liquidación, l. 50-55) | Ver o recalcular la liquidación anterior mostraría las fechas nuevas |
| `BeneficioSocialService` (CTS/gratificación por vínculo) | Debe distinguir el vínculo vigente del anterior en semestres compartidos |

Propuesta: un único servicio de Personas, `VinculoLaboral::vigenteEn(Colaborador $c, string $fecha): ?array{ingreso, cese}`, que responde con el vínculo que cubre esa fecha (el vigente o uno de `colaborador_vinculos_anteriores`). Los consumidores de la tabla pasan a usarlo cuando trabajan sobre un periodo. Para colaboradores sin vínculos anteriores devuelve lo mismo que hoy, así que el comportamiento observable no cambia. Se demuestra con los tests de Nóminas y con `git diff main...<rama> --stat -- app/Modules/Nominas`.

**Mientras la fase 2 no exista**, las precondiciones 3 a 5 de la fase 1 impiden los casos peligrosos: el vínculo anterior queda cerrado y pagado antes del reingreso. Además, el detalle del ciclo debe mostrar una alerta si se intenta recalcular o regenerar exportes de un ciclo anterior para alguien con vínculos anteriores.

## Decisiones tomadas al implementar la fase 1

- **Sin `EmpresaScope` en `ColaboradorVinculoAnterior`**, igual que las demás tablas hijas del colaborador (remuneraciones, condiciones, periodos de prueba). Solo se lee con `Colaborador::vinculosAnteriores()` después de comprobar la pertenencia. Un scope por empresa *activa* ocultaría los vínculos a un administrador que opera otra de sus empresas autorizadas.
- **Pertenencia en `ReingresoColaboradorRequest::authorize()`**: una empresa ajena recibe 403 antes de validar el cuerpo (cumple `AislamientoRutasTest`).
- **Permiso `colaboradores.crear`**: un reingreso es un alta de vínculo. No se creó un permiso nuevo para no tocar seeders.
- **La tarea "Gestionar reingreso" de Selección no se cierra sola.** Personas no depende de Reclutamiento: lo contrario crearía una dependencia circular, porque Reclutamiento ya depende de Personas. RR. HH. la completa a mano, como hoy.
- **Lecturas de Nóminas solo para las precondiciones** (`LiquidacionCese`, `CicloRemunerativo`, `PlanillaComplementariaDetalle`), con el mismo precedente que ya existe en `ColaboradorService::reactivar()`. No se modificó ningún archivo de Nóminas.
- **Se conservan** de la ficha: la periodicidad y el modo de cálculo de la remuneración, y los datos personales, previsionales y bancarios. Se editan después en la ficha.
- **Calendario:** se genera solo para el mes del reingreso, con el mismo criterio que el alta (`calendarioPorDefecto`), y sin tocar los días que ya tengan fila.
- En la ficha, **"Reactivar" pasa a llamarse "Revertir cese"**, con una advertencia de que solo es para ceses registrados por error.

## Decisiones tomadas al implementar la fase 2 y el cambio planilla ↔ RH

- **`VinculoLaboral::proyectar($colaborador, $desde, $hasta)`** (Personas/Support) devuelve el mismo objeto si el periodo cae en el vínculo vigente. Si cae en uno archivado, devuelve una copia en memoria con fechas, cargo, régimen, contrato, tipo de trabajador y categoría de ese vínculo. La copia no queda "sucia": guardarla no escribe esos valores. Nóminas la usa al empezar a trabajar sobre un periodo, sin cambiar el resto de su lógica.
- **Se archivan también el tipo de trabajador y la categoría** (migración `2026_11_30_000003`), porque no tienen historial propio y PLAME los lee.
- **El reingreso debe ser en un mes posterior al del cese**: una boleta mensual representa un solo vínculo.
- **Planilla ↔ Recibos por Honorarios:** el contrato decide el tipo de trabajador (`Colaborador::tipoTrabajadorParaContrato`). En locación el régimen se fija en «Locación de Servicios» y no hay categoría. En planilla, el régimen no puede ser de locación, la categoría es obligatoria (trabajador) y el pago es mensual con `mensual_con_faltas`. Para RH se eligen periodicidad, modo de cálculo y suspensión de 4ta.
- **Protecciones nuevas:** no se anula la liquidación de un vínculo archivado ni se crean complementarias sobre sus boletas; CTS y gratificación del vínculo nuevo no suman boletas del anterior.
- **Fuera de alcance:** `AsegurarCoberturaAsistenciaPeriodo` (Asistencia) no se adaptó.

## Pendientes legales (en `docs/legal/pendientes.md`, sección 5)

- **Periodo de prueba en reingreso:** confirmar con el abogado cuándo no corresponde (reingreso al mismo puesto) y si basta con que RR.HH. lo decida en el formulario.
- **Reingreso dentro del mismo semestre o año:** confirmar el tratamiento de gratificación, CTS y 5ta cuando la liquidación ya pagó los truncos del vínculo anterior.
- **Plazo mínimo entre cese y reingreso:** si el reingreso es inmediato (días), validar que no deba tratarse como continuidad del vínculo.

## Alternativas descartadas

- **Crear un colaborador nuevo:** lo impide el índice único y duplicaría a la persona (PLAME, AFP, legajo, historial).
- **Usar "Reactivar":** borra el cese, exige anular la liquidación y une los dos vínculos.
- **Tabla de vínculos con backfill de todos los colaboradores:** sería más uniforme, pero viola la regla de no hacer backfills sobre datos existentes.

## Plan de implementación

1. **Fase 1 (Personas + frontend):** migración aditiva, caso de uso `RegistrarReingreso`, endpoint, permiso, auditoría, cierre de la tarea de Selección, formulario y sección de vínculos en la ficha, renombrado de "Reactivar". Tests: precondiciones, efectos, aislamiento por empresa y `AislamientoRutasTest`.
2. **Fase 2 (Nóminas, con autorización):** `VinculoLaboral::vigenteEn` y adopción en los consumidores de la tabla. Tests de regresión de Nóminas sin cambios y tests nuevos de recálculo de un ciclo anterior.
3. **Caso Livex:** verificar las precondiciones (liquidación de agosto aprobada o pagada, ciclo de agosto pagado) y registrar el reingreso con su fecha real.
