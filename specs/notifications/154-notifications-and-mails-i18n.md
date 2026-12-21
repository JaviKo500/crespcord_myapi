# SPEC 154 — Notificaciones y correos en español e inglés

> **Estado:** Approved · **Depende de:** SPEC 03 (catálogo i18n y `myapi_t()`), SPEC 25 (bandeja `myapi_notifications`), SPEC 27/30 (pago aprobado y anulado), SPEC 28 (alícuotas), SPEC 48/50 (reservas), SPEC 109 (notificaciones a proveedores), SPEC 140 (push con un texto por idioma, correo del comprobante), SPEC 141 (`users.language` y `myapi_user_language()`) · **Fecha:** 2026-12-21
>
> **Objetivo:** Que un usuario con la app en inglés reciba en inglés las push, la bandeja de notificaciones y los correos que hoy salen solo en español, sin cambiar el contrato de ningún endpoint.

**Por qué existe esta spec:** la app Flutter ya está internacionalizada (`es`/`en`). Envía `Accept-Language` en todas las peticiones, guarda el idioma en `users.language` con `PUT /api/v1/users/me` y registra el idioma en OneSignal con su SDK. Los mensajes de error ya salen traducidos. Lo que el usuario en inglés sigue viendo en español es lo que el servidor redacta por su cuenta: 18 de los 20 tipos de notificación, la push del chat y 14 correos. La SPEC 140 dejó hecho el mecanismo (push con dos textos, correo que lee `users.language`) y lo aplicó solo al comprobante de pago; esta spec lo extiende al resto.

---

## Alcance

**Dentro:**

- **Push en los dos idiomas** para los 18 tipos que hoy solo mandan español:
  - Pagos: `payment_approved`, `payment_cancelled` (`includes/myapi.payment_workflow.inc`).
  - Alícuotas: `receipt_sent`, `extra_fee_sent` (`includes/myapi.fee_notification.inc`).
  - Reservas: `reservation_created`, `reservation_cancelled` (`includes/myapi.reservation_notification.inc`).
  - Reclamos: `claim_created`, `claim_published`, `claim_transaction_created` (`includes/myapi.claim_notification.inc`).
  - Servicios: `service_request_open`, `service_request_direct`, `service_offer_received`, `service_offer_withdrawn`, `service_offer_accepted`, `service_offer_rejected`, `service_request_cancelled`, `service_request_rated`, `service_request_rejected` (`includes/myapi.service_request_notification.inc`).
- **Push del chat** (`resources/chat.resource.inc`, textos en `includes/myapi.chat.inc`): título y cuerpo en los dos idiomas. No tiene fila de bandeja.
- **Bandeja en los dos idiomas:**
  - `myapi_notifications` gana las columnas `title_en` y `body_en`.
  - `myapi_notification_create()` las rellena a partir de `title_i18n` / `body_i18n`.
  - `GET /api/v1/notifications` y la respuesta de marcar una como leída devuelven `title` y `body` en el idioma de la petición (`myapi_get_lang()`), con respaldo al español cuando la fila no tiene texto en inglés.
  - `payment_receipt_generated` (SPEC 140) ya pasa los dos textos, así que su fila gana el inglés sin tocar su código.
- **Correos al usuario final en su idioma** (14 claves), según `users.language` del destinatario:
  - Reservas: `reservation_created_user`, `reservation_cancelled_user`.
  - Reclamos: `claim_created_requester`, `claim_published_neighbour`, `claim_transaction_requester`, `claim_transaction_neighbour`.
  - Servicios: `service_request_provider`, `service_request_offer_resident`, `service_request_offer_withdrawn_resident`, `service_request_offer_accepted_provider`, `service_request_offer_rejected_provider`, `service_request_cancelled_provider`, `service_request_rated_provider`, `service_request_rejected_resident`.
- **Catálogo i18n** (`includes/myapi.i18n.inc`): claves nuevas para todos esos textos, en `es` y `en`. Los textos en español no cambian ni una letra.
- **`myapi.install`**: columnas nuevas en `hook_schema()` y `myapi_update_7058()`.
- **Tests**: ampliar los de notificaciones, correo y bandeja (ver criterios).
- **Docs**: `docs/notification.md`, `docs/i18n.md` y los `docs/*-notifications.md` de cada dominio.

**Fuera de alcance (otras specs):**

- Correos a administradores y operadores del back office (las 9 claves `*_admin`): siguen en español.
- Notificación `bulletin`: el texto lo escribe el administrador en un solo idioma.
- Contenido escrito por personas o por el administrador que viaja dentro de los textos: nombres de áreas, categorías, viviendas y proveedores, asuntos, comentarios, motivos.
- Textos de timeline que el servidor guarda ya redactados (`includes/myapi.service_transaction.inc`, `includes/myapi.service_offer.inc`).
- PDF del comprobante de pago.
- Estados y catálogos que la app compara como texto en español (`Completado`, `Enviado`, `efectivo`, `category_name`…): no se tocan.
- Traducir las filas de bandeja que ya existen.
- Poner al día la tabla completa de claves de `docs/i18n.md` (solo se añaden las de esta spec).
- Mensajes de `watchdog`.

---

## Modelo de datos

### Columnas nuevas en `myapi_notifications`

| Columna | Tipo | Nulo | Contenido |
|---|---|---|---|
| `title_en` | `varchar(255)` | sí | Título en inglés. `NULL` cuando el origen no tiene texto en inglés. |
| `body_en` | `text` | sí | Cuerpo en inglés. `NULL` en el mismo caso. |

- `title` y `body` siguen guardando el español y siguen siendo la fuente cuando no hay inglés.
- Sin índices: la bandeja se consulta siempre por `uid`.
- Las filas anteriores al despliegue quedan con `NULL` y se sirven en español.

### `myapi_notification_create()`

| Parámetros recibidos | `title` / `body` | `title_en` / `body_en` | Push |
|---|---|---|---|
| Solo `title` / `body` (boletín) | tal cual | `NULL` | el mismo texto en los dos idiomas |
| `title_i18n` / `body_i18n` | `['es']` | `['en']` | un texto por idioma |

- Con `title_i18n` presente, `title` deja de ser obligatorio: se toma de `title_i18n['es']`. Lo mismo para `body`.
- Si a `*_i18n` le falta un idioma, la columna de ese idioma usa el otro, igual que ya hace `myapi_onesignal_localize()` para la push.

### Lectura de la bandeja

`myapi_notification_build_item()` elige por `myapi_get_lang()`:

| Idioma de la petición | `title` devuelto | `body` devuelto |
|---|---|---|
| `es` | `title` | `body` |
| `en` | `title_en` si no es `NULL` ni vacío; si no, `title` | `body_en` si no es `NULL`; si no, `body` |

La forma de la respuesta no cambia: mismas claves, mismos tipos.

### Claves del catálogo

- Push y bandeja: `<tipo>_push_title` y `<tipo>_push_body`, siguiendo el precedente `payment_receipt_push_title`. Las variantes de un mismo tipo llevan sufijo (`reservation_cancelled_push_body_reason`).
- Correos: `<clave_de_correo>_mail_subject`, `_mail_intro`, `_mail_label_<campo>`, `_mail_footer`, siguiendo `payment_receipt_mail_*`.
- Fragmentos compartidos (estados de reclamo, «reclamo»/«requerimiento», «(+1 día)», «2 imágenes, 1 documento», «Motivo:», «Referencia:»): una clave cada uno, usada por push y correo.
- Marcadores con `@nombre`, sustituidos por `strtr()` como el resto del catálogo.

### Idioma de cada canal

| Canal | Quién decide el idioma |
|---|---|
| Push | OneSignal, según el idioma que la app registró para ese usuario. El back manda los dos textos. |
| Bandeja | La petición: `?lang` → `Accept-Language` → `users.language` → `es`. |
| Correo | `users.language` del destinatario, leído al encolar y enviado en `$params['lang']`. |

### Formatos que no dependen del idioma

- Fechas: `d/m/Y` y `d/m/Y H:i` en los dos idiomas.
- Importes: `number_format($valor, 2)` en los dos idiomas.

---

## Plan de implementación

1. **Bandeja bilingüe.**
   - Añadir `title_en` y `body_en` a `hook_schema()` y crear `myapi_update_7058()`.
   - `myapi_notification_create()` rellena las cuatro columnas según la tabla de arriba.
   - `myapi_notification_build_item()` y las dos consultas que lo alimentan (lista y marcar como leída) leen las columnas nuevas y eligen por idioma.
   - Tests: `NotificationEndpointTest` (es, en, y fila sin inglés) y un test de `myapi_notification_create()` con y sin `*_i18n`.
   - Verificar: `make updb`, `make test`, `make stan`; en local, un comprobante nuevo se lee en inglés con `Accept-Language: en` y uno antiguo sigue en español.
2. **Ayudante de textos en dos idiomas.**
   - En `includes/myapi.i18n.inc`, `myapi_t_all($key, $replacements)` devuelve `['es' => ..., 'en' => ...]`. Acepta reemplazos distintos por idioma para los fragmentos que también se traducen.
   - `myapi_payment_receipt_issue_push_texts()` pasa a usarlo.
   - Tests en `I18nTest`.
   - Verificar: `make test`.
3. **Pagos y alícuotas.**
   - Mover a catálogo los textos de `payment_approved`, `payment_cancelled`, `receipt_sent` y `extra_fee_sent`, y pasar `title_i18n` / `body_i18n`.
   - Tests: el español queda idéntico byte a byte; el inglés existe y lleva los mismos datos.
   - Verificar: `make test`; en local, aprobar un pago deja la fila con las cuatro columnas.
4. **Reservas: push y bandeja.**
   - `myapi_reservation_notification_body()` y `myapi_reservation_schedule_label()` reciben `$lang`.
   - Tests: `ReservationNotificationBodyTest` y `ReservationNotificationTest` con los dos idiomas, incluidas la reserva nocturna y la cancelación con motivo.
   - Verificar: `make test`.
5. **Reclamos: push y bandeja.**
   - Las funciones `myapi_claim_*_push_title()` / `_push_body()` y las etiquetas que usan (`myapi_claim_type_noun()`, `myapi_claim_type_label()`, `myapi_claim_status_label()`, `myapi_claim_attachment_label()`, `myapi_claim_visibility_label()`) reciben `$lang` y dejan de usar `t()`.
   - `myapi_claim_notify_inbox()` acepta los textos en los dos idiomas.
   - Tests: `ClaimNotificationTest`.
   - Verificar: `make test`.
6. **Servicios: push y bandeja.**
   - Las funciones `*_push_title()` / `*_push_body()` de los nueve tipos reciben `$lang`; los nueve `myapi_notification_create()` pasan `*_i18n`.
   - Tests: `ServiceRequestNotificationTest`.
   - Verificar: `make test`.
7. **Push del chat.**
   - `myapi_chat_message_push_title()` y `myapi_chat_message_push_body()` reciben `$lang`; `myapi_onesignal_send()` recibe los dos textos.
   - Tests: `ChatNotifyTest`.
   - Verificar: `make test`.
8. **Correos: idioma del destinatario.**
   - Cada punto que encola una de las 14 claves añade `$params['lang'] = myapi_user_language($account)`.
   - La fila de reserva (`myapi_reservation_notification_row()`) gana el idioma del solicitante, porque ese correo se encola sin cargar la cuenta.
   - Los parámetros que hoy viajan ya redactados (estado, «reclamo»/«requerimiento», duración, horario) se resuelven en el idioma de cada destinatario.
   - Un ítem sin `lang` (encolado antes del despliegue) se formatea en español.
   - Verificar: `make test`.
9. **Correos: plantillas.**
   - Los formateadores de las 14 claves leen `$params['lang']` y sacan asunto, textos y etiquetas del catálogo; el HTML lleva `lang` correcto.
   - Las 9 plantillas `*_admin` no cambian.
   - Tests: `MailTemplatesTest` con los dos idiomas por clave, y que una clave `*_admin` ignora `lang`.
   - Verificar: `make test`; en local, con un usuario en `en`, `make queue` deja en Mailpit cada correo en inglés.
10. **Documentación.**
    - `docs/notification.md`: columnas nuevas, regla de idioma de la bandeja y lista de tipos bilingües.
    - `docs/i18n.md`: claves nuevas y la tabla «idioma de cada canal».
    - `docs/claim-notifications.md`, `docs/reservation-notifications.md`, `docs/service-request-notifications.md`: textos en inglés.
    - Verificar: `make test`, `make stan`.

---

## Criterios de aceptación

Automáticos (`make test`, `make stan`):

- [ ] `myapi_notification_create()` con `*_i18n` guarda español en `title`/`body` e inglés en `title_en`/`body_en`; sin `*_i18n` deja las dos columnas nuevas en `NULL`.
- [ ] `NotificationEndpointTest`: con `Accept-Language: en` la lista y la respuesta de marcar como leída devuelven el texto en inglés; con `es` o sin cabecera, el español.
- [ ] `NotificationEndpointTest`: una fila con `title_en` `NULL` se devuelve en español aunque la petición sea en inglés.
- [ ] `NotificationEndpointTest`: la respuesta tiene exactamente las mismas claves que antes de esta spec.
- [ ] Para cada uno de los 18 tipos, el ítem encolado para OneSignal lleva `title` y `body` como `['es' => ..., 'en' => ...]`, los dos no vacíos y distintos entre sí.
- [ ] Para cada uno de los 18 tipos, el texto en español es idéntico byte a byte al de antes (los tests existentes pasan sin tocar sus cadenas esperadas).
- [ ] `ReservationNotificationBodyTest`: la reserva nocturna lleva el marcador de día siguiente en cada idioma, y la cancelación con motivo añade su cuarta línea en los dos.
- [ ] `ClaimNotificationTest`: un estado desconocido degrada al título genérico en los dos idiomas, sin `Notice`.
- [ ] `ChatNotifyTest`: la push del chat lleva los dos idiomas y conserva `collapse_id`, `thread_id` y `ttl`.
- [ ] `MailTemplatesTest`: cada una de las 14 claves produce asunto y cuerpo en inglés con `lang = en`, y en español con `lang = es` o sin `lang`.
- [ ] `MailTemplatesTest`: una clave `*_admin` produce el mismo correo con `lang = en` que sin él.
- [ ] `I18nTest`: todas las claves nuevas existen en `es` y en `en`, y `myapi_t_all()` devuelve los dos idiomas.
- [ ] PHPStan sin errores nuevos.

Manuales en local (`make up`):

- [ ] `make updb` crea las dos columnas y no modifica ninguna fila existente.
- [ ] Con un usuario en `en`: aprobar un pago, crear y cancelar una reserva, mover un reclamo de estado y enviar una oferta dejan cada uno una fila con texto en inglés en `GET /api/v1/notifications`.
- [ ] El mismo usuario, tras cambiar la app a español, ve esas mismas filas en español.
- [ ] `make queue` con un destinatario en `en` y otro en `es` del mismo evento deja en Mailpit un correo en cada idioma.
- [ ] Un correo `*_admin` del mismo evento llega en español.
- [ ] En un dispositivo de prueba con la app en inglés, la push de un pago aprobado llega en inglés.
- [ ] Ningún disparador deja `Warning`, `Notice` ni `Deprecated` en el watchdog.
- [ ] Los textos en inglés están revisados por el usuario en la tabla de `docs/i18n.md`.

---

## Decisiones

1. **Sí: una sola spec para push, bandeja y correos; no: tres.** Los tres canales comparten los mismos textos y fragmentos; separarlos obligaría a tocar cada disparador tres veces.
2. **Sí: guardar los dos textos en la fila (`title_en`, `body_en`); no: guardar clave + parámetros y traducir al leer.** Los cuerpos se componen con líneas condicionales, recortes y etiquetas calculadas en el momento del evento. Traducir al leer obligaría a la bandeja a conocer la lógica de los 20 tipos y a versionar los parámetros.
3. **Sí: dos columnas nuevas; no: una fila por idioma ni una columna JSON.** `is_read`, el contador de no leídas y la paginación siguen siendo por fila, y MariaDB 10.6 con `db_select()` no gana nada con JSON.
4. **Sí: la bandeja sigue el idioma de la petición; no: el idioma del usuario en el momento del evento.** La app manda siempre `Accept-Language`, y así un cambio de idioma se refleja también en las notificaciones ya recibidas.
5. **Sí: las filas antiguas se quedan en español; no: traducirlas con una migración.** Reconstruir el texto exige datos que pueden haber cambiado o desaparecido.
6. **Sí: la push manda siempre los dos idiomas; no: elegir uno por destinatario en el back.** Es el mecanismo de la SPEC 140: OneSignal elige, y un envío a muchos destinatarios sigue siendo una sola llamada.
7. **Sí: el correo usa `users.language` leído al encolar; no: al enviar.** Los parámetros ya viajan resueltos al encolar (criterio de la SPEC 48); el idioma es uno más.
8. **Sí: `includes/myapi.mail_queue.inc` no cambia.** El idioma viaja en `$params['lang']`, como en el correo del comprobante; el `language_default()` de `drupal_mail()` no interviene en los textos.
9. **Sí: los correos `*_admin` siguen en español.** Son para operadores del back office, que está solo en español.
10. **Sí: el boletín no se traduce.** Es texto del administrador y no hay campo por idioma.
11. **Sí: nombres, asuntos, comentarios y motivos viajan tal como están guardados.** Solo se traduce lo que redacta el servidor.
12. **Sí: fechas `d/m/Y` e importes con el mismo formato en los dos idiomas.** Los usuarios están en Ecuador; `m/d/Y` en inglés haría ambigua la misma fecha según el idioma.
13. **Sí: los textos pasan al catálogo de `myapi_t()` y dejan de usar `t()` de Drupal.** `t()` traduce según el idioma del sitio, no según el destinatario, y el catálogo es la única fuente de textos del API (SPEC 03).
14. **Sí: el español no cambia ni una letra.** Los tests actuales comparan cadenas exactas y sirven de red de seguridad.
15. **Sí: el inglés se redacta durante la implementación y lo revisa el usuario en `docs/i18n.md`.** Son unas 150 claves; fijarlas aquí duplicaría el catálogo.
16. **Sí: el contrato de `GET /api/v1/notifications` no cambia.** La app no necesita ninguna versión nueva para beneficiarse.

---

## Riesgos

| Riesgo | Mitigación |
|---|---|
| Un texto en español cambia sin querer al moverlo al catálogo. | Los tests existentes comparan cadenas exactas y deben pasar sin editar lo esperado. |
| Ítems de la cola de push o de correo encolados antes del despliegue. | El worker de push ya acepta cadena o mapa; un correo sin `lang` sale en español. |
| `ALTER TABLE` sobre `myapi_notifications` en producción con la tabla en uso. | Son dos columnas anulables sin valor por defecto ni índice; ejecutar `drush updb` en una ventana de poco uso y con snapshot previo. |
| El cuerpo en inglés supera el recorte de 200 caracteres de la push donde el español no. | El recorte ya es por idioma (SPEC 140); un test por tipo con los valores más largos. |
| La push llega en un idioma distinto al de la bandeja. | Ocurre solo si la app no llamó a `setLanguage` de OneSignal; queda documentado en `docs/notification.md`. |
| El catálogo de `myapi_t()` crece en unas 300 líneas dentro de una sola función. | Aceptado en esta spec; partir el catálogo por dominio es una refactorización aparte. |
| Un fragmento traducido se concatena en un orden que no funciona en inglés («Tu @noun pasó a…»). | Las frases completas son claves propias con marcadores; solo se reutilizan como fragmento las etiquetas sueltas. |
| El correo de reserva se encola sin cuenta cargada y no conoce el idioma. | La fila de reserva incorpora el idioma del solicitante (paso 8), con `es` cuando no hay cuenta. |

---

## Lo que **no** está en esta spec

- Correos a administradores y back office en inglés.
- Boletines en dos idiomas.
- Traducción de contenido de catálogo o escrito por personas.
- Textos de timeline guardados ya redactados.
- PDF del comprobante en inglés.
- Claves estables para los estados que la app compara en español.
- Traducción retroactiva de la bandeja.
- Puesta al día completa de `docs/i18n.md`.

Cada una de estas cosas, cuando llegue, va en su propia spec.
