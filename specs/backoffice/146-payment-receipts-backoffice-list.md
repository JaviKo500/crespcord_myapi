# SPEC 146 — Listado y detalle de comprobantes de pago en el back office

> **Estado:** Aprobado · **Depende de:** SPEC 47 (patrón de página back-office sin AJAX y sus helpers de filtros), SPEC 131 (molde de listado y reglas comunes), SPEC 132 (reporte de pagos, `myapi_payments_admin_access()` y su CSV), SPEC 138 (tabla `myapi_payment_receipts` y `billing_snapshot`), SPEC 140 (emisión y `payer_uid`), SPEC 143 (acceso del back office al PDF por `system/files/…`), SPEC 144 (bloque "Datos de facturación" del formulario de pago), SPEC 145 (estado `voided` y versiones reemitidas) · **Fecha:** 2026-12-07
>
> **Objetivo:** Añadir al back office una página de solo lectura en `admin/content/payment-receipts` que liste los comprobantes de pago, una fila por versión, con filtros por pago, número, condominio, vivienda, usuario, estado y fecha de emisión, y una página de detalle por comprobante con sus datos, los datos de facturación usados y enlaces al PDF, al pago, a la vivienda y al usuario.

**Por qué existe esta spec:** desde la SPEC 140 cada pago verificado emite un comprobante, y desde la SPEC 145 un pago puede tener varias versiones. El back office no tiene dónde verlos: hoy el operador solo llega al PDF si conoce la URL `system/files/…`, y no puede saber qué datos de facturación se usaron sin consultar la base de datos. Las SPEC 138 y 143 dejaron estas pantallas fuera a propósito.

---

## Alcance

**Dentro:**

- **`includes/myapi.payment_receipts_admin.inc`** (nuevo): el listado, su formulario de filtros, la página de detalle, la salida CSV, sus helpers puros y su propia consulta.
- **`myapi.module`** (modificar, solo rutas):
  - `admin/content/payment-receipts` → `MENU_NORMAL_ITEM`, mismo patrón que `admin/content/payments`.
  - `admin/content/payment-receipts/%` → `MENU_CALLBACK`, detalle de un comprobante por su `id`.
  - `admin/content/payment-receipts/csv` → `MENU_CALLBACK`.
  - Las tres rutas usan `myapi_payments_admin_access()` (SPEC 132): `administrator` y `backend`.
- **Listado**, una fila por versión de comprobante, de solo lectura:
  - Filtros por GET: pago (nid o referencia), número de comprobante, condominio, vivienda, usuario, estado y rango de fecha de emisión.
  - Sin rango de fechas por defecto. Orden: el comprobante más reciente arriba.
  - Enlace *Limpiar* junto al botón *Filtrar*, que vuelve al listado sin filtros.
  - La única columna enlazada es el número del comprobante, que lleva al detalle.
- **Detalle** de un comprobante, de solo lectura:
  - Datos del comprobante: número, versión, estado, código de seguridad y fecha de emisión.
  - "Datos de facturación usados": los seis valores del `billing_snapshot`.
  - Enlace al PDF por `system/files/…` cuando la fila tiene `pdf_fid`; si no, "PDF no disponible".
  - Enlaces al pago, a la vivienda del pago y al usuario pagador (`payer_uid`).
  - Tabla "Otras versiones de este pago", cada una enlazada a su detalle.
- **Exportación CSV** del resultado filtrado, sin paginar:
  - Botón *Descargar CSV* junto a los filtros, que conserva los filtros activos.
  - Página y CSV comparten la función que arma la consulta filtrada.
  - Formato, escape de celdas, lectura por lotes y nombre de archivo con la fecha: las mismas reglas que `myapi_payments_admin_csv_send()` (SPEC 132).
  - El escape de celdas reutiliza `myapi_payments_admin_csv_cell()`, cargando `includes/myapi.payments_admin.inc`. No se mueve ni se duplica.
- **`includes/myapi.payment_billing.inc`** (modificar): enlace "Ver comprobante" en el bloque "Datos de facturación" del formulario de pago, cuando el pago tiene comprobante y el operador tiene acceso al listado.
- **`css/myapi.claims.css`** (modificar): `.myapi-payment-receipts-filters` se suma al selector de la fila de filtros, y `.myapi-payment-receipts-actions` centra el enlace *Limpiar* con el botón *Filtrar*.
- **`myapi.info`** (modificar): un `files[]`.
- **Tests**: `tests/unit/PaymentReceiptsAdminPageTest.php` (nuevo) y ajustes de `PaymentBillingFormTest` y `ModuleContractTest`.
- **Docs**: `docs/payment-receipts-list.md` (nuevo); `docs/payment-billing-form.md` y `docs/payment-receipt-download.md` (actualizar).
- **`docs/produccion-checklist.md`** (modificar): enlace *Comprobantes de pago* en el menú *Navegación*, debajo de *Reporte de pagos*.
- **`specs/_shared/pendientes-punto-4.md`** (modificar): retirar "Pantallas o enlaces del back office hacia el PDF".

**Fuera de alcance (otras specs):**

- Acceso del `administrador edificio` a estas páginas y al CSV. Sigue pudiendo abrir el PDF de sus condominios por `system/files/…` (SPEC 143).
- Reintentar un comprobante `failed`, reenviar el correo, anular o regenerar desde estas pantallas.
- Ordenación por columnas y acciones masivas.
- Guardar o mostrar el origen de los datos de facturación (bloque del pago, datos de la vivienda o perfil).
- Columna o enlace del comprobante en el reporte de pagos (`admin/content/payments`).
- Cambios de schema, `hook_update_N()`, endpoints `api/v1/...` y cualquier archivo de `resources/`.
- Views y AJAX.
- Crear el enlace del menú: es configuración del sitio y solo se documenta.
- Cambiar quién puede abrir el PDF por `system/files/…`.

---

## Modelo de datos

Sin estructuras nuevas: ni tabla, ni columna, ni `hook_update_N()`. Esta sección define qué se lee y cómo.

### Consulta del listado

Tabla base `myapi_payment_receipts` (`r`), una fila por versión, con `->extend('PagerDefault')->limit(20)`. Orden: `r.created DESC`, `r.id DESC`.

- No lleva el tag `node_access`: la tabla base no es `node`, y los dos roles con acceso ven todos los condominios.
- Todos los joins son `LEFT`. Un comprobante cuyo pago, vivienda o usuario ya no existe sigue apareciendo, con `—` en esa columna.

| Alias | Tabla | Aporta |
|---|---|---|
| `nc` | `node` (`condominio`) por `r.condominium_nid` | condominio emisor, congelado al emitir |
| `np` | `node` (`pagos`) por `r.payment_nid` | existencia del pago |
| `fre` | `field_data_field_referencia` del pago | referencia |
| `fv` / `nv` | `field_data_field_vivienda` del pago → `node` (`vivienda`) | vivienda, leída en vivo |
| `fnv` | `field_data_field_nombre_vivienda` de la vivienda | nombre de la vivienda |
| `u` | `users` por `r.payer_uid` | cuenta del pagador |
| `un`, `ua`, `uc` | `field_nombre`, `field_apellidos`, `field_cedula` del pagador | solo para el filtro de usuario |

### Columnas del listado

| # | Columna | Origen | Cuando falta |
|---|---|---|---|
| 1 | Número | `r.number`, enlazado a `admin/content/payment-receipts/<id>` | — |
| 2 | Versión | `r.version` | — |
| 3 | Estado | etiqueta de `r.status` | valor fuera de catálogo: crudo |
| 4 | Emitido | `r.created`, `d/m/Y H:i` | — |
| 5 | Condominio | título del condominio | `—` |
| 6 | Vivienda | `field_nombre_vivienda`, o el título de la vivienda | `—` |
| 7 | Pago | `#<nid>` y la referencia, sin enlace | `Pago eliminado (#nid)` |
| 8 | Facturado a | nombres, apellidos y documento del `billing_snapshot` | `—` si el JSON no es válido |
| 9 | PDF | `Sí` / `No`, según `r.pdf_fid` | — |

Etiquetas de estado, en una función del include nuevo: `pending` → Pendiente, `generated` → Generado, `failed` → Fallido, `voided` → Anulado, `superseded` → Reemplazado. Las claves son las constantes de `includes/myapi.payment_receipt.inc`.

### Filtros GET

Se combinan con AND y sobreviven al paginador. Basura en un parámetro → sin ese filtro, sin error ni mensaje (regla de la SPEC 131).

| Parámetro | Validación | Condición |
|---|---|---|
| `payment` | texto recortado, máximo 64 caracteres | `fre.field_referencia_value LIKE %texto%`; si además es un entero positivo, `OR r.payment_nid = N` |
| `number` | entero positivo | `r.number = N` |
| `condominium` | entero positivo entre las opciones de `myapi_calendar_condominium_options()` | `r.condominium_nid = N` |
| `unit` | texto recortado, máximo 64 caracteres | `nv.title LIKE %texto% OR fnv.field_nombre_vivienda_value LIKE %texto%` |
| `user` | texto recortado, máximo 64 caracteres | ver "Filtro de usuario" |
| `status` | una de las cinco claves de estado | `r.status = clave` |
| `date_from` / `date_to` | `Y-m-d`, con `myapi_reservation_valid_date()` | `r.created` desde `00:00:00` y hasta `23:59:59`; extremos independientes |

- Con `condominium` y `unit` a la vez, la vivienda se busca solo dentro de ese condominio: es el AND de las dos condiciones.
- Sin rango de fechas por defecto.
- *Limpiar* es un enlace a `admin/content/payment-receipts` sin parámetros, junto al botón *Filtrar*. Como no hay rango por defecto, la página sin parámetros es el listado completo. *(Añadido el 2026-12-08, a pedido del usuario.)*

### Filtro de usuario

Un OR de dos búsquedas:

1. **En los valores del `billing_snapshot`**: `r.billing_snapshot REGEXP patrón`, donde el patrón solo puede coincidir dentro de un valor (`:"` + caracteres JSON completos + aguja) y la aguja es el texto codificado con `drupal_json_encode()`, sin sus comillas y escapado para regex. Así "Muñoz" se busca como `Mu\u00f1oz`, que es como está guardado. *(Corregido en la revisión del 2026-12-07: el `LIKE %aguja%` original coincidía también con las claves del JSON y con el interior de los escapes `\uXXXX`, y devolvía el listado entero.)*
2. **En la cuenta del pagador**: `LIKE %texto%` sobre `u.name`, `u.mail`, `field_nombre`, `field_apellidos` y `field_cedula`.

- La primera encuentra a residentes sin cuenta (SPEC 144) y busca los datos impresos en el comprobante.
- La segunda ignora tildes y mayúsculas, y busca los datos actuales del perfil.
- La primera puede coincidir con cualquiera de los seis valores del snapshot, también dirección y teléfono; nunca con las claves ni con la puntuación del JSON.
- Un texto que no es UTF-8 válido es basura: sin ese filtro.

### Página de detalle

`admin/content/payment-receipts/%`: el argumento es `r.id`. Un id que no es entero positivo o no existe responde 404.

| Bloque | Contenido |
|---|---|
| Comprobante | Número, versión, estado, código de seguridad, fecha de emisión, condominio |
| PDF | Enlace `file_create_url()` del archivo de `pdf_fid`; sin `pdf_fid` o sin archivo, "PDF no disponible" |
| Datos de facturación usados | Nombres, apellidos, cédula o RUC, correo, dirección y teléfono del `billing_snapshot`; cada valor con `check_plain()`. JSON no válido: "Datos no disponibles" |
| Relacionados | Pago, vivienda y usuario, con las reglas de abajo |
| Otras versiones de este pago | Versión, estado, fecha y PDF `Sí`/`No` de las demás filas con el mismo `payment_nid`, enlazadas a su detalle. Sin otras versiones, el bloque no aparece |

Enlaces de "Relacionados":

| Enlace | Destino | Cuando falta |
|---|---|---|
| Pago | `node/<nid>/edit` si `node_access('update')`, si no `node/<nid>` | `Pago eliminado (#nid)`, sin enlace |
| Vivienda | la misma regla, sobre `field_vivienda` del pago | `—` |
| Usuario | `user/<uid>` del `payer_uid`, con su nombre completo o `name` | `Sin usuario` si es nulo; `Usuario eliminado (#uid)` si no existe |

### Columnas del CSV

Una fila por versión, en el mismo orden que el listado.

| # | Columna | Origen |
|---|---|---|
| 1 | Número | `r.number` |
| 2 | Versión | `r.version` |
| 3 | Estado | etiqueta de `r.status` |
| 4 | Emitido | `r.created`, `d/m/Y H:i` |
| 5 | Condominio | título del condominio |
| 6 | Vivienda | nombre o título de la vivienda |
| 7 | Pago | nid del pago |
| 8 | Referencia | `field_referencia` del pago |
| 9–14 | Nombres, Apellidos, Cédula o RUC, Correo, Dirección, Teléfono | `billing_snapshot` |
| 15 | PDF | `Sí` / `No` |

- Un valor que falta va como celda vacía, no como `—`.
- El código de seguridad no se exporta: es lo que permite verificar un comprobante.
- Las celdas se escapan con `myapi_payments_admin_csv_cell()` (SPEC 132), que neutraliza las fórmulas de hoja de cálculo.

### Enlace en el formulario de pago

`myapi_payment_billing_form_alter()` añade "Ver comprobante" al bloque "Datos de facturación" cuando el pago tiene fila en `myapi_payment_receipts` y `myapi_payments_admin_access()` es verdadero. Apunta al detalle del comprobante vigente (la versión más alta).

---

## Plan de implementación

Cada paso sigue el orden de la SPEC 131: test en rojo → helpers puros → consulta → página → ruta y `.info`.

1. **Helpers puros del listado.**
   - Crear `includes/myapi.payment_receipts_admin.inc` con: opciones y etiqueta de estado, validación de cada filtro, aguja codificada del filtro de usuario, lectura del `billing_snapshot` y armado de las filas de la tabla.
   - Registrar el include en `myapi.info` y en `ModuleContractTest`.
   - Crear `tests/unit/PaymentReceiptsAdminPageTest.php` con los tests de esos helpers.
   - Verificar: `make test`, `make stan`.
2. **Consulta y página del listado.**
   - Función que arma la consulta filtrada, formulario de filtros por GET y callback de la página.
   - Ruta `admin/content/payment-receipts` en `hook_menu()` y clase `.myapi-payment-receipts-filters` en `css/myapi.claims.css`.
   - Verificar: `make cc`; en local, la página lista los comprobantes y cada filtro reduce el resultado.
3. **Página de detalle.**
   - Helpers puros de los bloques (comprobante, datos de facturación, relacionados, otras versiones) con sus tests.
   - Callback del detalle y ruta `admin/content/payment-receipts/%`.
   - El número del listado enlaza al detalle.
   - Verificar: `make cc`, `make test`; en local, abrir el detalle de un `generated`, un `voided` y un `pending`.
4. **Exportación CSV.**
   - Helpers puros de cabecera, fila y nombre de archivo, con sus tests.
   - Callback y ruta `admin/content/payment-receipts/csv`; botón *Descargar CSV* en el formulario de filtros.
   - Verificar: `make cc`, `make test`; en local, el CSV de un filtro tiene las mismas filas que el listado.
5. **Enlace en el formulario de pago.**
   - "Ver comprobante" en `myapi_payment_billing_form_alter()`.
   - Ajustar `PaymentBillingFormTest`: con comprobante y acceso hay enlace; sin comprobante o sin acceso, no.
   - Verificar: `make test`; en local, el enlace aparece al editar un pago con comprobante.
6. **Documentación.**
   - Escribir `docs/payment-receipts-list.md`.
   - Actualizar `docs/payment-billing-form.md`, `docs/payment-receipt-download.md` y `docs/produccion-checklist.md`.
   - Retirar la línea correspondiente de `specs/_shared/pendientes-punto-4.md`.
   - Verificar: `make test`, `make stan`.

`drush updb` no hace falta: no hay schema, campo ni permiso nuevo. Tras desplegar, `drush cc all` y crear a mano el enlace del menú *Navegación*.

---

## Criterios de aceptación

Automáticos (`make test`, `make stan`):

- [x] `PaymentReceiptsAdminPageTest`: las cinco claves de estado tienen etiqueta; un valor fuera de catálogo se muestra crudo.
- [x] `PaymentReceiptsAdminPageTest`: `status=xyz`, `number=-1`, `number=abc`, `condominium` ajeno a las opciones, `date_from=2026-02-30` y parámetros en forma de array se ignoran sin error.
- [x] `PaymentReceiptsAdminPageTest`: `payment=123` produce la condición por nid y por referencia; `payment=ABC-9` solo por referencia.
- [x] `PaymentReceiptsAdminPageTest`: los filtros de texto se recortan, y a 64 caracteres como máximo.
- [x] `PaymentReceiptsAdminPageTest`: la aguja de `user=Muñoz` es `Muñoz`, y un `%` o un `_` tecleados se buscan como literales.
- [x] `PaymentReceiptsAdminPageTest`: una fila con `billing_snapshot` no válido muestra `—` en "Facturado a" y no lanza.
- [x] `PaymentReceiptsAdminPageTest`: una fila sin pago muestra `Pago eliminado (#nid)`; sin vivienda o sin condominio, `—`.
- [x] `PaymentReceiptsAdminPageTest`: el número de cada fila enlaza a `admin/content/payment-receipts/<id>`, y ninguna otra celda lleva enlace.
- [x] `PaymentReceiptsAdminPageTest`: en el detalle, un `<script>` dentro del snapshot sale escapado.
- [x] `PaymentReceiptsAdminPageTest`: el detalle sin `pdf_fid` muestra "PDF no disponible" y ningún enlace a `system/files/`.
- [x] `PaymentReceiptsAdminPageTest`: el enlace del pago es `node/<nid>/edit` con permiso de edición y `node/<nid>` sin él.
- [x] `PaymentReceiptsAdminPageTest`: `payer_uid` nulo da `Sin usuario`; un uid sin cuenta, `Usuario eliminado (#uid)`.
- [x] `PaymentReceiptsAdminPageTest`: con dos versiones, el detalle de la v2 lista la v1 en "Otras versiones"; con una sola, el bloque no existe.
- [x] `PaymentReceiptsAdminPageTest`: la cabecera del CSV tiene las 15 columnas en el orden de la spec.
- [x] `PaymentReceiptsAdminPageTest`: una fila del CSV lleva los seis valores del snapshot, y celdas vacías cuando el JSON no es válido.
- [x] `PaymentReceiptsAdminPageTest`: una celda que empieza por `=`, `+`, `-` o `@` sale neutralizada.
- [x] `PaymentReceiptsAdminPageTest`: el CSV no contiene el código de seguridad.
- [x] `PaymentReceiptsAdminPageTest`: el enlace *Limpiar* apunta a `admin/content/payment-receipts` sin parámetros, aunque haya filtros activos.
- [x] `PaymentBillingFormTest`: el bloque del formulario lleva "Ver comprobante" hacia la versión más alta cuando hay comprobante y acceso; no lo lleva sin comprobante ni sin acceso.
- [x] `ModuleContractTest` pasa con el include nuevo. PHPStan sin errores nuevos.

Manuales en local (`make up`):

- [x] `admin/content/payment-receipts` responde 200 para `administrator`, `backend` y `uid 1`; 403 para `administrador edificio` y para un autenticado sin roles.
- [x] `admin/content/payment-receipts/<id>` responde igual; un id inexistente o `abc` responde 404.
- [x] `admin/content/payment-receipts/csv` responde 403 a `administrador edificio` y a un autenticado sin roles.
- [x] Un pago anulado y reemitido aparece en dos filas: v1 "Anulado" y v2 "Generado", con el mismo número.
- [x] Cada filtro por separado reduce el listado a lo esperado: nid del pago, referencia, número, condominio, vivienda, usuario, estado y rango de fechas.
- [x] Con un condominio elegido, el filtro de vivienda no devuelve viviendas del mismo nombre de otro condominio.
- [x] El filtro de usuario encuentra un comprobante por el nombre con tilde de su snapshot, y otro por el correo de la cuenta del pagador.
- [x] El filtro de usuario encuentra el comprobante de un pago del back office cuyo titular no tiene cuenta.
- [x] Los filtros sobreviven al pasar de página.
- [ ] Con filtros de usuario y vivienda activos, *Limpiar* vuelve al listado completo y deja los campos vacíos.
- [x] Con filtros activos, el CSV tiene exactamente las filas del listado sumando todas sus páginas; sin filtros, todas las versiones.
- [ ] El CSV se abre en una hoja de cálculo con las tildes correctas.
- [x] El enlace al PDF del detalle abre el archivo; en un `voided` abre el PDF con la marca "ANULADO".
- [x] Los enlaces al pago, a la vivienda y al usuario abren la página correcta.
- [ ] Tras crear el enlace del menú, *Comprobantes de pago* aparece debajo de *Reporte de pagos* para `backend`, y no para `administrador edificio`.
- [x] `git diff cbaccde -- resources/ myapi.install` está vacío. (`cbaccde` es el commit de `rama-dev` del que parte la rama; contra `main` no puede estarlo, porque `rama-dev` lleva sin fusionar las SPEC 138–145.)
- [x] Sin `Warning`, `Notice` ni `Deprecated` en el watchdog.

---

## Decisiones

1. **Sí: página del módulo; no: una View.** Decisión del usuario, en línea con la decisión 1 de la SPEC 131. Los comprobantes viven en una tabla propia que Views no conoce sin `hook_views_data()`, y la vista habría que exportarla a código para que viaje en git.
2. **Sí: solo `administrator` y `backend`; no: `administrador edificio`.** Decisión del usuario. Es el mismo acceso que el reporte de pagos (SPEC 132).
3. **Sí: reutilizar `myapi_payments_admin_access()`; no: una función de acceso nueva.** La pregunta es la misma: "¿puede ver el back office financiero?".
4. **Sí: una fila por versión; no: una fila por pago.** Decisión del usuario. El filtro por estado solo tiene sentido así, y es la forma de llegar al PDF anulado de una versión anterior.
5. **Sí: página de detalle propia; no: los datos de facturación como columnas del listado.** Decisión del usuario.
6. **Sí: "datos usados" son los seis valores del `billing_snapshot`; no: mostrar su origen.** Decisión del usuario. El origen no se guarda, y deducirlo de `billing_data_id` no distingue el bloque del pago del perfil.
7. **Sí: los enlaces al pago, la vivienda y el usuario van solo en el detalle.** Decisión del usuario. El listado enlaza únicamente el número, hacia el detalle.
8. **Sí: el filtro de pago acepta nid y referencia en un solo campo.** Decisión del usuario. Un valor numérico se busca de las dos formas.
9. **Sí: vivienda por texto libre, acotada por el condominio elegido; no: un selector dependiente.** Decisión del usuario. Evita AJAX y sigue el filtro de vivienda de la SPEC 132.
10. **Sí: el filtro de usuario busca en el snapshot y en la cuenta del pagador, con OR.** Decisión del usuario. El snapshot cubre a los residentes sin cuenta; la cuenta cubre la búsqueda sin tildes ni mayúsculas.
11. **Sí: la aguja del snapshot se codifica con `drupal_json_encode()`; no: una columna de búsqueda nueva.** El JSON guarda los no ASCII escapados. Codificar la aguja lo resuelve sin tocar el schema. La aguja se busca con un `REGEXP` acotado a los valores, no con un `LIKE` sobre todo el JSON (revisión del 2026-12-07).
12. **Sí: filtro por número de comprobante.** Decisión del usuario. Es el dato que el residente tiene en la mano.
13. **Sí: sin rango de fechas por defecto.** Decisión del usuario. El operador suele llegar buscando un comprobante concreto.
14. **Sí: el condominio es el de la fila (`condominium_nid`); la vivienda se lee en vivo del pago.** El condominio quedó congelado al emitir (SPEC 138). La tabla no guarda la vivienda.
15. **Sí: la consulta no lleva el tag `node_access`.** La tabla base no es `node`, y los dos roles con acceso ven todos los condominios.
16. **Sí: solo lectura, con exportación CSV; no: reintentar, reenviar ni anular.** Decisión del usuario. El CSV entró al revisar esta sección.
17. **Sí: enlace "Ver comprobante" en el formulario de pago.** Decisión del usuario. Es el camino natural desde el pago hacia su comprobante.
18. **Sí: el enlace al PDF usa `system/files/…` tal cual; no: una ruta de descarga propia.** El acceso ya lo decide `myapi_payment_receipt_backoffice_access()` (SPEC 143).
19. **Sí: joins `LEFT` y textos de sustitución.** Un comprobante no desaparece del listado porque se haya borrado su pago o su usuario.
20. **No: columna "Valor" del pago en el listado.** No se pidió. El importe está en el pago y en el PDF.
21. **Sí: el CSV sigue las reglas del de la SPEC 132 y comparte la consulta con la página.** Un solo criterio de filtros para pantalla y archivo.
22. **Sí: el CSV lleva los seis datos de facturación; no: el código de seguridad.** Decisión del usuario. Los datos son lo que el operador necesita cruzar. El código sirve para verificar un comprobante y no debe circular en hojas de cálculo.
23. **Sí: reutilizar `myapi_payments_admin_csv_cell()` cargando su include; no: moverlo ni duplicarlo.** Decisión del usuario. Es un helper de `includes/`, no de un recurso.
24. **Sí: enlace *Limpiar* en este listado; no: en los demás listados del back office.** Decisión del usuario (2026-12-08). Con ocho filtros combinados con AND es fácil dejar uno activo sin verlo. Es un enlace a la página sin parámetros, sin JavaScript. Los otros listados siguen sin él; llevarlo a todos va en otra spec.

---

## Riesgos

| Riesgo | Mitigación |
|---|---|
| El filtro de usuario sobre el snapshot no iguala tildes ni mayúsculas acentuadas: "jose" no encuentra "José". | La búsqueda en la cuenta del pagador sí las ignora (decisión 10). La limitación queda escrita en `docs/payment-receipts-list.md`. |
| `REGEXP` sobre `billing_snapshot` (columna `text`, sin índice) recorre la tabla entera. | Hay un comprobante por pago verificado: el volumen es bajo. Si crece, se añaden columnas de búsqueda en otra spec. |
| El filtro de usuario coincide con la dirección o el teléfono del snapshot y devuelve filas que el operador no espera. | Comportamiento documentado. La columna "Facturado a" deja ver por qué aparece cada fila. |
| El CSV saca del sistema cédulas, correos, direcciones y teléfonos. | Solo lo descargan `administrator` y `backend`, que ya ven esos datos en pantalla. No lleva el código de seguridad. |
| La vivienda se lee en vivo: si el pago cambia de vivienda, el listado muestra la nueva, no la del PDF. | El condominio sí es el congelado al emitir. Queda documentado; el PDF es la referencia. |
| Una cuenta `backend` con rol `proveedor` o `administrador edificio` ve el listado completo, porque la consulta no pasa por `node_access`. | Es el acceso por rol de la SPEC 132. Los enlaces al pago y a la vivienda siguen respetando `node_access`. |
| El enlace al PDF de un `voided` recién anulado no existe hasta que corre la cola. | El detalle muestra "PDF no disponible" mientras `pdf_fid` es nulo (SPEC 145). |
| El gate de cobertura: página, formulario y consulta no se ejercitan sin Drupal. | La lógica va en helpers puros, que es donde están los tests (SPEC 131, riesgo 5). |

---

## Lo que **no** está en esta spec

- Acceso del `administrador edificio` al listado, al detalle o al CSV.
- Reintentar un `failed`, reenviar el correo, anular o regenerar un comprobante.
- Origen de los datos de facturación.
- Comprobante en el reporte de pagos.
- Ordenación por columnas y acciones masivas.
- Enlace *Limpiar* en los demás listados del back office.
- Cambios de schema, endpoints de la API y Views.

Cada una de estas cosas, cuando llegue, va en su propia spec.
