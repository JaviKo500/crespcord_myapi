# Payment receipt issuance (SPEC 140)

Internal documentation for the emission of the payment receipt. **This is not
a REST endpoint.** When a payment reaches "Completado", the module reserves its
receipt number, renders the PDF on cron, stores it as a private file and tells
the payer: an e-mail with the PDF attached and a push with the receipt code.
Downloading the receipt and showing it in the app's payment detail are point 4,
not this spec.

- File: `includes/myapi.payment_receipt_issue.inc`, declared in `myapi.info`.
- Data model: `docs/payment-receipt-model.md` (SPEC 138).
- PDF: `docs/payment-receipt-pdf.md` (SPEC 139).

---

## Flow

The emission is split in two. SPEC 138 requires the PDF to be built **after**
the commit, and the triggers run **inside** the transaction of `node_save()`.

```
 trigger (inside node_save)             queue myapi_payment_receipt (cron)
 ──────────────────────────             ──────────────────────────────────
 myapi_payment_receipt_issue($node)
   next_number() + security_code()
   INSERT status = pending   ────────►  myapi_payment_receipt_queue_worker($item)
   enqueue {receipt_id, attempts: 0}      render PDF ─┬─ ok ──► file_save_data → pdf_fid
                                                      │         status = generated
                                                      │         enqueue mail (payer)
                                                      │         notification + push
                                                      └─ error ► status = failed
                                                                 attempts < 3 → re-enqueue
                                                                 attempts = 3 → watchdog error
```

### Triggers

The same three that send "Pago aprobado" (SPEC 27). The receipt goes out
exactly when the resident gets that notification.

| Trigger | Where |
|---|---|
| Back-office verification "Pendiente de verificar" → "Nuevo" | End of `myapi_payment_apply_verification()` (`hook_node_presave`) |
| Payment created directly in "Completado" | `pagos` branch of `myapi_node_insert()` |
| "Nuevo" → "Completado" by the legacy Rule `rules_actualizar_saldo_pago` | `myapi_payment_is_rule_completion()` branch of `myapi_node_update()` |

A payment that stays "Pendiente de verificar", goes to "Anulado" or is
re-saved while already "Completado" issues nothing.

### `myapi_payment_receipt_issue($node)`

Runs inside the payment's transaction and opens its own nested transaction (a
savepoint).

1. **Idempotence.** A payment with **any** row in `myapi_payment_receipts`,
   whatever its status, returns at once. A `pending` or `failed` row already
   holds a number, so emitting again would create a gap or a duplicate.
2. **Unit and condominium.** `field_vivienda` → `field_condominio` of the
   unit. If either is missing, nothing is inserted and a `WATCHDOG_WARNING` is
   logged.
3. **Payer and snapshot.** See "Payer and recipients" below.
4. **Number and code.** `myapi_payment_receipt_next_number()` reserves the
   number under the condominium's row lock. The insert retries the
   `security_code` up to 3 times if it collides with its unique key, keeping
   the same number. Any other failure is not retried.
5. **Row and queue.** Inserts `status = pending`, `version = 1`, then enqueues
   `['receipt_id' => id, 'attempts' => 0]` in `myapi_payment_receipt`.

**It never throws.** Any error rolls back the savepoint, so the number is
given back, and is logged with `WATCHDOG_ERROR`. The payment completes and its
balances move as if no receipt had been attempted. A rollback of the payment
itself also rolls back the counter, the row and the queue item, because the
Drupal queue lives in the same database.

### `myapi_payment_receipt_queue_worker($item)`

Registered in `myapi_cron_queue_info()` with `time = 60`. Only rows in
`pending` or `failed` are processed: a `generated` row is left alone, and a
`receipt_id` that no longer exists is ignored with a warning.

- **Success:** render with `myapi_payment_receipt_pdf_render()`, store the
  file, set `pdf_fid` and move the row to `generated`. Then enqueue the mail
  and create the notification, each in its own `try`. A failure in either is
  logged and never moves the row back to `failed`, because the mail and the
  push have their own queues and retries.
- **Failure:** the row moves to `failed`, and the item is re-enqueued with
  `attempts + 1` while `attempts < 3` (`WATCHDOG_WARNING`). The third failure
  is final: it is not re-enqueued, an error is logged, and no mail or
  notification is sent. A retry reuses the number and the security code; only
  the PDF is rebuilt.

The worker never throws, so the Queue API cannot retry an item forever past
the attempt counter. This is the same policy as the mail queue.

---

## Statuses

| Status | Meaning here |
|---|---|
| `pending` | Number reserved, PDF not built yet. |
| `generated` | PDF stored, `pdf_fid` set. Mail and push enqueued. |
| `failed` | The last render or store failed. Retried up to 3 attempts in total. A manual retry from the back office is out of scope. |

`voided` and `superseded` belong to later specs.

---

## Stored file

```
private://payment_receipts/{condominium_nid}/{Y}/{m}/receipt-{number}-v{version}.pdf
```

- `{Y}/{m}` is the emission date (`created` of the row).
- `{number}` is padded to six digits, as it is printed:
  `receipt-000277-v1.pdf`. The name carries no user data.
- Saved with `file_save_data(…, FILE_EXISTS_REPLACE)`, so a retry reuses the
  same URI. It becomes a permanent `file_managed` row (`status = 1`), and
  `file_usage_add($file, 'myapi', 'node', $payment_nid)` keeps cron from
  deleting it.
- **Not served by URL** until point 4: no `hook_file_download` grants access,
  so `system/files/payment_receipts/…` answers 403/404.
- Not `private://comprobantes_pago`: that folder holds the images residents
  upload.

---

## Payer and recipients

| Who | Rule |
|---|---|
| **Payer** | The **lowest uid** of `myapi_payment_notify_recipients($node, $unit)`. That is the author, or, when the author is an `administrator`, the unit's occupant with the lowest uid. |
| **Snapshot** | `myapi_payment_receipt_billing_snapshot($payer_uid, $unit_nid)` (`includes/myapi.payment_receipt.inc`). It uses the payer's `active` billing row for the unit; without one, it reads the profile (`first_name`, `last_name`, `dni` → `document_number`, `phone`), takes `email` from the account and leaves `address` as `''`, with `billing_data_id = NULL`. No billing row is ever created. |
| **E-mail** | The payer only, because the PDF carries their document number, phone and address. It goes to the snapshot `email`, or to the payer account's `mail` when that is empty. An invalid or empty address is skipped with a warning; the receipt stays `generated` and the push still goes. |
| **Inbox and push** | Every uid of `myapi_payment_notify_recipients()`: the same audience as "Pago aprobado". The push carries no personal data. |

---

## E-mail

Key `payment_receipt` in `myapi_mail()`, formatted by
`myapi_mail_format_payment_receipt()` (`includes/myapi.mail.inc`) with the
common logo template. It is mapped to `MyapiHtmlMailSystem` by
`myapi_html_mail_keys()` and `myapi_update_7053()`.

- **Language:** `en` when the payer's `users.language` is `en`, `es` otherwise
  (including `''`). The texts come from the `payment_receipt_mail_*` keys of
  `myapi_t()`.
- **Subject:** "Comprobante de pago N.º 000277" / "Payment receipt No. 000277".
- **Lines:** Referencia / Valor (`$125.50`) / Fecha de pago (`03/07/2026`) /
  Código (`42-277`), with labels from the catalogue.
- **Attachment:** `comprobante-000277.pdf` (`es`) or `receipt-000277.pdf`
  (`en`), `application/pdf`. Only the `fid` travels in the mail queue; the file
  is read when the mail is sent and handed to the `smtp` module in
  `params['attachments']` (`filecontent`, `filename`, `filemime`).
- **Missing file:** the mail is not sent (`$message['send'] = FALSE`) and an
  error is logged. The mail queue then retries and drops it like any other
  failed send.

Queue item params (all values already escaped):

```php
[
  'lang'        => 'es',
  'receipt_fid' => 5531,
  'filename'    => 'comprobante-000277.pdf',
  'number'      => '000277',
  'code'        => '42-277',
  'reference'   => '000123',
  'amount'      => '125.50',
  'date'        => '03/07/2026',
  'condominium' => 'Condominio Galicia',
  'payer_name'  => 'Ana Muñoz Peñafiel',
]
```

---

## Notification and push

`myapi_notification_create()` with type `payment_receipt_generated`; see
`docs/notification.md`.

- **Inbox:** the Spanish text.
- **Push:** `headings`/`contents` in `es` and `en` (`title_i18n`/`body_i18n`).
  OneSignal picks the language by device.
- **Deep link:** `target = payment`, `id` = the payment's nid.
- **Code:** the push and the inbox show `{condominium_nid}-{number}` (the value
  under the PDF's barcode), **never** the `security_code`, which is the QR's
  secret and would be visible on a lock screen.

| | `es` | `en` |
|---|---|---|
| Title | Comprobante N.º 000277 generado | Receipt No. 000277 generated |
| Body | Tu comprobante de pago (Ref. 000123) ya está disponible. Código: 42-277. | Your payment receipt (Ref. 000123) is now available. Code: 42-277. |

The resident gets two pushes in a row: "Pago aprobado" at once, and "Comprobante
generado" on the next cron. This is accepted behaviour.

---

## Deployment checklist

1. `drush updb`: runs `myapi_update_7053()`, which maps
   `myapi_payment_receipt` to `MyapiHtmlMailSystem`. Then `drush cc all`, which
   registers the new queue.
2. **Check the private path** before deploying. `file_private_path` must be
   set and writable by the web user (`drush vget file_private_path`). Without
   it every receipt ends up `failed`: `file_prepare_directory()` fails and logs
   an error.
3. Cron must keep running every minute: it drains `myapi_payment_receipt`,
   then `myapi_mail_send` and `myapi_onesignal_push`.
4. No backfill: receipts start with the payments completed after the deploy.

Locally, `make queue` drains the three queues in that order.

---

## Tests

`tests/unit/PaymentReceiptIssueTest.php`:

- **Snapshot:** taken from the active row or from the profile, always six
  string keys.
- **Push per language:** a string item keeps the old payload byte for byte;
  per-language items, per-language truncation and the fallback between
  languages.
- **Emission:** one `pending` row with `version = 1`, the condominium's number
  and a 20-character code, enqueued under a transaction lock.
- **Idempotence:** repeated calls and a `failed` row issue nothing.
- **No emission:** no unit, or a unit with no condominium.
- **Payer:** an `administrator` author with occupants 22 and 15 gives the
  payer 15.
- **Errors:** an exception does not propagate; the code-collision detector.
- **Worker:** `generated` with `pdf_fid`, the file URI, `REPLACE` and
  `file_usage`. A failure gives `failed`, re-enqueued with `attempts + 1`; the
  third failure is final, with no mail and no notification. Also covered: an
  unwritable directory, a failed save, a missing receipt and an already
  `generated` row.
- **Mail:** the params, the fallback to the account address, the language,
  only the payer, the `es` and `en` texts, the attachment, and a missing file.
- **Notification:** the inbox row against the data model, every recipient,
  the push through the real OneSignal worker, and no `security_code`
  anywhere.

`ModuleContractTest` covers the include and the queue's worker.
