<?php

/**
 * @file
 * Back-office payment receipts list (SPEC 146).
 *
 * Serves admin/content/payment-receipts: a read-only, server-rendered list of
 * {myapi_payment_receipts}, one row per receipt version, with GET filters. It
 * is NOT an API endpoint — nothing here returns the JSON envelope, and no
 * resource under resources/ calls into it. Same placement and same division of
 * labour as includes/myapi.payments_admin.inc (SPEC 132), the page it is
 * modelled on: everything that decides something is a pure helper.
 *
 * ------------------------------------------------------------------------
 * WHAT IS REUSED
 * ------------------------------------------------------------------------
 *
 * - myapi_calendar_positive_int() (includes/myapi.reservation_calendar.inc)
 *   and myapi_reservation_valid_date(), as every back-office listing.
 * - myapi_payments_admin_effective_condominium(), _option_label() and
 *   _text_label() (includes/myapi.payments_admin.inc): the same rules, not a
 *   second spelling of them.
 * - The five status constants and myapi_payment_receipt_number_label()
 *   (includes/myapi.payment_receipt.inc).
 * - MYAPI_PAYMENT_BILLING_KEYS and myapi_payment_billing_decode_snapshot()
 *   (includes/myapi.payment_billing.inc) for the six snapshot values.
 */

module_load_include('inc', 'myapi', 'includes/myapi.reservation_calendar');
module_load_include('inc', 'myapi', 'includes/myapi.payments_admin');
module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');
module_load_include('inc', 'myapi', 'includes/myapi.payment_billing');

/**
 * Longest accepted value of a free-text filter, in characters.
 */
define('MYAPI_PAYMENT_RECEIPTS_ADMIN_TEXT_MAX', 64);

/* ---------------------------------------------------------------------------
 * Status catalogue.
 * ------------------------------------------------------------------------ */

/**
 * The status select options: the five receipt statuses.
 *
 * @return array
 *   Status key => label.
 */
function myapi_payment_receipts_admin_status_options() {
  return [
    MYAPI_PAYMENT_RECEIPT_STATUS_PENDING    => t('Pendiente'),
    MYAPI_PAYMENT_RECEIPT_STATUS_GENERATED  => t('Generado'),
    MYAPI_PAYMENT_RECEIPT_STATUS_FAILED     => t('Fallido'),
    MYAPI_PAYMENT_RECEIPT_STATUS_VOIDED     => t('Anulado'),
    MYAPI_PAYMENT_RECEIPT_STATUS_SUPERSEDED => t('Reemplazado'),
  ];
}

/**
 * Human label for a receipt status. An unknown key prints raw.
 *
 * @param string|null $value
 *   The stored status.
 *
 * @return string
 *   Already escaped.
 */
function myapi_payment_receipts_admin_status_label($value) {
  return myapi_payments_admin_text_label(
    myapi_payments_admin_option_label(myapi_payment_receipts_admin_status_options(), $value)
  );
}

/* ---------------------------------------------------------------------------
 * Filters.
 *
 * NOTHING HERE EVER FAILS, same as every back-office listing (SPEC 131): a
 * malformed value is "no filter", never an error page.
 * ------------------------------------------------------------------------ */

/**
 * Validates one free-text filter: trimmed, 1–64 characters.
 *
 * Counted in characters, not bytes, so an 'ñ' costs one. A longer value is
 * dropped, not truncated: half a search term would answer a different
 * question than the one asked.
 *
 * @param mixed $value
 *   Raw query-string value.
 *
 * @return string|null
 *   The trimmed text, or NULL for no filter.
 */
function myapi_payment_receipts_admin_text_filter($value) {
  if (!is_scalar($value)) {
    return NULL;
  }

  $value = trim((string) $value);
  $length = drupal_strlen($value);

  return ($length >= 1 && $length <= MYAPI_PAYMENT_RECEIPTS_ADMIN_TEXT_MAX) ? $value : NULL;
}

/**
 * The payment nid a 'payment' filter also stands for, when it is numeric.
 *
 * The one box searches by reference and by nid (decision 8): '123' is looked
 * up both ways, 'ABC-9' only as a reference.
 *
 * @param string|null $text
 *   The validated 'payment' filter.
 *
 * @return int|null
 *   The nid, or NULL when the text is not a positive integer.
 */
function myapi_payment_receipts_admin_payment_nid($text) {
  return $text === NULL ? NULL : myapi_calendar_positive_int($text);
}

/**
 * Reads and validates every GET filter of the list.
 *
 * No default date range (decision 13): absent or empty dates mean no limit,
 * and each bound is validated on its own.
 *
 * @param array $condominium_options
 *   nid => title, from myapi_calendar_condominium_options(). A condominium
 *   outside them filters nothing.
 *
 * @return array
 *   Keys: payment, number, condominium, unit, user, status, date_from,
 *   date_to. Each is the validated value or NULL for no filter.
 */
function myapi_payment_receipts_admin_list_filters(array $condominium_options) {
  module_load_include('inc', 'myapi', 'resources/reservation.resource');

  $filters = [
    'payment'     => NULL,
    'number'      => isset($_GET['number']) ? myapi_calendar_positive_int($_GET['number']) : NULL,
    'condominium' => myapi_payments_admin_effective_condominium(
      isset($_GET['condominium']) ? myapi_calendar_positive_int($_GET['condominium']) : NULL,
      $condominium_options
    ),
    'unit'        => NULL,
    'user'        => NULL,
    'status'      => NULL,
    'date_from'   => NULL,
    'date_to'     => NULL,
  ];

  foreach (['payment', 'unit', 'user'] as $key) {
    if (isset($_GET[$key])) {
      $filters[$key] = myapi_payment_receipts_admin_text_filter($_GET[$key]);
    }
  }

  if (isset($_GET['status']) && is_scalar($_GET['status'])) {
    $statuses = myapi_payment_receipts_admin_status_options();
    if (isset($statuses[(string) $_GET['status']])) {
      $filters['status'] = (string) $_GET['status'];
    }
  }

  foreach (['date_from', 'date_to'] as $key) {
    if (isset($_GET[$key]) && is_scalar($_GET[$key])) {
      $filters[$key] = myapi_reservation_valid_date((string) $_GET[$key]);
    }
  }

  return $filters;
}

/**
 * The text of the user filter as billing_snapshot stores it.
 *
 * The snapshot is written with drupal_json_encode(), which escapes every
 * non-ASCII character: 'Muñoz' is stored as 'Mu\u00f1oz'. Encoding the search
 * text the same way, and dropping the quotes JSON puts around a string, gives
 * the needle that matches the column as is (decision 11).
 *
 * @param string $text
 *   The validated 'user' filter.
 *
 * @return string
 *   The JSON-encoded text, without its surrounding quotes.
 */
function myapi_payment_receipts_admin_snapshot_needle($text) {
  return substr(drupal_json_encode((string) $text), 1, -1);
}

/**
 * A "contains" LIKE pattern in which the text is matched literally.
 *
 * db_like() escapes '%', '_' and the backslash, so a typed wildcard is
 * searched as the character it is — and the backslashes of a snapshot needle
 * reach the column as backslashes.
 *
 * @param string $text
 *   The text to search for.
 *
 * @return string
 */
function myapi_payment_receipts_admin_like($text) {
  return '%' . db_like($text) . '%';
}

/* ---------------------------------------------------------------------------
 * Raw cell values. Each answers UNESCAPED text or NULL.
 * ------------------------------------------------------------------------ */

/**
 * The six billing values of a receipt row, or NULL when they cannot be read.
 *
 * Unlike myapi_payment_billing_decode_snapshot(), which answers six empty
 * strings for anything, this tells a broken snapshot apart: the list shows a
 * dash for it and the detail says the data is not available.
 *
 * @param mixed $json
 *   The billing_snapshot column.
 *
 * @return array|null
 *   The six MYAPI_PAYMENT_BILLING_KEYS as strings, or NULL when the column is
 *   not a JSON object.
 */
function myapi_payment_receipts_admin_snapshot($json) {
  if (!is_string($json) || !is_array(json_decode($json, TRUE))) {
    return NULL;
  }

  return myapi_payment_billing_decode_snapshot($json);
}

/**
 * Who the receipt was billed to: 'Nombres Apellidos (documento)'.
 *
 * @param array|null $snapshot
 *   From myapi_payment_receipts_admin_snapshot().
 *
 * @return string|null
 *   UNESCAPED text, or NULL when there is no snapshot or it names nobody.
 */
function myapi_payment_receipts_admin_billed_to($snapshot) {
  if ($snapshot === NULL) {
    return NULL;
  }

  $name = trim($snapshot['first_name'] . ' ' . $snapshot['last_name']);
  $document = trim($snapshot['document_number']);

  if ($name === '') {
    return $document !== '' ? $document : NULL;
  }

  return $document !== '' ? $name . ' (' . $document . ')' : $name;
}

/**
 * The unit of the receipt's payment: its name field, or the node title.
 *
 * @param object $row
 *   Row of the list query.
 *
 * @return string|null
 *   UNESCAPED text, or NULL when the payment or its unit is gone.
 */
function myapi_payment_receipts_admin_unit_name($row) {
  if ($row->unit_name !== NULL && $row->unit_name !== '') {
    return $row->unit_name;
  }

  return $row->unit_title;
}

/**
 * The payment of the receipt: '#nid · reference', or 'Pago eliminado (#nid)'.
 *
 * @param object $row
 *   Row of the list query. payment_id is the joined node's nid, NULL when the
 *   payment no longer exists; payment_nid is the receipt's own column.
 *
 * @return string
 *   UNESCAPED text.
 */
function myapi_payment_receipts_admin_payment_text($row) {
  if ($row->payment_id === NULL) {
    return t('Pago eliminado (#@nid)', ['@nid' => (int) $row->payment_nid]);
  }

  $text = '#' . (int) $row->payment_nid;
  if ($row->reference !== NULL && $row->reference !== '') {
    $text .= ' · ' . $row->reference;
  }

  return $text;
}

/**
 * Whether the receipt has a PDF: 'Sí' or 'No'.
 *
 * @param object $row
 *   Row of the list query.
 *
 * @return string
 */
function myapi_payment_receipts_admin_pdf_text($row) {
  return !empty($row->pdf_fid) ? t('Sí') : t('No');
}

/**
 * When the receipt was issued: 'd/m/Y H:i' in the site's timezone.
 *
 * @param object $row
 *   Row of the list query.
 *
 * @return string
 */
function myapi_payment_receipts_admin_created_text($row) {
  return format_date((int) $row->created, 'custom', 'd/m/Y H:i');
}

/* ---------------------------------------------------------------------------
 * The table.
 * ------------------------------------------------------------------------ */

/**
 * The table header: the nine columns of SPEC 146, in order.
 *
 * @return array
 */
function myapi_payment_receipts_admin_table_header() {
  return [
    t('Número'),
    t('Versión'),
    t('Estado'),
    t('Emitido'),
    t('Condominio'),
    t('Vivienda'),
    t('Pago'),
    t('Facturado a'),
    t('PDF'),
  ];
}

/**
 * Builds the table body: the nine cells of SPEC 146, in header order.
 *
 * Every cell is escaped here and falls back to an em dash instead of an empty
 * cell. No cell is a link (decision 7).
 *
 * @param array $rows
 *   Rows of the list query: id, number, version, status, created, pdf_fid,
 *   payment_nid and billing_snapshot of the receipt, plus condominium_title,
 *   payment_id, reference, unit_name and unit_title from its LEFT joins.
 *
 * @return array
 *   Ready for '#theme' => 'table'.
 */
function myapi_payment_receipts_admin_table_rows(array $rows) {
  $table_rows = [];

  foreach ($rows as $row) {
    $table_rows[] = [
      check_plain(myapi_payment_receipt_number_label($row->number)),
      (string) (int) $row->version,
      myapi_payment_receipts_admin_status_label($row->status),
      check_plain(myapi_payment_receipts_admin_created_text($row)),
      myapi_payments_admin_text_label($row->condominium_title),
      myapi_payments_admin_text_label(myapi_payment_receipts_admin_unit_name($row)),
      check_plain(myapi_payment_receipts_admin_payment_text($row)),
      myapi_payments_admin_text_label(
        myapi_payment_receipts_admin_billed_to(myapi_payment_receipts_admin_snapshot($row->billing_snapshot))
      ),
      check_plain(myapi_payment_receipts_admin_pdf_text($row)),
    ];
  }

  return $table_rows;
}
