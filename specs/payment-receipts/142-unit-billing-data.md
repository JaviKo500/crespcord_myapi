# SPEC 142 — Datos de facturación por vivienda

> **Estado:** Implemented · **Depende de:** SPEC 03 (catálogo i18n), SPEC 05 (middleware de access token), SPEC 08 (viviendas del usuario), SPEC 122 (parseo de entrada), SPEC 123 (`EndpointContractTest` y `ModuleContractTest`), SPEC 138 (tabla `myapi_receipt_billing_data`), SPEC 140 (el comprobante usa el registro `active`), SPEC 141 (reglas de validación del perfil) · **Fecha:** 2026-12-02
>
> **Objetivo:** Exponer `GET`, `POST`, `PUT` y `DELETE` bajo `/api/v1/units/%/billing-data` para que cada usuario guarde varios datos de facturación por vivienda y elija cuál usa el comprobante de pago.

**Por qué existe esta spec:** cubre la fila "crear y actualizar datos del recibo" del punto 4 de la hoja de tareas. La SPEC 138 creó la tabla `myapi_receipt_billing_data` y la SPEC 140 ya lee su fila `active` al emitir el comprobante, pero hoy nadie puede escribir en ella: todos los comprobantes salen con los datos del perfil. El perfil del usuario fue la SPEC 141 y la descarga del comprobante va en la SPEC 143.

---

## Alcance

**Dentro:**

- **`resources/billing_data.resource.inc`** (nuevo):
  - `myapi_billing_data_dispatch($unit_nid, $id = NULL)`: exige access token, comprueba que la vivienda es del usuario y enruta por método.
  - `GET /api/v1/units/%/billing-data`: lista los registros del usuario autenticado en esa vivienda, más `defaults` sacado de su perfil.
  - `POST /api/v1/units/%/billing-data`: crea un registro con los seis campos obligatorios. El nuevo queda `active` y los demás del usuario en esa vivienda pasan a `inactive`.
  - `PUT /api/v1/units/%/billing-data/%`: actualización parcial, en su sitio, de un registro propio.
    - Solo cambia las claves que llegan. Una clave desconocida, o un cuerpo sin ninguna clave editable, devuelve 422.
    - `"active": true` lo selecciona y pasa los demás a `inactive`. `"active": false` devuelve 422.
    - Editar un registro `inactive` sin mandar `active` lo deja `inactive`.
  - `DELETE /api/v1/units/%/billing-data/%`: borrado lógico, `status = 'deleted'`.
    - Si el eliminado era el activo, pasa a `active` el de mayor `id` de los que quedan.
    - Si no queda ninguno, no hay activo y el comprobante vuelve a usar el perfil.
  - Cada usuario ve, edita y elimina solo sus registros. Un `id` ajeno, de otra vivienda o `deleted` devuelve 404.
  - Una vivienda con la que el usuario no tiene relación devuelve 403, como el resto de endpoints `units/%/…`.
  - Las escrituras que tocan más de una fila van en una transacción.
- **`includes/myapi.payment_receipt.inc`** (modificar): constante `MYAPI_RECEIPT_BILLING_DATA_STATUS_DELETED`. `myapi_payment_receipt_billing_snapshot()` no cambia: sigue leyendo la fila `active`.
- **`includes/myapi.request.inc`** (modificar): validadores compartidos de nombre, teléfono y documento, extraídos de `myapi_user_profile_validate()`.
- **`resources/user.resource.inc`** (modificar): `myapi_user_profile_validate()` usa esos validadores. Su comportamiento no cambia.
- **Catálogo i18n**: claves `billing_data_created`, `billing_data_updated`, `billing_data_deleted` y `billing_data_not_found`, en `es` y `en`.
- **`myapi.module`**: rutas `api/v1/units/%/billing-data` y `api/v1/units/%/billing-data/%`. **`myapi.info`**: `files[] = resources/billing_data.resource.inc`.
- **Tests**: `tests/unit/BillingDataEndpointTest.php` (nuevo) y los ajustes de `EndpointContractTest`, `ModuleContractTest` y `PaymentReceiptIssueTest`.
- **Docs**: `docs/billing_data.md` (nuevo) y `docs/payment-receipt-model.md` (estado `deleted` y nuevo significado de `inactive`).

**Fuera de alcance (otras specs):**

- Cambios de schema: no hay tablas, columnas ni updates nuevos.
- Regenerar o corregir comprobantes ya emitidos cuando cambian los datos.
- Elegir los datos de facturación al registrar un pago concreto: el comprobante usa siempre el registro `active` en el momento de emitir.
- Compartir registros entre viviendas, o entre usuarios de la misma vivienda.
- Validar el dígito verificador de la cédula o el RUC, y aceptar pasaportes.
- Unicidad de `document_number`.
- Límite de intentos y tope de registros por usuario y vivienda.
- Restaurar un registro eliminado.
- Pantallas del back office para ver o editar datos de facturación.
- Descarga del comprobante (SPEC 143).

La lista completa de temas aplazados del punto 4 está en `specs/_shared/pendientes-punto-4.md`.

---

## Modelo de datos

Esta spec no crea tablas ni columnas. Usa `myapi_receipt_billing_data` (SPEC 138) y añade un tercer valor a `status`.

### Estados de `myapi_receipt_billing_data.status`

| Valor | Significado | Constante |
|---|---|---|
| `active` | El registro que usa el comprobante. Como máximo uno por usuario y vivienda. | `MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE` |
| `inactive` | Guardado pero no seleccionado. Se puede editar y activar. | `MYAPI_RECEIPT_BILLING_DATA_STATUS_INACTIVE` |
| `deleted` | Eliminado por el usuario. No se lista, no se edita ni se activa. | `MYAPI_RECEIPT_BILLING_DATA_STATUS_DELETED` (nueva) |

- La SPEC 138 definía `inactive` como "desactivado en vez de borrado". Ese papel pasa a `deleted`.
- La fila `deleted` sigue en la BD: los comprobantes que la referencian en `billing_data_id` no quedan huérfanos.

### Objeto `billing_data`

| Clave JSON | Columna | Editable |
|---|---|---|
| `id` | `id` | no |
| `first_name` | `first_name` | sí |
| `last_name` | `last_name` | sí |
| `document_number` | `document_number` | sí |
| `email` | `email` | sí |
| `address` | `address` | sí |
| `phone` | `phone` | sí |
| `active` | `status = 'active'` | sí, solo a `true` |
| `created` | `created` | no |
| `changed` | `changed` | no |

- `created` y `changed` salen en ISO 8601 sin offset (`Y-m-d\TH:i:s`, hora del sitio), como el resto de fechas de la API.
- `uid` y `unit_nid` no se exponen: los fijan el token y la ruta.

### Respuesta

Los cuatro métodos devuelven la misma forma en `data`: la lista completa del usuario en esa vivienda y los valores por defecto. Activar, crear o eliminar cambia el `active` de otros registros, y así la app no tiene que volver a pedir la lista.

```json
{
  "success": true,
  "data": {
    "items": [
      {
        "id": 12,
        "first_name": "Juan",
        "last_name": "Pérez",
        "document_number": "1712345678001",
        "email": "facturas@example.com",
        "address": "Av. Amazonas N34-12, Quito",
        "phone": "+593 99 123 4567",
        "active": true,
        "created": "2026-12-02T10:15:00",
        "changed": "2026-12-02T10:15:00"
      }
    ],
    "defaults": {
      "first_name": "Juan",
      "last_name": "Pérez",
      "document_number": "1712345678",
      "email": "jperez@example.com",
      "address": "",
      "phone": "+593 99 123 4567"
    }
  },
  "message": "Datos de facturación guardados."
}
```

- `items` va ordenado por `id` descendente y no incluye los `deleted`. Sin registros es `[]`.
- `items` no se pagina.
- `defaults` va siempre, haya registros o no. Sale del perfil: `first_name`, `last_name`, `dni` → `document_number`, `phone`, y `email` de la cuenta. `address` es siempre `""`. Un dato vacío en el perfil sale como `""`.
- `defaults` no es un registro: no tiene `id` y el comprobante no lo lee de aquí.
- `message` solo va en `POST` (201, `billing_data_created`), `PUT` (200, `billing_data_updated`) y `DELETE` (200, `billing_data_deleted`).

### Reglas de validación

Los valores de texto se recortan con `trim()` antes de validar. En el `POST` las seis primeras claves son obligatorias. En el `PUT` todas son opcionales, pero debe llegar al menos una. Ninguna admite `null` ni cadena vacía.

| Clave | Regla |
|---|---|
| `first_name` | Cadena de 1 a 128 caracteres, sin caracteres de control ni de 4 bytes en UTF-8 |
| `last_name` | Igual que `first_name` |
| `document_number` | Cadena de exactamente 10 o 13 dígitos |
| `email` | Cadena de 1 a 254 caracteres que pasa `valid_email_address()` |
| `address` | Cadena de 1 a 255 caracteres, sin caracteres de control ni de 4 bytes en UTF-8 |
| `phone` | Cadena de 7 a 20 caracteres; solo dígitos, espacios, `+` y `-` |
| `active` | Solo en el `PUT`. Exactamente el booleano `true` |

- La validación se detiene en el primer error, en el orden de la tabla.
- Si cualquier clave falla, no se guarda nada.
- `active` en el `POST` es una clave desconocida: el registro nuevo siempre queda activo.

### Errores

| HTTP | `error_code` | Cuándo |
|---|---|---|
| 401 | `missing_authorization` / `invalid_token` | Sin token o token inválido |
| 403 | `unit_access_denied` | La vivienda no es del usuario (ni propietario ni ocupante) |
| 404 | `billing_data_not_found` | `PUT` o `DELETE` con un `id` que no existe, es de otro usuario, es de otra vivienda o está `deleted` |
| 405 | `method_not_allowed` | `PUT` o `DELETE` sobre la colección; `GET` o `POST` sobre un registro; cualquier otro método |
| 422 | `missing_field` (`@field`) | `POST` sin una de las seis claves obligatorias |
| 422 | `invalid_field` (`@field`) | Clave desconocida, tipo o formato inválido, `active` distinto de `true`, o `PUT` sin claves editables |
| 422 | `field_too_short` / `field_too_long` (`@field`) | Longitud fuera de rango |
| 500 | `server_error` | Falla la escritura; se hace rollback y se registra en el watchdog |

### Reglas de escritura

- **`POST`**: en una transacción, pasa a `inactive` los `active` del usuario en esa vivienda e inserta el nuevo como `active`.
- **`PUT` sin `active`**: actualiza las columnas recibidas y `changed`. No toca `status`.
- **`PUT` con `active: true`**: en una transacción, pasa a `inactive` los demás `active` y deja este como `active`. Si ya era el activo, no cambia nada más.
- **`DELETE`**: en una transacción, pasa el registro a `deleted`. Si era el activo, el de mayor `id` entre los `inactive` restantes pasa a `active`.
- Todas las consultas filtran por `uid` del token, `unit_nid` de la ruta y `status <> 'deleted'`.

### Validadores compartidos (`includes/myapi.request.inc`)

Tres funciones extraídas de `myapi_user_profile_validate()`, que devuelven el valor recortado o el `error_code`:

- `myapi_validate_person_name($value)`: la regla de `first_name` y `last_name`.
- `myapi_validate_phone($value)`: la regla de `phone`.
- `myapi_validate_document_number($value)`: la regla de 10 o 13 dígitos.

---

## Plan de implementación

1. **Extraer los validadores compartidos.**
   - Crear `myapi_validate_person_name()`, `myapi_validate_phone()` y `myapi_validate_document_number()` en `includes/myapi.request.inc`.
   - `myapi_user_profile_validate()` pasa a usarlos, sin cambiar su resultado.
   - Verificar: `make test` (`UserProfileEndpointTest` pasa sin tocarlo), `make stan`.
2. **Estado `deleted`.**
   - Añadir `MYAPI_RECEIPT_BILLING_DATA_STATUS_DELETED` en `includes/myapi.payment_receipt.inc`.
   - Test en `PaymentReceiptIssueTest`: con un registro `deleted` y ninguno `active`, el snapshot sale del perfil y `billing_data_id` es `NULL`.
   - Actualizar `docs/payment-receipt-model.md` con los tres estados.
   - Verificar: `make test`.
3. **Rutas y `GET`.**
   - Crear `resources/billing_data.resource.inc` con `myapi_billing_data_dispatch()`, el control de acceso a la vivienda y la lectura (`items` + `defaults`).
   - Registrar las dos rutas en `myapi.module` y el archivo en `myapi.info`.
   - Crear `tests/unit/BillingDataEndpointTest.php` con los casos de `GET`, 401, 403 y 405; añadir las rutas a `EndpointContractTest` y el archivo a `ModuleContractTest`.
   - Verificar: `make cc`, `make test`; `curl` con token devuelve `items: []` y `defaults` con los datos del perfil.
4. **`POST`: validación.**
   - Validar las seis claves obligatorias según la tabla de reglas, sin guardar todavía: un cuerpo válido responde la lista sin cambios.
   - Tests: clave ausente, clave desconocida (incluida `active`), y cada regla en su límite inferior y superior.
   - Verificar: `make test`, `make stan`.
5. **`POST`: guardado.**
   - En una transacción, desactivar los `active` del usuario en la vivienda e insertar el nuevo como `active`. Responder 201.
   - Añadir la clave `billing_data_created` al catálogo, en `es` y `en`.
   - Tests: primer registro, segundo registro (el primero pasa a `inactive`), y aislamiento entre usuarios y entre viviendas.
   - Verificar: `make test`; en local, dos `POST` dejan dos filas y solo la última `active`.
6. **`PUT`: edición.**
   - Resolver el registro por `id`, `uid` y `unit_nid`; 404 con la clave nueva `billing_data_not_found` si no aparece.
   - Validación parcial y actualización en su sitio de las claves recibidas y de `changed`.
   - Añadir `billing_data_updated` al catálogo.
   - Tests: una sola clave, las seis, cuerpo vacío, clave desconocida, `id` ajeno, `id` de otra vivienda, y un registro `inactive` que sigue `inactive`.
   - Verificar: `make test`.
7. **`PUT`: activación.**
   - `active: true` cambia el activo en una transacción; cualquier otro valor de `active` devuelve 422.
   - Tests: activar un `inactive`, activar el que ya es activo, `active: false`, `active: "true"`, y `active` junto con otros campos.
   - Verificar: `make test`.
8. **`DELETE`.**
   - Pasar el registro a `deleted` en una transacción y promover el de mayor `id` si era el activo.
   - Añadir `billing_data_deleted` al catálogo.
   - Tests: eliminar un `inactive`, eliminar el activo con otros registros, eliminar el único, y `PUT` o `DELETE` sobre uno ya eliminado (404).
   - Verificar: `make test`, `make stan`.
9. **Documentación.**
   - Escribir `docs/billing_data.md` con la plantilla de endpoint para los cuatro métodos.
   - Verificar: `make test`, `make stan`.

---

## Criterios de aceptación

Automáticos (`make test`, `make stan`):

- [x] `UserProfileEndpointTest` pasa sin modificaciones tras extraer los validadores.
- [x] `PaymentReceiptIssueTest`: con un registro `deleted` y ninguno `active`, el snapshot sale del perfil y `billing_data_id` es `NULL`.
- [x] `BillingDataEndpointTest`: `GET` sin registros devuelve `items: []` y `defaults` con los seis valores del perfil, con `address: ""`.
- [x] `BillingDataEndpointTest`: `GET` devuelve los registros por `id` descendente, cada uno con las diez claves del objeto, y exactamente uno con `active: true`.
- [x] `BillingDataEndpointTest`: `GET` no devuelve registros de otro usuario de la misma vivienda, ni los del mismo usuario en otra vivienda, ni los `deleted`.
- [x] `BillingDataEndpointTest`: los cuatro métodos sin token devuelven 401.
- [x] `BillingDataEndpointTest`: una vivienda ajena devuelve 403 con `unit_access_denied` en los cuatro métodos.
- [x] `BillingDataEndpointTest`: `PUT` y `DELETE` sobre la colección, y `GET` y `POST` sobre un registro, devuelven 405.
- [x] `BillingDataEndpointTest`: un `POST` válido devuelve 201 con `message`, y el registro nuevo sale el primero de `items` con `active: true`.
- [x] `BillingDataEndpointTest`: un segundo `POST` deja el primero con `active: false` y el segundo con `active: true`.
- [x] `BillingDataEndpointTest`: un `POST` sin cualquiera de las seis claves devuelve 422 con `missing_field` y no inserta nada.
- [x] `BillingDataEndpointTest`: un `POST` con una clave desconocida (`active`, `uid`, `status`, `id`) devuelve 422 y no inserta nada.
- [x] `BillingDataEndpointTest`: `first_name` de 129 caracteres, `document_number` de 9, 11 o 14 dígitos o con letras, `email` sin `@`, `address` vacía o de 256 caracteres, y `phone` de 6 o 21 caracteres o con letras devuelven 422.
- [x] `BillingDataEndpointTest`: `document_number` de 10 y de 13 dígitos se acepta.
- [x] `BillingDataEndpointTest`: un `PUT` con solo `address` cambia la dirección y `changed`, y deja intactas las otras cinco claves y `active`.
- [x] `BillingDataEndpointTest`: un `PUT` sobre un registro `inactive` sin `active` lo deja `inactive`.
- [x] `BillingDataEndpointTest`: un `PUT` con cuerpo vacío, con una clave desconocida, o con `null` o `""` en cualquier campo devuelve 422 y no guarda nada.
- [x] `BillingDataEndpointTest`: un `PUT` con `active: true` sobre un `inactive` lo deja como único `active`.
- [x] `BillingDataEndpointTest`: un `PUT` con `active: false` o `active: "true"` devuelve 422.
- [x] `BillingDataEndpointTest`: `PUT` y `DELETE` con un `id` de otro usuario, de otra vivienda, inexistente o `deleted` devuelven 404 con `billing_data_not_found`.
- [x] `BillingDataEndpointTest`: `DELETE` de un `inactive` lo quita de `items` y no cambia el activo.
- [x] `BillingDataEndpointTest`: `DELETE` del activo deja como `active` el de mayor `id` de los restantes.
- [x] `BillingDataEndpointTest`: `DELETE` del único registro devuelve `items: []`, y la fila sigue en la tabla con `status = 'deleted'`.
- [x] `EndpointContractTest` y `ModuleContractTest` pasan con las dos rutas y el archivo nuevos.
- [x] PHPStan sin errores nuevos.

Manuales en local (`make up`):

- [x] Tras dos `POST` y un `PUT` con `active: true` sobre el primero, `SELECT id, status FROM myapi_receipt_billing_data` muestra una sola fila `active` para ese usuario y vivienda.
- [x] Con un registro `active`, completar un pago de ese usuario y `make queue` deja en Mailpit un comprobante cuyo PDF muestra el nombre, el documento y la dirección de ese registro.
- [x] Tras cambiar el activo a otro registro, el comprobante del siguiente pago sale con los datos del nuevo, y el PDF del pago anterior no cambia.
- [x] Tras eliminar todos los registros, el comprobante del siguiente pago sale con los datos del perfil.
- [x] Un ocupante y un propietario de la misma vivienda crean cada uno un registro, y ninguno ve el del otro en su `GET`.
- [x] Ninguna petición de esta spec deja `Warning`, `Notice` ni `Deprecated` en el watchdog.
- [x] `docs/billing_data.md` documenta los cuatro métodos con la plantilla, y `docs/payment-receipt-model.md` describe los tres estados.

---

## Decisiones

1. **Sí: colección con `id` (`billing-data` y `billing-data/%`); no: recurso único sin `id`.** El usuario guarda varios datos por vivienda y elige cuál usar, así que el `PUT` necesita saber qué registro edita.
2. **Sí: el `PUT` edita la fila en su sitio; no: insertar una fila nueva en cada cambio.** Decisión del usuario. El `billing_snapshot` del comprobante ya congela los datos con los que se emitió.
3. **Sí: un solo registro `active` por usuario y vivienda, aplicado por el código en una transacción.** MySQL no tiene índices únicos parciales (SPEC 138, decisión 3).
4. **Sí: el registro recién creado queda activo.** Decisión del usuario: por defecto se usa el último ingresado.
5. **Sí: activar con `"active": true` en el mismo `PUT`; no: una ruta `/activate`.** Evita una ruta más, y `active` ya es una clave del objeto.
6. **Sí: `"active": false` devuelve 422.** Desactivar sin elegir otro dejaría al usuario sin activo teniendo registros. Para dejar de usar uno se activa otro o se elimina.
7. **Sí: editar un `inactive` no lo activa.** Editar no es seleccionar.
8. **Sí: `DELETE` con borrado lógico en un tercer estado `deleted`; no: borrar la fila, ni reutilizar `inactive`, ni una columna nueva.** Los comprobantes siguen apuntando a una fila que existe, `inactive` ya significa "no seleccionado", y `status` es `varchar(16)`, así que no hace falta un update.
9. **Sí: al eliminar el activo se promueve el de mayor `id`; no: devolver 409 ni dejar al usuario sin activo.** Sigue la regla de "por defecto el último".
10. **Sí: sin registros no hay activo y el comprobante usa el perfil.** Es el comportamiento de la SPEC 140, que no cambia.
11. **Sí: cada usuario ve y gestiona solo sus registros; no: compartirlos entre propietario y ocupante.** Decisión del usuario. Son datos personales de quien los ingresó.
12. **Sí: cualquier usuario relacionado con la vivienda puede guardar datos, propietario u ocupante.** El pagador del comprobante es el autor del pago o, si lo creó un administrador, el ocupante de menor uid (SPEC 140). Los datos de quien nunca resulta pagador se guardan y no se usan.
13. **Sí: 403 `unit_access_denied` para una vivienda ajena y 404 `billing_data_not_found` para un `id` ajeno.** El 403 es la convención de todos los `units/%/…`. El 404 no revela si el `id` existe para otro usuario.
14. **Sí: los seis campos obligatorios, incluidos `address` y `phone`.** Decisión del usuario. La columna admite `''` por la SPEC 138, pero el endpoint no lo acepta.
15. **Sí: `document_number` de 10 o 13 dígitos, sin dígito verificador y sin unicidad.** La validación del dígito sigue aplazada (SPEC 138, decisión 15), y varios usuarios pueden facturar al mismo RUC.
16. **Sí: `PUT` parcial y clave desconocida con 422.** Igual que la SPEC 141, decisiones 4 y 5.
17. **Sí: `defaults` con los datos del perfil, siempre presente y separado de `items`; no: un registro falso con `id: null`, ni un 404 cuando no hay registros.** La app precarga el formulario sin confundirlo con un registro guardado, y no se crea ninguna fila en nombre del usuario (SPEC 140, decisión 6).
18. **Sí: los cuatro métodos devuelven la lista completa.** Crear, activar o eliminar cambia el `active` de otros registros.
19. **Sí: sin paginación, sin límite de intentos y sin tope de registros.** Decisión del usuario. No hay un error que revele datos de otros, y se esperan pocos registros por vivienda.
20. **Sí: registros por vivienda; no: una libreta de datos de facturación por usuario.** Así está la tabla desde la SPEC 138. Un mismo RUC se ingresa en cada vivienda.
21. **Sí: los validadores de nombre, teléfono y documento pasan a `includes/myapi.request.inc`.** Los usan dos recursos, `user` y `billing_data`, y un recurso no llama a funciones internas de otro (reglas 3 y 5 de `CLAUDE.md`).
22. **Sí: recurso propio `resources/billing_data.resource.inc`; no: dentro de `unit.resource.inc`.** Un recurso, un archivo, como `payment` y `receipt` bajo `units/%/…`.

---

## Riesgos

| Riesgo | Mitigación |
|---|---|
| Dos `POST` o dos activaciones simultáneas del mismo usuario y vivienda dejan dos filas `active`, porque no hay índice único. | Las escrituras van en una transacción. Si aun así ocurre, `myapi_payment_receipt_billing_snapshot()` ya toma la de mayor `id`, y la siguiente activación o `POST` lo corrige al desactivar todas las demás. |
| El usuario edita un registro y espera que cambien los comprobantes ya emitidos. | No cambian: usan su `billing_snapshot`. Queda documentado en `docs/billing_data.md`, y la regeneración está aplazada. |
| El usuario cambia el activo después de registrar un pago y antes de que se verifique. El comprobante sale con el activo en el momento de emitir, no con el del momento del pago. | Queda documentado en `docs/billing_data.md`. Elegir los datos por pago está fuera de alcance. |
| Un propietario guarda datos, pero los pagos los registra el ocupante. El comprobante sale con los datos del ocupante. | Queda documentado en `docs/billing_data.md` (decisión 12). |
| Sin tope ni límite de intentos, un cliente con token puede insertar filas sin control. | Riesgo aceptado por decisión del usuario. El endpoint exige token y relación con la vivienda, y `GET` no pagina, así que conviene revisar el tamaño de la tabla tras el despliegue. |
| Extraer los validadores cambia sin querer el comportamiento del `PUT /api/v1/users/me`. | El paso 1 exige que `UserProfileEndpointTest` pase sin modificarlo. |
| `docs/payment-receipt-model.md` y la SPEC 138 describen `inactive` como "desactivado en vez de borrado". | El paso 2 actualiza el doc. La SPEC 138 no se reescribe: esta spec deja constancia del cambio en el modelo de datos. |
| `email` no se verifica: un correo mal escrito pero válido recibe el comprobante de otro. | El correo del comprobante va al `email` del snapshot (SPEC 140). Riesgo aceptado: lo ingresa el propio usuario y puede corregirlo. |

---

## Lo que **no** está en esta spec

- Cambios de schema.
- Regeneración de comprobantes ya emitidos.
- Elección de los datos de facturación por pago.
- Registros compartidos entre viviendas o entre usuarios.
- Dígito verificador de la cédula o el RUC, pasaportes y unicidad del documento.
- Límite de intentos y tope de registros.
- Restauración de registros eliminados.
- Pantallas del back office.
- Descarga del comprobante (SPEC 143).

Cada una de estas cosas, cuando llegue, va en su propia spec.
