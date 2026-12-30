<?php

/**
 * @file
 * Notification inbox resource for the myapi module.
 *
 * Endpoints (all authenticated; a user only ever sees or touches its own rows):
 *   GET  /api/v1/notifications            paginated inbox + unread_count
 *   PUT  /api/v1/notifications/%/read     mark one as read (idempotent)
 *   PUT  /api/v1/notifications/read-all   mark every unread in scope as read
 */

module_load_include('inc', 'myapi', 'includes/myapi.request');
module_load_include('inc', 'myapi', 'includes/myapi.response');
module_load_include('inc', 'myapi', 'includes/myapi.i18n');
module_load_include('inc', 'myapi', 'includes/myapi.token');
module_load_include('inc', 'myapi', 'includes/myapi.auth');

/**
 * Deep link target carried by every notification addressed to a PROVIDER.
 *
 * Canonical home: includes/myapi.service_request_notification.inc, where the
 * five provider-facing triggers write it (SPEC 109, 112, 113, 114). Repeated
 * here, guarded on both sides, because this resource needs the value to decide
 * visibility — see myapi_notification_apply_scope() — and loading the whole
 * trigger include for one string would be waste. The two definitions must move
 * together.
 */
if (!defined('MYAPI_NOTIFICATION_DEEP_LINK_SERVICE_REQUEST_PROVIDER')) {
  define('MYAPI_NOTIFICATION_DEEP_LINK_SERVICE_REQUEST_PROVIDER', 'service_request_provider');
}

/**
 * Dispatcher for /api/v1/notifications. Only GET is supported.
 */
function myapi_notification_dispatch() {
  if (myapi_request_method() === 'GET') {
    myapi_notification_list();
  }
  else {
    myapi_error('method_not_allowed', 405);
  }
}

/**
 * Dispatcher for /api/v1/notifications/%/read. Only PUT is supported.
 *
 * @param mixed $id  The notification id from the route (wildcard, not validated
 *                   by Drupal; a non-numeric value casts to 0 and 404s).
 */
function myapi_notification_read_dispatch($id) {
  if (myapi_request_method() === 'PUT') {
    myapi_notification_mark_read($id);
  }
  else {
    myapi_error('method_not_allowed', 405);
  }
}

/**
 * Dispatcher for /api/v1/notifications/read-all. Only PUT is supported.
 */
function myapi_notification_read_all_dispatch() {
  if (myapi_request_method() === 'PUT') {
    myapi_notification_mark_all_read();
  }
  else {
    myapi_error('method_not_allowed', 405);
  }
}

/**
 * Handles GET /api/v1/notifications.
 *
 * Paginated list of the authenticated user's notifications, ordered
 * created DESC. Query params follow the lax criterion of the receipts endpoint:
 * invalid values fall back to the default, never a 422.
 *   - page        default 1.
 *   - limit       default 20, clamped to [1, 50]; -1 returns all, unpaginated.
 *   - unread      '1' returns only unread; anything else (or absent) returns all.
 *   - condominium optional condominium scope (see myapi_notification_apply_scope).
 *                 Absent/invalid => no scope filter, the full inbox (back-compat).
 *   - unit        optional unit scope; only honoured when condominium is present.
 */
function myapi_notification_list() {
  $auth = myapi_auth_require_access_token();
  $uid = $auth->uid;

  $page = myapi_parse_page_param();
  $limit = myapi_parse_limit_param(TRUE);

  if ($limit === -1) {
    $page = 1;
  }

  $unread_only = isset($_GET['unread']) && $_GET['unread'] === '1';

  list($condominium, $unit) = myapi_notification_scope_params();

  // Total of the current (possibly filtered) set, for pagination.
  $count_query = db_select('myapi_notifications', 'n')->condition('uid', $uid);
  if ($unread_only) {
    $count_query->condition('is_read', 0);
  }
  myapi_notification_apply_scope($count_query, $condominium, $unit);
  $total = (int) $count_query->countQuery()->execute()->fetchField();

  // Unread badge count: the user's total unread within the current scope
  // (ignoring the unread filter and pagination, but honouring condominium/unit).
  $unread_query = db_select('myapi_notifications', 'n')
    ->condition('uid', $uid)
    ->condition('is_read', 0);
  myapi_notification_apply_scope($unread_query, $condominium, $unit);
  $unread_count = (int) $unread_query->countQuery()->execute()->fetchField();

  $total_pages = $limit === -1
    ? ($total > 0 ? 1 : 0)
    : ($total > 0 ? (int) ceil($total / $limit) : 0);

  $query = db_select('myapi_notifications', 'n')
    ->fields('n', ['id', 'type', 'title', 'body', 'title_en', 'body_en', 'deep_link_target', 'deep_link_id', 'condominium_id', 'unit_id', 'provider_id', 'is_read', 'created', 'read_at'])
    ->condition('uid', $uid);
  if ($unread_only) {
    $query->condition('is_read', 0);
  }
  myapi_notification_apply_scope($query, $condominium, $unit);
  $query->orderBy('created', 'DESC');
  // Stable tie-breaker for rows sharing the same created timestamp (fan-out).
  $query->orderBy('id', 'DESC');
  if ($limit !== -1) {
    $query->range(($page - 1) * $limit, $limit);
  }
  $rows = $query->execute()->fetchAll();

  myapi_respond([
    'notifications' => array_map('myapi_notification_build_item', $rows),
    'unread_count'  => $unread_count,
    'pagination'    => [
      'total'       => $total,
      'page'        => $page,
      'limit'       => $limit,
      'total_pages' => $total_pages,
    ],
  ], 200);
}

/**
 * Handles PUT /api/v1/notifications/%/read.
 *
 * Marks the user's own notification as read. Idempotent: if it was already
 * read, responds 200 without changing read_at. A missing id or one belonging to
 * another user returns 404 (the two cases are not distinguished).
 *
 * @param mixed $id  Notification id from the route.
 */
function myapi_notification_mark_read($id) {
  $auth = myapi_auth_require_access_token();
  $uid = $auth->uid;

  // A POSITIVE INTEGER AND NOTHING ELSE (SPEC 122). The route wildcard is not
  // validated by Drupal, and a plain (int) cast reads the leading digits of a
  // string and stops — so '5abc' used to resolve to notification 5. Never a
  // hole (the uid condition below still decides whose row it is) but the same
  // sloppiness every other id of this module refuses, and the shape
  // myapi_parse_id_param() applies to a query-string id.
  if (!myapi_is_positive_int_param($id)) {
    myapi_error('notification_not_found', 404);
  }
  $id = (int) $id;

  $notification = db_select('myapi_notifications', 'n')
    ->fields('n', ['id', 'type', 'title', 'body', 'title_en', 'body_en', 'deep_link_target', 'deep_link_id', 'condominium_id', 'unit_id', 'provider_id', 'is_read', 'created', 'read_at'])
    ->condition('id', $id)
    ->condition('uid', $uid)
    ->execute()
    ->fetchObject();

  if (!$notification) {
    myapi_error('notification_not_found', 404);
  }

  if (!$notification->is_read) {
    $now = REQUEST_TIME;
    db_update('myapi_notifications')
      ->fields(['is_read' => 1, 'read_at' => $now])
      ->condition('id', $id)
      ->condition('uid', $uid)
      ->execute();
    $notification->is_read = 1;
    $notification->read_at = $now;
  }

  myapi_respond(myapi_notification_build_item($notification), 200, 'notification_marked_read');
}

/**
 * Handles PUT /api/v1/notifications/read-all.
 *
 * Marks the user's unread notifications as read and reports how many were marked
 * (0 if there were none). Takes the same optional query params as the list:
 *   - condominium optional condominium scope. Absent/invalid => every unread
 *                 notification of the user (back-compat).
 *   - unit        optional unit scope; only honoured when condominium is present.
 *
 * The scope is the one of the list, so after this call the unread_count of a
 * GET with the same params is 0 and what the user has not seen stays unread.
 */
function myapi_notification_mark_all_read() {
  $auth = myapi_auth_require_access_token();
  $uid = $auth->uid;

  list($condominium, $unit) = myapi_notification_scope_params();

  $update = db_update('myapi_notifications')
    ->fields(['is_read' => 1, 'read_at' => REQUEST_TIME])
    ->condition('uid', $uid)
    ->condition('is_read', 0);
  myapi_notification_apply_scope($update, $condominium, $unit);
  $marked = $update->execute();

  myapi_respond(['marked' => (int) $marked], 200, 'notifications_marked_read');
}

/**
 * Reads the condominium/unit scope from the query string.
 *
 * Both are lax: only a positive integer counts, anything else is treated as
 * absent. A unit is meaningless without a condominium, so it is ignored when
 * the condominium is absent.
 *
 * @return array  [condominium nid or NULL, unit nid or NULL].
 */
function myapi_notification_scope_params() {
  $condominium = myapi_parse_optional_id_param('condominium');
  $unit = $condominium !== NULL ? myapi_parse_optional_id_param('unit') : NULL;

  return [$condominium, $unit];
}

/**
 * Applies the condominium/unit scope filter to a notifications query.
 *
 * Shared by the data, total and unread-count queries and by the read-all UPDATE,
 * so the four always agree.
 * The visibility rules (a notification with no context is broader, not hidden):
 *   - A row with condominium_id NULL is always visible (global notification),
 *     regardless of the requested scope.
 *   - A row addressed to a PROVIDER is always visible too, for the same
 *     reason and a different cause — see below.
 *   - Otherwise the row must match the requested condominium, and either have no
 *     unit (unit_id NULL, visible to the whole condominium) or match the
 *     requested unit.
 *   - When no unit is requested, the unit constraint is dropped: every unit of
 *     the requested condominium (and the condominium-wide rows) is visible.
 *
 * WHY A PROVIDER NOTICE IGNORES THE SCOPE. The condominium of a provider row is
 * the condominium of the REQUEST — the resident's, never the provider's, who as
 * a rule does not live there. The scope was designed for a resident switching
 * between the condominiums they belong to, and applied to these rows it hides
 * them all: an account holding both the 'usuario' and 'proveedor' roles asks
 * for its inbox with its own condominium and receives no service notice at all,
 * while the rows sit in the table and the push already reached the phone. So a
 * provider row behaves like a row with no condominium: always visible, in the
 * page, in the total and in the badge.
 *
 * The discriminator is the deep link target and NOT provider_id: the
 * offer-received notice of SPEC 110 goes to the RESIDENT and carries a
 * provider_id too (context: which provider quoted), and that one is a
 * condominium notice like any other and must keep being scoped.
 *
 * A NULL $condominium means no scope was requested: the query is left untouched
 * and the full inbox is returned (back-compatible with callers that never send
 * the parameter).
 *
 * @param SelectQuery|UpdateQuery $query  The query to constrain, in place.
 * @param int|null    $condominium  Requested condominium nid, or NULL for none.
 * @param int|null    $unit         Requested unit nid, or NULL for none.
 */
function myapi_notification_apply_scope($query, $condominium, $unit) {
  if ($condominium === NULL) {
    return;
  }

  $in_condominium = db_and()->condition('condominium_id', $condominium);
  if ($unit !== NULL) {
    $in_condominium->condition(
      db_or()
        ->condition('unit_id', NULL, 'IS NULL')
        ->condition('unit_id', $unit)
    );
  }

  $query->condition(
    db_or()
      ->condition('condominium_id', NULL, 'IS NULL')
      ->condition('deep_link_target', MYAPI_NOTIFICATION_DEEP_LINK_SERVICE_REQUEST_PROVIDER)
      ->condition($in_condominium)
  );
}

/**
 * Maps one raw notification row into the documented response shape.
 *
 * SPEC 154: title and body follow the language of the request
 * (myapi_get_lang()). An English request reads title_en / body_en and falls
 * back to the Spanish columns when the row has no English text (a bulletin, or
 * a row older than the spec). The shape of the item does not change.
 *
 * @param object $row  One row from myapi_notifications.
 *
 * @return array  Response item.
 */
function myapi_notification_build_item($row) {
  $title = $row->title;
  $body = isset($row->body) ? $row->body : NULL;
  if (myapi_get_lang() === 'en') {
    if (isset($row->title_en) && $row->title_en !== '') {
      $title = $row->title_en;
    }
    if (isset($row->body_en)) {
      $body = $row->body_en;
    }
  }

  return [
    'id'         => (int) $row->id,
    'type'       => $row->type,
    'title'      => $title,
    // The column is nullable (a bulletin with no message stores NULL), but the
    // app reads body as a required string: an empty body travels as ''.
    'body'       => $body !== NULL ? (string) $body : '',
    'deep_link'  => [
      'target'      => $row->deep_link_target,
      'id'          => $row->deep_link_id !== NULL ? (int) $row->deep_link_id : NULL,
      'unit'        => $row->unit_id !== NULL ? (int) $row->unit_id : NULL,
      'condominium' => $row->condominium_id !== NULL ? (int) $row->condominium_id : NULL,
      // SPEC 109. The provider a notice is about, so the app knows which
      // provider to enter with. NULL on every resident notification.
      'provider'    => $row->provider_id !== NULL ? (int) $row->provider_id : NULL,
    ],
    'is_read'    => (bool) $row->is_read,
    'created_at' => (int) $row->created,
    'read_at'    => $row->read_at !== NULL ? (int) $row->read_at : NULL,
  ];
}
