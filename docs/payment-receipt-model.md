# Payment receipts — data model (SPEC 138)

This is the internal data model of the payment receipts. It is **not a REST
endpoint** and it does not generate any PDF: it is the structure and the two
helpers the emission spec (point 2 to 4 of the task sheet) will build on.

A payment receipt is an **internal document, one per verified payment**. It has
nothing to do with the SRI — there is no access key, no XML and no
`001-001-…` format — and nothing to do with the monthly `recibo` that
`GET /api/v1/units/%/receipts` exposes: that one is the statement of account,
this one is the proof of a single payment.

Everything is created programmatically. `myapi_update_7051()` creates the three
tables and `myapi_update_7052()` creates the four condominium fields; both are
idempotent and skip whatever already exists.

---

## Condominium fields

Added to the `condominio` bundle by `myapi_update_7052()`. All four are
optional, with a text or number widget, and hidden from the node display.

| Field | Type | Settings | Label |
|---|---|---|---|
| `field_ruc` | `text` | `max_length` 255 (shared field), `text_processing` 0 | RUC / Cédula |
| `field_direccion` | `text` | `max_length` 255, `text_processing` 0 | Dirección |
| `field_telefono` | `text` | `max_length` 255 (shared field), `text_processing` 0 | Teléfono |
| `field_receipt_start_number` | `number_integer` | `min` 1, default 1 | Número inicial de comprobantes |

Two different lifetimes, and the difference matters:

- **`field_ruc`, `field_direccion` and `field_telefono` are read live** when a
  receipt is rendered. A regenerated PDF therefore shows the condominium's
  current address and phone, not the ones it had at emission time.
- **`field_receipt_start_number` is read only once**, while creating the
  condominium's counter row. Changing it afterwards does not renumber anything;
  the field description warns about this. It exists so a condominium that
  already numbered receipts by hand can continue from its last number.

> `field_ruc` and `field_telefono` already existed in the local site as shared
> fields (used by `tokens_payphone` and by the user profile), with
> `max_length` 255. The update respects the existing definition and only adds
> the `condominio` instance; changing the shared field would affect those other
> bundles too.

---

## Tables

### `myapi_receipt_billing_data`

Billing data of a payer, per user and unit.

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| `id` | serial | no | — | PK |
| `uid` | int unsigned | no | — | Owner of the data (`users.uid`) |
| `unit_nid` | int unsigned | no | — | Unit (`vivienda`) node |
| `first_name` | varchar 128 | no | — | Payer first names |
| `last_name` | varchar 128 | no | — | Payer last names |
| `document_number` | varchar 13 | no | — | Cédula or RUC, stored as typed |
| `email` | varchar 254 | no | — | |
| `address` | varchar 255 | no | `''` | |
| `phone` | varchar 20 | no | `''` | |
| `status` | varchar 16 | no | `active` | `active` / `inactive` / `deleted` |
| `created` | int | no | — | Unix timestamp |
| `changed` | int | no | — | Unix timestamp |

Index: `uid_unit_status (uid, unit_nid, status)`.

A user may keep **several rows per unit** — one per billing identity, so the
same user can invoice each unit under a different name. The rule "one `active`
per user and unit" is enforced by the endpoint code, not by the database:
MySQL has no partial unique indexes. Rows are never physically deleted: a
`DELETE` from the user moves them to `deleted` (SPEC 142) so the receipts that
point at them keep resolving.

### `myapi_payment_receipts`

One row per emitted version of a payment receipt.

| Column | Type | Null | Default | Notes |
|---|---|---|---|---|
| `id` | serial | no | — | PK |
| `condominium_nid` | int unsigned | no | — | Issuing condominium node |
| `number` | int unsigned | no | — | Sequential number within the condominium; shared by every version |
| `version` | int unsigned | no | 1 | Raised on regeneration |
| `payment_nid` | int unsigned | no | — | Payment (`pagos`) node |
| `billing_data_id` | int unsigned | yes | — | Source row of `myapi_receipt_billing_data`; `NULL` if the receipt was not built from one: from the profile, or from the payment's own row in `myapi_payment_billing_data` (SPEC 144). Billing rows are never deleted |
| `payer_uid` | int unsigned | yes | — | Payer resolved at emission (SPEC 140): whose data the snapshot holds and who gets the mail. `NULL` on rows created before SPEC 140. Added by `myapi_update_7054()` |
| `billing_snapshot` | text | no | — | JSON copy of the payer data at emission |
| `security_code` | varchar 20 | no | — | Code behind the QR: its verification URL (SPEC 147) |
| `pdf_fid` | int unsigned | yes | — | `file_managed.fid`; `NULL` while there is no PDF |
| `status` | varchar 16 | no | `pending` | See the receipt states below |
| `void_reason` | varchar 32 | yes | — | `payment_deleted` when the receipt was voided because its payment was deleted. `NULL` on any other row, also on one voided by a cancellation. Added by `myapi_update_7059()` |
| `last_error` | varchar 255 | yes | — | Exception message of the last failed PDF attempt, cut to 255 characters (SPEC 149). `NULL` when no attempt failed, and again once a PDF is stored. Added by `myapi_update_7056()` |
| `last_error_time` | int | yes | — | Unix timestamp of that attempt. `NULL` together with `last_error`. Added by `myapi_update_7056()` |
| `mail_to` | varchar 254 | yes | — | Address the receipt mail was last sent to, or tried on (SPEC 150). Added by `myapi_update_7057()` |
| `mail_status` | varchar 16 | yes | — | State of that last send; see the mail states below. `NULL` when no send was recorded. Added by `myapi_update_7057()` |
| `mail_time` | int | yes | — | Unix timestamp of the last change of `mail_status`. Added by `myapi_update_7057()` |
| `created` | int | no | — | Unix timestamp |

**`last_error` and `last_error_time` (SPEC 149).**

- Written on every failed attempt, by the queue worker and by the operator's
  retry, also on a `voided` row without a PDF (which keeps its status). A
  `voided` row that already has its PDF is not written.
- Set to `NULL` by the same `UPDATE` that stores `pdf_fid`.
- Rows from before `myapi_update_7056()` keep both `NULL`: an old `failed`
  shows no reason.
- The back office shows them in the receipt's detail
  ([payment-receipts-list.md](payment-receipts-list.md)); they are not in the
  list, the CSV or any API response.

**`mail_to`, `mail_status` and `mail_time` (SPEC 150).** They describe the
**last** send of the receipt mail, not a history: the full trail stays in the
watchdog.

| `mail_status` | Label in the back office | When |
|---|---|---|
| `queued` | En cola | The mail was enqueued and has no outcome yet |
| `sent` | Enviado | The mail server accepted it. It does not mean it reached the inbox |
| `failed` | No enviado | It failed the three attempts of the mail queue, or the queue item could not be created |
| `skipped` | Sin dirección válida | There was no address, or it was not valid, and nothing was enqueued |
| `cancelled` | Cancelado | The receipt was voided before the mail left (SPEC 145) |
| `NULL` | Sin registro de envío | Rows from before `myapi_update_7057()`, and rows without a PDF yet |

- Written `queued` or `skipped` when the mail is enqueued: after the PDF is
  stored, and on every resend by an operator.
- Written `sent`, `failed` or `cancelled` by
  `myapi_payment_receipt_mail_result()`, which the mail queue calls with the
  outcome. That write also stores the address of the item that finished, so
  after two sends close together the row describes one of them, whole.
- `mail_to` holds what was tried even when it was not a valid address
  (`skipped`), cut to 254 characters; it is `NULL` when there was none.
- A `cancelled` mail is recorded on the voided version it belonged to.
- The five values are the `MYAPI_PAYMENT_RECEIPT_MAIL_*` constants of
  `includes/myapi.payment_receipt.inc`.
- A row can stay `queued` if its queue item is lost: nothing reconciles it.
  The operator's resend starts a new send.
- `myapi_update_7057()` does not fill existing rows: the outcome of a past
  send cannot be recovered.
- The back office shows them in the "Correo" block of the receipt's detail
  ([payment-receipts-list.md](payment-receipts-list.md)); they are not in the
  list, the CSV or any API response. The writes are in
  [payment-receipt-issue.md](payment-receipt-issue.md#state-of-the-mail-spec-150).

Unique keys:

- `payment_version (payment_nid, version)` — a payment cannot have two rows
  with the same version.
- `condominium_number_version (condominium_nid, number, version)` — the second
  barrier against two simultaneous emissions taking the same number.
- `security_code` — a code identifies one version.

Index: `condominium_status (condominium_nid, status)`.

**Versions share the number.** All versions of the same payment have the same
`number`; each version has its own `security_code`, its own PDF and its own
snapshot of the payer data. The only regeneration that exists today is the
re-issue after a cancellation (SPEC 145): the payment's receipt was voided, the
payment is "Completado" again, and a new row is inserted with `version + 1`.
The previous version **stays `voided`**, it does not move to `superseded`: it
was voided, and that is what the back office must see. That is why a scanned
old PDF can be recognised as voided instead of looking valid.

**The current receipt** of a payment is the row with the highest `version`
(`myapi_payment_receipt_current()`, in `includes/myapi.payment_receipt.inc`). The app, the download, the voiding and
the emission all decide by it.

### `myapi_receipt_sequences`

One counter per condominium.

| Column | Type | Null | Notes |
|---|---|---|---|
| `condominium_nid` | int unsigned | no | PK; condominium node |
| `last_number` | int unsigned | no | Last number handed out; `0` when none has been emitted |
| `changed` | int | no | Unix timestamp of the last change |

The counter lives in its own table so the next number is reserved with
`SELECT … FOR UPDATE` inside the receipt's transaction, instead of
`MAX(number) + 1`, which two simultaneous emissions both read.

### `myapi_payment_billing_data`

Added by SPEC 144. Billing data an operator typed for **one payment** in the
back-office payment form. One row per payment, primary key `payment_nid`; the
six billing columns have the sizes of `myapi_receipt_billing_data`, plus the
operator's `uid`, `created` and `changed`. No status: the row is deleted with
the payment, or when the operator empties the block.

When it exists it wins over the payer's `active` row in the receipt snapshot,
and the receipt's `billing_data_id` stays `NULL`. Full description:
[payment-billing-form.md](payment-billing-form.md#data-model).

---

## Status catalogues

### Billing data

| Status | Meaning |
|---|---|
| `active` | The row the receipt uses. At most one per user and unit. |
| `inactive` | Saved but not selected. Can be edited and activated. |
| `deleted` | Deleted by the user. Not listed, edited or activated; kept for the receipts that already point at it. |

Constants: `MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE`,
`MYAPI_RECEIPT_BILLING_DATA_STATUS_INACTIVE` and
`MYAPI_RECEIPT_BILLING_DATA_STATUS_DELETED`.

SPEC 138 described `inactive` as "deactivated instead of deleted". Since
SPEC 142 that role belongs to `deleted`, and `inactive` only means "not
selected". The emission flow reads only the `active` row, so neither
`inactive` nor `deleted` rows ever reach a new receipt.

### Receipt

| Status | Meaning |
|---|---|
| `pending` | The row exists but the PDF has not been produced yet. |
| `generated` | The PDF was produced and stored. |
| `failed` | The PDF could not be produced; `last_error` says why. The number is kept so a retry reuses it. |
| `voided` | The payment was cancelled ("Anulado") and its receipt with it (SPEC 145). Its security code no longer verifies. `pdf_fid` is `NULL` until the PDF with the "ANULADO" watermark is stored. |
| `superseded` | A newer version of the same payment replaced this one. Reserved: no code produces it today. |

Constants: `MYAPI_PAYMENT_RECEIPT_STATUS_PENDING`, `_GENERATED`, `_FAILED`,
`_VOIDED` and `_SUPERSEDED`.

The normal flow is `pending` → `generated`; a failed generation leaves
`failed` and keeps the number for the retry. `voided` is a deliberate business
decision, not a technical failure.

### Voiding and re-issue (SPEC 145)

```
 payment → "Anulado"                       payment → "Completado" again
 ───────────────────                       ────────────────────────────
 current row pending/failed/generated      current row voided
   status  = voided                          INSERT same condominium_nid + number
   pdf_fid = NULL                                   version + 1, status = pending
   enqueue {receipt_id, attempts: 0}                new security_code + snapshot
        │                                    enqueue → generated, mail and push
        ▼                                    (the voided row is left as it is)
 worker renders the PDF again with the
 "ANULADO" watermark, over the original
 file, and fills pdf_fid. No mail, no push.
```

- **Voiding** is `myapi_payment_receipt_void($node)` in
  `includes/myapi.payment_receipt_void.inc`, called from `hook_node_update()`
  on any `* → "Anulado"` update (see
  [payment-workflow.md](payment-workflow.md#receipt-on-cancellation-and-on-re-completion-spec-145)).
  A payment without a receipt, or whose current receipt is already `voided`
  or `superseded`, is left alone. It never throws: a failure is logged and the
  payment is cancelled anyway.
- **The number is not given back** to the counter and is never reused for
  another payment.
- **`pdf_fid = NULL` means "the voided PDF does not exist yet".** While it
  lasts nobody downloads the original, neither the app (`409`) nor the back
  office (`system/files/…` finds no row for the file). The original file is
  not deleted: the worker overwrites it at the same URI, so no copy without
  the watermark is left on the server. The copy the payer received by e-mail
  is theirs to keep.
- **Every voided receipt gets a PDF**, also one that was still `pending` or
  `failed`.
- **Re-issue** is the `voided` branch of `myapi_payment_receipt_issue()`: see
  [payment-receipt-issue.md](payment-receipt-issue.md#re-issue-after-a-cancellation-spec-145).
  A re-issued receipt can be voided again; it is always the current row that
  is voided.
- There is no date or operator of the voiding, on the row or on the PDF.

### Deleting the payment

`hook_node_delete()` calls `myapi_payment_receipt_void_deleted($node)` for a
`pagos` node. The current receipt becomes `voided` with
`void_reason = 'payment_deleted'`, so its QR answers "Comprobante anulado".

- **The PDF is rendered in the same request**, not by the queue. Drupal runs
  the hook before removing the node, the last moment its amount, date and
  reference can be read. Each deletion with a receipt therefore takes the time
  of one PDF, which adds up when many payments are deleted at once.
- **If the PDF fails, or the worker holds the lock,** the receipt stays
  `voided` with a `NULL` `pdf_fid`: the unmarked original cannot be downloaded.
  "Reintentar" cannot fix it, because the payment is gone.
- **A payment cancelled before being deleted** keeps its receipt as it was,
  with no `void_reason`. If its watermarked PDF was still in the queue, it is
  rendered at that moment.
- **Nobody is notified**, and a failure never stops the deletion.
- Payments deleted before this existed keep their receipt as it was.

---

## `billing_snapshot`

`billing_snapshot` is a JSON object with **exactly** these six keys:

```json
{
  "first_name": "…",
  "last_name": "…",
  "document_number": "…",
  "email": "…",
  "address": "…",
  "phone": "…"
}
```

It is the payer's data **as it was at emission time**. A regenerated PDF is
built from a new snapshot taken from the billing row in force at that moment,
which is why the snapshot is stored per version and never shared. The
condominium's fiscal data is **not** in the snapshot: it is read live, as
explained above.

---

## Reserving the next number

```php
$transaction = db_transaction();
$number = myapi_payment_receipt_next_number($condominium_nid);
// insert the receipt row, then commit
```

`myapi_payment_receipt_next_number()` **must be called inside an open
transaction**. It throws `LogicException` otherwise: without a transaction the
row lock would be released before the receipt is inserted, and two emissions
could take the same number.

Inside the transaction it runs three statements:

1. `INSERT … ON DUPLICATE KEY UPDATE` creates the condominium's counter row
   with `last_number = field_receipt_start_number - 1`, or `0` when the field is
   empty. The no-op `UPDATE` branch makes the statement idempotent without ever
   resetting a counter that already exists.
2. `SELECT last_number … FOR UPDATE` locks that row until the transaction ends.
3. `UPDATE last_number = last_number + 1` and the new value is returned.

Consequences the emission spec must respect:

- **The PDF is generated after the commit.** Generating it inside the
  transaction would hold the row lock for the whole render and block every
  other emission for that condominium.
- **A rollback moves the counter back**, so the number is not lost.
- **A failed PDF keeps its number** (`status = failed`); the retry reuses it.
- **Gaps only appear through manual deletes.** Nothing in the flow skips a
  number.
- The start number is read **only while creating the counter row**. Changing
  `field_receipt_start_number` afterwards has no effect.

MySQL/MariaDB dependency, stated on purpose: `INSERT … ON DUPLICATE KEY UPDATE`
and `SELECT … FOR UPDATE` are not portable SQL. Production and local both run
MariaDB.

---

## Security code

`myapi_payment_receipt_security_code()` returns **20 characters** from:

```
23456789ABCDEFGHJKLMNPQRSTUVWXYZ
```

The 32 symbols exclude `0`, `O`, `1` and `I`, which makes the printed code
readable by a person and by an OCR. Each character comes from one byte of
`drupal_random_bytes(20)` masked with `& 31`; the mask is uniform because 256
is an exact multiple of 32, so the code carries about **100 bits** of entropy.

- The code is stored **without hyphens**. Grouping it for printing is the
  template's job.
- Each version has its own code.
- A collision with the unique key is not retried inside the generator: the
  emission code catches the duplicate and decides how many attempts are
  acceptable. That belongs to the emission spec.

### Verification URL (SPEC 147)

`myapi_payment_receipt_verify_url($security_code)` builds the absolute URL the
QR carries:

```
{base}/verificar/{security_code}
```

- `{base}` is the variable `myapi_receipt_verify_base_url`, defaulting to
  `MYAPI_PAYMENT_RECEIPT_VERIFY_BASE_URL` (`https://sistema.crespcord.com`),
  without a trailing slash.
- It does not use `$base_url` or `url()`: they are not reliable in the queue.
- An empty code gives `''`, and the PDF draws no QR.

The page behind that URL is documented in `docs/payment-receipt-verify.md`.

---

## Installation

- `myapi_update_7051()` creates `myapi_receipt_billing_data`,
  `myapi_payment_receipts` and `myapi_receipt_sequences` with
  `drupal_get_schema_unprocessed()` + `db_create_table()`, skipping any table
  that already exists.
- `myapi_update_7052()` creates the four condominium fields and their
  instances, skipping any field or instance that already exists.
- `myapi_update_7054()` (SPEC 140) adds `myapi_payment_receipts.payer_uid`,
  skipping it when the column already exists.
- `myapi_update_7055()` (SPEC 144) creates `myapi_payment_billing_data`,
  skipping it when the table already exists.
- `myapi_update_7056()` (SPEC 149) adds `myapi_payment_receipts.last_error`
  and `last_error_time`, each only when it does not exist.
- `myapi_update_7057()` (SPEC 150) adds `myapi_payment_receipts.mail_to`,
  `mail_status` and `mail_time`, each only when it does not exist. It writes
  no row.
- `myapi_update_7059()` adds `myapi_payment_receipts.void_reason`, only when it
  does not exist, and registers the `payment_receipt_failed_admin` mail key.
- Running any of these updates again is a no-op, and a second `drush updb` reports no
  pending updates.

---

## Who can read the PDF

Added by SPEC 143. The PDF lives in
`private://payment_receipts/{condominium_nid}/{Y}/{m}/receipt-{number}-v{version}.pdf`
(SPEC 140), and there are exactly **two ways** to read it:

| Way | Who | Which version | Decided in |
|-----|-----|---------------|------------|
| `GET /api/v1/payments/{id}/receipt` with a Bearer token ([doc](payment-receipt-download.md)) | The **payer** (`payer_uid` of the row), while they own or occupy the payment's unit | The current one (highest `version`), when it is `generated`, or `voided` with its watermarked PDF | `resources/payment_receipt.resource.inc` |
| `system/files/payment_receipts/…` with a back-office session | uid 1, `administrator` and `backend`: every receipt. `administrador edificio`: the receipts whose `condominium_nid` is one of their assigned condominiums | Any version and any status, as long as the row has a `pdf_fid` | `myapi_file_download()` → `includes/myapi.payment_receipt_access.inc` |

Why two:

- **The app authenticates with a token, the back office with a session.** The
  payer's Drupal session (if any) never opens the file: `system/files/…`
  answers `403` to every account outside the back-office roles, the payer
  included.
- **Only the payer, in the app.** The PDF carries the payer's ID number, phone
  and address, and SPEC 140 already emails it to the payer only. Another
  resident of the unit sees `receipt: null` and gets a `404`.
- **The back office sees everything that was issued**, superseded and voided
  versions included, because that is what it has to answer questions about.
  After a re-issue it still opens the voided `…-v1.pdf`, which the app no
  longer reaches. A voided row whose watermarked PDF is not stored yet has no
  `pdf_fid`, so its original file is denied to everyone meanwhile.
  The roles are the ones that read claim files (SPEC 49 and 65), from the same
  list.

The file hook recognises a receipt by the `private://payment_receipts/` prefix
**before any query**, and is asked after the claim, provider and service
request owners. A file under that directory that no row of
`myapi_payment_receipts` points at is denied to everyone, uid 1 included:
without a row there is no condominium to decide with, and an orphan file is
checked on the server, not over HTTP.

---

## Out of scope

This spec does not include: PDF generation, template, QR or barcode drawing;
emission when a payment is verified; storing the PDF and emailing it; the
download endpoints; the public page behind the QR (added later by SPEC 147,
`docs/payment-receipt-verify.md`); RUC or cédula
validation; and filling in the fiscal data of the existing condominiums.
