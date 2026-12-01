# SPEC 141 — Perfil del usuario: lectura, actualización e idioma

> **Estado:** Approved · **Depende de:** SPEC 02 (login y payload `user`), SPEC 04 (refresh), SPEC 05 (middleware de access token), SPEC 03 (catálogo i18n y `myapi_get_lang()`), SPEC 122 (parseo de entrada), SPEC 123 (`EndpointContractTest` y `ModuleContractTest`), SPEC 140 (el correo del comprobante lee `users.language`) · **Fecha:** 2026-12-01
>
> **Objetivo:** Exponer `GET` y `PUT /api/v1/users/me` para que el usuario autenticado lea su perfil y actualice nombres, apellidos, teléfono, cédula e idioma, con el idioma guardado en `users.language` y usado como respaldo de las respuestas de la API.

**Por qué existe esta spec:** cubre la fila "actualizar datos del usuario" del punto 4 de la hoja de tareas. Además da al usuario la forma de elegir su idioma desde la app, que la SPEC 140 dejó fuera: el correo del comprobante ya lee `users.language`, pero hoy nadie puede cambiarlo. Los datos de facturación por vivienda y la descarga del comprobante van en las SPEC 142 y 143.

---

## Alcance

**Dentro:**

- **`resources/user.resource.inc`** (nuevo):
  - `myapi_user_me_dispatch()`: exige access token y enruta `GET` y `PUT`; cualquier otro método devuelve 405.
  - `GET /api/v1/users/me`: devuelve el objeto `user` del usuario autenticado.
  - `PUT /api/v1/users/me`: actualización parcial de `first_name`, `last_name`, `phone`, `dni` y `language`.
    - Solo cambia las claves que llegan. Una clave desconocida, o un cuerpo sin ninguna clave editable, devuelve 422.
    - Valida cada campo según las reglas del modelo de datos; un valor inválido devuelve 422.
    - Si `dni` llega con un valor distinto del actual y otro usuario ya lo tiene, devuelve 409.
    - Guarda con `user_save()` y devuelve el objeto `user` actualizado con el mensaje `profile_updated`.
    - No revoca tokens.
    - Límite de intentos: 10 `PUT` por hora por usuario, cuenten o no como válidos. Al superarlo devuelve 429 con `too_many_attempts`.
- **`includes/myapi.user.inc`** (modificar):
  - `myapi_user_build_payload($account)`: el constructor del objeto `user`, movido desde `myapi_auth_build_user_payload()` y con la clave nueva `language`.
  - `myapi_user_language($account)`: devuelve `en` si `users.language` es `en`, y `es` en cualquier otro caso.
  - `myapi_user_dni_in_use($dni, $exclude_uid)`: dice si otro usuario tiene esa cédula.
- **`resources/auth.resource.inc`** (modificar): login y refresh usan `myapi_user_build_payload()`, así que su `user` gana la clave `language`. `myapi_auth_build_user_payload()` desaparece.
- **`includes/myapi.payment_receipt_issue.inc`** (modificar): `myapi_payment_receipt_issue_mail_lang()` delega en `myapi_user_language()`. El comportamiento no cambia.
- **`includes/myapi.i18n.inc`** y **`includes/myapi.auth.inc`** (modificar):
  - el middleware registra el idioma del usuario autenticado;
  - `myapi_get_lang()` resuelve `?lang` → `Accept-Language` → idioma del usuario → `es`.
  - Los errores anteriores a la autenticación (401) siguen resolviendo sin el idioma del usuario.
- **`includes/myapi.flood.inc`** (modificar): evento `myapi_profile_update` con sus dos variables y sus valores por defecto.
- **Catálogo i18n**: claves `profile_updated` y `dni_already_in_use`, en `es` y `en`. Las validaciones reutilizan las claves que ya existen.
- **`myapi.module`**: ruta `api/v1/users/me`. **`myapi.info`**: `files[] = resources/user.resource.inc`.
- **Tests**: `tests/unit/UserProfileEndpointTest.php` (nuevo) y los ajustes de `AuthUserPayloadTest`, `I18nTest`, `EndpointContractTest` y `ModuleContractTest`.
- **Docs**: `docs/user.md` (nuevo), `docs/auth.md` (clave `language` en `user`) y `docs/i18n.md` (precedencia nueva).

**Fuera de alcance (otras specs):**

- Cambiar el correo, la contraseña, el nombre de usuario o la foto (`picture` sigue en `null`).
- Validar el dígito verificador de la cédula o el RUC, y aceptar pasaportes.
- Unicidad de la cédula en el back office, y limpieza de las cédulas duplicadas que ya existan.
- Sincronizar el idioma con OneSignal: lo hace la app con su SDK.
- Traducir la bandeja de notificaciones y el PDF del comprobante.
- Datos de facturación por vivienda (SPEC 142) y descarga del comprobante (SPEC 143).
- Leer o editar el perfil de otro usuario (`/api/v1/users/%`).

La lista completa de temas aplazados del punto 4 está en `specs/_shared/pendientes-punto-4.md`.

---

## Modelo de datos

Esta spec no crea tablas ni campos. Lee y escribe la columna `users.language` y tres campos de perfil que ya existen en el bundle `user`.

### Correspondencia de claves

| Clave JSON | Origen en Drupal | Editable |
|---|---|---|
| `uid` | `users.uid` | no |
| `name` | `users.name` | no |
| `mail` | `users.mail` | no |
| `first_name` | `field_nombre` | sí |
| `last_name` | `field_apellidos` | sí |
| `dni` | `field_cedula` | sí |
| `phone` | `field_telefono` | sí |
| `language` | `users.language` | sí |
| `picture` | siempre `null` | no |
| `roles` | `users_roles` | no |

### Objeto `user`

Es el mismo en login, refresh, `GET` y `PUT /api/v1/users/me`:

```json
{
  "uid": 42,
  "name": "jperez",
  "mail": "jperez@example.com",
  "first_name": "Juan",
  "last_name": "Pérez",
  "dni": "1712345678",
  "phone": "+593 99 123 4567",
  "language": "es",
  "picture": null,
  "roles": [{ "name": "authenticated user", "uid": 2 }]
}
```

- `language` siempre vale `es` o `en`. Un valor vacío o distinto en `users.language` se devuelve como `es`.
- `GET` y `PUT` devuelven el objeto directamente en `data`, sin envoltorio `user`.

### Reglas de validación del `PUT`

Los valores de texto se recortan con `trim()` antes de validar.

| Clave | Regla | ¿Admite `null`? |
|---|---|---|
| `first_name` | Cadena de 1 a 128 caracteres, sin caracteres de control ni caracteres de 4 bytes en UTF-8 | no |
| `last_name` | Cadena de 1 a 128 caracteres, sin caracteres de control ni caracteres de 4 bytes en UTF-8 | no |
| `phone` | Cadena de 7 a 20 caracteres; solo dígitos, espacios, `+` y `-` | sí: borra el teléfono |
| `dni` | Cadena de exactamente 10 o 13 dígitos | no |
| `language` | Exactamente `es` o `en` | no |

### Errores del `PUT`

| HTTP | `error_code` | Cuándo |
|---|---|---|
| 401 | `missing_authorization` / `invalid_token` | Sin token o token inválido |
| 405 | `method_not_allowed` | Método distinto de `GET` o `PUT` |
| 409 | `dni_already_in_use` | `dni` distinto del actual y ya asignado a otro usuario |
| 422 | `invalid_field` (`@field`) | Clave desconocida, valor con tipo o formato inválido, o cuerpo sin claves editables |
| 422 | `field_too_short` / `field_too_long` (`@field`) | Longitud fuera de rango |
| 429 | `too_many_attempts` | Más de 10 `PUT` en una hora |
| 500 | `server_error` | `user_save()` lanza una excepción o devuelve `FALSE`; se registra en el watchdog |

- Los caracteres de control y los de 4 bytes en `first_name` y `last_name` devuelven `invalid_field`: los de control por decisión del usuario en la revisión, y los de 4 bytes porque las columnas son `utf8mb3` y `user_save()` fallaba con una `PDOException` (500 en HTML).
- La validación se detiene en el primer error, en el orden de la tabla de reglas.
- Si cualquier clave falla, no se guarda nada.

### Límite de intentos

- Evento de flood `myapi_profile_update`, identificado por el `uid`.
- Variables `myapi_flood_profile_update_limit` (por defecto 10) y `myapi_flood_profile_update_window` (por defecto 3600).
- Cada `PUT` autenticado registra un intento, antes de validar el cuerpo.

### Resolución del idioma de las respuestas

1. `?lang=es|en`.
2. `Accept-Language`, si empieza por `es` o `en`.
3. `users.language` del usuario autenticado, si la petición pasó el middleware.
4. `es`.

Un `PUT` que cambia `language` responde en el idioma que resulte de esta misma cadena con el valor nuevo ya guardado.

---

## Plan de implementación

1. **Mover el constructor del objeto `user`.**
   - Crear `myapi_user_language()` y `myapi_user_build_payload()` en `includes/myapi.user.inc`, con la clave `language`.
   - Login y refresh pasan a usar `myapi_user_build_payload()`; se borra `myapi_auth_build_user_payload()`.
   - `myapi_payment_receipt_issue_mail_lang()` delega en `myapi_user_language()`.
   - Ajustar `AuthUserPayloadTest` y actualizar `docs/auth.md`.
   - Verificar: `make test`, `make stan`; un login en local devuelve `user.language`.
2. **Ruta y `GET /api/v1/users/me`.**
   - Crear `resources/user.resource.inc` con `myapi_user_me_dispatch()` y la lectura.
   - Registrar la ruta en `myapi.module` y el archivo en `myapi.info`.
   - Crear `tests/unit/UserProfileEndpointTest.php` con los casos de `GET`, 401 y 405; añadir la ruta a `EndpointContractTest` y el archivo a `ModuleContractTest`.
   - Verificar: `make cc`, `make test`; `curl` con token devuelve el mismo objeto que el login.
3. **`PUT`: validación.**
   - Parsear el cuerpo y validar claves y valores según la tabla de reglas, sin guardar todavía: un cuerpo válido responde el perfil sin cambios.
   - Tests: clave desconocida, cuerpo vacío, y cada regla de cada campo en su límite inferior y superior.
   - Verificar: `make test`, `make stan`.
4. **`PUT`: guardado.**
   - Guardar con `user_save()` solo las claves recibidas; `phone: null` borra el valor.
   - Añadir la clave `profile_updated` al catálogo, en `es` y `en`.
   - Tests: actualización de una sola clave, de todas, y borrado del teléfono.
   - Verificar: `make test`; en local, un `PUT` cambia el perfil y `user/{uid}/edit` muestra los valores nuevos.
5. **Cédula repetida.**
   - Añadir `myapi_user_dni_in_use()` y la clave `dni_already_in_use`.
   - El `PUT` devuelve 409 cuando el `dni` cambia y otro usuario lo tiene.
   - Tests: cédula de otro usuario, la propia sin cambios, y una libre.
   - Verificar: `make test`.
6. **Límite de intentos.**
   - Añadir el evento `myapi_profile_update` con sus dos variables y sus valores por defecto en `includes/myapi.flood.inc`.
   - El `PUT` comprueba y registra el intento antes de validar.
   - Tests: el intento 11 dentro de la ventana devuelve 429.
   - Verificar: `make test`.
7. **Idioma del usuario como respaldo.**
   - `myapi_auth_require_access_token()` registra el idioma del usuario autenticado.
   - `myapi_get_lang()` lo consulta después de `Accept-Language` y antes de `es`.
   - El `PUT` que cambia `language` actualiza ese registro antes de responder.
   - Tests en `I18nTest`: los cuatro niveles de la cadena, y un 401 sin idioma de usuario.
   - Verificar: `make test`; en local, un usuario con `language = en` y sin `Accept-Language` recibe los mensajes en inglés.
8. **Documentación.**
   - Escribir `docs/user.md` con la plantilla de endpoint para `GET` y `PUT`.
   - Actualizar `docs/i18n.md` con la precedencia nueva.
   - Verificar: `make test`, `make stan`.

---

## Criterios de aceptación

Automáticos (`make test`, `make stan`):

- [x] `AuthUserPayloadTest`: el `user` de login y de refresh incluye `language`, y vale `es` cuando `users.language` está vacío.
- [x] `UserProfileEndpointTest`: `GET /api/v1/users/me` devuelve las diez claves del objeto `user` con los valores del usuario del token.
- [x] `UserProfileEndpointTest`: `GET` y `PUT` sin token devuelven 401; `POST` y `DELETE` devuelven 405.
- [x] `UserProfileEndpointTest`: un `PUT` con solo `phone` cambia el teléfono y deja intactas las otras cuatro claves editables.
- [x] `UserProfileEndpointTest`: un `PUT` con las cinco claves las cambia todas y responde 200 con el objeto actualizado y `message`.
- [x] `UserProfileEndpointTest`: `phone: null` borra el teléfono y el objeto devuelve `phone: null`.
- [x] `UserProfileEndpointTest`: una clave desconocida (`mail`, `name`, `roles`, `uid`) devuelve 422 y no guarda nada.
- [x] `UserProfileEndpointTest`: un cuerpo vacío o sin claves editables devuelve 422.
- [x] `UserProfileEndpointTest`: `first_name` vacío o de 129 caracteres devuelve 422; de 1 y de 128 se acepta.
- [x] `UserProfileEndpointTest`: `phone` de 6 o 21 caracteres, o con letras, devuelve 422.
- [x] `UserProfileEndpointTest`: `dni` de 9, 11 o 14 dígitos, o con letras, devuelve 422; de 10 y de 13 se acepta.
- [x] `UserProfileEndpointTest`: `language` distinto de `es` y `en` (por ejemplo `fr`, `EN`, `null`) devuelve 422.
- [x] `UserProfileEndpointTest`: un cuerpo con una clave válida y otra inválida devuelve 422 y no guarda ninguna.
- [x] `UserProfileEndpointTest`: un `dni` que ya tiene otro usuario devuelve 409 con `dni_already_in_use`.
- [x] `UserProfileEndpointTest`: enviar el `dni` propio sin cambios devuelve 200 aunque otro usuario tenga el mismo.
- [x] `UserProfileEndpointTest`: el `PUT` número 11 del mismo usuario dentro de la ventana devuelve 429.
- [x] `I18nTest`: `?lang` gana a `Accept-Language`, y `Accept-Language` gana al idioma del usuario.
- [x] `I18nTest`: sin `?lang` ni `Accept-Language`, un usuario autenticado con `language = en` recibe los mensajes en inglés.
- [x] `I18nTest`: un 401 sin `?lang` ni `Accept-Language` responde en español.
- [x] `EndpointContractTest` y `ModuleContractTest` pasan con la ruta y el archivo nuevos.
- [x] PHPStan sin errores nuevos.

Manuales en local (`make up`):

- [x] Tras un `PUT` con las cinco claves, `user/{uid}/edit` en el back office muestra los valores nuevos.
- [x] El access token y el refresh token usados antes del `PUT` siguen siendo válidos después.
- [x] Con `language = en` guardado, completar un pago de ese usuario y `make queue` deja en Mailpit el correo del comprobante en inglés. *(Verificado el 2026-12-01 con un pago "Completado" creado con `node_save()` como uid 1 y autor el usuario de prueba: comprobante 000008, asunto "Payment receipt No. 000008" y adjunto `receipt-000008.pdf`.)*
- [x] Guardar en el back office un usuario con una cédula repetida sigue funcionando sin error. *(Verificado el 2026-12-01 enviando el formulario `user/{uid}/edit` como uid 1 con una cédula que ya tenían otros usuarios.)*
- [x] Ningún `GET` ni `PUT` de esta spec deja `Warning`, `Notice` ni `Deprecated` en el watchdog.
- [x] `docs/user.md` documenta `GET` y `PUT` con la plantilla, `docs/auth.md` muestra `language` en `user` y `docs/i18n.md` describe los cuatro niveles.

---

## Decisiones

1. **Sí: dividir el punto 4 en tres specs (141 perfil, 142 datos de facturación, 143 descarga del comprobante).** Cada una toca un área distinta y tiene decisiones propias. Juntas no cabían en un objetivo de una frase.
2. **Sí: `GET /api/v1/users/me` además del `user` del login; no: solo el login.** La app refresca el perfil tras un `PUT` sin volver a iniciar sesión.
3. **Sí: `users/me`; no: `users/%`.** El usuario solo lee y edita su propio perfil, y sin id en la ruta no hay control de acceso que pueda fallar.
4. **Sí: `PUT` parcial; no: reemplazo completo ni `PATCH`.** La app manda solo lo que cambió, y el proyecto usa `PUT` para actualizar en todos sus recursos.
5. **Sí: una clave desconocida devuelve 422; no: ignorarla.** Un intento de cambiar `mail` o `roles` no debe parecer que funcionó.
6. **Sí: editables `first_name`, `last_name`, `phone`, `dni` y `language`; no: `mail`, contraseña, `name` ni foto.** El correo es identificador de login desde la SPEC 120 y necesita verificación; la contraseña necesita pedir la actual. Van en specs propias.
7. **Sí: `dni` de 10 o 13 dígitos, sin dígito verificador y sin pasaportes.** La validación del dígito sigue aplazada desde la SPEC 138 (decisión 15).
8. **Sí: `dni`, `first_name` y `last_name` no se pueden vaciar; `phone` sí.** El comprobante imprime los tres primeros cuando no hay datos de facturación.
9. **Sí: cédula repetida rechazada con 409 solo en el `PUT` de la app, y solo si el valor cambia; no: en el back office.** Decisión del usuario. Drupal no la exige única y puede haber duplicados en producción, así que quien ya tiene una cédula repetida puede seguir editando el resto de su perfil.
10. **Sí: límite de 10 `PUT` por hora por usuario; no: sin límite.** El 409 permite averiguar qué cédulas están registradas probando números, y el límite lo frena.
11. **Sí: todos los `PUT` cuentan para el límite; no: solo los que devuelven 409.** Es más simple, y 10 ediciones de perfil por hora sobran para un uso normal.
12. **Sí: idioma en `users.language`; no: un campo o una tabla nuevos.** El correo del comprobante ya lo lee de ahí (SPEC 140).
13. **Sí: solo `es` y `en`.** Son los dos idiomas del catálogo i18n.
14. **Sí: `?lang` → `Accept-Language` → idioma del usuario → `es`; no: el idioma del usuario por delante de `Accept-Language`.** Ningún endpoint actual cambia de comportamiento para las peticiones que ya mandan la cabecera.
15. **Sí: el backend no toca OneSignal.** El idioma de la push sigue al usuario de OneSignal (SPEC 140), y lo cambia la app con su SDK.
16. **Sí: guardar con `user_save()`; no: escribir directo en las tablas de campos.** Se disparan los hooks de Drupal y se invalidan las cachés de campos.
17. **Sí: el `PUT` no revoca tokens.** No cambia credenciales ni identificadores de login.
18. **Sí: mover el constructor del objeto `user` a `includes/myapi.user.inc`.** Lo usan dos recursos, `auth` y `user`, y un recurso no llama a funciones internas de otro (reglas 3 y 5 de `CLAUDE.md`).
19. **Sí: `GET` y `PUT` devuelven el objeto en `data`, sin envoltorio `user`.** El recurso es el usuario; el login lo envuelve porque devuelve además los tokens.
20. **Sí: los temas aplazados del punto 4 se anotan en `specs/_shared/pendientes-punto-4.md`.** La lista cruza las tres specs y el usuario la revisará después.

---

## Riesgos

| Riesgo | Mitigación |
|---|---|
| Dos `PUT` simultáneos con la misma cédula pasan los dos la comprobación, porque no hay índice único en la BD. | Riesgo aceptado: la ventana es de milisegundos y el resultado es el mismo estado que el back office ya permite. |
| El 409 revela qué cédulas están registradas. | Límite de 10 `PUT` por hora por usuario, y el endpoint exige token. |
| `user_save()` dispara Rules u otros hooks del sitio con efectos no previstos (correos, cambios de rol). | El criterio manual del watchdog lo cubre, y hay que revisar Mailpit tras el primer `PUT` en local antes de desplegar. |
| `myapi_get_lang()` guarda el idioma en una variable estática; si se llama antes del middleware, el idioma del usuario no se aplicaría. | El middleware invalida ese valor al registrar el idioma del usuario, y `I18nTest` cubre el caso. |
| Una versión antigua de la app falla al encontrar la clave nueva `language` en el `user` del login. | Es una clave añadida, no un cambio de las existentes. Confirmar con el equipo de Flutter que su modelo ignora claves desconocidas antes de desplegar. |
| Usuarios con `field_nombre` o `field_cedula` vacíos en producción. | El `GET` los devuelve como `null`, igual que el login. El `PUT` parcial no obliga a rellenarlos para cambiar otra clave. |
| El usuario cambia el idioma en la app pero la push sigue llegando en el anterior. | Queda documentado en `docs/user.md` que la app debe llamar también al SDK de OneSignal. |

---

## Lo que **no** está en esta spec

- Cambio de correo, contraseña, nombre de usuario o foto.
- Dígito verificador de la cédula o el RUC, y pasaportes.
- Unicidad de la cédula en el back office y limpieza de duplicados.
- Sincronización del idioma con OneSignal desde el backend.
- Traducción de la bandeja de notificaciones y del PDF.
- Datos de facturación por vivienda (SPEC 142).
- Descarga del comprobante (SPEC 143).
- Perfil de otros usuarios.

Cada una de estas cosas, cuando llegue, va en su propia spec.
