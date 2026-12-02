<?php

/**
 * @file
 * Reading and authorising payment receipts (SPEC 143).
 *
 * myapi.payment_receipt.inc models a receipt and myapi.payment_receipt_issue.inc
 * emits it. This file answers the two questions that come after: which receipt
 * of a payment is the one to show, and who may read its PDF. It is a separate
 * include because reading and authorising is a different responsibility from
 * modelling and emitting, and because the file download hook loads it for every
 * private file of the site.
 */

/**
 * The current receipt of a payment: the row with the highest version.
 *
 * Today every payment has at most one row, version 1. The rule is defined now
 * so the app and the download keep pointing at the right row once regeneration
 * exists.
 *
 * @param int $payment_nid
 *   The payment (pagos) node id.
 *
 * @return object|false
 *   The {myapi_payment_receipts} row, or FALSE when the payment has none.
 */
function myapi_payment_receipt_current($payment_nid) {
  return db_select('myapi_payment_receipts', 'r')
    ->fields('r')
    ->condition('r.payment_nid', (int) $payment_nid)
    ->orderBy('r.version', 'DESC')
    ->range(0, 1)
    ->execute()
    ->fetchObject();
}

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
 *  - the current row is 'voided', or 'superseded' (only possible with
 *    inconsistent data, and treated as 'voided'): FALSE.
 *
 * What is left is a 'pending', 'failed' or 'generated' row of this payer.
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

  if (!$receipt || $receipt->payer_uid === NULL || (int) $receipt->payer_uid !== (int) $uid) {
    return FALSE;
  }

  $visible = [
    MYAPI_PAYMENT_RECEIPT_STATUS_PENDING,
    MYAPI_PAYMENT_RECEIPT_STATUS_FAILED,
    MYAPI_PAYMENT_RECEIPT_STATUS_GENERATED,
  ];

  return in_array($receipt->status, $visible, TRUE) ? $receipt : FALSE;
}

/**
 * The 'receipt' object of a payment, as one user sees it.
 *
 * NULL when the payment has no receipt, when the user is not the payer of the
 * current row (a row with no payer_uid has no payer and is NULL for everyone),
 * or when the current row is 'voided'. A 'superseded' current row can only
 * come from inconsistent data and is treated as 'voided'.
 *
 * The app sees two states: 'available' for a 'generated' row with a PDF, and
 * 'pending' for everything else that is still on its way ('pending', 'failed',
 * or 'generated' with a NULL pdf_fid). The disk is not checked here; the
 * download does that.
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
  $payment_nid = (int) $payment_nid;
  $receipt = myapi_payment_receipt_for_payer($payment_nid, $uid);

  if (!$receipt) {
    return NULL;
  }

  $available = $receipt->status === MYAPI_PAYMENT_RECEIPT_STATUS_GENERATED
    && $receipt->pdf_fid !== NULL;

  return [
    'number'       => myapi_payment_receipt_number_label($receipt->number),
    'status'       => $available ? 'available' : 'pending',
    'issued'       => format_date((int) $receipt->created, 'custom', 'Y-m-d\TH:i:s'),
    'download_url' => $available
      ? url('api/v1/payments/' . $payment_nid . '/receipt', ['absolute' => TRUE])
      : NULL,
  ];
}

/**
 * The directory every receipt PDF lives under (SPEC 140).
 *
 * The file download hook recognises the receipts by this prefix, before any
 * query, because it fires for every private file of the site.
 */
define('MYAPI_PAYMENT_RECEIPT_URI_PREFIX', 'private://payment_receipts/');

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
 * at all is the caller's question.
 *
 * @param object $receipt
 *   A {myapi_payment_receipts} row.
 * @param object $account
 *   The account to decide for.
 *
 * @return bool
 */
function myapi_payment_receipt_backoffice_access($receipt, $account) {
  if (!is_object($receipt) || !is_object($account)) {
    return FALSE;
  }

  if ((int) $account->uid === 1) {
    return TRUE;
  }

  // $account->roles is rid => name in Drupal 7; names are compared, never rids.
  $roles = (!empty($account->roles) && is_array($account->roles))
    ? array_values($account->roles)
    : [];

  $admin_roles = myapi_claims_admin_roles();

  if (!array_intersect($roles, $admin_roles)) {
    return FALSE;
  }

  // 'administrator' and 'backend': the admin roles minus the scoped one.
  if (array_intersect($roles, array_diff($admin_roles, [MYAPI_BUILDING_ADMIN_ROLE]))) {
    return TRUE;
  }

  // Only 'administrador edificio' is left.
  $decision = myapi_building_admin_access_decision(
    (int) $receipt->condominium_nid,
    myapi_building_admin_condominium_ids($account)
  );

  return $decision !== 'deny';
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
  if (!is_string($uri) || strpos($uri, MYAPI_PAYMENT_RECEIPT_URI_PREFIX) !== 0) {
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
