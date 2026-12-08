<?php

/**
 * @file
 * Public verification of a payment receipt by its security code (SPEC 147).
 *
 * The QR of a receipt carries {base}/verificar/{security_code}. This file
 * answers that URL: it finds the receipt version by its code and tells anyone,
 * without login, whether it is valid, voided or superseded, showing only the
 * minimum needed to compare it with the paper.
 *
 * NOTHING FROM THE BILLING SNAPSHOT EVER LEAVES THIS FILE. The URL is opened
 * by whoever holds a photo of the QR, so the result is the receipt number, its
 * version, its date, the amount and the condominium, and nothing else.
 */

/**
 * Placeholder of a datum whose source node no longer exists.
 */
define('MYAPI_PAYMENT_RECEIPT_VERIFY_MISSING', '—');

/**
 * Normalizes a security code typed or pasted by a person.
 *
 * A printed code is read aloud, copied in groups or typed in lower case, so
 * whitespace and hyphens are dropped and the rest is upper-cased. The result
 * is NOT guaranteed to be a valid code: myapi_payment_receipt_verify_code_is_valid()
 * decides that.
 *
 * @param mixed $code
 *   The raw value from the path or from the manual field.
 *
 * @return string
 *   The normalized value; '' for anything that is not a string.
 */
function myapi_payment_receipt_verify_normalize($code) {
  if (!is_string($code)) {
    return '';
  }

  return strtoupper((string) preg_replace('/[\s\-]+/', '', $code));
}

/**
 * Whether a normalized value has the shape of a security code (SPEC 138).
 *
 * Exactly MYAPI_PAYMENT_RECEIPT_SECURITY_CODE_LENGTH characters of
 * MYAPI_PAYMENT_RECEIPT_SECURITY_CODE_ALPHABET, which has no 0, O, 1 or I.
 *
 * @param string $code
 *   A value already normalized.
 *
 * @return bool
 */
function myapi_payment_receipt_verify_code_is_valid($code) {
  if (!is_string($code)) {
    return FALSE;
  }

  $pattern = '/^[' . preg_quote(MYAPI_PAYMENT_RECEIPT_SECURITY_CODE_ALPHABET, '/') . ']{' . MYAPI_PAYMENT_RECEIPT_SECURITY_CODE_LENGTH . '}$/D';

  return preg_match($pattern, $code) === 1;
}

/**
 * Looks a receipt version up by its security code.
 *
 * NULL covers four cases on purpose, and the caller cannot tell them apart: a
 * malformed code, a code that does not exist, and a row that is still
 * 'pending' or 'failed'. An identical answer does not reveal whether a code
 * exists.
 *
 * A malformed code returns before any query: the database is never asked
 * about a value that cannot be a code.
 *
 * The amount and the condominium are read live, from the payment node and the
 * condominium node: the receipt row does not store them. When either node is
 * gone its datum is MYAPI_PAYMENT_RECEIPT_VERIFY_MISSING and the result does
 * not change.
 *
 * @param mixed $code
 *   The code, normalized or not.
 *
 * @return array|null
 *   NULL when not found, or exactly these keys:
 *   - result: 'valid', 'voided' or 'superseded'.
 *   - number: the receipt number label.
 *   - version: the version of the row, int.
 *   - issued: the 'created' timestamp of the row, int.
 *   - amount: field_valor of the payment as the PDF prints it ("$125.50").
 *   - condominium: the title of the condominium node.
 */
function myapi_payment_receipt_verify_lookup($code) {
  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');

  $code = myapi_payment_receipt_verify_normalize($code);
  if (!myapi_payment_receipt_verify_code_is_valid($code)) {
    return NULL;
  }

  $row = db_select('myapi_payment_receipts', 'r')
    ->fields('r', ['condominium_nid', 'number', 'version', 'payment_nid', 'status', 'created'])
    ->condition('r.security_code', $code)
    ->range(0, 1)
    ->execute()
    ->fetchObject();
  if (!$row) {
    return NULL;
  }

  $results = [
    MYAPI_PAYMENT_RECEIPT_STATUS_GENERATED  => 'valid',
    MYAPI_PAYMENT_RECEIPT_STATUS_VOIDED     => 'voided',
    MYAPI_PAYMENT_RECEIPT_STATUS_SUPERSEDED => 'superseded',
  ];
  $status = isset($row->status) ? (string) $row->status : '';
  if (!isset($results[$status])) {
    return NULL;
  }

  return [
    'result'      => $results[$status],
    'number'      => myapi_payment_receipt_number_label($row->number),
    'version'     => (int) $row->version,
    'issued'      => (int) $row->created,
    'amount'      => myapi_payment_receipt_verify_amount($row->payment_nid),
    'condominium' => myapi_payment_receipt_verify_condominium($row->condominium_nid),
  ];
}

/**
 * The amount of a payment, formatted as the receipt PDF prints it.
 *
 * @param int $payment_nid
 *   The payment (pagos) node id.
 *
 * @return string
 *   "$125.50", or the placeholder when the node or its amount is missing.
 */
function myapi_payment_receipt_verify_amount($payment_nid) {
  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt_pdf');

  $node = node_load((int) $payment_nid);
  if (!$node) {
    return MYAPI_PAYMENT_RECEIPT_VERIFY_MISSING;
  }

  $amount = myapi_payment_receipt_pdf_amount(myapi_payment_receipt_pdf_field($node, 'field_valor', 'value'));

  return $amount === '' ? MYAPI_PAYMENT_RECEIPT_VERIFY_MISSING : '$' . $amount;
}

/**
 * The name of the issuing condominium: the title of its node.
 *
 * @param int $condominium_nid
 *   The condominium node id.
 *
 * @return string
 *   The title, or the placeholder when the node is gone or has no title.
 */
function myapi_payment_receipt_verify_condominium($condominium_nid) {
  $node = node_load((int) $condominium_nid);
  $title = $node && isset($node->title) ? trim((string) $node->title) : '';

  return $title === '' ? MYAPI_PAYMENT_RECEIPT_VERIFY_MISSING : $title;
}

/**
 * The translated texts of the verification page, by short name.
 *
 * Every catalogue key of the page is named here and nowhere else, so the page
 * builder works with 'valid' or 'label_amount' and a key cannot be mistyped in
 * the middle of the HTML.
 *
 * @param string|null $lang
 *   'es' or 'en'; NULL resolves it from the request (Accept-Language).
 *
 * @return array
 *   Short name => translated text.
 */
function myapi_payment_receipt_verify_texts($lang = NULL) {
  $keys = [
    'title'              => 'receipt_verify_title',
    'valid'              => 'receipt_verify_valid',
    'voided'             => 'receipt_verify_voided',
    'superseded'         => 'receipt_verify_superseded',
    'not_found'          => 'receipt_verify_not_found',
    'too_many_attempts'  => 'receipt_verify_too_many_attempts',
    'label_number'       => 'receipt_verify_label_number',
    'label_version'      => 'receipt_verify_label_version',
    'label_issued'       => 'receipt_verify_label_issued',
    'label_amount'       => 'receipt_verify_label_amount',
    'label_condominium'  => 'receipt_verify_label_condominium',
    'form_label'         => 'receipt_verify_form_label',
    'form_submit'        => 'receipt_verify_form_submit',
  ];

  $texts = [];
  foreach ($keys as $name => $key) {
    $texts[$name] = myapi_t($key, [], $lang);
  }

  return $texts;
}
