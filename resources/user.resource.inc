<?php

/**
 * @file
 * User resource for the myapi module (SPEC 141).
 *
 * The authenticated user's own profile, at /api/v1/users/me. There is no id in
 * the path on purpose: the account is always the one behind the access token,
 * so there is no access check that could compare the wrong ids.
 */

module_load_include('inc', 'myapi', 'includes/myapi.request');
module_load_include('inc', 'myapi', 'includes/myapi.response');
module_load_include('inc', 'myapi', 'includes/myapi.i18n');
module_load_include('inc', 'myapi', 'includes/myapi.token');
module_load_include('inc', 'myapi', 'includes/myapi.auth');
module_load_include('inc', 'myapi', 'includes/myapi.user');

/**
 * Dispatcher for /api/v1/users/me.
 *
 * The method is checked before the token, like every other dispatcher, so an
 * unsupported method answers 405 without touching a table.
 */
function myapi_user_me_dispatch() {
  $method = myapi_request_method();
  if ($method === 'GET') {
    myapi_user_me_get();
  }
  else {
    myapi_error('method_not_allowed', 405);
  }
}

/**
 * Handles GET /api/v1/users/me.
 *
 * Answers the same "user" object as login and refresh, directly in data,
 * without a "user" wrapper (the resource IS the user).
 */
function myapi_user_me_get() {
  $token = myapi_auth_require_access_token();

  $account = user_load($token->uid);

  myapi_respond(myapi_user_build_payload($account), 200);
}
