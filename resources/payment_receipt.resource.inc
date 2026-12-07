<?php

/**
 * @file
 * Payment receipt download resource for the myapi module (SPEC 143).
 *
 * GET /api/v1/payments/%/receipt serves the PDF of a payment's current receipt
 * to its payer; for a voided receipt, the PDF with the "ANULADO" watermark
 * (SPEC 145). The receipt is the internal proof of a verified payment that
 * SPEC 140 issues and stores in private://payment_receipts/; this endpoint is
 * the app's only way back to it. The back office reaches the same files
 * through system/files/, decided by myapi_file_download().
 *
 * Errors go out in the envelope; the PDF does not.
 */

module_load_include('inc', 'myapi', 'includes/myapi.request');
module_load_include('inc', 'myapi', 'includes/myapi.response');
module_load_include('inc', 'myapi', 'includes/myapi.i18n');
module_load_include('inc', 'myapi', 'includes/myapi.token');
module_load_include('inc', 'myapi', 'includes/myapi.auth');
module_load_include('inc', 'myapi', 'includes/myapi.flood');
module_load_include('inc', 'myapi', 'includes/myapi.unit_access');
module_load_include('inc', 'myapi', 'includes/myapi.payment_workflow');
module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');
module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt_access');

/**
 * Dispatcher for /api/v1/payments/%/receipt.
 *
 * Only GET is supported; any other method is a 405.
 *
 * @param mixed $payment_id
 *   The 'pagos' nid from the route.
 */
function myapi_payment_receipt_dispatch($payment_id) {
  $method = myapi_request_method();
  if ($method === 'GET') {
    myapi_payment_receipt_download($payment_id);
  }
  else {
    myapi_error('method_not_allowed', 405);
  }
}

/**
 * Handles GET /api/v1/payments/%/receipt.
 *
 * The checks, in the order of the spec's error table:
 *
 *  1. 401 without a valid access token.
 *  2. 404 payment_not_found / 403 unit_access_denied: exactly the checks of
 *     the payment detail (myapi_payment_load_visible()).
 *  3. 404 receipt_not_found when the payment has no receipt or the user is not
 *     its payer. Same rule as the 'receipt: null' of the detail, so the
 *     response never reveals a receipt in somebody else's name.
 *  4. 409 receipt_not_ready while the receipt is 'pending' or 'failed', or
 *     'voided' with no pdf_fid: the watermarked PDF is still in the queue.
 *  5. 409 receipt_not_ready, plus a watchdog entry, for a 'generated' receipt
 *     with no pdf_fid, or a 'generated' or 'voided' one with no file_managed
 *     row or no file on disk.
 *
 * Then the PDF itself, outside the envelope.
 *
 * @param mixed $payment_id
 *   The 'pagos' nid from the route.
 */
function myapi_payment_receipt_download($payment_id) {
  // 1. Authentication: valid Bearer access token, or 401.
  $row = myapi_auth_require_access_token();
  $uid = $row->uid;

  // 2. The payment, as the detail sees it: 404 or 403.
  $node = myapi_payment_load_visible($payment_id, $uid);

  // 3. The current receipt of this payer, or 404.
  $receipt = myapi_payment_receipt_for_payer($node->nid, $uid);
  if (!$receipt) {
    myapi_error('receipt_not_found', 404);
  }

  // 4. A receipt whose PDF has not been produced yet, or 409.
  // A voided receipt is ready once its watermarked PDF is stored; any other
  // receipt, once it is 'generated'.
  $voided = $receipt->status === MYAPI_PAYMENT_RECEIPT_STATUS_VOIDED;
  if ($voided) {
    $ready = $receipt->pdf_fid !== NULL;
  }
  else {
    $ready = $receipt->status === MYAPI_PAYMENT_RECEIPT_STATUS_GENERATED;
  }
  if (!$ready) {
    myapi_error('receipt_not_ready', 409);
  }

  // 5. A 'generated' or 'voided' receipt whose PDF cannot be read is, for the
  // app, the same as one that is not ready: 409, not 500. The operator learns
  // about it from the watchdog, because such a row without its file is data
  // that went wrong after the worker stored it. Logged once per receipt per
  // window (myapi_flood_receipt_unreadable_*), so retries cannot flood the
  // log; the answer is the 409 every time.
  $file = $receipt->pdf_fid !== NULL ? file_load((int) $receipt->pdf_fid) : FALSE;
  if (!is_object($file) || !file_exists($file->uri)) {
    $identifier = (string) (int) $receipt->id;
    if (myapi_flood_is_allowed('myapi_receipt_unreadable', $identifier, 'myapi_flood_receipt_unreadable_limit', 'myapi_flood_receipt_unreadable_window')) {
      if ($receipt->pdf_fid === NULL) {
        $problem = 'has no pdf_fid';
      }
      elseif (!is_object($file)) {
        $problem = 'points at a missing file_managed row';
      }
      else {
        $problem = 'points at a file that is not on disk';
      }
      watchdog('myapi', 'Payment receipt @id (payment @nid) is @status but @problem.', [
        '@id'      => (int) $receipt->id,
        '@nid'     => (int) $node->nid,
        '@status'  => $voided ? 'voided' : 'generated',
        '@problem' => $problem,
      ], WATCHDOG_ERROR);
      myapi_flood_register('myapi_receipt_unreadable', $identifier, 'myapi_flood_receipt_unreadable_window');
    }
    myapi_error('receipt_not_ready', 409);
  }

  // 6. The bytes. file_transfer() sends the headers, streams the file and ends
  // the request; nothing after this line runs. The header block is
  // myapi_file_download_headers()'s, which serves application/pdf inline with
  // the stored name (receipt-{number}-v{version}.pdf); a voided receipt's file
  // is the watermarked PDF that replaced the original at the same URI.
  // 'private, no-store' is this endpoint's decision, as in the other file
  // endpoints.
  module_load_include('inc', 'myapi', 'includes/myapi.file_download');

  file_transfer($file->uri, myapi_file_download_headers($file, [
    'Cache-Control' => 'private, no-store',
  ]));
}
