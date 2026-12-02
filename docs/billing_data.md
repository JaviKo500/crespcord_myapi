# Billing data

The billing data a user keeps for a unit (SPEC 142). A user may save several
records per unit and select one, the `active` one, which is what the payment
receipt uses at emission. Records are personal: an owner and an occupant of
the same unit never see each other's.

The collection is `/api/v1/units/{unit_id}/billing-data` (`GET`, `POST`) and
one record is `/api/v1/units/{unit_id}/billing-data/{id}` (`PUT`, `DELETE`).
Every method answers the same `data`: the user's full list for the unit plus
the profile `defaults`, because creating, activating or deleting a record
changes the `active` flag of the others.

Data model and statuses: `docs/payment-receipt-model.md`
(`myapi_receipt_billing_data`).

---

## How the receipt uses these records

- When a payment's receipt is issued, it copies the payer's `active` record
  for the unit into its own snapshot. With no `active` record, it copies the
  profile instead (the same values as `defaults`).
- **Billing data typed in the back office wins.** An operator who registers
  or verifies a payment in the back office can type billing data for that
  one payment (SPEC 144). When they do, the receipt uses it instead of any
  record here. It is not a record of this resource: it is never listed,
  edited or activated through these endpoints. See
  [payment-billing-form.md](payment-billing-form.md).
- **Issued receipts never change.** Editing, activating or deleting a record
  only affects receipts issued afterwards.
- **What counts is the active record at emission, not at payment.** If the
  user changes the active record after registering a payment but before it is
  verified, the receipt uses the new one.
- **The payer is not always the one who saved the data.** The payer is the
  author of the payment or, when an administrator created it, the unit's
  occupant with the lowest uid (SPEC 140). If an owner saves billing data but
  the occupant registers the payments, the receipt uses the occupant's data.
  When the back office typed billing data for the payment and its e-mail
  belongs to an owner or occupant of the unit, that user is the payer
  (SPEC 144).

---

## The `billing_data` object

| Key | Type | Notes |
|---|---|---|
| `id` | int | Not editable |
| `first_name` | string | Editable |
| `last_name` | string | Editable |
| `document_number` | string | Editable. Cédula (10 digits) or RUC (13 digits) |
| `email` | string | Editable. Where the receipt is mailed |
| `address` | string | Editable |
| `phone` | string | Editable |
| `active` | bool | Whether the receipt uses this record. At most one is `true`. Editable only to `true`, with `PUT` |
| `created` | string | `Y-m-d\TH:i:s`, site timezone, like every other date of the API |
| `changed` | string | Same format. Moves only when one of the six editable text keys changes: selecting or deselecting a record does not move it |

`uid` and `unit_nid` are not exposed: the token and the route set them.

### Validation rules

Text values are trimmed before validation. No key accepts `null` or an empty
string. Validation stops at the first error, in the order of this table, and a
failed request saves nothing.

| Key | Rule |
|---|---|
| `first_name` | 1 to 128 characters, no control characters and no 4-byte UTF-8 characters (emoji) |
| `last_name` | Same as `first_name` |
| `document_number` | Exactly 10 or 13 digits. The check digit is not verified, and the same number may be used by several users |
| `email` | 1 to 254 characters, a valid email address |
| `address` | 1 to 255 characters, no control characters and no 4-byte UTF-8 characters |
| `phone` | 7 to 20 characters; only digits, spaces, `+` and `-` |
| `active` | `PUT` only. Exactly the boolean `true` |

The six text rules live in `myapi_billing_validators()`
(`includes/myapi.request.inc`), shared with the billing block of the
back-office payment form (SPEC 144), so both apply exactly the same rules.

---

## GET /api/v1/units/{unit_id}/billing-data

Lists the authenticated user's billing data records for the unit, plus the
values the profile provides to prefill the app's form.

**Authentication:** required

**Headers**
| Header | Value |
|--------|-------|
| Authorization | Bearer `<access_token>` |

**Request body**

None.

**Success response (200)**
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
  }
}
```

Notes:
- `items` is ordered by `id` descending, excludes deleted records and is not
  paginated. With no records it is `[]`. At most one item has `active: true`.
- `defaults` is always present. It comes from the profile: `first_name`,
  `last_name`, `dni` as `document_number`, `phone`, and the account's `email`.
  `address` is always `""`, and an empty profile value is `""`. It is not a
  record: it has no `id`, and the receipt does not read it from here.
- No `message` on `GET`.

**Possible errors**
| Code | When |
|------|------|
| 401  | `missing_authorization`: no `Authorization` header. `invalid_token`: unknown, revoked or expired token, or blocked user. |
| 403  | `unit_access_denied`: the user neither owns nor occupies the unit. |
| 405  | `method_not_allowed`: `PUT` or `DELETE` on the collection, or a method other than `GET`, `POST`, `PUT` or `DELETE`. |

---

## POST /api/v1/units/{unit_id}/billing-data

Creates a billing data record. The new record becomes the `active` one and the
user's other records for the unit become inactive, in one transaction.

**Authentication:** required

**Headers**
| Header | Value |
|--------|-------|
| Authorization | Bearer `<access_token>` |
| Content-Type | application/json |

**Request body**

The six keys are required. Any other key, `active` included, is refused: a
new record is always the active one.

```json
{
  "first_name": "Juan",
  "last_name": "Pérez",
  "document_number": "1712345678001",
  "email": "facturas@example.com",
  "address": "Av. Amazonas N34-12, Quito",
  "phone": "+593 99 123 4567"
}
```

**Success response (201)**

The same `data` as `GET`, with the new record first, plus a message.

```json
{
  "success": true,
  "data": {
    "items": [
      { "id": 13, "first_name": "Juan", "...": "...", "active": true },
      { "id": 12, "first_name": "Juan", "...": "...", "active": false }
    ],
    "defaults": { "first_name": "Juan", "...": "..." }
  },
  "message": "Datos de facturación guardados."
}
```

**Possible errors**
| Code | When |
|------|------|
| 401  | `missing_authorization` / `invalid_token`, as in `GET`. |
| 403  | `unit_access_denied`: the user neither owns nor occupies the unit. |
| 405  | `method_not_allowed`: as in `GET`. |
| 422  | `missing_field` (`@field`): one of the six keys is missing. |
| 422  | `invalid_field` (`@field`): unknown key (`active`, `id`, `uid`, `status`, ...), a value that is not a string, an invalid format, or no JSON object in the body (`@field` = `body`). |
| 422  | `field_too_short` / `field_too_long` (`@field`): length out of range. |
| 500  | `server_error`: the write failed; nothing is saved and the error is logged. |

---

## PUT /api/v1/units/{unit_id}/billing-data/{id}

Partially updates one of the user's records, in place. Only the keys sent
change. `"active": true` selects the record as the one the receipt uses.

**Authentication:** required

**Headers**
| Header | Value |
|--------|-------|
| Authorization | Bearer `<access_token>` |
| Content-Type | application/json |

**Request body**

Any subset of the six editable keys and `active`, with at least one key.

```json
{ "address": "Calle Larga 7-89, Cuenca" }
```

```json
{ "active": true }
```

**Success response (200)**

The same `data` as `GET`, plus a message.

```json
{
  "success": true,
  "data": {
    "items": [
      { "id": 13, "...": "...", "active": false },
      { "id": 12, "address": "Calle Larga 7-89, Cuenca", "...": "...", "active": true }
    ],
    "defaults": { "first_name": "Juan", "...": "..." }
  },
  "message": "Datos de facturación actualizados."
}
```

Notes:
- Editing a record without `active` does not change its status: an inactive
  record stays inactive.
- `"active": true` makes the record the only active one, in one transaction.
  On the record that is already active it changes nothing.
- `"active": false` is refused: to stop using a record, activate another one
  or delete it. That way a user with records always has one selected.
- `changed` moves only when one of the six text keys is sent.

**Possible errors**
| Code | When |
|------|------|
| 401  | `missing_authorization` / `invalid_token`, as in `GET`. |
| 403  | `unit_access_denied`: the user neither owns nor occupies the unit. |
| 404  | `billing_data_not_found`: the `id` does not exist, belongs to another user or another unit, or is deleted. Checked before the body. |
| 405  | `method_not_allowed`: `GET` or `POST` on a record, or a method other than `GET`, `POST`, `PUT` or `DELETE`. |
| 422  | `invalid_field` (`@field`): unknown key, a value that is not a string, an invalid format, `active` other than the boolean `true`, or a body with no key (`@field` = `body`). |
| 422  | `field_too_short` / `field_too_long` (`@field`): length out of range. |
| 500  | `server_error`: the write failed; nothing is saved and the error is logged. |

---

## DELETE /api/v1/units/{unit_id}/billing-data/{id}

Deletes one of the user's records. The row is kept with status `deleted`, so
the receipts already issued from it keep pointing at an existing row; it is
never listed, edited or activated again, and cannot be restored.

**Authentication:** required

**Headers**
| Header | Value |
|--------|-------|
| Authorization | Bearer `<access_token>` |

**Request body**

None.

**Success response (200)**

The same `data` as `GET`, plus a message.

```json
{
  "success": true,
  "data": {
    "items": [
      { "id": 12, "...": "...", "active": true }
    ],
    "defaults": { "first_name": "Juan", "...": "..." }
  },
  "message": "Datos de facturación eliminados."
}
```

Notes:
- If the deleted record was the active one, the remaining record with the
  highest `id` becomes active, in the same transaction. If another active
  record still remains (two active rows can only come from a race), that one
  stays the active one and nothing is promoted.
- A `PUT` or `DELETE` on a record that another request deletes at the same
  moment answers `404 billing_data_not_found` and changes nothing.
- If no record remains, there is no active record and the next receipts use
  the profile data.

**Possible errors**
| Code | When |
|------|------|
| 401  | `missing_authorization` / `invalid_token`, as in `GET`. |
| 403  | `unit_access_denied`: the user neither owns nor occupies the unit. |
| 404  | `billing_data_not_found`: the `id` does not exist, belongs to another user or another unit, or is already deleted. |
| 405  | `method_not_allowed`: as in `PUT`. |
| 500  | `server_error`: the write failed; nothing is changed and the error is logged. |
