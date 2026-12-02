# Billing data

The billing data a user keeps for a unit (SPEC 142). A user may save several
records per unit and select one, the `active` one, which is what the payment
receipt uses at emission. Records are personal: an owner and an occupant of
the same unit never see each other's.

The collection is `/api/v1/units/{unit_id}/billing-data` (`GET`, `POST`) and
one record is `/api/v1/units/{unit_id}/billing-data/{id}` (`PUT`, `DELETE`).
Every method answers the same `data`: the user's full list for the unit plus
the profile `defaults`.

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
  record: it has no `id` and the receipt does not read it from here.
- `created` and `changed` are `Y-m-d\TH:i:s` in the site's timezone, like
  every other date of the API.

**Possible errors**
| Code | When |
|------|------|
| 401  | `missing_authorization`: no `Authorization` header. `invalid_token`: unknown, revoked or expired token, or blocked user. |
| 403  | `unit_access_denied`: the user neither owns nor occupies the unit. |
| 405  | `method_not_allowed`: any method other than `GET` or `POST` on the collection. |

---
