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
  if (!in_array($method, ['GET'], TRUE)) {
    myapi_error('method_not_allowed', 405);
  }

  $uid = (int) myapi_auth_require_access_token()->uid;
  $unit_nid = myapi_billing_data_require_unit($uid, $unit_nid);

  if ($id === NULL && $method === 'GET') {
    myapi_billing_data_list($uid, $unit_nid);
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
