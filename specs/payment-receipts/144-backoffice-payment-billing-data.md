# SPEC 144 — Datos de facturación en el formulario de pago del back office

> **Estado:** Implemented · **Depende de:** SPEC 22 (verificación del pago), SPEC 27 (aviso "Pago aprobado"), SPEC 49 (administrador de edificio), SPEC 129 (`field_canal`), SPEC 138 (tablas del comprobante), SPEC 140 (emisión del comprobante), SPEC 142 (datos de facturación por vivienda y sus reglas de validación) · **Fecha:** 2026-12-02
>
> **Objetivo:** Que el operador que registra o verifica un pago en el back office pueda escribir, en el mismo formulario y antes de guardar, los datos de facturación que llevará el comprobante de ese pago, y que el usuario dueño de ese correo, si existe, reciba los avisos del pago en la app.

**Por qué existe esta spec:** los datos de facturación solo se pueden crear desde la app (SPEC 142). Hay residentes, sobre todo personas mayores, que no usan la app y pagan en la administración: su pago lo teclea un operador en `node/add/pagos`, y el comprobante sale con los datos del perfil de quien resulte "pagador" (SPEC 140), sin dirección y a veces a nombre de otra persona. Esta spec da al operador una forma de fijar esos datos pago a pago, sin exigir que el residente tenga cuenta.

---

## Alcance

**Dentro:**

- **Tabla nueva `myapi_payment_billing_data`**: una fila por pago con los seis datos de facturación que escribió el operador. `hook_schema()` y `myapi_update_7055()`.
- **`includes/myapi.payment_billing.inc`** (nuevo):
  - Bloque "Datos de facturación" del formulario de `pagos` (alta y edición).
  - Validación del bloque.
  - Lectura, guardado y borrado de la fila del pago.
  - Precarga desde el último comprobante de la vivienda.
- **`includes/myapi.request.inc`** (modificar): recibe `myapi_billing_data_validators()` y `myapi_billing_data_validate_email()`, que hoy viven en `resources/billing_data.resource.inc`, con los nombres `myapi_billing_validators()` y `myapi_validate_billing_email()`. El recurso y el formulario usan las mismas reglas (regla 5 de `CLAUDE.md`). El endpoint no cambia de comportamiento.
- **`includes/myapi.payment_receipt.inc`** (modificar): `myapi_payment_receipt_billing_snapshot()` acepta el nid del pago y da prioridad a la fila de `myapi_payment_billing_data`.
- **`includes/myapi.payment_receipt_issue.inc`** (modificar): `myapi_payment_receipt_issue()` pasa el nid del pago al snapshot.
- **`includes/myapi.payment_workflow.inc`** (modificar): `myapi_payment_notify_recipients()` devuelve al usuario dueño del correo de facturación del pago cuando existe. Ver "Usuario dueño del correo".
- **`myapi.module`** (modificar, solo pegamento):
  - `myapi_form_pagos_node_form_alter()` llama al delegado del bloque.
  - `myapi_node_validate()` gana el caso `pagos`.
  - `myapi_node_presave()` y `myapi_node_insert()` guardan la fila **antes** de cualquier emisión del comprobante.
  - `myapi_node_delete()` gana la rama `pagos`, que borra la fila.
  - Ninguna ruta nueva: la precarga es un botón `#ajax` de Form API, servido por `system/ajax` (decisión 18).
- **`myapi.info`**: `files[]` del include nuevo.
- **`scripts/local/sanitize.sql`** (modificar): vacía `myapi_payment_billing_data` al traer la base de producción.
- **Tests**: `tests/unit/PaymentBillingFormTest.php` (nuevo) y ajustes de `PaymentReceiptIssueTest`, `BillingDataEndpointTest` y `ModuleContractTest`.
- **Docs**: `docs/payment-billing-form.md` (nuevo), y actualización de `docs/payment-workflow.md`, `docs/payment-receipt-issue.md`, `docs/payment-receipt-model.md` y `docs/billing_data.md`.

**Fuera de alcance (otras specs):**

- **A quién se notifica cuando el correo de facturación no es de ningún usuario, o el bloque va vacío.** En ese caso `myapi_payment_notify_recipients()` sigue como hoy: solo cambia al ocupante cuando el autor es `administrator`; con un operador `backend` o un administrador de edificio, el aviso, el push y `payer_uid` son del operador. Ver "Riesgos".
- Crear o editar, desde el back office, las filas personales de `myapi_receipt_billing_data` de un residente (opción B del análisis).
- Elegir el pagador en el formulario (opción C).
- Datos de facturación por defecto en la vivienda (opción D).
- Casilla "guardar estos datos para el residente".
- Exponer estos datos en la API o en la app.
- Aceptar datos de facturación en `POST /api/v1/payments` o en `POST /api/v1/bot/payments`.
- Cambiar los datos de un comprobante ya emitido, y regenerarlo.
- Validar el dígito verificador de la cédula o el RUC.
- Columna o filtro de datos de facturación en el listado de pagos del back office.

---

## Modelo de datos

### Tabla `myapi_payment_billing_data`

| Columna | Tipo | Nulo | Notas |
|---|---|---|---|
| `payment_nid` | int unsigned | no | Clave primaria. Nid del nodo `pagos` |
| `first_name` | varchar(128) | no | |
| `last_name` | varchar(128) | no | |
| `document_number` | varchar(13) | no | Cédula (10) o RUC (13) |
| `email` | varchar(254) | no | A dónde se envía el PDF |
| `address` | varchar(255) | no | |
| `phone` | varchar(20) | no | |
| `uid` | int unsigned | no | Operador que guardó la fila por última vez |
| `created` | int | no | |
| `changed` | int | no | |

- Los tamaños son los de `myapi_receipt_billing_data` (SPEC 138).
- La fila pertenece al pago, no a un usuario ni a una vivienda. No tiene estado `active`.
- Un pago sin fila se comporta exactamente como hoy.

### Prioridad del snapshot del comprobante

`myapi_payment_receipt_billing_snapshot($uid, $unit_nid, $payment_nid = NULL)`:

| Orden | Origen | `billing_data_id` en el comprobante |
|---|---|---|
| 1 | Fila de `myapi_payment_billing_data` del pago | `NULL` |
| 2 | Fila `active` del pagador para la vivienda (SPEC 142) | id de la fila |
| 3 | Perfil del pagador (SPEC 140) | `NULL` |

- Sin `$payment_nid`, la función se comporta como hoy: `scripts/local/receipt-pdf-preview.sh` no cambia.
- El snapshot conserva sus seis claves. No se añade ninguna que diga de dónde salieron los datos.
- El correo del comprobante ya va a la dirección `email` del snapshot (SPEC 140): con la fila del pago, llega a la dirección que escribió el operador.
- `payer_uid`, el idioma del correo y los destinatarios del push solo cambian cuando el correo es de un usuario: ver la sección siguiente.

### Usuario dueño del correo

Cuando el pago tiene fila en `myapi_payment_billing_data`, se busca al usuario dueño de su `email`:

- La cuenta cuyo `users.mail` coincide con el correo, sin distinguir mayúsculas.
- Tiene que estar activa (`status = 1`).
- Tiene que ser propietario u ocupante de la vivienda del pago.
- Si no hay ninguna, o hay más de una que cumpla las tres condiciones, no hay usuario dueño. Una cuenta de fuera de la vivienda con el mismo correo no cuenta (decisión 19).

Con usuario dueño, `myapi_payment_notify_recipients()` devuelve **solo** ese uid, sea cual sea el rol del autor. Como esa función es la única que decide destinatarios, el efecto es:

| Qué | Con usuario dueño | Sin usuario dueño |
|---|---|---|
| Aviso y push "Pago aprobado" | Ese usuario | Como hoy |
| Aviso y push "Comprobante generado" | Ese usuario | Como hoy |
| Aviso y push "Pago anulado" | Ese usuario | Como hoy |
| `payer_uid` del comprobante | Ese usuario: puede verlo y bajarlo desde la app (SPEC 143) | Como hoy |
| Correo con el PDF | A la dirección del bloque, en el idioma de ese usuario | A la dirección del bloque, en el idioma del pagador de hoy |

- El operador no recibe ningún aviso de ese pago.
- La búsqueda se hace cada vez que se resuelven los destinatarios y no se guarda. Lo único que queda fijo es el `payer_uid` del comprobante, como en la SPEC 140.
- El formulario no dice al operador si el correo es de un usuario.

### Bloque "Datos de facturación" del formulario

- Un `fieldset` con seis campos de texto, bajo la clave `myapi_billing` del formulario (`#tree`). No son campos de Field API.
- Aparece en `node/add/pagos` y en `node/%/edit` de un pago, para todo el que puede usar ese formulario.
- **Es opcional.** Con los seis campos vacíos no se guarda nada.
- **Todo o nada.** Si alguno tiene valor, los seis son obligatorios y se validan con las reglas de la SPEC 142, cada error en su campo.
- Los valores se guardan recortados (`trim`).

| Situación al abrir el formulario | Bloque |
|---|---|
| Pago nuevo | Vacío y editable |
| Pago existente sin comprobante | Con los valores de su fila, o vacío; editable |
| Pago existente con comprobante, en cualquier estado | Con los datos del snapshot del comprobante vigente; deshabilitado, con una nota |

- Un comprobante emitido no cambia (SPEC 142): por eso el bloque se bloquea cuando el pago ya tiene fila en `myapi_payment_receipts`.
- En un pago con comprobante, un envío con valores en el bloque se ignora: la fila no se toca.

### Cuándo se escribe la fila

| Envío | Efecto |
|---|---|
| Formulario con los seis valores | `db_merge()` por `payment_nid` |
| Formulario con el bloque vacío y una fila previa | Se borra la fila |
| `node_save()` sin la propiedad `myapi_billing` (API, bot, drush, el re-guardado de la Rule) | Nada: la fila no se crea ni se borra |
| Borrado del pago | Se borra la fila |

Orden respecto a la emisión del comprobante, que es lo que hace que los datos lleguen al PDF:

| Camino | Dónde se emite | Dónde se guarda la fila |
|---|---|---|
| Edición "Pendiente de verificar" → "Nuevo" | `myapi_node_presave()` | Al principio de la rama `pagos` de `myapi_node_presave()`, cuando el nodo ya tiene nid |
| Alta en "Completado" | `myapi_node_insert()` | Primera línea de la rama `pagos` de `myapi_node_insert()` |
| Alta en "Nuevo", completado por la Rule | `myapi_node_update()` del segundo guardado | La misma primera línea de `myapi_node_insert()`, antes de que la Rule vuelva a guardar |
| Alta en "Pendiente de verificar" | No se emite | `myapi_node_insert()`; se usa cuando el pago se verifique |

### Precarga

- Botón "Usar los datos del último comprobante de esta vivienda", dentro del bloque, con `#ajax`.
- Lee la vivienda elegida en `field_vivienda` y rellena los seis campos con el `billing_snapshot` del comprobante más reciente (`created` mayor, estado distinto de `voided`) de un pago de esa vivienda.
- Sin vivienda elegida o sin comprobantes, deja el bloque como está y muestra un mensaje.
- No guarda nada: el operador revisa y guarda el pago.
- Un `administrador edificio` solo obtiene datos de viviendas de sus condominios (SPEC 49); para cualquier otra, la respuesta es la de "sin comprobantes".
- El botón no aparece cuando el bloque está deshabilitado.

### Funciones de `includes/myapi.payment_billing.inc`

- `myapi_payment_billing_form_alter(array &$form, array &$form_state)`: construye el bloque.
- `myapi_payment_billing_validate($node, $form, &$form_state)`: todo o nada y reglas por campo.
- `myapi_payment_billing_load($payment_nid)`: la fila como array de seis claves, o `NULL`.
- `myapi_payment_billing_save_from_node($node)`: escribe o borra según la tabla anterior.
- `myapi_payment_billing_delete($payment_nid)`.
- `myapi_payment_billing_owner_uid($payment_nid, $unit_nid)`: el uid del usuario dueño del correo, o `NULL`.
- `myapi_payment_billing_last_snapshot($unit_nid, $account)`: los seis valores de la precarga, o `NULL`.
- `myapi_payment_billing_prefill_ajax($form, $form_state)`: callback del botón.

---

## Plan de implementación

1. **Reglas de validación compartidas.**
   - Mover el mapa de validadores y el del correo a `includes/myapi.request.inc`; `resources/billing_data.resource.inc` los usa desde ahí.
   - Verificar: `make test` con `BillingDataEndpointTest` sin cambios en sus aserciones; `make stan`.
2. **Tabla y funciones de datos.**
   - `hook_schema()` y `myapi_update_7055()`.
   - `myapi_payment_billing_load()`, `_save_from_node()` y `_delete()` en el include nuevo; alta en `myapi.info` y `ModuleContractTest`.
   - Tests: guardar, reemplazar, borrar con bloque vacío, no tocar sin la propiedad, no tocar con comprobante.
   - Verificar: `make updb`, `make test`, `make stan`.
3. **Snapshot con prioridad del pago.**
   - Tercer parámetro de `myapi_payment_receipt_billing_snapshot()` y llamada desde `myapi_payment_receipt_issue()`.
   - Tests en `PaymentReceiptIssueTest`: la fila del pago gana a la fila `active` y al perfil; sin fila, el resultado es el de hoy; `billing_data_id` es `NULL` con la fila del pago; el correo se encola a la dirección de la fila.
   - Verificar: `make test`.
4. **Usuario dueño del correo.**
   - `myapi_payment_billing_owner_uid()` y su uso al principio de `myapi_payment_notify_recipients()`.
   - Tests: coincidencia con mayúsculas distintas, cuenta bloqueada, usuario sin relación con la vivienda, dos cuentas con el mismo correo, pago sin fila, autor `administrator` con ocupantes.
   - Verificar: `make test`; `PaymentWorkflowTest` pasa sin cambios para los pagos sin fila.
5. **Bloque y validación del formulario.**
   - `myapi_payment_billing_form_alter()` y el caso `pagos` de `myapi_node_validate()`.
   - Tests: los tres estados del bloque, bloque vacío válido, bloque a medias con error en cada campo vacío, cada regla por campo.
   - Verificar: `make cc`, `make test`; en local, el bloque aparece en `node/add/pagos`.
6. **Guardado en los hooks.**
   - Llamadas en `myapi_node_presave()`, `myapi_node_insert()` y `myapi_node_delete()`.
   - Tests: en cada uno de los cuatro caminos de la tabla, la fila existe antes de la llamada a `myapi_payment_receipt_issue()`.
   - Verificar en local los tres caminos que emiten: el PDF de Mailpit lleva los datos del bloque. Comprobar en especial el alta en "Nuevo" con la Rule activa.
7. **Precarga.**
   - Botón, callback y `myapi_payment_billing_last_snapshot()` con el filtro de condominios.
   - Tests: vivienda con varios comprobantes, sin comprobantes, comprobante `voided`, administrador de edificio dentro y fuera de su condominio.
   - Verificar: `make test`; en local, el botón rellena el bloque sin recargar.
8. **Entorno local y documentación.**
   - `scripts/local/sanitize.sql` vacía la tabla nueva.
   - Escribir `docs/payment-billing-form.md` y actualizar los cuatro documentos del alcance.
   - Verificar: `make test`, `make stan`.

---

## Criterios de aceptación

Automáticos (`make test`, `make stan`):

- [x] `BillingDataEndpointTest` pasa sin cambiar ninguna aserción.
- [x] `PaymentBillingFormTest`: el bloque existe en el formulario de alta, vacío y editable.
- [x] `PaymentBillingFormTest`: en un pago sin comprobante el bloque muestra los valores de su fila.
- [x] `PaymentBillingFormTest`: en un pago con comprobante el bloque muestra el snapshot, está deshabilitado y no tiene botón de precarga.
- [x] `PaymentBillingFormTest`: el bloque vacío no produce errores ni fila.
- [x] `PaymentBillingFormTest`: con un solo campo relleno, cada uno de los otros cinco recibe su error.
- [x] `PaymentBillingFormTest`: una cédula de 9 dígitos, un correo inválido, un teléfono con letras y un nombre con emoji producen error en su campo.
- [x] `PaymentBillingFormTest`: guardar con los seis valores crea la fila con los valores recortados y el uid del operador.
- [x] `PaymentBillingFormTest`: guardar con el bloque vacío borra la fila previa.
- [x] `PaymentBillingFormTest`: un `node_save()` sin la propiedad `myapi_billing` no crea ni borra la fila.
- [x] `PaymentBillingFormTest`: con comprobante emitido, un envío con valores distintos no cambia la fila ni el snapshot.
- [x] `PaymentBillingFormTest`: borrar el pago borra la fila.
- [x] `PaymentReceiptIssueTest`: con fila del pago, el snapshot son sus seis valores y `billing_data_id` es `NULL`, aunque el pagador tenga una fila `active`.
- [x] `PaymentReceiptIssueTest`: sin fila del pago, el snapshot es idéntico al de antes de esta spec.
- [x] `PaymentReceiptIssueTest`: el correo del comprobante se encola a la dirección de la fila del pago.
- [x] `PaymentReceiptIssueTest`: en la verificación, en el alta en "Completado" y en la finalización por la Rule, el comprobante lleva los datos del bloque.
- [x] `PaymentWorkflowTest`: con fila del pago y una cuenta activa de la vivienda con ese correo, `myapi_payment_notify_recipients()` devuelve solo ese uid, con autor `backend` y con autor `administrator`.
- [x] `PaymentWorkflowTest`: la coincidencia del correo no distingue mayúsculas.
- [x] `PaymentWorkflowTest`: una cuenta bloqueada, una sin relación con la vivienda y dos cuentas con el mismo correo no cuentan: el resultado es el de antes de esta spec.
- [x] `PaymentWorkflowTest`: sin fila del pago, el resultado es el de antes de esta spec.
- [x] `PaymentReceiptIssueTest`: con usuario dueño, `payer_uid` es su uid y los avisos "Pago aprobado" y "Comprobante generado" van solo a él.
- [x] `PaymentBillingFormTest`: la precarga devuelve el snapshot del comprobante más reciente no `voided` de la vivienda, y `NULL` sin comprobantes.
- [x] `PaymentBillingFormTest`: para un `administrador edificio`, la precarga devuelve `NULL` con una vivienda de otro condominio.
- [x] `ModuleContractTest` pasa con el include nuevo.
- [x] PHPStan sin errores nuevos.

Manuales en local (`make up`):

- [x] Alta en "Nuevo" con el bloque relleno: tras `make queue`, el PDF de Mailpit lleva esos seis datos y el correo va a la dirección escrita.
- [x] Alta en "Completado" con el bloque relleno: mismo resultado. _(2026-12-02: el formulario de alta solo ofrece "Nuevo" y "Pendiente de verificar", también al `administrator`, así que no se puede hacer desde el back office. Comprobado con un `node_save()` por drush: el PDF y el correo llevan los datos del bloque.)_
- [x] Pago de la app en "Pendiente de verificar": el operador rellena el bloque y lo pasa a "Nuevo" en el mismo guardado; el PDF lleva los datos del bloque. _(2026-12-02: comprobado con un pago creado en "Pendiente de verificar" desde el back office, no desde la app.)_
- [x] Alta por un operador `backend` con el correo de un ocupante de la vivienda: ese ocupante recibe "Pago aprobado" y "Comprobante generado" en su bandeja, el detalle del pago en la app le muestra `receipt` y la descarga le funciona; el operador no recibe nada.
- [x] La misma alta con un correo que no es de ningún usuario: el correo con el PDF llega a esa dirección y los avisos van a quien iban antes.
- [x] Alta sin rellenar el bloque: el comprobante sale igual que antes de esta spec.
- [x] Segundo pago de la misma vivienda: el botón de precarga rellena los seis campos con los del comprobante anterior. _(2026-12-02: comprobada la respuesta de `system/ajax`, que devuelve los seis valores; falta verlo en el navegador.)_
- [x] Al editar un pago con comprobante, el bloque está deshabilitado y muestra los datos del comprobante.
- [x] Un envío con el bloque a medias vuelve al formulario con los errores y no guarda el pago.
- [x] Ninguna de estas pruebas deja `Warning`, `Notice` ni `Deprecated` en el watchdog.
- [x] Tras `make pull-db`, `myapi_payment_billing_data` está vacía.

---

## Decisiones

1. **Sí: los datos se guardan por pago; no: por usuario ni por vivienda.** Decisión del usuario (opción A). Funciona aunque el residente no tenga cuenta y no cambia que los datos de la SPEC 142 son personales.
2. **Sí: tabla propia; no: seis campos de Field API en `pagos`.** Los campos de Field API saldrían en todos los `node_load()`, en Views y en el formulario sin control de bloqueo, y habría que crearlos por update igualmente.
3. **Sí: la fila del pago gana a la fila `active` del pagador.** Es lo que el operador escribió para ese pago concreto, a la vista del residente.
4. **Sí: `billing_data_id` queda `NULL` con datos del pago.** Esa columna apunta a `myapi_receipt_billing_data`. El snapshot ya guarda los valores.
5. **Sí: bloque opcional y todo o nada, con las reglas de la SPEC 142.** Un comprobante con datos a medias es peor que uno con los del perfil. **Pendiente de confirmar:** si la dirección o el correo deben poder quedar vacíos para residentes que no tienen.
6. **Sí: el bloque también aparece al editar; no: solo en el alta.** Cubre el pago que llega por la app o el bot y se verifica con el residente delante.
7. **Sí: el bloque se bloquea cuando el pago tiene comprobante.** Los comprobantes emitidos no cambian (SPEC 142). La regeneración sigue aplazada.
8. **Sí: precarga con botón, desde el último comprobante de la vivienda; no: automática al elegir la vivienda, ni desde una ficha nueva por vivienda.** No añade otro almacén de datos personales y el operador decide cuándo copiar. **Pendiente de confirmar** con el usuario.
9. **Sí: la precarga respeta los condominios del administrador de edificio.** Es la regla de visibilidad del back office (SPEC 49).
10. **Sí: la fila se guarda antes de la emisión, en presave si hay nid y al inicio de insert si no.** La emisión ocurre dentro del mismo `node_save()` y lee la tabla.
11. **Sí: un `node_save()` sin la propiedad del formulario no toca la fila.** El re-guardado de la Rule y los guardados de la API no deben borrar lo que escribió el operador.
12. **Sí: mover los validadores a `includes/`; no: llamar a funciones del recurso desde el include.** Regla 5 de `CLAUDE.md`.
13. **Sí: si el correo de facturación es de un usuario, ese usuario es el destinatario de los avisos y el pagador del comprobante.** Decisión del usuario. El operador escribió ese correo con el residente delante: es la mejor señal de quién pagó.
14. **Sí: el usuario dueño tiene que ser propietario u ocupante de la vivienda; no: cualquier cuenta con ese correo.** El aviso enlaza al detalle del pago, que responde 403 a quien no tiene relación con la vivienda (SPEC 24), y lo mismo la descarga (SPEC 143). Quien no es de la vivienda recibe solo el correo. **Pendiente de confirmar** con el usuario.
15. **Sí: el usuario dueño sustituye a los demás destinatarios; no: se suma a ellos.** El comprobante tiene un solo pagador, y los ocupantes no deben recibir el aviso de un comprobante que no pueden abrir.
16. **Sí: la regla va dentro de `myapi_payment_notify_recipients()`.** Los tres avisos y `payer_uid` salen de esa función; un solo cambio los mantiene de acuerdo.
17. **Sí: no se arregla aquí el destinatario cuando no hay usuario dueño.** Es un cambio de las SPEC 27 y 140 con efectos propios, y merece su spec.
18. **Sí: la precarga es un botón `#ajax` de Form API; no: una ruta propia en `hook_menu()`.** Decisión del usuario durante la implementación. `system/ajax` ya aplica el acceso y el token del formulario, y el callback conserva la firma `($form, $form_state)` de esta spec. Una ruta propia añadía un access callback y más superficie que proteger.
19. **Sí: "más de una cuenta con el mismo correo" se cuenta entre las cuentas activas de la vivienda; no: en todo el sitio.** Decisión del usuario tras la revisión. Las tres condiciones se aplican en orden y la cuenta se hace al final. Drupal ya impide normalmente los correos repetidos.
20. **Sí: si el correo es de otro miembro de la vivienda, ese miembro sustituye al autor aunque el autor sea un residente que pagó desde la app.** Decisión del usuario tras la revisión, consecuencia de las decisiones 13 y 15: el autor deja de recibir "Pago aprobado".

---

## Riesgos

| Riesgo | Mitigación |
|---|---|
| El operador no es `administrator` y el correo no es de ningún usuario de la vivienda (o el bloque va vacío): el aviso y el push van al operador y `payer_uid` es el suyo. | El PDF y el correo sí son correctos con esta spec. Con un correo de un usuario de la vivienda ya no ocurre. El resto queda fuera de alcance. |
| El operador escribe el correo de otro residente de la misma vivienda y ese residente pasa a ver y bajar un comprobante con los datos de otra persona. | Solo cuentan propietarios y ocupantes de esa vivienda, que ya ven el pago. Queda documentado en `docs/payment-billing-form.md`. |
| El residente cambia su correo, o deja la vivienda, entre el alta del pago y su verificación, y deja de ser el usuario dueño. | La búsqueda se hace en cada aviso y cae en la regla de hoy. El `payer_uid` ya emitido no cambia. |
| La emisión se ejecuta antes de que la fila esté guardada y el comprobante sale con los datos del perfil. | La fila se guarda en la primera línea de cada rama. Hay tests por camino y una prueba manual del alta en "Nuevo" con la Rule real. |
| El re-guardado de la Rule llega con un nodo que conserva la propiedad `myapi_billing` y reescribe la fila. | Reescribe los mismos valores. Con comprobante ya emitido, el guardado se ignora. |
| El operador escribe mal el correo y el PDF llega a un tercero. | El campo se valida como dirección. El bloque queda visible, deshabilitado, al reabrir el pago. |
| La tabla nueva guarda datos personales de personas sin cuenta. | Se borra con el pago y se vacía en `scripts/local/sanitize.sql`. Solo se lee desde el formulario de pago, con sus permisos. |
| La precarga muestra datos de un residente anterior de la vivienda. | Es un botón, no automática, y el operador revisa antes de guardar. Queda documentado en `docs/payment-billing-form.md`. |
| `drush updb` se ejecuta tarde y el formulario escribe en una tabla que no existe. | Desplegar con `updb` inmediato, como en la SPEC 140. El guardado va en `try` y registra el error sin impedir guardar el pago. |
| Mover los validadores cambia una respuesta de `/api/v1/units/%/billing-data`. | `BillingDataEndpointTest` pasa sin tocar sus aserciones. |

---

## Lo que **no** está en esta spec

- Destinatario del aviso y pagador de los pagos del back office cuando el correo no es de un usuario de la vivienda.
- Gestión de las filas personales de un residente desde el back office.
- Selector de pagador.
- Datos de facturación por vivienda.
- Datos de facturación en los endpoints de la app o del bot.
- Cambios en comprobantes ya emitidos.
- Dígito verificador.
- Datos de facturación en el listado de pagos.

Cada una de estas cosas, cuando llegue, va en su propia spec.
