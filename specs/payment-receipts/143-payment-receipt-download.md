# SPEC 143 — Descarga del comprobante de pago

> **Estado:** Implemented · **Depende de:** SPEC 03 (catálogo i18n), SPEC 05 (middleware de access token), SPEC 24 (detalle del pago), SPEC 49 (administrador de edificio), SPEC 65 (`hook_file_download` y cabeceras de descarga), SPEC 123 (`EndpointContractTest` y `ModuleContractTest`), SPEC 138 (tabla `myapi_payment_receipts`), SPEC 140 (emisión y almacenamiento del PDF) · **Fecha:** 2026-12-02
>
> **Objetivo:** Exponer `GET /api/v1/payments/%/receipt` y la clave `receipt` en el objeto `payment` para que el pagador vea y descargue el PDF de su comprobante desde la app, y permitir al back office bajarlo por `system/files/…` según su rol.

**Por qué existe esta spec:** cubre la fila "descargar / ver recibo" del punto 4 de la hoja de tareas, la última que quedaba. La SPEC 140 genera el PDF y lo manda por correo, pero lo guarda en `private://payment_receipts/…` y hoy nadie puede volver a obtenerlo: la app no tiene endpoint y `myapi_file_download()` no reconoce esos archivos. El perfil fue la SPEC 141 y los datos de facturación la SPEC 142.

---

## Alcance

**Dentro:**

- **`resources/payment_receipt.resource.inc`** (nuevo):
  - `myapi_payment_receipt_dispatch($payment_id)`: enruta `GET`; cualquier otro método devuelve 405.
  - `GET /api/v1/payments/%/receipt`: devuelve los bytes del PDF del comprobante vigente del pago.
    - Exige access token.
    - Aplica las mismas comprobaciones que el detalle del pago (SPEC 24): `id` inválido, pago inexistente o en estado excluido devuelven 404 `payment_not_found`; una vivienda ajena devuelve 403 `unit_access_denied`.
    - Solo descarga el pagador (`payer_uid` de la fila). Cualquier otro usuario de la vivienda recibe 404 `receipt_not_found`, igual que si el pago no tuviera comprobante.
    - Un comprobante `voided` devuelve 404 `receipt_not_found`.
    - Un comprobante `pending` o `failed` devuelve 409 `receipt_not_ready`.
    - El éxito no lleva el envoltorio JSON: se sirve con `file_transfer()` y las cabeceras de `myapi_file_download_headers()`, más `Cache-Control: private, no-store`. Los errores sí van en el envoltorio.
- **`includes/myapi.payment_receipt_access.inc`** (nuevo):
  - Resolución del comprobante vigente de un pago: la fila de mayor `version`.
  - Constructor del objeto `receipt` para un pago y un usuario.
  - Decisión de acceso del back office y cuerpo del hook para los archivos de `private://payment_receipts`.
- **`includes/myapi.payment_write.inc`** (modificar): `myapi_payment_build_created_item()` gana la clave `receipt`.
  - En `GET /api/v1/payments/%` lleva el objeto `receipt` o `null`.
  - En `POST /api/v1/payments` y `PUT /api/v1/payments/%/cancel` es siempre `null`.
  - `POST /api/v1/bot/payments` comparte ese constructor y su respuesta también lleva `receipt: null` (`docs/bot.md`). El adaptador de n8n (`workflows/04-drupal.json`, nodo "Drupal · Respuesta") lee las claves de `data.payment` por nombre e ignora la nueva.
- **`resources/payment.resource.inc`** (modificar): `myapi_payment_detail()` resuelve el `receipt` del usuario autenticado y lo pasa al constructor.
- **`myapi.module`** (modificar):
  - Ruta `api/v1/payments/%/receipt`.
  - `myapi_file_download()` pregunta a un cuarto dueño, el de los comprobantes, después de los tres actuales.
    - uid 1, `administrator` y `backend` descargan cualquier comprobante, en cualquier versión y estado que tenga PDF.
    - `administrador edificio` solo los de sus condominios, por `condominium_nid` de la fila.
    - Cualquier otra cuenta recibe `-1`, incluido el pagador: su vía es el endpoint con token.
- **`myapi.info`**: `files[]` del recurso y del include nuevos.
- **Catálogo i18n**: claves `receipt_not_found` y `receipt_not_ready`, en `es` y `en`.
- **Tests**: `tests/unit/PaymentReceiptDownloadTest.php` (nuevo) y los ajustes de `PaymentEndpointTest`, `EndpointContractTest` y `ModuleContractTest`.
- **Docs**: `docs/payment-receipt-download.md` (nuevo), `docs/payment.md` (clave `receipt`) y `docs/payment-receipt-model.md` (quién puede leer el PDF).
- **`specs/_shared/pendientes-punto-4.md`** (modificar): estado de la SPEC 143 y retirada de los temas que esta spec resuelve.

**Fuera de alcance (otras specs):**

- Cambios de schema: no hay tablas, columnas ni updates nuevos.
- La clave `receipt` en el listado `GET /api/v1/units/%/payments`.
- Listado de comprobantes por vivienda y ruta por id de comprobante.
- Descarga por parte del propietario u ocupante que no es el pagador.
- Que la app distinga `failed` de `pending`, y el reintento manual desde el back office.
- Reenviar el comprobante por correo desde la app.
- Anulación (`voided`) y regeneración (versión 2 o posterior): esta spec solo define qué se sirve si esas filas existen.
- Descarga de versiones anteriores (`superseded`) desde la app.
- Backfill de los pagos "Completado" anteriores a la SPEC 140: seguirán con `receipt: null`.
- URL pública de verificación del código de seguridad del QR.
- Pantallas o enlaces del back office hacia el PDF: solo se abre el acceso por `system/files/…`.
- Límite de descargas por usuario.
- PDF en inglés.

La lista completa de temas aplazados del punto 4 está en `specs/_shared/pendientes-punto-4.md`.

---

## Modelo de datos

Esta spec no crea tablas ni columnas. Lee `myapi_payment_receipts` (SPEC 138) y `file_managed`.

### Comprobante vigente de un pago

- Es la fila de `myapi_payment_receipts` con ese `payment_nid` y la mayor `version`.
- Hoy cada pago tiene como máximo una fila, la versión 1. La regla queda definida para cuando exista la regeneración.
- Un pago sin fila no tiene comprobante. Es el caso de los pagos no completados y de los completados antes de la SPEC 140.

### Objeto `receipt`

Es una clave del objeto `payment`. Vale `null` o este objeto:

```json
{
  "number": "000008",
  "status": "available",
  "issued": "2026-12-01T10:15:00",
  "download_url": "https://example.com/api/v1/payments/5123/receipt"
}
```

| Clave | Origen | Notas |
|---|---|---|
| `number` | `number` | Cadena de seis dígitos, con `myapi_payment_receipt_number_label()` |
| `status` | `status` | `pending` o `available`, según la tabla de estados |
| `issued` | `created` | ISO 8601 sin offset (`Y-m-d\TH:i:s`, hora del sitio) |
| `download_url` | ruta del endpoint | URL absoluta. `null` mientras `status` no sea `available` |

- `version`, `security_code`, `billing_snapshot`, `payer_uid` y `pdf_fid` no se exponen.
- `download_url` apunta al endpoint, nunca a `system/files/…`. Pide el mismo `Authorization: Bearer` que el resto de la API.

### Cuándo `receipt` es `null`

- El pago no tiene comprobante.
- El usuario autenticado no es el `payer_uid` del comprobante vigente. Una fila con `payer_uid` nulo no tiene pagador y da `null` a todos.
- El comprobante vigente está `voided`.
- La respuesta es la de `POST /api/v1/payments` o la de `PUT /api/v1/payments/%/cancel`.

### Estado para la app

| `status` en la BD | `receipt.status` | `download_url` | `GET …/receipt` |
|---|---|---|---|
| sin fila | `receipt: null` | — | 404 `receipt_not_found` |
| `pending` | `pending` | `null` | 409 `receipt_not_ready` |
| `failed` | `pending` | `null` | 409 `receipt_not_ready` |
| `generated` | `available` | URL | 200 con el PDF |
| `voided` | `receipt: null` | — | 404 `receipt_not_found` |

- `superseded` no puede ser el estado de la fila vigente: es el de las versiones anteriores. Si lo fuera por un dato inconsistente, se trata como `voided`.
- Una fila `generated` cuyo `pdf_fid` es nulo, cuyo `file_managed` no existe o cuyo archivo no está en disco devuelve 409 `receipt_not_ready` en la descarga y se registra en el watchdog.
- En el detalle, una fila `generated` sale como `pending` solo si `pdf_fid` es nulo: el detalle no comprueba el disco.

### Respuesta de `GET /api/v1/payments/%/receipt`

Éxito (200), sin envoltorio JSON:

| Cabecera | Valor |
|---|---|
| `Content-Type` | `application/pdf` |
| `Content-Length` | Tamaño del archivo |
| `Content-Disposition` | `inline; filename="receipt-000008-v1.pdf"` |
| `X-Content-Type-Options` | `nosniff` |
| `Cache-Control` | `private, no-store` |

Errores, en el envoltorio JSON y evaluados en este orden:

| HTTP | `error_code` | Cuándo |
|---|---|---|
| 405 | `method_not_allowed` | Método distinto de `GET` |
| 401 | `missing_authorization` / `invalid_token` | Sin token o token inválido |
| 404 | `payment_not_found` | `id` no numérico, pago inexistente, de otro tipo o en el estado excluido |
| 403 | `unit_access_denied` | El usuario no es propietario ni ocupante de la vivienda del pago |
| 404 | `receipt_not_found` | Sin comprobante, usuario que no es el pagador, o comprobante `voided` |
| 409 | `receipt_not_ready` | Comprobante `pending` o `failed`, o `generated` sin archivo legible |

### Acceso por `system/files/payment_receipts/…`

`myapi_file_download()` pregunta al dueño de los comprobantes en cuarto lugar. La decisión parte del URI:

| Situación | Respuesta del hook |
|---|---|
| El URI no está bajo `private://payment_receipts/` | `NULL` (no es nuestro) |
| Está bajo ese directorio, pero ninguna fila de `myapi_payment_receipts` apunta a ese archivo | `-1` |
| uid 1, o rol `administrator` o `backend` | cabeceras |
| Rol `administrador edificio` con el `condominium_nid` de la fila entre sus condominios | cabeceras |
| Cualquier otra cuenta, incluido el pagador y el anónimo | `-1` |

- La comprobación del prefijo del URI va antes de cualquier consulta: un archivo ajeno no cuesta ninguna.
- El back office puede bajar cualquier versión y cualquier estado, siempre que la fila tenga `pdf_fid`.
- Las cabeceras salen de `myapi_file_download_headers()`, como en los otros tres dueños.

### Funciones de `includes/myapi.payment_receipt_access.inc`

- `myapi_payment_receipt_current($payment_nid)`: la fila vigente, o `FALSE`.
- `myapi_payment_receipt_build_item($payment_nid, $uid)`: el objeto `receipt` o `NULL` para ese usuario.
- `myapi_payment_receipt_backoffice_access($receipt, $account)`: `TRUE` o `FALSE` según la tabla anterior.
- `myapi_payment_receipt_file_download_headers($uri, $account)`: cabeceras, `-1` o `NULL`.

---

## Plan de implementación

1. **Comprobante vigente y objeto `receipt`.**
   - Crear `includes/myapi.payment_receipt_access.inc` con `myapi_payment_receipt_current()` y `myapi_payment_receipt_build_item()`.
   - Añadir el archivo a `myapi.info` y a `ModuleContractTest`.
   - Crear `tests/unit/PaymentReceiptDownloadTest.php` con los casos del constructor: sin fila, cada estado, no pagador, `payer_uid` nulo y varias versiones.
   - Verificar: `make test`, `make stan`.
2. **Clave `receipt` en el objeto `payment`.**
   - `myapi_payment_build_created_item()` acepta el `receipt` ya construido y lo devuelve en la clave `receipt`; por defecto `null`.
   - `myapi_payment_detail()` llama a `myapi_payment_receipt_build_item()` con el usuario del token y lo pasa.
   - `POST /api/v1/payments` y `PUT /api/v1/payments/%/cancel` no pasan nada: su `receipt` es `null`.
   - Ajustar `PaymentEndpointTest` y actualizar `docs/payment.md`.
   - Verificar: `make test`; en local, el detalle de un pago con comprobante `generated` devuelve `receipt.status = "available"` y `download_url`.
3. **Ruta y errores de la descarga.**
   - Crear `resources/payment_receipt.resource.inc` con `myapi_payment_receipt_dispatch()` y las comprobaciones hasta el 409, en el orden de la tabla de errores. Con un comprobante `generated` responde todavía 409.
   - Añadir `receipt_not_found` y `receipt_not_ready` al catálogo, en `es` y `en`.
   - Registrar la ruta en `myapi.module` y el archivo en `myapi.info`; añadirlos a `EndpointContractTest` y `ModuleContractTest`.
   - Tests: 405, 401, los cuatro casos de 404 `payment_not_found`, 403, los tres casos de 404 `receipt_not_found` y el 409 de `pending` y `failed`.
   - Verificar: `make cc`, `make test`, `make stan`.
4. **Entrega del PDF.**
   - Con un comprobante `generated` y archivo legible, servirlo con `file_transfer()` y las cabeceras de `myapi_file_download_headers()` más `Cache-Control: private, no-store`.
   - Un `pdf_fid` nulo, un `file_managed` inexistente o un archivo que no está en disco devuelven 409 y dejan una entrada en el watchdog.
   - Tests: las cinco cabeceras del éxito y los tres casos de archivo ausente.
   - Verificar: `make test`; en local, `curl` con el token del pagador guarda un PDF que abre.
5. **Acceso del back office.**
   - Añadir `myapi_payment_receipt_backoffice_access()` y `myapi_payment_receipt_file_download_headers()` al include.
   - `myapi_file_download()` los consulta en cuarto lugar, con el mismo corte `$headers !== NULL` que los anteriores.
   - Tests: URI ajeno (`NULL`), URI del directorio sin fila (`-1`), uid 1, `administrator`, `backend`, `administrador edificio` con y sin el condominio, pagador sin rol y anónimo.
   - Verificar: `make test`, `make stan`; en local, un administrador abre `system/files/payment_receipts/…` y un usuario sin rol recibe 403.
6. **Documentación.**
   - Escribir `docs/payment-receipt-download.md` con la plantilla de endpoint.
   - Actualizar `docs/payment-receipt-model.md` con quién puede leer el PDF y por qué vía.
   - Actualizar `specs/_shared/pendientes-punto-4.md`: estado de la SPEC 143 y retirada de los temas que esta spec resuelve.
   - Verificar: `make test`, `make stan`.

---

## Criterios de aceptación

Automáticos (`make test`, `make stan`):

- [x] `PaymentReceiptDownloadTest`: `myapi_payment_receipt_current()` devuelve `FALSE` para un pago sin filas y la fila de mayor `version` cuando hay varias.
- [x] `PaymentReceiptDownloadTest`: para el pagador, un comprobante `generated` da un objeto con las cuatro claves, `status: "available"`, `number` de seis dígitos y `download_url` absoluta que termina en `/api/v1/payments/{nid}/receipt`.
- [x] `PaymentReceiptDownloadTest`: para el pagador, un comprobante `pending` o `failed` da `status: "pending"` y `download_url: null`.
- [x] `PaymentReceiptDownloadTest`: el objeto es `null` sin fila, con el comprobante `voided`, para un usuario que no es el `payer_uid`, y con `payer_uid` nulo.
- [x] `PaymentReceiptDownloadTest`: el objeto no contiene `version`, `security_code`, `billing_snapshot`, `payer_uid` ni `pdf_fid`.
- [x] `PaymentEndpointTest`: `GET /api/v1/payments/%` incluye la clave `receipt`, con el objeto para el pagador y `null` para otro ocupante de la misma vivienda.
- [x] `PaymentEndpointTest`: las respuestas de `POST /api/v1/payments` y `PUT /api/v1/payments/%/cancel` incluyen `receipt: null`.
- [x] `PaymentReceiptDownloadTest`: `POST`, `PUT` y `DELETE` sobre `/api/v1/payments/%/receipt` devuelven 405.
- [x] `PaymentReceiptDownloadTest`: `GET` sin token devuelve 401.
- [x] `PaymentReceiptDownloadTest`: un `id` no numérico, un pago inexistente, un nodo de otro tipo y un pago en el estado excluido devuelven 404 con `payment_not_found`.
- [x] `PaymentReceiptDownloadTest`: un usuario sin relación con la vivienda del pago recibe 403 con `unit_access_denied`.
- [x] `PaymentReceiptDownloadTest`: un pago sin comprobante, un comprobante `voided` y un ocupante que no es el pagador reciben 404 con `receipt_not_found`.
- [x] `PaymentReceiptDownloadTest`: un comprobante `pending` o `failed` devuelve 409 con `receipt_not_ready`.
- [x] `PaymentReceiptDownloadTest`: un comprobante `generated` con `pdf_fid` nulo, sin fila en `file_managed` o sin archivo en disco devuelve 409 con `receipt_not_ready`.
- [x] `PaymentReceiptDownloadTest`: para el pagador y un comprobante `generated`, la descarga responde 200 con `Content-Type: application/pdf`, `Content-Disposition` `inline` con el nombre del archivo, `X-Content-Type-Options: nosniff` y `Cache-Control: private, no-store`.
- [x] `PaymentReceiptDownloadTest`: con dos versiones, la descarga sirve el archivo de la mayor.
- [x] `PaymentReceiptDownloadTest`: `receipt_not_found` y `receipt_not_ready` se traducen en `es` y en `en`.
- [x] `PaymentReceiptDownloadTest`: `myapi_payment_receipt_file_download_headers()` devuelve `NULL` para un URI fuera de `private://payment_receipts/` sin ejecutar ninguna consulta.
- [x] `PaymentReceiptDownloadTest`: devuelve `-1` para un URI del directorio sin fila en `myapi_payment_receipts`, también para uid 1.
- [x] `PaymentReceiptDownloadTest`: devuelve cabeceras para uid 1, `administrator` y `backend`, y para `administrador edificio` con el condominio del comprobante asignado.
- [x] `PaymentReceiptDownloadTest`: devuelve `-1` para `administrador edificio` de otro condominio, para el pagador sin rol de back office y para el anónimo.
- [x] `ClaimFileAccessTest` y `FileDownloadHeadersTest` pasan sin modificaciones.
- [x] `EndpointContractTest` y `ModuleContractTest` pasan con la ruta y los dos archivos nuevos.
- [x] PHPStan sin errores nuevos.

Manuales en local (`make up`):

- [x] Tras completar un pago y antes de `make queue`, el detalle del pago devuelve `receipt.status = "pending"` y la descarga 409.
- [x] Tras `make queue`, el detalle devuelve `receipt.status = "available"`, y `curl` a `download_url` con el token del pagador guarda un PDF idéntico (`cmp`) al adjunto del correo en Mailpit.
- [x] Con el token de otro ocupante de la misma vivienda, el detalle de ese pago devuelve `receipt: null` y la descarga 404.
- [x] La misma `download_url` sin cabecera `Authorization` devuelve 401.
- [x] Con sesión de `administrator` en el back office, `system/files/payment_receipts/…` abre el PDF.
- [x] Con sesión de un usuario sin rol de back office, y sin sesión, esa misma URL devuelve 403.
- [x] Una imagen de reclamo, una de galería de proveedor y un adjunto de solicitud de servicio siguen abriéndose en el back office como antes.
- [x] Ninguna petición de esta spec deja `Warning`, `Notice` ni `Deprecated` en el watchdog.
- [x] `docs/payment-receipt-download.md` documenta el endpoint con la plantilla, `docs/payment.md` muestra la clave `receipt` y `docs/payment-receipt-model.md` describe las dos vías de acceso.
- [x] `specs/_shared/pendientes-punto-4.md` ya no lista la SPEC 143 como "Sin escribir" ni los temas que esta spec resuelve.

---

## Decisiones

1. **Sí: solo el pagador (`payer_uid`) descarga desde la app; no: cualquier propietario u ocupante, ni pagador más propietario.** Decisión del usuario. El PDF lleva la cédula, el teléfono y la dirección del pagador, y la SPEC 140 ya lo envía por correo solo a él.
2. **Sí: `GET /api/v1/payments/%/receipt`; no: una ruta por id de comprobante (`/api/v1/payment-receipts/%`).** La app parte siempre del pago, y el control de acceso es el del detalle más una comprobación.
3. **Sí: la descarga sirve siempre el comprobante vigente, la fila de mayor `version`.** La app no necesita saber de versiones. Las anteriores quedan para el back office.
4. **Sí: la clave `receipt` solo en el detalle del pago; no: en el listado `GET /api/v1/units/%/payments`.** Decisión del usuario. Evita una consulta más por fila en el listado.
5. **Sí: `receipt: null` en las respuestas de `POST /api/v1/payments` y `PUT /api/v1/payments/%/cancel`.** Comparten constructor con el detalle, y así Flutter tiene un solo modelo `payment`.
6. **Sí: dos estados para la app, `pending` y `available`; no: exponer `failed`.** El reintento es interno (SPEC 140) y la app no puede hacer nada distinto ante un fallo.
7. **Sí: `download_url` es `null` mientras no hay PDF; no: omitir la clave ni dar siempre la URL.** La app sabe si puede mostrar el botón sin interpretar `status`.
8. **Sí: `download_url` absoluta y apuntando al endpoint; no: a `system/files/…`.** Igual que los archivos de reclamos (SPEC 65). El endpoint decide con el token; `system/files` decide con la sesión del back office.
9. **Sí: 404 `receipt_not_found` para quien ve el pago pero no es el pagador; no: 403 con una clave propia.** No revela que existe un comprobante a nombre de otro, y coincide con el `receipt: null` del detalle.
10. **Sí: 403 `unit_access_denied` para quien no tiene relación con la vivienda, antes de mirar el comprobante.** Es el orden y el código del detalle del pago (SPEC 24).
11. **Sí: 409 `receipt_not_ready` cuando el comprobante existe pero no hay PDF; no: 404 ni 202.** El recurso existe y aún no se puede servir. La app puede reintentar más tarde.
12. **Sí: un `generated` sin archivo legible devuelve 409 y se registra en el watchdog; no: 500.** Para la app es lo mismo que "aún no está", y el watchdog avisa al operador.
13. **Sí: un comprobante `voided` es `receipt: null` y 404.** Su código de seguridad ya no es válido (SPEC 138). Hoy ningún código produce ese estado.
14. **Sí: una fila con `payer_uid` nulo no se descarga desde la app.** Sin pagador registrado no hay a quién autorizar. Queda accesible para el back office.
15. **Sí: un cuarto dueño en `myapi_file_download()`; no: denegar a todos, ni dejar el hook sin tocar.** Decisión del usuario. El acceso queda decidido de forma explícita y no depende del comportamiento por defecto de Drupal.
16. **Sí: los mismos roles que los archivos de reclamos: uid 1, `administrator` y `backend` sin restricción, y `administrador edificio` por condominio.** Decisión del usuario. Es la regla que el back office ya aplica (SPEC 49 y 65).
17. **Sí: el pagador recibe `-1` por `system/files/…`.** Su única vía es el endpoint con token. Una sesión de Drupal de un usuario de la app no debe abrir archivos privados.
18. **Sí: el dueño de los comprobantes se reconoce por el prefijo `private://payment_receipts/`, antes de cualquier consulta; no: buscar primero el `fid` como hacen los otros tres.** El hook se dispara para todos los archivos privados del sitio, y los comprobantes tienen un directorio propio.
19. **Sí: un archivo bajo ese directorio sin fila que lo referencie se deniega a todos, también a uid 1.** Sin fila no se sabe de qué condominio es. Un archivo huérfano se revisa en el servidor, no por HTTP.
20. **Sí: el back office puede bajar cualquier versión y estado con PDF.** Necesita ver lo que se emitió, incluidas las versiones `superseded` y `voided`.
21. **Sí: recurso propio `resources/payment_receipt.resource.inc`; no: dentro de `payment.resource.inc`.** Un recurso, un archivo. El detalle del pago obtiene el objeto `receipt` desde `includes/`, no desde el otro recurso (reglas 3 y 5 de `CLAUDE.md`).
22. **Sí: include nuevo `includes/myapi.payment_receipt_access.inc`; no: ampliar `myapi.payment_receipt.inc` ni `myapi.payment_receipt_issue.inc`.** Leer y autorizar es una responsabilidad distinta de modelar y emitir, y el hook lo carga en cada archivo privado.
23. **Sí: se conserva el nombre de archivo `receipt-{número}-v{versión}.pdf`.** Es el de `file_managed` y el del adjunto del correo. No lleva datos personales (SPEC 140).
24. **Sí: `Content-Disposition: inline` y `Cache-Control: private, no-store`.** Lo primero sale de `myapi_file_download_headers()`, que ya trata `application/pdf` como tipo en línea. Lo segundo es lo que envían los otros endpoints de archivos.
25. **Sí: sin límite de descargas.** Decisión del usuario. Ningún endpoint de archivos lo tiene, exige token y solo sirve un archivo propio.
26. **Sí: sin cambios de schema.** `payer_uid`, `pdf_fid`, `status` y `version` ya están desde las SPEC 138 y 140.

---

## Riesgos

| Riesgo | Mitigación |
|---|---|
| El cuarto dueño rompe la cadena de `myapi_file_download()` y convierte una denegación (`-1`) de un archivo de reclamo, proveedor o solicitud en un permiso, o al revés. | Se consulta el último y con el mismo corte `$headers !== NULL`. `ClaimFileAccessTest` pasa sin tocarlo y hay un criterio manual con los tres tipos de archivo. |
| El hook se dispara para todos los archivos privados del sitio y el nuevo dueño añade coste. | La comprobación del prefijo del URI va antes de cualquier consulta, con un test que lo exige. |
| Otro módulo devuelve cabeceras para un archivo de `private://payment_receipts/` y abre una vía paralela. | En Drupal 7 un solo `-1` de cualquier módulo deniega la descarga. Esta spec devuelve `-1` a todo el que no sea back office autorizado. |
| El propietario que no es el pagador no encuentra el comprobante de un pago de su vivienda. | Riesgo aceptado por decisión del usuario. Queda documentado en `docs/payment-receipt-download.md`; la descarga por terceros está aplazada. |
| Los pagos "Completado" antes de la SPEC 140 muestran `receipt: null` para siempre. | Queda documentado. El backfill sigue en `specs/_shared/pendientes-punto-4.md`. |
| Un comprobante se queda `failed` y la app muestra "pendiente" sin fin. | El reintento automático es de la SPEC 140. El reintento manual y que la app distinga `failed` están aplazados; el watchdog registra cada fallo. |
| Los ocupantes de la vivienda cambian y el pagador ya no tiene relación con ella: recibe 403 y pierde el acceso a su comprobante. | Riesgo aceptado: es la regla del detalle del pago (SPEC 24). Conserva el PDF que recibió por correo. |
| Una versión antigua de la app falla al encontrar la clave nueva `receipt` en `payment`. | Es una clave añadida. Confirmar con el equipo de Flutter que su modelo ignora claves desconocidas antes de desplegar. |
| La app abre `download_url` en un navegador o visor externo, que no envía el token, y recibe 401. | `docs/payment-receipt-download.md` indica que la app debe descargar los bytes con su cliente HTTP autenticado y abrir el archivo local. |
| `file_transfer()` termina la petición y no pasa por `myapi_respond()`. | Es el patrón de los tres endpoints de archivos existentes. Los tests comprueban las cabeceras del éxito. |

---

## Lo que **no** está en esta spec

- Cambios de schema.
- La clave `receipt` en el listado de pagos de la vivienda.
- Listado de comprobantes y ruta por id de comprobante.
- Descarga por quien no es el pagador.
- Estado `failed` visible en la app y reintento manual.
- Reenvío del comprobante por correo desde la app.
- Anulación y regeneración de comprobantes.
- Versiones anteriores desde la app.
- Backfill de pagos anteriores a la SPEC 140.
- URL pública de verificación del QR.
- Pantallas o enlaces del back office hacia el PDF.
- Límite de descargas.
- PDF en inglés.

Cada una de estas cosas, cuando llegue, va en su propia spec.
