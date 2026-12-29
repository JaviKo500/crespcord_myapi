# Payment receipt public verification (SPEC 147)

The QR of a payment receipt carries a public URL. Whoever scans it — usually a
third party without the app: the administration, an accountant, the buyer of
the unit — lands on a page that says whether the receipt is valid, voided or
replaced, and shows the minimum needed to compare it with the paper.

These are **HTML pages opened by a browser, not API endpoints**: they live
outside `api/v1/`, they do not use the JSON envelope
(`myapi_respond()` / `myapi_error()`), and their path is in Spanish because it
is printed on a document the end user reads.

Code: `includes/myapi.payment_receipt_verify.inc`. The URL builder,
`myapi_payment_receipt_verify_url()`, lives with the model in
`includes/myapi.payment_receipt.inc` because the PDF uses it too.

---

## The URL in the QR

```
{base}/verificar/{security_code}
```

- `{base}` is `variable_get('myapi_receipt_verify_base_url', MYAPI_PAYMENT_RECEIPT_VERIFY_BASE_URL)`,
  without a trailing slash. The constant is `https://sistema.crespcord.com`.
- Production does not need the variable. The local `settings.php` sets it to
  the local site (`scripts/local/gen-settings.sh`), so a test receipt never
  points at production.
- `$base_url` and `url()` are not used: the PDF is rendered by the queue
  worker, where `$base_url` can be `http://default`.
- With an empty code the function returns `''` and the PDF draws no QR.
- In production the URL is 60 characters long: a version 4 QR at level M.

**Receipts issued before SPEC 147 are not regenerated.** Their QR still shows
the raw security code; they are verified by typing that code into the field of
`/verificar`.

**The domain is printed for good.** If `sistema.crespcord.com` ever changes,
keep a redirect from the old domain: the variable only fixes the PDFs issued
after the change.

---

## GET /verificar/{security_code}

The result of verifying one code.

**Authentication:** public

**Headers**
| Header | Value |
|--------|-------|
| Accept-Language | `es` (default) or `en`: language of the page |

A `?lang=es|en` query parameter outranks the header, as everywhere
`myapi_get_lang()` is used (`docs/i18n.md`). It is not carried by the redirect
of the manual field, which goes to `/verificar/{code}` without a query: after
submitting a code the language is the one of `Accept-Language` again.

**Path parameter**

`security_code`: 20 characters of the alphabet of SPEC 138,
`^[2-9A-HJ-NP-Z]{20}$`. Spaces and hyphens are dropped and lower case is
upper-cased before matching. Anything that still does not match is answered
"not found" **without querying the database**.

**Responses**

| Code | Receipt status | Page |
|------|----------------|------|
| 200 | `generated` | "Comprobante válido", with its data |
| 200 | `voided` | "Comprobante anulado", with its data. Also when the payment was deleted: its amount and payment date are then "—" |
| 200 | `superseded` | "Reemplazado por una versión más reciente", with its data and no link to the newer version |
| 404 | `pending`, `failed`, unknown code, malformed code, or anything after the code (`/verificar/{code}/x`) | "Comprobante no encontrado", without data |
| 405 | — | Any method other than `GET` / `HEAD` (`Allow: GET, HEAD`) |
| 429 | — | "Demasiados intentos": the IP used up its requests of the hour |

The 404 is **byte-for-byte the same** in all its cases, so the page never
reveals whether a code exists.

**Data shown** — these six and nothing else, in this order:

| Label | Source |
|-------|--------|
| Comprobante N.º | `myapi_payment_receipt_number_label($row->number)` (`000277`) |
| Fecha de pago | `field_fecha_de_pago` of the payment node, `dd/mm/yyyy` as the PDF prints it |
| Versión | `version` of the row |
| Fecha de emisión | `created` of the row, `dd/mm/yyyy` in the site timezone (`myapi_payment_receipt_issued_label()`). Printed in the closing line of the PDFs issued since SPEC 147; older PDFs do not carry it |
| Importe | `field_valor` of the payment node, as the PDF prints it (`$125.50`) |
| Condominio | title of the `condominium_nid` node |

- The payment date, the amount and the condominium are read **live**. If `field_valor` of a
  payment is edited after its receipt was issued, the page shows the new
  amount and the PDF the old one.
- When the payment node or the condominium node no longer exists, its values
  are "—" and the result does not change. A payment without date or amount
  gives "—" too.
- Nothing from `billing_snapshot` (name, identification, phone, e-mail,
  address), the unit or the payer is ever shown, and the page does not print
  the security code back.

**Response headers** (on every response, the redirect and the errors included)

| Header | Value |
|--------|-------|
| Cache-Control | `no-store` |
| Referrer-Policy | `no-referrer` |
| X-Robots-Tag | `noindex, nofollow` |
| X-Frame-Options | `DENY` |
| Content-Security-Policy | `default-src 'none'; style-src 'unsafe-inline'; img-src data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'` |
| Content-Type | `text/html; charset=utf-8` |

The page exits before `drupal_deliver_html_page()`, which is what normally
sends `X-Frame-Options`, so it sends its own: it cannot be framed by any page,
this site's included.

---

## GET /verificar

The manual code field, on its own. The same field is shown under every result.

**Authentication:** public

**Query parameters**
| Parameter | Value |
|-----------|-------|
| `code` | Optional. The code as typed: spaces, hyphens and lower case are accepted |

**Responses**

| Code | When |
|------|------|
| 200 | No `code`, or a `code` that is empty after normalization: the field |
| 302 | A `code` was sent: redirect to `/verificar/{normalized code}` |
| 405 | Any method other than `GET` / `HEAD` |

The value is reduced to letters and digits and capped at 40 characters before
it goes into the path; whether it is a real code is decided by the result
page. This path never reads the database and does not count towards the
attempt limit.

---

## Attempt limit

| Element | Value |
|---------|-------|
| Flood event | `myapi_receipt_verify_ip` |
| Identifier | `ip_address()` |
| `myapi_flood_receipt_verify_ip_limit` | 30 by default |
| `myapi_flood_receipt_verify_ip_window` | 3600 s by default |

- Every request to `/verificar/{code}` counts, found or not. The check and the
  registration happen before the lookup, so the request over the limit does
  not reach the database.
- The limit bounds the cost of a public page. It is not what protects the
  code: 100 bits do that.
- Several people behind one IP (an office, CGNAT) share the counter; both
  variables can be raised with `drush vset`.
- Behind a proxy or CDN, check `reverse_proxy` in production's `settings.php`,
  or every visitor shares the proxy's IP.

---

## The page

- Standalone HTML: no Drupal theme, menus or blocks, no JavaScript and no
  external resource. The CrespCord icon (`assets/crespcord-icon.png`) is
  embedded as a data URI.
- Laid out for a phone, readable without zoom at 375 px.
- Texts come from the `receipt_verify_*` keys of `myapi_t()` (`docs/i18n.md`).
- The page links to itself with the clean path (`/verificar`), not through
  `url()`: with `clean_url` off, `url()` answers `?q=verificar` and a GET form
  loses that query string on submit.

---

## Functions

| Function | Purpose |
|----------|---------|
| `myapi_payment_receipt_verify_url($security_code)` | Absolute URL of the QR (in `myapi.payment_receipt.inc`) |
| `myapi_payment_receipt_verify_normalize($code)` | Drops spaces and hyphens, upper-cases |
| `myapi_payment_receipt_verify_code_is_valid($code)` | Whether a normalized value has the shape of a code |
| `myapi_payment_receipt_verify_lookup($code)` | `NULL`, or `result`, `number`, `paid`, `version`, `issued`, `amount`, `condominium` |
| `myapi_payment_receipt_verify_page($code)` | Page callback of `verificar/%` |
| `myapi_payment_receipt_verify_form_page()` | Page callback of `verificar` |

---

## Before deploying

- Check that the path is free in production:
  `drush sqlq "SELECT source, alias FROM dr_url_alias WHERE alias LIKE 'verificar%'"`.
- `drush cc all`, so the two routes are picked up.

---

## Tests

`tests/unit/PaymentReceiptVerifyTest.php`: normalization and shape of the
code; the five stored states; unknown and malformed codes (no query); the
seven keys of the result; deleted payment or condominium; the 200 and 404 pages, the
identical 404 (extra path segments included), the privacy and framing
headers, English, escaping; the manual field and
its redirect; the attempt limit (request 31 is a 429, `/verificar` does not
count). `PaymentReceiptModelTest` covers the URL builder,
`PaymentReceiptPdfTest` the QR content and `ModuleContractTest` the two
routes.

---

## Out of scope

Regenerating the PDFs already issued; a scanner inside the Flutter app and a
JSON verification endpoint; printing the code or the address in the PDF;
showing the unit, the payer or anything from `billing_snapshot`; downloading
the PDF from the page; linking a `superseded` version to its replacement; a
log of who verifies what; a cryptographic signature; a CAPTCHA.
