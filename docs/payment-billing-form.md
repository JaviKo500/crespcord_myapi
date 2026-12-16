# Billing data in the back-office payment form (SPEC 144)

The operator who registers or verifies a payment in the back office can type,
in the same form and before saving, the billing data that payment's receipt
will carry. If the e-mail typed there belongs to a user of the unit, that user
gets the payment's notifications in the app.

It exists for residents who do not use the app and pay at the office: their
payment is typed into `node/add/pagos`, and without this block the receipt
would carry the profile data of whoever is the payer (SPEC 140), with no
address and sometimes in someone else's name.

This is not an API endpoint: nothing here is exposed to the app or the bot.

Code: `includes/myapi.payment_billing.inc`, wired from `myapi.module`.

---

## The block

A "Datos de facturación" fieldset, under the form key `myapi_billing`
(`#tree`), with six text fields. They are **not** Field API fields: they are
stored in their own table (see "Data model").

| Key | Label | Max. length |
|---|---|---|
| `first_name` | Nombres | 128 |
| `last_name` | Apellidos | 128 |
| `document_number` | Cédula o RUC | 13 |
| `email` | Correo electrónico | 254 |
| `address` | Dirección | 255 |
| `phone` | Teléfono | 20 |

It shows on `node/add/pagos` and on `node/%/edit` of a payment, for everyone
who can use that form.

| When the form opens | Block |
|---|---|
| New payment | Empty, editable, with the prefill button |
| Existing payment without a receipt | Its row's values; editable, with the prefill button. Without a row, the payer's billing data from the app, or empty (SPEC 148, below) |
| Existing payment with a receipt, in any status | The `billing_snapshot` of the current receipt; disabled, with a note, no prefill button |

An issued receipt does not change (SPEC 142), which is why the block locks as
soon as the payment has any row in `myapi_payment_receipts`. Values sent for a
payment with a receipt are ignored: the row is not touched.

### The app's billing data in the block (SPEC 148)

A payment registered from the app carries no billing row: its receipt takes
the payer's data when it is issued. So that the operator sees that data before
completing the payment, the block loads it when the form opens.

Applies to an existing payment, without a receipt, without a row in
`myapi_payment_billing_data`, with a unit. The unit and the payer are resolved
by the functions the emission uses (`myapi_payment_receipt_issue_unit_nid()`
and `myapi_payment_receipt_issue_payer_uid()`), and the values come from
`myapi_payment_receipt_billing_snapshot($payer_uid, $unit_nid)`.

| The payer has… | Block |
|---|---|
| `active` billing data for the unit (SPEC 142) | The six inputs loaded with it, editable, with a note saying it is what the user registered in the app |
| No billing data for the unit | Inputs empty; under them a read-only item, "Datos con los que se emitirá el comprobante", with the profile data (no address; an empty value shows as "—") |
| Nothing at all (six empty values), or resolving fails | As before SPEC 148: empty inputs. A failure is logged; the form still opens |

**Saving the loaded data.** The form keeps a server-side copy of what it
loaded (`myapi_billing[prefilled]`, a `value` element).
`myapi_payment_billing_is_untouched()` compares the six submitted values with
it:

| Submitted | Effect |
|---|---|
| Equal to the copy | Not validated, no row written. The receipt still takes what the user has in the app when the payment is completed |
| Any difference | Validated and stored as the payment's row, like any typed data. It wins over the user's data |
| The six emptied | No row. The receipt takes the user's data |

- The profile data is never loaded into the inputs: nobody confirmed it as
  billing data and it has no address, so it would fail "all or nothing".
- The block reflects the stored payment: changing the unit in the form does
  not reload it until the payment is saved.
- The payer of a payment typed by a `backend` operator or a building admin is
  the operator (see "Owner of the e-mail"), so the block shows the operator's
  data: that is what the receipt would carry.

Code: `myapi_payment_billing_preview()`,
`myapi_payment_billing_preview_markup()` and
`myapi_payment_billing_is_untouched()`.

### "Ver comprobante"

When the block is locked, an operator who may open the back-office receipts
list (`myapi_payments_admin_access()`: `administrator`, `backend` and uid 1)
gets a **Ver comprobante** link under the six fields (SPEC 146). It leads to
the detail of the payment's current receipt, the row with the highest version:
`admin/content/payment-receipts/<id>`
([payment-receipts-list.md](payment-receipts-list.md#detail--admincontentpayment-receiptsid)).

- No link on a payment without a receipt.
- No link for anyone without access to that page, the `administrador edificio`
  included: it would end in a 403.

### The condominium's receipt data (SPEC 151)

The receipt also prints the RUC, address, phone and logo of the condominium,
and all four are optional there. While the payment has no receipt there is
still time to complete them, so the block says it:

> El comprobante de este pago saldrá sin: RUC / Cédula, Logo. Son datos del
> condominio *Nombre*.

The notice shows only when the four conditions hold:

- the payment is saved (not on `node/add/pagos`);
- it has a unit (`field_vivienda`);
- it has no receipt yet, in any status;
- the unit's condominium lacks at least one of the four
  ([condominium.md](condominium.md#what-counts-as-missing)).

The condominium's name is escaped and links to `node/<nid>/edit` when the
operator may edit it (`node_access('update')`); otherwise it is plain text.
The `administrador edificio` sees the notice for their condominiums, which is
right: they are who can complete the data.

It is markup inside the block (`condominium_notice`, above the prefill
button), not `drupal_set_message()`, and it never stops saving or verifying
the payment. The unit and the condominium are resolved with the functions the
emission uses; a failure is logged and the form opens without the notice
(`myapi_condominium_receipt_payment_form_notice()` in
`includes/myapi.condominium_receipt.inc`).

The notice reads today's data and the receipt reads the data at the moment
its PDF is generated, which is why it says "saldrá sin".

### Validation

- **Optional.** All six empty (blanks count as empty) is valid and stores
  nothing.
- **All or nothing.** If any field has a value, the six are required. Each
  empty one gets "`<Label>` es obligatorio si rellena los datos de
  facturación."
- **The SPEC 142 rules**, the same ones `POST /api/v1/units/{id}/billing-data`
  applies ([billing_data.md](billing_data.md#validation-rules)). Both use
  `myapi_billing_validators()` from `includes/myapi.request.inc`. Every error
  is set on its own field.
- Values are stored trimmed.
- Not validated: a payment that already has a receipt.

The labels and messages are back-office strings in Spanish, not entries of the
API catalogue (`myapi_t()`), like the other back-office forms.

---

## Data model

### `myapi_payment_billing_data`

One row per payment. Created by `myapi_update_7055()`.

| Column | Type | Null | Notes |
|---|---|---|---|
| `payment_nid` | int unsigned | no | PK. `pagos` node |
| `first_name` | varchar 128 | no | |
| `last_name` | varchar 128 | no | |
| `document_number` | varchar 13 | no | Cédula (10) or RUC (13) |
| `email` | varchar 254 | no | Where the PDF is mailed |
| `address` | varchar 255 | no | |
| `phone` | varchar 20 | no | |
| `uid` | int unsigned | no | Operator who last saved the row |
| `created` | int | no | Unix timestamp, kept on later saves |
| `changed` | int | no | Unix timestamp |

- The row belongs to the payment, not to a user or a unit. It has no
  `active` status.
- A payment without a row behaves exactly as before SPEC 144.

### When the row is written

| Save | Effect |
|---|---|
| Form with the six values | `db_merge()` on `payment_nid` |
| Form with the six values equal to the app's data it loaded (SPEC 148) | Nothing |
| Form with the block empty, and a previous row | The row is deleted |
| `node_save()` without the `myapi_billing` property (API, bot, drush, the Rule's re-save of a node that does not carry it) | Nothing: the row is neither created nor deleted |
| Payment with a receipt | Nothing |
| Payment deleted | The row is deleted (`myapi_node_delete()`) |

A database error while reading, writing or deleting is logged with
`watchdog_exception()` and swallowed; a failed read counts as "no row". It
never stops the payment from being saved, completed or deleted.

### Order against the receipt

The receipt is issued inside the same `node_save()` and reads the row, so the
row is written first:

| Path | Where the receipt is issued | Where the row is written |
|---|---|---|
| Edit "Pendiente de verificar" → "Nuevo" | `myapi_node_presave()` | Start of the `pagos` branch of `myapi_node_presave()`, when the node has a nid |
| Created in "Completado" | `myapi_node_insert()` | First line of the `pagos` branch of `myapi_node_insert()` |
| Created in "Nuevo", completed by the Rule | `myapi_node_update()` of the second save | The same first line of `myapi_node_insert()`, before the Rule saves again |
| Created in "Pendiente de verificar" | Not issued | `myapi_node_insert()`; used when the payment is verified |

If the Rule's re-save still carries `myapi_billing`, it merges the same values
again.

---

## The receipt

`myapi_payment_receipt_billing_snapshot($uid, $unit_nid, $payment_nid)`:

| Order | Source | `billing_data_id` |
|---|---|---|
| 1 | The payment's row in `myapi_payment_billing_data` | `NULL` |
| 2 | The payer's `active` row for the unit (SPEC 142) | the row's id |
| 3 | The payer's profile (SPEC 140) | `NULL` |

- `billing_data_id` points at `myapi_receipt_billing_data`, so it stays `NULL`
  with the payment's row. The snapshot already holds the values.
- The snapshot keeps its six keys; nothing says where they came from.
- The receipt mail goes to the snapshot `email`: with the payment's row, to
  the address the operator typed.
- Without `$payment_nid` the first source is skipped:
  `scripts/local/receipt-pdf-preview.sh` is unchanged.

Full description of the emission: [payment-receipt-issue.md](payment-receipt-issue.md).

---

## Owner of the e-mail

When the payment has a row, `myapi_payment_billing_owner_uid($payment_nid,
$unit_nid)` looks for the user who owns its `email`:

- the account whose `users.mail` matches, ignoring case;
- active (`status = 1`);
- an owner or occupant of the payment's unit
  (`myapi_unit_member_uids(…, 'todos')`).

None, or more than one among those, means there is no owner. An account
outside the unit with the same e-mail does not count (SPEC 144, decision 19).

With an owner, `myapi_payment_notify_recipients()` returns **only** that uid,
whatever the author's role. That function decides every recipient, so:

| What | With an owner | Without |
|---|---|---|
| Inbox and push "Pago aprobado" | That user | As before |
| Inbox and push "Comprobante generado" | That user | As before |
| Inbox and push "Pago anulado" | That user | As before |
| `payer_uid` of the receipt | That user: they can see and download it from the app (SPEC 143) | As before |
| Mail with the PDF | To the block's address, in that user's language | To the block's address, in the language of today's payer |

- The operator is not notified about that payment.
- The lookup runs every time recipients are resolved and is not stored. Only
  the receipt's `payer_uid` is fixed, as in SPEC 140. A resident who changes
  their e-mail or leaves the unit stops being the owner and the usual rule
  applies.
- The form does not tell the operator whether the e-mail belongs to a user.

**Without an owner** (the e-mail belongs to nobody in the unit, or the block
is empty) the rule is unchanged: only an `administrator` author switches to
the occupants. With a `backend` operator or a building admin, the notice, the
push and `payer_uid` stay the operator's. The PDF and its mail are still
right. Fixing that belongs to another spec.

---

## Prefill

A "Usar los datos del último comprobante de esta vivienda" button inside the
block. It is a Form API `#ajax` button served by `system/ajax`: no route of
its own.

- It validates only `field_vivienda` (`#limit_validation_errors`) and has no
  submit handler: **it saves nothing**. The operator reviews and saves the
  payment.
- It fills the six inputs with the `billing_snapshot` of the most recent
  receipt (highest `created`, then `id`, any status but `voided`) of a payment
  of the picked unit (`myapi_payment_billing_last_snapshot()`).
- No unit picked: "Elija primero la vivienda del pago." No receipts: "Esta
  vivienda no tiene comprobantes anteriores." The block is left as it is.
- An `administrador edificio` only gets data of units of their condominiums
  (SPEC 49). For any other unit the answer is the same as "no receipts".
- Not shown when the block is disabled.
- **Only AJAX can press it.** The `hide_submit` module appends a hidden input
  with the name and value of every submit button clicked. A slow click on the
  prefill (the AJAX answer re-enables the button before the mouse is
  released) leaves `myapi_billing_prefill` in the form, and the next
  "Guardar" posted it next to `op`: Drupal took the prefill as the
  triggering element, saved nothing and showed an empty form.
  `myapi_payment_billing_process_block()`, a `#process` of the fieldset added
  after the fieldset's defaults, drops that value from every request whose
  `_triggering_element_name` is not the prefill button, so "Guardar" always
  saves.

---

## Privacy and known risks

- **Personal data of people without an account.** The table holds names, ID
  numbers, addresses, phones and e-mails. It is only read from the payment
  form, with that form's permissions, is deleted with the payment, and is
  emptied by `scripts/local/sanitize.sql` when production is pulled.
- **Another resident's e-mail.** If the operator types the e-mail of another
  resident of the same unit, that resident becomes the payer: they see and
  download a receipt with someone else's data. Only owners and occupants of
  that unit count, and they already see the payment.
- **A previous resident's data.** The prefill copies the last receipt of the
  unit, which may belong to someone who no longer lives there. It is a button,
  not automatic, and the operator reviews before saving.
- **The author of an app payment can lose the notice.** If a resident
  registers a payment from the app and the operator verifies it with the
  e-mail of another member of the unit in the block, that member becomes the
  payer and the only recipient: the author does not get "Pago aprobado".
  Accepted (SPEC 144, decision 20).
- **A mistyped e-mail** sends the PDF to a third party. The field is validated
  as an address, and the block stays visible, disabled, when the payment is
  reopened.

---

## Deployment

1. `drush updb` right after uploading the code, then `drush cc all`.
   `myapi_update_7055()` creates `myapi_payment_billing_data`. Until it runs,
   every read and write of the table fails, is logged with
   `watchdog_exception()` and is answered as "no row": payments keep saving
   and completing, notifications go to the recipients of before SPEC 144, and
   receipts use the payer's data. The block shows empty and what is typed in
   it is lost.
2. Nothing else: no new queue, cron line or variable.

---

## Tests

- `tests/unit/PaymentBillingFormTest.php`:
  - the three states of the block, and the prefill button;
  - validation: empty, all or nothing, each rule, a payment with a receipt;
  - saving: create trimmed with the operator, replace keeping `created`,
    delete when emptied or blank, no property, no nid, half filled, with a
    receipt, deleting the payment, read, write and delete failures;
  - a corrupt receipt snapshot shows an empty, still disabled block;
  - the app's data (SPEC 148): loaded into the inputs, sent back unchanged
    (not validated, not stored), changed or emptied by the operator; the
    profile preview, escaped values; nothing with a row, a receipt, a new
    payment, no unit or nothing to show;
  - the "Ver comprobante" link: to the highest version with a receipt and
    access, absent without a receipt or without access;
  - the condominium notice (SPEC 151): shown for a saved payment with a unit,
    no receipt and an incomplete condominium; the name escaped, linked only
    with edit permission; absent on a new payment, without a unit, with a
    receipt, with a complete condominium, or when the unit or the condominium
    does not load; a failure logged and the form built without it;
  - prefill: latest non-voided receipt, none, building admin inside and
    outside their condominium, the ajax commands, and the `#process` guard
    that drops the prefill value from a regular POST;
  - the glue in `myapi.module`.
- `tests/unit/PaymentReceiptIssueTest.php`:
  - the snapshot priority;
  - the mail address;
  - the four paths writing the row before the receipt;
  - the owner as payer and sole recipient.
- `tests/unit/PaymentWorkflowTest.php`: the owner of the e-mail with a
  `backend` and an `administrator` author, case, blocked account, outsider,
  duplicates, no row.
