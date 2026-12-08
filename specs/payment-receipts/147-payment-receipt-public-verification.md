# SPEC 147 — Verificación pública del comprobante de pago por QR

> **Estado:** Implemented · **Depende de:** SPEC 138 (tabla `myapi_payment_receipts`, `security_code` y sus estados), SPEC 139 (PDF del comprobante y su QR), SPEC 140 (emisión y cola), SPEC 145 (estado `voided` y versiones reemitidas) · **Fecha:** 2026-12-08
>
> **Objetivo:** Hacer que el QR de los comprobantes nuevos lleve una URL pública `…/verificar/<código>` que abre una página HTML sin login donde cualquiera confirma si el comprobante es válido, está anulado o fue reemplazado, viendo solo sus datos mínimos.

**Por qué existe esta spec:** el PDF dice "Escanee el código QR para confirmar su autenticidad", pero el QR lleva solo el `security_code` en crudo y nada lo verifica: al escanearlo aparece un texto que no lleva a ningún sitio. La SPEC 138 creó el código único por versión y los estados `voided` y `superseded` para que un PDF viejo o anulado se delate al escanearlo, y aplazó la URL pública de verificación, que sigue en `specs/_shared/pendientes-punto-4.md`.

---

## Alcance

**Dentro:**

- **`includes/myapi.payment_receipt_verify.inc`** (nuevo): la página pública de verificación, su campo de código manual, la búsqueda del comprobante por `security_code`, el armado de los datos mínimos y el HTML autónomo.
- **`includes/myapi.payment_receipt.inc`** (modificar):
  - `myapi_payment_receipt_verify_url($security_code)`: arma la URL absoluta de verificación. Vive con el modelo porque la usan el PDF y la página.
  - Constante con la base por defecto de la URL: `https://sistema.crespcord.com`.
  - `myapi_payment_receipt_issued_label($created)`: la fecha de emisión como `dd/mm/aaaa`. La usan el PDF y la página, para que coincidan.
- **`myapi.module`** (modificar, solo rutas):
  - `verificar` → página con el campo para pegar el código.
  - `verificar/%` → resultado de la verificación de un código.
  - Ambas públicas (`'access callback' => TRUE`), `MENU_CALLBACK`, solo `GET`.
- **Página de verificación**:
  - HTML propio, sin tema ni menús de Drupal: logo de Crespcord, resultado y datos. Pensada para móvil.
  - Textos en `es` o `en` según `Accept-Language`, por defecto `es`, desde el catálogo de `myapi_t()`.
  - Cabeceras: `Cache-Control: no-store`, `Referrer-Policy: no-referrer`, `X-Robots-Tag: noindex, nofollow`, `X-Frame-Options: DENY` y una `Content-Security-Policy` con `frame-ancestors 'none'`.
  - Datos que muestra: resultado, número de comprobante, fecha de pago, versión, fecha de emisión, importe y condominio, en ese orden. Nada más.
  - Resultados:
    - `generated` → "Comprobante válido" (200).
    - `voided` → "Comprobante anulado", con sus datos (200).
    - `superseded` → "Reemplazado por una versión más reciente", con sus datos y sin enlace a la versión nueva (200).
    - `pending`, `failed`, código inexistente o mal formado, o cualquier segmento después del código (`verificar/<código>/x`) → "Comprobante no encontrado", sin datos (404). La respuesta es idéntica en todos los casos.
  - Campo manual: en `verificar` y bajo cada resultado. Acepta el código con espacios, guiones o minúsculas, lo normaliza y redirige a `verificar/<código>`.
- **Límite de intentos**: 30 consultas por IP y hora con `myapi_flood_is_allowed()` / `myapi_flood_register()`, configurable por variable. Al superarlo, la página responde 429 "Demasiados intentos". Cuenta toda consulta a `verificar/%`, válida o no.
- **`includes/myapi.flood.inc`** (modificar): valor por defecto del límite nuevo.
- **`includes/myapi.payment_receipt_pdf.inc`** (modificar): el QR pasa a llevar la URL de verificación en lugar del código en crudo. Mismo tamaño, mismo nivel de corrección y mismo texto junto al QR. Además, la línea de cierre imprime la fecha de emisión: "Comprobante generado electrónicamente el dd/mm/aaaa · Conserve este documento como respaldo de su pago."
- **`includes/myapi.i18n.inc`** (modificar): claves `es`/`en` de la página.
- **Variable `myapi_receipt_verify_base_url`**: base de la URL impresa. Sin definir, vale la constante de producción.
- **`scripts/local/gen-settings.sh`** (modificar): `$conf['myapi_receipt_verify_base_url'] = 'http://localhost:8080';` en el `settings.php` local.
- **`myapi.info`** (modificar): un `files[]`.
- **Tests**: `tests/unit/PaymentReceiptVerifyTest.php` (nuevo) y ajustes de `PaymentReceiptPdfTest`, `PaymentReceiptModelTest` y `ModuleContractTest`.
- **Docs**: `docs/payment-receipt-verify.md` (nuevo); `docs/payment-receipt-pdf.md`, `docs/payment-receipt-model.md` y `docs/desarrollo-local.md` (actualizar).
- **`specs/_shared/pendientes-punto-4.md`** (modificar): retirar "URL pública de verificación del código de seguridad del QR".

**Fuera de alcance (otras specs):**

- Regenerar los PDF ya emitidos. Conservan el QR con el código en crudo; se verifican pegando ese código en el campo manual.
- Escáner dentro de la app Flutter y endpoint JSON de verificación (`api/v1/...`).
- Imprimir en el PDF el código de seguridad o la dirección de la página.
- Mostrar en la página la vivienda, el pagador, su identificación o cualquier otro dato del `billing_snapshot`.
- Descargar o previsualizar el PDF desde la página de verificación.
- Enlazar una versión `superseded` con la versión que la reemplazó.
- Cambios de schema: no hay tablas, columnas ni updates nuevos.
- Registro o auditoría de quién verifica qué comprobante.
- Firma criptográfica del PDF o del contenido del QR.
- CAPTCHA en la página.

---

## Modelo de datos

No hay tablas, columnas ni updates nuevos. La página lee `myapi_payment_receipts` por su clave única `security_code` y el nodo del pago.

### URL de verificación

    {base}/verificar/{security_code}

- `{base}`: `variable_get('myapi_receipt_verify_base_url', MYAPI_PAYMENT_RECEIPT_VERIFY_BASE_URL)`, sin barra final.
- `MYAPI_PAYMENT_RECEIPT_VERIFY_BASE_URL` = `'https://sistema.crespcord.com'`.
- Local: `http://localhost:8080`, fijado en `settings.php` por `scripts/local/gen-settings.sh`.
- Producción: `https://sistema.crespcord.com/verificar/K7M2…` (60 caracteres). Cabe en un QR versión 4 con nivel M.

### `myapi_payment_receipt_verify_url($security_code)`

- En `includes/myapi.payment_receipt.inc`.
- Devuelve la URL absoluta. No usa `$base_url` ni `url()`: en la cola no son fiables.
- Con un código vacío devuelve `''`, y el PDF no dibuja QR, igual que hoy.

### Código aceptado

- Válido: exactamente 20 caracteres del alfabeto de la SPEC 138, `^[2-9A-HJ-NP-Z]{20}$`.
- Normalización del campo manual: quitar espacios y guiones, pasar a mayúsculas.
- La ruta `verificar/%` aplica la misma normalización. Lo que no cumpla el patrón tras normalizar es "no encontrado" sin consultar la base.

### Resultado de la verificación

`myapi_payment_receipt_verify_lookup($code)` devuelve `NULL` (no encontrado) o:

| Clave | Origen |
|-------|--------|
| `result` | `valid`, `voided` o `superseded`, según `status` de la fila |
| `number` | `myapi_payment_receipt_number_label($row->number)` |
| `paid` | `field_fecha_de_pago` del nodo del pago, con el formato del PDF (`dd/mm/aaaa`) |
| `version` | `version` de la fila |
| `issued` | `created` de la fila |
| `amount` | `field_valor` del nodo del pago, con el formato del PDF |
| `condominium` | título del nodo `condominium_nid` |

- `status` `pending` o `failed` → `NULL`.
- Si el nodo del pago o el del condominio ya no existe, su dato sale como "—" y el resultado no cambia.

### Límite de intentos

| Elemento | Valor |
|----------|-------|
| Evento | `myapi_receipt_verify_ip` |
| Identificador | `ip_address()` |
| `myapi_flood_receipt_verify_ip_limit` | 30 por defecto |
| `myapi_flood_receipt_verify_ip_window` | 3600 s por defecto |

### Claves del catálogo (`es` / `en`)

- `receipt_verify_title`, `receipt_verify_valid`, `receipt_verify_voided`, `receipt_verify_superseded`, `receipt_verify_not_found`, `receipt_verify_too_many_attempts`.
- Etiquetas: `receipt_verify_label_number`, `receipt_verify_label_paid`, `receipt_verify_label_version`, `receipt_verify_label_issued`, `receipt_verify_label_amount`, `receipt_verify_label_condominium`.
- Campo manual: `receipt_verify_form_label` (bajo un resultado: "Verificar otro comprobante"), `receipt_verify_form_label_code` (en `verificar` a secas: "Código del comprobante"), `receipt_verify_form_submit`.

---

## Plan de implementación

Cada paso deja el sistema funcional y los tests en verde.

1. **URL de verificación en el modelo.**
   - En `includes/myapi.payment_receipt.inc`: constante `MYAPI_PAYMENT_RECEIPT_VERIFY_BASE_URL` y `myapi_payment_receipt_verify_url()`.
   - `PaymentReceiptModelTest`: base por defecto, base por variable, barra final recortada y código vacío.
   - Nada la usa todavía: el PDF sigue igual.

2. **Búsqueda y normalización.**
   - Crear `includes/myapi.payment_receipt_verify.inc` y registrarlo en `myapi.info`.
   - Normalización y validación del código, y `myapi_payment_receipt_verify_lookup()`.
   - `PaymentReceiptVerifyTest`: los cinco estados, código inexistente, código mal formado, pago o condominio borrado.

3. **Catálogo.**
   - Claves `es`/`en` en `includes/myapi.i18n.inc`.

4. **Página y rutas.**
   - HTML autónomo, sus cabeceras y sus códigos de estado (200, 404).
   - Campo manual y su redirección a `verificar/<código>`.
   - Rutas `verificar` y `verificar/%` en `myapi.module`; `ModuleContractTest` las recoge.
   - `make cc`. A partir de aquí la página responde, y los PDF viejos ya se verifican pegando el código.

5. **Límite de intentos.**
   - Valor por defecto en `includes/myapi.flood.inc`.
   - Comprobación y registro al entrar en `verificar/%`; respuesta 429.
   - Tests del límite: la consulta 31 responde 429, y `verificar` a secas no cuenta.

6. **QR con la URL.**
   - `includes/myapi.payment_receipt_pdf.inc`: el QR dibuja `myapi_payment_receipt_verify_url($security_code)`.
   - `PaymentReceiptPdfTest`: el contenido del QR es la URL.
   - `scripts/local/gen-settings.sh`: `$conf` local. Regenerar el `settings.php` local.
   - Se hace al final a propósito: ningún PDF sale con una URL que todavía no responde.

7. **Documentación.**
   - `docs/payment-receipt-verify.md` (nuevo).
   - Actualizar `docs/payment-receipt-pdf.md`, `docs/payment-receipt-model.md` y `docs/desarrollo-local.md`.
   - Retirar la línea de `specs/_shared/pendientes-punto-4.md`.

8. **Verificación manual en local.**
   - Emitir un comprobante, abrir la URL de su QR en el navegador y recorrer los criterios de aceptación manuales.
   - En local la URL impresa es `http://localhost:8080/…`, que un móvil no puede abrir: la prueba con la cámara del móvil solo es posible en producción.
   - `make test` y `make stan`.

---

## Criterios de aceptación

**Tests automáticos (`make test`)**

- [x] `myapi_payment_receipt_verify_url('K7M2…')` devuelve `https://sistema.crespcord.com/verificar/K7M2…` sin la variable definida.
- [x] Con `myapi_receipt_verify_base_url = 'http://localhost:8080/'` devuelve `http://localhost:8080/verificar/K7M2…`, sin doble barra.
- [x] Con código vacío devuelve `''`.
- [x] Una fila `generated` da `result = valid`; `voided` da `voided`; `superseded` da `superseded`.
- [x] Una fila `pending` o `failed` da `NULL`.
- [x] Un código de 20 caracteres válidos que no existe da `NULL`.
- [x] Un código de 19 o 21 caracteres, o con `0`, `O`, `1` o `I`, da `NULL` sin ejecutar ninguna consulta.
- [x] `k7m2-…` con minúsculas, guiones y espacios se normaliza al mismo código y encuentra la fila.
- [x] El resultado tiene exactamente las claves `result`, `number`, `paid`, `version`, `issued`, `amount` y `condominium`.
- [x] Con el nodo del pago borrado, `amount` y `paid` son "—" y `result` no cambia.
- [x] `verificar/<código válido>/x` responde el mismo 404 de "no encontrado" y cuenta para el límite.
- [x] Todas las respuestas llevan `X-Frame-Options: DENY` y `frame-ancestors 'none'`.
- [x] El HTML de un resultado no contiene ningún valor del `billing_snapshot` (nombre, identificación, teléfono, email, dirección) ni el `security_code`.
- [x] El HTML de "no encontrado" es idéntico para código inexistente, mal formado, `pending` y `failed`.
- [x] La consulta 31 de una misma IP en una hora responde 429; `verificar` a secas no cuenta.
- [x] `PaymentReceiptPdfTest`: el contenido del QR es la URL de verificación del `security_code` de la fila.
- [x] `PaymentReceiptPdfTest`: la línea de cierre del PDF lleva "generado electrónicamente el dd/mm/aaaa" con el `created` de la fila, y sin fecha queda como antes.
- [x] `ModuleContractTest`: `verificar` y `verificar/%` existen, son públicas y `MENU_CALLBACK`.
- [x] `make test` y `make stan` pasan sin errores ni avisos nuevos.

**Verificación manual en local (`http://localhost:8080`)**

- [x] `GET /verificar/<código de un comprobante generated>` responde 200 y muestra "Comprobante válido" con número, fecha de pago, versión, fecha de emisión, importe y condominio.
- [x] Tras anular ese pago, la misma URL muestra "Comprobante anulado".
- [x] Tras volver a completar el pago, la URL del código viejo sigue mostrando "Comprobante anulado" y la del código nuevo "Comprobante válido".
- [x] `GET /verificar/AAAAAAAAAAAAAAAAAAAA` responde 404 "Comprobante no encontrado".
- [x] `GET /verificar` muestra solo el campo; pegar un código con guiones redirige a `verificar/<código normalizado>`.
- [x] Las respuestas llevan `Cache-Control: no-store`, `Referrer-Policy: no-referrer` y `X-Robots-Tag: noindex, nofollow`.
- [x] La página no muestra menús, bloques ni pie del tema de Drupal, y se lee sin zoom a 375 px de ancho.
- [x] Con `Accept-Language: en` los textos salen en inglés; sin cabecera, en español.
- [x] Un comprobante emitido en local tras el cambio: su QR, leído con un lector, contiene `http://localhost:8080/verificar/<código>`.
- [x] Ese mismo PDF lleva en la línea de cierre la fecha de emisión, igual a la que muestra su página de verificación.
- [x] El PDF de un comprobante emitido antes del cambio no se ha modificado: mismo `pdf_fid` y mismo archivo.
- [x] Las páginas no generan `Warning`, `Notice` ni `Deprecated` en el watchdog.

**Verificación en producción (tras desplegar)**

- [ ] Sin la variable definida, un comprobante nuevo lleva en el QR `https://sistema.crespcord.com/verificar/<código>`.
- [ ] Escanear ese QR con la cámara de un móvil abre la página y muestra "Comprobante válido".
- [ ] El QR de un comprobante nuevo impreso en papel a tamaño real se lee con la cámara de un móvil.
- [ ] Escanear el QR de un comprobante anterior muestra el código en crudo; pegado en `/verificar`, da su resultado.

---

## Decisiones

1. **Sí: página web pública, sin login ni app.** Quien verifica suele ser un tercero (administración, contador, comprador de la vivienda) que no tiene la app. Descartado: escáner dentro de la app con endpoint autenticado; puede ir en otra spec.
2. **Sí: HTML servido por Drupal, sin endpoint JSON.** Nadie consume hoy un JSON de verificación. Es la única ruta del módulo fuera de `api/v1/` y del back office, y por ser HTML no usa `myapi_respond()` / `myapi_error()`: esa regla aplica a los recursos de la API.
3. **Sí: ruta en español, `verificar`.** Es una URL que ve el usuario final, impresa en un documento en español. La convención de rutas en inglés es para `api/v1/`.
4. **Sí: datos mínimos.** Resultado, número, fecha de pago, versión, fecha de emisión, importe y condominio: lo justo para cotejar con el papel. La fecha de pago se añadió tras la revisión, porque era la única fecha impresa en el PDF. Después se añadió también la fecha de emisión al PDF, en la línea de cierre, para que las dos fechas de la página estén en el papel. Descartado: vivienda, pagador enmascarado y datos del `billing_snapshot`; la URL la abre cualquiera que tenga una foto del QR.
5. **Sí: `pending`, `failed`, inexistente y mal formado responden lo mismo.** Un 404 idéntico no revela si un código existe.
6. **Sí: `superseded` tiene su propio resultado, aunque hoy ningún código lo produce.** La SPEC 145 deja la versión anterior en `voided`. El estado existe en el modelo desde la SPEC 138 y la página no debe fallar el día que se use.
7. **No: enlazar la versión `superseded` con la que la reemplazó.** Daría a quien tiene un PDF viejo el camino hacia el código del nuevo.
8. **No: regenerar los PDF ya emitidos.** Ya se enviaron por correo; cambiar el archivo guardado lo haría distinto de la copia del pagador. Se verifican con el campo manual.
9. **Sí: campo manual en la página.** Es la única vía para los PDF anteriores, cuyo QR muestra el código en crudo.
10. **No: imprimir el código ni la dirección en el PDF.** Se mantiene la decisión de la SPEC 139. Del pie solo cambia la línea de cierre, que añade la fecha de emisión.
11. **Sí: base de la URL en una variable con el dominio de producción por defecto.** El PDF se genera en la cola, donde `$base_url` puede valer `http://default`. Descartado: `$base_url`, y dejar el código en crudo cuando la variable falte.
12. **Sí: local imprime `http://localhost:8080`.** Lo fija `gen-settings.sh`, para que un comprobante de prueba no apunte a producción.
13. **Sí: el importe y el condominio se leen en vivo**, del nodo del pago y del nodo del condominio. La fila del comprobante no guarda el importe y esta spec no cambia el schema. Ver riesgos.
14. **Sí: condominio por el título del nodo**, no por la razón social de sus datos fiscales.
15. **Sí: límite de 30 consultas por IP y hora.** Con 100 bits adivinar un código es inviable; el límite acota el coste de la página pública, no protege el código. Sin CAPTCHA.
16. **Sí: el QR cambia en el último paso del plan.** Ningún PDF sale con una URL que todavía no responde.
17. **Sí: un PDF anulado regenerado desde ahora lleva el QR nuevo y la fecha de emisión.** Pasa por el mismo generador. No cuenta como regenerar los ya emitidos.
18. **No: registrar las verificaciones.** No hay requisito de auditoría, y guardaría IPs de terceros sin necesidad.

---

## Riesgos

| Riesgo | Mitigación |
|--------|------------|
| El dominio impreso queda fijo en cada PDF. Si `sistema.crespcord.com` cambia, los QR ya emitidos dejan de abrir la página. | Mantener una redirección del dominio viejo al nuevo. La variable solo corrige los PDF emitidos después del cambio. |
| El importe se lee en vivo. Si se edita `field_valor` de un pago con comprobante, la página muestra un importe distinto al del PDF. | Riesgo aceptado. Guardar el importe en la fila es un cambio de schema, fuera de esta spec. |
| Una foto del QR basta para ver número, fecha, importe y condominio. | Datos mínimos, sin datos personales (decisión 4). |
| Varias personas tras una misma IP (oficina, CGNAT) agotan las 30 consultas por hora. | Límite y ventana configurables por variable. El 429 dice que se reintente más tarde. |
| Tras un proxy o CDN, `ip_address()` devuelve la IP del proxy y todos comparten contador. | Es el comportamiento del resto de límites del módulo. Revisar `reverse_proxy` en `settings.php` de producción al desplegar. |
| La ruta `verificar` choca con un alias o una ruta existente del sitio. | Comprobar en producción antes de desplegar: `drush sqlq "SELECT source, alias FROM dr_url_alias WHERE alias LIKE 'verificar%'"`. |
| Un PDF generado en local con datos reales de producción imprime `localhost`. | Los comprobantes locales no se envían: todo el correo local va a Mailpit. |
| Buscadores indexan URLs de verificación compartidas. | `X-Robots-Tag: noindex, nofollow` y `Cache-Control: no-store`. |
| La URL es más larga que el código en crudo y el QR tiene más módulos en los mismos 22 mm. | 60 caracteres caben en versión 4 nivel M. Criterio de producción: leer el QR de un PDF impreso. |
