<?php

/**
 * @file
 * Back-office list of the app's billing data (SPEC 152).
 *
 * Serves admin/content/billing-data — a read-only, server-rendered list of
 * {myapi_receipt_billing_data}, one row per record a user saved from the app
 * (SPEC 142), with GET filters. It is NOT an API endpoint — nothing here
 * returns the JSON envelope, and no resource under resources/ calls into it.
 * Same division of labour as includes/myapi.payment_receipts_admin.inc
 * (SPEC 146), the page it is modelled on: everything that decides something
 * is a pure helper.
 *
 * There is nothing to do on this page but look: no edit, no detail, no CSV
 * (decisions 1, 4 and 5).
 *
 * ------------------------------------------------------------------------
 * WHAT IS REUSED
 * ------------------------------------------------------------------------
 *
 * - myapi_calendar_positive_int() (includes/myapi.reservation_calendar.inc).
 * - myapi_payments_admin_effective_condominium(), _option_label() and
 *   _text_label() (includes/myapi.payments_admin.inc).
 * - myapi_payment_receipts_admin_text_filter(), _like() and _billed_to()
 *   (includes/myapi.payment_receipts_admin.inc): the same 64-character text
 *   rule, the same literal LIKE and the same 'Nombres Apellidos (documento)'
 *   as the receipts list, not a second spelling of them.
 * - The three MYAPI_RECEIPT_BILLING_DATA_STATUS_* constants
 *   (includes/myapi.payment_receipt.inc).
 */

module_load_include('inc', 'myapi', 'includes/myapi.reservation_calendar');
module_load_include('inc', 'myapi', 'includes/myapi.payments_admin');
module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');
module_load_include('inc', 'myapi', 'includes/myapi.payment_receipts_admin');

/**
 * The 'status' value that asks for every record, whatever its status.
 */
define('MYAPI_BILLING_DATA_ADMIN_STATUS_ALL', 'all');

/* ---------------------------------------------------------------------------
 * Status catalogue.
 * ------------------------------------------------------------------------ */

/**
 * The three billing data statuses and their labels.
 *
 * @return array
 *   Status key => label.
 */
function myapi_billing_data_admin_status_options() {
  return [
    MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE   => t('Activo (se usa en los comprobantes)'),
    MYAPI_RECEIPT_BILLING_DATA_STATUS_INACTIVE => t('Guardado, sin usar'),
    MYAPI_RECEIPT_BILLING_DATA_STATUS_DELETED  => t('Eliminado por el usuario'),
  ];
}

/**
 * Human label for a billing data status. An unknown key prints raw.
 *
 * @param string|null $value
 *   The stored status.
 *
 * @return string
 *   Already escaped.
 */
function myapi_billing_data_admin_status_label($value) {
  return myapi_payments_admin_text_label(
    myapi_payments_admin_option_label(myapi_billing_data_admin_status_options(), $value)
  );
}

/* ---------------------------------------------------------------------------
 * Filters.
 *
 * NOTHING HERE EVER FAILS, same as every back-office listing (SPEC 131): a
 * malformed value is "no filter", never an error page.
 * ------------------------------------------------------------------------ */

/**
 * Validates the 'status' filter.
 *
 * The one filter with a default (decision 2): without the parameter the list
 * shows the active records, the ones that will reach a receipt. 'all' is the
 * explicit way out of that default. Anything else — an unknown key, an array —
 * is treated as absent, so it gets the default too.
 *
 * @param mixed $value
 *   Raw query-string value, or NULL when the parameter is absent.
 *
 * @return string|null
 *   One of the three status keys, or NULL for no status filter.
 */
function myapi_billing_data_admin_status_filter($value) {
  if (is_scalar($value)) {
    $value = (string) $value;
    if ($value === MYAPI_BILLING_DATA_ADMIN_STATUS_ALL) {
      return NULL;
    }
    $statuses = myapi_billing_data_admin_status_options();
    if (isset($statuses[$value])) {
      return $value;
    }
  }

  return MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE;
}

/**
 * Reads and validates every GET filter of the list.
 *
 * @param array $condominium_options
 *   nid => title, from myapi_calendar_condominium_options(). A condominium
 *   outside them filters nothing.
 *
 * @return array
 *   Keys: condominium, unit, user, status. Each is the validated value or
 *   NULL for no filter.
 */
function myapi_billing_data_admin_list_filters(array $condominium_options) {
  return [
    'condominium' => myapi_payments_admin_effective_condominium(
      isset($_GET['condominium']) ? myapi_calendar_positive_int($_GET['condominium']) : NULL,
      $condominium_options
    ),
    'unit'        => isset($_GET['unit']) ? myapi_payment_receipts_admin_text_filter($_GET['unit']) : NULL,
    'user'        => isset($_GET['user']) ? myapi_payment_receipts_admin_text_filter($_GET['user']) : NULL,
    'status'      => myapi_billing_data_admin_status_filter(isset($_GET['status']) ? $_GET['status'] : NULL),
  ];
}

/* ---------------------------------------------------------------------------
 * Cells. Each answers ALREADY ESCAPED text.
 * ------------------------------------------------------------------------ */

/**
 * The user cell: the account name linked to the account, the only link of
 * the row. A deleted account is plain text.
 *
 * @param object $row
 *   Row of the list query. user_name is the joined account's name, NULL when
 *   the account no longer exists; uid is the record's own column.
 *
 * @return string
 */
function myapi_billing_data_admin_user_cell($row) {
  if ($row->user_name === NULL) {
    return check_plain(t('Usuario eliminado (#@uid)', ['@uid' => (int) $row->uid]));
  }

  return l($row->user_name, 'user/' . (int) $row->uid);
}

/**
 * The unit cell: its name field, or the node title.
 *
 * @param object $row
 *   Row of the list query. unit_id is the joined node's nid, NULL when the
 *   unit no longer exists; unit_nid is the record's own column.
 *
 * @return string
 */
function myapi_billing_data_admin_unit_cell($row) {
  if ($row->unit_id === NULL) {
    return check_plain(t('Vivienda eliminada (#@nid)', ['@nid' => (int) $row->unit_nid]));
  }

  $name = ($row->unit_name !== NULL && $row->unit_name !== '') ? $row->unit_name : $row->unit_title;

  return myapi_payments_admin_text_label($name);
}

/**
 * The contact cell: the email over the phone, a dash for the one missing.
 *
 * @param object $row
 *   Row of the list query.
 *
 * @return string
 */
function myapi_billing_data_admin_contact_cell($row) {
  return myapi_payments_admin_text_label($row->email) . '<br />' . myapi_payments_admin_text_label($row->phone);
}

/* ---------------------------------------------------------------------------
 * The table.
 * ------------------------------------------------------------------------ */

/**
 * The table header: the eight columns of SPEC 152, in order.
 *
 * @return array
 */
function myapi_billing_data_admin_table_header() {
  return [
    t('Usuario'),
    t('Condominio'),
    t('Vivienda'),
    t('Facturar a'),
    t('Contacto'),
    t('Dirección'),
    t('Estado'),
    t('Actualizado'),
  ];
}

/**
 * Builds the table body: the eight cells of SPEC 152, in header order.
 *
 * Every value was typed by a resident, so every cell is escaped here, and
 * falls back to an em dash instead of an empty cell.
 *
 * @param array $rows
 *   Rows of the list query: uid, unit_nid, first_name, last_name,
 *   document_number, email, phone, address, status and changed of the record,
 *   plus user_name, unit_id, unit_title, unit_name and condominium_title from
 *   its LEFT joins.
 *
 * @return array
 *   Ready for '#theme' => 'table'.
 */
function myapi_billing_data_admin_table_rows(array $rows) {
  $table_rows = [];

  foreach ($rows as $row) {
    $table_rows[] = [
      myapi_billing_data_admin_user_cell($row),
      myapi_payments_admin_text_label($row->condominium_title),
      myapi_billing_data_admin_unit_cell($row),
      myapi_payments_admin_text_label(myapi_payment_receipts_admin_billed_to([
        'first_name'      => (string) $row->first_name,
        'last_name'       => (string) $row->last_name,
        'document_number' => (string) $row->document_number,
      ])),
      myapi_billing_data_admin_contact_cell($row),
      myapi_payments_admin_text_label($row->address),
      myapi_billing_data_admin_status_label($row->status),
      check_plain(format_date((int) $row->changed, 'custom', 'd/m/Y H:i')),
    ];
  }

  return $table_rows;
}
