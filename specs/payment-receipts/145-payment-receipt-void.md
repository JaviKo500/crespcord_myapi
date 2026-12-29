# SPEC 145 — Anulación del comprobante de pago

> **Estado:** Implemented · **Depende de:** SPEC 23 (anular pago desde la app), SPEC 30 (aviso de pago anulado), SPEC 138 (tabla `myapi_payment_receipts` y estado `voided`), SPEC 139 (PDF del comprobante), SPEC 140 (emisión y cola), SPEC 143 (descarga y objeto `receipt`), SPEC 144 (datos de facturación del pago) · **Fecha:** 2026-12-03
>
> **Objetivo:** Cuando un pago pasa a "Anulado", anular su comprobante vigente y regenerar su PDF con la marca de agua "ANULADO"; el pagador lo sigue viendo en la app; si el pago vuelve a "Completado", emitir una versión nueva y válida.

**Por qué existe esta spec:** el estado `voided` existe desde la SPEC 138 y la app ya sabe qué hacer con él (SPEC 143), pero ningún código lo produce. Hoy un pago anulado conserva un comprobante `generated`, sin marca alguna, que el pagador puede seguir descargando como si fuera válido. Las SPEC 139 y 140 dejaron fuera la marca de agua y la anulación a propósito.

---

## Alcance

**Dentro:**

- **`includes/myapi.payment_receipt_void.inc`** (nuevo):
  - `myapi_payment_receipt_void($node)`: anula el comprobante vigente del pago y encola su PDF anulado.
- **`includes/myapi.payment_workflow.inc`** (modificar):
  - `myapi_payment_is_void_transition($node)`: cualquier actualización `* → Anulado`, sin mirar `myapi_skip_cancel_notification`.
  - `myapi_payment_is_recompletion($node)`: actualización `Anulado → Completado`.
- **`myapi.module`** (modificar): `myapi_node_update()` llama a la anulación y a la reemisión. Solo enruta.
- **`includes/myapi.payment_receipt_issue.inc`** (modificar):
  - `myapi_payment_receipt_issue()` emite una versión nueva cuando el comprobante vigente está `voided`.
  - El worker de la cola procesa también las filas `voided` sin PDF, y ya no puede pisar un `voided` con `generated` ni con `failed`.
- **`includes/myapi.payment_receipt_pdf.inc`** (modificar): marca de agua "ANULADO" cuando el estado de la fila es `voided`.
- **`includes/myapi.payment_receipt_access.inc`** (modificar): el objeto `receipt` gana el estado `voided`.
- **`resources/payment_receipt.resource.inc`** (modificar): la descarga sirve el PDF anulado.
- **`myapi.info`**: `files[]` del include nuevo.
- **Tests**: `tests/unit/PaymentReceiptVoidTest.php` (nuevo) y ajustes de `PaymentReceiptIssueTest`, `PaymentReceiptPdfTest`, `PaymentReceiptDownloadTest`, `PaymentWorkflowTest` y `ModuleContractTest`.
- **Docs**: `docs/payment-receipt-model.md`, `docs/payment-receipt-pdf.md`, `docs/payment-receipt-issue.md`, `docs/payment-receipt-download.md`, `docs/payment.md` y `docs/payment-workflow.md`.
- **`specs/_shared/pendientes-punto-4.md`**: retirar la anulación y la regeneración por re-completado.

**Fuera de alcance (otras specs):**

- **Reversión de saldos al anular un pago "Completado".** Hoy la anulación no devuelve el importe a `field_saldo_actual` ni lo resta de `field_saldo_caja`. Ver "Preguntas abiertas".
- Cambios de schema: no hay tablas, columnas ni updates nuevos.
- Enviar por correo o por push el PDF anulado.
- Fecha u operador de la anulación en el PDF o en la fila.
- Anular un comprobante sin anular el pago, y botón de anulación en el back office.
- Regenerar un comprobante por otros motivos (cambio de datos de facturación, corrección del pago).
- Editar el bloque de facturación del pago (SPEC 144) mientras su comprobante está `voided`: sigue bloqueado como con cualquier fila.
- URL pública de verificación del código de seguridad.
- Borrado del pago (`hook_node_delete`). **Hecho después (2026-12-29):** borrar el pago anula su comprobante; ver `docs/payment-receipt-model.md`.

---

## Comportamiento

### Anulación

Se dispara en `myapi_node_update()` con cualquier actualización de un `pagos` cuyo `field_estado_pago` entrante es "Anulado" y cuyo valor anterior no lo era.

- Es independiente de `myapi_skip_cancel_notification`. Ese flag sigue decidiendo solo el aviso de "Pago anulado" (SPEC 30).
- `PUT /api/v1/payments/%/cancel` solo anula pagos "Pendiente de verificar", que no tienen comprobante: para ellos la anulación no hace nada.

`myapi_payment_receipt_void($node)`, dentro de la transacción del `node_save()`:

| Comprobante vigente | Efecto |
|---|---|
| Sin fila | Nada |
| `pending`, `failed` o `generated` | `status = voided`, `pdf_fid = NULL`, y se encola `['receipt_id' => id, 'attempts' => 0]` |
| `voided` o `superseded` | Nada |

- El número no se devuelve al contador ni se reutiliza para otro pago.
- `pdf_fid = NULL` marca "el PDF anulado todavía no existe". Mientras dura, nadie descarga el PDF original: ni la app ni el back office.
- El archivo original no se borra: el worker lo sobrescribe en el mismo URI.
- Nunca lanza: un fallo se registra en el watchdog y el pago queda anulado igualmente.

### Worker de la cola

`myapi_payment_receipt_queue_worker()` procesa una fila en dos casos:

| Estado al empezar | Tras guardar el PDF | Correo y push |
|---|---|---|
| `pending` o `failed` | `pdf_fid` y `status = generated` | Sí, como hoy |
| `voided` con `pdf_fid` nulo | Solo `pdf_fid` | No |
| Cualquier otro | No se procesa | — |

- El `UPDATE` final lleva como condición el estado con el que empezó. Si no afecta a ninguna fila (el pago se anuló o se regeneró durante el render), el worker no envía nada y vuelve a encolar el comprobante para reconstruir el archivo según su estado actual.
- `myapi_payment_receipt_issue_fail()` solo pasa a `failed` una fila `pending` o `failed`. Una fila `voided` conserva su estado; el reintento y el límite de `MYAPI_PAYMENT_RECEIPT_MAX_ATTEMPTS` son los mismos.
- Agotados los intentos, la fila queda `voided` sin PDF y con un error en el watchdog.
- `myapi_payment_receipt_issue_store_pdf()` no añade un segundo `file_usage` cuando reutiliza un archivo que ya lo tiene.

### Marca de agua

`myapi_payment_receipt_pdf_data()` añade `receipt.status`. `myapi_payment_receipt_pdf_build()`, cuando vale `voided`:

- Dibuja "ANULADO" centrado en la página, en diagonal (45°), en rojo y con transparencia, por encima del contenido.
- El resto del documento no cambia: mismo número, versión, código de seguridad, QR y código de barras.
- Usa solo TCPDF (`StartTransform`, `Rotate`, `setAlpha`). No hay dependencias nuevas.

El PDF anulado se vuelve a renderizar entero. Los datos del pagador salen del `billing_snapshot`; los del condominio y los del pago se leen en ese momento (SPEC 138).

### Re-completado

`myapi_payment_receipt_issue()` decide por el comprobante vigente:

| Comprobante vigente | Efecto |
|---|---|
| Sin fila | Versión 1 con número nuevo, como hoy |
| `voided` | Fila nueva: mismo `condominium_nid` y `number`, `version + 1`, `status = pending` |
| Cualquier otro | Nada, como hoy |

La fila nueva:

- Resuelve de nuevo el pagador y toma un `billing_snapshot` nuevo, con las reglas de las SPEC 140 y 144.
- Tiene su propio `security_code` y su propio archivo (`…-v2.pdf`).
- Sigue el flujo normal: cola, `generated`, correo y push al pagador. El PDF imprime "Versión N" (SPEC 139).
- La fila `voided` anterior no cambia de estado y conserva su PDF con marca de agua para el back office.

Caminos que llegan a "Completado" desde un pago anulado:

| Camino | Quién llama a la emisión |
|---|---|
| `Anulado → Completado` directo en el formulario | `myapi_node_update()`, con `myapi_payment_is_recompletion()`, y solo si el comprobante vigente está `voided` |
| `Anulado → Pendiente de verificar → Nuevo` | `myapi_payment_apply_verification()`, como hoy |

- Un pago anulado sin comprobante que salta directo a "Completado" no emite nada: no pasó por la verificación.
- Un comprobante regenerado se puede anular otra vez; se anula siempre la fila vigente.

### Objeto `receipt` y descarga

| Fila vigente | `receipt.status` | `download_url` | `GET …/receipt` |
|---|---|---|---|
| sin fila | `receipt: null` | — | 404 `receipt_not_found` |
| `pending` / `failed` | `pending` | `null` | 409 `receipt_not_ready` |
| `generated` | `available` | URL | 200 con el PDF |
| `voided` con `pdf_fid` | `voided` | URL | 200 con el PDF anulado |
| `voided` sin `pdf_fid` | `voided` | `null` | 409 `receipt_not_ready` |

- Solo el pagador (`payer_uid`), como en la SPEC 143.
- `superseded` como fila vigente sigue siendo dato inconsistente: `receipt: null` y 404.
- No hay claves i18n nuevas.
- El acceso del back office por `system/files/…` no cambia.

---

## Plan de implementación

1. **Marca de agua.**
   - `receipt.status` en `myapi_payment_receipt_pdf_data()` y dibujo en `myapi_payment_receipt_pdf_build()`.
   - Tests: un `voided` contiene el texto "ANULADO"; un `generated` no.
   - Verificar: `make test`, `make stan`; abrir un PDF de prueba.
2. **Worker.**
   - Aceptar `voided` sin PDF, `UPDATE` condicionado, re-encolado, `issue_fail` condicionado y `file_usage` sin duplicar.
   - Tests en `PaymentReceiptIssueTest`.
3. **Anulación.**
   - `includes/myapi.payment_receipt_void.inc`, `myapi_payment_is_void_transition()`, `myapi_node_update()` y `myapi.info`.
   - Crear `PaymentReceiptVoidTest`; ajustar `PaymentWorkflowTest` y `ModuleContractTest`.
   - Verificar: `make cc`, `make test`; en local, anular un pago completado y `make queue`.
4. **Re-completado.**
   - Rama `voided` en `myapi_payment_receipt_issue()`, `myapi_payment_is_recompletion()` y su llamada.
   - Tests: versión 2 con el mismo número, código distinto, snapshot nuevo, fila anterior intacta.
5. **App.**
   - Estado `voided` en `myapi_payment_receipt_for_payer()` / `myapi_payment_receipt_build_item()` y en la descarga.
   - Ajustar `PaymentReceiptDownloadTest`: los casos `voided` dejan de ser `null` y 404.
6. **Documentación** y `pendientes-punto-4.md`.

---

## Criterios de aceptación

Automáticos (`make test`, `make stan`):

- [x] `PaymentReceiptVoidTest`: anular un pago con comprobante `generated`, `pending` o `failed` deja la fila `voided`, con `pdf_fid` nulo y un elemento en la cola.
- [x] `PaymentReceiptVoidTest`: un pago sin comprobante, o con el vigente ya `voided`, no escribe nada ni encola.
- [x] `PaymentReceiptVoidTest`: la anulación ocurre también con `myapi_skip_cancel_notification`, y el aviso de "Pago anulado" sigue respetando el flag.
- [x] `PaymentReceiptVoidTest`: un error de base de datos no lanza y queda en el watchdog.
- [x] `PaymentReceiptIssueTest`: el worker, con una fila `voided` sin PDF, guarda el archivo en el mismo URI, rellena `pdf_fid`, deja el estado `voided` y no encola correo ni push.
- [x] `PaymentReceiptIssueTest`: el worker ignora una fila `voided` con PDF.
- [x] `PaymentReceiptIssueTest`: si la fila pasa a `voided` durante el render, el worker no la deja `generated`, no envía correo y la vuelve a encolar.
- [x] `PaymentReceiptIssueTest`: un render fallido de una fila `voided` no la pasa a `failed` y la aparca para reintento.
- [x] `PaymentReceiptIssueTest`: con el vigente `voided`, la emisión inserta `version + 1` con el mismo `number` y `condominium_nid`, otro `security_code`, estado `pending`, y no mueve el contador.
- [x] `PaymentReceiptIssueTest`: con el vigente `pending`, `failed` o `generated`, la emisión sigue sin hacer nada.
- [x] `PaymentWorkflowTest`: `Anulado → Completado` emite solo si el vigente está `voided`.
- [x] `PaymentReceiptPdfTest`: el PDF de una fila `voided` lleva "ANULADO"; el de una `generated` no.
- [x] `PaymentReceiptDownloadTest`: para el pagador, `voided` con PDF da `status: "voided"` y `download_url`; sin PDF, `download_url: null`.
- [x] `PaymentReceiptDownloadTest`: la descarga de un `voided` con PDF responde 200; sin PDF, 409 `receipt_not_ready`; para quien no es el pagador, 404.
- [x] `ModuleContractTest` pasa con el include nuevo. PHPStan sin errores nuevos.

Manuales en local (`make up`):

- [x] Anular desde el back office un pago completado y ejecutar `make queue`: el PDF muestra "ANULADO", Mailpit no recibe ningún correo con PDF y el detalle del pago devuelve `receipt.status = "voided"`.
- [x] Antes de `make queue`, la descarga responde 409 y `system/files/…` no sirve el PDF original.
- [x] Devolver ese pago a "Completado" y ejecutar `make queue`: el detalle devuelve `available`, el PDF es la versión 2 con el mismo número y sin marca, y llega el correo.
- [x] El back office sigue abriendo el `…-v1.pdf` anulado.
- [x] `PUT /api/v1/payments/%/cancel` sobre un pago pendiente responde como antes.
- [x] Sin `Warning`, `Notice` ni `Deprecated` en el watchdog.

---

## Decisiones

1. **Sí: el pagador ve el PDF anulado en la app; no: `receipt: null` y 404.** Decisión del usuario. Sustituye la decisión 13 de la SPEC 143.
2. **Sí: el PDF anulado no se envía por correo ni por push.** Decisión del usuario. El aviso de "Pago anulado" (SPEC 30) no cambia.
3. **Sí: si el pago vuelve a "Completado" se genera de nuevo el PDF.** Decisión del usuario.
4. **Sí: la regeneración es una versión nueva con el mismo número; no: "des-anular" la fila ni tomar un número nuevo.** Es el modelo de versiones de la SPEC 138: el PDF anulado que ya circuló sigue identificado por su código, y la numeración del condominio no deja huecos ni duplica pagos.
5. **Sí: la versión anterior queda `voided`, no `superseded`.** Fue anulada, y eso es lo que el back office debe ver.
6. **Sí: la versión regenerada se envía por correo y push como una emisión normal.** Es un comprobante válido nuevo. Pendiente de confirmar.
7. **Sí: se re-renderiza el PDF con TCPDF; no: estampar el original con FPDI.** Sin dependencias nuevas.
8. **Sí: el PDF anulado sobrescribe el original en el mismo URI.** En el servidor no queda copia sin marca.
9. **Sí: `pdf_fid = NULL` hasta que exista el PDF anulado; no: una columna nueva.** Evita servir el original como si fuera el anulado, sin tocar el schema.
10. **Sí: todo comprobante anulado obtiene PDF, también el que estaba `pending` o `failed`.** Una sola regla para el worker y para la app.
11. **Sí: solo "ANULADO", sin fecha.** No hay dónde guardar la fecha de anulación sin una columna nueva.
12. **Sí: la anulación no depende de `myapi_skip_cancel_notification`.** El flag habla del aviso, no del comprobante.
13. **Sí: el salto directo `Anulado → Completado` reemite solo si había un comprobante `voided`.** Un pago que nunca se verificó no debe obtener comprobante por esa vía.
14. **Sí: include nuevo para anular; la reemisión vive en el include de emisión.** Reemitir es emitir con otra versión.

---

## Riesgos

| Riesgo | Mitigación |
|---|---|
| Una versión antigua de la app no conoce `receipt.status = "voided"` y falla al parsearlo. | Confirmar con el equipo de Flutter antes de desplegar; desplegar la app primero si su modelo es un enum estricto. |
| El pagador conserva en su correo el PDF original sin marca. | Riesgo aceptado (decisión 2). El back office y la app muestran el anulado. |
| El pago se anula mientras el worker genera el PDF normal y el archivo queda sin marca. | `UPDATE` condicionado y re-encolado; test específico. |
| El render del PDF anulado falla siempre y el pagador ve `voided` sin descarga. | Mismos reintentos que la emisión; error en el watchdog. |
| Re-completar por `Pendiente de verificar → Nuevo` descuenta el importe por segunda vez, porque la anulación no revirtió los saldos. | Fuera de alcance; ver "Preguntas abiertas". Documentarlo en `docs/payment-workflow.md`. |
| El PDF anulado muestra datos del condominio o del pago distintos de los de la emisión. | Comportamiento ya documentado en la SPEC 138 para cualquier regeneración. |

---

## Preguntas abiertas

1. **Saldos.** Anular un pago "Completado" no revierte `field_saldo_actual` ni `field_saldo_caja` en este módulo. ¿Se revierte en una spec aparte, o lo hace hoy el operador a mano? **Resuelta (2026-12-29):** los revierte la Rule de Drupal `rules_anular_pago`, activa en la base de datos. Lo que dice esta spec sobre un segundo descuento al re-completar no se cumple.
2. **Correo de la versión regenerada** (decisión 6): ¿se envía?
