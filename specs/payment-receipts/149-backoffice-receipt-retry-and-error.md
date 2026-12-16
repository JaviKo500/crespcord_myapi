# SPEC 149 — Reintentar un comprobante y ver por qué falló, desde el back office

> **Estado:** Implemented · **Depende de:** SPEC 132 (`myapi_payments_admin_access()`), SPEC 138 (tabla `myapi_payment_receipts`), SPEC 139 (PDF del comprobante), SPEC 140 (emisión, cola y reintentos), SPEC 145 (PDF de un comprobante anulado), SPEC 146 (página de detalle del comprobante) · **Fecha:** 2026-12-16
>
> **Objetivo:** Que el operador vea en el detalle de un comprobante por qué no se generó su PDF, y pueda volver a generarlo con un botón, sin pedir ayuda técnica.

**Por qué existe esta spec:** la cola de la SPEC 140 intenta el PDF tres veces y, si las tres fallan, el comprobante queda en "Fallido" para siempre. El motivo solo está en el watchdog, que el operador no lee, y no hay forma de reintentarlo desde el back office: hoy se arregla en la base de datos. La SPEC 146 dejó el reintento fuera a propósito (decisión 16).

---

## Alcance

**Dentro:**

- **`myapi.install`** (modificar): dos columnas nuevas en `myapi_payment_receipts` y `myapi_update_7056()`.
- **`includes/myapi.payment_receipt_issue.inc`** (modificar):
  - El fallo de un intento guarda el motivo y su fecha en la fila; un PDF generado los borra.
  - `myapi_payment_receipt_retry($receipt_id)`: genera el PDF en la misma petición y devuelve el resultado.
  - El worker y el reintento toman un lock por comprobante, para no generar el mismo PDF dos veces a la vez.
- **`includes/myapi.payment_receipts_admin.inc`** (modificar):
  - Bloque "Último error" en el detalle.
  - Botón *Reintentar* en el detalle y su formulario de confirmación.
- **`myapi.module`** (modificar, solo rutas): `admin/content/payment-receipts/%/retry`, con `myapi_payments_admin_access()`.
- **Tests**: `PaymentReceiptIssueTest`, `PaymentReceiptsAdminPageTest`, `PaymentReceiptModelTest` y `ModuleContractTest`.
- **Docs**: `docs/payment-receipt-issue.md`, `docs/payment-receipts-list.md` y `docs/payment-receipt-model.md`.
- **`docs/produccion-checklist.md`** (modificar): `drush updb` de la 7056.

**Fuera de alcance:**

- Reenviar el correo de un comprobante ya generado (SPEC 150).
- Regenerar un comprobante `generated` con datos nuevos, o anularlo desde el back office.
- Reintento masivo de varios comprobantes.
- Columna de error en el listado o en el CSV.
- Traducir el error técnico a un catálogo de mensajes.
- Acceso del `administrador edificio`.

---

## Modelo de datos

Dos columnas nuevas en `myapi_payment_receipts`:

| Columna | Tipo | Contenido |
|---|---|---|
| `last_error` | `varchar(255)`, nulo | Mensaje de la excepción del último intento fallido, recortado a 255 caracteres |
| `last_error_time` | `int`, nulo | Unix timestamp de ese intento |

- Las escribe `myapi_payment_receipt_issue_fail()` en cada intento fallido, también cuando la fila es `voided` sin PDF (que no cambia de estado). Un `voided` que ya tiene su PDF no se escribe.
- Las pone a `NULL` el mismo `UPDATE` que guarda `pdf_fid`.
- `myapi_update_7056()` las crea con `db_add_field()`, leyendo la definición de `hook_schema()`, y no hace nada si ya existen.
- Las filas anteriores quedan con las dos a `NULL`: un `failed` antiguo no muestra motivo.

---

## Comportamiento

### Bloque "Último error"

Aparece en el detalle solo cuando `last_error` no es nulo, debajo del bloque "Comprobante":

- La fecha del intento, `d/m/Y H:i`.
- Una frase fija, según haya o no botón *Reintentar* en la página:
  - Con botón: "No se pudo generar el PDF. Puede reintentarlo con el botón de abajo; si vuelve a fallar, avise a soporte con este detalle."
  - Sin botón (una versión anterior con error): "No se pudo generar el PDF. Avise a soporte con este detalle."
- El texto de `last_error`, con `check_plain()`.

### Cuándo aparece *Reintentar*

Las tres condiciones a la vez:

| Condición | Motivo |
|---|---|
| La fila es la versión más alta de su pago | Una versión anterior no se regenera |
| `pdf_fid` es nulo | Hay algo que generar |
| El estado es `failed`, `pending` o `voided` | Son los tres estados en los que el worker genera un PDF |

- Un `pending` cuenta porque su ítem de la cola puede haberse perdido: en ese caso nadie lo va a procesar.
- En cualquier otro caso el botón no se muestra y la ruta `…/retry` responde 404.

### Qué hace *Reintentar*

1. Formulario de confirmación (`confirm_form()`), con el número del comprobante. La acción viaja por POST con el token del formulario.
2. Al confirmar, `myapi_payment_receipt_retry()` toma el lock del comprobante y genera el PDF en esa misma petición, con el mismo código que el worker.
3. Resultado:

| Resultado | Fila | Mensaje al operador |
|---|---|---|
| PDF generado, fila `pending` o `failed` | `generated`, con `pdf_fid`; error borrado. Se encolan el correo y la push, como en la emisión normal | "Comprobante generado. El correo al pagador sale en un minuto." |
| PDF generado, fila `voided` | Sigue `voided`, con `pdf_fid`. No se envía nada (SPEC 145) | "PDF del comprobante anulado generado." |
| Falla | `failed` (o sigue `voided`), con el error nuevo. No se programa reintento automático | "No se pudo generar el comprobante:" y el error |
| El lock está tomado | Sin cambios | "El comprobante se está generando en este momento. Vuelva a abrirlo en un minuto." |
| La fila cambió y ya no cumple las condiciones | Sin cambios | "El comprobante ya no necesita reintento." |

4. Vuelve al detalle del comprobante.
5. Cada reintento deja una entrada en el watchdog con el `uid` del operador, el id del comprobante y el resultado.

- El reintento reutiliza el número y el código de seguridad: solo se reconstruye el PDF (igual que la SPEC 140).
- Un reintento del operador no cuenta para los tres intentos automáticos ni los reinicia.

---

## Plan de implementación

1. **Schema.** Columnas en `hook_schema()`, `myapi_update_7056()` y ajuste de `PaymentReceiptModelTest`. Verificar: `make updb`, `make test`.
2. **Guardar y borrar el error.** `myapi_payment_receipt_issue_fail()` y el `UPDATE` del worker. Tests en `PaymentReceiptIssueTest`. Verificar: `make test`.
3. **Lock y `myapi_payment_receipt_retry()`.** Extraer del worker el núcleo "generar, guardar y actualizar" para que lo usen los dos. Tests de los cinco resultados. Verificar: `make test`, `make stan`.
4. **Detalle.** Bloque "Último error", botón, formulario de confirmación y ruta. Tests en `PaymentReceiptsAdminPageTest`. Verificar: `make cc`; en local, reintentar un `failed` real.
5. **Documentación.** Los tres docs y el checklist. Si existe `manual_backoffice/guia/07_comprobantes.md` (SPEC 153), añadir el apartado "Si un comprobante falló".

---

## Criterios de aceptación

Automáticos (`make test`, `make stan`):

- [x] Un intento fallido guarda `last_error` (máximo 255 caracteres) y `last_error_time`, también en una fila `voided`.
- [x] Un PDF generado deja las dos columnas a `NULL`.
- [x] `myapi_payment_receipt_retry()` devuelve cada uno de los cinco resultados de la tabla y nunca lanza.
- [x] Un reintento fallido no crea ítems en la cola de reintentos.
- [x] El botón aparece solo con las tres condiciones; no aparece en un `generated`, un `superseded`, un `voided` con PDF ni en una versión anterior.
- [x] Un `<script>` dentro de `last_error` sale escapado.
- [x] `ModuleContractTest` y PHPStan pasan.

Manuales en local (`make up`):

- [x] Los cinco comprobantes `failed` del 1 de diciembre se generan con *Reintentar* y pasan a "Generado".
- [x] Un `pending` sin ítem en la cola se genera con *Reintentar*.
- [x] Tras un reintento correcto, el correo llega a Mailpit con el PDF adjunto.
- [x] Con la librería TCPDF renombrada, *Reintentar* muestra el error y el bloque "Último error" lo conserva al recargar.
- [x] `…/retry` responde 403 al `administrador edificio` y 404 para un comprobante `generated`.
- [x] Sin `Warning`, `Notice` ni `Deprecated` en el watchdog.

---

## Decisiones

Todas son propuestas, pendientes de que el usuario las confirme.

1. **Sí: el reintento genera el PDF en la misma petición; no: lo encola.** El operador ve el resultado al momento. Encolarlo lo dejaría mirando un "Pendiente" sin saber si funcionó.
2. **Sí: el botón cubre `failed`, `pending` y `voided` sin PDF; no: solo `failed`.** Un `pending` con el ítem perdido y un `voided` cuyo PDF falló tampoco tienen hoy otra salida.
3. **Sí: se guarda el mensaje técnico tal cual; no: un catálogo de motivos.** Los fallos posibles no se conocen de antemano. La frase fija dice qué hacer; el detalle técnico es para soporte.
4. **Sí: los mismos roles que el listado (`administrator` y `backend`).** Quien ve el comprobante puede reintentarlo.
5. **Sí: un lock por comprobante.** Es lo que permite ofrecer el botón en un `pending` sin riesgo de generar dos veces a la vez.
6. **No: columna de error en el listado.** El filtro por estado "Fallido" ya los reúne; el motivo se lee en el detalle.

---

## Riesgos

| Riesgo | Mitigación |
|---|---|
| El mensaje técnico puede incluir rutas del servidor. | Solo lo ven `administrator` y `backend`. Se escapa y se recorta a 255 caracteres. |
| Generar el PDF en la petición tarda uno o dos segundos. | Es una acción puntual del operador, con confirmación previa. |
| El operador reintenta un `pending` recién emitido y el correo sale antes que por la cola. | No se duplica: el ítem de la cola encuentra la fila `generated` y no hace nada. |
| El fallo tiene una causa que el reintento no arregla (pago borrado, condominio borrado). | El error se muestra y se guarda. Queda documentado que esos casos necesitan soporte. |
