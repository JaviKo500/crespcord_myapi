<?php

/**
 * @file
 * Payment verification workflow for the myapi module.
 *
 * Replicates the legacy Rules component 'rules_actualizar_saldo_pago', but
 * triggered by the verification transition of a 'pagos' node instead of by its
 * creation. When a payment moves from "Pendiente de verificar" to "Nuevo" it
 * discounts the amount from the unit balance, adds it to the condominium cash
 * balance, forces the payment to "Completado" and cancels the pending
 * rules_scheduler tasks of that unit.
 *
 * The hook that drives this workflow lives in myapi.module (glue only); all the
 * business logic is here.
 *
 * The file also holds the payment notifications, which are triggered by that
 * same workflow and by POST /api/v1/payments: the resident's inbox/push rows
 * on approval and cancellation, and the detail email to the 'backend' role
 * when a resident registers a payment from the app (SPEC 80).
 */

/**
 * Payment status that a payment must have in the database (its previous value)
 * for the verification transition to fire.
 */
define('MYAPI_PAYMENT_STATUS_PENDING', 'Pendiente de verificar');

/**
 * Incoming payment status that triggers the verification. It is transient: it
 * is never persisted, the payment ends up as MYAPI_PAYMENT_STATUS_COMPLETED.
 */
define('MYAPI_PAYMENT_STATUS_TRIGGER', 'Nuevo');

/**
 * Final payment status written to the incoming node during presave.
 */
define('MYAPI_PAYMENT_STATUS_COMPLETED', 'Completado');

/**
 * Payments in this 'field_estado_pago' state are hidden from the app.
 *
 * The criterion is by exclusion: every other state is exposed. The listing also
 * hides a payment with no estado row (inner join with <> this value); the
 * detail and the receipt download hide only this exact value.
 *
 * Lived in resources/payment.resource.inc until SPEC 143, when the receipt
 * download became a second resource that needs it.
 */
define('MYAPI_PAYMENT_EXCLUDED_STATUS', 'Nuevo');

/**
 * Payment status written when a pending payment is cancelled by its owner or
 * occupant (PUT /api/v1/payments/%/cancel).
 */
define('MYAPI_PAYMENT_STATUS_CANCELLED', 'Anulado');

/**
 * Drupal role whose active users get the detail email of a payment registered
 * from the app (SPEC 80).
 *
 * Matched by NAME and never by rid — the rid differs between environments, the
 * same reasoning already documented for MYAPI_RESERVATION_NOTIFY_ROLE.
 */
define('MYAPI_PAYMENT_NOTIFY_ROLE', 'backend');

/**
 * Mail key of that detail email. Handled by myapi_mail() in myapi.module and
 * mapped to MyapiHtmlMailSystem by myapi_html_mail_keys() in myapi.install.
 */
define('MYAPI_PAYMENT_CREATED_ADMIN_MAIL_KEY', 'payment_created_admin');

/**
 * Placeholder rendered where a value could not be resolved, so every row of
 * the email keeps its shape instead of showing an empty cell.
 */
define('MYAPI_PAYMENT_MAIL_EMPTY', '—');

/**
 * The 'field_forma_de_pago' field, whose allowed_values map a stored key to the
 * label the email prints.
 *
 * Defined in resources/payment.resource.inc, which validates the input against
 * that very catalogue; both definitions are guarded so either file can be the
 * first one loaded in a request, the same pattern as MYAPI_MAIL_QUEUE.
 */
if (!defined('MYAPI_PAYMENT_METHOD_FIELD')) {
  define('MYAPI_PAYMENT_METHOD_FIELD', 'field_forma_de_pago');
}

/**
 * The 'field_canal' field, which records the door a payment came in through
 * (SPEC 129). Its allowed_values map a stored key to the label the email
 * prints, the same shape as MYAPI_PAYMENT_METHOD_FIELD.
 */
define('MYAPI_PAYMENT_CHANNEL_FIELD', 'field_canal');

/**
 * Channel of a payment registered by the WhatsApp bot (SPEC 130). Defined here
 * and not in a resource file because resources/bot.resource.inc must not reach
 * into resources/payment.resource.inc for it.
 */
define('MYAPI_PAYMENT_CHANNEL_BOT', 'bot');

/**
 * Channel of a payment registered from the app (POST /api/v1/payments).
 */
define('MYAPI_PAYMENT_CHANNEL_APP', 'app');

/**
 * Channel of a payment typed by an operator in the Drupal back office. Also
 * the value myapi_update_7046() writes on every payment that predates the
 * field: there is no reliable way to tell an app payment from a hand-typed one
 * after the fact, and a made-up label is worse than a conservative one.
 */
define('MYAPI_PAYMENT_CHANNEL_BACKOFFICE', 'backoffice');

/**
 * Reads the first value of a single-value Field API field on a node.
 *
 * Centralizes the LANGUAGE_NONE[0]['value'] access so callers do not repeat
 * the nested array lookup.
 *
 * @param object $node   The node to read from.
 * @param string $field  The field machine name (e.g. 'field_valor').
 *
 * @return mixed  The stored value, or NULL if the field has no value.
 */
function myapi_payment_field_value($node, $field) {
  if (isset($node->{$field}[LANGUAGE_NONE][0]['value'])) {
    return $node->{$field}[LANGUAGE_NONE][0]['value'];
  }
  return NULL;
}

/**
 * Loads a payment the user may read from the app, or ends the request.
 *
 * The checks of GET /api/v1/payments/% (SPEC 24), shared with
 * GET /api/v1/payments/%/receipt (SPEC 143), in their contractual order:
 *
 *  1. payment_id must be a positive integer, and reference an existing node of
 *     type 'pagos': otherwise 404 payment_not_found. The two cases are the
 *     same 404 so the client cannot tell them apart.
 *  2. A payment in MYAPI_PAYMENT_EXCLUDED_STATUS is hidden with the same 404.
 *     Checked BEFORE access, so a hidden payment never leaks its existence
 *     through a 403.
 *  3. The user must own or occupy the payment's unit: otherwise 403
 *     unit_access_denied. A payment with no unit reference is a 403 too.
 *
 * Authentication is the caller's: it runs before this, so the uid is known.
 *
 * @param mixed $payment_id
 *   The 'pagos' nid from the route, unvalidated.
 * @param int $uid
 *   The authenticated user.
 *
 * @return object
 *   The loaded 'pagos' node. Never returns on failure.
 */
function myapi_payment_load_visible($payment_id, $uid) {
  module_load_include('inc', 'myapi', 'includes/myapi.unit_access');

  if (!ctype_digit((string) $payment_id) || (int) $payment_id <= 0) {
    myapi_error('payment_not_found', 404);
  }
  $node = node_load((int) $payment_id);
  if (!$node || $node->type !== 'pagos') {
    myapi_error('payment_not_found', 404);
  }

  if (myapi_payment_field_value($node, 'field_estado_pago') === MYAPI_PAYMENT_EXCLUDED_STATUS) {
    myapi_error('payment_not_found', 404);
  }

  $vivienda_nid = isset($node->field_vivienda[LANGUAGE_NONE][0]['target_id'])
    ? $node->field_vivienda[LANGUAGE_NONE][0]['target_id']
    : NULL;
  if ($vivienda_nid === NULL || !in_array($vivienda_nid, myapi_unit_related_nids($uid))) {
    myapi_error('unit_access_denied', 403);
  }

  return $node;
}

/**
 * Detects the exact verification transition of a 'pagos' node.
 *
 * The transition fires only when the payment is being updated (so it has a
 * loaded $node->original) and its status moves from "Pendiente de verificar"
 * (previous value in the database) to "Nuevo" (incoming value). A node insert
 * has no $node->original, so it never fires here.
 *
 * @param object $node  The 'pagos' node being saved.
 *
 * @return bool  TRUE only for the "Pendiente de verificar" -> "Nuevo" update.
 */
function myapi_payment_is_verification_transition($node) {
  if (!isset($node->original)) {
    return FALSE;
  }

  $previous = myapi_payment_field_value($node->original, 'field_estado_pago');
  $incoming = myapi_payment_field_value($node, 'field_estado_pago');

  return $previous === MYAPI_PAYMENT_STATUS_PENDING
    && $incoming === MYAPI_PAYMENT_STATUS_TRIGGER;
}

/**
 * Detects the "Nuevo" -> "Completado" transition produced by the legacy Rule
 * 'rules_actualizar_saldo_pago'.
 *
 * That Rule reacts to the insert of a 'pagos' node already carrying
 * "Nuevo" (created directly in that status, typically from the Drupal admin),
 * applies the same balance changes as myapi_payment_apply_verification() and
 * sets field_estado_pago to "Completado" via a Rules data_set action. Rules'
 * auto-save then persists that change with a second node_save() (an update),
 * which is the point this function detects: it does not repeat the balance
 * work, only observes the transition already committed by the Rule.
 *
 * @param object $node  The 'pagos' node being saved.
 *
 * @return bool  TRUE only for the "Nuevo" -> "Completado" update.
 */
function myapi_payment_is_rule_completion($node) {
  if (!isset($node->original)) {
    return FALSE;
  }

  $previous = myapi_payment_field_value($node->original, 'field_estado_pago');
  $incoming = myapi_payment_field_value($node, 'field_estado_pago');

  return $previous === MYAPI_PAYMENT_STATUS_TRIGGER
    && $incoming === MYAPI_PAYMENT_STATUS_COMPLETED;
}

/**
 * Detects an update that moves a 'pagos' node into "Anulado" from the Drupal
 * back office.
 *
 * Fires on any update whose incoming field_estado_pago is "Anulado" and whose
 * previous value was not already "Anulado" (any prior status qualifies; this
 * only guards against re-firing on an update that leaves the payment
 * cancelled). The endpoint at PUT /api/v1/payments/%/cancel (spec 23) sets
 * $node->myapi_skip_cancel_notification before its own node_save() so that its
 * own cancellation never fires here.
 *
 * @param object $node  The 'pagos' node being saved.
 *
 * @return bool  TRUE only for a back-office "* -> Anulado" update, excluding
 *               opt-out saves.
 */
function myapi_payment_is_cancellation_transition($node) {
  if (!empty($node->myapi_skip_cancel_notification)) {
    return FALSE;
  }

  return myapi_payment_is_void_transition($node);
}

/**
 * Detects any update that moves a 'pagos' node into "Anulado" (SPEC 145).
 *
 * Fires on any update whose incoming field_estado_pago is "Anulado" and whose
 * previous value was not. Unlike myapi_payment_is_cancellation_transition() it
 * does NOT look at $node->myapi_skip_cancel_notification: that flag is about
 * the "Pago anulado" notification, and the receipt of a cancelled payment is
 * voided whoever cancelled it.
 *
 * @param object $node  The 'pagos' node being saved.
 *
 * @return bool  TRUE only for a "* -> Anulado" update.
 */
function myapi_payment_is_void_transition($node) {
  if (!isset($node->original)) {
    return FALSE;
  }

  $previous = myapi_payment_field_value($node->original, 'field_estado_pago');
  $incoming = myapi_payment_field_value($node, 'field_estado_pago');

  return $incoming === MYAPI_PAYMENT_STATUS_CANCELLED
    && $previous !== MYAPI_PAYMENT_STATUS_CANCELLED;
}

/**
 * Detects an update that moves a 'pagos' node straight from "Anulado" back to
 * "Completado" (SPEC 145).
 *
 * The other way back, "Anulado" -> "Pendiente de verificar" -> "Nuevo", goes
 * through myapi_payment_apply_verification() and is not this transition.
 *
 * @param object $node  The 'pagos' node being saved.
 *
 * @return bool  TRUE only for the "Anulado" -> "Completado" update.
 */
function myapi_payment_is_recompletion($node) {
  if (!isset($node->original)) {
    return FALSE;
  }

  $previous = myapi_payment_field_value($node->original, 'field_estado_pago');
  $incoming = myapi_payment_field_value($node, 'field_estado_pago');

  return $previous === MYAPI_PAYMENT_STATUS_CANCELLED
    && $incoming === MYAPI_PAYMENT_STATUS_COMPLETED;
}

/**
 * Locks a node's balance and returns its current committed value.
 *
 * Must run inside a transaction (node_save() opens it before presave): the
 * lock lasts until it ends, so a second verification on the same unit or
 * condominium waits here instead of overwriting the first one's balance.
 *
 * The value must be the one read here, never the one node_load() gives: under
 * REPEATABLE READ a plain SELECT keeps answering the snapshot taken before the
 * wait. A locking read answers the latest committed row. The {node} row is
 * locked first because a node with no stored balance has no field row to lock.
 *
 * @param int $nid  The node that holds the balance.
 * @param string $field  The balance field name.
 *
 * @return float  The balance; 0 when there is none.
 */
function myapi_payment_lock_balance($nid, $field) {
  db_select('node', 'n')
    ->fields('n', ['nid'])
    ->condition('n.nid', (int) $nid)
    ->forUpdate()
    ->execute()
    ->fetchField();

  return (float) db_select('field_data_' . $field, 'b')
    ->fields('b', [$field . '_value'])
    ->condition('b.entity_type', 'node')
    ->condition('b.entity_id', (int) $nid)
    ->condition('b.deleted', 0)
    ->forUpdate()
    ->execute()
    ->fetchField();
}

/**
 * Applies the verification workflow to a 'pagos' node in presave.
 *
 * Validates the preconditions and, only if they all pass, discounts the amount
 * from the unit balance, adds it to the condominium cash balance, forces the
 * payment to "Completado" and cancels the pending scheduled tasks. If any
 * precondition fails it returns without any effect: balances are untouched and
 * the payment keeps its incoming status (it is NOT forced to "Completado").
 *
 * @param object $node  The 'pagos' node being saved (modified in place).
 */
function myapi_payment_apply_verification($node) {
  // Precondition 1: the amount must be numeric and strictly positive.
  $amount = myapi_payment_field_value($node, 'field_valor');
  if (!is_numeric($amount) || (float) $amount <= 0) {
    return;
  }

  // Precondition 2: the payment must reference a published 'vivienda' node.
  if (!isset($node->field_vivienda[LANGUAGE_NONE][0]['target_id'])) {
    return;
  }
  $vivienda_nid = $node->field_vivienda[LANGUAGE_NONE][0]['target_id'];
  $vivienda = node_load($vivienda_nid);
  if (!$vivienda || $vivienda->type !== 'vivienda' || empty($vivienda->status)) {
    return;
  }

  // Precondition 3: the unit must reference an existing 'condominio' node.
  if (!isset($vivienda->field_condominio[LANGUAGE_NONE][0]['target_id'])) {
    return;
  }
  $condominio_nid = $vivienda->field_condominio[LANGUAGE_NONE][0]['target_id'];
  $condominio = node_load($condominio_nid);
  if (!$condominio || $condominio->type !== 'condominio') {
    return;
  }

  // Lock both balances before touching either, always unit first and then
  // condominium (the order the legacy Rules write them in), so two
  // simultaneous verifications queue up instead of losing one amount.
  $saldo = myapi_payment_lock_balance($vivienda_nid, 'field_saldo_actual');
  $caja = myapi_payment_lock_balance($condominio_nid, 'field_saldo_caja');

  // Discount the amount from the unit balance (NULL treated as 0) and save it
  // as a new revision.
  $vivienda->field_saldo_actual[LANGUAGE_NONE][0]['value'] = $saldo - (float) $amount;
  $vivienda->revision = 1;
  node_save($vivienda);

  // Add the amount to the condominium cash balance (NULL treated as 0) and save
  // it as a new revision.
  $condominio->field_saldo_caja[LANGUAGE_NONE][0]['value'] = $caja + (float) $amount;
  $condominio->revision = 1;
  node_save($condominio);

  // Force the payment status on the incoming node: the in-progress node_save()
  // persists "Completado" directly, so "Nuevo" is never stored and there is no
  // second save nor recursion on the payment itself.
  $node->field_estado_pago[LANGUAGE_NONE][0]['value'] = MYAPI_PAYMENT_STATUS_COMPLETED;

  // Cancel the pending reminder/penalty tasks scheduled for this unit.
  myapi_payment_cancel_scheduled_tasks($vivienda_nid);

  // Notify the payment's author that it was approved.
  myapi_payment_notify_approved($node);

  // Reserve the payment receipt (SPEC 140). Still inside node_save()'s
  // transaction, so a rollback of the payment gives the number back; the PDF
  // is built later by the receipt queue. Never throws.
  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt_issue');
  myapi_payment_receipt_issue($node);
}

/**
 * Cancels the pending rules_scheduler tasks of a unit.
 *
 * Replicates the four schedule_delete of the legacy rule by removing the
 * pending rows of the reminder and penalty components for this unit. Each row
 * is identified by its component name ('config') and identifier, where {nid} is
 * the unit nid. The delete is idempotent: if no matching row exists, nothing is
 * removed and no error is raised.
 *
 * @param int $vivienda_nid  The nid of the referenced 'vivienda' node.
 */
function myapi_payment_cancel_scheduled_tasks($vivienda_nid) {
  $tasks = array(
    'rules_recordatorio_pago'              => 'recordatorio ' . $vivienda_nid,
    'rules_recalcular_con_penalizacion'    => 'penalizacion 10 ' . $vivienda_nid,
    'rules_recalcular_con_penalizacion_15' => 'penalizacion 15 ' . $vivienda_nid,
    'rules_recalcular_con_penalizacion_31' => 'penalizacion 31 ' . $vivienda_nid,
  );

  foreach ($tasks as $config => $identifier) {
    db_delete('rules_scheduler')
      ->condition('config', $config)
      ->condition('identifier', $identifier)
      ->execute();
  }
}

/**
 * Notifies the author of a 'pagos' node that their payment was approved.
 *
 * Called both from the end of myapi_payment_apply_verification() (the payment
 * already has $node->nid because it is an update) and from a dedicated branch
 * in hook_node_insert() for a node created directly in "Completado" (see
 * myapi.module). Missing field_referencia/field_valor/field_vivienda do not
 * block the notification: it is built with whatever the node has (empty
 * reference, "0.00" amount, NULL unit_id/condominium_id).
 *
 * @param object $node  The 'pagos' node whose status just reached
 *                       MYAPI_PAYMENT_STATUS_COMPLETED.
 */
function myapi_payment_notify_approved($node) {
  module_load_include('inc', 'myapi', 'includes/myapi.notification');

  $reference = myapi_payment_field_value($node, 'field_referencia');
  $reference = $reference !== NULL ? $reference : '';
  $amount = number_format((float) myapi_payment_field_value($node, 'field_valor'), 2);

  $unit_id = isset($node->field_vivienda[LANGUAGE_NONE][0]['target_id'])
    ? (int) $node->field_vivienda[LANGUAGE_NONE][0]['target_id']
    : NULL;

  $condominium_id = NULL;
  if ($unit_id !== NULL) {
    $vivienda = node_load($unit_id);
    if ($vivienda && isset($vivienda->field_condominio[LANGUAGE_NONE][0]['target_id'])) {
      $condominium_id = (int) $vivienda->field_condominio[LANGUAGE_NONE][0]['target_id'];
    }
  }

  myapi_notification_create([
    'source_type'      => MYAPI_NOTIFICATION_SOURCE_PAYMENT,
    'source_nid'       => (int) $node->nid,
    'type'             => MYAPI_NOTIFICATION_TYPE_PAYMENT_APPROVED,
    'title_i18n'       => myapi_t_all('payment_approved_push_title', ['@ref' => $reference]),
    'body_i18n'        => myapi_t_all('payment_approved_push_body', [
      '@amount'          => $amount,
      '@reference_label' => myapi_t_all('notification_label_reference'),
      '@ref'             => $reference,
    ]),
    'deep_link_target' => MYAPI_NOTIFICATION_DEEP_LINK_PAYMENT,
    'deep_link_id'     => (int) $node->nid,
    'condominium_id'   => $condominium_id,
    'unit_id'          => $unit_id,
    'uids'             => myapi_payment_notify_recipients($node, $unit_id),
  ]);
}

/**
 * Notifies the recipient of a 'pagos' node that their payment was cancelled.
 *
 * Called from the "Anulado" branch of hook_node_update() (see myapi.module)
 * when the transition was made from the Drupal back office, never for the
 * opt-out save performed by PUT /api/v1/payments/%/cancel (spec 23). Reuses
 * myapi_payment_notify_recipients() unmodified, so the recipient resolution
 * (author, or occupant when the author is an administrator) is identical to
 * the "payment approved" notification. Missing field_referencia/field_valor/
 * field_vivienda do not block the notification: it is built with whatever the
 * node has (empty reference, "0.00" amount, NULL unit_id/condominium_id).
 *
 * @param object $node  The 'pagos' node whose status just reached
 *                       MYAPI_PAYMENT_STATUS_CANCELLED.
 */
function myapi_payment_notify_cancelled($node) {
  module_load_include('inc', 'myapi', 'includes/myapi.notification');

  $reference = myapi_payment_field_value($node, 'field_referencia');
  $reference = $reference !== NULL ? $reference : '';
  $amount = number_format((float) myapi_payment_field_value($node, 'field_valor'), 2);

  $reason = myapi_payment_field_value($node, 'field_detalle');
  $reason = ($reason !== NULL && trim($reason) !== '') ? trim($reason) : NULL;

  // One body per language (SPEC 154). The reason is the operator's own text
  // and travels as stored; only the sentence and the two labels translate.
  $body = myapi_t_each(function ($lang) use ($amount, $reason, $reference) {
    $text = myapi_t('payment_cancelled_push_body', ['@amount' => $amount], $lang);
    if ($reason !== NULL) {
      $text .= "\n" . myapi_t('notification_label_reason', [], $lang) . ': ' . $reason;
    }

    return $text . "\n" . myapi_t('notification_label_reference', [], $lang) . ': ' . $reference;
  });

  $unit_id = isset($node->field_vivienda[LANGUAGE_NONE][0]['target_id'])
    ? (int) $node->field_vivienda[LANGUAGE_NONE][0]['target_id']
    : NULL;

  $condominium_id = NULL;
  if ($unit_id !== NULL) {
    $vivienda = node_load($unit_id);
    if ($vivienda && isset($vivienda->field_condominio[LANGUAGE_NONE][0]['target_id'])) {
      $condominium_id = (int) $vivienda->field_condominio[LANGUAGE_NONE][0]['target_id'];
    }
  }

  myapi_notification_create([
    'source_type'      => MYAPI_NOTIFICATION_SOURCE_PAYMENT,
    'source_nid'       => (int) $node->nid,
    'type'             => MYAPI_NOTIFICATION_TYPE_PAYMENT_CANCELLED,
    'title_i18n'       => myapi_t_all('payment_cancelled_push_title', ['@ref' => $reference]),
    'body_i18n'        => $body,
    'deep_link_target' => MYAPI_NOTIFICATION_DEEP_LINK_PAYMENT,
    'deep_link_id'     => (int) $node->nid,
    'condominium_id'   => $condominium_id,
    'unit_id'          => $unit_id,
    'uids'             => myapi_payment_notify_recipients($node, $unit_id),
  ]);
}

/**
 * Resolves the recipient uid(s) of the "payment approved" notification.
 *
 * Normally the payment's own author (node->uid) is the recipient, since that
 * is the resident who registered it via the app. When an operator typed the
 * payment on the resident's behalf (myapi_payment_is_operator_entry()), the
 * unit's occupant(s) are notified instead, or its owner(s) when it has no
 * occupant. Falls back to node->uid if the unit has neither, so the
 * notification is never lost.
 *
 * Before all of that (SPEC 144): when an operator typed billing data for the
 * payment in the back office form and its email belongs to an active owner or
 * occupant of the unit, that user is the only recipient, whatever the
 * author's role. This function also decides the receipt's payer_uid, so the
 * three notifications and the payer stay in agreement.
 *
 * @param object   $node     The 'pagos' node.
 * @param int|null $unit_id  The resolved 'vivienda' nid, or NULL.
 *
 * @return array  List of recipient uids.
 */
function myapi_payment_notify_recipients($node, $unit_id) {
  if ($unit_id !== NULL && !empty($node->nid)) {
    module_load_include('inc', 'myapi', 'includes/myapi.payment_billing');
    $owner_uid = myapi_payment_billing_owner_uid((int) $node->nid, (int) $unit_id);
    if ($owner_uid !== NULL) {
      return [$owner_uid];
    }
  }

  if ($unit_id !== NULL && myapi_payment_is_operator_entry($node, $unit_id)) {
    module_load_include('inc', 'myapi', 'includes/myapi.unit_access');
    foreach (['ocupantes', 'propietarios'] as $role) {
      $member_uids = myapi_unit_member_uids([$unit_id], $role);
      if (!empty($member_uids)) {
        return $member_uids;
      }
    }
  }

  return [(int) $node->uid];
}

/**
 * Whether a payment was typed by an operator on a resident's behalf.
 *
 * TRUE when the author has the "administrator" role, even if they live in the
 * unit, or when the payment came in through the back office and its author is
 * neither an owner nor an occupant of the unit. The second rule names no role
 * on purpose: any role allowed to register payments later is covered.
 *
 * The channel matters. A payment from the app or the bot is always the
 * resident's own, so a resident who leaves the unit before it is approved
 * keeps their receipt instead of losing it to the new occupant.
 *
 * @param object $node     The 'pagos' node.
 * @param int    $unit_id  The 'vivienda' nid.
 *
 * @return bool
 */
function myapi_payment_is_operator_entry($node, $unit_id) {
  $author = user_load($node->uid);
  if ($author && !empty($author->roles) && in_array('administrator', $author->roles)) {
    return TRUE;
  }

  if (myapi_payment_field_value($node, MYAPI_PAYMENT_CHANNEL_FIELD) !== MYAPI_PAYMENT_CHANNEL_BACKOFFICE) {
    return FALSE;
  }

  module_load_include('inc', 'myapi', 'includes/myapi.unit_access');

  return !in_array((int) $node->uid, myapi_unit_member_uids([$unit_id], 'todos'), TRUE);
}

/**
 * Enqueues the detail email of a payment registered from the app (SPEC 80).
 *
 * Called from myapi_payment_create() only — this is the ONLY trigger, the same
 * criterion as myapi_reservation_notify_created(): a payment created from the
 * node form, by drush or by an import emails nobody, because an operator who
 * types a payment into the back office does not need to be told it exists.
 *
 * One queue item per recipient, so an invalid address never drags the rest of
 * the batch down. With nobody holding the role nothing is enqueued and the
 * creation behaves exactly the same — the email is best-effort and never a
 * precondition of the 201.
 *
 * The audience is exactly the 'backend' role. Building admins are deliberately
 * out: the resident's balance and its verification are handled centrally, so
 * widening it is a decision for whoever writes that spec.
 *
 * @param object      $node       The saved 'pagos' node.
 * @param object|null $unit       The 'vivienda' node already loaded by the
 *                                caller, or NULL to resolve it here.
 * @param object|null $bank_term  The 'bancos' term, or NULL when no bank.
 * @param object|null $file       The saved managed file, or NULL when none.
 */
function myapi_payment_notify_created($node, $unit = NULL, $bank_term = NULL, $file = NULL) {
  module_load_include('inc', 'myapi', 'includes/myapi.notification');

  $uids = myapi_notification_role_uids(MYAPI_PAYMENT_NOTIFY_ROLE);
  if (empty($uids)) {
    return;
  }

  module_load_include('inc', 'myapi', 'includes/myapi.mail_queue');

  $params = myapi_payment_backend_mail_params($node, $unit, $bank_term, $file);

  foreach (user_load_multiple($uids) as $account) {
    myapi_mail_queue_enqueue(MYAPI_PAYMENT_CREATED_ADMIN_MAIL_KEY, (string) $account->mail, $params);
  }
}

/**
 * Builds the already-resolved, already-escaped params of that email.
 *
 * Everything travels as a string because the mail queue runs on cron, long
 * after the payment was saved: a unit renamed or a bank term deleted in between
 * must not change the message, which describes what was true when the resident
 * pressed send (see the header of includes/myapi.mail_queue.inc).
 *
 * Two values are NOT escaped here, on purpose:
 * - 'reference', because myapi_payment_create() already ran check_plain() on it
 *   before storing it; escaping it twice would render '&amp;' in the email.
 * - 'amount', 'date' and 'created', which this function produces itself from
 *   numbers and never from user input.
 *
 * @param object      $node       The saved 'pagos' node.
 * @param object|null $unit       The 'vivienda' node, or NULL to resolve it.
 * @param object|null $bank_term  The 'bancos' term, or NULL when no bank.
 * @param object|null $file       The saved managed file, or NULL when none.
 *
 * @return array  Params consumed by myapi_mail_format_payment_admin().
 */
function myapi_payment_backend_mail_params($node, $unit = NULL, $bank_term = NULL, $file = NULL) {
  $reference = myapi_payment_field_value($node, 'field_referencia');
  $reference = ($reference !== NULL && $reference !== '') ? $reference : MYAPI_PAYMENT_MAIL_EMPTY;

  if ($unit === NULL && isset($node->field_vivienda[LANGUAGE_NONE][0]['target_id'])) {
    $unit = node_load((int) $node->field_vivienda[LANGUAGE_NONE][0]['target_id']);
  }

  $condominium = MYAPI_PAYMENT_MAIL_EMPTY;
  if ($unit && isset($unit->field_condominio[LANGUAGE_NONE][0]['target_id'])) {
    $condominium_node = node_load((int) $unit->field_condominio[LANGUAGE_NONE][0]['target_id']);
    if ($condominium_node) {
      $condominium = check_plain($condominium_node->title);
    }
  }

  $status = myapi_payment_field_value($node, 'field_estado_pago');

  return [
    'nid'         => (int) $node->nid,
    'reference'   => $reference,
    'amount'      => number_format((float) myapi_payment_field_value($node, 'field_valor'), 2),
    'method'      => myapi_payment_method_label(myapi_payment_field_value($node, 'field_forma_de_pago')),
    'channel'     => myapi_payment_channel_label(myapi_payment_field_value($node, MYAPI_PAYMENT_CHANNEL_FIELD)),
    'bank'        => $bank_term ? check_plain($bank_term->name) : MYAPI_PAYMENT_MAIL_EMPTY,
    'date'        => myapi_payment_date_label(myapi_payment_field_value($node, 'field_fecha_de_pago')),
    'unit'        => $unit ? check_plain($unit->title) : MYAPI_PAYMENT_MAIL_EMPTY,
    'condominium' => $condominium,
    'resident'    => myapi_payment_resident_label($node->uid),
    'email'       => myapi_payment_resident_mail_label($node->uid),
    'file'        => $file ? check_plain(drupal_basename($file->uri)) : MYAPI_PAYMENT_MAIL_EMPTY,
    'status'      => $status !== NULL ? check_plain($status) : MYAPI_PAYMENT_MAIL_EMPTY,
    'created'     => check_plain(format_date($node->created, 'custom', 'd/m/Y H:i')),
    // The edit form, not the node view: the operator's next action is changing
    // field_estado_pago, and this saves them the extra click. Absolute so the
    // link works from any mail client; check_plain() because url() does not
    // encode the '&' between query arguments for HTML output.
    'edit_url'    => check_plain(url('node/' . $node->nid . '/edit', array('absolute' => TRUE))),
  ];
}

/**
 * Human label of a 'field_forma_de_pago' key.
 *
 * The field's allowed_values are the same catalogue myapi_payment_create()
 * validates the input against, so a stored key always has a label here; an
 * unknown one (a payment typed straight into the database, or a value dropped
 * from the field settings afterwards) falls back to the raw key rather than to
 * an empty cell.
 *
 * @param string|null $key  The stored key, or NULL when the field is empty.
 *
 * @return string  Already escaped.
 */
function myapi_payment_method_label($key) {
  if ($key === NULL || $key === '') {
    return MYAPI_PAYMENT_MAIL_EMPTY;
  }

  $field_info = field_info_field(MYAPI_PAYMENT_METHOD_FIELD);
  $allowed = ($field_info && isset($field_info['settings']['allowed_values']))
    ? $field_info['settings']['allowed_values']
    : array();

  return check_plain(isset($allowed[$key]) ? $allowed[$key] : $key);
}

/**
 * Human label of a 'field_canal' key (SPEC 129).
 *
 * Resolved exactly like myapi_payment_method_label(): from the field's own
 * allowed_values, so the catalogue lives in one place. A payment created
 * before the field existed has no key and gets the empty placeholder; a key
 * that is no longer in allowed_values falls back to the raw value rather than
 * to an empty cell.
 *
 * @param string|null $key  The stored key, or NULL when the field is empty.
 *
 * @return string  Already escaped.
 */
function myapi_payment_channel_label($key) {
  if ($key === NULL || $key === '') {
    return MYAPI_PAYMENT_MAIL_EMPTY;
  }

  $field_info = field_info_field(MYAPI_PAYMENT_CHANNEL_FIELD);
  $allowed = ($field_info && isset($field_info['settings']['allowed_values']))
    ? $field_info['settings']['allowed_values']
    : array();

  return check_plain(isset($allowed[$key]) ? $allowed[$key] : $key);
}

/**
 * Human label of a stored 'field_fecha_de_pago' value.
 *
 * Reformats the 'Y-m-d\TH:i:s' string myapi_payment_normalize_date() produced
 * straight into 'd/m/Y', without going through strtotime()/format_date(): the
 * stored value is the calendar date the resident picked, not an instant, and
 * converting it through timezones could shift it by a day.
 *
 * @param string|null $value  The stored value, or NULL when the field is empty.
 *
 * @return string  'd/m/Y', or the placeholder when unparseable.
 */
function myapi_payment_date_label($value) {
  if ($value !== NULL && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $m)) {
    return $m[3] . '/' . $m[2] . '/' . $m[1];
  }

  return MYAPI_PAYMENT_MAIL_EMPTY;
}

/**
 * Human label of the resident who registered the payment.
 *
 * Full name when the profile has one, username otherwise — the same fallback
 * chain as myapi_calendar_user_name_label(), reached through the profile-field
 * helper of includes/myapi.user.inc instead of a query of its own.
 *
 * @param int $uid  The payment author's uid.
 *
 * @return string  Already escaped.
 */
function myapi_payment_resident_label($uid) {
  module_load_include('inc', 'myapi', 'includes/myapi.user');

  $profile = myapi_user_fetch_profile_fields((int) $uid);
  $parts = array_filter(array($profile['first_name'], $profile['last_name']));
  if (!empty($parts)) {
    return check_plain(implode(' ', $parts));
  }

  $account = user_load((int) $uid);

  return ($account && $account->name !== '')
    ? check_plain($account->name)
    : MYAPI_PAYMENT_MAIL_EMPTY;
}

/**
 * The resident's email address, so the operator can reply without looking it up.
 *
 * @param int $uid  The payment author's uid.
 *
 * @return string  Already escaped.
 */
function myapi_payment_resident_mail_label($uid) {
  $account = user_load((int) $uid);

  return ($account && !empty($account->mail))
    ? check_plain($account->mail)
    : MYAPI_PAYMENT_MAIL_EMPTY;
}

/* ---------------------------------------------------------------------------
 * 'pagos' node form alter.
 * ------------------------------------------------------------------------ */

/**
 * The 'pagos' fields only the WhatsApp bot fills (SPEC 130).
 *
 * Listed here and not read from MYAPI_BOT_PAYMENT_*_FIELD: those constants
 * live in resources/bot.resource.inc, and an include never reaches into a
 * resource file.
 *
 * @return array  Field names.
 */
function myapi_payment_bot_only_fields() {
  return array('field_banco_emisor', 'field_banco_destino', 'field_comprobante_ocr');
}

/**
 * Delegate of myapi_form_pagos_node_form_alter() (myapi.module).
 *
 * Shows the bot-only fields only while field_canal is 'bot'. They are empty on
 * every payment from the app or the back office, so on those they were three
 * blank boxes the operator could only fill by mistake.
 *
 * #states and not #access = FALSE: the operator can still switch a payment's
 * channel in the form and see the fields appear without saving first, and the
 * values travel with the submit either way, so hiding never blanks the reading
 * of a bot payment. It is presentation only; nothing here decides what gets
 * stored.
 *
 * A form without field_canal (removed by field access or another module) is
 * left untouched: with no select to watch, hiding would be permanent.
 *
 * @param array $form
 */
function myapi_payment_bot_fields_form_alter(array &$form) {
  if (!isset($form[MYAPI_PAYMENT_CHANNEL_FIELD]['#language'])) {
    return;
  }

  $selector = ':input[name="' . MYAPI_PAYMENT_CHANNEL_FIELD . '[' . $form[MYAPI_PAYMENT_CHANNEL_FIELD]['#language'] . ']"]';

  foreach (myapi_payment_bot_only_fields() as $field_name) {
    if (isset($form[$field_name])) {
      $form[$field_name]['#states']['visible'][$selector] = array('value' => MYAPI_PAYMENT_CHANNEL_BOT);
    }
  }
}

/**
 * Delegate of myapi_form_pagos_node_form_alter() (myapi.module).
 *
 * Removes from the field_estado_pago select the status a payment must never
 * jump to from the one it has stored:
 *
 * - Stored "Pendiente de verificar": "Completado" is removed. Approving a
 *   payment means choosing "Nuevo", which fires the verification workflow
 *   (balance update, forced "Completado", notification). A direct jump to
 *   "Completado" skips all of it and leaves the unit balance wrong.
 * - Stored "Completado": "Pendiente de verificar" is removed. Sending a
 *   completed payment back to pending re-arms the workflow, and approving it
 *   again would discount the same amount twice.
 *
 * The option is removed from #options, not hidden with CSS or #states: Drupal's
 * form validation then rejects a hand-crafted POST with that value as an
 * illegal choice, so the form path is enforced and not only shaped.
 *
 * Only an existing payment is touched (the stored value comes from the node
 * loaded into the form). The new-payment form, any other stored status and a
 * form without the select are left untouched.
 *
 * @param array $form
 */
function myapi_payment_status_form_alter(array &$form) {
  if (empty($form['#node']->nid) || !isset($form['field_estado_pago']['#language'])) {
    return;
  }

  $langcode = $form['field_estado_pago']['#language'];
  if (!isset($form['field_estado_pago'][$langcode]['#options'])) {
    return;
  }

  $forbidden = array(
    MYAPI_PAYMENT_STATUS_PENDING => MYAPI_PAYMENT_STATUS_COMPLETED,
    MYAPI_PAYMENT_STATUS_COMPLETED => MYAPI_PAYMENT_STATUS_PENDING,
  );

  $stored = myapi_payment_field_value($form['#node'], 'field_estado_pago');
  if ($stored !== NULL && isset($forbidden[$stored])) {
    unset($form['field_estado_pago'][$langcode]['#options'][$forbidden[$stored]]);
  }
}
