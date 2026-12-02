<?php

/**
 * @file
 * Payment receipt download resource for the myapi module (SPEC 143).
 *
 * GET /api/v1/payments/%/receipt serves the PDF of a payment's current receipt
 * to its payer. The receipt is the internal proof of a verified payment that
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
 *  3. 404 receipt_not_found when the payment has no receipt, the user is not
 *     its payer, or it is voided. Same rule as the 'receipt: null' of the
 *     detail, so the response never reveals a receipt in somebody else's name.
 *  4. 409 receipt_not_ready while the receipt is 'pending' or 'failed'.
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
  if ($receipt->status !== MYAPI_PAYMENT_RECEIPT_STATUS_GENERATED) {
    myapi_error('receipt_not_ready', 409);
  }

  // Serving the PDF arrives with step 4 of SPEC 143. Until then a 'generated'
  // receipt is not ready either.
  myapi_error('receipt_not_ready', 409);
}
