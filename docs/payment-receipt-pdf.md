# Payment receipt PDF (SPEC 139)

Internal documentation for the payment-receipt PDF renderer. **This is not a
REST endpoint.** It produces a string of PDF bytes; saving it, emitting it on
verification, marking the receipt `generated` and mailing it are out of scope
(SPEC 139 point 3).

- Entry point: `myapi_payment_receipt_pdf_render($receipt_id)` → `string`
  (PDF bytes, starts with `%PDF-`).
- Data half: `myapi_payment_receipt_pdf_data($receipt_id)` → `array`, reads
  the database, no TCPDF.
- Drawing half: `myapi_payment_receipt_pdf_build(array $data)` → `string`,
  pure, no database access.
- File: `includes/myapi.payment_receipt_pdf.inc`, declared in `myapi.info`
  (`files[]`).

```php
// Requires the myapi module loaded (Drupal 7 bootstrap).
$pdf_bytes = myapi_payment_receipt_pdf_render($receipt_id);
file_put_contents($some_private_path, $pdf_bytes); // storing it is point 3, not here.
```

---

## Library: TCPDF 6.x, vendored in `lib/tcpdf/`

- **What:** TCPDF **6.x**, stable. **Exact version:** see `lib/tcpdf/VERSION`
  (currently **6.11.4**).
- **Where:** `lib/tcpdf/`, committed inside the module. No Composer on the
  server; no `sites/all/libraries/`; not `vendor/`. Same files in local, CI
  and production.
- **Trimmed:** only `tcpdf.php`, `tcpdf_autoconfig.php` (required by
  `tcpdf.php`), `tcpdf_barcodes_1d.php`, `tcpdf_barcodes_2d.php`, `include/`,
  `LICENSE.TXT`, `VERSION`, and fonts `dejavusans` + `dejavusansb`. No
  `examples/`, no `tools/`, no other fonts, no `config/`. `tcpdf_autoconfig.php`
  defines every `K_*` default when `config/` is absent.
- **Loading:** `require_once` happens **only** inside
  `myapi_payment_receipt_pdf_build()`, from
  `drupal_get_path('module', 'myapi') . '/lib/tcpdf/tcpdf.php'`. Before it:
  `K_PATH_CACHE` = `file_directory_temp()`, `K_TCPDF_THROW_EXCEPTION_ERROR` =
  `TRUE` (a TCPDF error throws instead of `die()`, e.g. a corrupt logo can't
  kill the document), `PDF_FONT_NAME_MAIN` = `dejavusans` (no `helvetica`
  shipped). Default TCPDF header and footer are disabled
  (`setPrintHeader(false)`, `setPrintFooter(false)`), and `Powered by TCPDF`
  is removed with a `MyapiReceiptPdf extends TCPDF` subclass whose protected
  `$tcpdflink = false`. Nothing else loads TCPDF.
- **Missing library:** `myapi_payment_receipt_pdf_tcpdf_path()` throws a
  `RuntimeException` ("The TCPDF library was not found at …") when
  `tcpdf.php` is in neither location, before `require_once` is reached. PHP
  therefore logs no `Warning`, and that message is what the receipt stores in
  `last_error` and the back office shows (SPEC 149).
- **PHPStan:** `lib/` is excluded from analysis; a names-only stub
  `tests/stubs/tcpdf.stub.php` declares `TCPDF` for PHPStan.
- **Deploy:** `scripts/deploy.sh` / `scripts/deploy.ps1` upload `lib/` and
  apply 755/644 to it.
- **Font:** DejaVu Sans (`dejavusans`/`dejavusansb`), embedded as a subset;
  UTF-8 ("Muñoz Peñafiel").

### Updating TCPDF

1. Get the latest stable **6.x** from <https://github.com/tecnickcom/TCPDF>
   (tag `6.x.y`, not 7.x).
2. Replace `lib/tcpdf/`, **keep it trimmed** (only the files above; only
   `dejavusans` + `dejavusansb` fonts; drop `examples/`, `tools/`, `config/`,
   other fonts).
3. Set `lib/tcpdf/VERSION` to the new version.
4. `make test && make stan`. The suite converts warnings/notices/deprecations
   to errors, so a TCPDF version that emits `Deprecated` on PHP 8.3 fails CI.
5. `make up`, run `scripts/local/receipt-pdf-preview.sh <payment_nid>`, open
   the PDF, scan QR + Code128 on a phone.
6. `git add lib/tcpdf` and commit.

---

## Output shape of `$data`

`myapi_payment_receipt_pdf_data()` returns exactly this; `myapi_payment_receipt_pdf_build()`
accepts it. **Every text value is a `string`, never `NULL`; absent data is
`''`.** Only the two `logo_path` are `string|NULL`; `number`/`version` are ints.

```php
[
  'receipt' => [
    'number'        => 277,                  // int
    'version'       => 1,                    // int, >=1
    'security_code' => 'K7M2…',              // string, raw 20 chars; the QR carries its verification URL
    'barcode'       => '42-277',             // "{condominium_nid}-{number}"
    'issued'        => '08/12/2026',         // row 'created' as dd/mm/yyyy, '' if absent
    'status'        => 'generated',          // myapi_payment_receipts.status; 'voided' draws the watermark
  ],
  'condominium' => [
    'name'      => 'Condominio Galicia',     // node title
    'ruc'       => '',                       // field_ruc
    'phone'     => '',                       // field_telefono
    'address'   => '',                       // field_direccion
    'logo_path' => NULL,                     // local readable path or NULL
  ],
  'company' => [
    'logo_path' => '/…/assets/crespcord-logo.jpg', // local readable path or NULL
  ],
  'payer' => [                                // verbatim from billing_snapshot
    'first_name' => '…', 'last_name' => '…', 'document_number' => '…',
    'email' => '…', 'address' => '…', 'phone' => '…',
  ],
  'payment' => [
    'date'      => '2026-07-03',             // first 10 chars of field_fecha_de_pago, '' if none
    'period'    => 'Julio 2026',             // Spanish month + year, '' if no date
    'amount'    => '125.50',                 // field_valor, always 2 decimals, '' if empty; printed "$125.50" + in words
    'method'    => '…',                      // field_forma_de_pago
    'bank'      => '…',                      // name of the field_banco taxonomy term
    'reference' => '…',                      // field_referencia
    'detail'    => '…',                      // field_detalle
  ],
]
```

### Source mapping

- Receipt: `myapi_payment_receipts` (SPEC 138) by `id`.
- `receipt.barcode` = `condominium_nid` + `-` + `number`.
- `receipt.status` = the row's `status`, read when the PDF is rendered.
- Condominium: `condominio` node = `receipt.condominium_nid`; `name`=title,
  `ruc`=`field_ruc`, `phone`=`field_telefono`, `address`=`field_direccion`.
- Payment: `pagos` node (SPEC 20) = `receipt.payment_nid`;
  `field_fecha_de_pago`, `field_valor`, `field_forma_de_pago`, `field_banco`
  (tid → `taxonomy_term_load()->name`), `field_referencia`, `field_detalle`.
- `payment.date` = first 10 chars of `field_fecha_de_pago`.
- `payment.period` = `"<Mes> <YYYY>"`, Spanish month, capitalized
  ("Julio 2026").
- `payment.amount` = `number_format((float) field_valor, 2, '.', '')`.
- `payer` = `myapi_payment_receipts.billing_snapshot`, a JSON object with
  **exactly six keys**: `first_name`, `last_name`, `document_number`,
  `email`, `address`, `phone`.

---

## Missing-data rules (never fails)

- **`—`.** Any printed text that is empty or whitespace-only prints **—**.
- **`''`, never `NULL`.** Every text key in `$data` is a string; absent data
  is `''`. Condominium fields empty → `''`; empty payment date →
  `date=''` + `period=''`; empty `field_valor` → `amount=''`.
- **No payment date** → `date=''`, `period=''`.
- **No logo** → no logo slot; the condominium name takes its place.
- **`logo_path`.** `field_logo` (image field) resolved with
  `drupal_realpath()` over its `file_managed` URI. **`NULL`** when there is no
  logo, the file is missing or not readable, or its real MIME (checked on the
  file with `finfo`, not trusting the stored `filemime`) is not `image/png`
  or `image/jpeg`. A corrupt/unreadable image counts as no logo; the
  document is still generated. Size is fixed in the template; a huge image is
  scaled down.
- **`company.logo_path`.** The CrespCord logo, versioned in the module as
  `assets/crespcord-logo.jpg` (a copy of the one the fee mails carry). `NULL`
  when it cannot be read: the document is generated without it and the number,
  the card and the tables move up 16 mm.
- **`version`.** "Versión: N" prints only when `version >= 2`.
- **`status`.** Only `voided` changes the drawing (the watermark below). Any
  other value, or none, draws the regular receipt.
- **Single page.** `setAutoPageBreak(false)`; multi-line cells have a max
  height and truncate excess; nothing spills to a second page.
- **Long text** in table values (e.g. the address) is truncated to its block.

---

## Errors (exception only when the document can't be built)

| Case | Exception |
|------|-----------|
| No receipt with that `id` | `InvalidArgumentException` |
| `pagos` node `receipt.payment_nid` does not exist | `RuntimeException` |
| `condominio` node `receipt.condominium_nid` does not exist | `RuntimeException` |
| `billing_snapshot` is not valid JSON / not an object | `RuntimeException` |
| `billing_snapshot` is missing any of the six keys | `RuntimeException` |

A missing **optional** value is never an error.

---

## Template (A4 portrait, Spanish)

One page, drawn with TCPDF primitives (`Rect`, `RoundedRect`, `Line`,
`Image`, `Cell`, `MultiCell`); no HTML. Warm brown/grey palette in
`myapi_payment_receipt_pdf_palette()`.

- **Top band:** a thin coloured strip along the top edge.
- **Header left:** condominium logo (`field_logo`) fitted in a light rounded
  slot; beside it the condominium name (bold, up to 2 lines), then
  "RUC: … · Tel.: …" and "Dirección: …" in small grey text. With no usable
  logo there is no slot and the name starts at the left margin.
- **Header right:** the CrespCord logo in the corner (27 × 16 mm) and, below
  it, "COMPROBANTE DE PAGO" (small letter-spaced caps),
  **"N.º 000277"** (number zero-padded to 6), "Período: **Julio 2026**",
  and "Versión: **N**" only when `version >= 2`.
- **Amount card:** left half on a light fill with "VALOR PAGADO",
  **`$125.50`** and the amount in words
  (`myapi_payment_receipt_pdf_amount_words()`: "Ciento veinticinco dólares
  con 50/100 (USD)"); right half "Fecha de pago" + "03 jul. 2026".
- **Two tables** (label left in grey, value right-aligned, thin separators):
  "DATOS DEL PROPIETARIO" — Nombre / Identificación / Teléfono / Email /
  Dirección; "DATOS DE LA TRANSACCIÓN" — Forma de pago / Banco / Referencia /
  Fecha de pago (`03/07/2026`) / Código del comprobante
  (`{condominium_nid}-{number}`).
- **Detalle** (`payment.detail`) is collected in `$data` but not printed.
- **Footer:** QR of the public verification URL of the `security_code`,
  `{base}/verificar/{security_code}` (SPEC 147,
  `myapi_payment_receipt_pdf_qr_content()`; error-correction **M**, 22 mm;
  neither the code nor the address is printed as text; see
  `docs/payment-receipt-verify.md`) with "Verifique este comprobante" / "Escanee el
  código QR para confirmar su autenticidad."; Code128 of
  `{condominium_nid}-{number}` on the right with its value below; and a
  closing line "Comprobante generado electrónicamente el 08/12/2026 ·
  Conserve este documento como respaldo de su pago." The date is the issue
  date of the version (`created` of the row, SPEC 147), formatted by
  `myapi_payment_receipt_issued_label()`, the same function the verification
  page uses; a row without `created` prints the line without " el …".

- **Watermark (SPEC 145):** when `receipt.status` is `voided`, the word
  **"ANULADO"** is drawn last, on top of everything: centred on the page,
  rotated 45°, bold, red and translucent
  (`myapi_payment_receipt_pdf_watermark()`, with TCPDF's `StartTransform`,
  `Rotate` and `setAlpha`; no new dependency). Nothing else changes: same
  number, version, security code, QR and barcode. There is no date of the
  voiding.

The voided PDF is a **full re-render**, not a stamp on the original: the payer
comes from the row's `billing_snapshot`, and the condominium and the payment
are read at that moment, so they can differ from what the original showed
(SPEC 138).

Values are plain text (never HTML-escaped). Table values are capped at 2
lines; the excess is cut, so the receipt always fits on
one page. **PDF metadata:** title `Comprobante de pago {number}`, creator
`myapi`.

---

## Local preview

```bash
make up
scripts/local/receipt-pdf-preview.sh <payment_nid>
```

`scripts/local/receipt-pdf-preview.sh` (**local only**) takes a `pagos` nid
from the **local** DB, builds the billing snapshot with
`myapi_payment_receipt_billing_snapshot()` (the owner's active
`myapi_receipt_billing_data` row, or the profile when there is none; since
SPEC 140 it no longer creates a billing row), inserts a **`pending`**
receipt inside a transaction with `myapi_payment_receipt_next_number()` +
`myapi_payment_receipt_security_code()`, renders, and writes
`.local/receipt-preview/receipt-{id}.pdf`. The `drush php-eval` runs as
`www-data`. **It refuses to run** unless `drush status` reports `Database
hostname == db` (the local docker-compose container); it will not run against
production. No new PHP `watchdog` entries. No commit/deploy. (Implementation
note: `php-eval` writes `/tmp`, then `docker compose cp` copies out, because
the container `.local` is a root-owned volume; the resulting file is
`.local/receipt-preview/receipt-{id}.pdf`.)

Manual checks: A4 portrait, single page, laid out as in the template above;
scan QR with a reader → exactly `http://localhost:8080/verificar/{security_code}`
(a phone cannot open `localhost`; a PDF issued before SPEC 147 still gives the
raw `security_code`); scan Code128 → exactly
`{condominium_nid}-{number}`; `field_logo` shown / no slot without it; empty
RUC/phone/address → `—`; tildes; `version=2` → "Versión: 2", `version=1` →
none. For the watermark, cancel a completed payment from the back office and
run `make queue`: the stored PDF shows "ANULADO" across the page.

---

## Tests

`tests/unit/PaymentReceiptPdfTest.php`. Data half: `InvalidArgumentException`
unknown `id`; `RuntimeException` missing `pagos` / `condominio` /
`billing_snapshot` invalid-or-missing-key; `barcode`; `2026-07-03 →
Julio 2026`; no date → `''/''`; `field_valor 125.5 → 125.50`; empty
condominium → `''` never `NULL`; `logo_path` `NULL` no-logo / nonexistent /
non-PNG-JPEG; `company.logo_path` is the module's asset. Drawing half: the
company logo is embedded, and left out without failing when missing or
corrupt; output starts `%PDF-` with full and with
all-optional-empty `$data`; metadata title `Comprobante de pago 277`; creator
`myapi`; `—`; amount in words; date formats; `version=2`; single page; no `Warning`/`Notice`/`Deprecated`
(warnings-as-errors). Watermark (SPEC 145): `receipt.status` in the data; a
`voided` PDF draws "ANULADO" and keeps the rest of the document; `generated`,
`pending`, `superseded` and no status do not. The content streams are
compressed and the text is UTF-16BE, so the test inflates them to look for it.
Issue date (SPEC 147): `receipt.issued` in the data, the closing line with
and without it, and a voided PDF keeps it. QR (SPEC 147): the content is the verification URL of the row's
`security_code`, `''` without a code, and the production URL fits a version 4
QR (33 modules); the QR itself is vector rectangles and is not decoded by the
suite. `ModuleContractTest` passes with the new include.
PHPStan `lib/` excluded. `make test`, `make stan`.

Not an endpoint: no route, no doc-block template in `docs/<endpoint>.md`
form.
