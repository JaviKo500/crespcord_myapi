# SPEC 140 — Emisión del comprobante de pago al completar el pago

> **Estado:** Implemented · **Depende de:** SPEC 138 (modelo de comprobantes), SPEC 139 (PDF del comprobante), SPEC 27 (disparadores y destinatarios de "Pago aprobado"), SPEC 22 (verificación del pago), SPEC 25 (notificaciones y push), SPEC 03 (catálogo i18n) · **Fecha:** 2026-12-01
>
> **Objetivo:** Cuando un pago pasa a "Completado", reservar el número del comprobante, generar el PDF en una cola, guardarlo como archivo privado y avisar al pagador con un correo con el PDF adjunto y una push con el código del comprobante, ambos en español o inglés.

**Por qué existe esta spec:** cubre el punto 3 de la hoja de tareas: lógica de emisión, almacenamiento del PDF y envío por correo. Además, el usuario pide una push que avise de que el comprobante se generó. La spec 138 obliga a generar el PDF después del commit, y los disparadores de la spec 27 corren dentro de la transacción de `node_save()`. Por eso la emisión se parte en dos: en el hook se reserva el número y en una cola se genera el PDF. La descarga y su aparición en el detalle del pago de la app son del punto 4.

---

## Alcance

**Dentro:**

- **`includes/myapi.payment_receipt_issue.inc`** (nuevo):
  - `myapi_payment_receipt_issue($node)`: se ejecuta dentro de la transacción de `node_save()`.
    - Si el pago ya tiene alguna fila en `myapi_payment_receipts`, no hace nada.
    - Si no, resuelve vivienda, condominio y pagador, reserva el número y crea el código de seguridad. El uid del pagador se guarda en la fila (`payer_uid`).
    - Inserta la fila `pending` con su `billing_snapshot` y encola el ítem en `myapi_payment_receipt`.
    - Nunca lanza: un error se registra en el watchdog y el pago se completa igual.
  - `myapi_payment_receipt_queue_worker($item)`: genera el PDF con `myapi_payment_receipt_pdf_render()` y lo guarda como archivo privado gestionado.
    - Rellena `pdf_fid` y pasa la fila a `generated`.
    - Después encola el correo y crea la notificación con su push.
    - Si falla, la fila pasa a `failed` y el ítem se aparca en la cola `myapi_payment_receipt_retry` hasta el siguiente cron, hasta 3 intentos, uno por cron.
  - Funciones auxiliares para resolver el pagador, armar `billing_snapshot`, construir la ruta del archivo y armar los textos.
- **`includes/myapi.payment_receipt.inc`** (modificar): `myapi_payment_receipt_billing_snapshot($uid, $unit_nid)`.
  - Usa el registro `active` de `myapi_receipt_billing_data` si existe.
  - Si no, arma el snapshot desde el perfil del usuario y `billing_data_id` queda en `NULL`.
  - Es el mapeo que hoy vive dentro de `receipt-pdf-preview.sh`.
- **`includes/myapi.payment_workflow.inc`** (modificar): `myapi_payment_apply_verification()` llama a `myapi_payment_receipt_issue($node)` junto a `myapi_payment_notify_approved($node)`.
- **`myapi.module`** (modificar):
  - Llama a `myapi_payment_receipt_issue($node)` en las otras dos ramas que ya notifican "Pago aprobado": la creación directa en "Completado" (`hook_node_insert`) y "Nuevo" → "Completado" (`hook_node_update`).
  - Registra la cola `myapi_payment_receipt` en `hook_cron_queue_info()`.
  - Añade la clave `payment_receipt` en `myapi_mail()`.
- **`includes/myapi.mail.inc`** (modificar): formateador del correo `payment_receipt`.
  - Usa la plantilla común con logo, en `es` o `en`.
  - Adjunta el PDF leyendo el archivo por `fid` en el momento del envío, con `params['attachments']` del módulo `smtp`.
- **`includes/myapi.notification.inc`** (modificar):
  - Constante `MYAPI_NOTIFICATION_TYPE_PAYMENT_RECEIPT_GENERATED` (`payment_receipt_generated`).
  - `myapi_notification_create()` acepta `title_i18n` / `body_i18n` (`['es' => …, 'en' => …]`), que son opcionales. En la bandeja se guarda el texto `es` y en la push viajan los dos.
- **`includes/myapi.onesignal.inc`** (modificar): el worker y `myapi_onesignal_send()` aceptan un título y un cuerpo por idioma. Si llega una cadena, se usa como hasta ahora en `en` y `es`.
- **`includes/myapi.i18n.inc`** (modificar): claves de catálogo para el asunto y el cuerpo del correo y para el título y el cuerpo de la push, en `es` y `en`.
- **`myapi.info`** (modificar): `files[] = includes/myapi.payment_receipt_issue.inc`.
- **`scripts/local/receipt-pdf-preview.sh`** (modificar): usa `myapi_payment_receipt_billing_snapshot()` en lugar de su mapeo propio.
- **`Makefile`** (modificar): `make queue` también vacía `myapi_payment_receipt`. Su `queue-run` libera antes los reintentos aparcados.
- **`myapi.module`**, `hook_cron_queue_info()`: libera los reintentos aparcados. Tanto el cron como `drush queue-run` invocan ese hook antes de procesar, así que basta una línea `queue-run` en el crontab. Es un efecto lateral en un hook de descripción, aceptado a propósito.
- **`myapi.install`** (modificar): columna `payer_uid` en `myapi_payment_receipts` (`hook_schema()` y `myapi_update_7054()`).
- **`tests/unit/PaymentReceiptIssueTest.php`** (nuevo), los stubs que necesite y la actualización de `ModuleContractTest`.
- **Documentación:**
  - `docs/payment-receipt-issue.md` (nuevo);
  - sección nueva en `docs/payment-workflow.md`;
  - tipo nuevo en `docs/notification.md`.

**Reglas de negocio:**

- **Disparadores:** los tres de la spec 27. No se emite si el pago no tiene vivienda o si la vivienda no tiene condominio; queda un aviso en el watchdog.
- **Idempotencia:** un pago con cualquier fila en `myapi_payment_receipts` no vuelve a emitir.
- **Pagador:** el menor uid de `myapi_payment_notify_recipients()`. Es el autor o, si el autor es `administrator`, el ocupante con menor uid. Se resuelve una sola vez, al emitir, y se guarda en `payer_uid`. El worker usa ese uid y no lo vuelve a resolver.
- **Correo:**
  - va al `email` del snapshot y, si está vacío, al correo de la cuenta de `payer_uid`;
  - solo lo recibe el pagador.
- **Push y bandeja:**
  - van a todos los uids de `myapi_payment_notify_recipients()`;
  - el deep link es `target = payment` con el `nid` del pago;
  - el código que se muestra es `{condominium_nid}-{number}`, nunca el `security_code`.
- **Idioma del correo:** `en` si `$account->language` de `payer_uid` es `en`; si no, `es`.
- **Idioma de la push:** la push lleva `es` y `en`, y OneSignal elige según el idioma **del usuario en OneSignal**, no el de cada dispositivo. Con el SDK v5 el idioma es una sola propiedad por usuario, compartida por todas sus suscripciones, y la fija el último dispositivo que abre sesión o la app con `OneSignal.User.setLanguage()`. Un idioma distinto de `es`/`en` cae en `en`.
- **Bandeja:** el texto se guarda en español.
- **PDF:** solo en español (spec 139).
- **Ruta del archivo:** `private://payment_receipts/{condominium_nid}/{Y}/{m}/receipt-{number}-v{version}.pdf`, donde `{Y}/{m}` es la fecha de emisión.
  - Es un `file_managed` con `status = 1` y `file_usage` (`myapi`, `node`, `payment_nid`).
  - Sin acceso por URL hasta el punto 4.

**Fuera de alcance (otras specs):**

- Endpoint de descarga, campo `receipt` en `GET /api/v1/payments/%` y acceso en `hook_file_download` (punto 4).
- Endpoints de datos de facturación y de datos del usuario (punto 4).
- Regenerar un comprobante (versión 2 o posterior) y anularlo con estado `voided` cuando se anula el pago.
- Backfill de los pagos que ya estaban "Completado" antes del despliegue.
- Traducir la bandeja según `Accept-Language`.
- PDF en inglés.
- Una forma de que el usuario elija su idioma desde la app.
- Reintento manual de un comprobante `failed` desde el back office.

---

## Modelo de datos

Esta spec no crea tablas. Añade la columna `payer_uid` (int unsigned, nula) a `myapi_payment_receipts` (SPEC 138) con `myapi_update_7054()`. Escribe en esa tabla, en `file_managed` / `file_usage`, en `myapi_notifications` y en cuatro colas: la del comprobante, su cola de espera de reintentos, la de correo y la de OneSignal.

### Ciclo de vida de una fila

```
 hook (dentro de node_save)            cola myapi_payment_receipt (cron)
 ──────────────────────────            ─────────────────────────────────
 payer_uid + snapshot
 next_number() + security_code()
 INSERT status = pending  ───────►  render PDF ─┬─ ok ──► file_save_data → pdf_fid
 encola {receipt_id, attempts: 0}               │         status = generated
                                                │         encola correo + notificación
                                                └─ error ► status = failed
                                                           attempts < 3 → se aparca hasta
                                                             el siguiente cron
                                                           attempts = 3 → watchdog error
```

- La pasada siguiente devuelve los ítems aparcados a `myapi_payment_receipt` en `hook_cron_queue_info()`, antes de procesar. Esa pasada puede ser el cron general o `drush queue-run`.
- Normalmente, cada intento ocurre en una pasada distinta. Excepción aceptada: en producción, si el `queue-run` de correo o de push libera los aparcados mientras el de comprobantes sigue procesando otros ítems, este puede hacer dos intentos en el mismo minuto. El total sigue siendo 3.

- Un reintento sobre una fila `failed` reutiliza el número y el `security_code`. Solo regenera el PDF.
- Si el PDF ya se guardó y lo que falla es lo posterior, la fila no vuelve a `failed`. El correo y la push tienen sus propias colas y reintentos.

### Ítem de la cola `myapi_payment_receipt`

```php
['receipt_id' => 812, 'attempts' => 0]
```

### Correo: clave `payment_receipt` en `myapi_mail_queue_enqueue()`

```php
[
  'lang'         => 'es',                 // 'es' | 'en'
  'receipt_fid'  => 5531,                 // el adjunto se lee al enviar
  'filename'     => 'comprobante-000277.pdf',  // en inglés: 'receipt-000277.pdf'
  'number'       => '000277',
  'code'         => '42-277',
  'reference'    => '000123',
  'amount'       => '125.50',
  'date'         => '03/07/2026',
  'condominium'  => 'Condominio Galicia',
  'payer_name'   => 'Ana Muñoz Peñafiel',
]
```

Si al enviar el archivo ya no existe, el correo no se envía y queda un error en el watchdog.

### Notificación: `myapi_notification_create()`

| Clave | Valor |
|---|---|
| `source_type` | `payment` |
| `source_nid` | `nid` del pago |
| `type` | `payment_receipt_generated` |
| `title` / `body` | texto `es` (lo que guarda la bandeja) |
| `title_i18n` / `body_i18n` | `['es' => …, 'en' => …]` (solo push) |
| `deep_link_target` / `deep_link_id` | `payment` / `nid` del pago |
| `condominium_id` / `unit_id` | los del comprobante |
| `uids` | `myapi_payment_notify_recipients($node, $unit_id)` |

### Claves del catálogo i18n

| Clave | `es` | `en` |
|---|---|---|
| `payment_receipt_push_title` | Comprobante N.º @number generado | Receipt No. @number generated |
| `payment_receipt_push_body` | Tu comprobante de pago (Ref. @ref) ya está disponible. Código: @code. | Your payment receipt (Ref. @ref) is now available. Code: @code. |
| `payment_receipt_mail_subject` | Comprobante de pago N.º @number | Payment receipt No. @number |
| `payment_receipt_mail_heading` | Tu comprobante de pago | Your payment receipt |
| `payment_receipt_mail_intro` | Hola @name, adjuntamos el comprobante de tu pago en @condominium. | Hello @name, please find attached the receipt for your payment at @condominium. |
| `payment_receipt_mail_intro_anonymous` | Hola, adjuntamos el comprobante de tu pago en @condominium. | Hello, please find attached the receipt for your payment at @condominium. |
| `payment_receipt_mail_footer` | Conserve este documento como respaldo de su pago. | Keep this document as proof of your payment. |

- El correo muestra las líneas Referencia, Valor (`$125.50`), Fecha de pago y Código. Sus etiquetas también son claves del catálogo.
- `@number` siempre se rellena a 6 dígitos.
- Si el nombre del pagador queda vacío, el correo usa `payment_receipt_mail_intro_anonymous`, nunca `users.name`. Decisión del usuario tras la revisión.

### Payload de la push (OneSignal)

```php
'headings' => ['es' => 'Comprobante N.º 000277 generado', 'en' => 'Receipt No. 000277 generated'],
'contents' => ['es' => 'Tu comprobante de pago (Ref. 000123) ya está disponible. Código: 42-277.',
               'en' => 'Your payment receipt (Ref. 000123) is now available. Code: 42-277.'],
'data'     => ['target' => 'payment', 'id' => 9876, 'notification_type' => 'payment_receipt_generated', …],
```

Un ítem antiguo de la cola, con `title`/`body` en cadena, sigue enviándose igual: el mismo texto en `en` y `es`.

### `billing_snapshot` sin datos de facturación

| Clave | Origen si no hay fila `active` |
|---|---|
| `first_name` / `last_name` / `document_number` / `phone` | `myapi_user_fetch_profile_fields($uid)` |
| `email` | `$account->mail` |
| `address` | `''` |

---

## Plan de implementación

1. **Snapshot compartido.**
   - Añadir `myapi_payment_receipt_billing_snapshot($uid, $unit_nid)` a `includes/myapi.payment_receipt.inc`.
   - Cambiar `scripts/local/receipt-pdf-preview.sh` para que la use.
   - Tests: con una fila `active`, usa esa fila y devuelve su `billing_data_id`. Sin fila, lee el perfil y devuelve `billing_data_id = NULL`. Siempre trae las seis claves como `string`.
   - Verificar: `make test`, `make stan`; el script de vista previa sigue generando el PDF.
2. **Push por idioma.**
   - `myapi_onesignal_send()` y su worker aceptan `title`/`body` como cadena o como `['es' => …, 'en' => …]`.
   - `myapi_notification_create()` acepta `title_i18n`/`body_i18n` y los pasa al ítem de la cola.
   - Tests: con una cadena, el payload lleva el mismo texto en `en` y `es`, como hasta ahora. Con un array, cada idioma lleva el suyo, y la bandeja guarda `title`/`body`.
   - Verificar: `make test`; una notificación de boletín se sigue enviando igual.
3. **Catálogo.**
   - Añadir las claves `payment_receipt_*` en `es` y `en` a `includes/myapi.i18n.inc`.
   - Añadir la constante `MYAPI_NOTIFICATION_TYPE_PAYMENT_RECEIPT_GENERATED`.
   - Verificar: `make test`.
4. **Emisión en el hook.**
   - Crear `includes/myapi.payment_receipt_issue.inc` con `myapi_payment_receipt_issue($node)` y registrarlo en `myapi.info`.
   - Reglas que aplica:
     - idempotencia;
     - resolución de vivienda, condominio y pagador;
     - `next_number()`;
     - `security_code` con hasta 3 reintentos si choca con el índice único;
     - `INSERT pending` y encolado;
     - `try/catch` que registra el error y nunca lanza.
   - Todavía no se engancha a ningún disparador.
   - Tests: inserta una fila `pending` con número y snapshot correctos; un segundo llamado no inserta nada; sin vivienda o sin condominio no inserta y avisa; con un autor admin y dos ocupantes, el pagador es el menor uid; una excepción interna no se propaga.
   - Verificar: `make test`, `make stan`, `make cc`.
5. **Worker del PDF.**
   - Añadir `myapi_payment_receipt_queue_worker($item)`: render, `file_prepare_directory()` y `file_save_data()` en la ruta privada, `file_usage_add()`, `pdf_fid` y `generated`. Si falla, `failed` y reintento en el siguiente cron, hasta 3 intentos.
   - Registrar la cola en `hook_cron_queue_info()` y en `make queue`.
   - Todavía no envía correo ni push.
   - Tests: si va bien, la fila queda `generated` con `pdf_fid`. Si el render falla, queda `failed` con `attempts + 1` aparcado para el siguiente cron. Al tercer fallo no se reencola.
   - Verificar: llamar a `issue()` con `drush php-eval` sobre un pago local y ejecutar `make queue`. El archivo existe en `private://payment_receipts/…` y abre como PDF.
6. **Correo.**
   - Añadir la clave `payment_receipt` en `myapi_mail()` y su formateador en `includes/myapi.mail.inc`, con la plantilla común y el adjunto leído por `fid`.
   - El worker del paso 5 encola el correo al pasar a `generated`.
   - Tests: el asunto y el cuerpo salen en `es` y en `en` según `lang`; el adjunto lleva el nombre y el MIME `application/pdf`; sin archivo, no se envía.
   - Verificar: `make queue`; en Mailpit aparece el correo con el PDF adjunto, en español y en inglés según `users.language`.
7. **Notificación y push.**
   - El worker, al pasar a `generated`, llama a `myapi_notification_create()` con `payment_receipt_generated`, los textos `es`/`en` y el deep link al pago.
   - Tests: los parámetros de la notificación coinciden con el modelo de datos, y el código es `{condominium_nid}-{number}`.
   - Verificar: `make queue`; `GET /api/v1/notifications` muestra la fila, y el ítem de OneSignal lleva `headings` con dos idiomas distintos.
8. **Disparadores.**
   - Llamar a `myapi_payment_receipt_issue($node)` junto a cada `myapi_payment_notify_approved($node)`: en `myapi_payment_apply_verification()`, en la rama `pagos` de `hook_node_insert()` y en la rama de `myapi_payment_is_rule_completion()` de `hook_node_update()`.
   - Verificar: `make cc`; probar los tres caminos en local de punta a punta.
9. **Documentación.**
   - Escribir `docs/payment-receipt-issue.md`: flujo, estados, cola, reintentos, ruta, idiomas, pagador y destinatarios.
   - Añadir una sección "Comprobante al completar" en `docs/payment-workflow.md` y el tipo `payment_receipt_generated` en `docs/notification.md`.
   - Actualizar `ModuleContractTest` con el include y la cola.
   - Verificar: `make test`.

---

## Criterios de aceptación

Automáticos (`make test`, `make stan`):

- [x] `PaymentReceiptIssueTest`: `myapi_payment_receipt_billing_snapshot()` usa la fila `active` si existe y, si no, el perfil con `billing_data_id = NULL`. Siempre devuelve las seis claves como `string`.
- [x] `PaymentReceiptIssueTest`: `myapi_payment_receipt_issue()` inserta una sola fila `pending` con `version = 1`, el número del condominio y el `security_code` de 20 caracteres.
- [x] `PaymentReceiptIssueTest`: un segundo `issue()` sobre el mismo pago no inserta ni encola nada.
- [x] `PaymentReceiptIssueTest`: un pago sin vivienda, o con una vivienda sin condominio, no inserta nada y registra un aviso.
- [x] `PaymentReceiptIssueTest`: con un autor `administrator` y los ocupantes 22 y 15, el snapshot y el correo son del uid 15.
- [x] `PaymentReceiptIssueTest`: una excepción dentro de `issue()` no se propaga.
- [x] `PaymentReceiptIssueTest`: si el worker termina bien, la fila queda `generated` con `pdf_fid`, se encola un correo y se crea una notificación.
- [x] `PaymentReceiptIssueTest`: si el render falla, la fila queda `failed` y se aparca con `attempts + 1` para el siguiente cron; cada cron hace un solo intento; al tercer fallo no se reencola y no hay correo ni notificación.
- [x] `PaymentReceiptIssueTest`: el correo usa `en` si `users.language = 'en'`, y `es` si es `es` o `''`.
- [x] `PaymentReceiptIssueTest`: la push lleva `headings`/`contents` distintos en `es` y `en`, y el código es `{condominium_nid}-{number}`. El `security_code` no aparece en el título, el cuerpo ni `data`.
- [x] `OneSignal`: un ítem con `title`/`body` en cadena produce el mismo texto en `en` y `es`, igual que antes de esta spec.
- [x] `ModuleContractTest` pasa con el include y la cola nuevos.
- [x] PHPStan sin errores nuevos.

Manuales en local (`make up`, `make queue`):

- [x] Verificar un pago desde el back office ("Pendiente de verificar" → "Nuevo") crea la fila `pending`. Tras `make queue` queda `generated`. *(Verificado con `node_save()` como uid 1, que dispara los mismos hooks que el formulario del back office.)*
- [x] Crear un pago directo en "Completado" emite su comprobante.
- [x] Crear un pago directo en "Nuevo" que la Rule legacy completa emite un solo comprobante.
- [x] Un pago que se queda en "Pendiente de verificar" o pasa a "Anulado" no emite ningún comprobante.
- [x] Editar un pago ya "Completado" sin cambiar su estado no crea una segunda fila.
- [x] El PDF está en `private://payment_receipts/{condominium_nid}/{Y}/{m}/receipt-{number}-v1.pdf`, tiene una fila en `file_managed` con `status = 1` y otra en `file_usage` (`myapi`, `node`, `payment_nid`).
- [x] Pedir la URL del archivo privado sin el punto 4 no lo sirve: devuelve 403 o 404.
- [x] Mailpit recibe un único correo para el pagador, con `comprobante-000NNN.pdf` adjunto, que abre y coincide con el número.
- [x] Con `users.language = 'en'`, el asunto, el cuerpo y el nombre del adjunto llegan en inglés.
- [x] `GET /api/v1/notifications` devuelve `payment_receipt_generated` con el título y el cuerpo en español y `deep_link.target = "payment"`.
- [x] La push llega al móvil con el texto en el idioma del usuario en OneSignal. *(Verificado el 2026-12-01 en un Android, comprobante 16533-7. En la API de OneSignal, el envío llevaba `en` y `es`, y el usuario 80614 tenía `language = es`. La push llegó en español aunque el móvil estaba en inglés, porque el idioma es por usuario y no por dispositivo: ver decisión 12.)*
- [x] Con TCPDF forzado a fallar, por ejemplo con un `lib/` renombrado en local, la fila queda `failed`. Cada `make queue` hace un solo intento. Tras tres `make queue` no se reencola y hay un error en el watchdog. El pago sigue "Completado" y con sus saldos movidos.
- [x] La notificación "Pago aprobado" (spec 27) y los saldos (spec 22) se comportan igual que antes.
- [x] Ninguna entrada nueva de PHP (`Warning`, `Notice`, `Deprecated`) aparece en el watchdog durante las pruebas.
- [x] `docs/payment-receipt-issue.md` existe, y `docs/payment-workflow.md` y `docs/notification.md` están actualizados.

---

## Decisiones

1. **Sí: los tres disparadores de la spec 27. No: un `hook_node_update` genérico que mire `field_estado_pago`.** Son los mismos caminos que ya notifican "Pago aprobado" y están probados. El comprobante sale exactamente cuando el residente recibe esa notificación.
2. **Sí: emisión en dos tiempos, con la reserva en el hook y el PDF en la cola. No: generar el PDF en el request, ni con `drupal_register_shutdown_function`.** La spec 138 obliga a generar el PDF después del commit. Reservar el número dentro de la transacción de `node_save()` hace que un rollback del pago devuelva el número. La cola aísla del admin los fallos de TCPDF y permite reintentar.
3. **Sí: idempotencia por la existencia de cualquier fila del pago. No: comprobar solo `generated`.** Un `pending` o un `failed` ya tienen número, y emitir otro crearía un hueco o un duplicado. Regenerar es otra spec.
4. **Sí: un error de emisión nunca bloquea el pago.** Completar el pago y mover los saldos es lo importante. El comprobante es secundario y queda registrado en el watchdog.
5. **Sí: hasta 3 intentos automáticos, uno por cron, después `failed` definitivo. No: reintento infinito, reintentos en la misma pasada del cron, ni reintento manual en esta spec.** Reencolar en la misma cola dejaría que la misma pasada del cron agotara los 3 intentos en un segundo, y un fallo pasajero no tendría remedio. El reintento desde el back office irá en su propia spec si hace falta.
6. **Sí: snapshot desde el perfil cuando no hay datos de facturación, sin crear la fila. No: crear la fila de facturación, ni esperar a que exista.** El endpoint de facturación es del punto 4. Bloquear la emisión dejaría a todos sin comprobante. No crear la fila evita inventar datos de facturación que el usuario no ha confirmado.
7. **Sí: el pagador es el menor uid de `myapi_payment_notify_recipients()`. No: correo a todos los ocupantes, ni snapshot del propietario.** Es determinista y casi todas las viviendas tienen un solo ocupante. Mandar el PDF a nombre de otra persona a los demás ocupantes expone sus datos.
8. **Sí: el correo solo al pagador; la push y la bandeja a todos los destinatarios de "Pago aprobado".** La push no lleva datos personales. El PDF lleva cédula, teléfono y dirección.
9. **Sí: en la push va el código `{condominium_nid}-{number}`. No: el `security_code`.** El `security_code` es el secreto del QR, y la push se ve en la pantalla de bloqueo.
10. **Sí: deep link al pago. No: a un endpoint de descarga.** La descarga se mostrará en el detalle del pago de la app (punto 4).
11. **Sí: el correo en el idioma de `users.language`, con `es` por defecto. No: correo bilingüe, ni guardar el último `Accept-Language`.** Drupal ya tiene el dato en todas las cuentas, y la emisión corre en cron, sin petición.
12. **Sí: la push en `es` y `en` por OneSignal, que elige según el idioma del usuario en OneSignal. Sí: la bandeja guarda el texto en español.** La traducción de la bandeja al leerla afecta a todas las notificaciones y va en su propia spec. Corregido tras la prueba en dispositivo: con el SDK v5 de OneSignal el idioma no es por dispositivo sino por usuario, compartido por todas sus suscripciones. Que la app fije ese idioma según la elección del usuario (`OneSignal.User.setLanguage()`) es "selección del idioma desde la app", fuera de esta spec.
13. **Sí: el PDF solo en español.** Lo decidió la spec 139 y no se reabre.
14. **Sí: `title_i18n`/`body_i18n` opcionales en `myapi_notification_create()`, compatibles con la cadena. No: un camino de push aparte para el comprobante.** Se reutiliza la cola de OneSignal, y las notificaciones existentes no cambian.
15. **Sí: en la cola de correo viaja el `fid` y el archivo se lee al enviar. No: los bytes del PDF en el ítem.** Así la tabla `queue` no guarda blobs serializados, y el adjunto es siempre el archivo guardado.
16. **Sí: `private://payment_receipts/{condominium_nid}/{Y}/{m}/receipt-{number}-v{version}.pdf`. No: `private://comprobantes_pago`.** Esa carpeta ya guarda las imágenes que suben los residentes. Separar por condominio y mes evita directorios enormes, y el nombre no contiene datos del usuario.
17. **Sí: `file_managed` permanente con `file_usage` sobre el nodo `pagos`.** Así Drupal no lo borra por temporal, y el punto 4 podrá controlar el acceso con `hook_file_download` a partir del pago.
18. **Sí: el mapeo de perfil a snapshot se mueve a `includes/` y lo usa también el script de vista previa.** Evita tener dos copias de la misma lógica.
19. **No: backfill de los pagos que ya estaban "Completado".** Decisión del usuario. Los comprobantes empiezan con los pagos completados después del despliegue.
20. **Sí: guardar el uid del pagador en el comprobante (`payer_uid`) al emitir. No: volver a resolverlo en el cron.** Si los ocupantes cambian entre la emisión y el cron, una segunda resolución podría mandar el PDF, con los datos de una persona, a la cuenta de otra. Decisión del usuario tras la revisión.
21. **Sí: liberar los reintentos en `hook_cron_queue_info()`. No: en `hook_cron()` ni con un `php-eval` en el crontab.** Producción vacía cada cola con su propia línea `queue-run`, y el cron general puede no existir. `drush queue-run` y `drupal_cron_run()` invocan ese hook antes de procesar, así que basta una línea normal. Rompe a propósito la convención de que ese hook no tenga efectos laterales. Que `drush queue-list` también libere solo adelanta un intento. Las tres líneas del crontab arrancan a la vez, y los `queue-run` de correo y push también liberan. Por eso, ocasionalmente, la pasada de comprobantes puede reclamar en el mismo minuto un ítem recién liberado y hacer dos intentos en un minuto. Es aceptado: nunca se pasa de 3 intentos. Decisión del usuario tras la revisión.

---

## Riesgos

| Riesgo | Mitigación |
|---|---|
| El módulo `smtp` 7.x-1.9 no adjunta el archivo como esperamos, o `MyapiHtmlMailSystem` pierde `params['attachments']` al delegar. | El paso 6 se verifica en Mailpit, que usa el mismo transporte `smtp` que producción. Si el adjunto no llega, se corrige el formateador antes de seguir al paso 7. |
| `file_private_path` no está configurado en producción o no tiene permisos de escritura, y todos los comprobantes quedan `failed`. | `file_prepare_directory()` falla de forma explícita y queda un error en el watchdog. `docs/payment-receipt-issue.md` incluye comprobar la ruta privada antes de desplegar. |
| El comprobante tarda en llegar o no llega. En producción cada cola se vacía con su propia línea del crontab de `www-data` cada minuto, y el `drush cron` general corre cada hora o no existe (`docs/notifications-produccion.md`). Sin una línea propia, `myapi_payment_receipt` y sus reintentos dependerían del cron general. | Añadir la línea de crontab `queue-run myapi_payment_receipt` cada minuto (`docs/payment-receipt-issue.md`, "Deployment checklist"). El `queue-run` libera también los reintentos. Con ella, el retraso es de un minuto, aceptable porque el pago ya está completado y notificado. `make queue` hace lo mismo en local. |
| Dos intentos de PDF en el mismo minuto. | Las tres líneas del crontab arrancan a la vez y todas invocan `hook_cron_queue_info()`, que libera los reintentos. Si el `queue-run` de correo o de push libera mientras el de comprobantes sigue procesando, este puede reclamar el ítem en la misma pasada. Es aceptado: es ocasional, solo pasa con varios comprobantes en cola y el total sigue en 3 intentos. |
| Pasa tiempo entre subir el código y ejecutar `drush updb`. | Hasta que corre `myapi_update_7054()`, el INSERT con `payer_uid` falla. `issue()` lo registra y no bloquea el pago, pero ese pago se queda sin comprobante para siempre, porque no hay backfill. `drush updb` se ejecuta justo después de subir el código, o con el sitio en mantenimiento. |
| El residente recibe dos push seguidas: "Pago aprobado" y "Comprobante generado". | Es un comportamiento aceptado. La segunda llega con el siguiente cron y aporta información nueva, el código. |
| El hook lanza dentro de la transacción de `node_save()` y revierte el pago. | `issue()` envuelve todo en `try/catch` y nunca lanza. Un test lo cubre. |
| Un rollback de `node_save()` después de `issue()` deja un ítem de cola apuntando a una fila que no existe. | La cola de Drupal usa la misma BD y el ítem se revierte con la transacción. Aun así, el worker ignora un `receipt_id` inexistente y lo registra en el watchdog. |
| Un pagador sin email en el snapshot ni en la cuenta. | `myapi_mail_queue_enqueue()` ya descarta los destinatarios inválidos con un aviso. El comprobante queda `generated` y la push se envía igual. |
| Los 107 condominios tienen vacíos el RUC, el teléfono y la dirección. | La spec 139 imprime `—` y no falla. Rellenarlos sigue siendo una tarea manual en el back office. |
| TCPDF consume memoria en cron con muchos pagos a la vez. | Cada ítem genera un solo PDF de una página. El `time` de 60 s de la cola corta el lote y el resto sigue en el siguiente cron. |
| `users.language` vacío en unas 2 400 cuentas. | Se trata como `es`, el idioma por defecto del sitio. |

---

## Lo que **no** está en esta spec

- Endpoint de descarga, campo `receipt` en el detalle del pago y acceso a los archivos privados.
- Endpoints de datos de facturación y de datos del usuario.
- Regeneración (versión 2 o posterior) y anulación (`voided`) del comprobante.
- Backfill de los pagos ya completados.
- Traducción de la bandeja según `Accept-Language`.
- PDF en inglés.
- Selección del idioma desde la app.
- Reintento manual desde el back office.

Cada una de estas cosas, cuando llegue, va en su propia spec.
