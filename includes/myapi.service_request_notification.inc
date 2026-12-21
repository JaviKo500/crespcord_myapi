<?php

/**
 * @file
 * Service request notification helpers for the myapi module (SPEC 109).
 *
 * One event: a resident creates a service request from
 * POST /api/v1/service-requests. Three channels leave from it — inbox row,
 * OneSignal push and email to every account of each notified provider — plus a
 * fourth, the detail email to the 'backend' role.
 *
 * Who gets notified depends on how the request is born, and only on that:
 * - Open (no assigned provider): every ACTIVE provider of its category, one
 *   notification per provider, because provider_id is a column of the row and
 *   not a property of the batch.
 * - Direct (field_assigned_provider set): only the awarded provider.
 *
 * The trigger hangs off the endpoint and not off hook_node_insert(), the same
 * criterion as payments (SPEC 80) and reservations (SPEC 48): a request typed
 * into node/add/service_request by an operator notifies nobody. The endpoint is
 * also where the ids are already resolved and validated, so nothing here is
 * loaded twice.
 *
 * WHAT A PROVIDER NEVER SEES: unit, requester, requester's email, description.
 * Not in the push, not in the inbox row (unit_id stays NULL), not in the email.
 * That detail belongs to GET /api/v1/service-requests/{nid}, which already
 * decides what each viewer is allowed to read.
 *
 * Since SPEC 154 the push and the inbox row carry the text in Spanish and
 * English, and the provider and resident emails follow the recipient's
 * users.language; the back-office emails stay in Spanish.
 *
 * Everything here is best-effort: no branch throws, so a failure to notify can
 * never break the 201 of the endpoint nor undo the node that was just saved.
 */

// The bundle and the "active provider" rule live in the services catalogue and
// in the query half of SPEC 83; this file states neither a second time.
module_load_include('inc', 'myapi', 'includes/myapi.services_common');
module_load_include('inc', 'myapi', 'includes/myapi.provider_query');
module_load_include('inc', 'myapi', 'includes/myapi.provider_role');

/**
 * Value stored in myapi_notifications.source_type for a service request event.
 */
define('MYAPI_NOTIFICATION_SOURCE_SERVICE_REQUEST', 'service_request');

/**
 * Notification type of the "new open request in your category" event.
 */
define('MYAPI_NOTIFICATION_TYPE_SERVICE_REQUEST_OPEN', 'service_request_open');

/**
 * Notification type of the "new request addressed to you" event.
 *
 * A separate type and not a flag on the open one, because the two read
 * differently to the provider: one is an opportunity shared with competitors,
 * the other is already theirs.
 */
define('MYAPI_NOTIFICATION_TYPE_SERVICE_REQUEST_DIRECT', 'service_request_direct');

/**
 * Deep link target the app opens from either provider notification.
 *
 * Distinct from the resident's 'service_request' target: the same nid opens a
 * different screen depending on which side of the marketplace is looking. A
 * value the app does not know yet — until it does, an unknown target must
 * degrade to opening the inbox, never break. Documented as part of the contract
 * in docs/service-request-notifications.md.
 *
 * THIS IS THE CANONICAL HOME, and the value is repeated — guarded, on both
 * sides — in resources/notification.resource.inc, which needs it to decide
 * that a provider notice is visible under any condominium scope and must not
 * load this whole include for one string. The same arrangement
 * MYAPI_ONESIGNAL_QUEUE has between myapi.module and includes/myapi.notification.inc.
 * The two definitions must move together.
 */
if (!defined('MYAPI_NOTIFICATION_DEEP_LINK_SERVICE_REQUEST_PROVIDER')) {
  define('MYAPI_NOTIFICATION_DEEP_LINK_SERVICE_REQUEST_PROVIDER', 'service_request_provider');
}

/**
 * Role that receives the detail email of every request created from the app.
 *
 * Only 'backend', as asked: building admins are deliberately out (they are in
 * for claims, SPEC 68, and widening this audience is a one-line spec of its
 * own).
 */
define('MYAPI_SERVICE_REQUEST_NOTIFY_ROLE', 'backend');

/**
 * drupal_mail() key of the heads-up sent to a notified provider's accounts.
 */
define('MYAPI_SERVICE_REQUEST_PROVIDER_MAIL_KEY', 'service_request_provider');

/**
 * drupal_mail() key of the detail sent to the back office.
 */
define('MYAPI_SERVICE_REQUEST_ADMIN_MAIL_KEY', 'service_request_admin');

/**
 * What an unresolvable value prints as, in the push and in both emails.
 *
 * A deleted category or a condominium with no title draws a dash and not an
 * empty cell: a mail with a blank line reads as a bug, a dash reads as "there
 * is nothing here".
 */
define('MYAPI_SERVICE_REQUEST_MAIL_EMPTY', '—');

/* ---------------------------------------------------------------------------
 * SPEC 110 — the offer-received notice to the resident.
 *
 * One event: a provider creates an offer on a request
 * (POST /api/v1/service-requests/{id}/offers). One channel set — inbox row,
 * push and email — goes to the resident (field_requester) of that request,
 * once per offer, first or repeat: each POST is its own event to the resident,
 * who just got a quote.
 *
 * Lives in this same file, next to the SPEC 109 constants and functions above,
 * because it is the same event domain (a service request) and the same
 * best-effort, no-throw discipline — not a second include for a variant of a
 * pattern this file already owns.
 * ------------------------------------------------------------------------ */

/**
 * Value stored in myapi_notifications.source_type for an offer-received event.
 *
 * Distinct from MYAPI_NOTIFICATION_SOURCE_SERVICE_REQUEST above: the node that
 * fired this event is the OFFER, even though the deep link the resident opens
 * is the REQUEST. source_type/source_nid describe the origin; deep_link_target/
 * deep_link_id describe the navigation, and nothing forces the two pairs to
 * agree — SPEC 109 already uses them independently for the provider notice.
 */
define('MYAPI_NOTIFICATION_SOURCE_SERVICE_OFFER', 'service_offer');

/**
 * Notification type of the "your request got a new offer" event.
 */
define('MYAPI_NOTIFICATION_TYPE_SERVICE_OFFER_RECEIVED', 'service_offer_received');

/**
 * Deep link target the app opens from the resident's offer-received notice.
 *
 * The FIRST notice of this file's domain addressed to the resident rather than
 * to a provider, hence a target of its own: there is no per-offer screen to
 * point at (SPEC 100 never built one), so this always lands on the resident's
 * own request detail — the same screen the resident already reaches from the
 * SPEC 26 unit/condominium context of their own notifications.
 */
define('MYAPI_NOTIFICATION_DEEP_LINK_SERVICE_REQUEST', 'service_request');

/**
 * drupal_mail() key of the offer-received notice sent to the resident.
 */
define('MYAPI_SERVICE_OFFER_RECEIVED_MAIL_KEY', 'service_request_offer_resident');

/* ---------------------------------------------------------------------------
 * SPEC 111 — the offer-withdrawn notice to the resident.
 *
 * One event: a provider withdraws their offer
 * (PUT /api/v1/service-offers/{id}/withdraw). Same channel set — inbox row,
 * push and email — to the resident (field_requester), reusing
 * MYAPI_NOTIFICATION_SOURCE_SERVICE_OFFER and
 * MYAPI_NOTIFICATION_DEEP_LINK_SERVICE_REQUEST from SPEC 110 unchanged.
 * ------------------------------------------------------------------------ */

/**
 * Notification type of the "your offer was withdrawn" event.
 */
define('MYAPI_NOTIFICATION_TYPE_SERVICE_OFFER_WITHDRAWN', 'service_offer_withdrawn');

/**
 * drupal_mail() key of the offer-withdrawn notice sent to the resident.
 */
define('MYAPI_SERVICE_OFFER_WITHDRAWN_MAIL_KEY', 'service_request_offer_withdrawn_resident');

/* ---------------------------------------------------------------------------
 * SPEC 112 — the offer-award notices (winner, losers, 'backend').
 *
 * One event: the resident awards an offer (PUT /api/v1/service-offers/{id}/
 * accept). Three channels — inbox row, push and email — go to the winning
 * provider (with their offer's amount) and to each losing provider whose
 * offer moves from 'sent' to 'rejected' in that same call (without revealing
 * who won or for how much), plus a fourth, email-only channel to the
 * 'backend' role. Reuses MYAPI_NOTIFICATION_SOURCE_SERVICE_OFFER and
 * MYAPI_NOTIFICATION_DEEP_LINK_SERVICE_REQUEST_PROVIDER unchanged.
 * ------------------------------------------------------------------------ */

/**
 * Notification type of the "you were selected" event sent to the winner.
 */
define('MYAPI_NOTIFICATION_TYPE_SERVICE_OFFER_ACCEPTED', 'service_offer_accepted');

/**
 * Notification type of the "another provider was selected" event sent to
 * each loser.
 */
define('MYAPI_NOTIFICATION_TYPE_SERVICE_OFFER_REJECTED', 'service_offer_rejected');

/**
 * drupal_mail() key of the award notice sent to the winning provider.
 */
define('MYAPI_SERVICE_OFFER_ACCEPTED_MAIL_KEY', 'service_request_offer_accepted_provider');

/**
 * drupal_mail() key of the award notice sent to each losing provider.
 */
define('MYAPI_SERVICE_OFFER_REJECTED_MAIL_KEY', 'service_request_offer_rejected_provider');

/**
 * drupal_mail() key of the award detail sent to the 'backend' role.
 */
define('MYAPI_SERVICE_REQUEST_AWARDED_ADMIN_MAIL_KEY', 'service_request_awarded_admin');

/**
 * Lists the ACTIVE providers that offer one category.
 *
 * The REVERSE lookup of SPEC 78, which resolves provider -> accounts and
 * account -> providers but never category -> providers: an open request knows
 * its category and has to find everybody who could answer it.
 *
 * "Active" is not restated here: myapi_provider_apply_active_conditions()
 * (SPEC 83) adds the licence join, the published condition and the expiry
 * comparison, so a published provider with an expired or missing licence is
 * dropped by the same SQL that drops it from GET /api/v1/providers. Writing the
 * WHERE by hand would be the third home of the rule the maintenance note in
 * includes/myapi.provider_query.inc exists to prevent.
 *
 * Keyed by nid, so a provider carrying the same category in two deltas of
 * field_categories (unlimited cardinality) collapses to one entry and is
 * notified once — the same reason the category counts of SPEC 79 count
 * DISTINCT n.nid.
 *
 * @param int|null $category_id
 *   Category tid of the request.
 *
 * @return array
 *   [provider_nid => trade name], possibly empty. An empty result is not an
 *   error: a category nobody serves notifies nobody.
 */
function myapi_service_request_active_providers_for_category($category_id) {
  $category_id = (int) $category_id;
  if ($category_id <= 0) {
    return [];
  }

  $query = db_select('node', 'n');
  $query->fields('n', ['nid', 'title']);
  $query->innerJoin(
    'field_data_field_categories',
    'fc',
    "fc.entity_type = 'node' AND fc.entity_id = n.nid AND fc.deleted = 0"
  );
  // The licence join ('l') plus published and not-expired, in one call.
  myapi_provider_apply_active_conditions($query, 'n');
  $query->condition('n.type', MYAPI_SERVICES_PROVIDER_TYPE);
  $query->condition('fc.field_categories_tid', $category_id);

  $providers = [];
  foreach ($query->execute() as $row) {
    $providers[(int) $row->nid] = $row->title;
  }

  return $providers;
}

/**
 * Lists the ACTIVE accounts that operate one provider.
 *
 * The field is the source of truth of who operates a provider (SPEC 78's
 * decision), so the 'proveedor' role is deliberately NOT required: an account
 * listed on field_provider_users is notified whether or not somebody remembered
 * to give it the role.
 *
 * Blocked accounts are excluded (users.status = 1) and so is the anonymous
 * user, the same two rules myapi_notification_role_uids() applies.
 *
 * @param int|null $provider_id
 *   Provider nid.
 *
 * @return array
 *   Unique uids as integers; may be empty (a provider with no account attached
 *   simply receives nothing).
 */
function myapi_service_request_provider_uids($provider_id) {
  $provider_id = (int) $provider_id;
  if ($provider_id <= 0) {
    return [];
  }

  $field = MYAPI_PROVIDER_USERS_FIELD;

  $query = db_select('field_data_' . $field, 'fpu');
  $query->fields('u', ['uid']);
  $query->innerJoin('users', 'u', 'u.uid = fpu.' . $field . '_target_id');
  $query->condition('fpu.entity_type', 'node');
  $query->condition('fpu.deleted', 0);
  $query->condition('fpu.entity_id', $provider_id);
  $query->condition('u.status', 1);
  $query->condition('u.uid', 0, '>');
  $query->distinct();

  return array_map('intval', $query->execute()->fetchCol());
}

/* ---------------------------------------------------------------------------
 * SPEC 113 — the request-cancelled notice to each affected provider and to
 * 'backend'.
 *
 * One event: the resident cancels a request
 * (PUT /api/v1/service-requests/{id}/cancel). Three channels — inbox row,
 * push and email — go to each provider whose offer was 'sent' or 'selected'
 * at that instant (no distinction between the two, and no reason revealed to
 * them), plus a fourth, email-only channel to the 'backend' role, which does
 * see the reason when the resident gave one. Reuses
 * MYAPI_NOTIFICATION_SOURCE_SERVICE_OFFER and
 * MYAPI_NOTIFICATION_DEEP_LINK_SERVICE_REQUEST_PROVIDER unchanged.
 * ------------------------------------------------------------------------ */

/**
 * Notification type of the "the request you offered on was cancelled" event.
 */
define('MYAPI_NOTIFICATION_TYPE_SERVICE_REQUEST_CANCELLED', 'service_request_cancelled');

/**
 * drupal_mail() key of the cancellation notice sent to an affected provider.
 */
define('MYAPI_SERVICE_REQUEST_CANCELLED_PROVIDER_MAIL_KEY', 'service_request_cancelled_provider');

/**
 * drupal_mail() key of the cancellation detail sent to the 'backend' role.
 */
define('MYAPI_SERVICE_REQUEST_CANCELLED_ADMIN_MAIL_KEY', 'service_request_cancelled_admin');

/* ---------------------------------------------------------------------------
 * SPEC 114 — the request-closed notice to the rated provider and to
 * 'backend'.
 *
 * One event: the resident closes their request
 * (PUT /api/v1/service-requests/{id}/close), rating the provider (forms A —
 * 'assigned'/'direct') or not (form B — 'offered', with a close reason
 * instead). When there is a rating, three channels — inbox row, push and
 * email — go to the rated provider, with the full stars and comment they
 * received, plus a fourth, email-only channel to the 'backend' role, always,
 * in either form, with the rating section or the reason section but never
 * both. Reuses MYAPI_NOTIFICATION_DEEP_LINK_SERVICE_REQUEST_PROVIDER,
 * MYAPI_NOTIFICATION_AUDIENCE_PROVIDER and MYAPI_SERVICE_REQUEST_NOTIFY_ROLE
 * unchanged.
 * ------------------------------------------------------------------------ */

/**
 * Value stored in myapi_notifications.source_type for a rating event.
 *
 * A constant of its own and not MYAPI_NOTIFICATION_SOURCE_SERVICE_OFFER
 * (SPEC 110-113's choice): a 'direct' close has no offer to point at
 * (field_assigned_offer is empty), but a rating node always exists when this
 * notice fires, in either form. Pointing source_nid at the rating covers
 * both origins ('assigned' and 'direct') without a special case.
 */
define('MYAPI_NOTIFICATION_SOURCE_SERVICE_RATING', 'service_rating');

/**
 * Notification type of the "you were rated" event sent to the provider.
 */
define('MYAPI_NOTIFICATION_TYPE_SERVICE_REQUEST_RATED', 'service_request_rated');

/**
 * drupal_mail() key of the rating notice sent to the rated provider.
 */
define('MYAPI_SERVICE_REQUEST_RATED_PROVIDER_MAIL_KEY', 'service_request_rated_provider');

/**
 * drupal_mail() key of the close detail sent to the 'backend' role.
 *
 * One key for both forms of closing, not two: closing and rating are a
 * single atomic act (SPEC 108), and one mail with a conditional body reflects
 * that act without duplicating the subject.
 */
define('MYAPI_SERVICE_REQUEST_CLOSED_ADMIN_MAIL_KEY', 'service_request_closed_admin');

/* ---------------------------------------------------------------------------
 * SPEC 121 — the awarded provider of a 'direct' hands the job back.
 *
 * ONE AUDIENCE AND ONE CHANNEL SET: the resident, who is waiting on a job that
 * is not going to happen. The provider who performed the act is not told what
 * they just did, and the 'backend' role is out of scope here — unlike the
 * cancellation of SPEC 113, which reaches both, because there the actor was the
 * resident and every provider holding a live offer had to hear about it.
 * ------------------------------------------------------------------------ */

/**
 * Inbox/push type of the rejection notice sent to the resident.
 *
 * A TYPE OF ITS OWN AND NOT MYAPI_NOTIFICATION_TYPE_SERVICE_REQUEST_CANCELLED,
 * which already exists and points the other way: that one is the resident
 * cancelling and the PROVIDER being told, with audience 'provider' and the
 * provider deep link. Reusing it would file this row under an event with the
 * opposite actor and the wrong audience.
 */
define('MYAPI_NOTIFICATION_TYPE_SERVICE_REQUEST_REJECTED', 'service_request_rejected');

/**
 * drupal_mail() key of the rejection notice sent to the resident.
 */
define('MYAPI_SERVICE_REQUEST_REJECTED_RESIDENT_MAIL_KEY', 'service_request_rejected_resident');

/* ---------------------------------------------------------------------------
 * Pure text builders.
 *
 * No database and no node loading: they receive values already resolved by the
 * orchestrator and return strings or arrays. That is what makes the four of
 * them — the two the resident never sees and the two the back office reads —
 * assertable character by character in tests/unit with no site booted.
 *
 * Two rules run through all of them:
 * - An unresolvable value prints as MYAPI_SERVICE_REQUEST_MAIL_EMPTY, never as
 *   an empty line. A deleted category or a condominium with no title must not
 *   turn a notification into a hole.
 * - The push and the inbox row carry PLAIN text (an HTML banner would show
 *   literal tags); the mail params are escaped here with check_plain(), once,
 *   because the queue drains on cron and the message must describe what was
 *   true at the instant of the trigger.
 * ------------------------------------------------------------------------ */

/**
 * Plain-text value of a resolved field, or the placeholder.
 *
 * For the push and the inbox row: no escaping, because neither is HTML.
 *
 * @param string|null $value  Already-resolved value.
 *
 * @return string  The value, or MYAPI_SERVICE_REQUEST_MAIL_EMPTY.
 */
function myapi_service_request_notification_label($value) {
  if ($value === NULL || $value === '') {
    return MYAPI_SERVICE_REQUEST_MAIL_EMPTY;
  }

  return $value;
}

/**
 * Escaped value of a resolved field, or the placeholder.
 *
 * For the two emails, whose params are enqueued already escaped.
 *
 * @param string|null $value  Already-resolved value.
 *
 * @return string  Escaped value, or MYAPI_SERVICE_REQUEST_MAIL_EMPTY.
 */
function myapi_service_request_mail_label($value) {
  if ($value === NULL || $value === '') {
    return MYAPI_SERVICE_REQUEST_MAIL_EMPTY;
  }

  return check_plain($value);
}

/**
 * One 'Label: value' line of a push body, with the label in the given
 * language (SPEC 154).
 *
 * The label is a catalogue key; the value is what somebody typed or a
 * catalogue name, and travels as stored — degraded to the dash when missing,
 * like every other value of these bodies.
 *
 * @param string $label_key
 *   Catalogue key of the label.
 * @param string|null $value
 *   Raw value of the line.
 * @param string $lang
 *   'es' (default) or 'en'.
 *
 * @return string
 *   E.g. 'Proveedor: Plomería Andina' / 'Provider: Plomería Andina'.
 */
function myapi_service_request_push_line($label_key, $value, $lang = 'es') {
  return myapi_t($label_key, [], $lang) . ': ' . myapi_service_request_notification_label($value);
}

/**
 * Human label of a timestamp, or the placeholder.
 *
 * Resolved ONCE per request and shared by the push and both emails, so the
 * three channels can never disagree about when the work is meant to start.
 * The output has no character check_plain() would touch, which is why it is
 * safe in the plain-text push and in the HTML mails alike.
 *
 * @param int|null $timestamp  Unix timestamp, or NULL/0 when the field is empty.
 *
 * @return string  'd/m/Y H:i', or MYAPI_SERVICE_REQUEST_MAIL_EMPTY.
 */
function myapi_service_request_date_label($timestamp) {
  $timestamp = (int) $timestamp;
  if ($timestamp <= 0) {
    return MYAPI_SERVICE_REQUEST_MAIL_EMPTY;
  }

  return format_date($timestamp, 'custom', 'd/m/Y H:i');
}

/**
 * Title of the push and of the inbox row sent to a provider.
 *
 * Two texts and not one with a suffix: a direct request is already theirs and
 * an open one is a race, and the provider decides whether to open the app on
 * the title alone.
 *
 * THE TRADE NAME IS NOT HERE, it is in the body: two providers of one account
 * are told apart by the 'Proveedor' line of
 * myapi_service_request_push_body(), and the title stays the same headline it
 * has always been.
 *
 * @param bool $is_direct  TRUE when the request was born with an assigned
 *   provider.
 * @param string $lang
 *   'es' (default) or 'en' (SPEC 154).
 *
 * @return string  Fixed text, in the given language.
 */
function myapi_service_request_push_title($is_direct, $lang = 'es') {
  return myapi_t($is_direct ? 'service_request_direct_push_title' : 'service_request_open_push_title', [], $lang);
}

/**
 * Body of the push and of the inbox row sent to a provider.
 *
 * The same five lines in both cases — subject, provider, category, condominium
 * and start — because what changes between an open and a direct request is who
 * is being told, not what they are told. What is deliberately NOT here: the
 * unit, the requester and the description, which no provider sees until they
 * open the detail endpoint.
 *
 * WHY THE PROVIDER IS ONE OF THE LINES. SPEC 109 fans one notice out PER
 * PROVIDER, so an account that operates two active providers of the category
 * receives two — by design, each carrying its own provider_id, because the app
 * has to know which side it is entering as. Until this line the two were
 * character for character the same notice twice, which reads as a duplicate
 * and not as "one for each of your businesses". Second line and not first: the
 * request is still the headline, and 'Proveedor' sits where the offer notice
 * of SPEC 110 already puts it.
 *
 * myapi_onesignal_truncate_body() cuts this to 200 characters for the banner;
 * the inbox keeps the whole text.
 *
 * @param string|null $title           node.title of the request.
 * @param string|null $provider_name   Trade name of the provider being told.
 * @param string|null $category        Term name of field_category.
 * @param string|null $condominium     node.title of field_condominium.
 * @param string|null $desired_start   Already formatted by
 *   myapi_service_request_date_label().
 * @param string $lang
 *   'es' (default) or 'en' (SPEC 154).
 *
 * @return string  Five lines separated by "\n".
 */
function myapi_service_request_push_body($title, $provider_name, $category, $condominium, $desired_start, $lang = 'es') {
  return implode("\n", [
    myapi_service_request_notification_label($title),
    myapi_service_request_push_line('service_label_provider', $provider_name, $lang),
    myapi_service_request_push_line('service_label_category', $category, $lang),
    myapi_service_request_push_line('service_label_condominium', $condominium, $lang),
    myapi_service_request_push_line('service_label_start', $desired_start, $lang),
  ]);
}

/**
 * Params of the heads-up email sent to a notified provider's accounts.
 *
 * The same values as the push and nothing else: the email is a copy of the
 * notice for the account that does not have the app open, not a richer version
 * of it. 'is_direct' travels because the subject depends on it, and
 * 'provider_name' because the email is fanned out per provider exactly like
 * the push — an account operating two providers of the category receives it
 * twice, and the trade name is what tells the two copies apart in an inbox
 * list. Same reasoning as myapi_service_request_push_title().
 *
 * @param int   $nid     nid of the request.
 * @param array $values  Already-resolved 'title', 'category', 'desired_start'
 *   (formatted), 'condominium', 'provider_name' and 'is_direct'.
 *
 * @return array  Escaped params for myapi_mail_format_service_request_provider().
 */
function myapi_service_request_provider_mail_params($nid, array $values) {
  $values += [
    'title'         => NULL,
    'category'      => NULL,
    'desired_start' => NULL,
    'condominium'   => NULL,
    'provider_name' => NULL,
    'is_direct'     => FALSE,
  ];

  return [
    'nid'           => (int) $nid,
    'title'         => myapi_service_request_mail_label($values['title']),
    'category'      => myapi_service_request_mail_label($values['category']),
    'desired_start' => myapi_service_request_mail_label($values['desired_start']),
    'condominium'   => myapi_service_request_mail_label($values['condominium']),
    'provider_name' => myapi_service_request_mail_label($values['provider_name']),
    'is_direct'     => (bool) $values['is_direct'],
  ];
}

/**
 * Params of the detail email sent to the 'backend' role.
 *
 * The whole request, because the back office is the one audience allowed to see
 * it: the unit, the requester, their email and the description are here and in
 * no other channel of this spec.
 *
 * 'type' is built here rather than in the formatter so the branch that says
 * "Abierta" or "Directa a {trade name}" is covered by the same pure test as the
 * rest of the lines. A direct request whose provider name did not resolve reads
 * "Directa a —": still the fact that it is direct, which is what the operator
 * triages by.
 *
 * @param int   $nid     nid of the request.
 * @param array $values  Already-resolved 'title', 'provider_name' (NULL on an
 *   open request), 'category', 'desired_start' (formatted), 'unit',
 *   'condominium', 'requester', 'requester_email', 'description' and 'created'
 *   (formatted).
 *
 * @return array  Escaped params for myapi_mail_format_service_request_admin().
 */
function myapi_service_request_admin_mail_params($nid, array $values) {
  $values += [
    'title'           => NULL,
    'provider_name'   => NULL,
    'category'        => NULL,
    'desired_start'   => NULL,
    'unit'            => NULL,
    'condominium'     => NULL,
    'requester'       => NULL,
    'requester_email' => NULL,
    'description'     => NULL,
    'created'         => NULL,
    'is_direct'       => FALSE,
  ];

  $type = $values['is_direct']
    ? 'Directa a ' . myapi_service_request_mail_label($values['provider_name'])
    : 'Abierta';

  return [
    'nid'             => (int) $nid,
    'title'           => myapi_service_request_mail_label($values['title']),
    'type'            => $type,
    'category'        => myapi_service_request_mail_label($values['category']),
    'desired_start'   => myapi_service_request_mail_label($values['desired_start']),
    'unit'            => myapi_service_request_mail_label($values['unit']),
    'condominium'     => myapi_service_request_mail_label($values['condominium']),
    'requester'       => myapi_service_request_mail_label($values['requester']),
    'requester_email' => myapi_service_request_mail_label($values['requester_email']),
    'description'     => myapi_service_request_mail_label($values['description']),
    'created'         => myapi_service_request_mail_label($values['created']),
    // Absolute so the link works from any mail client; check_plain() because
    // url() does not encode the '&' between query arguments for HTML output.
    // The node view and not the edit form: the operator reads a request before
    // touching it, unlike a payment (SPEC 80) whose next action is a status
    // change.
    'node_url'        => check_plain(url('node/' . (int) $nid, ['absolute' => TRUE])),
  ];
}

/* ---------------------------------------------------------------------------
 * SPEC 110 — pure text builders for the offer-received notice.
 *
 * Same two rules as the block above: an unresolvable value degrades to
 * MYAPI_SERVICE_REQUEST_MAIL_EMPTY rather than an empty line or a thrown
 * error, and the push/inbox text is plain while the mail params are escaped.
 * ------------------------------------------------------------------------ */

/**
 * Human text of an offer's amount, or the "quote on site" text.
 *
 * Reuses myapi_services_offer_amount_types() (SPEC 100) rather than
 * retyping its labels — rule 3 of CLAUDE.md. An 'amount_type' outside that
 * catalogue is corrupt data, not a reason to fail: it falls back to the same
 * text as 'on_site_quote'.
 *
 * @param float|string|null $amount       The offer's amount, or NULL.
 * @param string|null       $amount_type  One of myapi_services_offer_amount_types()'s
 *   keys, or NULL/anything else.
 *
 * @return string  'A presupuestar en sitio', or '{amount} ({label})'.
 */
function myapi_service_offer_amount_text($amount, $amount_type) {
  $labels = myapi_services_offer_amount_types();

  if ($amount_type === 'on_site_quote' || !isset($labels[$amount_type])) {
    return $labels['on_site_quote'];
  }

  return number_format((float) $amount, 2) . ' (' . $labels[$amount_type] . ')';
}

/**
 * Title of the push and of the inbox row sent to the resident (SPEC 110).
 *
 * @param string $lang
 *   'es' (default) or 'en' (SPEC 154).
 *
 * @return string  Fixed text, in the given language.
 */
function myapi_service_offer_push_title($lang = 'es') {
  return myapi_t('service_offer_received_push_title', [], $lang);
}

/**
 * Body of the push and of the inbox row sent to the resident (SPEC 110).
 *
 * Three lines: the request's own subject, who quoted it and what they quoted
 * — the minimum for the resident to decide whether the detail is worth
 * opening. Deliberately without the provider's free-text message, which can
 * run long and would crowd the push banner.
 *
 * @param string|null $subject        node.title of the request.
 * @param string|null $provider_name  node.title of the provider that offered.
 * @param string      $amount_text    Already built by
 *   myapi_service_offer_amount_text().
 * @param string $lang
 *   'es' (default) or 'en' (SPEC 154).
 *
 * @return string  Three lines separated by "\n".
 */
function myapi_service_offer_push_body($subject, $provider_name, $amount_text, $lang = 'es') {
  return implode("\n", [
    myapi_service_request_notification_label($subject),
    myapi_service_request_push_line('service_label_provider', $provider_name, $lang),
    myapi_service_request_push_line('service_label_amount', $amount_text, $lang),
  ]);
}

/**
 * Title of the push and of the inbox row when the quote AWARDED the job
 * (SPEC 120).
 *
 * A SECOND TITLE, NOT A SECOND NOTIFICATION. On a 'direct' the provider does
 * one thing — they price the job the resident already gave them, and that
 * prices it AND commits it — so it produces one notice, one push and one
 * email, with the text of what actually happened. Sending the SPEC 110 text
 * and then an award notice would be two alerts for one act.
 *
 * THE TITLE IS WHERE THE DIFFERENCE LIVES, and the body stays the three lines
 * of its sibling below. 'Nueva oferta recibida' is true and useless here: it
 * reads as "somebody is bidding for your job", when what happened is that the
 * job is now taken at a price. A push is read as a headline, so the headline
 * is the part that has to change.
 *
 * @param string $lang
 *   'es' (default) or 'en' (SPEC 154).
 *
 * @return string  Fixed text, in the given language.
 */
function myapi_service_offer_direct_push_title($lang = 'es') {
  return myapi_t('service_offer_received_push_title_direct', [], $lang);
}

/**
 * Body of the push and of the inbox row when the quote awarded the job
 * (SPEC 120).
 *
 * THE SAME THREE LINES AS myapi_service_offer_push_body(), plus the sentence
 * that says the job is committed. The three labelled lines are not repeated
 * from it by hand — it is called — because they are the same three facts and
 * two copies of them would drift (rule 3 of CLAUDE.md).
 *
 * The fourth line carries no amount of its own: 'Monto' above already says it,
 * and myapi_service_offer_amount_text() already resolves the 'on_site_quote'
 * case to 'A presupuestar en sitio', so the sentence reads correctly whether
 * there is a figure or not.
 *
 * @param string|null $subject        node.title of the request.
 * @param string|null $provider_name  node.title of the provider that quoted.
 * @param string      $amount_text    myapi_service_offer_amount_text()'s answer.
 * @param string $lang
 *   'es' (default) or 'en' (SPEC 154).
 *
 * @return string  Four lines separated by "\n".
 */
function myapi_service_offer_direct_push_body($subject, $provider_name, $amount_text, $lang = 'es') {
  return implode("\n", [
    myapi_service_offer_push_body($subject, $provider_name, $amount_text, $lang),
    myapi_t('service_offer_received_push_body_direct', [], $lang),
  ]);
}

/**
 * URL of the app deep link a service request's detail opens from (SPEC 110).
 *
 * Same pattern as myapi_password_reset_deep_link_base() (SPEC 07,
 * resources/auth.resource.inc): a custom 'myapp://' scheme already adopted by
 * the app, kept in a Drupal variable so it can be adjusted without a deploy.
 * A DIFFERENT variable, on purpose — see the risk note in the spec — so
 * changing the password-reset link can never change this one by accident.
 *
 * @param int $request_nid  nid of the service request.
 *
 * @return string  check_plain()'d URL, e.g. 'myapp://service-requests/128'.
 */
function myapi_service_request_app_deep_link_url($request_nid) {
  $base = variable_get('myapi_service_request_deep_link_base', 'myapp://service-requests');
  return check_plain($base . '/' . (int) $request_nid);
}

/**
 * Params of the offer-received email sent to the resident (SPEC 110).
 *
 * The one email of this file with a button: myapi_mail_service_request_offer_resident_html()
 * points it at the URL built here.
 *
 * 'direct_award' TRAVELS AS A BOOLEAN AND NOT AS TWO MAIL KEYS (SPEC 120). The
 * two emails carry the same five values, the same three lines and the same
 * button; what differs is the subject and one sentence of the intro. A second
 * key would mean a second formatter, a second HTML builder and a second branch
 * in myapi_mail(), all to say the same thing differently once.
 *
 * It is NOT escaped, unlike everything else here: it is a boolean the formatter
 * branches on and never a value that is printed.
 *
 * @param int   $nid     nid of the request (not the offer).
 * @param array $values  Already-resolved 'name' (resident's, NULL when
 *   unresolved), 'subject', 'provider_name', 'amount_text' and 'direct_award'.
 *
 * @return array  Escaped params for
 *   myapi_mail_format_service_request_offer_resident().
 */
function myapi_service_offer_resident_mail_params($nid, array $values) {
  $values += [
    'name'          => NULL,
    'subject'       => NULL,
    'provider_name' => NULL,
    'amount_text'   => NULL,
    'direct_award'  => FALSE,
  ];

  return [
    'nid'           => (int) $nid,
    'name'          => $values['name'] !== NULL ? check_plain($values['name']) : NULL,
    'subject'       => myapi_service_request_mail_label($values['subject']),
    'provider_name' => myapi_service_request_mail_label($values['provider_name']),
    'amount_text'   => myapi_service_request_mail_label($values['amount_text']),
    'direct_award'  => !empty($values['direct_award']),
    'deep_link_url' => myapi_service_request_app_deep_link_url($nid),
  ];
}

/* ---------------------------------------------------------------------------
 * SPEC 111 — pure text builders for the offer-withdrawn notice.
 *
 * Same two rules as the blocks above: an unresolvable value degrades to
 * MYAPI_SERVICE_REQUEST_MAIL_EMPTY rather than an empty line or a thrown
 * error, and the push/inbox text is plain while the mail params are escaped.
 * myapi_service_offer_amount_text() does NOT apply here: a withdrawn offer's
 * amount is no longer actionable information for the resident (see the
 * spec's decisions).
 * ------------------------------------------------------------------------ */

/**
 * Title of the push and of the inbox row sent to the resident (SPEC 111).
 *
 * @param string $lang
 *   'es' (default) or 'en' (SPEC 154).
 *
 * @return string  Fixed text, in the given language.
 */
function myapi_service_offer_withdrawn_push_title($lang = 'es') {
  return myapi_t('service_offer_withdrawn_push_title', [], $lang);
}

/**
 * Body of the push and of the inbox row sent to the resident (SPEC 111).
 *
 * Two lines: the request's own subject and who withdrew — no amount, on
 * purpose (see the spec's decisions).
 *
 * @param string|null $subject        node.title of the request.
 * @param string|null $provider_name  node.title of the provider that
 *   withdrew.
 * @param string $lang
 *   'es' (default) or 'en' (SPEC 154).
 *
 * @return string  Two lines separated by "\n".
 */
function myapi_service_offer_withdrawn_push_body($subject, $provider_name, $lang = 'es') {
  return implode("\n", [
    myapi_service_request_notification_label($subject),
    myapi_service_request_push_line('service_label_provider', $provider_name, $lang),
  ]);
}

/**
 * Params of the offer-withdrawn email sent to the resident (SPEC 111).
 *
 * Same shape as myapi_service_offer_resident_mail_params() (SPEC 110), minus
 * 'amount_text': myapi_mail_service_request_offer_withdrawn_resident_html()
 * points its button at the URL built here.
 *
 * @param int   $nid     nid of the request (not the offer).
 * @param array $values  Already-resolved 'name' (resident's, NULL when
 *   unresolved), 'subject' and 'provider_name'.
 *
 * @return array  Escaped params for
 *   myapi_mail_format_service_request_offer_withdrawn_resident().
 */
function myapi_service_offer_withdrawn_resident_mail_params($nid, array $values) {
  $values += [
    'name'          => NULL,
    'subject'       => NULL,
    'provider_name' => NULL,
  ];

  return [
    'nid'           => (int) $nid,
    'name'          => $values['name'] !== NULL ? check_plain($values['name']) : NULL,
    'subject'       => myapi_service_request_mail_label($values['subject']),
    'provider_name' => myapi_service_request_mail_label($values['provider_name']),
    'deep_link_url' => myapi_service_request_app_deep_link_url($nid),
  ];
}

/* ---------------------------------------------------------------------------
 * SPEC 112 — pure text builders for the offer-award notices.
 *
 * Same two rules as the blocks above: an unresolvable value degrades to
 * MYAPI_SERVICE_REQUEST_MAIL_EMPTY rather than an empty line or a thrown
 * error, and the push/inbox text is plain while the mail params (added in
 * Step 4, alongside the mail formatters that consume them) are escaped.
 * ------------------------------------------------------------------------ */

/**
 * Title of the push and of the inbox row sent to the winning provider.
 *
 * @param string $lang
 *   'es' (default) or 'en' (SPEC 154).
 *
 * @return string  Fixed text, in the given language.
 */
function myapi_service_offer_accepted_push_title($lang = 'es') {
  return myapi_t('service_offer_accepted_push_title', [], $lang);
}

/**
 * Body of the push and of the inbox row sent to the winning provider.
 *
 * Two lines: the request's own subject and the amount of the provider's own
 * offer, via myapi_service_offer_amount_text() (SPEC 110) — unlike the
 * withdrawn notice (SPEC 111), the offer is still live here, so the amount is
 * exactly what the winner is about to be paid, not a stale figure.
 *
 * @param string|null $subject      node.title of the request.
 * @param string      $amount_text  Already built by
 *   myapi_service_offer_amount_text().
 * @param string $lang
 *   'es' (default) or 'en' (SPEC 154).
 *
 * @return string  Two lines separated by "\n".
 */
function myapi_service_offer_accepted_push_body($subject, $amount_text, $lang = 'es') {
  return implode("\n", [
    myapi_service_request_notification_label($subject),
    myapi_service_request_push_line('service_label_amount', $amount_text, $lang),
  ]);
}

/**
 * Title of the push and of the inbox row sent to each losing provider.
 *
 * @param string $lang
 *   'es' (default) or 'en' (SPEC 154).
 *
 * @return string  Fixed text, in the given language.
 */
function myapi_service_offer_rejected_push_title($lang = 'es') {
  return myapi_t('service_offer_rejected_push_title', [], $lang);
}

/**
 * Body of the push and of the inbox row sent to each losing provider.
 *
 * One line only — the request's own subject. Deliberately WITHOUT the
 * winner's identity or amount: a competitor does not learn who won the job
 * nor for how much (the spec's decision).
 *
 * @param string|null $subject  node.title of the request.
 *
 * @return string  One line.
 */
function myapi_service_offer_rejected_push_body($subject) {
  return myapi_service_request_notification_label($subject);
}

/**
 * Params of the award email sent to the winning provider.
 *
 * No 'name' field, unlike the resident-facing emails of this file: the
 * provider emails (SPEC 109's 'service_request_provider' included) never
 * greet by name, only the resident ones do.
 *
 * @param int   $nid     nid of the request (not the offer).
 * @param array $values  Already-resolved 'subject' and 'amount_text'.
 *
 * @return array  Escaped params for
 *   myapi_mail_format_service_offer_accepted_provider().
 */
function myapi_service_offer_accepted_provider_mail_params($nid, array $values) {
  $values += [
    'subject'     => NULL,
    'amount_text' => NULL,
  ];

  return [
    'nid'         => (int) $nid,
    'subject'     => myapi_service_request_mail_label($values['subject']),
    'amount_text' => myapi_service_request_mail_label($values['amount_text']),
  ];
}

/**
 * Params of the award email sent to a losing provider.
 *
 * Deliberately without 'amount_text' or any field naming the winner: the
 * spec's rule that a competitor never learns who won or for how much applies
 * to every channel, this one included.
 *
 * @param int   $nid     nid of the request (not the offer).
 * @param array $values  Already-resolved 'subject'.
 *
 * @return array  Escaped params for
 *   myapi_mail_format_service_offer_rejected_provider().
 */
function myapi_service_offer_rejected_provider_mail_params($nid, array $values) {
  $values += [
    'subject' => NULL,
  ];

  return [
    'nid'     => (int) $nid,
    'subject' => myapi_service_request_mail_label($values['subject']),
  ];
}

/**
 * Params of the award detail email sent to the 'backend' role.
 *
 * Same button pattern as myapi_service_request_admin_mail_params() (SPEC
 * 109): absolute node URL, escaped here because url() does not encode the
 * '&' between query arguments for HTML output.
 *
 * @param int   $nid     nid of the request.
 * @param array $values  Already-resolved 'subject', 'provider_name',
 *   'amount_text', 'condominium' and 'unit'.
 *
 * @return array  Escaped params for
 *   myapi_mail_format_service_request_awarded_admin().
 */
function myapi_service_request_awarded_admin_mail_params($nid, array $values) {
  $values += [
    'subject'       => NULL,
    'provider_name' => NULL,
    'amount_text'   => NULL,
    'condominium'   => NULL,
    'unit'          => NULL,
  ];

  return [
    'nid'           => (int) $nid,
    'subject'       => myapi_service_request_mail_label($values['subject']),
    'provider_name' => myapi_service_request_mail_label($values['provider_name']),
    'amount_text'   => myapi_service_request_mail_label($values['amount_text']),
    'condominium'   => myapi_service_request_mail_label($values['condominium']),
    'unit'          => myapi_service_request_mail_label($values['unit']),
    'node_url'      => check_plain(url('node/' . (int) $nid, ['absolute' => TRUE])),
  ];
}

/* ---------------------------------------------------------------------------
 * SPEC 113 — pure text builders for the request-cancelled notice.
 *
 * Same two rules as the blocks above: an unresolvable value degrades to
 * MYAPI_SERVICE_REQUEST_MAIL_EMPTY rather than an empty line or a thrown
 * error, and the push/inbox text is plain while the mail params are escaped.
 * ------------------------------------------------------------------------ */

/**
 * Title of the push and of the inbox row sent to each affected provider.
 *
 * @param string $lang
 *   'es' (default) or 'en' (SPEC 154).
 *
 * @return string  Fixed text, in the given language.
 */
function myapi_service_request_cancelled_push_title($lang = 'es') {
  return myapi_t('service_request_cancelled_push_title', [], $lang);
}

/**
 * Body of the push and of the inbox row sent to each affected provider.
 *
 * One line only — the request's own subject. No status distinction between a
 * 'sent' offer (never chosen) and a 'selected' one (work already assigned):
 * both providers read the same text (the spec's decision). No reason either:
 * the resident's private text never reaches a provider (the spec's decision).
 *
 * @param string|null $subject  node.title of the request.
 *
 * @return string  One line.
 */
function myapi_service_request_cancelled_push_body($subject) {
  return myapi_service_request_notification_label($subject);
}

/**
 * Params of the cancellation email sent to an affected provider.
 *
 * No 'name' field, unlike the resident-facing emails of this file: the
 * provider emails never greet by name, only the resident ones do — same
 * criterion as myapi_service_offer_accepted_provider_mail_params() (SPEC
 * 112). No 'reason' either, on purpose (see the spec's decisions).
 *
 * @param int   $nid     nid of the request (not the offer).
 * @param array $values  Already-resolved 'subject'.
 *
 * @return array  Escaped params for
 *   myapi_mail_format_service_request_cancelled_provider().
 */
function myapi_service_request_cancelled_provider_mail_params($nid, array $values) {
  $values += [
    'subject' => NULL,
  ];

  return [
    'nid'     => (int) $nid,
    'subject' => myapi_service_request_mail_label($values['subject']),
  ];
}

/**
 * Params of the cancellation detail email sent to the 'backend' role.
 *
 * The one email of this event that carries the resident's reason: 'backend'
 * is internal staff, not a competitor (the spec's decision), unlike the
 * provider email above which never carries it.
 *
 * @param int   $nid     nid of the request.
 * @param array $values  Already-resolved 'subject', 'reason' (NULL when the
 *   resident gave none), 'affected_count', 'condominium' and 'unit'.
 *
 * @return array  Escaped params for
 *   myapi_mail_format_service_request_cancelled_admin().
 */
function myapi_service_request_cancelled_admin_mail_params($nid, array $values) {
  $values += [
    'subject'        => NULL,
    'reason'         => NULL,
    'affected_count' => 0,
    'condominium'    => NULL,
    'unit'           => NULL,
  ];

  return [
    'nid'            => (int) $nid,
    'subject'        => myapi_service_request_mail_label($values['subject']),
    'reason'         => myapi_service_request_mail_label($values['reason']),
    'affected_count' => myapi_service_request_mail_label((string) (int) $values['affected_count']),
    'condominium'    => myapi_service_request_mail_label($values['condominium']),
    'unit'           => myapi_service_request_mail_label($values['unit']),
    'node_url'       => check_plain(url('node/' . (int) $nid, ['absolute' => TRUE])),
  ];
}

/* ---------------------------------------------------------------------------
 * SPEC 114 — pure text builders for the request-closed / rated notice.
 *
 * Same two rules as the blocks above: an unresolvable value degrades to
 * MYAPI_SERVICE_REQUEST_MAIL_EMPTY rather than an empty line or a thrown
 * error, and the push/inbox text is plain while the mail params (added
 * alongside the orchestrator, further below) are escaped.
 * ------------------------------------------------------------------------ */

/**
 * Title of the push and of the inbox row sent to the rated provider.
 *
 * @param string $lang
 *   'es' (default) or 'en' (SPEC 154).
 *
 * @return string  Fixed text, in the given language.
 */
function myapi_service_request_rated_push_title($lang = 'es') {
  return myapi_t('service_request_rated_push_title', [], $lang);
}

/**
 * Body of the push and of the inbox row sent to the rated provider.
 *
 * Two lines: the request's own subject, and the stars with the comment
 * appended to that SAME second line — never a third — and only when there
 * was one (the spec's decision): a rating without a comment must not leave a
 * dangling " — " with nothing after it.
 *
 * @param string|null $subject  node.title of the request.
 * @param int         $stars    1-5, already validated by the endpoint.
 * @param string|null $comment  The resident's comment, or NULL/'' when there
 *   was none.
 * @param string $lang
 *   'es' (default) or 'en' (SPEC 154).
 *
 * @return string  Two lines separated by "\n".
 */
function myapi_service_request_rated_push_body($subject, $stars, $comment, $lang = 'es') {
  // One star reads '1 star' in English. Spanish keeps the plural it always
  // printed: SPEC 154 does not change a letter of the Spanish texts.
  $stars_key = ((int) $stars === 1 && $lang === 'en') ? 'service_request_rated_push_body_star' : 'service_request_rated_push_body_stars';
  $stars_line = myapi_t($stars_key, ['@stars' => (int) $stars], $lang);
  if ($comment !== NULL && $comment !== '') {
    $stars_line .= ' — ' . $comment;
  }

  return implode("\n", [
    myapi_service_request_notification_label($subject),
    $stars_line,
  ]);
}

/**
 * Params of the rating notice email sent to the rated provider's accounts.
 *
 * No 'name' field, unlike the resident-facing emails of this file: the
 * provider emails never greet by name, only the resident ones do — same
 * criterion as myapi_service_request_cancelled_provider_mail_params() (SPEC
 * 113). Stars and comment travel COMPLETE, on purpose (the spec's decision):
 * unlike a losing bidder (SPEC 112), there is no competitor to protect here —
 * this is the resident's own opinion of the provider's own work.
 *
 * @param int   $nid     nid of the request.
 * @param array $values  Already-resolved 'subject', 'stars' (1-5, NULL only
 *   when the caller has nothing to report) and 'comment' (NULL when the
 *   resident gave none).
 *
 * @return array  Escaped params for
 *   myapi_mail_format_service_request_rated_provider().
 */
function myapi_service_request_rated_provider_mail_params($nid, array $values) {
  $values += [
    'subject' => NULL,
    'stars'   => NULL,
    'comment' => NULL,
  ];

  return [
    'nid'     => (int) $nid,
    'subject' => myapi_service_request_mail_label($values['subject']),
    'stars'   => myapi_service_request_mail_label($values['stars'] !== NULL ? (string) (int) $values['stars'] : NULL),
    'comment' => myapi_service_request_mail_label($values['comment']),
  ];
}

/**
 * Params of the close detail email sent to the 'backend' role.
 *
 * Builds BOTH branches' fields every time and lets 'has_rating' decide which
 * of them myapi_mail_service_request_closed_admin_html() renders — the same
 * either/or the spec's data model states, never both lines together.
 *
 * @param int   $nid     nid of the request.
 * @param array $values  Already-resolved 'subject', 'condominium', 'unit',
 *   'has_rating' and, depending on it, either 'provider_name'/'stars'/
 *   'comment' (form A) or 'reason' (form B, NULL on form A).
 *
 * @return array  Escaped params for
 *   myapi_mail_format_service_request_closed_admin().
 */
function myapi_service_request_closed_admin_mail_params($nid, array $values) {
  $values += [
    'subject'       => NULL,
    'condominium'   => NULL,
    'unit'          => NULL,
    'has_rating'    => FALSE,
    'provider_name' => NULL,
    'stars'         => NULL,
    'comment'       => NULL,
    'reason'        => NULL,
  ];

  return [
    'nid'           => (int) $nid,
    'subject'       => myapi_service_request_mail_label($values['subject']),
    'condominium'   => myapi_service_request_mail_label($values['condominium']),
    'unit'          => myapi_service_request_mail_label($values['unit']),
    'has_rating'    => (bool) $values['has_rating'],
    'provider_name' => myapi_service_request_mail_label($values['provider_name']),
    'stars'         => myapi_service_request_mail_label($values['stars'] !== NULL ? (string) (int) $values['stars'] : NULL),
    'comment'       => myapi_service_request_mail_label($values['comment']),
    'reason'        => myapi_service_request_mail_label($values['reason']),
    // Absolute so the link works from any mail client; check_plain() because
    // url() does not encode the '&' between query arguments for HTML output.
    // Same pattern as every other admin email of this file.
    'node_url'      => check_plain(url('node/' . (int) $nid, ['absolute' => TRUE])),
  ];
}

/* ---------------------------------------------------------------------------
 * Resolution of the values the three channels share.
 *
 * Each of these runs ONCE per request, no matter how many providers are being
 * notified: the category, the condominium and the unit are properties of the
 * request, not of the recipient. Every one of them degrades to NULL rather than
 * throwing, because a deleted term or an unpublished node must cost a dash in a
 * line and never the 201 of the endpoint.
 * ------------------------------------------------------------------------ */

/**
 * Title of one node, or NULL.
 *
 * db_select() and not node_load(): three titles are needed (condominium, unit
 * and, on a direct request, the provider) and none of their bodies is, so
 * loading three full entities to read three strings would be the expensive way
 * of asking. No status condition — the back office email must still name the
 * unit of a request whose unit was unpublished a minute later.
 *
 * @param int|null $nid  Node id.
 *
 * @return string|null  The title, or NULL when the node is gone.
 */
function myapi_service_request_node_title($nid) {
  $nid = (int) $nid;
  if ($nid <= 0) {
    return NULL;
  }

  $title = db_select('node', 'n')
    ->fields('n', ['title'])
    ->condition('n.nid', $nid)
    ->execute()
    ->fetchField();

  return ($title === FALSE || $title === '') ? NULL : $title;
}

/**
 * Name of one taxonomy term, or NULL.
 *
 * @param int|null $tid  Term id.
 *
 * @return string|null  The name, or NULL when the term is gone.
 */
function myapi_service_request_term_name($tid) {
  $tid = (int) $tid;
  if ($tid <= 0) {
    return NULL;
  }

  $name = db_select('taxonomy_term_data', 'td')
    ->fields('td', ['name'])
    ->condition('td.tid', $tid)
    ->execute()
    ->fetchField();

  return ($name === FALSE || $name === '') ? NULL : $name;
}

/**
 * Email address of one account, or NULL.
 *
 * @param int|null $uid  User id.
 *
 * @return string|null  The address, or NULL when empty or the account is gone.
 */
function myapi_service_request_user_mail($uid) {
  $uid = (int) $uid;
  if ($uid <= 0) {
    return NULL;
  }

  $mail = db_select('users', 'u')
    ->fields('u', ['mail'])
    ->condition('u.uid', $uid)
    ->execute()
    ->fetchField();

  return ($mail === FALSE || $mail === '') ? NULL : $mail;
}

/**
 * Notifies the creation of a service request. THE ENTRY POINT OF THIS SPEC.
 *
 * Called from myapi_service_request_create() after node_save() and after the
 * file_usage_add() calls, so nothing here can leave a file orphaned, and never
 * from a node hook: a request typed into the back office notifies nobody.
 *
 * Order of the work, and why:
 * 1. Resolve every shared label ONCE — the category, the condominium, the unit,
 *    the requester and the dates are the same for all recipients.
 * 2. Decide the audience. A direct request goes to its awarded provider and to
 *    nobody else; an open one, to every ACTIVE provider of its category. The
 *    direct branch does NOT re-check that the provider is active:
 *    myapi_service_request_validate_provider() (SPEC 90) checked it two steps
 *    earlier in this same request, and restating the rule here would be its
 *    third home.
 * 3. One myapi_notification_create() PER PROVIDER, not one for all of them:
 *    provider_id is a column of the row, so an account operating two active
 *    providers of the category deliberately gets two rows and two pushes, one
 *    per provider (the spec's accepted consequence).
 * 4. One mail per ACCOUNT, because a mail goes to an address and not to a
 *    company.
 * 5. The back office mail last, so a failure there cannot cost the providers
 *    their notice.
 *
 * Best-effort from end to end: the whole body is wrapped, every failure lands in
 * watchdog, and none of them undoes the node or changes the 201. Three empty
 * sets are normal and not errors — a category nobody serves, a provider with no
 * account attached, and an empty 'backend' role.
 *
 * @param object $node     The just-saved 'service_request' node.
 * @param array  $context  Ids already resolved and validated by the endpoint:
 *   'unit_id', 'condominium_id', 'category_id', 'assigned_provider_id' (NULL on
 *   an open request) and 'requester_uid'.
 *
 * @return void
 */
function myapi_service_request_notify_created($node, array $context = []) {
  try {
    module_load_include('inc', 'myapi', 'includes/myapi.notification');
    module_load_include('inc', 'myapi', 'includes/myapi.mail_queue');
    module_load_include('inc', 'myapi', 'includes/myapi.user');

    $context += [
      'unit_id'              => NULL,
      'condominium_id'       => NULL,
      'category_id'          => NULL,
      'assigned_provider_id' => NULL,
      'requester_uid'        => NULL,
    ];

    $nid = (int) $node->nid;
    $is_direct = !empty($context['assigned_provider_id']);

    // The audience. Keyed by nid => trade name in both branches, so the loop
    // below does not care which of the two produced it.
    $providers = $is_direct
      ? [(int) $context['assigned_provider_id'] => myapi_service_request_node_title($context['assigned_provider_id'])]
      : myapi_service_request_active_providers_for_category($context['category_id']);

    // The shared labels, resolved once.
    $category = myapi_service_request_term_name($context['category_id']);
    $condominium = myapi_service_request_node_title($context['condominium_id']);
    $desired_start = myapi_service_request_date_label(
      isset($node->field_desired_start[LANGUAGE_NONE][0]['value'])
        ? $node->field_desired_start[LANGUAGE_NONE][0]['value']
        : NULL
    );

    // The title is shared — it is the headline of the event, the same for
    // everybody told about it. The body and the mail params are NOT: they name
    // the provider, so they are resolved inside the loop, once per notice.
    $push_title = myapi_t_each(fn($lang) => myapi_service_request_push_title($is_direct, $lang));

    foreach ($providers as $provider_id => $provider_name) {
      $uids = myapi_service_request_provider_uids($provider_id);
      if (empty($uids)) {
        continue;
      }

      $push_body = myapi_t_each(fn($lang) => myapi_service_request_push_body(
        $node->title,
        $provider_name,
        $category,
        $condominium,
        $desired_start,
        $lang
      ));

      $provider_params = myapi_service_request_provider_mail_params($nid, [
        'title'         => $node->title,
        'category'      => $category,
        'desired_start' => $desired_start,
        'condominium'   => $condominium,
        'provider_name' => $provider_name,
        'is_direct'     => $is_direct,
      ]);

      myapi_notification_create([
        'source_type'      => MYAPI_NOTIFICATION_SOURCE_SERVICE_REQUEST,
        'source_nid'       => $nid,
        'type'             => $is_direct
          ? MYAPI_NOTIFICATION_TYPE_SERVICE_REQUEST_DIRECT
          : MYAPI_NOTIFICATION_TYPE_SERVICE_REQUEST_OPEN,
        'title_i18n'       => $push_title,
        'body_i18n'        => $push_body,
        'deep_link_target' => MYAPI_NOTIFICATION_DEEP_LINK_SERVICE_REQUEST_PROVIDER,
        'deep_link_id'     => $nid,
        'condominium_id'   => $context['condominium_id'],
        // Never the unit: a provider does not learn which home asked until
        // they open the detail endpoint.
        'unit_id'          => NULL,
        'provider_id'      => (int) $provider_id,
        'audience'         => MYAPI_NOTIFICATION_AUDIENCE_PROVIDER,
        'uids'             => $uids,
      ]);

      foreach (user_load_multiple($uids) as $account) {
        myapi_mail_queue_enqueue(
          MYAPI_SERVICE_REQUEST_PROVIDER_MAIL_KEY,
          (string) $account->mail,
          myapi_mail_params_for_account($provider_params, $account)
        );
      }
    }

    myapi_service_request_enqueue_admin_mail($node, $context, [
      'category'      => $category,
      'condominium'   => $condominium,
      'desired_start' => $desired_start,
      'is_direct'     => $is_direct,
      'provider_name' => $is_direct ? reset($providers) : NULL,
    ]);
  }
  catch (Exception $e) {
    watchdog_exception('myapi', $e);
  }
}

/**
 * Enqueues the detail email of a new request to the 'backend' role.
 *
 * Split out of the orchestrator because it is the one part that resolves values
 * NO other channel uses — the unit, the requester and their address — and
 * paying those three queries for a role that may be empty would be waste: the
 * recipients are resolved first and the function returns before anything else
 * when nobody holds the role.
 *
 * Building admins are deliberately not here (they are, for claims, in SPEC 68):
 * this spec's audience is the 'backend' role and nothing else.
 *
 * @param object $node     The just-saved 'service_request' node.
 * @param array  $context  The ids handed to myapi_service_request_notify_created().
 * @param array  $labels   Already-resolved 'category', 'condominium',
 *   'desired_start' (formatted), 'is_direct' and 'provider_name'.
 *
 * @return void
 */
function myapi_service_request_enqueue_admin_mail($node, array $context, array $labels) {
  $uids = myapi_notification_role_uids(MYAPI_SERVICE_REQUEST_NOTIFY_ROLE);
  if (empty($uids)) {
    return;
  }

  $requester_uid = (int) $context['requester_uid'];
  $names = myapi_user_display_names([$requester_uid]);

  $params = myapi_service_request_admin_mail_params((int) $node->nid, [
    'title'           => $node->title,
    'provider_name'   => $labels['provider_name'],
    'category'        => $labels['category'],
    'desired_start'   => $labels['desired_start'],
    'unit'            => myapi_service_request_node_title($context['unit_id']),
    'condominium'     => $labels['condominium'],
    'requester'       => isset($names[$requester_uid]) ? $names[$requester_uid] : NULL,
    'requester_email' => myapi_service_request_user_mail($requester_uid),
    'description'     => isset($node->field_description[LANGUAGE_NONE][0]['value'])
      ? $node->field_description[LANGUAGE_NONE][0]['value']
      : NULL,
    'created'         => myapi_service_request_date_label($node->created),
    'is_direct'       => $labels['is_direct'],
  ]);

  foreach (user_load_multiple($uids) as $account) {
    myapi_mail_queue_enqueue(MYAPI_SERVICE_REQUEST_ADMIN_MAIL_KEY, (string) $account->mail, $params);
  }
}

/**
 * Notifies the resident that their request received an offer. SPEC 110'S
 * ENTRY POINT.
 *
 * Called from myapi_service_offer_create() after the offer/transition/
 * transaction writes, so nothing here can undo any of them, and never from a
 * node hook: an offer typed into the back office notifies nobody, same
 * criterion as myapi_service_request_notify_created() above.
 *
 * EVERY VALUE IN $context ARRIVES ALREADY RESOLVED — nothing here re-queries
 * the request or the provider: the endpoint already loaded both rows to run
 * its eligibility gate, and re-reading them would be the same waste
 * myapi_service_request_notify_created() avoids for its own caller.
 *
 * Fires once per POST, no matter how many offers the request already has:
 * each offer is its own event to the resident (the spec's accepted
 * consequence), unlike myapi_service_request_notify_created(), which can
 * notify many providers from one call.
 *
 * Best-effort from end to end, same discipline as the rest of this file: the
 * whole body is wrapped, a failure lands in watchdog, and none of it undoes
 * the offer, the transition or the transaction that were just saved.
 *
 * @param object $offer_node  The just-saved 'service_offer' node.
 * @param array   $context    Values already resolved by
 *   myapi_service_offer_create(): 'request_nid', 'request_title',
 *   'requester_uid', 'condominium_id', 'unit_id', 'provider_id',
 *   'provider_name', 'amount' (NULL on an 'on_site_quote'), 'amount_type' and
 *   'direct_award' — TRUE when this quote also awarded the job (SPEC 120),
 *   which picks the texts and changes nothing else.
 *
 * @return void
 */
function myapi_service_request_notify_offer_received($offer_node, array $context = []) {
  try {
    module_load_include('inc', 'myapi', 'includes/myapi.notification');
    module_load_include('inc', 'myapi', 'includes/myapi.mail_queue');
    module_load_include('inc', 'myapi', 'includes/myapi.user');

    $context += [
      'request_nid'    => NULL,
      'request_title'  => NULL,
      'requester_uid'  => NULL,
      'condominium_id' => NULL,
      'unit_id'        => NULL,
      'provider_id'    => NULL,
      'provider_name'  => NULL,
      'amount'         => NULL,
      'amount_type'    => NULL,
      'direct_award'   => FALSE,
    ];

    // A request always has a requester (a mandatory field since the request
    // was created), but the account behind it may have since been deleted —
    // the same defensive floor myapi_service_request_provider_uids() and
    // myapi_service_request_user_mail() apply elsewhere in this file.
    $requester_uid = (int) $context['requester_uid'];
    $account = $requester_uid > 0 ? user_load($requester_uid) : FALSE;
    if (!$account) {
      return;
    }

    $amount_text = myapi_service_offer_amount_text($context['amount'], $context['amount_type']);

    // SPEC 120: which of the two pairs of texts this notice carries. The TYPE
    // does not change with it — 'service_offer_received' is still what
    // happened, and the inbox groups by type — and neither does the count:
    // one act of the provider, one row, one push, one email.
    $direct_award = !empty($context['direct_award']);

    $push_title = myapi_t_each(fn($lang) => $direct_award
      ? myapi_service_offer_direct_push_title($lang)
      : myapi_service_offer_push_title($lang));
    $push_body = myapi_t_each(fn($lang) => $direct_award
      ? myapi_service_offer_direct_push_body($context['request_title'], $context['provider_name'], $amount_text, $lang)
      : myapi_service_offer_push_body($context['request_title'], $context['provider_name'], $amount_text, $lang));

    myapi_notification_create([
      'source_type'      => MYAPI_NOTIFICATION_SOURCE_SERVICE_OFFER,
      'source_nid'       => (int) $offer_node->nid,
      'type'             => MYAPI_NOTIFICATION_TYPE_SERVICE_OFFER_RECEIVED,
      'title_i18n'       => $push_title,
      'body_i18n'        => $push_body,
      'deep_link_target' => MYAPI_NOTIFICATION_DEEP_LINK_SERVICE_REQUEST,
      'deep_link_id'     => (int) $context['request_nid'],
      // Unlike the provider notice above, this is the resident's OWN request:
      // no privacy reason to withhold either id (see the spec's decisions).
      'condominium_id'   => $context['condominium_id'],
      'unit_id'          => $context['unit_id'],
      'provider_id'      => $context['provider_id'],
      'audience'         => MYAPI_NOTIFICATION_AUDIENCE_RESIDENT,
      'uids'             => [$requester_uid],
    ]);

    // Same resolution as myapi_claim_notification_row()'s requester: SPEC 54
    // profile fields first, the account's own name as the fallback, so
    // "Hola {name}" never needs the account to have filled in a profile.
    $profile = myapi_user_fetch_profile_fields($requester_uid);
    $full_name = trim((string) $profile['first_name'] . ' ' . (string) $profile['last_name']);
    $name = $full_name !== '' ? $full_name : $account->name;

    $params = myapi_service_offer_resident_mail_params($context['request_nid'], [
      'name'          => $name,
      'subject'       => $context['request_title'],
      'provider_name' => $context['provider_name'],
      'amount_text'   => $amount_text,
      'direct_award'  => $direct_award,
    ]);

    myapi_mail_queue_enqueue(MYAPI_SERVICE_OFFER_RECEIVED_MAIL_KEY, (string) $account->mail, myapi_mail_params_for_account($params, $account));
  }
  catch (Exception $e) {
    watchdog_exception('myapi', $e);
  }
}

/**
 * Notifies the resident that their offer was withdrawn. SPEC 111'S ENTRY
 * POINT.
 *
 * Called from myapi_service_offer_withdraw() right after node_save() and
 * before the 200 is assembled, so nothing here can undo it, and never from a
 * node hook: a withdrawal made from the back office notifies nobody, same
 * criterion as myapi_service_request_notify_offer_received() above.
 *
 * EVERY VALUE IN $context ARRIVES ALREADY RESOLVED — nothing here re-queries
 * the offer or the request: myapi_service_offer_withdraw() already loaded
 * both rows to run its own checks, and re-reading them would be the same
 * waste myapi_service_request_notify_offer_received() avoids for its own
 * caller.
 *
 * Fires once per withdrawal: a second withdraw attempt on the same offer is
 * rejected by SPEC 105 before this function is ever called, so it can never
 * produce a duplicate row.
 *
 * Best-effort from end to end, same discipline as the rest of this file: the
 * whole body is wrapped, a failure lands in watchdog, and none of it undoes
 * the withdrawal that was just saved.
 *
 * @param object $offer_node  The just-saved (withdrawn) 'service_offer' node.
 * @param array   $context    Values already resolved by
 *   myapi_service_offer_withdraw(): 'request_nid', 'request_title',
 *   'requester_uid', 'condominium_id', 'unit_id', 'provider_id' and
 *   'provider_name'.
 *
 * @return void
 */
function myapi_service_request_notify_offer_withdrawn($offer_node, array $context = []) {
  try {
    module_load_include('inc', 'myapi', 'includes/myapi.notification');
    module_load_include('inc', 'myapi', 'includes/myapi.mail_queue');
    module_load_include('inc', 'myapi', 'includes/myapi.user');

    $context += [
      'request_nid'    => NULL,
      'request_title'  => NULL,
      'requester_uid'  => NULL,
      'condominium_id' => NULL,
      'unit_id'        => NULL,
      'provider_id'    => NULL,
      'provider_name'  => NULL,
    ];

    // Same defensive floor as myapi_service_request_notify_offer_received():
    // a request always has a requester, but the account behind it may have
    // since been deleted.
    $requester_uid = (int) $context['requester_uid'];
    $account = $requester_uid > 0 ? user_load($requester_uid) : FALSE;
    if (!$account) {
      return;
    }

    myapi_notification_create([
      'source_type'      => MYAPI_NOTIFICATION_SOURCE_SERVICE_OFFER,
      'source_nid'       => (int) $offer_node->nid,
      'type'             => MYAPI_NOTIFICATION_TYPE_SERVICE_OFFER_WITHDRAWN,
      'title_i18n'       => myapi_t_each(fn($lang) => myapi_service_offer_withdrawn_push_title($lang)),
      'body_i18n'        => myapi_t_each(fn($lang) => myapi_service_offer_withdrawn_push_body($context['request_title'], $context['provider_name'], $lang)),
      'deep_link_target' => MYAPI_NOTIFICATION_DEEP_LINK_SERVICE_REQUEST,
      'deep_link_id'     => (int) $context['request_nid'],
      // Same reasoning as the offer-received notice: this is the resident's
      // OWN request, so no privacy reason to withhold either id.
      'condominium_id'   => $context['condominium_id'],
      'unit_id'          => $context['unit_id'],
      'provider_id'      => $context['provider_id'],
      'audience'         => MYAPI_NOTIFICATION_AUDIENCE_RESIDENT,
      'uids'             => [$requester_uid],
    ]);

    // Same resolution as myapi_service_request_notify_offer_received():
    // SPEC 54 profile fields first, the account's own name as the fallback.
    $profile = myapi_user_fetch_profile_fields($requester_uid);
    $full_name = trim((string) $profile['first_name'] . ' ' . (string) $profile['last_name']);
    $name = $full_name !== '' ? $full_name : $account->name;

    $params = myapi_service_offer_withdrawn_resident_mail_params($context['request_nid'], [
      'name'          => $name,
      'subject'       => $context['request_title'],
      'provider_name' => $context['provider_name'],
    ]);

    myapi_mail_queue_enqueue(MYAPI_SERVICE_OFFER_WITHDRAWN_MAIL_KEY, (string) $account->mail, myapi_mail_params_for_account($params, $account));
  }
  catch (Exception $e) {
    watchdog_exception('myapi', $e);
  }
}

/**
 * Notifies the award of an offer. SPEC 112'S ENTRY POINT.
 *
 * Called from myapi_service_offer_accept() right after the sweep
 * (myapi_service_offer_reject_live()) and before the 200 is assembled, so
 * nothing here can undo any of the four writes, and never from a node hook: an
 * award made from the back office notifies nobody, same criterion as the three
 * orchestrators above.
 *
 * EVERY VALUE IN $context ARRIVES ALREADY RESOLVED — nothing here re-queries
 * the request or the winning provider: myapi_service_offer_accept() already
 * loaded both rows to run its own checks. $losers is the ONE exception: it was
 * captured by the endpoint with myapi_service_offer_sent_offers_for_request()
 * BEFORE the sweep, because after it a loser that just turned 'rejected' and
 * one that already was are indistinguishable.
 *
 * No 'requester_uid' in $context, on purpose: the resident who awarded is out
 * of this spec's audience (already has the 200's own detail).
 *
 * Order of the work, and why:
 * 1. The winner — one notification, one email per account, with the amount of
 *    their own offer.
 * 2. Every loser in $losers — one notification and one email set per losing
 *    offer, never naming the winner or their amount.
 * 3. The 'backend' role last, so a failure there cannot cost the providers
 *    their notice — same ordering rule as
 *    myapi_service_request_notify_created().
 *
 * Best-effort from end to end, same discipline as the rest of this file: the
 * whole body is wrapped, a failure lands in watchdog, and none of it undoes
 * the award that was just saved.
 *
 * @param object $offer_node  The just-saved (awarded) 'service_offer' node.
 * @param array  $losers      Rows from myapi_service_offer_sent_offers_for_request(),
 *   each with 'nid', 'provider_raw' and 'provider_name'. Possibly empty.
 * @param array  $context     Values already resolved by
 *   myapi_service_offer_accept(): 'request_nid', 'request_title',
 *   'condominium_id', 'unit_id', 'provider_id' (the winner's),
 *   'provider_name' (the winner's), 'amount' and 'amount_type' (the winner's
 *   offer).
 *
 * @return void
 */
function myapi_service_request_notify_offer_accepted($offer_node, array $losers, array $context = []) {
  try {
    module_load_include('inc', 'myapi', 'includes/myapi.notification');
    module_load_include('inc', 'myapi', 'includes/myapi.mail_queue');
    module_load_include('inc', 'myapi', 'includes/myapi.user');

    $context += [
      'request_nid'    => NULL,
      'request_title'  => NULL,
      'condominium_id' => NULL,
      'unit_id'        => NULL,
      'provider_id'    => NULL,
      'provider_name'  => NULL,
      'amount'         => NULL,
      'amount_type'    => NULL,
    ];

    $request_nid = (int) $context['request_nid'];
    $amount_text = myapi_service_offer_amount_text($context['amount'], $context['amount_type']);

    // The winner.
    $winner_uids = myapi_service_request_provider_uids($context['provider_id']);
    if (!empty($winner_uids)) {
      myapi_notification_create([
        'source_type'      => MYAPI_NOTIFICATION_SOURCE_SERVICE_OFFER,
        'source_nid'       => (int) $offer_node->nid,
        'type'             => MYAPI_NOTIFICATION_TYPE_SERVICE_OFFER_ACCEPTED,
        'title_i18n'       => myapi_t_each(fn($lang) => myapi_service_offer_accepted_push_title($lang)),
        'body_i18n'        => myapi_t_each(fn($lang) => myapi_service_offer_accepted_push_body($context['request_title'], $amount_text, $lang)),
        'deep_link_target' => MYAPI_NOTIFICATION_DEEP_LINK_SERVICE_REQUEST_PROVIDER,
        'deep_link_id'     => $request_nid,
        'condominium_id'   => $context['condominium_id'],
        // Never the unit: a provider does not learn which home asked, same
        // rule as myapi_service_request_notify_created().
        'unit_id'          => NULL,
        'provider_id'      => (int) $context['provider_id'],
        'audience'         => MYAPI_NOTIFICATION_AUDIENCE_PROVIDER,
        'uids'             => $winner_uids,
      ]);

      $winner_params = myapi_service_offer_accepted_provider_mail_params($request_nid, [
        'subject'     => $context['request_title'],
        'amount_text' => $amount_text,
      ]);

      foreach (user_load_multiple($winner_uids) as $account) {
        myapi_mail_queue_enqueue(MYAPI_SERVICE_OFFER_ACCEPTED_MAIL_KEY, (string) $account->mail, myapi_mail_params_for_account($winner_params, $account));
      }
    }

    // Every loser, one notification and one email set each. An empty $losers
    // (a request with a single offer) is a silent no-op — same criterion as
    // an empty audience anywhere else in this file.
    $loser_params = myapi_service_offer_rejected_provider_mail_params($request_nid, [
      'subject' => $context['request_title'],
    ]);

    foreach ($losers as $loser) {
      $loser_provider_id = (int) $loser->provider_raw;
      $loser_uids = myapi_service_request_provider_uids($loser_provider_id);
      if (empty($loser_uids)) {
        continue;
      }

      myapi_notification_create([
        'source_type'      => MYAPI_NOTIFICATION_SOURCE_SERVICE_OFFER,
        'source_nid'       => (int) $loser->nid,
        'type'             => MYAPI_NOTIFICATION_TYPE_SERVICE_OFFER_REJECTED,
        'title_i18n'       => myapi_t_each(fn($lang) => myapi_service_offer_rejected_push_title($lang)),
        'body_i18n'        => myapi_t_each(fn($lang) => myapi_service_offer_rejected_push_body($context['request_title'])),
        'deep_link_target' => MYAPI_NOTIFICATION_DEEP_LINK_SERVICE_REQUEST_PROVIDER,
        'deep_link_id'     => $request_nid,
        'condominium_id'   => $context['condominium_id'],
        'unit_id'          => NULL,
        'provider_id'      => $loser_provider_id,
        'audience'         => MYAPI_NOTIFICATION_AUDIENCE_PROVIDER,
        'uids'             => $loser_uids,
      ]);

      foreach (user_load_multiple($loser_uids) as $account) {
        myapi_mail_queue_enqueue(MYAPI_SERVICE_OFFER_REJECTED_MAIL_KEY, (string) $account->mail, myapi_mail_params_for_account($loser_params, $account));
      }
    }

    myapi_service_request_enqueue_awarded_admin_mail($request_nid, $context, $amount_text);
  }
  catch (Exception $e) {
    watchdog_exception('myapi', $e);
  }
}

/**
 * Enqueues the award detail email of an accepted offer to the 'backend' role.
 *
 * Split out of the orchestrator for the same reason as
 * myapi_service_request_enqueue_admin_mail() (SPEC 109): it resolves values NO
 * other channel of this event uses — the condominium's and the unit's own
 * titles — and paying those two queries for a role that may be empty would be
 * waste. Push/inbox are deliberately out of scope for this audience, same
 * criterion as the SPEC 109 admin email.
 *
 * @param int    $request_nid  nid of the awarded request.
 * @param array  $context      The values handed to
 *   myapi_service_request_notify_offer_accepted(): 'request_title',
 *   'condominium_id', 'unit_id' and 'provider_name' (the winner's).
 * @param string $amount_text  Already built by myapi_service_offer_amount_text().
 *
 * @return void
 */
function myapi_service_request_enqueue_awarded_admin_mail($request_nid, array $context, $amount_text) {
  $uids = myapi_notification_role_uids(MYAPI_SERVICE_REQUEST_NOTIFY_ROLE);
  if (empty($uids)) {
    return;
  }

  $params = myapi_service_request_awarded_admin_mail_params($request_nid, [
    'subject'       => $context['request_title'],
    'provider_name' => $context['provider_name'],
    'amount_text'   => $amount_text,
    'condominium'   => myapi_service_request_node_title($context['condominium_id']),
    'unit'          => myapi_service_request_node_title($context['unit_id']),
  ]);

  foreach (user_load_multiple($uids) as $account) {
    myapi_mail_queue_enqueue(MYAPI_SERVICE_REQUEST_AWARDED_ADMIN_MAIL_KEY, (string) $account->mail, $params);
  }
}

/**
 * Notifies the cancellation of a service request. SPEC 113'S ENTRY POINT.
 *
 * Called from myapi_service_request_cancel() right after the sweep
 * (myapi_service_offer_reject_live()) and before the 200 is assembled, so
 * nothing here can undo any of the three writes, and never from a node hook:
 * a cancellation made from the back office notifies nobody, same criterion as
 * the four orchestrators above.
 *
 * EVERY VALUE IN $context ARRIVES ALREADY RESOLVED, built from $node and not
 * from $row (the endpoint's post-write detail): $row can be FALSE in the
 * degraded case SPEC 95 already contemplates (a deleted category), and this
 * notice must not depend on the HTTP response having been assembled.
 * $providers is the ONE exception: it was captured by the endpoint with
 * myapi_service_offer_live_offers_for_request() BEFORE the sweep, because
 * after it a provider whose offer just turned 'rejected' and one that
 * already was are indistinguishable.
 *
 * No 'requester_uid' in $context, on purpose: the resident who cancelled is
 * out of this spec's audience (already has the 200's own detail).
 *
 * Order of the work, and why:
 * 1. Every provider in $providers — one notification and one email set per
 *    affected offer, the same text whether the offer was 'sent' or
 *    'selected' (the spec's decision).
 * 2. The 'backend' role last, so a failure there cannot cost the providers
 *    their notice — same ordering rule as the four orchestrators above.
 *    Fires even when $providers is empty: unlike the provider loop, this
 *    channel does not depend on there being anybody to notify (the spec's
 *    decision).
 *
 * Best-effort from end to end, same discipline as the rest of this file: the
 * whole body is wrapped, a failure lands in watchdog, and none of it undoes
 * the cancellation that was just saved.
 *
 * @param object $node       The just-saved (cancelled) 'service_request'
 *   node.
 * @param array  $providers  Rows from
 *   myapi_service_offer_live_offers_for_request(), each with 'nid',
 *   'provider_raw' and 'provider_name'. Possibly empty.
 * @param array  $context    Values already resolved by
 *   myapi_service_request_cancel(): 'request_nid', 'request_title',
 *   'condominium_id', 'unit_id' and 'reason' (NULL when the resident gave
 *   none).
 *
 * @return void
 */
function myapi_service_request_notify_cancelled($node, array $providers, array $context = []) {
  try {
    module_load_include('inc', 'myapi', 'includes/myapi.notification');
    module_load_include('inc', 'myapi', 'includes/myapi.mail_queue');

    $context += [
      'request_nid'    => NULL,
      'request_title'  => NULL,
      'condominium_id' => NULL,
      'unit_id'        => NULL,
      'reason'         => NULL,
    ];

    $request_nid = (int) $context['request_nid'];

    $push_title = myapi_t_each(fn($lang) => myapi_service_request_cancelled_push_title($lang));
    $push_body = myapi_t_each(fn($lang) => myapi_service_request_cancelled_push_body($context['request_title']));

    $provider_params = myapi_service_request_cancelled_provider_mail_params($request_nid, [
      'subject' => $context['request_title'],
    ]);

    // Every affected provider, one notification and one email set each. An
    // empty $providers (a request with no live offer) is a silent no-op for
    // THIS block — same criterion as an empty audience anywhere else in this
    // file. The 'backend' email below fires regardless.
    foreach ($providers as $provider) {
      $provider_id = (int) $provider->provider_raw;
      $uids = myapi_service_request_provider_uids($provider_id);
      if (empty($uids)) {
        continue;
      }

      myapi_notification_create([
        'source_type'      => MYAPI_NOTIFICATION_SOURCE_SERVICE_OFFER,
        'source_nid'       => (int) $provider->nid,
        'type'             => MYAPI_NOTIFICATION_TYPE_SERVICE_REQUEST_CANCELLED,
        'title_i18n'       => $push_title,
        'body_i18n'        => $push_body,
        'deep_link_target' => MYAPI_NOTIFICATION_DEEP_LINK_SERVICE_REQUEST_PROVIDER,
        'deep_link_id'     => $request_nid,
        'condominium_id'   => $context['condominium_id'],
        // Never the unit: same rule as every other provider notice in this
        // file.
        'unit_id'          => NULL,
        'provider_id'      => $provider_id,
        'audience'         => MYAPI_NOTIFICATION_AUDIENCE_PROVIDER,
        'uids'             => $uids,
      ]);

      foreach (user_load_multiple($uids) as $account) {
        myapi_mail_queue_enqueue(MYAPI_SERVICE_REQUEST_CANCELLED_PROVIDER_MAIL_KEY, (string) $account->mail, myapi_mail_params_for_account($provider_params, $account));
      }
    }

    myapi_service_request_enqueue_cancelled_admin_mail($request_nid, $context, count($providers));
  }
  catch (Exception $e) {
    watchdog_exception('myapi', $e);
  }
}

/**
 * Enqueues the cancellation detail email of a cancelled request to the
 * 'backend' role.
 *
 * Split out of the orchestrator for the same reason as
 * myapi_service_request_enqueue_awarded_admin_mail() (SPEC 112): it resolves
 * values NO other channel of this event uses — the condominium's and the
 * unit's own titles — and paying those two queries for a role that may be
 * empty would be waste. Push/inbox are deliberately out of scope for this
 * audience, same criterion as the other two admin emails of this file.
 *
 * @param int   $request_nid     nid of the cancelled request.
 * @param array $context         The values handed to
 *   myapi_service_request_notify_cancelled(): 'request_title',
 *   'condominium_id', 'unit_id' and 'reason'.
 * @param int   $affected_count  count($providers) from the orchestrator.
 *
 * @return void
 */
function myapi_service_request_enqueue_cancelled_admin_mail($request_nid, array $context, $affected_count) {
  $uids = myapi_notification_role_uids(MYAPI_SERVICE_REQUEST_NOTIFY_ROLE);
  if (empty($uids)) {
    return;
  }

  $params = myapi_service_request_cancelled_admin_mail_params($request_nid, [
    'subject'        => $context['request_title'],
    'reason'         => $context['reason'],
    'affected_count' => $affected_count,
    'condominium'    => myapi_service_request_node_title($context['condominium_id']),
    'unit'           => myapi_service_request_node_title($context['unit_id']),
  ]);

  foreach (user_load_multiple($uids) as $account) {
    myapi_mail_queue_enqueue(MYAPI_SERVICE_REQUEST_CANCELLED_ADMIN_MAIL_KEY, (string) $account->mail, $params);
  }
}

/**
 * Notifies the close of a service request, rating the provider or not. SPEC
 * 114'S ENTRY POINT.
 *
 * Called from myapi_service_request_close() right after the three writes
 * (rating -> request -> transaction) and before the 200 is assembled, so
 * nothing here can undo any of them, and never from a node hook: a close made
 * from the back office notifies nobody, same criterion as the five
 * orchestrators above.
 *
 * EVERY VALUE IN $context ARRIVES ALREADY RESOLVED, built from $node and not
 * from $row (the endpoint's post-write detail): $row can be FALSE in the
 * degraded case SPEC 108 already contemplates (a deleted category), and this
 * notice must not depend on the HTTP response having been assembled — same
 * reason as myapi_service_request_notify_cancelled() (SPEC 113). $rating is
 * the ONE exception: it is what the caller already has in hand from the rating
 * write itself (step 8a), not a value this file re-derives.
 *
 * No 'requester_uid' in $context, on purpose: the resident who closed is out
 * of this spec's audience (already has the 200's own detail).
 *
 * $rating is NULL on a close with no award (form B — 'offered' with a close
 * reason) and an array on a rated close (form A — 'assigned'/'direct'), with
 * 'rating_id', 'provider_id', 'provider_name', 'stars' and 'comment'. Which
 * one it is decides everything below:
 *
 * Order of the work, and why:
 * 1. The rated provider, ONLY when $rating is not NULL — one notification and
 *    one email set, with the full stars and comment they received.
 * 2. The 'backend' role, ALWAYS, in either form — same ordering rule as the
 *    five orchestrators above (last, so a failure there cannot cost the
 *    provider its notice), but unlike the provider step, this one does not
 *    depend on $rating at all: a close with no award is still operational
 *    information for 'backend'.
 *
 * Best-effort from end to end, same discipline as the rest of this file: the
 * whole body is wrapped, a failure lands in watchdog, and none of it undoes
 * the close, the rating or the transaction that were just saved.
 *
 * @param object     $node     The just-saved (closed) 'service_request' node.
 * @param array|null $rating   NULL on a close with no award, or an array with
 *   'rating_id', 'provider_id', 'provider_name', 'stars' and 'comment' on a
 *   rated close.
 * @param array      $context  Values already resolved by
 *   myapi_service_request_close(): 'request_nid', 'request_title',
 *   'condominium_id', 'unit_id' and 'close_reason' (NULL on a rated close).
 *
 * @return void
 */
function myapi_service_request_notify_closed($node, $rating, array $context = []) {
  try {
    module_load_include('inc', 'myapi', 'includes/myapi.notification');
    module_load_include('inc', 'myapi', 'includes/myapi.mail_queue');

    $context += [
      'request_nid'    => NULL,
      'request_title'  => NULL,
      'condominium_id' => NULL,
      'unit_id'        => NULL,
      'close_reason'   => NULL,
    ];

    $request_nid = (int) $context['request_nid'];

    if ($rating !== NULL) {
      $rating += [
        'rating_id'     => NULL,
        'provider_id'   => NULL,
        'provider_name' => NULL,
        'stars'         => NULL,
        'comment'       => NULL,
      ];

      $uids = myapi_service_request_provider_uids($rating['provider_id']);
      if (!empty($uids)) {
        myapi_notification_create([
          'source_type'      => MYAPI_NOTIFICATION_SOURCE_SERVICE_RATING,
          'source_nid'       => (int) $rating['rating_id'],
          'type'             => MYAPI_NOTIFICATION_TYPE_SERVICE_REQUEST_RATED,
          'title_i18n'       => myapi_t_each(fn($lang) => myapi_service_request_rated_push_title($lang)),
          'body_i18n'        => myapi_t_each(fn($lang) => myapi_service_request_rated_push_body($context['request_title'], $rating['stars'], $rating['comment'], $lang)),
          'deep_link_target' => MYAPI_NOTIFICATION_DEEP_LINK_SERVICE_REQUEST_PROVIDER,
          'deep_link_id'     => $request_nid,
          'condominium_id'   => $context['condominium_id'],
          // Never the unit: same rule as every other provider notice in this
          // file.
          'unit_id'          => NULL,
          'provider_id'      => (int) $rating['provider_id'],
          'audience'         => MYAPI_NOTIFICATION_AUDIENCE_PROVIDER,
          'uids'             => $uids,
        ]);

        $provider_params = myapi_service_request_rated_provider_mail_params($request_nid, [
          'subject' => $context['request_title'],
          'stars'   => $rating['stars'],
          'comment' => $rating['comment'],
        ]);

        foreach (user_load_multiple($uids) as $account) {
          myapi_mail_queue_enqueue(MYAPI_SERVICE_REQUEST_RATED_PROVIDER_MAIL_KEY, (string) $account->mail, myapi_mail_params_for_account($provider_params, $account));
        }
      }
    }

    myapi_service_request_enqueue_closed_admin_mail($request_nid, $context, $rating);
  }
  catch (Exception $e) {
    watchdog_exception('myapi', $e);
  }
}

/**
 * Enqueues the close detail email of a closed request to the 'backend' role.
 *
 * Split out of the orchestrator for the same reason as
 * myapi_service_request_enqueue_cancelled_admin_mail() (SPEC 113): it resolves
 * values NO other channel of this event uses — the condominium's and the
 * unit's own titles — and paying those two queries for a role that may be
 * empty would be waste. Push/inbox are deliberately out of scope for this
 * audience, same criterion as the other three admin emails of this file.
 *
 * Fires regardless of $rating: unlike the provider step of the orchestrator,
 * this channel does not depend on there being an award (the spec's decision).
 *
 * @param int        $request_nid  nid of the closed request.
 * @param array      $context      The values handed to
 *   myapi_service_request_notify_closed(): 'request_title', 'condominium_id',
 *   'unit_id' and 'close_reason'.
 * @param array|null $rating       The same value handed to
 *   myapi_service_request_notify_closed(): NULL, or an array with
 *   'provider_name', 'stars' and 'comment'.
 *
 * @return void
 */
function myapi_service_request_enqueue_closed_admin_mail($request_nid, array $context, $rating) {
  $uids = myapi_notification_role_uids(MYAPI_SERVICE_REQUEST_NOTIFY_ROLE);
  if (empty($uids)) {
    return;
  }

  $has_rating = $rating !== NULL;

  $params = myapi_service_request_closed_admin_mail_params($request_nid, [
    'subject'       => $context['request_title'],
    'condominium'   => myapi_service_request_node_title($context['condominium_id']),
    'unit'          => myapi_service_request_node_title($context['unit_id']),
    'has_rating'    => $has_rating,
    'provider_name' => $has_rating ? $rating['provider_name'] : NULL,
    'stars'         => $has_rating ? $rating['stars'] : NULL,
    'comment'       => $has_rating ? $rating['comment'] : NULL,
    'reason'        => $has_rating ? NULL : $context['close_reason'],
  ]);

  foreach (user_load_multiple($uids) as $account) {
    myapi_mail_queue_enqueue(MYAPI_SERVICE_REQUEST_CLOSED_ADMIN_MAIL_KEY, (string) $account->mail, $params);
  }
}

/* ---------------------------------------------------------------------------
 * SPEC 121 — pure text builders for the rejection notice.
 *
 * Same two rules as every block above: an unresolvable value degrades to
 * MYAPI_SERVICE_REQUEST_MAIL_EMPTY rather than an empty line or a thrown error,
 * and the push/inbox text is plain while the mail params are escaped.
 *
 * THE REASON TRAVELS TO THE RESIDENT HERE, where SPEC 113 deliberately kept it
 * from travelling to the providers. The two are not in tension: there it was
 * the resident's private text going out to companies who had merely bid, and
 * here it is the answer to "why is my job not happening", addressed to the one
 * person entitled to it.
 * ------------------------------------------------------------------------ */

/**
 * Title of the push and of the inbox row sent to the resident (SPEC 121).
 *
 * NOT 'Solicitud cancelada', which is what SPEC 113 sends. That title is true
 * of this event too and it is the exact confusion this spec exists to avoid:
 * the resident did not cancel anything, and a headline that reads as if they
 * had is worse than no notice. The title names the actor.
 *
 * @param string $lang
 *   'es' (default) or 'en' (SPEC 154).
 *
 * @return string  Fixed text, in the given language.
 */
function myapi_service_request_rejected_push_title($lang = 'es') {
  return myapi_t('service_request_rejected_push_title', [], $lang);
}

/**
 * Body of the push and of the inbox row sent to the resident (SPEC 121).
 *
 * Three lines: the request's own subject, who handed it back, and why. THE
 * REASON IS ON THE PUSH and not only in the email, because it is the whole
 * point of the notice — a resident who reads "el proveedor canceló" and has to
 * open the app to learn whether it was a scheduling clash or a job the company
 * does not do has been told half of something.
 *
 * The reason is never empty when this fires — the endpoint's validator answers
 * 422 to an absent one — but it goes through the same label helper as every
 * other value here, so a programmatic caller cannot produce a hanging line.
 *
 * @param string|null $subject        node.title of the request.
 * @param string|null $provider_name  node.title of the provider that rejected.
 * @param string|null $reason         The reason, already validated.
 * @param string $lang
 *   'es' (default) or 'en' (SPEC 154).
 *
 * @return string  Three lines separated by "\n".
 */
function myapi_service_request_rejected_push_body($subject, $provider_name, $reason, $lang = 'es') {
  return implode("\n", [
    myapi_service_request_notification_label($subject),
    myapi_service_request_push_line('service_label_provider', $provider_name, $lang),
    myapi_service_request_push_line('notification_label_reason', $reason, $lang),
  ]);
}

/**
 * Params of the rejection email sent to the resident (SPEC 121).
 *
 * Same shape as myapi_service_offer_resident_mail_params() (SPEC 110) — the
 * resident-facing emails of this file all greet by name and all carry a button
 * — with 'reason' in place of 'amount_text'.
 *
 * @param int   $nid     nid of the request.
 * @param array $values  Already-resolved 'name' (resident's, NULL when
 *   unresolved), 'subject', 'provider_name' and 'reason'.
 *
 * @return array  Escaped params for
 *   myapi_mail_format_service_request_rejected_resident().
 */
function myapi_service_request_rejected_resident_mail_params($nid, array $values) {
  $values += [
    'name'          => NULL,
    'subject'       => NULL,
    'provider_name' => NULL,
    'reason'        => NULL,
  ];

  return [
    'nid'           => (int) $nid,
    'name'          => $values['name'] !== NULL ? check_plain($values['name']) : NULL,
    'subject'       => myapi_service_request_mail_label($values['subject']),
    'provider_name' => myapi_service_request_mail_label($values['provider_name']),
    'reason'        => myapi_service_request_mail_label($values['reason']),
    'deep_link_url' => myapi_service_request_app_deep_link_url($nid),
  ];
}

/**
 * Notifies the resident that the awarded provider handed the job back.
 * SPEC 121'S ENTRY POINT.
 *
 * Called from myapi_service_request_reject() right after the three writes and
 * before the 200 is assembled, so nothing here can undo any of them, and never
 * from a node hook: a cancellation made from the back office notifies nobody,
 * the same criterion every orchestrator of this file follows.
 *
 * EVERY VALUE IN $context ARRIVES ALREADY RESOLVED, built from $node — the
 * endpoint loaded it to write on it, so nothing here re-queries the request.
 * 'provider_name' is resolved by the endpoint too, BEFORE its writes, because
 * the timeline entry needs the very same string and resolving it twice would
 * be two queries for one fact.
 *
 * ONE AUDIENCE: the resident. See the block comment above on why the provider
 * and the 'backend' role are both out of scope here.
 *
 * Fires once per rejection: a second PUT on the same request is refused with
 * 409 before this function is ever called, so it cannot produce a duplicate
 * row.
 *
 * Best-effort from end to end, same discipline as the rest of this file: the
 * whole body is wrapped, a failure lands in watchdog, and none of it undoes the
 * rejection that was just saved.
 *
 * @param object $node     The just-saved (cancelled) 'service_request' node.
 * @param array  $context  Values already resolved by
 *   myapi_service_request_reject(): 'request_nid', 'request_title',
 *   'requester_uid', 'condominium_id', 'unit_id', 'provider_id',
 *   'provider_name' and 'reason'.
 *
 * @return void
 */
function myapi_service_request_notify_rejected($node, array $context = []) {
  try {
    module_load_include('inc', 'myapi', 'includes/myapi.notification');
    module_load_include('inc', 'myapi', 'includes/myapi.mail_queue');
    module_load_include('inc', 'myapi', 'includes/myapi.user');

    $context += [
      'request_nid'    => NULL,
      'request_title'  => NULL,
      'requester_uid'  => NULL,
      'condominium_id' => NULL,
      'unit_id'        => NULL,
      'provider_id'    => NULL,
      'provider_name'  => NULL,
      'reason'         => NULL,
    ];

    // A request always has a requester (a mandatory field since the request was
    // created), but the account behind it may have since been deleted — the
    // same defensive floor every other orchestrator of this file applies.
    $requester_uid = (int) $context['requester_uid'];
    $account = $requester_uid > 0 ? user_load($requester_uid) : FALSE;
    if (!$account) {
      return;
    }

    myapi_notification_create([
      'source_type'      => MYAPI_NOTIFICATION_SOURCE_SERVICE_REQUEST,
      'source_nid'       => (int) $context['request_nid'],
      'type'             => MYAPI_NOTIFICATION_TYPE_SERVICE_REQUEST_REJECTED,
      'title_i18n'       => myapi_t_each(fn($lang) => myapi_service_request_rejected_push_title($lang)),
      'body_i18n'        => myapi_t_each(fn($lang) => myapi_service_request_rejected_push_body(
        $context['request_title'],
        $context['provider_name'],
        $context['reason'],
        $lang
      )),
      'deep_link_target' => MYAPI_NOTIFICATION_DEEP_LINK_SERVICE_REQUEST,
      'deep_link_id'     => (int) $context['request_nid'],
      // This is the resident's OWN request, so there is no privacy reason to
      // withhold either id — the same reading SPEC 110 makes for its own
      // resident notice, and the opposite of the provider notices, which never
      // carry the unit.
      'condominium_id'   => $context['condominium_id'],
      'unit_id'          => $context['unit_id'],
      'provider_id'      => $context['provider_id'],
      'audience'         => MYAPI_NOTIFICATION_AUDIENCE_RESIDENT,
      'uids'             => [$requester_uid],
    ]);

    // Same resolution as every 'Hola {name}' of this file: SPEC 54 profile
    // fields first, the account's own name as the fallback.
    $profile = myapi_user_fetch_profile_fields($requester_uid);
    $full_name = trim((string) $profile['first_name'] . ' ' . (string) $profile['last_name']);
    $name = $full_name !== '' ? $full_name : $account->name;

    $params = myapi_service_request_rejected_resident_mail_params($context['request_nid'], [
      'name'          => $name,
      'subject'       => $context['request_title'],
      'provider_name' => $context['provider_name'],
      'reason'        => $context['reason'],
    ]);

    myapi_mail_queue_enqueue(MYAPI_SERVICE_REQUEST_REJECTED_RESIDENT_MAIL_KEY, (string) $account->mail, myapi_mail_params_for_account($params, $account));
  }
  catch (Exception $e) {
    watchdog_exception('myapi', $e);
  }
}
