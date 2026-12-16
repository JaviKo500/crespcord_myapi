# Billing data list (back office)

One read-only page over `myapi_receipt_billing_data` (SPEC 152):

| Path | What |
|---|---|
| **`admin/content/billing-data`** | Paginated list, **one row per billing data record a user saved from the app**, with GET filters |

The records are the ones written by the app through the endpoints of SPEC 142
([billing_data.md](billing_data.md)). Before this page the operator saw them
one at a time, inside the form of a pending payment (SPEC 148), and could not
answer "which billing data does this unit have?" or spot a misspelled record
before it reached a receipt.

It is a page for the operator, not an API endpoint: it returns HTML, never the
JSON envelope, and **no endpoint under `api/v1/` is involved or changed by
it**. Nothing here creates, edits, activates or deletes a record, there is no
detail page, no CSV and no AJAX.

The billing data the operator types into one payment
(`myapi_payment_billing_data`, SPEC 144) is not listed here: it is seen in
that payment ([payment-billing-form.md](payment-billing-form.md)).

---

## Files

| File | Role |
|------|------|
| `myapi.module` | One `hook_menu()` entry, with the existing `myapi_payments_admin_access()`. Glue only. |
| `includes/myapi.billing_data_admin.inc` | The whole feature: GET-parameter validation, the filtered query, the filter form and the table. Loaded by the `file` key of the menu entry. |
| `includes/myapi.payment_receipts_admin.inc` | Reused: `myapi_payment_receipts_admin_text_filter()` (the 64-character text rule), `_like()` (the literal `LIKE` pattern) and `_billed_to()` (the "Nombres Apellidos (documento)" text). |
| `includes/myapi.payments_admin.inc` | Reused: `myapi_payments_admin_effective_condominium()`, `_option_label()` and `_text_label()`. |
| `includes/myapi.payment_receipt.inc` | Reused: the three `MYAPI_RECEIPT_BILLING_DATA_STATUS_*` constants. |
| `includes/myapi.reservation_calendar.inc` | Reused: `myapi_calendar_condominium_options()`, `_positive_int()` and `myapi_reservation_calendar_filter_form_after_build()`. |
| `css/myapi.claims.css` | The shared filter row, under `.myapi-billing-data-filters`. The button and the *Limpiar* link reuse `.myapi-payment-receipts-actions` and `.myapi-payment-receipts-clear`. |

After deploying, run `drush cc all` to pick up the route. There is no schema
change and no `drush updb`.

---

## Access control

| Role | Gets in |
|---|---|
| `administrator` | Yes |
| `backend` | Yes |
| `uid 1` | Yes, always |
| `administrador edificio` | **No — 403** |
| Anybody else | **403** |

The route uses `myapi_payments_admin_access()`, the access function of the
payments report (SPEC 132) and of the receipts list (SPEC 146).

The page shows document numbers, emails, addresses and phones of every user.
The two roles that reach it already see the same values on the receipts, and
there is no export.

The query does not go through `node_access`: a `backend` account sees the
records of every condominium, as in the receipts list.

---

## GET parameters of the list

All optional, combined with AND, and kept by the pager. **Nothing ever
fails**: a malformed value — or an array, as in `?status[]=active` — is
treated as if the parameter were not there (rule of SPEC 131).

| Parameter | Accepted | Condition |
|---|---|---|
| `condominium` | A positive integer among the options of the select (`myapi_calendar_condominium_options()`) | `fc.field_condominio_target_id = N` |
| `unit` | Text, trimmed, 1–64 characters | `nv.title LIKE %text% OR fnv.field_nombre_vivienda_value LIKE %text%` |
| `user` | Text, trimmed, 1–64 characters | `LIKE %text%` over `u.name`, `u.mail`, `b.first_name`, `b.last_name`, `b.document_number` and `b.email` |
| `status` | `active`, `inactive`, `deleted` or `all` | `b.status = key`; `all` does not filter |

- **`status` has a default, and it is not "everything".** Without the
  parameter the list shows only the `active` records: they are the ones that
  will reach a receipt. `status=all` is the explicit way to see every record.
  An unknown value (`status=xyz`) is treated as absent, so it also shows the
  active ones. For that reason the *Estado* select has no empty option:
  *- Todos -* submits `all`.
- A text longer than 64 characters is dropped, not truncated, as in the
  receipts list. Length is counted in characters, not bytes.
- The text is escaped with `db_like()`: a typed `%` or `_` is searched as the
  character it is.
- The `user` box searches two people at once: the **account** that saved the
  record (`u.name`, `u.mail`) and the **person it bills to** (the four `b.`
  columns), who need not be the same. The address and the phone are not
  searched.
- *Limpiar* is a link to `admin/content/billing-data` with no query string,
  which is the list of the active records.

---

## Query

Base table `myapi_receipt_billing_data` (`b`), through
`->extend('PagerDefault')->limit(20)`. Order: `b.changed DESC`, `b.id DESC`.

| Alias | Table | Gives |
|---|---|---|
| `u` | `users` by `b.uid` | The account that owns the record |
| `nv` | `node` (`vivienda`) by `b.unit_nid` | The unit |
| `fnv` | `field_data_field_nombre_vivienda` of the unit | The unit's name |
| `fc` → `nc` | `field_data_field_condominio` of the unit → `node` (`condominio`) | The condominium |

- **Every join is `LEFT`**: a record whose account, unit or condominium was
  deleted keeps its row. No join multiplies rows.
- The unit and the condominium are read **live**: a record freezes nothing.
- No `node_access` tag: the base table is not `node`.
- The `user` filter runs `LIKE %text%` over six columns, which scans the
  table. The volume is low: a few records per unit.

---

## Columns of the list

| # | Column | Source | When it is missing |
|---|---|---|---|
| 1 | Usuario | `u.name`, linked to `user/<uid>` | `Usuario eliminado (#uid)`, no link |
| 2 | Condominio | Title of the condominium | `—` |
| 3 | Vivienda | `field_nombre_vivienda`, or the title of the unit | `Vivienda eliminada (#nid)` |
| 4 | Facturar a | `first_name last_name (document_number)` | — |
| 5 | Contacto | `email` and `phone`, one per line | `—` for the one missing |
| 6 | Dirección | `address` | `—` |
| 7 | Estado | Label of `b.status` | A value outside the catalogue prints raw |
| 8 | Actualizado | `b.changed`, `d/m/Y H:i` | — |

| `b.status` | Label |
|---|---|
| `active` | Activo (se usa en los comprobantes) |
| `inactive` | Guardado, sin usar |
| `deleted` | Eliminado por el usuario |

- The user is the **only link** of the row.
- Every value was typed by a resident in the app: every cell is escaped.
- A `deleted` record is still a row of the table (SPEC 142) and old receipts
  still point at it, which is why it can be listed.

---

## What the operator can do about a wrong record

Nothing on this page: the data is what the user declared (decision 1). There
are two ways out:

- the user corrects it in the app, or
- the operator types the right data in the **Datos de facturación** block of
  the payment before verifying it (SPEC 144); what is typed there wins over
  the app's record for that payment.

---

## Tests

- `tests/unit/BillingDataAdminPageTest.php`:
  - the status catalogue and its labels, and a value outside it printed raw;
  - every GET filter: valid, malformed, arrays, the 64-character limit, a
    condominium outside the options;
  - the status default: `active` without the parameter and for an unknown
    value, no filter for `all`, and the bare page end to end;
  - the table: the eight cells, the three "missing" texts, the dashes of the
    contact and the address, escaping, the user as the only link;
  - the query: no `node_access` tag, the five `LEFT` joins, the order, each
    filter, the two columns of the unit filter, the six of the user filter,
    typed wildcards searched literally;
  - the *Limpiar* link, which carries no query string, and the options of the
    *Estado* select;
  - the route: its access callback, the one of the payments report and the
    receipts list, its page callback, its file and its menu type.
- `tests/unit/ModuleContractTest.php`: the route and the include.

The page callback and the filter form only assemble those pieces around Drupal
and are checked by hand on the local site.

---

## Navigation menu

The list is reached from the *Navegación* block of the sidebar, as **Datos de
facturación**, under *Comprobantes de pago*. Drupal hides the link from anyone
without access to the route, so an `administrador edificio` does not see it.
That link is site configuration, not part of the module — see
`docs/produccion-checklist.md`.
