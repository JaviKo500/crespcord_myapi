<?php

/**
 * @file
 * Voiding of the payment receipt when a payment is cancelled (SPEC 145) or
 * deleted.
 *
 * A payment that moves to "Anulado" must not keep a receipt that looks valid.
 * myapi_payment_receipt_void($node), called from hook_node_update(), marks the
 * current receipt 'voided', clears its pdf_fid and enqueues it: the queue
 * worker (includes/myapi.payment_receipt_issue.inc) then renders the PDF again,
 * with the "ANULADO" watermark, over the original file.
 *
 * A deleted payment voids its receipt too, but its PDF cannot wait for the
 * queue: see myapi_payment_receipt_void_deleted().
 *
 * Re-issuing a receipt after the payment goes back to "Completado" is NOT
 * here: it is an emission with another version, and it lives with the
 * emission.
 *
 * A receipt is secondary to the payment: nothing here may ever block or roll
 * back a cancellation or a deletion. Every failure is logged to the watchdog and swallowed.
 */

/**
 * Value of void_reason when the payment was deleted.
 *
 * It is the only reason stored: a voided receipt without one belongs to a
 * payment that was cancelled.
 */
define('MYAPI_PAYMENT_RECEIPT_VOID_REASON_PAYMENT_DELETED', 'payment_deleted');

/**
 * Voids the current receipt of a payment that just moved to "Anulado".
 *
 * Runs inside the transaction of node_save(). By the status of the current
 * receipt (the row with the highest version):
 *  - no row: nothing. A payment cancelled while "Pendiente de verificar"
 *    (PUT /api/v1/payments/%/cancel) never had a receipt.
 *  - 'pending', 'failed' or 'generated': status = 'voided', pdf_fid = NULL,
 *    and ['receipt_id' => id, 'attempts' => 0] is enqueued.
 *  - 'voided' or 'superseded': nothing.
 *
 * The number is not given back to the counter. A NULL pdf_fid means "the
 * voided PDF does not exist yet": until the worker stores it nobody downloads
 * the original, neither the app nor the back office. The original file is not
 * deleted; the worker overwrites it at the same URI.
 *
 * Never throws.
 *
 * @param object $node
 *   The saved 'pagos' node (it has a nid).
 *
 * @return bool
 *   TRUE when a receipt was voided, FALSE when there was nothing to void or
 *   the voiding failed.
 */
function myapi_payment_receipt_void($node) {
  try {
    module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');

    $receipt = myapi_payment_receipt_current(isset($node->nid) ? (int) $node->nid : 0);
    if (!$receipt || !myapi_payment_receipt_void_mark($receipt)) {
      return FALSE;
    }

    DrupalQueue::get(MYAPI_PAYMENT_RECEIPT_QUEUE)->createItem([
      'receipt_id' => (int) $receipt->id,
      'attempts'   => 0,
    ]);

    return TRUE;
  }
  catch (Throwable $e) {
    watchdog('myapi', 'Payment receipt not voided for payment @nid: @message', [
      '@nid'     => isset($node->nid) ? (int) $node->nid : 0,
      '@message' => $e->getMessage(),
    ], WATCHDOG_ERROR);

    return FALSE;
  }
}

/**
 * Moves a 'pending', 'failed' or 'generated' row to 'voided', without PDF.
 *
 * @param object $receipt
 *   The receipt row.
 *
 * @return bool
 *   FALSE when the row was in another status and nothing was written.
 */
function myapi_payment_receipt_void_mark($receipt) {
  $voidable = [
    MYAPI_PAYMENT_RECEIPT_STATUS_PENDING,
    MYAPI_PAYMENT_RECEIPT_STATUS_FAILED,
    MYAPI_PAYMENT_RECEIPT_STATUS_GENERATED,
  ];
  if (!in_array((string) $receipt->status, $voidable, TRUE)) {
    return FALSE;
  }

  return (bool) db_update('myapi_payment_receipts')
    ->fields([
      'status'  => MYAPI_PAYMENT_RECEIPT_STATUS_VOIDED,
      'pdf_fid' => NULL,
    ])
    ->condition('id', (int) $receipt->id)
    ->condition('status', $voidable, 'IN')
    ->execute();
}

/**
 * Voids the current receipt of a payment that is being deleted.
 *
 * Called from hook_node_delete(), which Drupal 7 runs BEFORE removing the
 * node. That is the last moment its amount, date and reference can be read, so
 * the watermarked PDF is rendered here, in the same request, and not by the
 * queue worker: on the next cron there would be no payment to draw.
 *
 * A receipt voided earlier whose PDF was still waiting for the queue gets it
 * here too, for the same reason; it keeps its lack of void_reason, because it
 * was the cancellation that voided it.
 *
 * When the PDF cannot be rendered the receipt stays voided without one:
 * nobody can download the original, and the reason is on last_error.
 *
 * Never throws: the payment is deleted anyway.
 *
 * @param object $node
 *   The 'pagos' node being deleted.
 *
 * @return bool
 *   TRUE when a receipt was voided by this call.
 */
function myapi_payment_receipt_void_deleted($node) {
  $voided = FALSE;

  try {
    module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');
    module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt_issue');

    $receipt = myapi_payment_receipt_current(isset($node->nid) ? (int) $node->nid : 0);
    if (!$receipt) {
      return FALSE;
    }

    $voided = myapi_payment_receipt_void_mark($receipt);
    if ($voided) {
      myapi_payment_receipt_void_reason_write((int) $receipt->id, MYAPI_PAYMENT_RECEIPT_VOID_REASON_PAYMENT_DELETED);
    }

    myapi_payment_receipt_void_render_now((int) $receipt->id);
  }
  catch (Throwable $e) {
    watchdog('myapi', 'Payment receipt not voided for deleted payment @nid: @message', [
      '@nid'     => isset($node->nid) ? (int) $node->nid : 0,
      '@message' => $e->getMessage(),
    ], WATCHDOG_ERROR);
  }

  return $voided;
}

/**
 * Stores why a receipt was voided.
 *
 * Apart from the UPDATE that voids it, and with its own catch: before
 * `drush updb` creates the column this write fails, and that must cost the
 * reason only, never leave the receipt of a deleted payment valid.
 *
 * @param int $receipt_id
 *   The receipt id.
 * @param string $reason
 *   A MYAPI_PAYMENT_RECEIPT_VOID_REASON_* constant.
 */
function myapi_payment_receipt_void_reason_write($receipt_id, $reason) {
  try {
    db_update('myapi_payment_receipts')
      ->fields(['void_reason' => $reason])
      ->condition('id', (int) $receipt_id)
      ->execute();
  }
  catch (Throwable $e) {
    watchdog('myapi', 'Payment receipt @id: the void reason could not be stored: @message', [
      '@id'      => (int) $receipt_id,
      '@message' => $e->getMessage(),
    ], WATCHDOG_ERROR);
  }
}

/**
 * Renders the watermarked PDF of a voided receipt in the current request.
 *
 * Under the receipt's lock, like the worker and the operator's retry. If one
 * of them holds it nothing is rendered: the row has no pdf_fid, so whatever
 * file they finish writing cannot be downloaded.
 *
 * Never throws.
 *
 * @param int $receipt_id
 *   The receipt id.
 */
function myapi_payment_receipt_void_render_now($receipt_id) {
  $lock = myapi_payment_receipt_issue_lock_name($receipt_id);
  $locked = FALSE;

  try {
    $locked = (bool) lock_acquire($lock, MYAPI_PAYMENT_RECEIPT_LOCK_TIMEOUT);
    if (!$locked) {
      watchdog('myapi', 'Payment receipt @id voided without its PDF: another process was generating it.', ['@id' => $receipt_id], WATCHDOG_WARNING);
      return;
    }

    $receipt = myapi_payment_receipt_load($receipt_id);
    if ($receipt
      && (string) $receipt->status === MYAPI_PAYMENT_RECEIPT_STATUS_VOIDED
      && myapi_payment_receipt_issue_needs_pdf($receipt)) {
      myapi_payment_receipt_issue_generate($receipt);
    }
  }
  catch (Throwable $e) {
    myapi_payment_receipt_issue_record_failure($receipt_id, $e);
    watchdog('myapi', 'Payment receipt @id voided without its PDF: @message', [
      '@id'      => $receipt_id,
      '@message' => $e->getMessage(),
    ], WATCHDOG_ERROR);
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
}
