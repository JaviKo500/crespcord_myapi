# Payment receipts list and detail (back office)

Three read-only pages over `myapi_payment_receipts` (SPEC 146):

| Path | What |
|---|---|
| **`admin/content/payment-receipts`** | Paginated list, **one row per receipt version**, with GET filters |
| **`admin/content/payment-receipts/<id>`** | Detail of one receipt: its data, the billing data it was issued with, and links to the PDF, the payment, the unit and the payer |
| **`admin/content/payment-receipts/csv`** | The filtered list as a CSV download, not paginated |

Since SPEC 140 every verified payment issues a receipt, and since SPEC 145 a
payment can have several versions. Before these pages the operator could only
reach a PDF by knowing its `system/files/…` URL, and could not tell which
billing data a receipt used without querying the database.

They are pages for the operator, not API endpoints: they return HTML (or a CSV
file), never the JSON envelope, and **no endpoint under `api/v1/` is involved or
changed by them**. Nothing here creates, retries, resends, voids or regenerates
a receipt, and there is no AJAX.

---

## Files

| File | Role |
|------|------|
| `myapi.module` | Three `hook_menu()` entries. Glue only. |
| `includes/myapi.payment_receipts_admin.inc` | The whole feature: GET-parameter validation, the single filtered query, the filter form, the table, the detail and its blocks, and the CSV. Loaded by the `file` key of the three menu entries. |
| `includes/myapi.payments_admin.inc` | Reused: `myapi_payments_admin_csv_cell()` (formula escape), `_effective_condominium()`, `_option_label()`, `_text_label()` and the CSV batch size. |
| `includes/myapi.payment_receipt.inc` | Reused: the five `MYAPI_PAYMENT_RECEIPT_STATUS_*` constants, `myapi_payment_receipt_load()` and `myapi_payment_receipt_number_label()`. |
| `includes/myapi.payment_billing.inc` | Reused: `MYAPI_PAYMENT_BILLING_KEYS` and `myapi_payment_billing_decode_snapshot()`. It also carries the "Ver comprobante" link of the payment form ([payment-billing-form.md](payment-billing-form.md#the-block)). |
| `includes/myapi.reservation_calendar.inc` | Reused: `myapi_calendar_condominium_options()`, `_positive_int()` and `myapi_reservation_calendar_filter_form_after_build()`. |
| `css/myapi.claims.css` | The shared filter row, under `.myapi-payment-receipts-filters`. The CSV button reuses `.myapi-payments-actions` and `.myapi-payments-csv`. |

After deploying, run `drush cc all`. **`drush updb` is not needed**: there is
no new table, field or permission.

---

## Access control

| Role | Gets in |
|---|---|
| `administrator` | Yes |
| `backend` | Yes |
| `uid 1` | Yes, always |
| `administrador edificio` | **No — 403** |
| Anybody else | **403** |

The three routes use `myapi_payments_admin_access()`, the access function of
the payments report (SPEC 132): the question is the same, "may this account see
the financial back office?".

The `administrador edificio` is kept out of the list, the detail and the CSV
(decision 2). They can still open the PDFs of their condominiums by their
`system/files/…` URL (SPEC 143); these pages do not change who can open a PDF.

---

## GET parameters of the list

Combined with AND; they survive the pager. A malformed value is "no filter",
never an error or a message.

| Parameter | Validation | Condition |
|---|---|---|
| `payment` | Trimmed text, 1–64 characters | The payment's `field_referencia` contains the text; if the text is also a positive integer, **or** `payment_nid` equals it |
| `number` | Positive integer | `number` equals it |
| `condominium` | Positive integer among `myapi_calendar_condominium_options()` | `condominium_nid` equals it |
| `unit` | Trimmed text, 1–64 characters | The unit's title **or** its `field_nombre_vivienda` contains the text |
| `user` | Trimmed text, 1–64 characters | See "The user filter" |
| `status` | One of `pending`, `generated`, `failed`, `voided`, `superseded` | `status` equals it |
| `date_from` / `date_to` | `Y-m-d`, a real date | `created` from `00:00:00` of the first day to `23:59:59` of the last, in the site's timezone; each bound works alone |

- **No default date range.** A first load lists every receipt.
- **Clearing the filters.** The *Limpiar* link next to the *Filtrar* button
  goes to the list with no query string
  (`myapi_payment_receipts_admin_clear_link()`). No JavaScript: the filters
  live in the URL.
- A text longer than 64 characters is dropped, not truncated. So is text that
  is not valid UTF-8.
- The payment nid is matched exactly: `payment=538` does not find payment
  `538375`. The reference is matched by "contains".
- With `condominium` and `unit` together, the unit is searched only inside that
  condominium: a unit of the same name elsewhere stays out.
- The condominium select offers the **published** condominiums. Receipts of an
  unpublished condominium are listed, but cannot be narrowed by condominium.
- A typed `%` or `_` is searched as that character.

### The user filter

An OR of two searches:

1. **In the values of `billing_snapshot`.** The text is encoded with
   `drupal_json_encode()` and its quotes are dropped, because that is how the
   column stores it: `Muñoz` is searched as `Mu\u00f1oz`. It is matched with a
   `REGEXP` that can only match **inside a value**
   (`myapi_payment_receipts_admin_snapshot_pattern()`).
2. **In the payer's account** (`payer_uid`): `users.name`, `users.mail`,
   `field_nombre`, `field_apellidos` and `field_cedula`.

- The first one finds residents with no account (SPEC 144) and searches what
  was printed on the receipt.
- The second one ignores accents and case, and searches the profile as it is
  today.
- **Known limit:** the snapshot search does not fold accents or accented
  capitals: `jose` does not find a snapshot that says `José`. The account
  search does.
- The snapshot search matches any of the six values, **address and phone
  included**, and the account search matches the payer, who may not be the
  person billed. A row can therefore appear whose "Facturado a" does not show
  the text.

Why a `REGEXP` and not a `LIKE` over the column: the snapshot is JSON, and a
`LIKE` also matches what surrounds the values. Its six keys are in every row
(`name`, `email`, `phone`, and fragments such as `men` or `one`), and so is
`u00` wherever there is an accent, because of the `\uXXXX` escapes. Any of
those returned the whole list, and the whole CSV with it. The pattern is

```
:"([^"\\]|\\u[0-9a-fA-F]{4}|\\[^u])*<needle>
```

- `:"` only ever opens a value: `drupal_json_encode()` writes a quote inside a
  string as `\u0022`, and a key is followed by `":`, not preceded by `:"`.
- A quote cannot be walked over, so the match cannot leave the value.
- An escape is consumed whole, so the needle cannot start in the middle of one.
- The needle is escaped with `preg_quote()`: a typed `.`, `*` or `(` is that
  character.

MariaDB's `REGEXP` is PCRE (since 10.0.5) and follows the column's collation,
so the match ignores case. The pattern was checked on MariaDB 10.6.

---

## Query

Base table `myapi_payment_receipts` (`r`), one row per version. Order:
`r.created DESC, r.id DESC`. The page reads it 20 rows at a time through
`PagerDefault`.

`myapi_payment_receipts_admin_build_query()` is the only place the filters
become SQL: the page and the CSV both start from it.

- **No `node_access` tag.** The base table is not `node`, and the two roles
  with access see every condominium. An account that is `backend` and also
  `proveedor` or `administrador edificio` sees the whole list.
- **Every join is `LEFT`.** A receipt whose payment, unit or payer no longer
  exists keeps its row.

| Alias | Table | Gives |
|---|---|---|
| `nc` | `node` (`condominio`) by `r.condominium_nid` | The issuing condominium, frozen at emission |
| `np` | `node` (`pagos`) by `r.payment_nid` | Whether the payment still exists |
| `fre` | `field_data_field_referencia` of the payment | Reference |
| `fv` / `nv` | `field_data_field_vivienda` of the payment → `node` (`vivienda`) | The unit, **read live** |
| `fnv` | `field_data_field_nombre_vivienda` of the unit | Unit name |
| `u` | `users` by `r.payer_uid` | The payer's account |
| `un`, `ua`, `uc` | `field_nombre`, `field_apellidos`, `field_cedula` of the payer | Only for the user filter |

The condominium is the receipt's own column; the table does not store the
unit. If a payment is moved to another unit, the list shows the new one, not
the one printed on the PDF. The PDF is the reference.

---

## Columns of the list

| # | Column | Source | When missing |
|---|---|---|---|
| 1 | Número | `number`, padded to six digits, linked to the detail | — |
| 2 | Versión | `version` | — |
| 3 | Estado | Label of `status` | A value outside the catalogue prints raw |
| 4 | Emitido | `created`, `d/m/Y H:i` | — |
| 5 | Condominio | Condominium title | `—` |
| 6 | Vivienda | `field_nombre_vivienda`, or the unit's title | `—` |
| 7 | Pago | `#<nid> · <reference>`, no link | `Pago eliminado (#nid)` |
| 8 | Facturado a | `Nombres Apellidos (documento)` from `billing_snapshot` | `—` when the JSON is not valid |
| 9 | PDF | `Sí` / `No`, by `pdf_fid` | — |

The number is the **only** link of a row. The payment, the unit and the user
are linked from the detail.

Status labels: `pending` Pendiente, `generated` Generado, `failed` Fallido,
`voided` Anulado, `superseded` Reemplazado.

A payment that was voided and re-issued shows as two rows with the same
number: v1 "Anulado" and v2 "Generado".

---

## Detail — `admin/content/payment-receipts/<id>`

The argument is the row's `id`. A value that is not a positive integer, or that
names no receipt, answers **404**.

| Block | Content |
|---|---|
| Comprobante | Number, version, status, security code, issue date, condominium |
| PDF | "Abrir PDF", the `file_create_url()` of the file of `pdf_fid`. Without `pdf_fid`, or without its file: "PDF no disponible" |
| Datos de facturación usados | Names, last names, ID or RUC, e-mail, address and phone of `billing_snapshot`, each one escaped. Invalid JSON: "Datos no disponibles" |
| Relacionados | Payment, unit and user (below) |
| Otras versiones de este pago | Version, status, date and PDF `Sí`/`No` of the other rows with the same `payment_nid`, each linked to its own detail. The block is absent when there are none |

| Link | Target | When missing |
|---|---|---|
| Pago | `node/<nid>/edit` when `node_access('update')`, otherwise `node/<nid>` | `Pago eliminado (#nid)`, no link |
| Vivienda | The same rule, on the payment's `field_vivienda` | `—` |
| Usuario | `user/<uid>` of `payer_uid`, with the full name or the account name | `Sin usuario` when it is null; `Usuario eliminado (#uid)` when the account is gone |

- The PDF link is the file's own `system/files/…` URL. Who may open it is
  decided by `myapi_payment_receipt_backoffice_access()` (SPEC 143), not here.
- A `pending` or `failed` receipt has no PDF. A just-voided one has none
  either until the queue stores its watermarked PDF (SPEC 145); afterwards the
  link opens the PDF with the "ANULADO" mark.
- The page does not say where the billing data came from (the payment's block,
  the unit's billing data or the profile): that is not stored.

---

## CSV — `admin/content/payment-receipts/csv`

The *Descargar CSV* button next to the filters links here with the active
filters. The callback reads them from its own URL exactly as the page does and
builds the same query, so the file has the rows of the list across all its
pages; without filters, every version.

Same rules as the payments report's CSV (SPEC 132): UTF-8 with a BOM,
comma-separated, one header row, no row limit, read in batches of 500, never
cached, `fputcsv()` with an empty escape character. File name:
`comprobantes-YYYYmmdd-HHii.csv`.

| # | Column | Source |
|---|---|---|
| 1 | Número | `number`, not padded |
| 2 | Versión | `version` |
| 3 | Estado | Label of `status` |
| 4 | Emitido | `created`, `d/m/Y H:i` |
| 5 | Condominio | Condominium title |
| 6 | Vivienda | Unit name or title |
| 7 | Pago | The payment's nid |
| 8 | Referencia | The payment's `field_referencia` |
| 9–14 | Nombres, Apellidos, Cédula o RUC, Correo, Dirección, Teléfono | `billing_snapshot` |
| 15 | PDF | `Sí` / `No` |

- A missing value is an empty cell, not `—`. A snapshot that is not valid JSON
  is six empty cells.
- **The security code is not exported**: it is what verifies a receipt and must
  not circulate in spreadsheets. The query does not even read it.
- Every cell goes through `myapi_payments_admin_csv_cell()`, which neutralises
  spreadsheet formulas: a value starting with `=`, `+`, `-` or `@` gets a
  leading apostrophe.

---

## Risks

- **The CSV takes personal data out of the system**: ID numbers, e-mails,
  addresses and phones. Only `administrator` and `backend` download it, and
  they already see that data on screen.
- **`REGEXP` on `billing_snapshot`** (a `text` column with no index) scans the
  table. There is one receipt per verified payment, so the volume is low; if it
  grows, search columns belong to another spec.
- **The user filter can return rows the operator does not expect** (see "The
  user filter").
- **The unit is read live** and can differ from the PDF.

---

## Tests

- `tests/unit/PaymentReceiptsAdminPageTest.php`:
  - the status catalogue and its labels;
  - every GET filter: valid, malformed, arrays, the 64-character limit, the
    payment box as nid and reference;
  - the user filter's needle, the literal `LIKE` pattern, and the snapshot
    pattern: it matches inside values and never the keys, the punctuation or
    the inside of an escape; invalid UTF-8 is no filter;
  - the *Limpiar* link, which carries no query string;
  - the snapshot reader and the "Facturado a" text;
  - the table: the nine cells, the fallbacks, escaping, the number as the only
    link;
  - the query: no `node_access` tag, `LEFT` joins, the order, each filter, the
    unit bounded by the condominium, the two halves of the user filter, the
    date range;
  - the detail: each block, the three shapes of the user, the edit/view link,
    the PDF with and without file, the other versions, and what is read when
    the payment, the file or the payer is gone;
  - the CSV: header, row, empty cells, formula escape, no security code,
    batches of 500, the button's query string.
- `tests/unit/PaymentBillingFormTest.php`: the "Ver comprobante" link of the
  payment form.
- `tests/unit/ModuleContractTest.php`: the three routes and the include.

The page callbacks, the filter form and the streaming only assemble those
pieces around Drupal and are checked by hand on the local site.

---

## Navigation menu

The list is reached from the *Navegación* block of the sidebar, as
**Comprobantes de pago**, under *Reporte de pagos*. Drupal hides the link from
anyone without access to the route, so an `administrador edificio` does not see
it. That link is site configuration, not part of the module — see
`docs/produccion-checklist.md`.
