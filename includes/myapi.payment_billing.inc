<?php

/**
 * @file
 * Billing data typed by an operator for one payment (SPEC 144).
 *
 * The back office payment form carries a "Datos de facturación" block. What the
 * operator types there is stored in {myapi_payment_billing_data}, one row per
 * payment, and wins over the payer's own billing data when the receipt is
 * issued. The row belongs to the payment, not to a user or a unit, so it works
 * for residents who do not use the app.
 */

/**
 * The six billing keys, in the order of the form and the receipt snapshot.
 */
const MYAPI_PAYMENT_BILLING_KEYS = ['first_name', 'last_name', 'document_number', 'email', 'address', 'phone'];

/**
 * The billing row of a payment.
 *
 * @param int $payment_nid
 *   The payment (pagos) node id.
 *
 * @return array|null
 *   The six keys as strings, or NULL when the payment has no row.
 */
function myapi_payment_billing_load($payment_nid) {
  $row = db_select('myapi_payment_billing_data', 'b')
    ->fields('b', MYAPI_PAYMENT_BILLING_KEYS)
    ->condition('b.payment_nid', (int) $payment_nid)
    ->range(0, 1)
    ->execute()
    ->fetchAssoc();

  if (!$row) {
    return NULL;
  }

  $values = [];
  foreach (MYAPI_PAYMENT_BILLING_KEYS as $key) {
    $values[$key] = (string) ($row[$key] ?? '');
  }
  return $values;
}

/**
 * Writes or deletes the billing row of a payment from a saved node.
 *
 * Only the back office form sets $node->myapi_billing. A node_save() without
 * that property (the API, the bot, drush, the Rule's re-save) leaves the row
 * alone. With the property:
 *
 * - the six values present: the row is merged, trimmed, with the current user
 *   as the operator;
 * - the six values empty: the row is deleted;
 * - anything in between: nothing, because the form validation already refused
 *   it.
 *
 * A payment that already has a receipt is never touched: an issued receipt
 * does not change (SPEC 142).
 *
 * A database failure is logged and swallowed, so it never stops the payment
 * from being saved (SPEC 144, risks).
 *
 * @param object $node
 *   The 'pagos' node, with its nid already assigned.
 */
function myapi_payment_billing_save_from_node($node) {
  if (!isset($node->myapi_billing) || !is_array($node->myapi_billing) || empty($node->nid)) {
    return;
  }

  $values = [];
  foreach (MYAPI_PAYMENT_BILLING_KEYS as $key) {
    $value = $node->myapi_billing[$key] ?? '';
    $values[$key] = is_string($value) ? trim($value) : '';
  }
  $filled = count(array_filter($values, 'strlen'));
  if ($filled !== 0 && $filled !== count(MYAPI_PAYMENT_BILLING_KEYS)) {
    return;
  }

  $payment_nid = (int) $node->nid;

  try {
    if (myapi_payment_billing_has_receipt($payment_nid)) {
      return;
    }

    if ($filled === 0) {
      myapi_payment_billing_delete($payment_nid);
      return;
    }

    $created = db_select('myapi_payment_billing_data', 'b')
      ->fields('b', ['created'])
      ->condition('b.payment_nid', $payment_nid)
      ->range(0, 1)
      ->execute()
      ->fetchField();

    db_merge('myapi_payment_billing_data')
      ->key(['payment_nid' => $payment_nid])
      ->fields($values + [
        'uid'     => (int) ($GLOBALS['user']->uid ?? 0),
        'created' => ($created !== FALSE && $created !== NULL) ? (int) $created : REQUEST_TIME,
        'changed' => REQUEST_TIME,
      ])
      ->execute();
  }
  catch (Exception $e) {
    watchdog_exception('myapi', $e, 'Payment billing data write failed for payment @nid: %message', [
      '@nid'     => $payment_nid,
      '%message' => $e->getMessage(),
    ]);
  }
}

/**
 * Deletes the billing row of a payment, if any.
 *
 * @param int $payment_nid
 *   The payment (pagos) node id.
 */
function myapi_payment_billing_delete($payment_nid) {
  db_delete('myapi_payment_billing_data')
    ->condition('payment_nid', (int) $payment_nid)
    ->execute();
}

/**
 * The user who owns the billing email of a payment, if any.
 *
 * The account whose mail matches the payment row's email, case-insensitively,
 * that is active and is an owner or occupant of the payment's unit. None, or
 * more than one, means there is no owner.
 *
 * Resolved every time and never stored: a resident who changes their email or
 * leaves the unit stops being the owner, and the caller falls back to its
 * usual rule.
 *
 * @param int $payment_nid
 *   The payment (pagos) node id.
 * @param int $unit_nid
 *   The payment's unit (vivienda) node id.
 *
 * @return int|null
 *   The owner's uid, or NULL.
 */
function myapi_payment_billing_owner_uid($payment_nid, $unit_nid) {
  $billing = myapi_payment_billing_load($payment_nid);
  if ($billing === NULL || $billing['email'] === '') {
    return NULL;
  }

  module_load_include('inc', 'myapi', 'includes/myapi.unit_access');
  $member_uids = myapi_unit_member_uids([(int) $unit_nid], 'todos');
  if (!$member_uids) {
    return NULL;
  }

  $email = drupal_strtolower($billing['email']);
  $matches = [];
  foreach (user_load_multiple($member_uids) as $account) {
    if ((int) $account->status === 1
      && isset($account->mail) && is_string($account->mail)
      && drupal_strtolower($account->mail) === $email) {
      $matches[] = (int) $account->uid;
    }
  }

  return count($matches) === 1 ? $matches[0] : NULL;
}

/**
 * Whether a payment already has a receipt row, in any status.
 *
 * Read here rather than through myapi_payment_receipt_issue_exists(), so this
 * include does not depend on the emission code being loaded.
 *
 * @param int $payment_nid
 *   The payment (pagos) node id.
 *
 * @return bool
 */
function myapi_payment_billing_has_receipt($payment_nid) {
  $id = db_select('myapi_payment_receipts', 'r')
    ->fields('r', ['id'])
    ->condition('r.payment_nid', (int) $payment_nid)
    ->range(0, 1)
    ->execute()
    ->fetchField();

  return $id !== FALSE && $id !== NULL;
}
