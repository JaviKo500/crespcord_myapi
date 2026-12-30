# Payment verification workflow (`hook_node_presave`)

This is **not a REST endpoint**. It is a behavior triggered by saving a `pagos`
node, implemented as `myapi_node_presave()` in `myapi.module` (glue only) with
the logic in `includes/myapi.payment_workflow.inc`.

It replicates the legacy Rules component `rules_actualizar_saldo_pago`, but
fired by the **verification** of a payment instead of by its creation.

## Trigger

The workflow runs only when a `pagos` node is **updated** (not inserted) and its
`field_estado_pago` moves exactly:

| Source | Read | Value required to fire |
|--------|------|------------------------|
| `$node->original->field_estado_pago` | previous status (in DB) | `"Pendiente de verificar"` |
| `$node->field_estado_pago` | incoming status | `"Nuevo"` |

- A node **insert** has no `$node->original`, so it never fires: this hook is
  only for the verification-by-update.
- Any other combination (e.g. `"Completado"` → anything, or `"Completado"` →
  `"Nuevo"`) does nothing.
- The status strings are centralized as `MYAPI_PAYMENT_STATUS_PENDING`,
  `MYAPI_PAYMENT_STATUS_TRIGGER` and `MYAPI_PAYMENT_STATUS_COMPLETED` at the top
  of `includes/myapi.payment_workflow.inc`. The comparison is by exact string,
  so a differing accent, case or space breaks the trigger.
- Saving any node that is not `pagos` returns on the hook's first line, with no
  effect and no recursion.

## Preconditions

Once the transition is detected, **all** of these must hold. If any fails, the
hook returns with **no effect**: balances are untouched, no tasks are cancelled
and the payment keeps its incoming status — it is **not** forced to
`"Completado"`.

1. `field_valor` (amount) is present, numeric and strictly `> 0`.
2. `field_vivienda` references an existing node of bundle `vivienda` that is
   **published**.
3. That unit's `field_condominio` references an existing node of bundle
   `condominio`.

## Effects

When the trigger and all preconditions pass:

| Target | Field | Change |
|--------|-------|--------|
| Unit (`vivienda`) | `field_saldo_actual` (`decimal(10,4)`) | `saldo − field_valor` (a missing/`NULL` balance is treated as `0`). Saved as a **new revision** (`revision = 1`). |
| Condominium (`condominio`) | `field_saldo_caja` (`decimal(10,2)`) | `caja + field_valor` (a missing/`NULL` balance is treated as `0`). Saved as a **new revision** (`revision = 1`). |
| Payment (`pagos`) | `field_estado_pago` | Forced to `"Completado"` on the incoming node during presave, so `"Nuevo"` is never persisted and there is no second save nor recursion on the payment itself. |

Arithmetic is done in PHP `float` and stored in the field's `decimal`; the
floating-point imprecision already assumed in specs 10 and 17 is accepted. No
rounding beyond what `decimal(10,4)` / `decimal(10,2)` imposes.

**Simultaneous verifications.** Both balances are read with
`SELECT … FOR UPDATE` (`myapi_payment_lock_balance()`), unit first and then
condominium, inside the transaction of the payment's `node_save()`. A second
verification on the same unit or condominium waits for the first one to commit
and starts from its result. The legacy Rules (payment created in `"Nuevo"`,
cancellation, deletion) do **not** take this lock.

## Cancelled scheduled tasks

After updating the balances, the four pending `rules_scheduler` rows for the
unit are deleted by `config` (component) + `identifier`, where `{nid}` is the
nid of the **referenced unit** (not the payment):

| `config` (component) | `identifier` |
|----------------------|--------------|
| `rules_recordatorio_pago` | `recordatorio {nid}` |
| `rules_recalcular_con_penalizacion` | `penalizacion 10 {nid}` |
| `rules_recalcular_con_penalizacion_15` | `penalizacion 15 {nid}` |
| `rules_recalcular_con_penalizacion_31` | `penalizacion 31 {nid}` |

The delete is idempotent: if a matching row does not exist, nothing is removed
and no error is raised. This spec only **cancels** pending tasks; creating or
rescheduling those reminders/penalties stays in the existing Rules system.

**Assumption:** `rules_scheduler` is installed (it is today). If the module is
disabled, `db_delete('rules_scheduler')` would fail on the missing table; making
it optional would require wrapping the delete in `db_table_exists('rules_scheduler')`.

## Notification on approval

When a payment reaches `field_estado_pago = "Completado"`,
`myapi_payment_notify_approved($node)` (in
`includes/myapi.payment_workflow.inc`) notifies the payment's recipients (see
"Recipients" below) via `myapi_notification_create()`. There are three
independent triggers:

| Trigger | Where | Detail |
|---------|-------|--------|
| Verification transition `"Pendiente de verificar"` → `"Completado"` | End of `myapi_payment_apply_verification()` (`hook_node_presave`) | The transition above. `$node->nid` already exists (it is an update). |
| Direct creation already `"Completado"` | New branch in `hook_node_insert()` (`myapi.module`) | No preconditions: notifies with whatever the node has. |
| `"Nuevo"` → `"Completado"` via the legacy Rule `rules_actualizar_saldo_pago` | New `hook_node_update()` (`myapi.module`), guarded by `myapi_payment_is_rule_completion($node)` | A `pagos` node created directly in `"Nuevo"` (typically from the Drupal admin) is picked up by that still-active Rule, which applies the same balance changes as this file's presave logic and sets `field_estado_pago` to `"Completado"` via a `data_set` action. Rules' auto-save persists that change with a second `node_save()` (an update), which this hook observes — it does not repeat the balance work, only detects the transition and notifies. |

Regardless of which trigger fires, the generated message is the same:

| Field | Value |
|-------|-------|
| Recipient (`uids`) | `myapi_payment_notify_recipients($node, $unit_id)` — see "Recipients" below. |
| `title` | `"Pago aprobado — Ref. {reference}"` |
| `body` | `"Tu pago de {amount} ha sido aprobado.\nReferencia: {reference}\nGracias."`, with `{amount}` formatted to 2 decimals (`number_format`). |
| `type` / `source_type` / `deep_link.target` | `"payment_approved"` / `"payment"` / `"payment"` (`deep_link.id` = the payment's nid). |
| `unit_id` / `condominium_id` | Resolved from `field_vivienda` (and that unit's `field_condominio`) when present; `NULL` otherwise. Best-effort context, not a precondition. |

Missing `field_referencia`/`field_valor`/`field_vivienda` (possible on a
directly-created node, which does not go through the preconditions above) do
not block the notification: it is built with whatever the node has (empty
reference, `"0.00"` amount, `NULL` unit/condominium).

Since SPEC 154 the notice is written in Spanish and English (see
`docs/notification.md`). English: title `Payment approved — Ref. {reference}`,
body `Your payment of {amount} has been approved.\nReference: {reference}\nThank you.`

### Recipients

`myapi_payment_notify_recipients($node, $unit_id)` decides who gets "Pago
aprobado" and "Pago anulado", and the receipt's `payer_uid` is the lowest uid
it returns. "Comprobante generado" goes to that payer only. In this order:

1. **Owner of the billing e-mail (SPEC 144).** When the operator typed billing
   data for the payment in the back-office form and its e-mail belongs to
   exactly one active owner or occupant of the unit (case-insensitive), that
   user is the **only** recipient, whatever the author's role. See
   [payment-billing-form.md](payment-billing-form.md#owner-of-the-e-mail).
2. **Typed by an operator** (`myapi_payment_is_operator_entry()`). The unit's
   occupants; its owners when it has no occupant; the author when it has
   neither. A payment counts as typed by an operator when:
   - its author has the `administrator` role, even if they live in the unit; or
   - its `field_canal` is `backoffice` and its author is neither an owner nor
     an occupant of the unit. No role is named, so a role allowed to register
     payments later needs no code change.
3. **Anyone else.** The author (`node->uid`). A payment from the app or the bot
   always stays with its author, even if they have left the unit since.

Known limit: payments older than `field_canal` were all backfilled as
`backoffice`. If the resident who registered one of them has left the unit,
approving or cancelling it now notifies the current occupants.

## Receipt on completion ("Comprobante al completar", SPEC 140)

The three approval triggers above also reserve the **payment receipt**. Each
one calls `myapi_payment_receipt_issue($node)` right after
`myapi_payment_notify_approved($node)`:

| Trigger | Call site |
|---|---|
| Verification transition | End of `myapi_payment_apply_verification()` |
| Direct creation in `"Completado"` | `pagos` branch of `hook_node_insert()` |
| `"Nuevo"` → `"Completado"` by the legacy Rule | `myapi_payment_is_rule_completion()` branch of `hook_node_update()` |

- The call runs inside the payment's `node_save()` transaction. It reserves
  the number and inserts a `pending` row; the PDF, the mail and the push come
  later from the `myapi_payment_receipt` cron queue.
- **It never blocks the payment.** Any error is logged to the watchdog, the
  receipt's own writes are rolled back, and the payment still completes with
  its balances moved.
- **Idempotent.** A payment whose current receipt is `pending`, `failed` or
  `generated` issues nothing. Re-saving a `"Completado"` payment does not fire
  any trigger anyway. A current receipt that is `voided` is re-issued as a new
  version (next section).
- A payment with no unit, or with a unit that has no condominium, gets no
  receipt and leaves a warning.

Full description: `docs/payment-receipt-issue.md`.

## Receipt on cancellation and on re-completion (SPEC 145)

Two more transitions of the `pagos` branch of `hook_node_update()` touch the
receipt. Neither moves a balance.

| Transition | Detector | Call |
|---|---|---|
| Any status → `"Anulado"` | `myapi_payment_is_void_transition($node)` | `myapi_payment_receipt_void($node)` (`includes/myapi.payment_receipt_void.inc`) |
| `"Anulado"` → `"Completado"` | `myapi_payment_is_recompletion($node)` | `myapi_payment_receipt_reissue($node)` (`includes/myapi.payment_receipt_issue.inc`) |

**Cancellation.** The payment's current receipt becomes `voided`, loses its
`pdf_fid` and is enqueued; the cron queue renders its PDF again with an
"ANULADO" watermark over the original file. No mail and no push carry that
PDF. The payer keeps seeing the receipt in the app as `voided`.

- **Independent of `myapi_skip_cancel_notification`.** That flag only decides
  the "Pago anulado" notification below; the receipt is voided whoever
  cancelled the payment. `myapi_payment_is_cancellation_transition()` is now
  "the void transition, unless the flag is set".
- `PUT /api/v1/payments/%/cancel` only cancels payments that are
  "Pendiente de verificar", which have no receipt: for them the voiding does
  nothing.
- It never blocks the cancellation: a failure is logged to the watchdog.

**Re-completion.** A payment whose current receipt is `voided` gets a new
version with the same number when it is completed again:

- `"Anulado"` → `"Completado"` directly in the form re-issues **only if** the
  current receipt is `voided`. A cancelled payment that never had a receipt
  gets none this way, because it never went through the verification. This
  jump sends no "Pago aprobado".
- `"Anulado"` → `"Pendiente de verificar"` → `"Nuevo"` is a regular
  verification, with its balances, its "Pago aprobado" and its receipt.

**Balances are reverted by a Drupal Rule, not by this module.** When a
`"Completado"` payment moves to `"Anulado"`, the active Rule
`rules_anular_pago` adds the amount back to `field_saldo_actual` and takes it
out of `field_saldo_caja`. `rules_anular_pago_eiliminacion_` does the same when
a `"Completado"` payment is deleted. Both live in the database
(`rules_config`), not in this repository. So completing it again through
"Pendiente de verificar" → "Nuevo" discounts the amount once, as expected, but
the direct `"Anulado"` → `"Completado"` moves no balance: the payment ends up
completed, with a valid receipt, and the unit still owes the amount.

**Deletion.** Deleting a payment also voids its receipt, from
`hook_node_delete()`: `myapi_payment_receipt_void_deleted($node)`. Nobody is
notified. See
[payment-receipt-model.md](payment-receipt-model.md#deleting-the-payment).

Details: [payment-receipt-model.md](payment-receipt-model.md#voiding-and-re-issue-spec-145)
and [payment-receipt-issue.md](payment-receipt-issue.md#re-issue-after-a-cancellation-spec-145).

## Notification on cancellation

When a `pagos` node is **updated** and `field_estado_pago` moves to
`"Anulado"` from any other status, `myapi_payment_notify_cancelled($node)`
(in `includes/myapi.payment_workflow.inc`) notifies the payment's recipient
via `myapi_notification_create()`. Detected by
`myapi_payment_is_cancellation_transition($node)`, hooked in the `pagos`
branch of `hook_node_update()` (`myapi.module`), as an `elseif` sibling of the
approval transition above. The voiding of the receipt (previous section) runs
on the same transition but does not depend on this notification.

| Source | Read | Value required to fire |
|--------|------|------------------------|
| `$node->original->field_estado_pago` | previous status (in DB) | anything other than `"Anulado"` |
| `$node->field_estado_pago` | incoming status | `"Anulado"` |

- Only fires on **update** (`$node->original` must be set); a node inserted
  directly in `"Anulado"` never notifies.
- Any prior status qualifies (`"Pendiente de verificar"`, `"Completado"`,
  etc.) as long as it is not already `"Anulado"` — this only guards against
  re-firing on an update that leaves the payment cancelled (e.g. editing an
  already-cancelled payment without touching its status).

### Opt-out for `PUT /api/v1/payments/%/cancel`

`myapi_payment_cancel()` (spec 23, `resources/payment.resource.inc`) sets
`$node->myapi_skip_cancel_notification = TRUE;` before its own `node_save()`.
`myapi_payment_is_cancellation_transition()` checks this flag first and
returns `FALSE` when it is set, so the resident cancelling their own payment
through the endpoint is never notified of it — the notification only fires
for a cancellation made from the Drupal back office (by an administrator, on
someone else's payment).

### Recipient, message and metadata

| Field | Value |
|-------|-------|
| Recipient (`uids`) | `myapi_payment_notify_recipients($node, $unit_id)` — same resolution as the approval notification (see "Recipients" above): the owner of the payment's billing e-mail when there is one (SPEC 144); the unit's occupants, or its owners, when an operator typed the payment; otherwise the payment's author (`node->uid`). |
| `title` | `"Pago anulado — Ref. {reference}"` |
| `body` (with `field_detalle`) | `"Tu pago de {amount} ha sido anulado.\nMotivo: {detalle}\nReferencia: {reference}"` |
| `body` (without `field_detalle`) | `"Tu pago de {amount} ha sido anulado.\nReferencia: {reference}"` (no `Motivo:` line when `field_detalle` is `NULL` or empty after `trim()`) |
| `{amount}` | Formatted to 2 decimals (`number_format`); `"0.00"` if `field_valor` is missing. |
| `type` / `source_type` / `deep_link.target` | `"payment_cancelled"` / `"payment"` / `"payment"` (`deep_link.id` = the payment's nid). |
| `unit_id` / `condominium_id` | Resolved from `field_vivienda` (and that unit's `field_condominio`) when present; `NULL` otherwise. Best-effort context, not a precondition — the same resolution block as the approval notification, duplicated rather than shared. |

Missing `field_referencia`/`field_valor`/`field_vivienda` do not block the
notification: it is built with whatever the node has (empty reference,
`"0.00"` amount, `NULL` unit/condominium).

Since SPEC 154 the notice is written in Spanish and English (see
`docs/notification.md`). English: title `Payment cancelled — Ref. {reference}`,
body `Your payment of {amount} has been cancelled.` plus the `Reason: …` line
when there is one.

## Email to the back office on registration

When a resident registers a payment through `POST /api/v1/payments`,
`myapi_payment_notify_created($node, $unit, $bank_term, $file)` (in
`includes/myapi.payment_workflow.inc`) enqueues the detail email of that
payment for every **active user holding the `backend` role**, so they can
verify it.

| Aspect | Value |
|--------|-------|
| Trigger | `myapi_payment_create()` only, after `node_save()` and `file_usage_add()`, just before the `201`. A payment created from the node form, by drush or by an import emails nobody. |
| Recipients | `myapi_notification_role_uids('backend')` — role matched by **name** (never by rid), blocked accounts excluded, no implicit membership for uid 1. Building admins are **not** included. |
| Mail key | `payment_created_admin`, handled by `myapi_mail()` (`myapi.module`) and formatted by `myapi_mail_format_payment_admin()` (`includes/myapi.mail.inc`). |
| Delivery | Deferred: one `myapi_mail_queue_enqueue()` item **per recipient**, sent by the `myapi_mail_send` queue worker on the next cron run. An invalid address is logged and skipped without dragging the rest of the batch down. |
| Failure mode | Best-effort. Nobody holding the role means nothing is enqueued and the creation behaves exactly the same; the email is never a precondition of the `201`. |
| HTML | The key is in `myapi_html_mail_keys()` (`myapi.install`), so it is mapped to `MyapiHtmlMailSystem` and its HTML body is not converted to plain text. `myapi_update_7027()` applies that mapping on already-installed sites. |

**Subject:** `Nuevo pago #{nid} — Ref. {reference}, {amount}`.

**Body** — the thirteen lines, in display order, built by
`myapi_payment_backend_mail_params()` and already escaped when they are
enqueued (the queue runs on cron, so the message describes what was true at
the instant of the trigger):

| Line | Source |
|------|--------|
| Referencia | `field_referencia` (already `check_plain()`-ed at creation time, so it is **not** escaped twice). |
| Monto | `field_valor`, 2 decimals (`number_format`). |
| Forma de pago | Label of `field_forma_de_pago` from the field's `allowed_values`; the raw key when the label is gone. |
| Canal | Label of `field_canal` from the field's `allowed_values` — «Bot de WhatsApp», «App» or «Back office» — resolved the same way as `Forma de pago`: the raw key when the label is gone, and `—` when the field is empty (a payment registered before the field existed, or one saved without a channel). The field itself is never exposed by the API; see [payment.md](payment.md#internal-node-fields-not-exposed-by-any-endpoint). |
| Banco | Name of the `bancos` term, or `—` (cash). |
| Fecha del pago | `field_fecha_de_pago` reformatted as `d/m/Y` by string, never through `strtotime()`/`format_date()`, so a timezone can never shift it by a day. |
| Vivienda / Condominio | Title of the `vivienda` node and of its `field_condominio`. |
| Residente / Email | Full name from the profile fields (`field_nombre` + `field_apellidos`), falling back to the username; and the account's email so the operator can reply. |
| Comprobante | Filename of the attachment, or `—`. Always drawn: "no receipt" is what decides whether the payment can be verified at all. |
| Estado | `field_estado_pago`, i.e. `"Pendiente de verificar"`. |
| Registrado el | `$node->created`, as `d/m/Y H:i`. |

Any value that cannot be resolved renders as `—` (`MYAPI_PAYMENT_MAIL_EMPTY`)
rather than as an empty cell. `Canal` also renders `—` for a payment that was
**enqueued before the channel existed** and formatted afterwards: the queue
survives a deploy, and its stored params have no `channel` key.

**Only this email names the channel.** The approval and cancellation
notifications above are unchanged — neither their body nor their params
mention it. The channel matters to whoever receives a payment to verify; to
whoever confirms an approval, it does not.

**Button:** `Revisar pago`, pointing at `node/{nid}/edit` (absolute URL) —
the **edit form**, not the node view, because the operator's next action is
changing `field_estado_pago`. Recipients therefore need permission to edit
`pagos` nodes; without it the link lands on a 403.

Text is fixed in Spanish, not translated via `myapi_t()` — same criterion as
the notifications above.

## Status options in the back-office form

`myapi_payment_status_form_alter()` (called from
`myapi_form_pagos_node_form_alter()`) trims the `field_estado_pago` select
when an **existing** payment is edited, based on its stored status:

| Stored status | Option removed | Why |
|---|---|---|
| `"Pendiente de verificar"` | `"Completado"` | Approving is done by choosing `"Nuevo"`, which fires this workflow. A direct jump to `"Completado"` skips the balance update and the notification. |
| `"Completado"` | `"Pendiente de verificar"` | Sending it back to pending re-arms the workflow; approving it again would discount the amount twice. |

Any other stored status, and the form for a new payment, keep every option.
The option is removed from `#options`, so Drupal's form validation rejects a
forged POST carrying it ("illegal choice"). The API endpoints do not go through
this form and are not affected.

## Billing data block in the back-office form (SPEC 144)

The same form alter adds a "Datos de facturación" block whose values are
printed on the payment's receipt. They are stored **before** any receipt is
issued: at the start of the `pagos` branch of `hook_node_presave()` when the
node has a nid, and on the first line of the `pagos` branch of
`hook_node_insert()` otherwise. Full description:
[payment-billing-form.md](payment-billing-form.md).

## Out of scope

- A REST verification endpoint (`PUT /api/v1/payments/%/verify`).
- **Reverting** balances: the Rule `rules_anular_pago` does it.
- Re-adjusting balances when editing a payment that is already `"Completado"`.
- Creating or rescheduling reminders/penalties, or migrating `rules_scheduler`
  to custom code.
- Notifying the unit's owners/occupants (besides the payment's author) or
  other status transitions (rejected, cancelled) on approval.
- Emailing the back office on anything other than registration (approval,
  cancellation), or widening the registration email beyond the `backend` role
  (e.g. to the building admins of the payment's condominium).
