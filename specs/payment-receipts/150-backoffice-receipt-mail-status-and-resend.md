# SPEC 150 — Estado del correo del comprobante y reenvío desde el back office

> **Estado:** Implemented · **Depende de:** SPEC 132 (`myapi_payments_admin_access()`), SPEC 138 (tabla `myapi_payment_receipts`), SPEC 140 (correo del comprobante y cola de correo), SPEC 145 (un comprobante anulado no se envía), SPEC 146 (página de detalle del comprobante), SPEC 149 (`myapi_update_7056()`, que va antes) · **Fecha:** 2026-12-16
>
> **Objetivo:** Que el operador vea en el detalle de un comprobante a qué dirección se envió el correo y si salió, y pueda reenviarlo con un botón.

**Por qué existe esta spec:** cuando un residente dice "no me llegó el comprobante", el operador no tiene cómo saber si el correo salió, a qué dirección ni si falló. El resultado del envío solo está en el watchdog. Tampoco puede reenviarlo: hoy descarga el PDF y lo manda desde su propio correo. La SPEC 146 dejó el reenvío fuera a propósito (decisión 16).

---

## Alcance

**Dentro:**

- **`myapi.install`** (modificar): tres columnas nuevas en `myapi_payment_receipts` y `myapi_update_7057()`.
- **`includes/myapi.mail_queue.inc`** (modificar): un ítem puede nombrar una función que recibe el resultado final del envío. La cola sigue sin saber nada de comprobantes.
- **`includes/myapi.payment_receipt_issue.inc`** (modificar):
  - Al encolar el correo, guarda la dirección y el estado en la fila.
  - `myapi_payment_receipt_mail_result()`: la función que recibe el resultado y lo guarda.
  - `myapi_payment_receipt_resend_mail($receipt_id, $to)`: encola de nuevo el correo.
- **`includes/myapi.payment_receipts_admin.inc`** (modificar): bloque "Correo" en el detalle, botón *Reenviar correo* y su formulario.
- **`myapi.module`** (modificar, solo rutas): `admin/content/payment-receipts/%/resend`, con `myapi_payments_admin_access()`.
- **Tests**: `PaymentReceiptIssueTest`, `PaymentReceiptsAdminPageTest`, `PaymentReceiptModelTest`, `ModuleContractTest` y un test nuevo de la cola de correo.
- **Docs**: `docs/payment-receipt-issue.md`, `docs/payment-receipts-list.md` y `docs/payment-receipt-model.md`.
- **`docs/produccion-checklist.md`** (modificar): `drush updb` de la 7057.

**Fuera de alcance:**

- Reenviar la notificación push.
- Historial de todos los envíos: solo se guarda el último.
- Saber si el correo fue entregado o abierto. "Enviado" significa que el servidor de correo lo aceptó.
- Cambiar los datos de facturación de un comprobante emitido.
- Columna de correo en el listado o en el CSV.
- Reenvío desde la app (queda en `specs/_shared/pendientes-punto-4.md`).
- Acceso del `administrador edificio`.

---

## Modelo de datos

Tres columnas nuevas en `myapi_payment_receipts`, que describen el **último** envío:

| Columna | Tipo | Contenido |
|---|---|---|
| `mail_to` | `varchar(254)`, nulo | Dirección a la que se envió o se intentó enviar |
| `mail_status` | `varchar(16)`, nulo | Uno de los cinco estados de abajo |
| `mail_time` | `int`, nulo | Unix timestamp del último cambio de estado |

| `mail_status` | Etiqueta | Cuándo |
|---|---|---|
| `queued` | En cola | El correo se encoló y todavía no tiene resultado |
| `sent` | Enviado | El servidor de correo lo aceptó |
| `failed` | No enviado | Falló los tres intentos de la cola de correo |
| `skipped` | Sin dirección válida | No había correo, o no era válido, y no se encoló |
| `cancelled` | Cancelado | El comprobante se anuló antes de que el correo saliera (SPEC 145) |
| nulo | Sin registro | Comprobantes anteriores a esta spec, o que aún no tienen PDF |

`myapi_update_7057()` crea las columnas con `db_add_field()` y no hace nada si ya existen. No rellena las filas antiguas: no hay de dónde sacar el dato.

### Resultado del envío en la cola de correo

- `myapi_mail_queue_enqueue()` acepta un cuarto parámetro opcional, `$result_callback`, que viaja en el ítem.
- Cuando el envío termina, el worker llama a esa función con el ítem y uno de `sent`, `failed` o `cancelled`. Un intento fallido que todavía se va a reintentar no la llama.
- Solo se llama a una función que existe y cuyo nombre empieza por `myapi_`. Una excepción dentro de ella se registra y no afecta a la cola.
- Los ítems sin ese parámetro, incluidos los que ya estén encolados al desplegar, se procesan como hasta ahora.
- El correo del comprobante añade `receipt_id` a sus `params`, para que la función sepa qué fila actualizar.

---

## Comportamiento

### Bloque "Correo"

En el detalle, debajo del bloque "PDF": destinatario, estado y fecha (`d/m/Y H:i`). Sin `mail_status`, una sola línea: "Sin registro de envío".

### Cuándo aparece *Reenviar correo*

Las tres condiciones a la vez: la fila es la versión más alta de su pago, su estado es `generated` y el archivo del PDF existe. En cualquier otro caso el botón no se muestra y la ruta `…/resend` responde 404.

### Qué hace *Reenviar correo*

1. Formulario con un campo "Correo", cargado con `mail_to` o, si es nulo, con el correo del `billing_snapshot`. El operador puede cambiarlo.
2. El correo es obligatorio y se valida con `valid_email_address()`.
3. Al enviar el formulario se encola el mismo correo de la SPEC 140: mismo texto, mismo PDF adjunto y mismo idioma del pagador.
4. La fila queda con el `mail_to` nuevo, `mail_status = queued` y `mail_time` actualizado.
5. Mensaje: "Correo en cola para *dirección*. Sale en un minuto." Vuelve al detalle.
6. Cada reenvío deja una entrada en el watchdog con el `uid` del operador, el id del comprobante y la dirección.

- Cambiar la dirección aquí vale solo para ese envío: el `billing_snapshot` y el PDF no cambian.
- La push no se reenvía.

---

## Plan de implementación

1. **Schema.** Columnas en `hook_schema()`, `myapi_update_7057()` y ajuste de `PaymentReceiptModelTest`. Verificar: `make updb`, `make test`.
2. **Resultado en la cola de correo.** Parámetro opcional y llamada desde el worker, con su test. Verificar: `make test`; los demás correos del módulo siguen saliendo.
3. **Estado del correo del comprobante.** Escribir `queued` o `skipped` al encolar, y `myapi_payment_receipt_mail_result()`. Tests en `PaymentReceiptIssueTest`. Verificar: `make test`, `make stan`.
4. **Detalle y reenvío.** Bloque "Correo", botón, formulario y ruta. Tests en `PaymentReceiptsAdminPageTest`. Verificar: `make cc`, `make queue`; en local, el reenvío llega a Mailpit.
5. **Documentación.** Los tres docs y el checklist. Si existe `manual_backoffice/guia/07_comprobantes.md` (SPEC 153), añadir el apartado "El residente no recibió el correo".

---

## Criterios de aceptación

Automáticos (`make test`, `make stan`):

- [x] Al generarse el PDF, la fila queda `queued` con la dirección; con una dirección vacía o inválida, `skipped`.
- [x] El worker de correo llama a la función con `sent`, `failed` (tras el tercer intento) y `cancelled`; no la llama en un intento que se va a reintentar.
- [x] Un ítem sin `result_callback`, o con una función inexistente o sin prefijo `myapi_`, se procesa sin error.
- [x] Una excepción en la función de resultado no pierde ni repite el correo.
- [x] El botón aparece solo en un `generated` vigente con archivo; no en `pending`, `failed`, `voided` ni `superseded`.
- [x] Un correo no válido en el formulario se rechaza y no encola nada.
- [x] El reenvío no modifica `billing_snapshot`.
- [x] `ModuleContractTest` y PHPStan pasan.

Manuales en local (`make up`):

- [x] Verificar un pago: tras `make queue`, el detalle muestra "Enviado" con la dirección y la fecha.
- [x] Reenviar a otra dirección: el correo llega a Mailpit con el PDF, y el detalle muestra la dirección nueva.
- [x] Anular un pago con el correo aún en cola: el detalle de esa versión muestra "Cancelado".
- [x] Un comprobante anterior a la 7057 muestra "Sin registro de envío" y se puede reenviar.
- [x] `…/resend` responde 403 al `administrador edificio` y 404 para un comprobante `voided`.
- [x] Sin `Warning`, `Notice` ni `Deprecated` en el watchdog.

---

## Decisiones

Todas son propuestas, pendientes de que el usuario las confirme.

1. **Sí: el operador puede cambiar la dirección del reenvío; no: solo a la dirección original.** El caso más común es "me equivoqué de correo". El operador ya puede descargar el PDF y mandarlo a mano; aquí queda registrado quién lo envió y a dónde.
2. **Sí: se guarda solo el último envío; no: un historial.** Responde a la pregunta del operador ("¿salió?") con tres columnas. El historial completo sigue en el watchdog.
3. **Sí: el reenvío pasa por la cola de correo; no: se envía en la petición.** Conserva los tres intentos y el mismo camino que el envío original.
4. **Sí: la cola avisa del resultado con una función opcional; no: la cola conoce los comprobantes.** La cola es transporte genérico y debe seguir siéndolo.
5. **Sí: un comprobante anulado no se reenvía.** Es la regla de la SPEC 145.
6. **Sí: los mismos roles que el listado (`administrator` y `backend`).**

---

## Riesgos

| Riesgo | Mitigación |
|---|---|
| El PDF lleva cédula, dirección y teléfono, y el operador puede enviarlo a cualquier dirección. | Solo `administrator` y `backend`, que ya pueden descargarlo. Cada reenvío queda en el watchdog con el operador y la dirección. |
| "Enviado" no garantiza que el correo llegó a la bandeja. | La etiqueta y el doc lo dicen. Es lo máximo que el servidor de correo informa. |
| Dos reenvíos seguidos: el estado refleja el último que terminó. | Aceptado: solo se guarda el último envío (decisión 2). |
| El nombre de una función viaja serializado en la tabla de la cola. | Solo se llama si existe y empieza por `myapi_`. |
