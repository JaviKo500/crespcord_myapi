<?php

/**
 * @file
 * Reading and authorising payment receipts (SPEC 143).
 *
 * myapi.payment_receipt.inc models a receipt and myapi.payment_receipt_issue.inc
 * emits it. This file answers the two questions that come after: which receipt
 * of a payment a user may see, and who may read its PDF. The current receipt
 * itself (myapi_payment_receipt_current()) is part of the model, because the
 * emission, the voiding and the billing form decide by it too. It is a separate
 * include because reading and authorising is a different responsibility from
 * modelling and emitting, and because the file download hook loads it for every
 * private file of the site.
 */

/**
 * The current receipt of a payment, if this user may see it from the app.
 *
 * The rule the 'receipt' object and GET /api/v1/payments/%/receipt share, so
 * that a NULL in the detail and a 404 receipt_not_found in the download always
 * mean the same thing:
 *
 *  - no row: FALSE;
 *  - the user is not the payer_uid of the current row, or the row has no
 *    payer_uid at all: FALSE;
 *  - the current row is 'superseded' (only possible with inconsistent data):
 *    FALSE.
 *
 * What is left is a 'pending', 'failed', 'generated' or 'voided' row of this
 * payer. The payer keeps seeing a voided receipt (SPEC 145): its PDF carries
 * the "ANULADO" watermark.
 *
 * @param int $payment_nid
 *   The payment (pagos) node id.
 * @param int $uid
 *   The authenticated user.
 *
 * @return object|false
 *   The {myapi_payment_receipts} row, or FALSE.
 */
function myapi_payment_receipt_for_payer($payment_nid, $uid) {
  // The status constants and the number label.
  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');

  $receipt = myapi_payment_receipt_current($payment_nid);

  return myapi_payment_receipt_visible_to_payer($receipt, $uid) ? $receipt : FALSE;
}

/**
 * Whether a current receipt row is one this user may see from the app.
 *
 * The row-level half of myapi_payment_receipt_for_payer(), apart so that the
 * payments listing applies the very same rule to rows it read in one query.
 *
 * @param object|false $receipt
 *   The CURRENT {myapi_payment_receipts} row of a payment, or FALSE.
 * @param int $uid
 *   The authenticated user.
 *
 * @return bool
 */
function myapi_payment_receipt_visible_to_payer($receipt, $uid) {
  if (!$receipt || $receipt->payer_uid === NULL || (int) $receipt->payer_uid !== (int) $uid) {
    return FALSE;
  }

  $visible = [
    MYAPI_PAYMENT_RECEIPT_STATUS_PENDING,
    MYAPI_PAYMENT_RECEIPT_STATUS_FAILED,
    MYAPI_PAYMENT_RECEIPT_STATUS_GENERATED,
    MYAPI_PAYMENT_RECEIPT_STATUS_VOIDED,
  ];

  return in_array($receipt->status, $visible, TRUE);
}

/**
 * The 'receipt' object of a payment, as one user sees it.
 *
 * NULL when the payment has no receipt, when the user is not the payer of the
 * current row (a row with no payer_uid has no payer and is NULL for everyone),
 * or when the current row is 'superseded', which can only come from
 * inconsistent data.
 *
 * The app sees three states:
 *  - 'available': a 'generated' row with a PDF;
 *  - 'voided': a 'voided' row (SPEC 145). download_url is the URL once the
 *    watermarked PDF exists, and NULL while pdf_fid is NULL;
 *  - 'pending': everything else that is still on its way ('pending', 'failed',
 *    or 'generated' with a NULL pdf_fid).
 * The disk is not checked here; the download does that.
 *
 * version, security_code, billing_snapshot, payer_uid and pdf_fid are never
 * exposed.
 *
 * @param int $payment_nid
 *   The payment (pagos) node id.
 * @param int $uid
 *   The authenticated user.
 *
 * @return array|null
 *   number, status, issued and download_url, or NULL.
 */
function myapi_payment_receipt_build_item($payment_nid, $uid) {
  $receipt = myapi_payment_receipt_for_payer($payment_nid, $uid);

  return $receipt ? myapi_payment_receipt_item($receipt) : NULL;
}

/**
 * The 'receipt' object of several payments, as one user sees them.
 *
 * myapi_payment_receipt_build_item() for a page of the payments listing: the
 * same rule and the same object, with one query for the whole page instead of
 * one per payment.
 *
 * @param array $payment_nids
 *   Payment (pagos) node ids.
 * @param int $uid
 *   The authenticated user.
 *
 * @return array
 *   payment_nid => the object of myapi_payment_receipt_build_item(), or NULL.
 *   Every nid asked for has a key.
 */
function myapi_payment_receipt_build_items(array $payment_nids, $uid) {
  // The status constants, the number label and the multiple read.
  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');

  $current = myapi_payment_receipt_current_multiple($payment_nids);

  $items = [];
  foreach ($payment_nids as $payment_nid) {
    $payment_nid = (int) $payment_nid;
    $receipt = isset($current[$payment_nid]) ? $current[$payment_nid] : FALSE;
    $items[$payment_nid] = myapi_payment_receipt_visible_to_payer($receipt, $uid)
      ? myapi_payment_receipt_item($receipt)
      : NULL;
  }

  return $items;
}

/**
 * Maps a receipt row the user may see into the 'receipt' object.
 *
 * @param object $receipt
 *   A {myapi_payment_receipts} row that passed
 *   myapi_payment_receipt_visible_to_payer().
 *
 * @return array
 *   number, status, issued and download_url.
 */
function myapi_payment_receipt_item($receipt) {
  $payment_nid = (int) $receipt->payment_nid;
  $has_pdf = $receipt->pdf_fid !== NULL;

  if ($receipt->status === MYAPI_PAYMENT_RECEIPT_STATUS_VOIDED) {
    $status = 'voided';
    $downloadable = $has_pdf;
  }
  else {
    $downloadable = $receipt->status === MYAPI_PAYMENT_RECEIPT_STATUS_GENERATED && $has_pdf;
    $status = $downloadable ? 'available' : 'pending';
  }

  return [
    'number'       => myapi_payment_receipt_number_label($receipt->number),
    'status'       => $status,
    'issued'       => format_date((int) $receipt->created, 'custom', 'Y-m-d\TH:i:s'),
    'download_url' => $downloadable
      ? url('api/v1/payments/' . $payment_nid . '/receipt', ['absolute' => TRUE])
      : NULL,
  ];
}

/**
 * Whether a back-office account may read the PDF of a receipt (SPEC 143).
 *
 * The roles are the ones that read claim files (SPEC 49 and 65), taken from
 * the same list, myapi_claims_admin_roles():
 *
 *  - uid 1, 'administrator' and 'backend': every receipt.
 *  - 'administrador edificio': the receipts whose condominium_nid is one of
 *    their assigned condominiums. The condominium comes from the row, which
 *    froze it at emission, not from the payment node.
 *  - Anybody else, the payer and the anonymous user included: no. The payer's
 *    way to the PDF is GET /api/v1/payments/%/receipt, with a token.
 *
 * Any version and any status qualify: the back office needs to see what was
 * issued, superseded and voided versions included. Whether the row has a PDF
 * at all is the caller's question: a voided row has none (pdf_fid NULL) until
 * its watermarked PDF is stored, so the original is not served meanwhile.
 *
 * @param object $receipt
 *   A {myapi_payment_receipts} row.
 * @param object $account
 *   The account to decide for.
 *
 * @return bool
 */
function myapi_payment_receipt_backoffice_access($receipt, $account) {
  if (!is_object($receipt)) {
    return FALSE;
  }

  module_load_include('inc', 'myapi', 'includes/myapi.building_admin');

  // The rule is the one claims and service requests use. The condominium is
  // the row's, never NULL (the column is NOT NULL), so a building admin is
  // always scoped and never falls into the 'ignore' of an unresolved one.
  return myapi_building_admin_backoffice_file_access($account, function () use ($receipt) {
    return (int) $receipt->condominium_nid;
  });
}

/**
 * The receipts' part of hook_file_download() (SPEC 143).
 *
 * The fourth owner myapi_file_download() asks, after claims, provider
 * galleries and service requests. Returns the three values the hook expects:
 *
 *  - NULL: the URI is not under private://payment_receipts/. Not ours, and
 *    decided without a single query.
 *  - -1: the URI is under that directory but no receipt row points at its
 *    file (for everyone, uid 1 included: without a row there is no
 *    condominium to decide with, and an orphan file is checked on the server,
 *    not over HTTP), or the account is not an authorised back-office one.
 *  - Headers: an authorised back-office account, from the same
 *    myapi_file_download_headers() the other owners use.
 *
 * @param mixed $uri
 *   The URI Drupal passed to the hook.
 * @param object $account
 *   The account to decide for; the current user in production.
 *
 * @return array|int|null
 *   Headers, -1 or NULL.
 */
function myapi_payment_receipt_file_download_headers($uri, $account) {
  // MYAPI_PAYMENT_RECEIPT_DIRECTORY is the one the emission writes under. The
  // model include is small and runs no query; the trailing slash keeps a
  // sibling such as private://payment_receiptsX/ out.
  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');

  if (!is_string($uri) || strpos($uri, MYAPI_PAYMENT_RECEIPT_DIRECTORY . '/') !== 0) {
    return NULL;
  }

  module_load_include('inc', 'myapi', 'includes/myapi.claims_files');
  module_load_include('inc', 'myapi', 'includes/myapi.building_admin');

  $fid = myapi_claims_file_fid_by_uri($uri);
  if ($fid === NULL) {
    return -1;
  }

  $receipt = db_select('myapi_payment_receipts', 'r')
    ->fields('r')
    ->condition('r.pdf_fid', $fid)
    ->orderBy('r.version', 'DESC')
    ->range(0, 1)
    ->execute()
    ->fetchObject();

  if (!$receipt || !myapi_payment_receipt_backoffice_access($receipt, $account)) {
    return -1;
  }

  $file = file_load($fid);
  if (!is_object($file)) {
    return -1;
  }

  module_load_include('inc', 'myapi', 'includes/myapi.file_download');

  return myapi_file_download_headers($file);
}
