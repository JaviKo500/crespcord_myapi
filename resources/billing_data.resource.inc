<?php

/**
 * @file
 * Billing data resource for the myapi module (SPEC 142).
 *
 * Each user keeps several billing identities per unit in
 * {myapi_receipt_billing_data} and picks the one the payment receipt uses: the
 * 'active' row, which myapi_payment_receipt_billing_snapshot() reads at
 * emission. Rows belong to the user who entered them; an owner and an occupant
 * of the same unit never see each other's.
 *
 * Every method answers the same 'data': the user's full list for the unit plus
 * the profile 'defaults', because creating, activating or deleting a row
 * changes the 'active' flag of the others.
 */

module_load_include('inc', 'myapi', 'includes/myapi.request');
module_load_include('inc', 'myapi', 'includes/myapi.response');
module_load_include('inc', 'myapi', 'includes/myapi.i18n');
module_load_include('inc', 'myapi', 'includes/myapi.token');
module_load_include('inc', 'myapi', 'includes/myapi.auth');
module_load_include('inc', 'myapi', 'includes/myapi.unit_access');
module_load_include('inc', 'myapi', 'includes/myapi.user');
module_load_include('inc', 'myapi', 'includes/myapi.payment_receipt');

/**
 * Dispatcher for /api/v1/units/%/billing-data and /api/v1/units/%/billing-data/%.
 *
 * The order is the contract every endpoint keeps (EndpointContractTest): a
 * method this resource never serves is 405 before anything else; then the
 * access token (401); then the unit (403); and only then whether the method
 * fits the route, collection or item (405).
 *
 * @param mixed $unit_nid
 *   The 'vivienda' nid from the route.
 * @param mixed $id
 *   The billing data id from the route, or NULL on the collection.
 */
function myapi_billing_data_dispatch($unit_nid, $id = NULL) {
  $method = myapi_request_method();
  if (!in_array($method, ['GET', 'POST', 'PUT', 'DELETE'], TRUE)) {
    myapi_error('method_not_allowed', 405);
  }

  $uid = (int) myapi_auth_require_access_token()->uid;
  $unit_nid = myapi_billing_data_require_unit($uid, $unit_nid);

  if ($id === NULL && $method === 'GET') {
    myapi_billing_data_list($uid, $unit_nid);
  }
  elseif ($id === NULL && $method === 'POST') {
    myapi_billing_data_create($uid, $unit_nid, myapi_request_body());
  }
  elseif ($id !== NULL && $method === 'PUT') {
    myapi_billing_data_update($uid, $unit_nid, $id, myapi_request_body());
  }
  elseif ($id !== NULL && $method === 'DELETE') {
    myapi_billing_data_delete($uid, $unit_nid, $id);
  }
  else {
    myapi_error('method_not_allowed', 405);
  }
}

/**
 * Answers 403 unless the unit is one the user owns or occupies.
 *
 * The route segment must be all digits: a cast alone would read "12abc" as
 * unit 12.
 *
 * @param int $uid
 *   The authenticated user.
 * @param mixed $unit_nid
 *   The 'vivienda' nid from the route.
 *
 * @return int
 *   The unit nid, as an integer.
 */
function myapi_billing_data_require_unit($uid, $unit_nid) {
  if (!ctype_digit((string) $unit_nid) || !in_array((int) $unit_nid, array_map('intval', myapi_unit_related_nids($uid)), TRUE)) {
    myapi_error('unit_access_denied', 403);
  }

  return (int) $unit_nid;
}

/**
 * Handles GET /api/v1/units/%/billing-data.
 *
 * @param int $uid
 *   The authenticated user.
 * @param int $unit_nid
 *   The unit, already checked.
 */
function myapi_billing_data_list($uid, $unit_nid) {
  myapi_billing_data_respond_list($uid, $unit_nid);
}

/**
 * Handles POST /api/v1/units/%/billing-data.
 *
 * Takes the body as an argument because myapi_request_body() reads
 * php://input, which a unit test cannot write.
 *
 * @param int $uid
 *   The authenticated user.
 * @param int $unit_nid
 *   The unit, already checked.
 * @param mixed $body
 *   The decoded JSON body.
 */
function myapi_billing_data_create($uid, $unit_nid, $body) {
  $result = myapi_billing_data_validate($body);
  if (!$result['ok']) {
    myapi_error($result['error_code'], 422, ['@field' => $result['field']]);
  }

  // The new record is the active one (SPEC 142, decision 4): the others go
  // inactive in the same transaction, so a failed insert leaves them as they
  // were.
  $transaction = db_transaction();
  try {
    myapi_billing_data_deactivate_all($uid, $unit_nid);

    db_insert('myapi_receipt_billing_data')
      ->fields($result['values'] + [
        'uid'      => $uid,
        'unit_nid' => $unit_nid,
        'status'   => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE,
        'created'  => REQUEST_TIME,
        'changed'  => REQUEST_TIME,
      ])
      ->execute();
  }
  catch (Exception $e) {
    myapi_billing_data_write_failed($transaction, $e);
  }
  unset($transaction);

  myapi_billing_data_respond_list($uid, $unit_nid, 201, 'billing_data_created');
}

/**
 * Handles PUT /api/v1/units/%/billing-data/%.
 *
 * A partial update in place: only the keys sent change, plus 'changed'.
 * Without 'active' the status is not touched, so editing an inactive record
 * leaves it inactive (SPEC 142, decision 7). With "active": true the record
 * becomes the only active one, in the same transaction that deactivates the
 * others (decision 5).
 *
 * @param int $uid
 *   The authenticated user.
 * @param int $unit_nid
 *   The unit, already checked.
 * @param mixed $id
 *   The record id from the route.
 * @param mixed $body
 *   The decoded JSON body.
 */
function myapi_billing_data_update($uid, $unit_nid, $id, $body) {
  $record = myapi_billing_data_require_record($uid, $unit_nid, $id);

  $result = myapi_billing_data_validate($body, TRUE);
  if (!$result['ok']) {
    myapi_error($result['error_code'], 422, ['@field' => $result['field']]);
  }

  // 'changed' moves only when a column was edited: selecting a record is not
  // editing it. Activating the record that is already active changes nothing.
  $fields = $result['values'] ? $result['values'] + ['changed' => REQUEST_TIME] : [];
  $activate = $result['activate'] && $record->status !== MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE;
  if ($activate) {
    $fields['status'] = MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE;
  }

  if ($fields) {
    $transaction = db_transaction();
    try {
      if ($activate) {
        myapi_billing_data_deactivate_all($uid, $unit_nid);
      }
      db_update('myapi_receipt_billing_data')
        ->fields($fields)
        ->condition('id', (int) $record->id)
        ->execute();
    }
    catch (Exception $e) {
      myapi_billing_data_write_failed($transaction, $e);
    }
    unset($transaction);
  }

  myapi_billing_data_respond_list($uid, $unit_nid, 200, 'billing_data_updated');
}

/**
 * Handles DELETE /api/v1/units/%/billing-data/%.
 *
 * A soft delete: the row moves to 'deleted' and stays, so the receipts whose
 * billing_data_id points at it keep resolving (SPEC 142, decision 8). If it
 * was the active record, the remaining one with the highest id takes over
 * (decision 9); with none left there is no active record and the receipt falls
 * back to the profile (decision 10).
 *
 * @param int $uid
 *   The authenticated user.
 * @param int $unit_nid
 *   The unit, already checked.
 * @param mixed $id
 *   The record id from the route.
 */
function myapi_billing_data_delete($uid, $unit_nid, $id) {
  $record = myapi_billing_data_require_record($uid, $unit_nid, $id);

  $transaction = db_transaction();
  try {
    db_update('myapi_receipt_billing_data')
      ->fields(['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_DELETED])
      ->condition('id', (int) $record->id)
      ->execute();

    if ($record->status === MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE) {
      $next = db_select('myapi_receipt_billing_data', 'b')
        ->fields('b', ['id'])
        ->condition('b.uid', $uid)
        ->condition('b.unit_nid', $unit_nid)
        ->condition('b.status', MYAPI_RECEIPT_BILLING_DATA_STATUS_INACTIVE)
        ->orderBy('b.id', 'DESC')
        ->range(0, 1)
        ->execute()
        ->fetchField();

      if ($next) {
        db_update('myapi_receipt_billing_data')
          ->fields(['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE])
          ->condition('id', (int) $next)
          ->execute();
      }
    }
  }
  catch (Exception $e) {
    myapi_billing_data_write_failed($transaction, $e);
  }
  unset($transaction);

  myapi_billing_data_respond_list($uid, $unit_nid, 200, 'billing_data_deleted');
}

/**
 * Loads one of the user's records on the unit, or answers 404.
 *
 * An id that does not exist, belongs to another user or another unit, or is
 * deleted is the same 404 billing_data_not_found: the answer never reveals
 * that the id exists for someone else (SPEC 142, decision 13).
 *
 * @param int $uid
 *   The authenticated user.
 * @param int $unit_nid
 *   The unit, already checked.
 * @param mixed $id
 *   The record id from the route.
 *
 * @return object
 *   The row: id and status.
 */
function myapi_billing_data_require_record($uid, $unit_nid, $id) {
  if (!ctype_digit((string) $id) || (int) $id <= 0) {
    myapi_error('billing_data_not_found', 404);
  }

  $record = db_select('myapi_receipt_billing_data', 'b')
    ->fields('b', ['id', 'status'])
    ->condition('b.id', (int) $id)
    ->condition('b.uid', $uid)
    ->condition('b.unit_nid', $unit_nid)
    ->condition('b.status', MYAPI_RECEIPT_BILLING_DATA_STATUS_DELETED, '<>')
    ->execute()
    ->fetchObject();

  if (!$record) {
    myapi_error('billing_data_not_found', 404);
  }

  return $record;
}

/**
 * Moves the user's active record(s) for the unit to inactive.
 *
 * "Record(s)": there should be at most one, but nothing in the database
 * enforces it, so every active row goes, which also heals a pair left by a
 * race (SPEC 142, risks). Must run inside the caller's transaction.
 *
 * 'changed' is left alone: it tells the user when they last edited the
 * record, and selecting another one is not an edit of this one.
 *
 * @param int $uid
 *   The user.
 * @param int $unit_nid
 *   The unit.
 */
function myapi_billing_data_deactivate_all($uid, $unit_nid) {
  db_update('myapi_receipt_billing_data')
    ->fields(['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_INACTIVE])
    ->condition('uid', $uid)
    ->condition('unit_nid', $unit_nid)
    ->condition('status', MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE)
    ->execute();
}

/**
 * Rolls back a failed write, logs it and answers 500 server_error.
 *
 * @param object $transaction
 *   The open transaction.
 * @param Exception $e
 *   What the write threw.
 */
function myapi_billing_data_write_failed($transaction, Exception $e) {
  $transaction->rollback();
  watchdog_exception('myapi', $e, 'Billing data write failed: %message', ['%message' => $e->getMessage()]);
  myapi_error('server_error', 500);
}

/**
 * Validates a billing data body.
 *
 * Stops at the first error, in the order of the rules table of SPEC 142. A key
 * outside the six is invalid_field: on POST that includes 'active', because a
 * new record is always the active one.
 *
 * On POST ($partial FALSE) every key is required. On PUT ($partial TRUE) every
 * key is optional, but at least one must arrive: a body with none is
 * invalid_field 'body'. PUT also takes 'active', which must be exactly TRUE.
 *
 * @param mixed $body
 *   The decoded JSON body.
 * @param bool $partial
 *   TRUE for PUT.
 *
 * @return array
 *   ['ok' => TRUE, 'values' => [column => trimmed value], 'activate' => bool]
 *   or ['ok' => FALSE, 'error_code' => string, 'field' => string].
 */
function myapi_billing_data_validate($body, $partial = FALSE) {
  if (!is_array($body) || ($partial && $body === [])) {
    return ['ok' => FALSE, 'error_code' => 'invalid_field', 'field' => 'body'];
  }

  $validators = myapi_billing_data_validators();

  foreach (array_keys($body) as $key) {
    if (!isset($validators[$key]) && !($partial && $key === 'active')) {
      return ['ok' => FALSE, 'error_code' => 'invalid_field', 'field' => (string) $key];
    }
  }

  $values = [];
  foreach ($validators as $key => $validator) {
    if (!array_key_exists($key, $body)) {
      if ($partial) {
        continue;
      }
      return ['ok' => FALSE, 'error_code' => 'missing_field', 'field' => $key];
    }
    $result = $validator($body[$key]);
    if (!$result['ok']) {
      return ['ok' => FALSE, 'error_code' => $result['error_code'], 'field' => $key];
    }
    $values[$key] = $result['value'];
  }

  // Last in the rules table. Only the boolean true: false would leave the user
  // with records and none selected (SPEC 142, decision 6), and "true" or 1 are
  // not a boolean.
  $activate = FALSE;
  if ($partial && array_key_exists('active', $body)) {
    if ($body['active'] !== TRUE) {
      return ['ok' => FALSE, 'error_code' => 'invalid_field', 'field' => 'active'];
    }
    $activate = TRUE;
  }

  return ['ok' => TRUE, 'values' => $values, 'activate' => $activate];
}

/**
 * The editable keys, in the order they are validated, and their rule.
 *
 * @return callable[]
 *   Key => validator returning ['ok', 'value'] or ['ok', 'error_code'].
 */
function myapi_billing_data_validators() {
  return [
    'first_name'      => 'myapi_validate_person_name',
    'last_name'       => 'myapi_validate_person_name',
    'document_number' => 'myapi_validate_document_number',
    'email'           => 'myapi_billing_data_validate_email',
    'address'         => function ($value) {
      return myapi_validate_plain_text($value, 255);
    },
    'phone'           => 'myapi_validate_phone',
  ];
}

/**
 * Validates the billing email: 1 to 254 characters and valid_email_address().
 *
 * @param mixed $value
 *   Raw value from the decoded body.
 *
 * @return array
 *   ['ok' => TRUE, 'value' => string] with the trimmed value, or
 *   ['ok' => FALSE, 'error_code' => string].
 */
function myapi_billing_data_validate_email($value) {
  if (!is_string($value)) {
    return ['ok' => FALSE, 'error_code' => 'invalid_field'];
  }
  $value = trim($value);
  if (drupal_strlen($value) < 1) {
    return ['ok' => FALSE, 'error_code' => 'field_too_short'];
  }
  if (drupal_strlen($value) > 254) {
    return ['ok' => FALSE, 'error_code' => 'field_too_long'];
  }
  if (!valid_email_address($value)) {
    return ['ok' => FALSE, 'error_code' => 'invalid_field'];
  }
  return ['ok' => TRUE, 'value' => $value];
}

/**
 * Answers the user's list for the unit plus the profile defaults.
 *
 * The one response of this resource, shared by the four methods.
 *
 * @param int $uid
 *   The authenticated user.
 * @param int $unit_nid
 *   The unit.
 * @param int $status
 *   HTTP status.
 * @param string|null $message_key
 *   Optional catalogue key for the success message.
 */
function myapi_billing_data_respond_list($uid, $unit_nid, $status = 200, $message_key = NULL) {
  $rows = db_select('myapi_receipt_billing_data', 'b')
    ->fields('b', ['id', 'first_name', 'last_name', 'document_number', 'email', 'address', 'phone', 'status', 'created', 'changed'])
    ->condition('b.uid', $uid)
    ->condition('b.unit_nid', $unit_nid)
    ->condition('b.status', MYAPI_RECEIPT_BILLING_DATA_STATUS_DELETED, '<>')
    ->orderBy('b.id', 'DESC')
    ->execute()
    ->fetchAll();

  myapi_respond([
    'items'    => array_map('myapi_billing_data_build_item', $rows),
    'defaults' => myapi_payment_receipt_profile_billing($uid),
  ], $status, $message_key);
}

/**
 * Maps one {myapi_receipt_billing_data} row to the 'billing_data' object.
 *
 * uid and unit_nid are not exposed: the token and the route fix them.
 *
 * @param object $row
 *   The row.
 *
 * @return array
 *   The ten keys of the object.
 */
function myapi_billing_data_build_item($row) {
  return [
    'id'              => (int) $row->id,
    'first_name'      => (string) $row->first_name,
    'last_name'       => (string) $row->last_name,
    'document_number' => (string) $row->document_number,
    'email'           => (string) $row->email,
    'address'         => (string) $row->address,
    'phone'           => (string) $row->phone,
    'active'          => $row->status === MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE,
    'created'         => format_date((int) $row->created, 'custom', 'Y-m-d\TH:i:s'),
    'changed'         => format_date((int) $row->changed, 'custom', 'Y-m-d\TH:i:s'),
  ];
}
