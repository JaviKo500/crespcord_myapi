<?php

/**
 * @file
 * Flood protection helpers for the myapi module.
 *
 * Wraps Drupal 7's Flood API so resource files never call it directly.
 * Thresholds and windows are read from Drupal variables, allowing runtime
 * adjustment via variable_set() without a cache clear.
 */

/**
 * Checks whether a flood event is still allowed for a given identifier.
 *
 * Reads the limit and window from Drupal variables and evaluates them against
 * Drupal's flood_is_allowed(), without touching HTTP output. Callers that need
 * to stop execution with a 429 response should use myapi_flood_check() instead;
 * this variant exists for callers (e.g. the password reset web page) that need
 * to react to the flood limit themselves.
 *
 * @param string $event       Flood event name (e.g. 'myapi_login_ip').
 * @param string $identifier  Value that identifies the subject (IP or username).
 * @param string $limit_var   Drupal variable name holding the max attempts.
 * @param string $window_var  Drupal variable name holding the window in seconds.
 *
 * @return bool  TRUE if the event is still allowed, FALSE if the limit was reached.
 */
function myapi_flood_is_allowed($event, $identifier, $limit_var, $window_var) {
  // Default values mirror the spec. variable_get() uses them when the variable
  // has never been set in the database via variable_set().
  static $limit_defaults = [
    'myapi_flood_login_user_limit'       => 5,
    'myapi_flood_login_ip_limit'         => 20,
    'myapi_flood_refresh_ip_limit'       => 10,
    'myapi_flood_logout_ip_limit'        => 20,
    'myapi_flood_forgot_ip_limit'        => 10,
    'myapi_flood_forgot_identifier_limit' => 3,
    'myapi_flood_reset_ip_limit'         => 10,
    // SPEC 115. The highest ceiling of this file, and the only one that is
    // not guarding a password: POST /api/v1/chat/token is not an attempt at
    // anything, it is an RSA signature, and what is bounded is that cost. An
    // app calls it once per session, so 60 an hour from one IP leaves a whole
    // household far below the limit while a script paying for signatures is
    // stopped.
    'myapi_flood_chat_token_ip_limit'    => 60,
    // SPEC 116, and the two of them bound two DIFFERENT things (decision 11),
    // which is why there is no third counter per uid.
    //
    // THE IP ONE BOUNDS THE QUERIES, and its ceiling is the highest of this
    // file on purpose: CHATTING IS MANY CALLS — one per message written — and a
    // whole household shares one address. 600 an hour leaves a busy family far
    // below it and still stops a script.
    'myapi_flood_chat_notify_ip_limit'   => 600,
    // THE THREAD ONE IS THE DEBOUNCE, and it is what actually bounds the
    // OUTGOING traffic: at most ONE banner per thread and per recipient a
    // minute, over the composite identifier '{offer_nid}:{uid}'. It is read
    // with myapi_flood_is_allowed() and never with myapi_flood_check(), because
    // a silenced recipient is a 'muted' in a 200 and not a 429.
    'myapi_flood_chat_notify_thread_limit' => 1,
    // SPEC 141. Per uid, and every authenticated PUT /api/v1/users/me counts,
    // valid or not (decision 11): the 409 for a DNI already in use tells
    // whether a number is registered, and ten edits an hour bounds how many a
    // token can probe while leaving far more than a real profile ever needs.
    'myapi_flood_profile_update_limit'   => 10,
    // SPEC 143. Not a limit on the caller at all: it bounds the WATCHDOG. A
    // 'generated' receipt whose PDF cannot be read answers 409 every time, but
    // is logged once per receipt per window, so a payer retrying a broken
    // receipt cannot fill the log. Read with myapi_flood_is_allowed(), never
    // with myapi_flood_check(): the answer is the same 409 either way.
    'myapi_flood_receipt_unreadable_limit' => 1,
    // SPEC 147. The public receipt verification page (verificar/%), per IP.
    // It is not what protects the security code — 100 bits do that — it bounds
    // the cost of a page anyone can request: every lookup counts, found or
    // not. Read with myapi_flood_is_allowed(), never with myapi_flood_check():
    // the 429 of that page is HTML, not the JSON envelope.
    'myapi_flood_receipt_verify_ip_limit' => 30,
  ];

  $default_limit  = isset($limit_defaults[$limit_var]) ? $limit_defaults[$limit_var] : 10;

  $limit  = (int) variable_get($limit_var, $default_limit);
  $window = myapi_flood_window($window_var);

  return flood_is_allowed($event, $limit, $window, $identifier);
}

/**
 * Checks whether a flood event is still allowed for a given identifier.
 *
 * Delegates to myapi_flood_is_allowed(). If the limit has been reached,
 * responds with HTTP 429 and stops execution via myapi_error().
 *
 * @param string $event       Flood event name (e.g. 'myapi_login_ip').
 * @param string $identifier  Value that identifies the subject (IP or username).
 * @param string $limit_var   Drupal variable name holding the max attempts.
 * @param string $window_var  Drupal variable name holding the window in seconds.
 */
function myapi_flood_check($event, $identifier, $limit_var, $window_var) {
  if (!myapi_flood_is_allowed($event, $identifier, $limit_var, $window_var)) {
    myapi_error('too_many_attempts', 429);
  }
}

/**
 * Registers a failed attempt for a flood event.
 *
 * Reads the window from a Drupal variable and calls flood_register_event().
 * Call this after a failed authentication attempt so the counter advances.
 *
 * @param string $event       Flood event name (e.g. 'myapi_login_ip').
 * @param string $identifier  Value that identifies the subject (IP or username).
 * @param string $window_var  Drupal variable name holding the window in seconds.
 */
function myapi_flood_register($event, $identifier, $window_var) {
  flood_register_event($event, myapi_flood_window($window_var), $identifier);
}

/**
 * Resolves the window, in seconds, of a flood event.
 *
 * Reads the Drupal variable, falling back to the default of the table below,
 * or to 3600 for a variable the table does not list. The table used to be
 * copied into both myapi_flood_is_allowed() and myapi_flood_register(), and a
 * window added to one copy and not the other would check against one window
 * and register against another (SPEC 141 moved it here).
 *
 * @param string $window_var  Drupal variable name holding the window.
 *
 * @return int  The window in seconds.
 */
function myapi_flood_window($window_var) {
  static $window_defaults = [
    'myapi_flood_login_user_window'       => 3600,
    'myapi_flood_login_ip_window'         => 3600,
    'myapi_flood_refresh_ip_window'       => 900,
    'myapi_flood_logout_ip_window'        => 900,
    'myapi_flood_forgot_ip_window'        => 3600,
    'myapi_flood_forgot_identifier_window' => 3600,
    'myapi_flood_reset_ip_window'         => 900,
    'myapi_flood_chat_token_ip_window'    => 3600,
    'myapi_flood_chat_notify_ip_window'   => 3600,
    // Sixty seconds: long enough that a burst of messages is one banner, short
    // enough that a reply five minutes later still raises one.
    'myapi_flood_chat_notify_thread_window' => 60,
    'myapi_flood_profile_update_window'   => 3600,
    'myapi_flood_receipt_unreadable_window' => 3600,
    'myapi_flood_receipt_verify_ip_window' => 3600,
  ];

  $default = isset($window_defaults[$window_var]) ? $window_defaults[$window_var] : 3600;

  return (int) variable_get($window_var, $default);
}
