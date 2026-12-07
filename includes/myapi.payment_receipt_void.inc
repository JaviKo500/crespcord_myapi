<?php

/**
 * @file
 * Voiding of the payment receipt when a payment is cancelled (SPEC 145).
 *
 * A payment that moves to "Anulado" must not keep a receipt that looks valid.
 * myapi_payment_receipt_void($node), called from hook_node_update(), marks the
 * current receipt 'voided', clears its pdf_fid and enqueues it: the queue
 * worker (includes/myapi.payment_receipt_issue.inc) then renders the PDF again,
 * with the "ANULADO" watermark, over the original file.
 *
 * Re-issuing a receipt after the payment goes back to "Completado" is NOT
 * here: it is an emission with another version, and it lives with the
 * emission.
 *
 * A receipt is secondary to the payment: nothing here may ever block or roll
 * back a cancellation. Every failure is logged to the watchdog and swallowed.
 */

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
    module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt_access');

    $payment_nid = isset($node->nid) ? (int) $node->nid : 0;
    if ($payment_nid <= 0) {
      return FALSE;
    }

    $receipt = myapi_payment_receipt_current($payment_nid);
    if (!$receipt) {
      return FALSE;
    }

    $voidable = [
      MYAPI_PAYMENT_RECEIPT_STATUS_PENDING,
      MYAPI_PAYMENT_RECEIPT_STATUS_FAILED,
      MYAPI_PAYMENT_RECEIPT_STATUS_GENERATED,
    ];
    if (!in_array((string) $receipt->status, $voidable, TRUE)) {
      return FALSE;
    }

    $receipt_id = (int) $receipt->id;

    $updated = db_update('myapi_payment_receipts')
      ->fields([
        'status'  => MYAPI_PAYMENT_RECEIPT_STATUS_VOIDED,
        'pdf_fid' => NULL,
      ])
      ->condition('id', $receipt_id)
      ->condition('status', $voidable, 'IN')
      ->execute();
    if (!$updated) {
      return FALSE;
    }

    DrupalQueue::get(MYAPI_PAYMENT_RECEIPT_QUEUE)->createItem([
      'receipt_id' => $receipt_id,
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
