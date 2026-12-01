<?php

/**
 * @file
 * Emission of the payment receipt when a payment is completed (SPEC 140).
 *
 * The emission is split in two because SPEC 138 requires the PDF to be built
 * AFTER the commit, and the three "payment approved" triggers of SPEC 27 run
 * inside the transaction of node_save():
 *
 *  1. myapi_payment_receipt_issue($node), called from those triggers, reserves
 *     the number, creates the security code, inserts the 'pending' row and
 *     enqueues it. All of it inside the payment's transaction, so a rollback
 *     of the payment gives the number back.
 *  2. The queue worker (cron) renders the PDF, stores it and notifies.
 *
 * A receipt is secondary to the payment: nothing here may ever block or roll
 * back a payment. Every failure is logged to the watchdog and swallowed.
 */

/**
 * Name of the cron queue that renders receipt PDFs.
 *
 * Also defined in myapi.module (always loaded) so hook_cron_queue_info() does
 * not depend on this include; guarded here to avoid a redefinition notice.
 */
if (!defined('MYAPI_PAYMENT_RECEIPT_QUEUE')) {
  define('MYAPI_PAYMENT_RECEIPT_QUEUE', 'myapi_payment_receipt');
}

/**
 * Attempts at a unique security code before the emission gives up.
 */
define('MYAPI_PAYMENT_RECEIPT_SECURITY_CODE_ATTEMPTS', 3);

/**
 * Reserves the receipt of a payment that just reached "Completado".
 *
 * Runs inside the transaction of node_save(). It opens its own nested
 * transaction (a savepoint) so that a failure half way rolls back only the
 * receipt's own writes, never the payment: the number is given back and the
 * payment completes as if no receipt had been attempted.
 *
 * What it does, in order:
 *  - Idempotence: a payment with ANY row in {myapi_payment_receipts} returns
 *    at once. A 'pending' or 'failed' row already holds a number.
 *  - Resolves unit and condominium. Missing either logs a warning and stops.
 *  - Resolves the payer and freezes its billing snapshot.
 *  - Reserves the number and inserts the 'pending' row, retrying the security
 *    code up to MYAPI_PAYMENT_RECEIPT_SECURITY_CODE_ATTEMPTS times when it
 *    collides with its unique key.
 *  - Enqueues ['receipt_id' => id, 'attempts' => 0].
 *
 * Never throws.
 *
 * @param object $node
 *   The saved 'pagos' node (it has a nid).
 *
 * @return int
 *   The id of the inserted receipt, or 0 when nothing was inserted.
 */
function myapi_payment_receipt_issue($node) {
  try {
    module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');
    module_load_include('inc', 'myapi', 'includes/myapi.user');

    $payment_nid = isset($node->nid) ? (int) $node->nid : 0;
    if ($payment_nid <= 0) {
      watchdog('myapi', 'Payment receipt not issued: the payment has no nid.', [], WATCHDOG_WARNING);
      return 0;
    }

    if (myapi_payment_receipt_issue_exists($payment_nid)) {
      return 0;
    }

    $unit_nid = myapi_payment_receipt_issue_unit_nid($node);
    if ($unit_nid === NULL) {
      watchdog('myapi', 'Payment receipt not issued for payment @nid: it has no unit.', ['@nid' => $payment_nid], WATCHDOG_WARNING);
      return 0;
    }

    $condominium_nid = myapi_payment_receipt_issue_condominium_nid($unit_nid);
    if ($condominium_nid === NULL) {
      watchdog('myapi', 'Payment receipt not issued for payment @nid: unit @unit has no condominium.', [
        '@nid'  => $payment_nid,
        '@unit' => $unit_nid,
      ], WATCHDOG_WARNING);
      return 0;
    }

    $payer_uid = myapi_payment_receipt_issue_payer_uid($node, $unit_nid);
    $billing = myapi_payment_receipt_billing_snapshot($payer_uid, $unit_nid);

    $transaction = db_transaction();
    try {
      $number = myapi_payment_receipt_next_number($condominium_nid);
      $receipt_id = myapi_payment_receipt_issue_insert([
        'condominium_nid'  => $condominium_nid,
        'number'           => $number,
        'version'          => 1,
        'payment_nid'      => $payment_nid,
        'billing_data_id'  => $billing['billing_data_id'],
        'billing_snapshot' => drupal_json_encode($billing['snapshot']),
        'pdf_fid'          => NULL,
        'status'           => MYAPI_PAYMENT_RECEIPT_STATUS_PENDING,
        'created'          => REQUEST_TIME,
      ]);

      DrupalQueue::get(MYAPI_PAYMENT_RECEIPT_QUEUE)->createItem([
        'receipt_id' => $receipt_id,
        'attempts'   => 0,
      ]);
    }
    catch (Throwable $e) {
      $transaction->rollback();
      throw $e;
    }
    unset($transaction);

    return $receipt_id;
  }
  catch (Throwable $e) {
    watchdog('myapi', 'Payment receipt not issued for payment @nid: @message', [
      '@nid'     => isset($node->nid) ? (int) $node->nid : 0,
      '@message' => $e->getMessage(),
    ], WATCHDOG_ERROR);

    return 0;
  }
}

/**
 * Whether a payment already has any receipt row, whatever its status.
 *
 * @param int $payment_nid
 *   The payment node id.
 *
 * @return bool
 */
function myapi_payment_receipt_issue_exists($payment_nid) {
  $id = db_select('myapi_payment_receipts', 'r')
    ->fields('r', ['id'])
    ->condition('r.payment_nid', (int) $payment_nid)
    ->range(0, 1)
    ->execute()
    ->fetchField();

  return $id !== FALSE && $id !== NULL;
}

/**
 * The unit (vivienda) nid of a payment, or NULL.
 *
 * @param object $node
 *   The 'pagos' node.
 *
 * @return int|null
 */
function myapi_payment_receipt_issue_unit_nid($node) {
  if (empty($node->field_vivienda[LANGUAGE_NONE][0]['target_id'])) {
    return NULL;
  }

  return (int) $node->field_vivienda[LANGUAGE_NONE][0]['target_id'];
}

/**
 * The condominium nid of a unit, or NULL when the unit does not load or has
 * no condominium.
 *
 * @param int $unit_nid
 *   The unit node id.
 *
 * @return int|null
 */
function myapi_payment_receipt_issue_condominium_nid($unit_nid) {
  $unit = node_load((int) $unit_nid);
  if (!$unit || empty($unit->field_condominio[LANGUAGE_NONE][0]['target_id'])) {
    return NULL;
  }

  return (int) $unit->field_condominio[LANGUAGE_NONE][0]['target_id'];
}

/**
 * The payer of a payment: the lowest uid among the "payment approved"
 * recipients (SPEC 27).
 *
 * That is the author, or, when the author is an administrator, the unit's
 * occupant with the lowest uid. Deterministic on purpose: the payer's data is
 * printed on the PDF and the PDF is mailed to the payer only.
 *
 * @param object $node
 *   The 'pagos' node.
 * @param int $unit_nid
 *   The unit node id.
 *
 * @return int
 */
function myapi_payment_receipt_issue_payer_uid($node, $unit_nid) {
  module_load_include('inc', 'myapi', 'includes/myapi.payment_workflow');

  $uids = array_map('intval', myapi_payment_notify_recipients($node, (int) $unit_nid));

  return $uids ? min($uids) : (int) $node->uid;
}

/**
 * Inserts the receipt row, retrying the security code on a collision.
 *
 * Only a duplicate on the security_code key is retried, with a fresh code and
 * the SAME number. Any other failure, including a duplicate on payment_version
 * (two emissions of the same payment racing), is rethrown at once.
 *
 * @param array $fields
 *   The row without security_code.
 *
 * @return int
 *   The new receipt id.
 *
 * @throws Exception
 *   When the insert fails for another reason, or the attempts run out.
 */
function myapi_payment_receipt_issue_insert(array $fields) {
  for ($attempt = 1; ; $attempt++) {
    try {
      return (int) db_insert('myapi_payment_receipts')
        ->fields($fields + ['security_code' => myapi_payment_receipt_security_code()])
        ->execute();
    }
    catch (Exception $e) {
      if ($attempt >= MYAPI_PAYMENT_RECEIPT_SECURITY_CODE_ATTEMPTS || !myapi_payment_receipt_issue_is_code_collision($e)) {
        throw $e;
      }
    }
  }
}

/**
 * Whether an insert failed because the security code already exists.
 *
 * MySQL reports a duplicate key as SQLSTATE 23000 / driver code 1062 and names
 * the key in the message; the key on security_code is called 'security_code'.
 *
 * @param Exception $e
 *   The exception the insert threw.
 *
 * @return bool
 */
function myapi_payment_receipt_issue_is_code_collision(Exception $e) {
  if (!$e instanceof PDOException) {
    return FALSE;
  }

  $driver_code = isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : 0;
  $duplicate = $driver_code === 1062 || (string) $e->getCode() === '23000';

  return $duplicate && strpos($e->getMessage(), "'security_code'") !== FALSE;
}

/**
 * Attempts at rendering and storing a receipt PDF before it stays 'failed'.
 */
define('MYAPI_PAYMENT_RECEIPT_MAX_ATTEMPTS', 3);

/**
 * Directory of the receipt PDFs, under the private stream wrapper.
 *
 * Not private://comprobantes_pago: that folder holds the images residents
 * upload with their payments.
 */
define('MYAPI_PAYMENT_RECEIPT_DIRECTORY', 'private://payment_receipts');

/**
 * Queue worker of MYAPI_PAYMENT_RECEIPT_QUEUE: renders and stores the PDF.
 *
 * Runs on cron, after the payment's transaction committed. On success the row
 * gets its pdf_fid and moves to 'generated'. On failure it moves to 'failed'
 * and the item is re-enqueued with attempts + 1, up to
 * MYAPI_PAYMENT_RECEIPT_MAX_ATTEMPTS; after the last one it stays 'failed'
 * and an error is logged. A retry reuses the number and the security code:
 * only the PDF is rebuilt.
 *
 * Never throws: the Queue API would otherwise keep the item claimed and retry
 * it forever, bypassing the attempt counter.
 *
 * @param array $item
 *   ['receipt_id' => int, 'attempts' => int].
 */
function myapi_payment_receipt_queue_worker($item) {
  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');
  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt_pdf');

  $receipt_id = isset($item['receipt_id']) ? (int) $item['receipt_id'] : 0;
  $attempts = isset($item['attempts']) ? (int) $item['attempts'] : 0;

  $receipt = $receipt_id > 0 ? myapi_payment_receipt_issue_load($receipt_id) : FALSE;
  if (!$receipt) {
    watchdog('myapi', 'Payment receipt queue item ignored: receipt @id does not exist.', ['@id' => $receipt_id], WATCHDOG_WARNING);
    return;
  }

  $status = (string) $receipt->status;
  if ($status !== MYAPI_PAYMENT_RECEIPT_STATUS_PENDING && $status !== MYAPI_PAYMENT_RECEIPT_STATUS_FAILED) {
    // Already generated, or voided/superseded by another spec: nothing to do.
    return;
  }

  try {
    $pdf = myapi_payment_receipt_pdf_render($receipt_id);
    $file = myapi_payment_receipt_issue_store_pdf($receipt, $pdf);

    db_update('myapi_payment_receipts')
      ->fields([
        'pdf_fid' => (int) $file->fid,
        'status'  => MYAPI_PAYMENT_RECEIPT_STATUS_GENERATED,
      ])
      ->condition('id', $receipt_id)
      ->execute();
  }
  catch (Throwable $e) {
    myapi_payment_receipt_issue_fail($receipt_id, $item, $attempts + 1, $e);
  }
}

/**
 * Loads a receipt row.
 *
 * @param int $receipt_id
 *   The receipt id.
 *
 * @return object|false
 */
function myapi_payment_receipt_issue_load($receipt_id) {
  return db_select('myapi_payment_receipts', 'r')
    ->fields('r')
    ->condition('r.id', (int) $receipt_id)
    ->execute()
    ->fetchObject();
}

/**
 * Marks a receipt 'failed' and re-enqueues it while attempts remain.
 *
 * @param int $receipt_id
 *   The receipt id.
 * @param array $item
 *   The queue item that failed.
 * @param int $attempts
 *   Attempts made so far, this one included.
 * @param Throwable $e
 *   What went wrong.
 */
function myapi_payment_receipt_issue_fail($receipt_id, array $item, $attempts, Throwable $e) {
  try {
    db_update('myapi_payment_receipts')
      ->fields(['status' => MYAPI_PAYMENT_RECEIPT_STATUS_FAILED])
      ->condition('id', (int) $receipt_id)
      ->execute();
  }
  catch (Throwable $update_error) {
    // The retry below is what matters; the status is re-read on the next run.
    watchdog('myapi', 'Payment receipt @id: could not mark it failed: @message', [
      '@id'      => (int) $receipt_id,
      '@message' => $update_error->getMessage(),
    ], WATCHDOG_ERROR);
  }

  $variables = [
    '@id'      => (int) $receipt_id,
    '@n'       => $attempts,
    '@max'     => MYAPI_PAYMENT_RECEIPT_MAX_ATTEMPTS,
    '@message' => $e->getMessage(),
  ];

  if ($attempts < MYAPI_PAYMENT_RECEIPT_MAX_ATTEMPTS) {
    $item['attempts'] = $attempts;
    DrupalQueue::get(MYAPI_PAYMENT_RECEIPT_QUEUE)->createItem($item);
    watchdog('myapi', 'Payment receipt @id PDF failed (attempt @n of @max), retry queued: @message', $variables, WATCHDOG_WARNING);
  }
  else {
    watchdog('myapi', 'Payment receipt @id PDF failed (attempt @n of @max), giving up: @message', $variables, WATCHDOG_ERROR);
  }
}

/**
 * The URI of a receipt PDF.
 *
 * private://payment_receipts/{condominium_nid}/{Y}/{m}/receipt-{number}-v{version}.pdf,
 * where {Y}/{m} is the emission date and {number} is padded to six digits, the
 * way it is printed. No user data in the name.
 *
 * @param object $receipt
 *   The receipt row.
 *
 * @return string
 */
function myapi_payment_receipt_issue_pdf_uri($receipt) {
  return MYAPI_PAYMENT_RECEIPT_DIRECTORY
    . '/' . (int) $receipt->condominium_nid
    . '/' . format_date((int) $receipt->created, 'custom', 'Y/m')
    . '/receipt-' . sprintf('%06d', (int) $receipt->number) . '-v' . (int) $receipt->version . '.pdf';
}

/**
 * Stores the PDF bytes as a permanent private managed file of the payment.
 *
 * FILE_EXISTS_REPLACE so a retry after a half-finished run reuses the same
 * URI (and its file_managed row) instead of piling up renamed copies.
 *
 * @param object $receipt
 *   The receipt row.
 * @param string $pdf
 *   The PDF bytes.
 *
 * @return object
 *   The saved file.
 *
 * @throws RuntimeException
 *   When the directory cannot be prepared or the file cannot be saved.
 */
function myapi_payment_receipt_issue_store_pdf($receipt, $pdf) {
  $uri = myapi_payment_receipt_issue_pdf_uri($receipt);
  $directory = drupal_dirname($uri);

  if (!file_prepare_directory($directory, FILE_CREATE_DIRECTORY | FILE_MODIFY_PERMISSIONS)) {
    throw new RuntimeException('The directory ' . $directory . ' cannot be created or is not writable.');
  }

  $file = file_save_data($pdf, $uri, FILE_EXISTS_REPLACE);
  if (!$file || empty($file->fid)) {
    throw new RuntimeException('The PDF could not be saved to ' . $uri . '.');
  }

  file_usage_add($file, 'myapi', 'node', (int) $receipt->payment_nid);

  return $file;
}
