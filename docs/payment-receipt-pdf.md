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
`''`.** Only `logo_path` is `string|NULL`; `number`/`version` are ints.

```php
[
  'receipt' => [
    'number'        => 277,                  // int
    'version'       => 1,                    // int, >=1
    'security_code' => 'K7M2…',              // string, raw 20 chars -> QR
    'barcode'       => '42-277',             // "{condominium_nid}-{number}"
  ],
  'condominium' => [
    'name'      => 'Condominio Galicia',     // node title
    'ruc'       => '',                       // field_ruc
    'phone'     => '',                       // field_telefono
    'address'   => '',                       // field_direccion
    'logo_path' => NULL,                     // local readable path or NULL
  ],
  'payer' => [                                // verbatim from billing_snapshot
    'first_name' => '…', 'last_name' => '…', 'document_number' => '…',
    'email' => '…', 'address' => '…', 'phone' => '…',
  ],
  'payment' => [
    'date'      => '2026-07-03',             // first 10 chars of field_fecha_de_pago, '' if none
    'period'    => 'Julio del 2026',         // Spanish month + year, '' if no date
    'amount'    => '125.50',                 // field_valor, always 2 decimals, '' if empty; printed "$ 125.50"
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
- Condominium: `condominio` node = `receipt.condominium_nid`; `name`=title,
  `ruc`=`field_ruc`, `phone`=`field_telefono`, `address`=`field_direccion`.
- Payment: `pagos` node (SPEC 20) = `receipt.payment_nid`;
  `field_fecha_de_pago`, `field_valor`, `field_forma_de_pago`, `field_banco`
  (tid → `taxonomy_term_load()->name`), `field_referencia`, `field_detalle`.
- `payment.date` = first 10 chars of `field_fecha_de_pago`.
- `payment.period` = `"<Mes> del <YYYY>"`, Spanish month, capitalized
  ("Julio del 2026").
- `payment.amount` = `number_format((float) field_valor, 2, '.', '')`.
- `payer` = `myapi_payment_receipts.billing_snapshot`, a JSON object with
  **exactly six keys**: `first_name`, `last_name`, `document_number`,
  `email`, `address`, `phone`.

---

## Missing-data rules (never fails)

- **`S/N`.** Any printed text that is empty or whitespace-only prints **S/N**.
- **`''`, never `NULL`.** Every text key in `$data` is a string; absent data
  is `''`. Condominium fields empty → `''`; empty payment date →
  `date=''` + `period=''`; empty `field_valor` → `amount=''`.
- **No payment date** → `date=''`, `period=''`.
- **No logo** → blank slot.
- **`logo_path`.** `field_logo` (image field) resolved with
  `drupal_realpath()` over its `file_managed` URI. **`NULL`** when there is no
  logo, the file is missing or not readable, or its real MIME (checked on the
  file with `finfo`, not trusting the stored `filemime`) is not `image/png`
  or `image/jpeg`. A corrupt/unreadable image leaves the slot blank; the
  document is still generated. Size is fixed in the template; a huge image is
  scaled down.
- **`version`.** "Versión N" prints only when `version >= 2`.
- **Single page.** `setAutoPageBreak(false)`; multi-line cells have a max
  height and truncate excess; nothing spills to a second page.
- **Long text** in `Detalle`/address is truncated to its block.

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

One page. **Header left:** condominium logo (`field_logo`, blank slot if
none) + QR of the raw `security_code`, error-correction **M**, caption
**"Código de seguridad"** + code grouped in 4. **Header right:** title
**"COMPROBANTE DE PAGO"**, `period`, **"Número: {number}"**, "Versión N"
(≥2), **Code128** barcode of `{condominium_nid}-{number}`, caption **"Código
de barras del número de comprobante"**. **Condominio:** Nombre / RUC /
Teléfono / Dirección. **Pagador:** Contacto / Teléfono / Dirección /
Identificación / Email / Fecha de pago. **Pago:** Valor / Forma de pago /
Banco / Referencia / Detalle. Simple HTML `<b>` labels via `writeHTMLCell`;
values HTML-escaped. **PDF metadata:** title `Comprobante de pago {number}`,
creator `myapi`.

---

## Local preview

```bash
make up
scripts/local/receipt-pdf-preview.sh <payment_nid>
```

`scripts/local/receipt-pdf-preview.sh` (**local only**) takes a `pagos` nid
from the **local** DB, creates `myapi_receipt_billing_data` from the payment
owner's profile if the payment doesn't have it, inserts a **`pending`**
receipt inside a transaction with `myapi_payment_receipt_next_number()` +
`myapi_payment_receipt_security_code()`, renders, and writes
`.local/receipt-preview/receipt-{id}.pdf`. The `drush php-eval` runs as
`www-data`. **It refuses to run** unless `drush status` reports `Database
hostname == db` (the local docker-compose container); it will not run against
production. No new PHP `watchdog` entries. No commit/deploy. (Implementation
note: `php-eval` writes `/tmp`, then `docker compose cp` copies out, because
the container `.local` is a root-owned volume; the resulting file is
`.local/receipt-preview/receipt-{id}.pdf`.)

Manual checks: A4 portrait, single page; title + month + number + QR +
Code128 + three blocks in order; scan QR on a phone → exactly `security_code`;
scan Code128 → exactly `{condominium_nid}-{number}`; `field_logo` shown /
blank; empty RUC/phone/address → `S/N`; tildes; `version=2` → "Versión 2",
`version=1` → none.

---

## Tests

`tests/unit/PaymentReceiptPdfTest.php`. Data half: `InvalidArgumentException`
unknown `id`; `RuntimeException` missing `pagos` / `condominio` /
`billing_snapshot` invalid-or-missing-key; `barcode`; `2026-07-03 →
Julio del 2026`; no date → `''/''`; `field_valor 125.5 → 125.50`; empty
condominium → `''` never `NULL`; `logo_path` `NULL` no-logo / nonexistent /
non-PNG-JPEG. Drawing half: output starts `%PDF-` with full and with
all-optional-empty `$data`; metadata title `Comprobante de pago 277`; creator
`myapi`; `S/N`; `version=2`; single page; no `Warning`/`Notice`/`Deprecated`
(warnings-as-errors). `ModuleContractTest` passes with the new include.
PHPStan `lib/` excluded. `make test`, `make stan`.

Not an endpoint: no route, no doc-block template in `docs/<endpoint>.md`
form.
