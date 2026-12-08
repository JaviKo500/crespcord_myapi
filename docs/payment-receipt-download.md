## GET /api/v1/payments/{id}/receipt

Downloads the PDF of the payment's current receipt (SPEC 143): the internal
proof of a verified payment that the server issues and emails to the payer
(SPEC 140). Only the **payer** can download it from the app. When the payment
was cancelled, the receipt is voided and this endpoint serves the same PDF with
an "ANULADO" watermark (SPEC 145).

The app learns whether there is something to download from the `receipt` key of
[`GET /api/v1/payments/{id}`](payment.md#get-apiv1paymentsid) and of each item
of [`GET /api/v1/units/{unit_id}/payments`](payment.md#get-apiv1unitsunit_idpayments):
`download_url` is this endpoint's absolute URL when `receipt.status` is `"available"`, or
`"voided"` with its PDF already produced, and `null` otherwise.

**Authentication:** required (Bearer access token). The user must be the
**owner or occupant** of the payment's unit (same rule as the payment detail)
**and** the payer of the receipt.

**Headers**
| Header | Value |
|--------|-------|
| Authorization | Bearer `<access_token>` |

No request body or query parameters.

**Success response (200)**

The PDF bytes, **without** the JSON envelope:

| Header | Value |
|--------|-------|
| `Content-Type` | `application/pdf` |
| `Content-Length` | File size in bytes |
| `Content-Disposition` | `inline; filename="receipt-000008-v1.pdf"` |
| `X-Content-Type-Options` | `nosniff` |
| `Cache-Control` | `private, no-store` |

The file name is `receipt-{number}-v{version}.pdf`, the same as the email
attachment. It carries no personal data.

**Download it with the app's authenticated HTTP client** and open the local
file. Opening `download_url` in a browser or an external viewer does not send
the `Authorization` header and answers `401`.

**Possible errors**

In the JSON envelope, evaluated in this order:

| Code | `error_code` | When |
|------|--------------|------|
| 405  | `method_not_allowed` | Any method other than `GET`. |
| 401  | `missing_authorization` | `Authorization` header absent or not a `Bearer <token>`. |
| 401  | `invalid_token` | Access token invalid, revoked, expired, or its user is missing/blocked. |
| 404  | `payment_not_found` | `id` is not a positive integer, does not exist, is not a `pagos` node, or the payment is in state `"Nuevo"`. All the same error. |
| 403  | `unit_access_denied` | The user does not own or occupy the payment's unit. |
| 404  | `receipt_not_found` | The payment has no receipt, or the user is not its payer. Both the same error. |
| 409  | `receipt_not_ready` | The receipt exists but its PDF is not ready yet (being produced, or its production failed and is being retried). Also a voided receipt whose "ANULADO" PDF has not been produced yet. Try again later. |

By the payment's current receipt:

| Current receipt | `receipt.status` | `download_url` | This endpoint |
|---|---|---|---|
| none | `receipt: null` | — | `404 receipt_not_found` |
| `pending` / `failed` | `"pending"` | `null` | `409 receipt_not_ready` |
| `generated` | `"available"` | URL | `200`, the PDF |
| `voided` with its PDF | `"voided"` | URL | `200`, the PDF with the "ANULADO" watermark |
| `voided`, PDF not produced yet | `"voided"` | `null` | `409 receipt_not_ready` |

Notes:

- **Only the payer downloads.** Another owner or occupant of the same unit sees
  the payment, with `receipt: null`, and gets `404 receipt_not_found` here: the
  answer is the same as for a payment without a receipt, so it never reveals
  that a receipt exists in somebody else's name. This is a deliberate decision
  (the PDF shows the payer's ID number, phone and address); downloading by the
  other residents is deferred.
- **A voided receipt is still downloadable** by its payer (SPEC 145). The
  original PDF is never served once the payment is cancelled: until the
  watermarked one is stored the answer is `409`.
- **Always the current version.** When a cancelled payment is completed again
  its receipt is re-issued as version 2 with the same number, and this
  endpoint serves that one (`receipt-000008-v2.pdf`). Earlier versions, the
  voided one included, are not reachable from the app.
- **Payments completed before SPEC 140** have no receipt: `receipt: null` and
  `404 receipt_not_found`.
- A receipt marked as generated, or a voided one that has a PDF, whose file
  cannot be read also answers `409 receipt_not_ready`, and the server logs it
  for the operator.
- If the payer stops being an owner or occupant of the unit, they get `403`
  here, like in the payment detail. They keep the copy they received by email.

See [i18n.md](i18n.md) for the translated `error` text, and
[payment-receipt-model.md](payment-receipt-model.md#who-can-read-the-pdf) for
the back office's access to the same files. The back office finds every
receipt, earlier versions included, and the link to each PDF in its own list
and detail pages: [payment-receipts-list.md](payment-receipts-list.md).

**Example:**
```bash
curl -f -o receipt.pdf https://host/api/v1/payments/87/receipt \
  -H 'Authorization: Bearer <access_token>'
```
