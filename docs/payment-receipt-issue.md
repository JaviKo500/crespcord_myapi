# Payment receipt issuance (SPEC 140)

Internal documentation for the emission of the payment receipt. **This is not
a REST endpoint.** When a payment reaches "Completado", the module reserves its
receipt number, renders the PDF on cron, stores it as a private file and tells
the payer: an e-mail with the PDF attached and a push with the receipt code.
Downloading the receipt and showing it in the app's payment detail are point 4,
not this spec. Since SPEC 145 the same worker also renders the voided PDF of a
cancelled payment, and the emission re-issues the receipt when that payment is
completed again. Since SPEC 149 a failed attempt stores its reason on the row,
and an operator can generate the PDF again from the back office. Since SPEC
150 the row records the last send of the mail, and an operator can resend it.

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
   payer_uid + snapshot
   next_number() + security_code()
   INSERT status = pending   ────────►  myapi_payment_receipt_queue_worker($item)
   enqueue {receipt_id, attempts: 0}      render PDF ─┬─ ok ──► file_save_data → pdf_fid
                                                      │         status = generated
                                                      │         enqueue mail (stored payer)
                                                      │         notification + push
                                                      └─ error ► status = failed
                                                                 attempts < 3 → park in
                                                                   myapi_payment_receipt_retry
                                                                 attempts = 3 → watchdog error

 next run: hook_cron_queue_info() → myapi_payment_receipt_issue_release_retries()
           moves the parked items back to myapi_payment_receipt
           (drupal_cron_run() and drush queue-run both invoke it first)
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

A fourth call site exists for a payment that was cancelled (SPEC 145): see
"Re-issue after a cancellation" below.

### `myapi_payment_receipt_issue($node)`

Runs inside the payment's transaction and opens its own nested transaction (a
savepoint).

1. **Current receipt.** The decision is made by the payment's current
   receipt, the row with the highest `version`:

   | Current receipt | Effect |
   |---|---|
   | None | Version 1 with a new number |
   | `voided` | A new version with the same number (SPEC 145, below) |
   | Any other status | Returns at once |

   A `pending` or `failed` row already holds a number, so emitting again would
   create a gap or a duplicate.
2. **Unit and condominium.** `field_vivienda` → `field_condominio` of the
   unit. If either is missing, nothing is inserted and a `WATCHDOG_WARNING` is
   logged.
3. **Payer and snapshot.** The payer is resolved here, **once**, and its uid
   is stored on the row (`payer_uid`). The snapshot is taken with the
   payment's nid, so billing data typed in the back-office form wins
   (SPEC 144). See "Payer and recipients" below.
4. **Number and code.** `myapi_payment_receipt_next_number()` reserves the
   number under the condominium's row lock. The insert retries the
   `security_code` up to 3 times if it collides with its unique key, keeping
   the same number. Any other failure is not retried.
5. **Row and queue.** Inserts `status = pending`, `version = 1`, then enqueues
   `['receipt_id' => id, 'attempts' => 0]` in `myapi_payment_receipt`.

### Re-issue after a cancellation (SPEC 145)

When the current receipt is `voided`, `myapi_payment_receipt_issue()` inserts
a **new version** instead of returning:

- Same `condominium_nid` and `number` as the voided row, `version + 1`,
  `status = pending`. The condominium is the row's, not the unit's: the number
  belongs to that condominium's sequence.
- **The counter does not move**: `myapi_payment_receipt_next_number()` is not
  called.
- The payer is resolved again and a **new** `billing_snapshot` is taken, with
  the same rules as a first emission (steps 2 and 3).
- Its own `security_code` and its own file, `…-v2.pdf`.
- From there it is a normal emission: queue, `generated`, mail and push to the
  payer. The PDF prints "Versión: N".
- The voided row is not touched: it stays `voided` and keeps its watermarked
  PDF for the back office.

Two ways lead a cancelled payment back to "Completado":

| Way | Who calls the emission |
|---|---|
| "Anulado" → "Completado" directly in the node form | `myapi_node_update()`, when `myapi_payment_is_recompletion()`: `myapi_payment_receipt_reissue($node)`, which issues **only if the current receipt is `voided`** |
| "Anulado" → "Pendiente de verificar" → "Nuevo" | `myapi_payment_apply_verification()`, as any verification |

A cancelled payment **without** a receipt that jumps straight to "Completado"
issues nothing: it never went through the verification. The direct jump sends
no "Pago aprobado" either; the payer hears about it from the receipt's own
mail and push.

**It never throws.** Any error rolls back the savepoint, so the number is
given back, and is logged with `WATCHDOG_ERROR`. A deadlock or a lost
connection is logged the same way and not rethrown. If MySQL already aborted
the whole transaction, rolling back to the savepoint fails too; that second
error is logged separately and never replaces the original one. The payment completes and its
balances move as if no receipt had been attempted. A rollback of the payment
itself also rolls back the counter, the row and the queue item, because the
Drupal queue lives in the same database.

### `myapi_payment_receipt_queue_worker($item)`

Registered in `myapi_cron_queue_info()` with `time = 60`. A row is processed
in two cases (SPEC 145); a `receipt_id` that no longer exists is ignored with
a warning:

| Status at the start | After the PDF is stored | Mail and push |
|---|---|---|
| `pending` or `failed` | `pdf_fid` and `status = generated` | Yes |
| `voided` with a `NULL` `pdf_fid` | `pdf_fid` only | No |
| Anything else | Not processed | — |

The voided PDF carries the "ANULADO" watermark
([payment-receipt-pdf.md](payment-receipt-pdf.md)) and is written over the
original at the same URI.

The render, the store, the `UPDATE` and the notifications are
`myapi_payment_receipt_issue_generate($receipt)`, shared with the operator's
retry (below).

- **Lock (SPEC 149).** The worker takes the lock
  `myapi_payment_receipt_<id>` (`lock_acquire()`, 60 s) and reads the row
  under it, so the worker and an operator's retry never build the same PDF at
  the same time. When the lock is taken the item is parked in the holding
  queue **with its attempts untouched** (`WATCHDOG_INFO`): it is not an
  attempt. On the next run the row says whether anything is left to do.
- **Success:** render with `myapi_payment_receipt_pdf_render()`, store the
  file, set `pdf_fid`, clear `last_error` and `last_error_time`, and move the
  row to `generated`. Then enqueue the mail
  and create the notification, each in its own `try`. A failure in either is
  logged and never moves the row back to `failed`, because the mail and the
  push have their own queues and retries.
- **Failure:** the row moves to `failed`, and while `attempts < 3` the item is
  parked with `attempts + 1` in the holding queue `myapi_payment_receipt_retry`
  (`WATCHDOG_WARNING`, "retry on the next cron"). The third failure is final:
  nothing is parked, an error is logged, and no mail or notification is sent.
  A retry reuses the number and the security code; only the PDF is rebuilt.
  **Only a `pending` or `failed` row moves to `failed`.** A `voided` row keeps
  its status, with the same retries and the same limit; when they run out it
  stays `voided` without a PDF, with the error in the watchdog.
- **Reason of the failure (SPEC 149).** Every failed attempt writes
  `last_error` (the exception message, cut to 255 characters) and
  `last_error_time` on the row, on a `voided` row without a PDF too. A
  `generated` or `superseded` row is never written, and neither is a `voided`
  one that already has its PDF (a stale queue item must not leave a reason on
  a receipt that is complete). An empty message is stored as the class
  of the exception, and invalid UTF-8 is replaced before storing.
- **Notice to the administrators.** After the third failed attempt,
  `myapi_payment_receipt_issue_notify_failure()` enqueues one mail
  (`payment_receipt_failed_admin`, in Spanish) per active user of the
  `administrator` role, matched by name. It carries the receipt and payment
  numbers, the reference, the condominium, the reason and a link to the
  receipt's detail, whose base is `myapi_receipt_verify_base_url` because the
  cron has no reliable `$base_url`. It is also sent for a `voided` receipt
  whose watermarked PDF failed. It is not sent when the payment no longer
  exists, nor for a failed "Reintentar". The payer is not told.
- **Status changed during the render.** The final `UPDATE` is conditional on
  the status the row had when the worker started. If it matches no row, the
  payment was cancelled (or its receipt re-issued) meanwhile and the stored
  file may not match the row. The worker then sends nothing and enqueues
  `['receipt_id' => id, 'attempts' => 0]` again in `myapi_payment_receipt`
  (not parked: it is not a failure), so the file is rebuilt for the current
  status. Logged with `WATCHDOG_INFO`.

The worker never throws, so the Queue API cannot retry an item forever past
the attempt counter.

### One attempt per run (normally)

Re-enqueuing a failed item straight into `myapi_payment_receipt` would let the
same cron pass claim it again at once: `drupal_cron_run()` and `drush
queue-run` keep claiming until the queue is empty or the 60 s are up, and the
three attempts would be spent within a second. A transient failure, such as a
full disk for a moment, would make the receipt `failed` for good.

So a failed item is **parked**:

- **Holding queue.** `myapi_payment_receipt_retry` is not registered in
  `hook_cron_queue_info()`, so nothing drains it.
- **Release.** `myapi_cron_queue_info()` calls
  `myapi_payment_receipt_issue_release_retries()`, which moves every parked
  item back to `myapi_payment_receipt`. Both `drupal_cron_run()` and `drush
  queue-run myapi_payment_receipt` invoke that hook before they claim
  anything, so the item gets its next attempt in that same run. The release
  does not depend on the general cron: the dedicated crontab line is enough.
- **Side effect in a listing hook.** Breaking the "no side effects" convention
  of that hook was a deliberate decision (SPEC 140). The hook also runs for
  `drush queue-list`; releasing there only moves an attempt earlier.
- **Result:** normally, attempt 1 on the first run after the payment, attempt
  2 on the next and attempt 3 on the one after that.
- **When two attempts share a minute.** In production the three crontab lines
  start together every minute, and the `queue-run` of `myapi_mail_send` or
  `myapi_onesignal_push` also invokes the hook. Suppose one of them does while
  the receipt `queue-run` is still processing other items. The receipt run
  can then claim the item just released and spend two attempts in the same
  minute. This is accepted: the total stays at three, and it only happens with
  several receipts in the queue at once.

Locally, `make queue` runs `queue-run myapi_payment_receipt` too. Three `make
queue` runs are three attempts.

### Operator's retry — `myapi_payment_receipt_retry($receipt_id)` (SPEC 149)

Called by the *Reintentar* button of the receipt's detail in the back office
([payment-receipts-list.md](payment-receipts-list.md)). It generates the PDF
**in the same request**, with the same code as the worker
(`myapi_payment_receipt_issue_generate()`) and under the same lock.

A receipt may be retried when `myapi_payment_receipt_retry_allowed($receipt)`
is `TRUE`, the three conditions at once:

| Condition | Why |
|---|---|
| The row is the highest version of its payment | An earlier version is never rebuilt |
| `pdf_fid` is `NULL` | There is something to generate |
| The status is `failed`, `pending` or `voided` | The three in which the worker generates a PDF |

A `pending` row counts because its queue item may have been lost. The
condition is checked again under the lock.

It returns `['result' => …, 'error' => …]` and never throws:

| `result` | Row | `error` |
|---|---|---|
| `generated` | `generated` with `pdf_fid`; `last_error` cleared. Mail and push enqueued, as in the regular emission | `NULL` |
| `voided_generated` | Still `voided`, with `pdf_fid`. Nothing is sent (SPEC 145) | `NULL` |
| `failed` | `failed` (or still `voided`), with the new `last_error` | The reason |
| `locked` | Untouched: the worker or another retry holds the lock | `NULL` |
| `not_needed` | Untouched: the row no longer meets the three conditions | `NULL` |

- **No automatic retry.** A failed retry writes the row but parks nothing. It
  neither counts towards the three automatic attempts nor restarts them: an
  item already parked keeps its `attempts`.
- **Status changed during the render.** Same as the worker: nothing is sent,
  the receipt is enqueued again and the result is `not_needed`.
- **Lock or first read failing.** The result is `failed` with the message,
  even though nothing could be written on the row.
- **Watchdog.** Every retry logs `Payment receipt @id retried by user @uid:
  @result`, with the reason when it failed (`WATCHDOG_ERROR`; `WATCHDOG_INFO`
  otherwise).
- **Mail sent earlier than the queue would.** Retrying a `pending` row that
  was just issued generates it before the queue does. Nothing is duplicated:
  the queue item finds the row `generated` and does nothing.
- **Causes a retry does not fix.** A deleted payment or condominium fails
  again with the same reason; those need support.

---

## Statuses

| Status | Meaning here |
|---|---|
| `pending` | Number reserved, PDF not built yet. |
| `generated` | PDF stored, `pdf_fid` set. Mail and push enqueued. |
| `failed` | The last render or store failed; the reason is in `last_error`. Retried up to 3 attempts in total, and after that by an operator from the back office (SPEC 149). |
| `voided` | The payment was cancelled (SPEC 145). With a `NULL` `pdf_fid` the worker still owes its watermarked PDF; with a `pdf_fid` there is nothing left to do. Never mailed or pushed. |

`superseded` is reserved: nothing produces it. The voiding itself is described
in [payment-receipt-model.md](payment-receipt-model.md#voiding-and-re-issue-spec-145).

---

## Stored file

```
private://payment_receipts/{condominium_nid}/{Y}/{m}/receipt-{number}-v{version}.pdf
```

- `{Y}/{m}` is the emission date (`created` of the row).
- `{number}` is padded to six digits, as it is printed:
  `receipt-000277-v1.pdf`. The name carries no user data.
- Saved with `file_save_data(…, FILE_EXISTS_REPLACE)`, so a retry, and the
  voided PDF that replaces the original, reuse the same URI and the same
  `file_managed` row. It becomes a permanent `file_managed` row
  (`status = 1`), and `file_usage_add($file, 'myapi', 'node', $payment_nid)`
  keeps cron from deleting it. A reused file that already has that usage
  (`file_usage_list()`) does not get a second one.
- **Served since SPEC 143** to the payer through
  `GET /api/v1/payments/{id}/receipt`, and to the back office through
  `system/files/payment_receipts/…`. See
  [payment-receipt-model.md](payment-receipt-model.md#who-can-read-the-pdf).
- Not `private://comprobantes_pago`: that folder holds the images residents
  upload.

---

## Payer and recipients

| Who | Rule |
|---|---|
| **Payer** | The **lowest uid** of `myapi_payment_notify_recipients($node, $unit)`. That is the owner of the payment's billing e-mail when there is one (SPEC 144); otherwise the author, or, when an operator typed the payment, the unit's occupant with the lowest uid (its owner when it has no occupant). See [Recipients](payment-workflow.md#recipients). Resolved **once**, by `issue()`, and stored in `myapi_payment_receipts.payer_uid`. |
| **Snapshot** | `myapi_payment_receipt_billing_snapshot($payer_uid, $unit_nid, $payment_nid)` (`includes/myapi.payment_receipt.inc`). First match wins: the billing data an operator typed for the payment in the back-office form (`myapi_payment_billing_data`, SPEC 144, with `billing_data_id = NULL`); the payer's `active` billing row for the unit (its id in `billing_data_id`); or the profile (`first_name`, `last_name`, `dni` → `document_number`, `phone`), with `email` from the account, `address` as `''` and `billing_data_id = NULL`. No billing row is ever created. See [payment-billing-form.md](payment-billing-form.md#the-receipt). |
| **E-mail** | The **stored** payer only (`payer_uid`), because the PDF carries their document number, phone and address. The worker never resolves the payer again: if the unit's occupants change between the emission and the cron, the PDF still goes to the person whose data it holds. It goes to the snapshot `email`, or to the `payer_uid` account's `mail` when that is empty. A row without `payer_uid` (created before SPEC 140) uses the snapshot `email` only. An invalid or empty address is skipped with a warning; the receipt stays `generated` and the push still goes. |
| **Inbox and push** | The **stored** payer only, like the e-mail: nobody else can open the receipt in the app (SPEC 143). A row without `payer_uid` resolves the payer when notifying. "Pago aprobado" still goes to every recipient. |

---

## E-mail

Key `payment_receipt` in `myapi_mail()`, formatted by
`myapi_mail_format_payment_receipt()` (`includes/myapi.mail.inc`) with the
common logo template. It is mapped to `MyapiHtmlMailSystem` by
`myapi_html_mail_keys()` and `myapi_update_7053()`.

- **Language:** `en` when the `users.language` of the stored payer is `en`,
  `es` otherwise (including `''` and a row without `payer_uid`). The HTML
  document carries the same `<html lang>`. The texts come from the `payment_receipt_mail_*` keys of
  `myapi_t()`.
- **Subject:** "Comprobante de pago N.º 000277" / "Payment receipt No. 000277".
- **Greeting:**
  - with the payer's name: "Hola Ana Muñoz, adjuntamos el comprobante de tu
    pago en …" / "Hello Ana Muñoz, please find attached …";
  - when the snapshot has no first or last name, the `payment_receipt_mail_intro_anonymous`
    key: "Hola, adjuntamos el comprobante de tu pago en …" / "Hello, please find
    attached …";
  - `users.name` is never used as a fallback, because in production it can be
    a document number or an e-mail address.
- **Lines:** Referencia / Valor (`$125.50`) / Fecha de pago (`03/07/2026`) /
  Código (`42-277`), with labels from the catalogue.
- **Attachment:** `comprobante-000277.pdf` (`es`) or `receipt-000277.pdf`
  (`en`), `application/pdf`. Only the `fid` travels in the mail queue; the file
  is read when the mail is sent and handed to the `smtp` module in
  `params['attachments']` (`filecontent`, `filename`, `filemime`).
- **Missing file:** the mail is not sent (`$message['send'] = FALSE`) and an
  error is logged. The mail queue then retries and drops it like any other
  failed send.
- **Payment cancelled before the mail left (SPEC 145).** The mail leaves the
  queue one cron after the PDF was stored, and the payment can be cancelled in
  between. So the formatter first asks
  `myapi_payment_receipt_is_generated_file($fid)`: whether a row of
  `myapi_payment_receipts` has that `pdf_fid` **and** is `generated`. If not,
  the mail is not sent and a `WATCHDOG_NOTICE` is logged. That covers both
  moments: a voided row whose PDF is not rebuilt yet has no `pdf_fid`, and one
  already rebuilt has the same fid with status `voided`. Neither the original
  PDF of a cancelled payment nor the "ANULADO" one is ever mailed as a
  receipt. **It is not retried:** the formatter also sets
  `$message['myapi_cancelled'] = TRUE`, and `myapi_mail_queue_worker()` drops
  an item cancelled on purpose at once, without its "failed" and "dropped"
  entries. The notice is the only trace. If the receipts cannot be read, the
  mail is not sent either, with an error and without that flag, so the queue
  retries it like a missing file.

Queue item params (all values already escaped):

```php
[
  'lang'        => 'es',
  'receipt_id'  => 812,   // SPEC 150: not printed, read by the result callback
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

The item also carries `'result_callback' => 'myapi_payment_receipt_mail_result'`
(below).

### State of the mail (SPEC 150)

The row keeps the **last** send in `mail_to`, `mail_status` and `mail_time`
([payment-receipt-model.md](payment-receipt-model.md)), so the back office can
answer "did the mail leave, and to which address?" without the watchdog.

| Moment | Written by | `mail_status` |
|---|---|---|
| The mail is enqueued (after the PDF is stored, or on a resend) | `myapi_payment_receipt_issue_enqueue_mail()` | `queued` |
| There is no address, or it is not valid | the same | `skipped`; nothing is enqueued |
| The queue item cannot be created | the same | `failed` |
| The mail queue refuses an address this function took for valid | the same | `skipped`, corrected from `queued` |
| The mail server accepted the message | `myapi_payment_receipt_mail_result()` | `sent` |
| The third attempt of the mail queue failed | the same | `failed` |
| The formatter cancelled it: the receipt was voided (SPEC 145) | the same | `cancelled` |

- **`queued` is written before the item is created**, so an outcome that
  arrives right away is never overwritten by it.
- **A failed attempt that will be retried writes nothing:** the row stays
  `queued` until the send has a final outcome.
- **`sent` is what the mail server said.** Delivery and opening are not known.
- **The record never costs the mail.** A write that fails (the columns do not
  exist until `myapi_update_7057()` runs) is logged as an error and the mail
  is enqueued or sent anyway.
- **A voided PDF records nothing:** it is never mailed.
- **`queued` is not reconciled.** If the queue item is lost, or the outcome
  cannot be written, the row stays `queued`: nothing looks for old `queued`
  rows. The way out is the operator's resend, which starts a new send. A
  receipt "En cola" for more than a few minutes is the sign.

**How the outcome comes back.** `includes/myapi.mail_queue.inc` stays generic
transport. `myapi_mail_queue_enqueue($key, $to, $params, $result_callback = NULL)`
stores the name of a function in the item, and when the send has a final
outcome the worker calls it with the item and `sent`, `failed` or `cancelled`
(`MYAPI_MAIL_RESULT_*`):

- Only a string that starts with `myapi_` and names an existing function is
  called. The name travels serialized in the queue table, so anything else is
  ignored in silence.
- A name with the prefix that does not exist is ignored too, but with a
  `WATCHDOG_WARNING` ("result callback … does not exist; "sent" was not
  reported"): the mail is unaffected and its outcome is lost. It means the
  cron request did not load the callback's file.
- An exception (any `Throwable`) inside the function is logged and changes
  nothing about the mail: it is neither lost nor sent again.
- Items without a callback, including those already enqueued at deploy time,
  are processed as before. No other mail of the module uses it.
- The callback must live in a file the cron request has loaded:
  `myapi_cron_queue_info()` loads `myapi.payment_receipt_issue.inc`, and
  `ModuleContractTest` pins that line.

### Operator's resend — `myapi_payment_receipt_resend_mail($receipt_id, $to)` (SPEC 150)

Called by the *Reenviar correo* form of the receipt's detail
([payment-receipts-list.md](payment-receipts-list.md)). It enqueues **the same
mail** through the same function as the first send: same text, same PDF, the
payer's language, the mail queue and its three attempts. Only the address is
the operator's.

The mail may be resent when `myapi_payment_receipt_resend_allowed($receipt)`
is `TRUE`, the three conditions at once:

| Condition | Why |
|---|---|
| The row is the highest version of its payment | An earlier version is never mailed again |
| The status is `generated` | A voided receipt is never mailed (SPEC 145); the others have no PDF |
| The file of `pdf_fid` exists on disk and is readable | There is something to attach |

The file check is `myapi_payment_receipt_pdf_path($fid)`
(`includes/myapi.payment_receipt.inc`), the same one the mail formatter uses
before attaching the PDF.

- It returns `TRUE` when the mail was enqueued and never throws. An address
  that fails `valid_email_address()`, or a receipt that fails the three
  conditions, enqueues nothing and writes nothing.
- The row is left with the new `mail_to`, `queued` and `mail_time`.
  **`billing_snapshot`, the PDF and the status are not touched:** the address
  is valid for that one send.
- **The push is not sent again.**
- **Watchdog.** `Payment receipt @id: mail resent by user @uid to @to.`
  (`WATCHDOG_INFO`), or an error with the same three values when the item
  could not be created.
- **Two resends close together.** Each one ends on its own; the row shows the
  address and the outcome of the one that finished last.
- `myapi_payment_receipt_resend_default_to($receipt)` is the address the form
  starts with: `mail_to`, or the snapshot's e-mail on a row with no send
  recorded.

---

## Notification and push

`myapi_notification_create()` with type `payment_receipt_generated`; see
`docs/notification.md`.

- **Inbox:** the Spanish text.
- **Push:** `headings`/`contents` in `es` and `en` (`title_i18n`/`body_i18n`).
  OneSignal picks the language **of the OneSignal user**, not of each device:
  with SDK v5 the language is one property per user, shared by all their
  subscriptions, and set by the last device that opened a session or by the
  app (`OneSignal.User.setLanguage()`). A user with an iPhone in Spanish and an
  Android in English gets the Spanish text on both. A language other than
  `es`/`en` falls back to `en`.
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

## A voided receipt left without its PDF (SPEC 145)

A `voided` row whose render fails `MYAPI_PAYMENT_RECEIPT_MAX_ATTEMPTS` times
stays `voided` with a `NULL` `pdf_fid`, and nothing retries it again. The same
happens if the item could not be enqueued when the payment was cancelled, or
when the worker found the status changed. Nobody is served the original
meanwhile (the app answers `409`, `system/files/…` finds no row for the file),
but the unmarked file is still on disk and the payer cannot download the
voided PDF. There is no automatic recovery.

**Since SPEC 149 the fix is the *Reintentar* button** of the receipt's detail
(`admin/content/payment-receipts/<id>`), which also shows the reason of the
last failure. The commands below remain for a voided row that is **not** the
highest version of its payment, which the button does not cover.

**Detect it.** In the watchdog (`type = myapi`):

- `Payment receipt @id PDF failed (attempt 3 of 3), giving up: …`
- `Payment receipt not voided for payment @nid: …`
- `Payment receipt @id changed status while its PDF was rendered and could not be enqueued again: …`

Or straight from the table: every row it returns is waiting for a PDF. A row
voided less than a couple of minutes ago is simply still in the queue.

```bash
drush php-eval 'print_r(db_query("SELECT id, payment_nid, number, version FROM {myapi_payment_receipts} WHERE status = :s AND pdf_fid IS NULL", [":s" => "voided"])->fetchAll());'
```

**Fix it.** Solve the cause the watchdog names first (a full disk, an
unwritable private directory, a broken `billing_snapshot`), then enqueue the
receipt again with a fresh attempt counter and let the queue run:

```bash
drush php-eval 'DrupalQueue::get("myapi_payment_receipt")->createItem(["receipt_id" => 812, "attempts" => 0]);'
drush queue-run myapi_payment_receipt
```

Run drush as the web server's user. The worker ignores the item if the row is
no longer `voided` without a PDF, so enqueuing it twice is harmless. Locally:
`scripts/local/drush.sh php-eval '…'` and `make queue`.

An automatic sweep for this is out of scope.

---

## Deployment checklist

1. **`drush updb` right after uploading the code, then `drush cc all`.**
   - `myapi_update_7053()` maps `myapi_payment_receipt` to
     `MyapiHtmlMailSystem`.
   - `myapi_update_7054()` adds `myapi_payment_receipts.payer_uid`.
   - `drush cc all` registers the new queue and the hooks.

   **Do not leave a gap between the code and the update.** Until 7054 runs,
   the new code inserts `payer_uid` into a table that does not have it. The
   INSERT fails, `issue()` logs the error and swallows it (it never blocks the
   payment), and that payment is left **without a receipt for good**: nothing
   issues it again and there is no backfill. Every payment completed in that
   window is affected. If the deploy cannot be immediate, put the site in
   maintenance mode until `updb` has run.
2. **Check the private path** before deploying. `file_private_path` must be
   set and writable by the web user (`drush vget file_private_path`). Without
   it every receipt ends up `failed`: `file_prepare_directory()` fails and logs
   an error.
3. **Add the crontab line for the receipt queue** (`sudo crontab -u www-data
   -e`; check the drush path with `which drush`). Production drains each queue
   with its own line every minute, and the general `drush cron` runs hourly at
   best, or not at all (`docs/notifications-produccion.md`, step 6). Without
   this line, receipts would only go out with the general cron.

   ```cron
   * * * * * /usr/local/bin/drush -r /var/www/html queue-run myapi_payment_receipt >/dev/null 2>&1
   ```

   - **Retries included.** `drush queue-run` invokes
     `hook_cron_queue_info()` before it claims anything, and that hook releases
     the parked retries. One line every minute is normally one attempt per
     minute (see "When two attempts share a minute" above).
   - **Order of the lines:** this line runs side by side with the
     `myapi_mail_send` and `myapi_onesignal_push` ones. The mail and the push
     of a receipt are sent by those lines on the next minute.
4. No backfill: receipts start with the payments completed after the deploy.
5. **SPEC 149: `drush updb` right after uploading the code.**
   `myapi_update_7056()` adds `last_error` and `last_error_time` to
   `myapi_payment_receipts`. Until it runs, the `UPDATE` that stores a PDF
   names two columns the table does not have: every receipt generated in that
   window fails and is retried by the queue. Rows from before the update keep
   both columns `NULL`: an old `failed` shows no reason.
6. **SPEC 150: `drush updb` and `drush cc all`.** `myapi_update_7057()` adds
   `mail_to`, `mail_status` and `mail_time`, and there is one new route.
   Unlike the 7056, a gap between the code and the update breaks nothing: the
   mail still leaves, and each state that could not be stored is one error in
   the watchdog. Rows from before the update show "Sin registro de envío" and
   can be resent.

7. **`myapi_update_7059()`** adds `void_reason` and registers the mail key of
   the failure notice. In a gap between the code and the update, a deleted
   payment still voids its receipt, without the reason, and the notice's mail
   goes through the site's default mail system.

Locally, `make queue` drains the three queues in that order; the receipt
queue's `queue-run` releases the parked retries first.

---

## Tests

`tests/unit/PaymentReceiptIssueTest.php`:

- **Snapshot:** taken from the active row or from the profile, always six
  string keys. Since SPEC 144, the payment's own billing row wins over both
  with `billing_data_id = NULL`; without it the result is the same as before,
  and without the payment nid its table is not read.
- **Back-office billing block (SPEC 144):** the receipt mail goes to the
  block's address; in the verification, the creation in "Completado" and the
  Rule completion the billing row is written before the receipt row and the
  receipt carries it; a payment created pending keeps it for its later
  verification; editing a payment with a receipt changes neither. With an
  owner of the e-mail, `payer_uid`, "Pago aprobado" and "Comprobante
  generado" are that user's only.
- **Push per language:** a string item keeps the old payload byte for byte;
  per-language items, per-language truncation and the fallback between
  languages.
- **Emission:** one `pending` row with `version = 1`, the condominium's number
  and a 20-character code, enqueued under a transaction lock.
- **Idempotence:** repeated calls and a `failed` row issue nothing.
- **Re-issue (SPEC 145):** with a `voided` current receipt, version + 1 with
  the same number and condominium, another code, a fresh snapshot, `pending`,
  the counter untouched and the voided row intact; version 3 after a second
  voiding; a `pending`, `failed`, `generated` or `superseded` current receipt
  still blocks. The direct "Anulado" → "Completado" re-issues only a voided
  receipt, the verification path re-issues too, and the new version is
  generated and mailed with its own `…-v2.pdf`.
- **Voided PDF (SPEC 145):** a `voided` row without PDF is stored at the same
  URI, keeps its status, reuses the file without a second `file_usage` and
  sends nothing; a `voided` row with PDF and a `superseded` one are ignored; a
  row voided during the render is not `generated`, not mailed, and enqueued
  again, and if that re-enqueue itself fails the worker does not throw and
  logs an error; a failed render of a `voided` row never makes it `failed`.
- **No emission:** no unit, or a unit with no condominium.
- **Payer:** an `administrator` author with occupants 22 and 15 gives the
  payer 15, stored in `payer_uid`; a `backend` author gives the occupant.
- **Errors:** an exception does not propagate; the code-collision detector.
- **Worker:** `generated` with `pdf_fid`, the file URI, `REPLACE` and
  `file_usage`. A failure gives `failed`, parked with `attempts + 1` and
  absent from the queue the same cron drains. Also covered: an unwritable
  directory, a failed save, a missing receipt and an already `generated` row.
- **Retries:** simulated cron runs (release, then drain) give exactly one
  attempt per run. The third run's failure is final, with no mail and no
  notification. A failure that heals is `generated` on the next run, and
  `myapi_cron_queue_info()` releases the parked items while `myapi_cron()`
  does not.
- **Mail:** the params, the fallback to the account address, the language,
  only the payer, the `es` and `en` texts with their `<html lang>`, the
  anonymous greeting in both languages when the name is empty, the
  attachment, and a missing file. Since SPEC 145 the mail is not sent when
  its file is not the PDF of a `generated` receipt: voided and not rebuilt
  yet, voided and already rebuilt, or no row at all (cancelled on purpose,
  not retried), or the receipts cannot be read (retried); the mail of a
  re-issued version is sent with its own file. `SharedHelpersTest` covers the
  worker: a cancelled mail is dropped without retry, and `send = FALSE` alone
  is still retried. The mail
  goes to the stored payer even when
  the occupants changed, and a row without `payer_uid` uses the snapshot
  address in Spanish.
- **Triggers:** each of the three paths issues one receipt, and the
  `payment_approved` notice still goes once:
  - `myapi_payment_apply_verification()` and its presave transition;
  - the `pagos` branch of `myapi_node_insert()` for a payment created in
    "Completado";
  - the rule-completion branch of `myapi_node_update()`.

  The negatives issue nothing:
  - failed verification preconditions;
  - a payment created in "Pendiente de verificar" or "Nuevo";
  - a payment that stays pending;
  - a cancellation;
  - a re-save of a "Completado" payment.
- **Notification:** the inbox row against the data model, only the payer,
  the push through the real OneSignal worker, and no `security_code`
  anywhere.

- **Failure notice:** only after the third attempt, only to active
  administrators, escaped, none without a payment, and it never throws.
- **Payment deleted:** the receipt is voided with its reason and its PDF in the
  same request, from any status; an already voided one; a failed PDF, a taken
  lock and a failed write.
- **Reason of the failure (SPEC 149):** a failed attempt stores `last_error`
  and `last_error_time`, on a `voided` row too; the next failure overwrites
  it; 255 characters, not bytes; an empty or broken message; never written on
  a `generated` or `superseded` row, nor on a `voided` one with its PDF; a
  stored PDF, voided or not, clears both.
- **Lock (SPEC 149):** the worker takes and releases the receipt's lock, also
  when the render fails; with the lock taken the item is parked with the same
  attempts and nothing is rendered; a lock backend that throws is a failed
  attempt, not an exception.
- **Operator's retry (SPEC 149):** the five results. `generated` from `failed`
  and from `pending` with mail and push; `voided_generated` with nothing sent;
  `failed` with the reason on the row and no item in either queue, leaving a
  parked item's attempts alone; `locked` and `not_needed` change nothing
  (`generated`, `superseded`, voided with PDF, an earlier version, no such
  receipt); a row that changes during the render goes back to the queue. It
  never throws when the lock, the read or the write fails. One watchdog entry
  with the operator's uid and the result.

- **State of the mail (SPEC 150):** `queued` with the snapshot's address or
  the account's; `skipped` without an address or with an invalid one, kept as
  tried and cut to the column; nothing recorded for a voided PDF; `failed`
  when the item cannot be created. Through the real mail worker: `sent`,
  `failed` after the last attempt and `cancelled`, and still `queued` after an
  attempt that will be retried. `cancelled` lands on a voided row; the result
  stores the address of the item that finished; an item without a receipt id,
  or an outcome that is not one of the three, writes nothing; a state that
  cannot be stored is logged and the mail is enqueued anyway; a row written
  `queued` is corrected to `skipped` when the queue refuses the address.

`tests/unit/MailQueueResultCallbackTest.php` covers the result callback of the
mail queue (SPEC 150): the item with and without it; `sent`, `failed` only
after the third attempt and `cancelled`; nothing on an attempt that is
requeued; a missing function, one without the `myapi_` prefix, a built-in and
a value that is not a string are never called, and a missing function with
the prefix leaves one warning per lost outcome; an exception or an `Error`
inside the callback neither loses nor repeats the mail.

`tests/unit/PaymentReceiptsAdminPageTest.php` covers the resend (SPEC 150):
see [payment-receipts-list.md](payment-receipts-list.md#tests).

`tests/unit/PaymentReceiptVoidTest.php` covers `myapi_payment_receipt_void()`
and its call from `hook_node_update()` (SPEC 145).

`ModuleContractTest` covers the include, the queue's worker, and that
`myapi_cron_queue_info()` loads the file of the mail result callback.
