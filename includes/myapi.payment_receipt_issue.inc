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
 * Mail key and audience of the "receipt could not be generated" notice.
 *
 * The role is matched by name, never by rid.
 */
define('MYAPI_PAYMENT_RECEIPT_FAILED_MAIL_KEY', 'payment_receipt_failed_admin');
define('MYAPI_PAYMENT_RECEIPT_FAILED_NOTIFY_ROLE', 'administrator');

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
 * Holding queue of the receipts waiting for their next attempt.
 *
 * Deliberately NOT registered in hook_cron_queue_info(): nothing drains it.
 * A failed item is parked here and moved back to MYAPI_PAYMENT_RECEIPT_QUEUE by
 * myapi_payment_receipt_issue_release_retries() from hook_cron_queue_info(),
 * which drupal_cron_run() and `drush queue-run` invoke BEFORE they claim any
 * item. Re-enqueuing straight into the main
 * queue would let the same cron pass claim it again at once, and three
 * attempts would be spent within a second.
 */
define('MYAPI_PAYMENT_RECEIPT_RETRY_QUEUE', 'myapi_payment_receipt_retry');

/**
 * Attempts at a unique security code before the emission gives up.
 */
define('MYAPI_PAYMENT_RECEIPT_SECURITY_CODE_ATTEMPTS', 3);

/**
 * Attempts at rendering and storing a receipt PDF before it stays 'failed'.
 * Normally one attempt per run of the queue (see myapi_cron_queue_info()).
 */
define('MYAPI_PAYMENT_RECEIPT_MAX_ATTEMPTS', 3);

/**
 * Seconds the per-receipt lock lives when its holder dies without releasing
 * it. A render takes one or two seconds; the holder releases it as soon as it
 * finishes.
 */
define('MYAPI_PAYMENT_RECEIPT_LOCK_TIMEOUT', 60.0);

/**
 * Outcomes of myapi_payment_receipt_issue_generate().
 *
 * GENERATED: the row is 'generated' and the mail and the push were enqueued.
 * VOIDED: the voided PDF was stored; the row stays 'voided', nothing is sent.
 * CHANGED: the row changed status during the render; it was enqueued again.
 */
define('MYAPI_PAYMENT_RECEIPT_GENERATE_GENERATED', 'generated');
define('MYAPI_PAYMENT_RECEIPT_GENERATE_VOIDED', 'voided');
define('MYAPI_PAYMENT_RECEIPT_GENERATE_CHANGED', 'changed');

/**
 * Results of myapi_payment_receipt_retry(), the operator's retry (SPEC 149).
 */
define('MYAPI_PAYMENT_RECEIPT_RETRY_GENERATED', 'generated');
define('MYAPI_PAYMENT_RECEIPT_RETRY_VOIDED_GENERATED', 'voided_generated');
define('MYAPI_PAYMENT_RECEIPT_RETRY_FAILED', 'failed');
define('MYAPI_PAYMENT_RECEIPT_RETRY_LOCKED', 'locked');
define('MYAPI_PAYMENT_RECEIPT_RETRY_NOT_NEEDED', 'not_needed');

/**
 * Mail key of the payment receipt, handled by myapi_mail() in myapi.module.
 */
define('MYAPI_PAYMENT_RECEIPT_MAIL_KEY', 'payment_receipt');

/**
 * Function the mail queue calls with the outcome of the receipt mail.
 */
define('MYAPI_PAYMENT_RECEIPT_MAIL_RESULT_CALLBACK', 'myapi_payment_receipt_mail_result');

/**
 * Reserves the receipt of a payment that just reached "Completado".
 *
 * Runs inside the transaction of node_save(). It opens its own nested
 * transaction (a savepoint) so that a failure half way rolls back only the
 * receipt's own writes, never the payment: the number is given back and the
 * payment completes as if no receipt had been attempted.
 *
 * What it does, in order:
 *  - Decides by the current receipt of the payment, the row with the highest
 *    version (SPEC 145):
 *      - no row: version 1 with a new number;
 *      - 'voided': the payment was cancelled and is "Completado" again. A new
 *        row with the SAME condominium_nid and number, version + 1. The counter
 *        does not move and the voided row is left as it is;
 *      - any other status: returns at once. A 'pending' or 'failed' row
 *        already holds a number.
 *  - Resolves unit and condominium. Missing either logs a warning and stops.
 *  - Resolves the payer, stores its uid on the row (payer_uid) and freezes its
 *    billing snapshot. The billing data an operator typed for this payment
 *    wins over the payer's own (SPEC 144). The worker mails that stored payer:
 *    it never resolves the payer a second time.
 *  - Reserves the number (version 1 only) and inserts the 'pending' row, with
 *    its own security code, retrying the security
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

    $current = myapi_payment_receipt_current($payment_nid);
    if ($current && (string) $current->status !== MYAPI_PAYMENT_RECEIPT_STATUS_VOIDED) {
      return 0;
    }

    $unit_nid = myapi_payment_receipt_issue_unit_nid($node);
    if ($unit_nid === NULL) {
      watchdog('myapi', 'Payment receipt not issued for payment @nid: it has no unit.', ['@nid' => $payment_nid], WATCHDOG_WARNING);
      return 0;
    }

    // A new version keeps the condominium of the receipt it replaces: the
    // number belongs to that condominium's sequence.
    $condominium_nid = $current
      ? (int) $current->condominium_nid
      : myapi_payment_receipt_issue_condominium_nid($unit_nid);
    if ($condominium_nid === NULL) {
      watchdog('myapi', 'Payment receipt not issued for payment @nid: unit @unit has no condominium.', [
        '@nid'  => $payment_nid,
        '@unit' => $unit_nid,
      ], WATCHDOG_WARNING);
      return 0;
    }

    $payer_uid = myapi_payment_receipt_issue_payer_uid($node, $unit_nid);
    $billing = myapi_payment_receipt_billing_snapshot($payer_uid, $unit_nid, $payment_nid);

    $transaction = db_transaction();
    try {
      $number = $current
        ? (int) $current->number
        : myapi_payment_receipt_next_number($condominium_nid);
      $receipt_id = myapi_payment_receipt_issue_insert([
        'condominium_nid'  => $condominium_nid,
        'number'           => $number,
        'version'          => $current ? (int) $current->version + 1 : 1,
        'payment_nid'      => $payment_nid,
        'billing_data_id'  => $billing['billing_data_id'],
        'payer_uid'        => $payer_uid,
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
      // A deadlock or lost connection may have aborted the whole transaction
      // already, and then rolling back to the savepoint fails too. That second
      // error must not replace the first: the original one is what gets
      // logged below.
      try {
        $transaction->rollback();
      }
      catch (Throwable $rollback_error) {
        watchdog('myapi', 'Payment receipt for payment @nid: the savepoint could not be rolled back: @message', [
          '@nid'     => $payment_nid,
          '@message' => $rollback_error->getMessage(),
        ], WATCHDOG_ERROR);
      }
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
 * Re-issues the receipt of a payment that went straight from "Anulado" back
 * to "Completado" (SPEC 145).
 *
 * That jump skips the verification, so it only issues when the payment
 * already had a receipt and it is 'voided': a cancelled payment that was never
 * verified must not get a receipt this way. The new version itself is issued
 * by myapi_payment_receipt_issue().
 *
 * Never throws.
 *
 * @param object $node
 *   The saved 'pagos' node (it has a nid).
 *
 * @return int
 *   The id of the inserted receipt, or 0 when nothing was inserted.
 */
function myapi_payment_receipt_reissue($node) {
  try {
    module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');

    $payment_nid = isset($node->nid) ? (int) $node->nid : 0;
    $current = $payment_nid > 0 ? myapi_payment_receipt_current($payment_nid) : FALSE;
    if (!$current || (string) $current->status !== MYAPI_PAYMENT_RECEIPT_STATUS_VOIDED) {
      return 0;
    }
  }
  catch (Throwable $e) {
    watchdog('myapi', 'Payment receipt not re-issued for payment @nid: @message', [
      '@nid'     => isset($node->nid) ? (int) $node->nid : 0,
      '@message' => $e->getMessage(),
    ], WATCHDOG_ERROR);

    return 0;
  }

  return myapi_payment_receipt_issue($node);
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
 * That is the author, or, when an operator typed the payment, the unit's
 * occupant (or owner, without occupants) with the lowest uid. Deterministic on purpose: the payer's data is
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
 * Queue worker of MYAPI_PAYMENT_RECEIPT_QUEUE: renders and stores the PDF.
 *
 * Runs on cron, after the payment's transaction committed. It processes a row
 * in two cases (SPEC 145):
 *  - 'pending' or 'failed': the regular emission. On success the row gets its
 *    pdf_fid and moves to 'generated', and the mail and the push go out.
 *  - 'voided' with a NULL pdf_fid: the voided PDF, with its watermark, is
 *    written over the original at the same URI. The row only gets its pdf_fid:
 *    it stays 'voided' and nothing is mailed or pushed.
 * Any other row is left alone. The work itself is
 * myapi_payment_receipt_issue_generate(), shared with the operator's retry.
 *
 * The row is read and processed under the receipt's lock (SPEC 149), so the
 * worker and an operator's retry never build the same PDF at the same time.
 * When the lock is taken the item is parked, with its attempts untouched, and
 * comes back on the next cron: by then the other holder has finished and the
 * row says whether there is anything left to do.
 *
 * On failure a 'pending' or 'failed' row moves to 'failed' (a 'voided' one
 * keeps its status) and the item, with attempts + 1, is parked in
 * MYAPI_PAYMENT_RECEIPT_RETRY_QUEUE until the NEXT cron run, up to
 * MYAPI_PAYMENT_RECEIPT_MAX_ATTEMPTS; after the last one an error is logged.
 * A retry reuses the number and the security code: only the PDF is rebuilt.
 *
 * Never throws: the Queue API would otherwise keep the item claimed and retry
 * it forever, bypassing the attempt counter.
 *
 * @param array $item
 *   ['receipt_id' => int, 'attempts' => int].
 */
function myapi_payment_receipt_queue_worker($item) {
  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');

  $receipt_id = isset($item['receipt_id']) ? (int) $item['receipt_id'] : 0;
  $attempts = isset($item['attempts']) ? (int) $item['attempts'] : 0;

  if ($receipt_id <= 0) {
    watchdog('myapi', 'Payment receipt queue item ignored: receipt @id does not exist.', ['@id' => $receipt_id], WATCHDOG_WARNING);
    return;
  }

  $lock = myapi_payment_receipt_issue_lock_name($receipt_id);
  $locked = FALSE;

  try {
    $locked = (bool) lock_acquire($lock, MYAPI_PAYMENT_RECEIPT_LOCK_TIMEOUT);
    if (!$locked) {
      // Somebody else is building this PDF right now. Not an attempt.
      DrupalQueue::get(MYAPI_PAYMENT_RECEIPT_RETRY_QUEUE)->createItem([
        'receipt_id' => $receipt_id,
        'attempts'   => $attempts,
      ]);
      watchdog('myapi', 'Payment receipt @id is being generated by another process: parked for the next cron.', ['@id' => $receipt_id], WATCHDOG_INFO);
      return;
    }

    // Read under the lock: what a retry just finished is already on the row.
    $receipt = myapi_payment_receipt_load($receipt_id);
    if (!$receipt) {
      watchdog('myapi', 'Payment receipt queue item ignored: receipt @id does not exist.', ['@id' => $receipt_id], WATCHDOG_WARNING);
      return;
    }
    if (!myapi_payment_receipt_issue_needs_pdf($receipt)) {
      // Generated, superseded, or voided with its PDF: nothing to do.
      return;
    }

    myapi_payment_receipt_issue_generate($receipt);
  }
  catch (Throwable $e) {
    myapi_payment_receipt_issue_fail($receipt_id, is_array($item) ? $item : ['receipt_id' => $receipt_id], $attempts + 1, $e);
  }
  finally {
    if ($locked) {
      lock_release($lock);
    }
  }
}

/**
 * Name of the lock that serializes the PDF generation of one receipt.
 *
 * @param int $receipt_id
 *   The receipt id.
 *
 * @return string
 */
function myapi_payment_receipt_issue_lock_name($receipt_id) {
  return 'myapi_payment_receipt_' . (int) $receipt_id;
}

/**
 * Whether a row is in one of the states in which a PDF is generated:
 * 'pending' or 'failed', or 'voided' without a PDF (SPEC 145).
 *
 * @param object $receipt
 *   The receipt row.
 *
 * @return bool
 */
function myapi_payment_receipt_issue_needs_pdf($receipt) {
  $status = (string) $receipt->status;

  if ($status === MYAPI_PAYMENT_RECEIPT_STATUS_VOIDED) {
    return empty($receipt->pdf_fid);
  }

  return $status === MYAPI_PAYMENT_RECEIPT_STATUS_PENDING || $status === MYAPI_PAYMENT_RECEIPT_STATUS_FAILED;
}

/**
 * Renders the PDF of a receipt, stores it, updates the row and notifies.
 *
 * The one place where a PDF is generated: the queue worker and the operator's
 * retry (SPEC 149) both call it, holding the receipt's lock, with a row for
 * which myapi_payment_receipt_issue_needs_pdf() is TRUE.
 *
 * The UPDATE that stores pdf_fid also clears last_error and last_error_time,
 * and is conditional on the status the row had when it was read. When it
 * matches no row, the payment was voided or re-issued during the render:
 * nothing is sent and the receipt goes to the queue, so the file is rebuilt
 * for its current status.
 *
 * Once the PDF is stored nothing here throws: the mail and the push have
 * their own queues and retries, and a failure to enqueue either is logged.
 *
 * @param object $receipt
 *   The receipt row, as just read.
 *
 * @return string
 *   One of the MYAPI_PAYMENT_RECEIPT_GENERATE_* constants.
 *
 * @throws Throwable
 *   When the PDF cannot be rendered or stored, or the row cannot be updated.
 *   The row is left as it was: recording the failure is the caller's job.
 */
function myapi_payment_receipt_issue_generate($receipt) {
  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');
  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt_pdf');

  $receipt_id = (int) $receipt->id;
  $status = (string) $receipt->status;
  $voided = $status === MYAPI_PAYMENT_RECEIPT_STATUS_VOIDED;

  $pdf = myapi_payment_receipt_pdf_render($receipt_id);
  $file = myapi_payment_receipt_issue_store_pdf($receipt, $pdf);

  // A stored PDF clears the reason of the last failed attempt (SPEC 149).
  $fields = [
    'pdf_fid'         => (int) $file->fid,
    'last_error'      => NULL,
    'last_error_time' => NULL,
  ];
  if (!$voided) {
    $fields['status'] = MYAPI_PAYMENT_RECEIPT_STATUS_GENERATED;
  }

  // Conditional on the status the row started with: a row voided (or
  // re-issued) during the render must not be overwritten.
  $updated = db_update('myapi_payment_receipts')
    ->fields($fields)
    ->condition('id', $receipt_id)
    ->condition('status', $status)
    ->execute();

  if (!$updated) {
    // The status changed under the render: the stored file may not match it.
    // Nothing is sent; a fresh item rebuilds the file for the current status.
    try {
      DrupalQueue::get(MYAPI_PAYMENT_RECEIPT_QUEUE)->createItem([
        'receipt_id' => $receipt_id,
        'attempts'   => 0,
      ]);
      watchdog('myapi', 'Payment receipt @id changed status while its PDF was rendered: enqueued again.', ['@id' => $receipt_id], WATCHDOG_INFO);
    }
    catch (Throwable $e) {
      watchdog('myapi', 'Payment receipt @id changed status while its PDF was rendered and could not be enqueued again: @message', [
        '@id'      => $receipt_id,
        '@message' => $e->getMessage(),
      ], WATCHDOG_ERROR);
    }
    return MYAPI_PAYMENT_RECEIPT_GENERATE_CHANGED;
  }

  if ($voided) {
    // A voided PDF is never mailed nor pushed (SPEC 145).
    return MYAPI_PAYMENT_RECEIPT_GENERATE_VOIDED;
  }

  $receipt->pdf_fid = (int) $file->fid;
  $receipt->status = MYAPI_PAYMENT_RECEIPT_STATUS_GENERATED;

  // The PDF is stored: from here on the row never goes back to 'failed'. The
  // mail and the push have their own queues and retries, and a failure to
  // enqueue either is logged, not retried. Each has its own try so one failing
  // does not cost the other.
  try {
    myapi_payment_receipt_issue_enqueue_mail($receipt);
  }
  catch (Throwable $e) {
    watchdog('myapi', 'Payment receipt @id: the mail could not be enqueued: @message', [
      '@id'      => $receipt_id,
      '@message' => $e->getMessage(),
    ], WATCHDOG_ERROR);
  }
  try {
    myapi_payment_receipt_issue_notify($receipt);
  }
  catch (Throwable $e) {
    watchdog('myapi', 'Payment receipt @id: the notification could not be created: @message', [
      '@id'      => $receipt_id,
      '@message' => $e->getMessage(),
    ], WATCHDOG_ERROR);
  }

  return MYAPI_PAYMENT_RECEIPT_GENERATE_GENERATED;
}

/**
 * Whether the operator may retry a receipt from the back office (SPEC 149).
 *
 * The three conditions at once: the row is the highest version of its payment
 * (an earlier version is never rebuilt), it has no PDF, and its status is
 * 'failed', 'pending' or 'voided', the three in which a PDF is generated.
 *
 * @param object|false $receipt
 *   The receipt row.
 *
 * @return bool
 */
function myapi_payment_receipt_retry_allowed($receipt) {
  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');

  if (!$receipt || !empty($receipt->pdf_fid) || !myapi_payment_receipt_issue_needs_pdf($receipt)) {
    return FALSE;
  }

  $current = myapi_payment_receipt_current((int) $receipt->payment_nid);

  return $current && (int) $current->id === (int) $receipt->id;
}

/**
 * The operator's retry: generates the PDF of a receipt now, in this request
 * (SPEC 149).
 *
 * Same code as the queue worker, myapi_payment_receipt_issue_generate(), under
 * the same lock. The differences are what happens around it:
 *  - the row must pass myapi_payment_receipt_retry_allowed(), checked again
 *    under the lock;
 *  - a failure is stored on the row (status and last_error) but nothing is
 *    parked: the operator's retry neither counts towards the automatic
 *    attempts nor restarts them;
 *  - every call that reaches the lock leaves one watchdog entry with the
 *    operator's uid, the receipt id and the result.
 *
 * Never throws.
 *
 * @param int $receipt_id
 *   The receipt id.
 *
 * @return array
 *   ['result' => one of the MYAPI_PAYMENT_RECEIPT_RETRY_* constants,
 *    'error'  => the reason, only for MYAPI_PAYMENT_RECEIPT_RETRY_FAILED;
 *                NULL otherwise].
 */
function myapi_payment_receipt_retry($receipt_id) {
  $receipt_id = (int) $receipt_id;
  $lock = myapi_payment_receipt_issue_lock_name($receipt_id);
  $locked = FALSE;
  $error = NULL;

  try {
    module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');

    $locked = (bool) lock_acquire($lock, MYAPI_PAYMENT_RECEIPT_LOCK_TIMEOUT);
    if (!$locked) {
      $result = MYAPI_PAYMENT_RECEIPT_RETRY_LOCKED;
    }
    else {
      $receipt = $receipt_id > 0 ? myapi_payment_receipt_load($receipt_id) : FALSE;
      if (!myapi_payment_receipt_retry_allowed($receipt)) {
        $result = MYAPI_PAYMENT_RECEIPT_RETRY_NOT_NEEDED;
      }
      else {
        list($result, $error) = myapi_payment_receipt_retry_generate($receipt);
      }
    }
  }
  catch (Throwable $e) {
    // The generation has its own catch: this is the lock or the read failing.
    $result = MYAPI_PAYMENT_RECEIPT_RETRY_FAILED;
    $error = myapi_payment_receipt_issue_error_text($e);
  }
  finally {
    if ($locked) {
      try {
        lock_release($lock);
      }
      catch (Throwable $release_error) {
        // The lock expires on its own.
      }
    }
  }

  try {
    watchdog('myapi', 'Payment receipt @id retried by user @uid: @result@detail', [
      '@id'     => $receipt_id,
      '@uid'    => isset($GLOBALS['user']->uid) ? (int) $GLOBALS['user']->uid : 0,
      '@result' => $result,
      '@detail' => $error !== NULL ? ' (' . $error . ')' : '',
    ], $result === MYAPI_PAYMENT_RECEIPT_RETRY_FAILED ? WATCHDOG_ERROR : WATCHDOG_INFO);
  }
  catch (Throwable $log_error) {
    // The result is what the operator needs; a log that fails must not hide it.
  }

  return ['result' => $result, 'error' => $error];
}

/**
 * Generates the PDF for myapi_payment_receipt_retry() and maps the outcome.
 *
 * A failure is stored on the row; nothing is parked for the cron.
 *
 * @param object $receipt
 *   The receipt row, read under the lock.
 *
 * @return array
 *   [result, error]: one of the MYAPI_PAYMENT_RECEIPT_RETRY_* constants (never
 *   LOCKED) and the reason of a failure, NULL otherwise.
 */
function myapi_payment_receipt_retry_generate($receipt) {
  try {
    $outcome = myapi_payment_receipt_issue_generate($receipt);
  }
  catch (Throwable $e) {
    myapi_payment_receipt_issue_record_failure((int) $receipt->id, $e);

    return [MYAPI_PAYMENT_RECEIPT_RETRY_FAILED, myapi_payment_receipt_issue_error_text($e)];
  }

  if ($outcome === MYAPI_PAYMENT_RECEIPT_GENERATE_GENERATED) {
    return [MYAPI_PAYMENT_RECEIPT_RETRY_GENERATED, NULL];
  }
  if ($outcome === MYAPI_PAYMENT_RECEIPT_GENERATE_VOIDED) {
    return [MYAPI_PAYMENT_RECEIPT_RETRY_VOIDED_GENERATED, NULL];
  }

  // The row changed during the render; the queue rebuilds it.
  return [MYAPI_PAYMENT_RECEIPT_RETRY_NOT_NEEDED, NULL];
}

/**
 * Writes a failed PDF attempt on the row. Shared by the queue worker and the
 * operator's retry.
 *
 * Only a 'pending' or 'failed' row moves to 'failed'. A 'voided' row keeps its
 * status (SPEC 145).
 *
 * Every failed attempt also stores its reason and its time on the row
 * (last_error, last_error_time), on a 'voided' row without a PDF too, so the
 * back office can show why there is no PDF (SPEC 149). A 'generated' or
 * 'superseded' row, and a 'voided' one that already has its PDF, are never
 * written: they have nothing left to generate.
 *
 * Never throws: a row that cannot be written is logged.
 *
 * @param int $receipt_id
 *   The receipt id.
 * @param Throwable $e
 *   What went wrong.
 */
function myapi_payment_receipt_issue_record_failure($receipt_id, Throwable $e) {
  try {
    $error = [
      'last_error'      => myapi_payment_receipt_issue_error_text($e),
      'last_error_time' => REQUEST_TIME,
    ];

    db_update('myapi_payment_receipts')
      ->fields(['status' => MYAPI_PAYMENT_RECEIPT_STATUS_FAILED] + $error)
      ->condition('id', (int) $receipt_id)
      ->condition('status', [MYAPI_PAYMENT_RECEIPT_STATUS_PENDING, MYAPI_PAYMENT_RECEIPT_STATUS_FAILED], 'IN')
      ->execute();

    // A voided row keeps its status and still records why its PDF failed.
    // Only while it has no PDF: a stale queue item must not leave a reason on
    // a voided receipt that is complete.
    db_update('myapi_payment_receipts')
      ->fields($error)
      ->condition('id', (int) $receipt_id)
      ->condition('status', MYAPI_PAYMENT_RECEIPT_STATUS_VOIDED)
      ->isNull('pdf_fid')
      ->execute();
  }
  catch (Throwable $update_error) {
    // For the worker the retry is what matters; the status is re-read on the
    // next run.
    watchdog('myapi', 'Payment receipt @id: could not mark it failed: @message', [
      '@id'      => (int) $receipt_id,
      '@message' => $update_error->getMessage(),
    ], WATCHDOG_ERROR);
  }
}

/**
 * Marks a receipt 'failed' and parks it for the next cron while attempts
 * remain.
 *
 * The row is written by myapi_payment_receipt_issue_record_failure(); this
 * adds the automatic retry of the queue worker.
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
  myapi_payment_receipt_issue_record_failure($receipt_id, $e);

  $variables = [
    '@id'      => (int) $receipt_id,
    '@n'       => $attempts,
    '@max'     => MYAPI_PAYMENT_RECEIPT_MAX_ATTEMPTS,
    '@message' => $e->getMessage(),
  ];

  if ($attempts < MYAPI_PAYMENT_RECEIPT_MAX_ATTEMPTS) {
    $item['attempts'] = $attempts;
    DrupalQueue::get(MYAPI_PAYMENT_RECEIPT_RETRY_QUEUE)->createItem($item);
    watchdog('myapi', 'Payment receipt @id PDF failed (attempt @n of @max), retry on the next cron: @message', $variables, WATCHDOG_WARNING);
  }
  else {
    watchdog('myapi', 'Payment receipt @id PDF failed (attempt @n of @max), giving up: @message', $variables, WATCHDOG_ERROR);
    myapi_payment_receipt_issue_notify_failure($receipt_id, $e);
  }
}

/**
 * Mails the administrators that a receipt ran out of automatic attempts.
 *
 * One queue item per active user of MYAPI_PAYMENT_RECEIPT_FAILED_NOTIFY_ROLE.
 * Only the queue worker gets here: an operator's failed retry shows its reason
 * on the screen. A receipt whose payment was deleted notifies nobody, because
 * there is nothing left to retry.
 *
 * Never throws.
 *
 * @param int $receipt_id
 *   The receipt id.
 * @param Throwable $e
 *   What went wrong in the last attempt.
 *
 * @return int
 *   Number of mails enqueued.
 */
function myapi_payment_receipt_issue_notify_failure($receipt_id, Throwable $e) {
  $queued = 0;

  try {
    module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');
    module_load_include('inc', 'myapi', 'includes/myapi.payment_workflow');
    module_load_include('inc', 'myapi', 'includes/myapi.notification');
    module_load_include('inc', 'myapi', 'includes/myapi.mail_queue');

    $receipt = myapi_payment_receipt_load((int) $receipt_id);
    $payment = $receipt ? node_load((int) $receipt->payment_nid) : FALSE;
    if (!$payment) {
      return 0;
    }

    $uids = myapi_notification_role_uids(MYAPI_PAYMENT_RECEIPT_FAILED_NOTIFY_ROLE);
    if (!$uids) {
      return 0;
    }

    $condominium = node_load((int) $receipt->condominium_nid);
    $params = [
      'number'      => check_plain(myapi_payment_receipt_number_label($receipt->number)),
      'payment_nid' => (int) $receipt->payment_nid,
      'reference'   => check_plain((string) myapi_payment_field_value($payment, 'field_referencia')),
      'condominium' => $condominium && isset($condominium->title) ? check_plain((string) $condominium->title) : '',
      'error'       => check_plain(myapi_payment_receipt_issue_error_text($e)),
      'url'         => check_plain(myapi_payment_receipt_public_base_url() . '/admin/content/payment-receipts/' . (int) $receipt->id),
    ];

    foreach (user_load_multiple($uids) as $account) {
      if (myapi_mail_queue_enqueue(MYAPI_PAYMENT_RECEIPT_FAILED_MAIL_KEY, (string) $account->mail, $params)) {
        $queued++;
      }
    }
  }
  catch (Throwable $notify_error) {
    watchdog('myapi', 'Payment receipt @id: the administrators could not be told it failed: @message', [
      '@id'      => (int) $receipt_id,
      '@message' => $notify_error->getMessage(),
    ], WATCHDOG_ERROR);
  }

  return $queued;
}

/**
 * The text stored in last_error: the exception message, cut to the 255
 * characters of the column.
 *
 * Invalid UTF-8 is replaced first, because the database would refuse it and
 * the reason would be lost. A message that is empty is replaced by the class of
 * the exception, so the row never claims a failure without saying anything.
 *
 * @param Throwable $e
 *   What went wrong.
 *
 * @return string
 */
function myapi_payment_receipt_issue_error_text(Throwable $e) {
  $message = trim(mb_scrub((string) $e->getMessage(), 'UTF-8'));
  if ($message === '') {
    $message = get_class($e);
  }

  return mb_substr($message, 0, 255, 'UTF-8');
}

/**
 * Moves every parked receipt back to the receipt queue.
 *
 * Called from myapi_cron_queue_info(), which drupal_cron_run() and
 * `drush queue-run` invoke before claiming any item. The items released here
 * normally get their next attempt in this same run, one run after they failed
 * (myapi_cron_queue_info() explains when two attempts can share a minute). Locally,
 * `make queue` gets it through its queue-run.
 *
 * Never throws: a failure here only delays the retries to the next cron.
 *
 * @return int
 *   Number of items released.
 */
function myapi_payment_receipt_issue_release_retries() {
  $released = 0;

  try {
    $retry = DrupalQueue::get(MYAPI_PAYMENT_RECEIPT_RETRY_QUEUE);
    $queue = DrupalQueue::get(MYAPI_PAYMENT_RECEIPT_QUEUE);

    while ($claimed = $retry->claimItem()) {
      $queue->createItem($claimed->data);
      $retry->deleteItem($claimed);
      $released++;
    }
  }
  catch (Throwable $e) {
    watchdog('myapi', 'Payment receipt retries could not be released: @message', ['@message' => $e->getMessage()], WATCHDOG_ERROR);
  }

  return $released;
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
  // The directory and the number label.
  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');

  return MYAPI_PAYMENT_RECEIPT_DIRECTORY
    . '/' . (int) $receipt->condominium_nid
    . '/' . format_date((int) $receipt->created, 'custom', 'Y/m')
    . '/receipt-' . myapi_payment_receipt_number_label($receipt->number) . '-v' . (int) $receipt->version . '.pdf';
}

/**
 * Stores the PDF bytes as a permanent private managed file of the payment.
 *
 * FILE_EXISTS_REPLACE so a retry after a half-finished run, and the voided
 * PDF that overwrites the original (SPEC 145), reuse the same URI (and its
 * file_managed row) instead of piling up renamed copies. A reused file that
 * already has its usage does not get a second one.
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

  $payment_nid = (int) $receipt->payment_nid;
  $usage = file_usage_list($file);
  if (empty($usage['myapi']['node'][$payment_nid])) {
    file_usage_add($file, 'myapi', 'node', $payment_nid);
  }

  return $file;
}

/**
 * Enqueues the receipt mail to the payer (SPEC 140).
 *
 * Only the payer gets it: the PDF carries their document number, phone and
 * address. The payer is the one STORED on the row (payer_uid) when the receipt
 * was issued, never resolved again here: the occupants of the unit may have
 * changed since, and the PDF must not reach someone else's account.
 *
 * The address is the snapshot's e-mail, or the payer account's when the
 * snapshot has none; the language is the payer account's. A row without
 * payer_uid (created before SPEC 140) uses the snapshot's e-mail only, in
 * Spanish. myapi_mail_queue_enqueue() skips an empty or invalid address with a
 * warning, and the receipt stays 'generated' anyway.
 *
 * SPEC 150: the row records this send. It is written 'queued' with the address
 * BEFORE the item is created, so the outcome the mail queue reports later
 * (myapi_payment_receipt_mail_result()) is never overwritten by it; with an
 * empty or invalid address it is written 'skipped'. If the item then cannot be
 * created, the row moves to 'failed': nothing is going to send that mail. And
 * if the mail queue itself refuses the address, the row is corrected to
 * 'skipped'.
 *
 * @param object $receipt
 *   The receipt row, already 'generated' with its pdf_fid.
 * @param string|null $to
 *   Optional. The address of an operator's resend (SPEC 150), used instead of
 *   the payer's. It changes where this one mail goes and nothing else: the
 *   text, the PDF and the language are still the payer's.
 *
 * @return bool
 *   TRUE when the mail was enqueued.
 *
 * @throws RuntimeException
 *   When the payment no longer exists.
 */
function myapi_payment_receipt_issue_enqueue_mail($receipt, $to = NULL) {
  module_load_include('inc', 'myapi', 'includes/myapi.mail_queue');
  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');

  $payment = node_load((int) $receipt->payment_nid);
  if (!$payment) {
    throw new RuntimeException('Payment ' . (int) $receipt->payment_nid . ' does not exist.');
  }

  $payer_uid = isset($receipt->payer_uid) ? (int) $receipt->payer_uid : 0;
  $account = $payer_uid > 0 ? user_load($payer_uid) : FALSE;

  $snapshot = json_decode((string) $receipt->billing_snapshot, TRUE);
  $snapshot = is_array($snapshot) ? $snapshot : [];

  if ($to === NULL) {
    $to = !empty($snapshot['email']) ? (string) $snapshot['email'] : '';
    if ($to === '' && $account && !empty($account->mail)) {
      $to = (string) $account->mail;
    }
  }
  $to = trim((string) $to);

  $params = myapi_payment_receipt_issue_mail_params($receipt, $payment, $snapshot, myapi_payment_receipt_issue_mail_lang($account));

  $receipt_id = (int) $receipt->id;
  $status = valid_email_address($to) ? MYAPI_PAYMENT_RECEIPT_MAIL_QUEUED : MYAPI_PAYMENT_RECEIPT_MAIL_SKIPPED;
  myapi_payment_receipt_issue_mail_status_write($receipt_id, $to, $status);

  try {
    $queued = myapi_mail_queue_enqueue(MYAPI_PAYMENT_RECEIPT_MAIL_KEY, $to, $params, MYAPI_PAYMENT_RECEIPT_MAIL_RESULT_CALLBACK);
  }
  catch (Throwable $e) {
    myapi_payment_receipt_issue_mail_status_write($receipt_id, $to, MYAPI_PAYMENT_RECEIPT_MAIL_FAILED);
    throw $e;
  }

  // The queue has the last word on whether there is an item. If it refused
  // one this function took for valid, the row must not stay 'queued' with
  // nothing behind it.
  if (!$queued && $status === MYAPI_PAYMENT_RECEIPT_MAIL_QUEUED) {
    myapi_payment_receipt_issue_mail_status_write($receipt_id, $to, MYAPI_PAYMENT_RECEIPT_MAIL_SKIPPED);
  }

  return (bool) $queued;
}

/**
 * Stores the last send of the receipt mail on the row (SPEC 150).
 *
 * Never throws. These three columns are a record of the send, not a condition
 * of it: a row that cannot be written (the columns are missing until
 * `drush updb` runs myapi_update_7057()) must not keep the mail from going
 * out. The failure is logged.
 *
 * @param int $receipt_id
 *   The receipt id.
 * @param string $to
 *   The address the mail goes to, or was meant to. Empty is stored as NULL.
 * @param string $status
 *   One of the MYAPI_PAYMENT_RECEIPT_MAIL_* states.
 *
 * @return bool
 *   TRUE when the row was written.
 */
function myapi_payment_receipt_issue_mail_status_write($receipt_id, $to, $status) {
  $to = trim((string) $to);

  try {
    db_update('myapi_payment_receipts')
      ->fields([
        // Only an address that was not valid can be longer than the column.
        'mail_to'     => $to !== '' ? drupal_substr($to, 0, 254) : NULL,
        'mail_status' => $status,
        'mail_time'   => REQUEST_TIME,
      ])
      ->condition('id', (int) $receipt_id)
      ->execute();

    return TRUE;
  }
  catch (Throwable $e) {
    watchdog('myapi', 'Payment receipt @id: the mail status "@status" could not be stored: @message', [
      '@id'      => (int) $receipt_id,
      '@status'  => $status,
      '@message' => $e->getMessage(),
    ], WATCHDOG_ERROR);

    return FALSE;
  }
}

/**
 * Receives the outcome of a receipt mail from the mail queue (SPEC 150).
 *
 * The result callback of every receipt mail item; see
 * myapi_mail_queue_report_result(). The receipt is the one named in the item's
 * params, and the address stored is the item's own: with two sends close
 * together the row describes the one that finished last, address included.
 *
 * The row is written whatever its status: a mail cancelled because the
 * receipt was voided (SPEC 145) is recorded on that voided version.
 *
 * An item without a receipt id, or an outcome that is not one of the three the
 * queue reports, writes nothing.
 *
 * @param array $item
 *   The mail queue item: 'to' and 'params' with 'receipt_id'.
 * @param string $result
 *   'sent', 'failed' or 'cancelled' (MYAPI_MAIL_RESULT_*).
 */
function myapi_payment_receipt_mail_result(array $item, $result) {
  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');

  $statuses = [
    MYAPI_PAYMENT_RECEIPT_MAIL_SENT,
    MYAPI_PAYMENT_RECEIPT_MAIL_FAILED,
    MYAPI_PAYMENT_RECEIPT_MAIL_CANCELLED,
  ];
  if (!in_array($result, $statuses, TRUE)) {
    return;
  }

  $receipt_id = isset($item['params']['receipt_id']) ? (int) $item['params']['receipt_id'] : 0;
  if ($receipt_id <= 0) {
    return;
  }

  myapi_payment_receipt_issue_mail_status_write($receipt_id, isset($item['to']) ? $item['to'] : '', $result);
}

/**
 * Whether the operator may resend the mail of a receipt (SPEC 150).
 *
 * The three conditions at once: the row is the highest version of its payment,
 * its status is 'generated', and the file of its PDF exists and can be read
 * (myapi_payment_receipt_pdf_path()). They are the
 * conditions under which the formatter would attach the PDF: a voided or
 * superseded receipt is never mailed (SPEC 145), and without the file there is
 * nothing to attach.
 *
 * @param object|false $receipt
 *   The receipt row.
 *
 * @return bool
 */
function myapi_payment_receipt_resend_allowed($receipt) {
  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');

  if (!$receipt || (string) $receipt->status !== MYAPI_PAYMENT_RECEIPT_STATUS_GENERATED || empty($receipt->pdf_fid)) {
    return FALSE;
  }

  // The same check the mail formatter makes before attaching the PDF: a
  // button must not promise a mail the formatter is going to refuse.
  if (myapi_payment_receipt_pdf_path($receipt->pdf_fid) === NULL) {
    return FALSE;
  }

  $current = myapi_payment_receipt_current((int) $receipt->payment_nid);

  return $current && (int) $current->id === (int) $receipt->id;
}

/**
 * The address the resend form starts with (SPEC 150): the one of the last
 * send, or the snapshot's e-mail on a row that has no send recorded.
 *
 * @param object $receipt
 *   The receipt row.
 *
 * @return string
 *   Empty when the row has neither.
 */
function myapi_payment_receipt_resend_default_to($receipt) {
  if (isset($receipt->mail_to) && trim((string) $receipt->mail_to) !== '') {
    return trim((string) $receipt->mail_to);
  }

  $snapshot = json_decode((string) $receipt->billing_snapshot, TRUE);

  return is_array($snapshot) && isset($snapshot['email']) && is_string($snapshot['email']) ? trim($snapshot['email']) : '';
}

/**
 * The operator's resend: enqueues the receipt mail again (SPEC 150).
 *
 * The same mail as the first one (myapi_payment_receipt_issue_enqueue_mail()):
 * same text, same PDF, the payer's language, through the mail queue and its
 * three attempts. Only the address is the operator's. The row is left with
 * that address and 'queued'; billing_snapshot and the PDF are not touched, and
 * the push is not sent again.
 *
 * Nothing is enqueued for an address that is not valid, nor for a receipt that
 * fails myapi_payment_receipt_resend_allowed().
 *
 * Every resend that is enqueued, and every one that fails to be, leaves one
 * watchdog entry with the operator's uid, the receipt id and the address.
 *
 * Never throws.
 *
 * @param int $receipt_id
 *   The receipt id.
 * @param string $to
 *   The address to send to.
 *
 * @return bool
 *   TRUE when the mail was enqueued.
 */
function myapi_payment_receipt_resend_mail($receipt_id, $to) {
  $receipt_id = (int) $receipt_id;
  $to = is_string($to) ? trim($to) : '';
  $uid = isset($GLOBALS['user']->uid) ? (int) $GLOBALS['user']->uid : 0;

  try {
    module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');

    if (!valid_email_address($to)) {
      return FALSE;
    }

    $receipt = $receipt_id > 0 ? myapi_payment_receipt_load($receipt_id) : FALSE;
    if (!myapi_payment_receipt_resend_allowed($receipt)) {
      return FALSE;
    }

    $queued = myapi_payment_receipt_issue_enqueue_mail($receipt, $to);
    $error = NULL;
  }
  catch (Throwable $e) {
    $queued = FALSE;
    $error = myapi_payment_receipt_issue_error_text($e);
  }

  try {
    if ($queued) {
      watchdog('myapi', 'Payment receipt @id: mail resent by user @uid to @to.', [
        '@id'  => $receipt_id,
        '@uid' => $uid,
        '@to'  => $to,
      ], WATCHDOG_INFO);
    }
    else {
      watchdog('myapi', 'Payment receipt @id: the resend by user @uid to @to could not be enqueued@detail', [
        '@id'     => $receipt_id,
        '@uid'    => $uid,
        '@to'     => $to,
        '@detail' => $error !== NULL ? ': ' . $error : '.',
      ], WATCHDOG_ERROR);
    }
  }
  catch (Throwable $log_error) {
    // The result is what the operator needs; a log that fails must not hide it.
  }

  return (bool) $queued;
}

/**
 * Language of the receipt mail: 'en' when the payer's account says so, 'es'
 * otherwise, including an empty language (the site default).
 *
 * Delegates to myapi_user_language() (SPEC 141), the one rule every reader of
 * users.language shares. The include is loaded here because the mail is
 * enqueued from the queue worker, not only from myapi_payment_receipt_issue().
 *
 * @param object|false $account
 *   The payer account.
 *
 * @return string
 *   'es' or 'en'.
 */
function myapi_payment_receipt_issue_mail_lang($account) {
  module_load_include('inc', 'myapi', 'includes/myapi.user');
  return myapi_user_language($account);
}

/**
 * Builds the params of the receipt mail, resolved and escaped now.
 *
 * The mail queue drains on cron: everything the formatter prints is frozen
 * here, as with every other mail of the module. The PDF itself is NOT in the
 * params, only its fid: the formatter reads the stored file at send time, so
 * the queue table never holds serialized blobs.
 *
 * @param object $receipt
 *   The receipt row.
 * @param object $payment
 *   The 'pagos' node.
 * @param array $snapshot
 *   The decoded billing snapshot.
 * @param string $lang
 *   'es' or 'en'.
 *
 * @return array
 */
function myapi_payment_receipt_issue_mail_params($receipt, $payment, array $snapshot, $lang) {
  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt_pdf');
  module_load_include('inc', 'myapi', 'includes/myapi.payment_workflow');

  $number = myapi_payment_receipt_number_label($receipt->number);
  $condominium = node_load((int) $receipt->condominium_nid);
  $payer_name = trim((isset($snapshot['first_name']) ? $snapshot['first_name'] : '') . ' ' . (isset($snapshot['last_name']) ? $snapshot['last_name'] : ''));

  return [
    'lang'        => $lang,
    // SPEC 150. Not printed: it tells the result callback which row to update.
    'receipt_id'  => (int) $receipt->id,
    'receipt_fid' => (int) $receipt->pdf_fid,
    'filename'    => ($lang === 'en' ? 'receipt-' : 'comprobante-') . $number . '.pdf',
    'number'      => $number,
    'code'        => myapi_payment_receipt_issue_code($receipt),
    'reference'   => check_plain((string) myapi_payment_field_value($payment, 'field_referencia')),
    'amount'      => myapi_payment_receipt_pdf_amount(myapi_payment_field_value($payment, 'field_valor')),
    'date'        => myapi_payment_receipt_pdf_date_numeric(myapi_payment_receipt_pdf_date(myapi_payment_field_value($payment, 'field_fecha_de_pago'))),
    'condominium' => $condominium && isset($condominium->title) ? check_plain((string) $condominium->title) : '',
    'payer_name'  => check_plain($payer_name),
  ];
}

/**
 * The code shown to people: {condominium_nid}-{number}, the same value the
 * PDF prints under its barcode. Never the security code, which is the QR's
 * secret and would be visible on a lock screen.
 *
 * @param object $receipt
 *   The receipt row.
 *
 * @return string
 */
function myapi_payment_receipt_issue_code($receipt) {
  return (int) $receipt->condominium_nid . '-' . (int) $receipt->number;
}

/**
 * Creates the "receipt generated" notification: inbox rows and push (SPEC 140).
 *
 * Goes to the payer only: nobody else can open the receipt in the app
 * (SPEC 143). The payer is the one STORED on the row, like the mail's; a row
 * without payer_uid (created before SPEC 140) resolves it now. The inbox stores the Spanish text; the push carries both languages and OneSignal
 * picks by the language of the OneSignal user (one per user in SDK v5, shared
 * by all their devices). The code is {condominium_nid}-{number}, never the security
 * code.
 *
 * @param object $receipt
 *   The receipt row, already 'generated'.
 *
 * @return int
 *   Number of recipients notified.
 *
 * @throws RuntimeException
 *   When the payment no longer exists.
 */
function myapi_payment_receipt_issue_notify($receipt) {
  module_load_include('inc', 'myapi', 'includes/myapi.notification');
  module_load_include('inc', 'myapi', 'includes/myapi.payment_workflow');

  $payment = node_load((int) $receipt->payment_nid);
  if (!$payment) {
    throw new RuntimeException('Payment ' . (int) $receipt->payment_nid . ' does not exist.');
  }

  $unit_nid = myapi_payment_receipt_issue_unit_nid($payment);
  $texts = myapi_payment_receipt_issue_push_texts($receipt, $payment);
  $payer_uid = !empty($receipt->payer_uid)
    ? (int) $receipt->payer_uid
    : myapi_payment_receipt_issue_payer_uid($payment, $unit_nid);

  return myapi_notification_create([
    'source_type'      => MYAPI_NOTIFICATION_SOURCE_PAYMENT,
    'source_nid'       => (int) $payment->nid,
    'type'             => MYAPI_NOTIFICATION_TYPE_PAYMENT_RECEIPT_GENERATED,
    'title'            => $texts['title']['es'],
    'body'             => $texts['body']['es'],
    'title_i18n'       => $texts['title'],
    'body_i18n'        => $texts['body'],
    'deep_link_target' => MYAPI_NOTIFICATION_DEEP_LINK_PAYMENT,
    'deep_link_id'     => (int) $payment->nid,
    'condominium_id'   => (int) $receipt->condominium_nid,
    'unit_id'          => $unit_nid,
    'uids'             => [$payer_uid],
  ]);
}

/**
 * The push title and body in both languages.
 *
 * Plain text, unescaped: the inbox and the push are not HTML, and the app
 * renders them as text, like the "payment approved" notification.
 *
 * @param object $receipt
 *   The receipt row.
 * @param object $payment
 *   The 'pagos' node.
 *
 * @return array
 *   ['title' => ['es' => ..., 'en' => ...], 'body' => ['es' => ..., 'en' => ...]].
 */
function myapi_payment_receipt_issue_push_texts($receipt, $payment) {
  $reference = myapi_payment_field_value($payment, 'field_referencia');
  $replacements = [
    '@number' => myapi_payment_receipt_number_label($receipt->number),
    '@ref'    => $reference !== NULL ? (string) $reference : '',
    '@code'   => myapi_payment_receipt_issue_code($receipt),
  ];

  return [
    'title' => myapi_t_all('payment_receipt_push_title', $replacements),
    'body'  => myapi_t_all('payment_receipt_push_body', $replacements),
  ];
}
