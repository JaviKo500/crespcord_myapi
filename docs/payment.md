## GET /api/v1/units/{unit_id}/payments

Returns a paginated list of `pagos` nodes (exposed as `payments`) belonging to
`unit_id`, visible only to the authenticated user who is the owner or occupant
of that unit — same access rule as `GET /api/v1/units`. Read-only: no
create/update/delete, no single-payment detail endpoint.

**Authentication:** required (Bearer access token)

**Headers**
| Header | Value |
|--------|-------|
| Authorization | Bearer `<access_token>` |

**Query parameters**
| Param | Default | Notes |
|-------|---------|-------|
| `page` | `1` | 1-based. Any non-positive-integer value falls back to the default silently (no `422`). |
| `limit` | `20` | Clamped to `[1, 50]`. Any non-positive-integer or out-of-range value falls back to the default/clamp silently. Special value `-1` disables pagination entirely: every matching payment is returned in one response, `page` is forced to `1`, and `total_pages` is `1` (or `0` when `total` is `0`). |
| `sort` | `desc` | `asc` or `desc`, applied to the day of `payment_date` (first 10 characters of `field_fecha_de_pago_value`), then to `id`. Any other value falls back to `desc`. |
| `date_from` | absent = no lower bound | ISO `YYYY-MM-DD`. When valid, keeps only payments with `payment_date >= date_from`. Any malformed or non-calendar value (e.g. `2026-13-40`, `01-06-2026`, `hoy`) is ignored silently (no `422`), as if absent. |
| `date_to` | absent = no upper bound | ISO `YYYY-MM-DD`. When valid, keeps only payments with `payment_date <= date_to`. Same silent-ignore rule as `date_from`. |

**Success response (200)**
```json
{
  "success": true,
  "data": {
    "payments": [
      {
        "id": 902,
        "title": "Pago julio 2026",
        "unit_id": 45,
        "payment_date": "2026-07-05",
        "status": "Aprobado",
        "payment_method": "Transferencia",
        "reference": "TRX-88213",
        "amount": 187.32,
        "detail": "Pago correspondiente a la cuota de julio",
        "file_id": 55,
        "bank_id": 7,
        "bank_name": "Banco Pichincha",
        "receipt": {
          "number": "000008",
          "status": "available",
          "issued": "2026-07-06T10:15:00",
          "download_url": "https://host/api/v1/payments/902/receipt"
        }
      }
    ],
    "pagination": {
      "total": 4,
      "page": 1,
      "limit": 20,
      "total_pages": 1
    }
  }
}
```

A unit with no payments in a state other than `Nuevo` gets `{"payments": [],
"pagination": {"total": 0, "page": 1, "limit": 20, "total_pages": 0}}` with
`200` (not an error). Requesting a page beyond the last one also returns `200`
with `payments: []` (not an error).

Notes:
- Access rule: the authenticated user must be the owner or occupant of
  `unit_id`, using the same `myapi_unit_related_nids()` lookup as
  `GET /api/v1/units` (owner via `field_propietario`, occupant via
  `field_ocupante` legacy single-value or `field_ocupantes` current
  multi-value, evaluated as OR).
- `unit_id` that does not belong to the authenticated user and `unit_id` that
  does not exist at all return the exact same `403 unit_access_denied` — the
  response never reveals whether a unit exists.
- Only published (`status = 1`) `pagos` nodes are returned.
- The state criterion is **by exclusion**: every payment whose
  `field_estado_pago` is **not** `Nuevo` is exposed. Payments in state `Nuevo`,
  and payments with no `field_estado_pago` row at all, are silently excluded
  from both the `payments` list and the `pagination.total` count — they behave
  as if they did not exist for this endpoint. Because the criterion is
  exclusion, if the business adds a new state (e.g. an internal draft) it will
  be exposed automatically unless it is also called `Nuevo`; the excluded value
  is centralized in the `MYAPI_PAYMENT_EXCLUDED_STATUS` constant so it can be
  adjusted in one place.
- Every payment includes exactly 13 keys: `id`, `title`, `unit_id`,
  `payment_date`, `status`, `payment_method`, `reference`, `amount`, `detail`,
  `file_id`, `bank_id`, `bank_name`, `receipt` (see mapping table below). `amount`, `detail`,
  `file_id`, `bank_id`, `bank_name` (or any text field) are `null` when the node
  has no row in that field's storage table — no other transformation or business
  validation is applied (e.g. `status`/`payment_method` are the raw stored text,
  not validated against a fixed list; `payment_date` is a raw string, not
  reformatted). `file_id` is only the managed-file id (`fid`); the file itself is
  not served by this endpoint. `bank_id` and `bank_name` are `null` **together**
  when the payment has no bank (e.g. a cash payment).
- `receipt` is the payment receipt as the authenticated user sees it: **the
  same object, with the same rules, as in
  [`GET /api/v1/payments/{id}`](#get-apiv1paymentsid)** (`number`, `status`,
  `issued`, `download_url`). It is `null` when the payment has no receipt yet
  or when the user is not the payer of the receipt; the key is always present.
  A payment whose receipt can be downloaded is the one with
  `receipt.status = "available"` (or `"voided"`) and a non-null
  `receipt.download_url`.
- `total`/`total_pages` in `pagination` reflect the unpaginated count of the
  **filtered** set (estado `<> 'Nuevo'`, plus `date_from`/`date_to` if any), not
  the unit's full payment count. `total_pages` is `0` when `total` is `0`.
- Sorting is always by the **day** of `payment_date`
  (`SUBSTR(field_fecha_de_pago_value, 1, 10)`); there is no other sort field.
  The time half is ignored on purpose: a payment created from the API stores
  the server clock (`2026-12-09T17:24:38`), while the back-office form — the
  field has day granularity — rewrites it to `T00:00:00` on every save,
  approval included. Ordering by the whole value would put the payments never
  saved from the form (e.g. the cancelled ones) above every approved payment of
  the same day. Payments sharing the same day are broken by `id` (`nid`) in the
  same direction as `sort`, so within a day the newest payment comes first on
  `desc`, and the order is deterministic and stable across requests and pages
  (no row can shift between pages on repeated calls).

**Date-range filter (`date_from` / `date_to`)**

Both bounds are optional and independent: you may send only `date_from`, only
`date_to`, both, or neither. They filter on `payment_date` inclusively on both
ends.

- Comparison is made on the first 10 characters of `field_fecha_de_pago_value`
  (`SUBSTR(..., 1, 10)`), so a payment stored as either `2026-07-05` or
  `2026-07-05T00:00:00` is **included** by `date_to=2026-07-05` — the time
  suffix never pushes the last day out of range.
- The filter is applied **before** pagination and sorting, so `page`, `limit`
  and `sort` operate over the already-filtered set.
- Payments with no `field_fecha_de_pago` row (`payment_date = null`) are
  **excluded** whenever at least one bound is active — a payment without a date
  cannot belong to a date range.
- Invalid values (bad format or non-calendar dates) are ignored per bound, and
  an inverted range (`date_from > date_to`) drops the whole filter, so the
  endpoint responds exactly as if no range had been sent. No `422` is raised
  for either case — this mirrors the lax handling of `page`/`limit`/`sort`.

Example: `GET /api/v1/units/45/payments?date_from=2026-07-01&date_to=2026-07-31`
returns only payments whose `payment_date` falls within July 2026 inclusive.

**Data model assumptions**

This endpoint reads directly from Drupal 7's Field API storage tables instead of
going through the Field API, for query simplicity. A future schema change to any
of the fields below (rename, single→multi-value, bundle move, type change) will
silently break this endpoint without a Drupal update warning. `field_valor` is
single-value and mapped 1:1. Note that `field_vivienda`, `field_referencia` and
`field_valor` are shared with other content types; the `n.type = 'pagos'`
condition and the per-join `entity_id` binding keep the query scoped to payment
nodes only.

| Drupal field | JSON key | Type | `NULL` rule |
|---|---|---|---|
| `nid` | `id` | int | never `NULL` |
| `title` | `title` | string | never `NULL` |
| `field_vivienda_target_id` | `unit_id` | int | never `NULL` (it is the query filter) |
| `field_fecha_de_pago_value` | `payment_date` | string | `NULL` if no row |
| `field_estado_pago_value` | `status` | string | never `NULL` (inner join `<> 'Nuevo'`) |
| `field_forma_de_pago_value` | `payment_method` | string | `NULL` if no row |
| `field_referencia_value` | `reference` | string | `NULL` if no row |
| `field_valor_value` | `amount` | float | `NULL` if no row |
| `field_detalle_value` | `detail` | string | `NULL` if no row |
| `field_archivo_fid` | `file_id` | int | `NULL` if no file attached |
| `field_banco_tid` | `bank_id` | int | `NULL` if no bank (e.g. cash) |
| `taxonomy_term_data.name` | `bank_name` | string | `NULL` when `bank_id` is `NULL` |

| Table | Relevant columns | Use |
|---|---|---|
| `node` | `nid`, `title`, `type`, `status` | `pagos` nodes. |
| `field_data_field_vivienda` | `entity_id`, `field_vivienda_target_id` | Payment → unit relation (`unit_id`). Main filter of the endpoint. |
| `field_data_field_estado_pago` | `entity_id`, `field_estado_pago_value` | `status`. Inner join filtered to `<> 'Nuevo'`; state `Nuevo` and payments with no estado row are excluded. |
| `field_data_field_fecha_de_pago` | `entity_id`, `field_fecha_de_pago_value` | `payment_date`. Default sort column and date-range filter column. |
| `field_data_field_forma_de_pago` | `entity_id`, `field_forma_de_pago_value` | `payment_method`, text. |
| `field_data_field_referencia` | `entity_id`, `field_referencia_value` | `reference`, text. |
| `field_data_field_valor` | `entity_id`, `field_valor_value` | `amount`, `decimal`, mapped 1:1. |
| `field_data_field_detalle` | `entity_id`, `field_detalle_value` | `detail`, text. Left join. |
| `field_data_field_archivo` | `entity_id`, `field_archivo_fid` | `file_id`, managed-file reference. Left join; only the `fid` is exposed. |
| `field_data_field_banco` | `entity_id`, `field_banco_tid` | `bank_id`, taxonomy term (`bancos`). Left join. |
| `taxonomy_term_data` | `tid`, `name` | `bank_name`. Left-joined on `field_banco_tid`. |
| `myapi_payment_receipts` | `payment_nid`, `version`, `payer_uid`, `status`, `number`, `pdf_fid`, `created` | `receipt`. One separate query for the whole page (the current version of each payment), not a join. |

**Possible errors**
| Code | `error_code` | When |
|------|--------------|------|
| 401  | `missing_authorization` | `Authorization` header is absent or does not match the `Bearer <token>` pattern. |
| 401  | `invalid_token` | Access token not found in the database, already revoked, expired, or the associated user does not exist or is blocked (`status = 0`). |
| 403  | `unit_access_denied` | `unit_id` is not owned/occupied by the authenticated user, or does not exist. Both cases return the same error — the response never distinguishes them. |
| 405  | `method_not_allowed` | Any HTTP method other than GET. |

Error envelope:
```json
{
  "success": false,
  "error_code": "unit_access_denied",
  "error": "No tienes acceso a esta unidad."
}
```

`error_code` is a stable, language-independent key; `error` is translated
according to the `Accept-Language` header (`es`/`en`, default `es`). See
[i18n.md](i18n.md).

---

## POST /api/v1/payments

Creates a `pagos` node (a payment) for the authenticated user. The request is
`multipart/form-data` (fields plus an optional file), not JSON. The input
contract is in **English** (`unit_id`, `reference`, `amount`, …), mapped to the
internal Drupal fields. The target unit travels in the body (`unit_id`), so the
route is **flat** — there is no nested `POST /api/v1/units/{unit_id}/payments`.
The payment is always created in state `"Pendiente de verificar"`, regardless of
what the client sends.

Out of scope of this endpoint: editing, deleting or verifying a payment, and
serving/downloading the attached receipt.

> **This is not the only door a payment can come in through.** Since SPEC 130
> there is a second one: `POST /api/v1/bot/payments`, which the WhatsApp bot in
> n8n calls with the reading it made of a receipt. It creates the **same**
> `pagos` node as this endpoint — same helpers, same forced
> `"Pendiente de verificar"`, same email to the `backend` role — and the two
> are told apart only by `field_canal` (`app` vs `bot`), which no response
> exposes. Both share the write helpers in
> `includes/myapi.payment_write.inc`, so a change to how a payment node is
> built affects both; see [bot.md](bot.md) for its contract. The listing, the
> detail and the cancel endpoints below do **not** distinguish the channel: a
> bot payment appears in them as one more.

**Authentication:** required (Bearer access token). The authenticated user must
be the **owner or occupant** of `unit_id` (same rule as
`GET /api/v1/units/{unit_id}/payments`).

**Headers**
| Header | Value |
|--------|-------|
| Authorization | Bearer `<access_token>` |
| Content-Type | `multipart/form-data` |

**Request body (form-data fields)**
| Field | Required | Type | Rule |
|-------|----------|------|------|
| `unit_id` | **yes** | int (nid) | Integer > 0. The node must exist, be a published `vivienda`, and the user must own or occupy it. Non-existent / wrong type / unpublished → `422 invalid_field`; not owned/occupied → `403 unit_access_denied`. |
| `reference` | **yes** | string | Non-empty, `check_plain`-sanitized, ≤ 255 chars. Must not duplicate another payment's reference **in the same unit** → `409 duplicate_reference`. |
| `amount` | **yes** | decimal | Numeric and strictly **> 0**. Otherwise → `422 invalid_amount`. |
| `payment_method` | **yes** | string | Must be a **key** of the field's `allowed_values` (not the visible label). Otherwise → `422 invalid_payment_method`. |
| `bank_id` | **conditional** | int (tid) | **Optional when `payment_method` is cash** (`Efectivo`, matched case-insensitively); **required** otherwise. When present (even for cash): integer > 0 and a term of the `bancos` vocabulary, else → `422 invalid_bank`. Absent with a non-cash method → `422 missing_field`. Absent with cash → the payment is stored with no bank. |
| `payment_date` | no | string | ISO `YYYY-MM-DD` (normalized to `T00:00:00`) or `YYYY-MM-DDTHH:MM:SS`. Invalid format/date → `422 invalid_date`. **Absent → server time** `date('Y-m-d\TH:i:s')`. |
| `file` | no | file | Optional receipt. See file rules below. |
| `field_estado_pago` | — | — | **Ignored.** Always forced to `"Pendiente de verificar"`. |
| `detail` / `field_detalle` | — | — | **Ignored.** Never accepted or stored. |
| `channel` / `field_canal` | — | — | **Ignored.** Always forced to `"app"`. The channel is decided by the door the request came in through, never by the caller. |
| `field_banco_emisor` / `field_banco_destino` / `field_comprobante_ocr` | — | — | **Ignored.** Never accepted from this endpoint; they stay empty on every payment the app creates. See [Internal node fields](#internal-node-fields-not-exposed-by-any-endpoint). |

**Attached file (`file`)**
| Aspect | Rule |
|--------|------|
| Extensions | `pdf`, `jpg`, `jpeg`, `png` |
| Size | ≤ 5 MB (`file_validate_size`) |
| Real MIME | Must be one of `application/pdf`, `image/jpeg`, `image/png` (checked with `finfo`). A file whose real content does not match (e.g. a `.php` renamed to `.pdf`) → `422 invalid_file_type`. |
| Storage | Saved as a **permanent** managed file in `private://comprobantes_pago/`, with a `file_usage` row tied to the node. |
| Requirement | The site must have the **private file system** configured. If the directory cannot be prepared, the request fails with `422 invalid_file` and nothing is created. |

The server also sets: `node->type = pagos`, `node->title = "Pago {reference} -
{YYYY-MM-DD}"` (autogenerated), `node->uid` = authenticated user, `node->status
= 1`, `field_estado_pago = "Pendiente de verificar"`, `field_canal = "app"`.

**Side effect — email to the back office.** Once the payment is committed, the
detail email `payment_created_admin` is **enqueued** for every active user
holding the `backend` role, with a `Revisar pago` button pointing at
`node/{nid}/edit`. It is deferred (sent by the `myapi_mail_send` queue worker
on the next cron run) and best-effort: nobody holding the role, or a failure to
enqueue, changes nothing about the `201`. Full contract in
[payment-workflow.md](payment-workflow.md#email-to-the-back-office-on-registration).

**Success response (201)**
```json
{
  "success": true,
  "data": {
    "payment": {
      "id": 87,
      "title": "Pago 000123 - 2026-07-09",
      "unit_id": 12,
      "payment_date": "2026-07-09T14:30:00",
      "status": "Pendiente de verificar",
      "payment_method": "Transferencia",
      "reference": "000123",
      "amount": 45.90,
      "bank_id": 7,
      "bank_name": "Banco Pichincha",
      "file_id": 55,
      "file_name": "000123.pdf",
      "detail": null,
      "receipt": null
    }
  },
  "message": "Pago registrado correctamente."
}
```

`receipt` is always `null` here: a payment that has just been created has no
receipt yet. The key is present so the app keeps a single `payment` model; see
[`GET /api/v1/payments/{id}`](#get-apiv1paymentsid) for its shape.

`file_id` and `file_name` are `null` when no file is attached. `file_name` is
the stored filename (`drupal_basename` of the `private://…` URI, including any
rename suffix Drupal added on a name collision); neither the URI nor a public
URL is exposed. The `fid` is exposed so a future authenticated download endpoint
can serve the receipt.

`detail` (`field_detalle`) is always `null` on creation — this endpoint never
accepts or sets it. It is included here for shape consistency with
`GET /api/v1/units/{unit_id}/payments` and with the response of
`PUT /api/v1/payments/{id}/cancel`, which is the only endpoint that writes it.

`bank_id` and `bank_name` are `null` **together** when the payment has no bank
(e.g. a cash payment sent without `bank_id`). `bank_name` is the `bancos` term
name, sanitized with `check_plain()`.

**Possible errors**
| Code | `error_code` | When |
|------|--------------|------|
| 401  | `missing_authorization` | `Authorization` header absent or not a `Bearer <token>`. |
| 401  | `invalid_token` | Access token invalid, revoked, expired, or its user is missing/blocked. |
| 403  | `unit_access_denied` | The authenticated user does not own or occupy `unit_id`. Nothing is created. |
| 405  | `method_not_allowed` | Any method other than `POST` on `/api/v1/payments`. |
| 409  | `duplicate_reference` | A payment with the same `reference` already exists **in that unit** (uniqueness is per unit, not global). |
| 422  | `missing_field` | A required field is absent (`@field` names it): `unit_id`, `reference`, `amount`, `payment_method`, or `bank_id` when the method is not cash. |
| 422  | `invalid_field` | `unit_id` does not exist, is unpublished, or is not a `vivienda`. |
| 422  | `invalid_amount` | `amount` is not numeric, or is `0` / negative. |
| 422  | `invalid_payment_method` | `payment_method` is not a key of the field's `allowed_values`. |
| 422  | `invalid_bank` | `bank_id` (when present) does not exist or is not in the `bancos` vocabulary. |
| 422  | `invalid_date` | `payment_date` has an invalid format or an impossible date. |
| 422  | `invalid_file` | Attached file fails extension/size validation, upload failed, or the private directory could not be prepared. |
| 422  | `invalid_file_type` | Attached file's real MIME is not `application/pdf` / `image/jpeg` / `image/png`. |

Validation runs in order and each check aborts before anything is created — a
rejected request never leaves a partial node or an orphan file. See
[i18n.md](i18n.md) for the translated `error`/`message` text.

**Example (bank transfer, with file):**
```bash
curl -i -X POST https://host/api/v1/payments \
  -H 'Authorization: Bearer <access_token>' \
  -F 'unit_id=12' \
  -F 'reference=000123' \
  -F 'amount=45.90' \
  -F 'payment_method=Transferencia' \
  -F 'bank_id=7' \
  -F 'payment_date=2026-07-09T14:30:00' \
  -F 'file=@comprobante.pdf'
```

**Example (cash, no bank, no file):**
```bash
curl -i -X POST https://host/api/v1/payments \
  -H 'Authorization: Bearer <access_token>' \
  -F 'unit_id=12' \
  -F 'reference=000124' \
  -F 'amount=20.00' \
  -F 'payment_method=Efectivo'
# 201 → payment.bank_id and payment.bank_name are null
```

---

## PUT /api/v1/payments/{id}/cancel

Cancels a payment belonging to the authenticated user's unit (owner or
occupant) by rewriting `field_estado_pago` to `"Anulado"`, but **only** when
its current status is exactly `"Pendiente de verificar"`. Any other status
(including an already-cancelled payment) returns `409 payment_not_pending`
without modifying the node. The node, its attached file (`field_archivo`) and
`file_usage` are always preserved — this is a soft-cancel, not a delete.

Out of scope of this endpoint: reverting unit/condominium balances (they are
never moved while a payment is `"Pendiente de verificar"`, per
`22-verificar-pago-actualizar-saldos`), cancelling `rules_scheduler` tasks
(only cancelled on successful verification), deleting the node or the
attachment, and reactivating a cancelled payment (no undo endpoint).

**Authentication:** required (Bearer access token). The authenticated user
must be the **owner or occupant** of the payment's unit (same rule as
`GET /api/v1/units/{unit_id}/payments` and `POST /api/v1/payments`).

**Headers**
| Header | Value |
|--------|-------|
| Authorization | Bearer `<access_token>` |
| Content-Type | `application/json` |

**Request body (optional)**
```json
{ "reason": "Comprobante duplicado" }
```

| Field | Required | Type | Rule |
|-------|----------|------|------|
| `reason` | no | string | If present: `trim()`-ed first. Empty after trim (or `null`/absent) is treated as "no reason" — `field_detalle` is left untouched. Otherwise: ≤ 255 chars (same limit as `field_detalle_value`) and `check_plain`-sanitized. Over 255 chars → `422 invalid_field` with `@field = "reason"`, and the payment is **not** cancelled. |

**Success response (200)**
```json
{
  "success": true,
  "data": {
    "payment": {
      "id": 87,
      "title": "Pago 000123 - 2026-07-09",
      "unit_id": 12,
      "payment_date": "2026-07-09T14:30:00",
      "status": "Anulado",
      "payment_method": "Transferencia",
      "reference": "000123",
      "amount": 45.90,
      "bank_id": 7,
      "bank_name": "Banco Pichincha",
      "file_id": 55,
      "file_name": "000123.pdf",
      "detail": "Comprobante duplicado",
      "receipt": null
    }
  },
  "message": "Pago anulado correctamente."
}
```

`detail` is `null` when `reason` was absent/empty, otherwise it holds the
sanitized `reason`. Every other key follows the same rules as the `201`
response of `POST /api/v1/payments`; `status` is always `"Anulado"` on
success, and `receipt` is always `null`.

**Possible errors**
| Code | `error_code` | When |
|------|--------------|------|
| 401  | `missing_authorization` | `Authorization` header absent or not a `Bearer <token>`. |
| 401  | `invalid_token` | Access token invalid, revoked, expired, or its user is missing/blocked. |
| 403  | `unit_access_denied` | The authenticated user does not own or occupy the unit referenced by the payment (or the payment has no unit at all). The payment is not modified. |
| 404  | `payment_not_found` | `id` is not a positive integer, does not correspond to any node, or the node is not of type `pagos`. Both cases return the same error — the response never reveals which. |
| 405  | `method_not_allowed` | Any HTTP method other than `PUT`. |
| 409  | `payment_not_pending` | The payment's current `field_estado_pago` is not exactly `"Pendiente de verificar"` (e.g. `"Nuevo"`, `"Completado"`, or already `"Anulado"`). The node is not modified — cancelling the same payment twice fails on the second call. |
| 422  | `invalid_field` | `reason` exceeds 255 characters (`@field = "reason"`). The payment is not cancelled. |

Validation order: authentication (401) → payment existence/type (404) → unit
access (403) → current status (409) → `reason` (422) → apply the cancellation.
Each check aborts before anything is modified. See [i18n.md](i18n.md) for the
translated `error`/`message` text.

**Example (with reason):**
```bash
curl -i -X PUT https://host/api/v1/payments/87/cancel \
  -H 'Authorization: Bearer <access_token>' \
  -H 'Content-Type: application/json' \
  -d '{"reason":"Comprobante duplicado"}'
```

**Example (no reason):**
```bash
curl -i -X PUT https://host/api/v1/payments/87/cancel \
  -H 'Authorization: Bearer <access_token>'
# 200 → payment.status = "Anulado", payment.detail unchanged (likely null)
```

---

## GET /api/v1/payments/{id}

Returns the full detail of a single payment belonging to the authenticated
user's unit (owner or occupant), provided its `field_estado_pago` is not
`"Nuevo"` — same visibility criterion as
`GET /api/v1/units/{unit_id}/payments`. Read-only: no `PUT`/`DELETE` other than
`PUT /api/v1/payments/{id}/cancel`.

Out of scope of this endpoint: modifying the payment, showing payments in
state `"Nuevo"` (treated as not found, same as an unknown `id`), and
downloading the attached file (`file_id`/`file_name` are exposed, but there is
no download endpoint).

**Authentication:** required (Bearer access token). The authenticated user
must be the **owner or occupant** of the payment's unit (same rule as
`GET /api/v1/units/{unit_id}/payments`, `POST /api/v1/payments` and
`PUT /api/v1/payments/{id}/cancel`).

**Headers**
| Header | Value |
|--------|-------|
| Authorization | Bearer `<access_token>` |

No request body or query parameters.

**Success response (200)**
```json
{
  "success": true,
  "data": {
    "payment": {
      "id": 87,
      "title": "Pago 000123 - 2026-07-09",
      "unit_id": 12,
      "payment_date": "2026-07-09T14:30:00",
      "status": "Completado",
      "payment_method": "Transferencia",
      "reference": "000123",
      "amount": 45.90,
      "bank_id": 7,
      "bank_name": "Banco Pichincha",
      "file_id": 55,
      "file_name": "000123.pdf",
      "detail": null,
      "receipt": {
        "number": "000008",
        "status": "available",
        "issued": "2026-12-01T10:15:00",
        "download_url": "https://host/api/v1/payments/87/receipt"
      }
    }
  }
}
```

No `message` on success — this is a read-only endpoint. The response reuses
the same 14-key shape as `POST /api/v1/payments` and
`PUT /api/v1/payments/{id}/cancel` (it includes `file_name` and `receipt`,
unlike the 12-key shape of `GET /api/v1/units/{unit_id}/payments`), following
the same `null` rules for `bank_id`/`bank_name` and `file_id`/`file_name`.

**`receipt`** (SPEC 143) is the payment receipt (the internal PDF issued when
the payment is verified), as the authenticated user sees it. It is `null` or
this object:

| Key | Type | Notes |
|-----|------|-------|
| `number` | string | Receipt number, six digits (`"000008"`). |
| `status` | string | `"pending"` while the PDF is being produced (or its production failed and is being retried), `"available"` once it can be downloaded, `"voided"` when the payment was cancelled and its receipt with it (SPEC 145). |
| `issued` | string | When the receipt was issued, ISO 8601 without offset (`Y-m-d\TH:i:s`, site time). |
| `download_url` | string\|null | Absolute URL of [`GET /api/v1/payments/{id}/receipt`](payment-receipt-download.md). `null` while `status` is `"pending"`, and while a `"voided"` receipt's PDF with the "ANULADO" watermark has not been produced yet. It needs the same `Authorization: Bearer` header as the rest of the API. |

`receipt` is `null` when:

- the payment has no receipt (it is not verified yet, or it was verified before
  receipts existed);
- the authenticated user is not the **payer** of the receipt — another owner or
  occupant of the same unit sees the payment, but `receipt: null`.

A **voided** receipt is not `null` (SPEC 145): the payer keeps seeing it, with
`status: "voided"`, and downloads the PDF with the "ANULADO" watermark:

```json
"receipt": {
  "number": "000008",
  "status": "voided",
  "issued": "2026-12-01T10:15:00",
  "download_url": "https://host/api/v1/payments/87/receipt"
}
```

`"voided"` is a third value of `receipt.status`: a client that models it as a
strict enum must know it before this is deployed.

Only the current version of the receipt is described; earlier versions are not
exposed to the app. If a cancelled payment is completed again, its receipt is
re-issued as a new version with the same `number` and `receipt` goes back to
`"pending"` and then `"available"`.

**Possible errors**
| Code | `error_code` | When |
|------|--------------|------|
| 401  | `missing_authorization` | `Authorization` header absent or not a `Bearer <token>`. |
| 401  | `invalid_token` | Access token invalid, revoked, expired, or its user is missing/blocked. |
| 403  | `unit_access_denied` | The authenticated user does not own or occupy the unit referenced by the payment. |
| 404  | `payment_not_found` | `id` is not a positive integer, does not correspond to any node, the node is not of type `pagos`, **or the payment's `field_estado_pago` is `"Nuevo"`** (or has no estado row at all). All four cases return the same error — the response never reveals which, nor whether a payment in state `"Nuevo"` exists. |
| 405  | `method_not_allowed` | Any HTTP method other than `GET`. |

Validation order: authentication (401) → payment existence/type (404) →
estado/visibility (404) → unit access (403). Visibility by estado is resolved
**before** access, so a payment hidden by state never leaks its existence
through a `403`. See [i18n.md](i18n.md) for the translated `error` text.

**Example:**
```bash
curl -i -X GET https://host/api/v1/payments/87 \
  -H 'Authorization: Bearer <access_token>'
```

---

## Internal node fields (not exposed by any endpoint)

Four fields of the `pagos` bundle exist for traceability and for the back
office, and **none of them is returned by any endpoint of this module**. They
are documented here so nobody looks for them in a response, and so nobody adds
them to one by accident.

| Field | Drupal type | Written by | Holds |
|-------|-------------|------------|-------|
| `field_canal` | `list_text`, single value | `POST /api/v1/payments` (`app`); the WhatsApp bot endpoint (`bot`); the back office form, whose default it is (`backoffice`) | The door the payment came in through. `allowed_values`: `bot` → «Bot de WhatsApp», `app` → «App», `backoffice` → «Back office». |
| `field_banco_emisor` | `text` (255), plain | The bot endpoint | Name of the bank the money left, as the OCR read it off the receipt. Free text: it is **not** validated against the `bancos` vocabulary, because that vocabulary holds the condominium's own accounts and not the national bank catalogue. |
| `field_banco_destino` | `text` (255), plain | The bot endpoint | Name of the bank the money arrived at. Same rules as the previous one. |
| `field_comprobante_ocr` | `text_long`, plain | The bot endpoint | The JSON of the receipt reading, as internal evidence. Stored with `text_processing = 0` so it comes back byte for byte, and `hidden` in every display: it is third-party content and the operator reads it in the node edit form's textarea. |

- **`field_banco` is untouched by all four.** It remains the term reference to
  the `bancos` vocabulary the app fills, with the same semantics and the same
  `invalid_bank` validation. The two new bank fields are plain text and live
  beside it; they do not replace it.
- **The node edit form shows the three bot fields only while `field_canal` is
  `bot`** (`myapi_form_pagos_node_form_alter()`). It is a `#states` rule, so
  switching the channel in the form shows or hides them at once, and the values
  are still submitted while hidden: nothing is blanked on save.
- **No endpoint filters or searches by channel.** There is no `?channel=`
  parameter on any listing.
- **Payments created before these fields existed** were all marked
  `backoffice` by `myapi_update_7046()` — there is no reliable way to tell an
  app payment from a hand-typed one after the fact — and their other three
  fields are empty.
- The only place the channel becomes visible is the back-office email, as the
  `Canal` line. See
  [payment-workflow.md](payment-workflow.md#email-to-the-back-office-on-registration).
