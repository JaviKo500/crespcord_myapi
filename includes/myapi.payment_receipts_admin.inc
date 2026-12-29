<?php

/**
 * @file
 * Back-office payment receipts list (SPEC 146).
 *
 * Serves admin/content/payment-receipts — a read-only, server-rendered list of
 * {myapi_payment_receipts}, one row per receipt version, with GET filters — and
 * admin/content/payment-receipts/%, the detail of one receipt, plus
 * admin/content/payment-receipts/csv, the filtered list as a download, and
 * admin/content/payment-receipts/%/retry, the one action of these pages: the
 * confirmation form that generates again a PDF that failed (SPEC 149). It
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
 *   second spelling of them. And, for the CSV, its formula escape
 *   myapi_payments_admin_csv_cell() and its batch size (decision 23).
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
 * question than the one asked. Text that is not valid UTF-8 is dropped too:
 * it can name nothing stored, and it cannot be encoded for the user filter.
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
  if (preg_match('//u', $value) !== 1) {
    return NULL;
  }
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
 *   The JSON-encoded text, without its surrounding quotes. '' when the text
 *   cannot be encoded (invalid UTF-8).
 */
function myapi_payment_receipts_admin_snapshot_needle($text) {
  $json = drupal_json_encode((string) $text);

  return is_string($json) ? (string) substr($json, 1, -1) : '';
}

/**
 * The REGEXP that finds the user filter INSIDE A VALUE of billing_snapshot.
 *
 * A plain LIKE over the column also matches what surrounds the values: the
 * six keys ('name', 'email', 'phone'… are in every row), the punctuation, and
 * the inside of the \uXXXX escapes ('u00' is in every accent). Any of those
 * returned the whole list, and the whole CSV with it.
 *
 * The pattern starts at the ':"' that opens a value and walks WHOLE JSON
 * characters up to the needle:
 *
 *   :"  ( [^"\] | \uXXXX | \<any but u> )*  needle
 *
 * - ':"' only ever opens a value: drupal_json_encode() writes a quote inside
 *   a string as \u0022, so no value holds a raw one, and a key is followed
 *   by '":', not preceded by ':"'.
 * - Because a quote cannot be walked over, the match cannot leave the value.
 * - Because an escape is consumed whole, the needle cannot start in the
 *   middle of one.
 *
 * The needle is matched literally (preg_quote(): MariaDB's REGEXP is PCRE),
 * and under the column's collation, which ignores case.
 *
 * @param string $text
 *   The validated 'user' filter.
 *
 * @return string|null
 *   The pattern, or NULL when there is nothing to search for.
 */
function myapi_payment_receipts_admin_snapshot_pattern($text) {
  $needle = myapi_payment_receipts_admin_snapshot_needle($text);
  if ($needle === '') {
    return NULL;
  }

  // Four backslashes in PHP source are two in the pattern: one escaped
  // backslash for the regex engine.
  return ':"([^"\\\\]|\\\\u[0-9a-fA-F]{4}|\\\\[^u])*' . preg_quote($needle);
}

/**
 * A "contains" LIKE pattern in which the text is matched literally.
 *
 * db_like() escapes '%', '_' and the backslash, so a typed wildcard is
 * searched as the character it is.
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
 * The labels of the six billing values, in MYAPI_PAYMENT_BILLING_KEYS order.
 *
 * One definition for the detail block and the CSV columns.
 *
 * @return array
 *   Snapshot key => label.
 */
function myapi_payment_receipts_admin_billing_labels() {
  return [
    'first_name'      => t('Nombres'),
    'last_name'       => t('Apellidos'),
    'document_number' => t('Cédula o RUC'),
    'email'           => t('Correo'),
    'address'         => t('Dirección'),
    'phone'           => t('Teléfono'),
  ];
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
 * The path of a receipt's detail page.
 *
 * @param int $receipt_id
 *   The {myapi_payment_receipts} id.
 *
 * @return string
 */
function myapi_payment_receipts_admin_detail_path($receipt_id) {
  return 'admin/content/payment-receipts/' . (int) $receipt_id;
}

/**
 * The number cell: the padded number, linked to the receipt's detail.
 *
 * @param object $row
 *   Row of the list query.
 *
 * @return string
 *   Already escaped; l() escapes the link text.
 */
function myapi_payment_receipts_admin_number_link($row) {
  return l(myapi_payment_receipt_number_label($row->number), myapi_payment_receipts_admin_detail_path($row->id));
}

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
 * cell. The number is the only link, to the receipt's detail (decision 7).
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
      myapi_payment_receipts_admin_number_link($row),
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

/* ---------------------------------------------------------------------------
 * The query.
 * ------------------------------------------------------------------------ */

/**
 * The filtered receipts query: joins and WHERE, no projection, no order.
 *
 * THE ONE PLACE THE FILTERS BECOME SQL (decision 21). The page and the CSV
 * each start here and add only what is theirs: the projection and the order,
 * then the pager or the batch range.
 *
 * NO 'node_access' TAG (decision 15): the base table is not {node}, and the
 * two roles that reach the page see every condominium.
 *
 * EVERY JOIN IS LEFT (decision 19): a receipt whose payment, unit or payer was
 * deleted keeps its row. No join can multiply rows: every field joined has
 * cardinality 1, and node.nid and users.uid are primary keys.
 *
 * The condominium is the receipt's own column, frozen at emission; the unit is
 * read live through the payment (decision 14).
 *
 * @param array $filters
 *   From myapi_payment_receipts_admin_list_filters().
 *
 * @return SelectQuery
 */
function myapi_payment_receipts_admin_build_query(array $filters) {
  $query = db_select('myapi_payment_receipts', 'r');

  $query->leftJoin('node', 'nc', "nc.nid = r.condominium_nid AND nc.type = 'condominio'");

  // The payment, its reference and, through it, the unit and its name.
  $query->leftJoin('node', 'np', "np.nid = r.payment_nid AND np.type = 'pagos'");
  $query->leftJoin('field_data_field_referencia', 'fre', "fre.entity_id = np.nid AND fre.entity_type = 'node' AND fre.deleted = 0");
  $query->leftJoin('field_data_field_vivienda', 'fv', "fv.entity_id = np.nid AND fv.entity_type = 'node' AND fv.deleted = 0");
  $query->leftJoin('node', 'nv', "nv.nid = fv.field_vivienda_target_id AND nv.type = 'vivienda'");
  $query->leftJoin('field_data_field_nombre_vivienda', 'fnv', "fnv.entity_id = nv.nid AND fnv.entity_type = 'node' AND fnv.deleted = 0");

  // The payer's account and profile: read only by the user filter.
  $query->leftJoin('users', 'u', 'u.uid = r.payer_uid');
  $query->leftJoin('field_data_field_nombre', 'un', "un.entity_id = u.uid AND un.entity_type = 'user' AND un.deleted = 0");
  $query->leftJoin('field_data_field_apellidos', 'ua', "ua.entity_id = u.uid AND ua.entity_type = 'user' AND ua.deleted = 0");
  $query->leftJoin('field_data_field_cedula', 'uc', "uc.entity_id = u.uid AND uc.entity_type = 'user' AND uc.deleted = 0");

  // Optional filters, ANDed.
  if ($filters['payment'] !== NULL) {
    $payment = db_or()->condition('fre.field_referencia_value', myapi_payment_receipts_admin_like($filters['payment']), 'LIKE');
    $payment_nid = myapi_payment_receipts_admin_payment_nid($filters['payment']);
    if ($payment_nid !== NULL) {
      $payment->condition('r.payment_nid', $payment_nid);
    }
    $query->condition($payment);
  }
  if ($filters['number'] !== NULL) {
    $query->condition('r.number', $filters['number']);
  }
  if ($filters['condominium'] !== NULL) {
    $query->condition('r.condominium_nid', $filters['condominium']);
  }
  // The operator does not know whether the name on screen is the title or
  // field_nombre_vivienda, so both are searched, as in SPEC 132. With a
  // condominium chosen, the AND of the two conditions is what keeps a unit of
  // the same name in another condominium out.
  if ($filters['unit'] !== NULL) {
    $needle = myapi_payment_receipts_admin_like($filters['unit']);
    $query->condition(db_or()
      ->condition('nv.title', $needle, 'LIKE')
      ->condition('fnv.field_nombre_vivienda_value', $needle, 'LIKE'));
  }
  // Two searches in one box (decision 10). The snapshot holds what was printed
  // on the receipt and covers residents with no account; it is matched as
  // stored, inside its values only, so accents and accented capitals must be
  // typed as they are. The payer's account is matched under the columns'
  // collation, which ignores both. Text that cannot be encoded has no
  // snapshot pattern and searches the account alone.
  if ($filters['user'] !== NULL) {
    $user = db_or();
    $pattern = myapi_payment_receipts_admin_snapshot_pattern($filters['user']);
    if ($pattern !== NULL) {
      $user->condition('r.billing_snapshot', $pattern, 'REGEXP');
    }
    $needle = myapi_payment_receipts_admin_like($filters['user']);
    $query->condition($user
      ->condition('u.name', $needle, 'LIKE')
      ->condition('u.mail', $needle, 'LIKE')
      ->condition('un.field_nombre_value', $needle, 'LIKE')
      ->condition('ua.field_apellidos_value', $needle, 'LIKE')
      ->condition('uc.field_cedula_value', $needle, 'LIKE'));
  }
  if ($filters['status'] !== NULL) {
    $query->condition('r.status', $filters['status']);
  }
  // r.created is a timestamp: each bound covers its whole day, in the site's
  // timezone, and the two are independent.
  if ($filters['date_from'] !== NULL) {
    $query->condition('r.created', strtotime($filters['date_from'] . ' 00:00:00'), '>=');
  }
  if ($filters['date_to'] !== NULL) {
    $query->condition('r.created', strtotime($filters['date_to'] . ' 23:59:59'), '<=');
  }

  return $query;
}

/**
 * Projects the columns the table and the CSV read, under the names the row
 * helpers expect.
 *
 * The security code is not projected: the list does not show it and the CSV
 * must not carry it (decision 22).
 *
 * @param SelectQuery $query
 *   From myapi_payment_receipts_admin_build_query().
 */
function myapi_payment_receipts_admin_add_fields($query) {
  foreach (['id', 'number', 'version', 'status', 'created', 'pdf_fid', 'payment_nid', 'billing_snapshot'] as $column) {
    $query->addField('r', $column, $column);
  }

  $query->addField('nc', 'title', 'condominium_title');
  $query->addField('np', 'nid', 'payment_id');
  $query->addField('fre', 'field_referencia_value', 'reference');
  $query->addField('nv', 'title', 'unit_title');
  $query->addField('fnv', 'field_nombre_vivienda_value', 'unit_name');
}

/**
 * The list's order: the latest receipt first, the higher id on a tie.
 *
 * The id tiebreak makes the order TOTAL, which is what lets a ranged read walk
 * the set without skipping or repeating a row.
 *
 * @param SelectQuery $query
 */
function myapi_payment_receipts_admin_add_order($query) {
  $query->orderBy('r.created', 'DESC');
  $query->orderBy('r.id', 'DESC');
}

/**
 * One page of the list: 20 rows, through Drupal's pager.
 *
 * @param array $filters
 *
 * @return array
 *   Row objects.
 */
function myapi_payment_receipts_admin_fetch_page(array $filters) {
  $query = myapi_payment_receipts_admin_build_query($filters);
  myapi_payment_receipts_admin_add_fields($query);
  myapi_payment_receipts_admin_add_order($query);

  return $query->extend('PagerDefault')->limit(20)->execute()->fetchAll();
}

/**
 * One batch of the CSV: the same ordered query, ranged.
 *
 * @param array $filters
 * @param int $offset
 * @param int $length
 *
 * @return array
 *   Row objects; fewer than $length means this was the last batch.
 */
function myapi_payment_receipts_admin_fetch_batch(array $filters, $offset, $length) {
  $query = myapi_payment_receipts_admin_build_query($filters);
  myapi_payment_receipts_admin_add_fields($query);
  myapi_payment_receipts_admin_add_order($query);
  $query->range($offset, $length);

  return $query->execute()->fetchAll();
}

/* ---------------------------------------------------------------------------
 * CSV.
 * ------------------------------------------------------------------------ */

/**
 * The CSV header row: the fifteen columns of SPEC 146, in order.
 *
 * @return array
 */
function myapi_payment_receipts_admin_csv_header() {
  return array_merge(
    [
      t('Número'),
      t('Versión'),
      t('Estado'),
      t('Emitido'),
      t('Condominio'),
      t('Vivienda'),
      t('Pago'),
      t('Referencia'),
    ],
    array_values(myapi_payment_receipts_admin_billing_labels()),
    [t('PDF')]
  );
}

/**
 * One CSV row: fifteen RAW values, every one through the formula escape.
 *
 * Raw means unescaped text, the bare number and nid, and an empty cell —
 * never the screen's em dash — for a missing value. A snapshot that cannot be
 * read is six empty cells. The security code is never a cell (decision 22).
 *
 * @param object $row
 *   Row of the list query.
 *
 * @return array
 */
function myapi_payment_receipts_admin_csv_row($row) {
  $snapshot = myapi_payment_receipts_admin_snapshot($row->billing_snapshot);

  $cells = [
    (int) $row->number,
    (int) $row->version,
    myapi_payments_admin_option_label(myapi_payment_receipts_admin_status_options(), $row->status),
    myapi_payment_receipts_admin_created_text($row),
    $row->condominium_title,
    myapi_payment_receipts_admin_unit_name($row),
    (int) $row->payment_nid,
    $row->reference,
  ];
  foreach (MYAPI_PAYMENT_BILLING_KEYS as $key) {
    $cells[] = $snapshot === NULL ? NULL : $snapshot[$key];
  }
  $cells[] = myapi_payment_receipts_admin_pdf_text($row);

  return array_map('myapi_payments_admin_csv_cell', $cells);
}

/**
 * The download's file name: 'comprobantes-YYYYmmdd-HHii.csv'.
 *
 * @param int $now
 *   REQUEST_TIME.
 *
 * @return string
 */
function myapi_payment_receipts_admin_csv_filename($now) {
  return 'comprobantes-' . format_date($now, 'custom', 'Ymd-Hi') . '.csv';
}

/**
 * The query string of the 'Descargar CSV' button.
 *
 * The CSV callback re-reads its filters from its own URL, so this sends the
 * ones the table is using. An unset filter is left out: with no default date
 * range, absent and empty mean the same here.
 *
 * @param array $filters
 *   From myapi_payment_receipts_admin_list_filters().
 *
 * @return array
 *   Ready for url()'s 'query' option.
 */
function myapi_payment_receipts_admin_csv_query(array $filters) {
  $query = [];

  foreach ($filters as $key => $value) {
    if ($value !== NULL) {
      $query[$key] = (string) $value;
    }
  }

  return $query;
}

/* ---------------------------------------------------------------------------
 * Filter form.
 * ------------------------------------------------------------------------ */

/**
 * Builds the filter form of the receipts list.
 *
 * #method = 'get' and no token, same as every back-office listing; Drupal's
 * own hidden fields are dropped by the calendar's generic after-build.
 *
 * @param array $form
 * @param array $form_state
 * @param array $filters
 *   Validated filters, used as defaults.
 * @param array $condominium_options
 *   nid => title.
 */
function myapi_payment_receipts_admin_filter_form($form, &$form_state, $filters, $condominium_options) {
  $form['#method'] = 'get';
  $form['#attributes']['class'][] = 'myapi-payment-receipts-filters';
  $form['#token'] = FALSE;
  $form['#after_build'][] = 'myapi_reservation_calendar_filter_form_after_build';
  $form['#action'] = url('admin/content/payment-receipts');

  // With clean URLs off the path travels in ?q=, which a GET form would
  // otherwise drop — see myapi_reservation_calendar_filter_form().
  if (!variable_get('clean_url', 0)) {
    $form['q'] = [
      '#type'  => 'hidden',
      '#value' => 'admin/content/payment-receipts',
    ];
  }

  $form['payment'] = [
    '#type'          => 'textfield',
    '#title'         => t('Pago (ID o referencia)'),
    '#size'          => 15,
    '#maxlength'     => MYAPI_PAYMENT_RECEIPTS_ADMIN_TEXT_MAX,
    '#default_value' => (string) $filters['payment'],
  ];

  $form['number'] = [
    '#type'          => 'textfield',
    '#title'         => t('Número'),
    '#size'          => 8,
    '#maxlength'     => 10,
    '#default_value' => $filters['number'] === NULL ? '' : (string) $filters['number'],
  ];

  $form['condominium'] = [
    '#type'          => 'select',
    '#title'         => t('Condominio'),
    '#options'       => ['' => t('- Todos -')] + $condominium_options,
    '#default_value' => $filters['condominium'] === NULL ? '' : $filters['condominium'],
  ];

  $form['unit'] = [
    '#type'          => 'textfield',
    '#title'         => t('Vivienda'),
    '#size'          => 15,
    '#maxlength'     => MYAPI_PAYMENT_RECEIPTS_ADMIN_TEXT_MAX,
    '#default_value' => (string) $filters['unit'],
  ];

  $form['user'] = [
    '#type'          => 'textfield',
    '#title'         => t('Usuario'),
    '#size'          => 15,
    '#maxlength'     => MYAPI_PAYMENT_RECEIPTS_ADMIN_TEXT_MAX,
    '#default_value' => (string) $filters['user'],
  ];

  $form['status'] = [
    '#type'          => 'select',
    '#title'         => t('Estado'),
    '#options'       => ['' => t('- Todos -')] + myapi_payment_receipts_admin_status_options(),
    '#default_value' => $filters['status'] === NULL ? '' : $filters['status'],
  ];

  // Native HTML5 date inputs, written by hand: theme_textfield() forces
  // type="text".
  $form['date_from'] = [
    '#type'   => 'item',
    '#title'  => t('Emitido desde'),
    '#markup' => '<input type="date" name="date_from" value="' . check_plain((string) $filters['date_from']) . '" />',
  ];
  $form['date_to'] = [
    '#type'   => 'item',
    '#title'  => t('Emitido hasta'),
    '#markup' => '<input type="date" name="date_to" value="' . check_plain((string) $filters['date_to']) . '" />',
  ];

  // The button and the 'Limpiar' link share one box, so the CSS can centre
  // the link on the button whatever margin the theme gives a submit.
  $form['actions'] = [
    '#type'       => 'container',
    '#attributes' => ['class' => ['myapi-payment-receipts-actions']],
  ];
  $form['actions']['submit'] = [
    '#type'  => 'submit',
    '#value' => t('Filtrar'),
  ];
  $form['actions']['clear'] = [
    '#markup' => myapi_payment_receipts_admin_clear_link(),
  ];

  return $form;
}

/**
 * The 'Limpiar' link next to the 'Filtrar' button.
 *
 * The filters live in the URL, so clearing them is a link to the list with no
 * query string: no JavaScript and nothing to submit. With no default date
 * range (decision 13), the bare page is the unfiltered list.
 *
 * @return string
 *   Already escaped; l() escapes the link text.
 */
function myapi_payment_receipts_admin_clear_link() {
  return l(t('Limpiar'), 'admin/content/payment-receipts', [
    'attributes' => ['class' => ['myapi-payment-receipts-clear']],
  ]);
}

/* ---------------------------------------------------------------------------
 * Page.
 * ------------------------------------------------------------------------ */

/**
 * Page callback of admin/content/payment-receipts.
 *
 * Read-only from end to end: the collapsed notice of condominiums with
 * incomplete receipt data (SPEC 151), the filter form, a 'Descargar CSV'
 * button that carries the active filters, one paginated table and the pager.
 */
function myapi_payment_receipts_admin_page() {
  drupal_add_css(drupal_get_path('module', 'myapi') . '/css/myapi.claims.css');

  $condominium_options = myapi_calendar_condominium_options();
  $filters = myapi_payment_receipts_admin_list_filters($condominium_options);

  $build = [];

  // SPEC 151: above the filters, collapsed, the condominiums whose receipts
  // go out with a hole. Absent when none is incomplete.
  module_load_include('inc', 'myapi', 'includes/myapi.condominium_receipt');
  $incomplete = myapi_condominium_receipt_list_block(array_keys($condominium_options));
  if ($incomplete) {
    $build['condominium_receipt'] = $incomplete;
  }

  $build['filters'] = drupal_get_form('myapi_payment_receipts_admin_filter_form', $filters, $condominium_options);

  // The button reuses the payments report's two classes: same place, same
  // look, no new CSS.
  $build['csv'] = [
    '#markup' => '<div class="myapi-payments-actions">' . l(t('Descargar CSV'), 'admin/content/payment-receipts/csv', [
      'query'      => myapi_payment_receipts_admin_csv_query($filters),
      'attributes' => ['class' => ['button', 'myapi-payments-csv']],
    ]) . '</div>',
  ];

  $build['table'] = [
    '#theme'  => 'table',
    '#header' => myapi_payment_receipts_admin_table_header(),
    '#rows'   => myapi_payment_receipts_admin_table_rows(myapi_payment_receipts_admin_fetch_page($filters)),
    '#empty'  => t('No hay resultados para los filtros seleccionados.'),
  ];

  $build['pager'] = [
    '#markup' => theme('pager'),
  ];

  return $build;
}

/* ---------------------------------------------------------------------------
 * CSV download.
 * ------------------------------------------------------------------------ */

/**
 * Page callback of admin/content/payment-receipts/csv.
 *
 * Reads its filters from its own URL exactly as the page does and streams the
 * result.
 */
function myapi_payment_receipts_admin_csv() {
  $filters = myapi_payment_receipts_admin_list_filters(myapi_calendar_condominium_options());

  myapi_payment_receipts_admin_csv_send($filters, REQUEST_TIME);
}

/**
 * Streams the filtered receipts as a CSV attachment and ends the request.
 *
 * The rules of myapi_payments_admin_csv_send() (SPEC 132), one by one: not
 * through myapi_respond(), UTF-8 with a BOM so a spreadsheet shows accents,
 * comma-separated, one header row, then every filtered receipt — no row limit
 * — read in batches over the same ordered query the page pages. fputcsv() gets
 * an EMPTY escape character, which keeps it RFC 4180.
 *
 * The file carries names, ID numbers, addresses and phones; it is never
 * cached.
 *
 * @param array $filters
 *   From myapi_payment_receipts_admin_list_filters().
 * @param int $now
 *   REQUEST_TIME, for the file name.
 */
function myapi_payment_receipts_admin_csv_send(array $filters, $now) {
  drupal_add_http_header('Content-Type', 'text/csv; charset=utf-8');
  drupal_add_http_header('Content-Disposition', 'attachment; filename="' . myapi_payment_receipts_admin_csv_filename($now) . '"');
  drupal_add_http_header('Cache-Control', 'private, no-store, no-cache, must-revalidate');
  drupal_add_http_header('Pragma', 'no-cache');
  drupal_add_http_header('Expires', '0');
  drupal_add_http_header('X-Content-Type-Options', 'nosniff');

  $handle = fopen('php://output', 'w');
  fwrite($handle, "\xEF\xBB\xBF");
  fputcsv($handle, myapi_payment_receipts_admin_csv_header(), ',', '"', '');

  $offset = 0;
  do {
    $rows = myapi_payment_receipts_admin_fetch_batch($filters, $offset, MYAPI_PAYMENTS_ADMIN_CSV_BATCH);
    foreach ($rows as $row) {
      fputcsv($handle, myapi_payment_receipts_admin_csv_row($row), ',', '"', '');
    }
    $offset += MYAPI_PAYMENTS_ADMIN_CSV_BATCH;
  } while (count($rows) === MYAPI_PAYMENTS_ADMIN_CSV_BATCH);

  fclose($handle);
  drupal_exit();
}

/* ---------------------------------------------------------------------------
 * Detail: what is read.
 * ------------------------------------------------------------------------ */

/**
 * Loads everything the detail page of one receipt shows.
 *
 * The receipt row, plus what it points at, each resolved to the few values
 * the block helpers need. A target that no longer exists is NULL, never an
 * error: the receipt outlives its payment, its unit and its payer.
 *
 * The payment and the unit carry 'can_edit', Drupal's own
 * node_access('update'): the links to them keep respecting node access even
 * though the page itself is granted by role.
 *
 * @param int $receipt_id
 *   The {myapi_payment_receipts} id.
 *
 * @return array|null
 *   NULL when the receipt does not exist. Otherwise:
 *   - receipt: the row.
 *   - condominium_title: string|NULL.
 *   - pdf_url: string|NULL, NULL without pdf_fid or without its file.
 *   - payment: ['nid' => int, 'can_edit' => bool], or NULL when it is gone.
 *   - unit: ['nid' => int, 'name' => string, 'can_edit' => bool], or NULL.
 *   - payer: ['uid' => int, 'name' => string|NULL], name NULL when the
 *     account is gone; NULL when the receipt has no payer_uid.
 *   - versions: the other rows of the same payment, highest version first.
 *   - can_retry: bool, myapi_payment_receipt_retry_allowed() (SPEC 149).
 *   - can_resend: bool, myapi_payment_receipt_resend_allowed() (SPEC 150).
 */
function myapi_payment_receipts_admin_detail_load($receipt_id) {
  $receipt = myapi_payment_receipt_load($receipt_id);
  if (!$receipt) {
    return NULL;
  }

  $detail = [
    'receipt'           => $receipt,
    'condominium_title' => NULL,
    'pdf_url'           => NULL,
    'payment'           => NULL,
    'unit'              => NULL,
    'payer'             => NULL,
    'versions'          => [],
    'can_retry'         => FALSE,
    'can_resend'        => FALSE,
  ];

  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt_issue');
  $detail['can_retry'] = myapi_payment_receipt_retry_allowed($receipt);
  $detail['can_resend'] = myapi_payment_receipt_resend_allowed($receipt);

  $condominium = node_load((int) $receipt->condominium_nid);
  if ($condominium && $condominium->type === 'condominio') {
    $detail['condominium_title'] = $condominium->title;
  }

  if (!empty($receipt->pdf_fid)) {
    $file = file_load((int) $receipt->pdf_fid);
    if ($file && !empty($file->uri)) {
      $detail['pdf_url'] = file_create_url($file->uri);
    }
  }

  $payment = node_load((int) $receipt->payment_nid);
  if ($payment && $payment->type === 'pagos') {
    $detail['payment'] = [
      'nid'      => (int) $payment->nid,
      'can_edit' => (bool) node_access('update', $payment),
    ];

    // The unit is read live from the payment (decision 14).
    $unit_nid = isset($payment->field_vivienda[LANGUAGE_NONE][0]['target_id']) ? (int) $payment->field_vivienda[LANGUAGE_NONE][0]['target_id'] : 0;
    $unit = $unit_nid > 0 ? node_load($unit_nid) : FALSE;
    if ($unit && $unit->type === 'vivienda') {
      $name = isset($unit->field_nombre_vivienda[LANGUAGE_NONE][0]['value']) ? (string) $unit->field_nombre_vivienda[LANGUAGE_NONE][0]['value'] : '';
      $detail['unit'] = [
        'nid'      => (int) $unit->nid,
        'name'     => $name !== '' ? $name : (string) $unit->title,
        'can_edit' => (bool) node_access('update', $unit),
      ];
    }
  }

  if ($receipt->payer_uid !== NULL) {
    $uid = (int) $receipt->payer_uid;
    $detail['payer'] = ['uid' => $uid, 'name' => NULL];

    $account = user_load($uid);
    if ($account) {
      module_load_include('inc', 'myapi', 'includes/myapi.user');
      $profile = myapi_user_fetch_profile_fields($uid);
      $full_name = trim(($profile['first_name'] ?? '') . ' ' . ($profile['last_name'] ?? ''));
      $detail['payer']['name'] = $full_name !== '' ? $full_name : (string) $account->name;
    }
  }

  $detail['versions'] = db_select('myapi_payment_receipts', 'r')
    ->fields('r', ['id', 'version', 'status', 'created', 'pdf_fid'])
    ->condition('r.payment_nid', (int) $receipt->payment_nid)
    ->condition('r.id', (int) $receipt->id, '<>')
    ->orderBy('r.version', 'DESC')
    ->orderBy('r.id', 'DESC')
    ->execute()
    ->fetchAll();

  return $detail;
}

/* ---------------------------------------------------------------------------
 * Detail: the blocks. Every helper answers ALREADY ESCAPED markup.
 * ------------------------------------------------------------------------ */

/**
 * One label/value row of a detail block.
 *
 * @param string $label
 *   Translated label, unescaped.
 * @param string $value
 *   Already escaped.
 *
 * @return array
 *   A row for '#theme' => 'table': a header cell and a plain one.
 */
function myapi_payment_receipts_admin_detail_row($label, $value) {
  return [
    ['data' => check_plain($label), 'header' => TRUE],
    $value,
  ];
}

/**
 * The "Comprobante" block: number, version, status, code, date, condominium.
 *
 * @param object $receipt
 *   The {myapi_payment_receipts} row.
 * @param string|null $condominium_title
 *
 * @return array
 *   Rows for '#theme' => 'table'.
 */
function myapi_payment_receipts_admin_detail_receipt_rows($receipt, $condominium_title) {
  $rows = [
    myapi_payment_receipts_admin_detail_row(t('Número'), check_plain(myapi_payment_receipt_number_label($receipt->number))),
    myapi_payment_receipts_admin_detail_row(t('Versión'), (string) (int) $receipt->version),
    myapi_payment_receipts_admin_detail_row(t('Estado'), myapi_payment_receipts_admin_status_label($receipt->status)),
    myapi_payment_receipts_admin_detail_row(t('Código de seguridad'), myapi_payments_admin_text_label($receipt->security_code)),
    myapi_payment_receipts_admin_detail_row(t('Fecha de emisión'), check_plain(myapi_payment_receipts_admin_created_text($receipt))),
    myapi_payment_receipts_admin_detail_row(t('Condominio'), myapi_payments_admin_text_label($condominium_title)),
  ];

  // Only a deleted payment stores a reason; it goes right after the status.
  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt_void');
  if (isset($receipt->void_reason) && $receipt->void_reason === MYAPI_PAYMENT_RECEIPT_VOID_REASON_PAYMENT_DELETED) {
    array_splice($rows, 3, 0, [
      myapi_payment_receipts_admin_detail_row(t('Motivo de anulación'), check_plain(t('Pago borrado'))),
    ]);
  }

  return $rows;
}

/**
 * The "Último error" block: when the last PDF attempt failed, what to do and
 * the technical reason (SPEC 149).
 *
 * The reason is the exception message stored as it came, so it is escaped
 * here like any other text of the row.
 *
 * The sentence points at the retry button only when the page shows one. An
 * earlier version of a re-issued receipt can hold an error and has no button:
 * there the operator is sent straight to support.
 *
 * @param object $receipt
 *   The {myapi_payment_receipts} row.
 * @param bool $can_retry
 *   Whether the detail shows the "Reintentar" button.
 *
 * @return string|null
 *   NULL when the row has no last_error: the block is not shown.
 */
function myapi_payment_receipts_admin_detail_error_markup($receipt, $can_retry) {
  if (!isset($receipt->last_error) || $receipt->last_error === NULL) {
    return NULL;
  }

  $markup = '';
  if (!empty($receipt->last_error_time)) {
    $markup .= '<p>' . check_plain(format_date((int) $receipt->last_error_time, 'custom', 'd/m/Y H:i')) . '</p>';
  }
  $sentence = $can_retry
    ? t('No se pudo generar el PDF. Puede reintentarlo con el botón de abajo; si vuelve a fallar, avise a soporte con este detalle.')
    : t('No se pudo generar el PDF. Avise a soporte con este detalle.');
  $markup .= '<p>' . check_plain($sentence) . '</p>';
  $markup .= '<pre>' . check_plain((string) $receipt->last_error) . '</pre>';

  return $markup;
}

/**
 * The path of the retry confirmation of a receipt.
 *
 * @param int $receipt_id
 *   The {myapi_payment_receipts} id.
 *
 * @return string
 */
function myapi_payment_receipts_admin_retry_path($receipt_id) {
  return myapi_payment_receipts_admin_detail_path($receipt_id) . '/retry';
}

/**
 * The "Reintentar" button: a link to the confirmation form, where the action
 * itself travels by POST with the form token.
 *
 * @param int $receipt_id
 *   The {myapi_payment_receipts} id.
 *
 * @return string
 */
function myapi_payment_receipts_admin_detail_retry_markup($receipt_id) {
  return l(t('Reintentar'), myapi_payment_receipts_admin_retry_path($receipt_id), [
    'attributes' => ['class' => ['button']],
  ]);
}

/**
 * The "PDF" block: a link to the file, or "PDF no disponible".
 *
 * The URL is the file's own system/files/… address (decision 18): who may
 * open it is decided there, by SPEC 143, not by this page.
 *
 * @param string|null $url
 *   file_create_url() of the receipt's PDF, or NULL.
 *
 * @return string
 */
function myapi_payment_receipts_admin_detail_pdf_markup($url) {
  if ($url === NULL || $url === '') {
    return check_plain(t('PDF no disponible'));
  }

  return '<a href="' . check_plain($url) . '" target="_blank" rel="noopener">' . check_plain(t('Abrir PDF')) . '</a>';
}

/**
 * The five states of the receipt mail, stored value => label (SPEC 150).
 *
 * 'sent' means the mail server accepted the message, which is all it reports:
 * not that it reached the inbox.
 *
 * @return array
 */
function myapi_payment_receipts_admin_mail_status_options() {
  return [
    MYAPI_PAYMENT_RECEIPT_MAIL_QUEUED    => t('En cola'),
    MYAPI_PAYMENT_RECEIPT_MAIL_SENT      => t('Enviado'),
    MYAPI_PAYMENT_RECEIPT_MAIL_FAILED    => t('No enviado'),
    MYAPI_PAYMENT_RECEIPT_MAIL_SKIPPED   => t('Sin dirección válida'),
    MYAPI_PAYMENT_RECEIPT_MAIL_CANCELLED => t('Cancelado'),
  ];
}

/**
 * The label of a mail state; a value outside the catalogue prints raw.
 *
 * @param mixed $value
 *   The mail_status column.
 *
 * @return string
 *   Unescaped.
 */
function myapi_payment_receipts_admin_mail_status_label($value) {
  $options = myapi_payment_receipts_admin_mail_status_options();
  $value = (string) $value;

  return isset($options[$value]) ? $options[$value] : $value;
}

/**
 * The "Correo" block: recipient, state and date of the last send (SPEC 150).
 *
 * @param object $receipt
 *   The {myapi_payment_receipts} row.
 *
 * @return array|null
 *   Rows for '#theme' => 'table', or NULL when the row has no mail_status:
 *   a receipt from before SPEC 150, or one without a PDF yet.
 */
function myapi_payment_receipts_admin_detail_mail_rows($receipt) {
  if (!isset($receipt->mail_status) || (string) $receipt->mail_status === '') {
    return NULL;
  }

  $to = isset($receipt->mail_to) ? trim((string) $receipt->mail_to) : '';
  $status = check_plain(myapi_payment_receipts_admin_mail_status_label($receipt->mail_status));
  if ((string) $receipt->mail_status === MYAPI_PAYMENT_RECEIPT_MAIL_SENT) {
    $status .= '<div class="description">' . check_plain(t('El servidor de correo lo aceptó. No confirma que haya llegado a la bandeja.')) . '</div>';
  }

  return [
    myapi_payment_receipts_admin_detail_row(t('Destinatario'), $to !== '' ? check_plain($to) : '—'),
    myapi_payment_receipts_admin_detail_row(t('Estado'), $status),
    myapi_payment_receipts_admin_detail_row(t('Fecha'), !empty($receipt->mail_time) ? check_plain(format_date((int) $receipt->mail_time, 'custom', 'd/m/Y H:i')) : '—'),
  ];
}

/**
 * The path of the resend form of a receipt.
 *
 * @param int $receipt_id
 *   The {myapi_payment_receipts} id.
 *
 * @return string
 */
function myapi_payment_receipts_admin_resend_path($receipt_id) {
  return myapi_payment_receipts_admin_detail_path($receipt_id) . '/resend';
}

/**
 * The "Reenviar correo" button: a link to the form, where the address is
 * confirmed and the action travels by POST with the form token.
 *
 * @param int $receipt_id
 *   The {myapi_payment_receipts} id.
 *
 * @return string
 */
function myapi_payment_receipts_admin_detail_resend_markup($receipt_id) {
  return l(t('Reenviar correo'), myapi_payment_receipts_admin_resend_path($receipt_id), [
    'attributes' => ['class' => ['button']],
  ]);
}

/**
 * The "Datos de facturación usados" block: the six snapshot values.
 *
 * @param mixed $json
 *   The billing_snapshot column.
 *
 * @return array|null
 *   Rows for '#theme' => 'table', or NULL when the snapshot cannot be read.
 */
function myapi_payment_receipts_admin_detail_billing_rows($json) {
  $snapshot = myapi_payment_receipts_admin_snapshot($json);
  if ($snapshot === NULL) {
    return NULL;
  }

  $rows = [];
  foreach (myapi_payment_receipts_admin_billing_labels() as $key => $label) {
    $rows[] = myapi_payment_receipts_admin_detail_row($label, myapi_payments_admin_text_label($snapshot[$key]));
  }

  return $rows;
}

/**
 * A link to a node: its edit form for who may edit it, its page otherwise.
 *
 * @param string $text
 *   Link text, unescaped.
 * @param int $nid
 * @param bool $can_edit
 *
 * @return string
 */
function myapi_payment_receipts_admin_detail_node_link($text, $nid, $can_edit) {
  return l($text, 'node/' . (int) $nid . ($can_edit ? '/edit' : ''));
}

/**
 * The payment of the "Relacionados" block.
 *
 * @param object $receipt
 *   The {myapi_payment_receipts} row.
 * @param array|null $payment
 *   From myapi_payment_receipts_admin_detail_load().
 *
 * @return string
 */
function myapi_payment_receipts_admin_detail_payment_markup($receipt, $payment) {
  if ($payment === NULL) {
    return check_plain(t('Pago eliminado (#@nid)', ['@nid' => (int) $receipt->payment_nid]));
  }

  return myapi_payment_receipts_admin_detail_node_link('#' . (int) $payment['nid'], $payment['nid'], !empty($payment['can_edit']));
}

/**
 * The unit of the "Relacionados" block.
 *
 * @param array|null $unit
 *   From myapi_payment_receipts_admin_detail_load().
 *
 * @return string
 */
function myapi_payment_receipts_admin_detail_unit_markup($unit) {
  if ($unit === NULL) {
    return '—';
  }

  return myapi_payment_receipts_admin_detail_node_link($unit['name'], $unit['nid'], !empty($unit['can_edit']));
}

/**
 * The payer of the "Relacionados" block.
 *
 * @param array|null $payer
 *   From myapi_payment_receipts_admin_detail_load().
 *
 * @return string
 */
function myapi_payment_receipts_admin_detail_user_markup($payer) {
  if ($payer === NULL) {
    return check_plain(t('Sin usuario'));
  }
  if ($payer['name'] === NULL) {
    return check_plain(t('Usuario eliminado (#@uid)', ['@uid' => (int) $payer['uid']]));
  }

  return l($payer['name'], 'user/' . (int) $payer['uid']);
}

/**
 * The header of the "Otras versiones de este pago" table.
 *
 * @return array
 */
function myapi_payment_receipts_admin_detail_version_header() {
  return [t('Versión'), t('Estado'), t('Emitido'), t('PDF')];
}

/**
 * The rows of the "Otras versiones de este pago" table.
 *
 * @param array $versions
 *   Rows with id, version, status, created and pdf_fid.
 *
 * @return array
 *   Rows for '#theme' => 'table'; the version links to that row's detail.
 */
function myapi_payment_receipts_admin_detail_version_rows(array $versions) {
  $rows = [];

  foreach ($versions as $version) {
    $rows[] = [
      l((string) (int) $version->version, myapi_payment_receipts_admin_detail_path($version->id)),
      myapi_payment_receipts_admin_status_label($version->status),
      check_plain(myapi_payment_receipts_admin_created_text($version)),
      check_plain(myapi_payment_receipts_admin_pdf_text($version)),
    ];
  }

  return $rows;
}

/**
 * Assembles the detail page from what myapi_payment_receipts_admin_detail_load()
 * read.
 *
 * @param array $detail
 *
 * @return array
 *   A render array. The 'versions' block exists only when the payment has
 *   other versions, 'last_error' only when the last PDF attempt failed,
 *   'retry' only when the receipt may be retried and 'resend' only when its
 *   mail may be resent.
 */
function myapi_payment_receipts_admin_detail_build(array $detail) {
  $receipt = $detail['receipt'];
  $build = [];

  $build['back'] = [
    '#markup' => '<p>' . l(t('← Volver al listado'), 'admin/content/payment-receipts') . '</p>',
  ];

  $build['receipt'] = [
    '#theme'  => 'table',
    '#prefix' => '<h2>' . t('Comprobante') . '</h2>',
    '#rows'   => myapi_payment_receipts_admin_detail_receipt_rows($receipt, $detail['condominium_title']),
  ];

  $error_markup = myapi_payment_receipts_admin_detail_error_markup($receipt, !empty($detail['can_retry']));
  if ($error_markup !== NULL) {
    $build['last_error'] = [
      '#markup' => '<h2>' . t('Último error') . '</h2>' . $error_markup,
    ];
  }

  if (!empty($detail['can_retry'])) {
    $build['retry'] = [
      '#markup' => '<p>' . myapi_payment_receipts_admin_detail_retry_markup($receipt->id) . '</p>',
    ];
  }

  $build['pdf'] = [
    '#markup' => '<h2>' . t('PDF') . '</h2><p>' . myapi_payment_receipts_admin_detail_pdf_markup($detail['pdf_url']) . '</p>',
  ];

  $mail_rows = myapi_payment_receipts_admin_detail_mail_rows($receipt);
  if ($mail_rows === NULL) {
    $build['mail'] = [
      '#markup' => '<h2>' . t('Correo') . '</h2><p>' . check_plain(t('Sin registro de envío')) . '</p>',
    ];
  }
  else {
    $build['mail'] = [
      '#theme'  => 'table',
      '#prefix' => '<h2>' . t('Correo') . '</h2>',
      '#rows'   => $mail_rows,
    ];
  }

  if (!empty($detail['can_resend'])) {
    $build['resend'] = [
      '#markup' => '<p>' . myapi_payment_receipts_admin_detail_resend_markup($receipt->id) . '</p>',
    ];
  }

  $billing_rows = myapi_payment_receipts_admin_detail_billing_rows($receipt->billing_snapshot);
  if ($billing_rows === NULL) {
    $build['billing'] = [
      '#markup' => '<h2>' . t('Datos de facturación usados') . '</h2><p>' . check_plain(t('Datos no disponibles')) . '</p>',
    ];
  }
  else {
    $build['billing'] = [
      '#theme'  => 'table',
      '#prefix' => '<h2>' . t('Datos de facturación usados') . '</h2>',
      '#rows'   => $billing_rows,
    ];
  }

  $build['related'] = [
    '#theme'  => 'table',
    '#prefix' => '<h2>' . t('Relacionados') . '</h2>',
    '#rows'   => [
      myapi_payment_receipts_admin_detail_row(t('Pago'), myapi_payment_receipts_admin_detail_payment_markup($receipt, $detail['payment'])),
      myapi_payment_receipts_admin_detail_row(t('Vivienda'), myapi_payment_receipts_admin_detail_unit_markup($detail['unit'])),
      myapi_payment_receipts_admin_detail_row(t('Usuario'), myapi_payment_receipts_admin_detail_user_markup($detail['payer'])),
    ],
  ];

  if ($detail['versions']) {
    $build['versions'] = [
      '#theme'  => 'table',
      '#prefix' => '<h2>' . t('Otras versiones de este pago') . '</h2>',
      '#header' => myapi_payment_receipts_admin_detail_version_header(),
      '#rows'   => myapi_payment_receipts_admin_detail_version_rows($detail['versions']),
    ];
  }

  return $build;
}

/**
 * Page callback of admin/content/payment-receipts/%.
 *
 * Reads only. An id that is not a positive integer, or that names no receipt,
 * is a 404.
 *
 * @param string $receipt_id
 *   The raw path argument.
 *
 * @return array|int
 *   A render array, or MENU_NOT_FOUND.
 */
function myapi_payment_receipts_admin_detail_page($receipt_id) {
  $id = myapi_calendar_positive_int($receipt_id);
  $detail = $id !== NULL ? myapi_payment_receipts_admin_detail_load($id) : NULL;
  if ($detail === NULL) {
    return MENU_NOT_FOUND;
  }

  drupal_set_title(t('Comprobante de pago @number', [
    '@number' => myapi_payment_receipt_number_label($detail['receipt']->number),
  ]));

  return myapi_payment_receipts_admin_detail_build($detail);
}

/* ---------------------------------------------------------------------------
 * Retry (SPEC 149).
 * ------------------------------------------------------------------------ */

/**
 * Page callback of admin/content/payment-receipts/%/retry.
 *
 * The confirmation form, only for a receipt that may be retried: an id that is
 * not a positive integer, names no receipt, or names one that fails
 * myapi_payment_receipt_retry_allowed(), is a 404.
 *
 * @param string $receipt_id
 *   The raw path argument.
 *
 * @return array|int
 *   The form, or MENU_NOT_FOUND.
 */
function myapi_payment_receipts_admin_retry_page($receipt_id) {
  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt_issue');

  $id = myapi_calendar_positive_int($receipt_id);
  $receipt = $id !== NULL ? myapi_payment_receipt_load($id) : FALSE;
  if (!myapi_payment_receipt_retry_allowed($receipt)) {
    return MENU_NOT_FOUND;
  }

  return drupal_get_form('myapi_payment_receipts_admin_retry_form', $receipt);
}

/**
 * Confirmation form of the retry.
 *
 * confirm_form() is Drupal core's: the question, the two buttons, the cancel
 * link back to the detail, and the POST with the form token.
 *
 * @param array $form
 * @param array $form_state
 * @param object $receipt
 *   The {myapi_payment_receipts} row.
 *
 * @return array
 */
function myapi_payment_receipts_admin_retry_form($form, &$form_state, $receipt) {
  $form['receipt_id'] = ['#type' => 'value', '#value' => (int) $receipt->id];

  $number = myapi_payment_receipt_number_label($receipt->number);

  return confirm_form(
    $form,
    t('¿Reintentar el comprobante @number?', ['@number' => $number]),
    myapi_payment_receipts_admin_detail_path($receipt->id),
    t('Se volverá a generar el PDF del comprobante @number. El número y el código de seguridad no cambian.', ['@number' => $number]),
    t('Reintentar'),
    t('Cancelar')
  );
}

/**
 * Submit handler of myapi_payment_receipts_admin_retry_form().
 *
 * Generates the PDF in this request, tells the operator what happened and
 * goes back to the detail, whatever the result.
 */
function myapi_payment_receipts_admin_retry_form_submit($form, &$form_state) {
  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt_issue');

  $receipt_id = (int) $form_state['values']['receipt_id'];
  $message = myapi_payment_receipts_admin_retry_message(myapi_payment_receipt_retry($receipt_id));

  drupal_set_message($message['text'], $message['type']);
  $form_state['redirect'] = myapi_payment_receipts_admin_detail_path($receipt_id);
}

/**
 * What the operator is told after a retry.
 *
 * @param array $outcome
 *   What myapi_payment_receipt_retry() answered: 'result' and 'error'.
 *
 * @return array
 *   ['text' => ALREADY ESCAPED markup for drupal_set_message(),
 *    'type' => 'status', 'warning' or 'error'].
 */
function myapi_payment_receipts_admin_retry_message(array $outcome) {
  $result = isset($outcome['result']) ? (string) $outcome['result'] : '';

  switch ($result) {
    case MYAPI_PAYMENT_RECEIPT_RETRY_GENERATED:
      return ['text' => check_plain(t('Comprobante generado. El correo al pagador sale en un minuto.')), 'type' => 'status'];

    case MYAPI_PAYMENT_RECEIPT_RETRY_VOIDED_GENERATED:
      return ['text' => check_plain(t('PDF del comprobante anulado generado.')), 'type' => 'status'];

    case MYAPI_PAYMENT_RECEIPT_RETRY_LOCKED:
      return ['text' => check_plain(t('El comprobante se está generando en este momento. Vuelva a abrirlo en un minuto.')), 'type' => 'warning'];

    case MYAPI_PAYMENT_RECEIPT_RETRY_NOT_NEEDED:
      return ['text' => check_plain(t('El comprobante ya no necesita reintento.')), 'type' => 'warning'];
  }

  // The technical reason is the exception message as it came: escaped here.
  $error = isset($outcome['error']) ? trim((string) $outcome['error']) : '';

  return [
    'text' => check_plain(t('No se pudo generar el comprobante:')) . ($error !== '' ? ' ' . check_plain($error) : ''),
    'type' => 'error',
  ];
}

/* ---------------------------------------------------------------------------
 * Resend of the receipt mail (SPEC 150).
 * ------------------------------------------------------------------------ */

/**
 * Page callback of admin/content/payment-receipts/%/resend.
 *
 * The form, only for a receipt whose mail may be resent: an id that is not a
 * positive integer, names no receipt, or names one that fails
 * myapi_payment_receipt_resend_allowed(), is a 404.
 *
 * @param string $receipt_id
 *   The raw path argument.
 *
 * @return array|int
 *   The form, or MENU_NOT_FOUND.
 */
function myapi_payment_receipts_admin_resend_page($receipt_id) {
  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt_issue');

  $id = myapi_calendar_positive_int($receipt_id);
  $receipt = $id !== NULL ? myapi_payment_receipt_load($id) : FALSE;
  if (!myapi_payment_receipt_resend_allowed($receipt)) {
    return MENU_NOT_FOUND;
  }

  return drupal_get_form('myapi_payment_receipts_admin_resend_form', $receipt);
}

/**
 * The resend form: one address, loaded with the one of the last send.
 *
 * @param array $form
 * @param array $form_state
 * @param object $receipt
 *   The {myapi_payment_receipts} row.
 *
 * @return array
 */
function myapi_payment_receipts_admin_resend_form($form, &$form_state, $receipt) {
  $form['receipt_id'] = ['#type' => 'value', '#value' => (int) $receipt->id];

  $form['receipt'] = [
    '#markup' => '<p>' . check_plain(t('Comprobante @number', ['@number' => myapi_payment_receipt_number_label($receipt->number)])) . '</p>',
  ];

  $form['mail'] = [
    '#type'          => 'textfield',
    '#title'         => t('Correo'),
    '#default_value' => myapi_payment_receipt_resend_default_to($receipt),
    '#required'      => TRUE,
    '#maxlength'     => 254,
    '#size'          => 60,
    '#description'   => t('Se envía el mismo correo, con el PDF del comprobante adjunto. Cambiar la dirección vale solo para este envío: los datos de facturación del comprobante no cambian.'),
  ];

  $form['actions'] = ['#type' => 'actions'];
  $form['actions']['submit'] = [
    '#type'  => 'submit',
    '#value' => t('Reenviar correo'),
  ];
  $form['actions']['cancel'] = [
    '#markup' => l(t('Cancelar'), myapi_payment_receipts_admin_detail_path($receipt->id)),
  ];

  return $form;
}

/**
 * Validation of myapi_payment_receipts_admin_resend_form(): the address must
 * be a valid e-mail. An empty one is already refused by '#required'.
 */
function myapi_payment_receipts_admin_resend_form_validate($form, &$form_state) {
  $mail = isset($form_state['values']['mail']) && is_string($form_state['values']['mail']) ? trim($form_state['values']['mail']) : '';

  if ($mail !== '' && !valid_email_address($mail)) {
    form_set_error('mail', t('El correo no es válido.'));
  }
}

/**
 * Submit handler of myapi_payment_receipts_admin_resend_form().
 *
 * Enqueues the mail, tells the operator and goes back to the detail, whatever
 * the result.
 */
function myapi_payment_receipts_admin_resend_form_submit($form, &$form_state) {
  module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt_issue');

  $receipt_id = (int) $form_state['values']['receipt_id'];
  $mail = is_string($form_state['values']['mail']) ? trim($form_state['values']['mail']) : '';

  if (myapi_payment_receipt_resend_mail($receipt_id, $mail)) {
    // t() escapes the address and wraps it in <em> through %mail.
    drupal_set_message(t('Correo en cola para %mail. Sale en un minuto.', ['%mail' => $mail]));
  }
  else {
    drupal_set_message(check_plain(t('No se pudo poner el correo en cola. Vuelva a abrir el comprobante e inténtelo de nuevo.')), 'error');
  }

  $form_state['redirect'] = myapi_payment_receipts_admin_detail_path($receipt_id);
}
