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
module_load_include('inc', 'myapi', 'includes/myapi.flood');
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
  elseif ($method === 'PUT') {
    myapi_user_me_put();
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

/**
 * Handles PUT /api/v1/users/me.
 *
 * Authenticates, then hands the decoded body to myapi_user_me_update(). The
 * split exists for the tests: myapi_request_body() reads php://input, which a
 * unit test cannot write, so everything after the body is read lives in a
 * function that takes the body as an argument.
 */
function myapi_user_me_put() {
  $token = myapi_auth_require_access_token();

  $account = user_load($token->uid);

  myapi_user_me_update($account, myapi_request_body());
}

/**
 * Applies a partial profile update for an authenticated account.
 *
 * @param object $account
 *   The account behind the access token, already loaded and active.
 * @param mixed $body
 *   The decoded JSON body, or anything at all when the client sent no body or
 *   an unparseable one.
 */
function myapi_user_me_update($account, $body) {
  // Every authenticated PUT is an attempt, valid or not, and it is counted
  // BEFORE the body is looked at: the 409 below reveals whether a DNI is
  // registered, and the limit is what keeps a token from probing numbers.
  $uid = (string) (int) $account->uid;
  myapi_flood_check('myapi_profile_update', $uid, 'myapi_flood_profile_update_limit', 'myapi_flood_profile_update_window');
  myapi_flood_register('myapi_profile_update', $uid, 'myapi_flood_profile_update_window');

  $result = myapi_user_profile_validate($body);
  if (!$result['ok']) {
    myapi_error($result['error_code'], 422, ['@field' => $result['field']]);
  }

  // A DNI already held by another user is refused, but only when it CHANGES:
  // the back office does not enforce uniqueness and duplicates may already
  // exist, so a user who has one keeps being able to edit the rest of the
  // profile while sending their own DNI back unchanged.
  if (array_key_exists('dni', $result['values'])) {
    $profile = myapi_user_fetch_profile_fields($account->uid);
    $current = $profile['dni'] !== NULL ? trim($profile['dni']) : NULL;
    if ($result['values']['dni'] !== $current
        && myapi_user_dni_in_use($result['values']['dni'], $account->uid)) {
      myapi_error('dni_already_in_use', 409);
    }
  }

  // user_save() and not a direct write to the field tables: Drupal's hooks
  // fire and the field cache is invalidated. Without a 'pass' key the save
  // revokes no token (myapi_user_update() in myapi.module).
  //
  // Caught, because an uncaught exception here is Drupal's HTML error page
  // instead of the envelope. user_save() rolls its transaction back before it
  // rethrows, so nothing half-written stays behind. The validator already
  // refuses what the columns cannot store (4-byte characters on utf8mb3), so
  // reaching this branch means something the API did not foresee: logged with
  // the exception, answered as a 500. myapi_error() stays OUTSIDE the try: it
  // ends the request, and nothing it does must be caught here.
  $saved = FALSE;
  try {
    $saved = user_save($account, myapi_user_profile_edit($result['values']));
  }
  catch (Exception $e) {
    watchdog_exception('myapi', $e, 'Profile update failed for uid @uid: %message', [
      '@uid'     => $uid,
      '%message' => $e->getMessage(),
    ]);
  }
  if ($saved === FALSE) {
    myapi_error('server_error', 500);
  }

  $account = user_load($account->uid, TRUE);

  // The response goes out in the language that results from the NEW value:
  // the one registered by the middleware is the one this PUT may just have
  // changed.
  myapi_set_user_lang(myapi_user_language($account));

  myapi_respond(myapi_user_build_payload($account), 200, 'profile_updated');
}

/**
 * Maps validated profile values to the $edit array of user_save().
 *
 * Only the received keys are mapped, so a key that did not arrive is never in
 * $edit and its value is left as it is. A NULL phone becomes an empty field
 * array, which is how Field API deletes a value.
 *
 * @param array $values
 *   The 'values' of a successful myapi_user_profile_validate().
 *
 * @return array
 *   The $edit array.
 */
function myapi_user_profile_edit(array $values) {
  $fields = [
    'first_name' => 'field_nombre',
    'last_name'  => 'field_apellidos',
    'dni'        => 'field_cedula',
    'phone'      => 'field_telefono',
  ];

  $edit = [];
  foreach ($fields as $key => $field) {
    if (!array_key_exists($key, $values)) {
      continue;
    }
    $edit[$field] = [
      LANGUAGE_NONE => $values[$key] === NULL ? [] : [['value' => $values[$key]]],
    ];
  }

  if (array_key_exists('language', $values)) {
    $edit['language'] = $values['language'];
  }

  return $edit;
}

/**
 * Validates the body of PUT /api/v1/users/me.
 *
 * A PARTIAL update: only the keys that arrive are validated and returned, and
 * a key that does not arrive is left as it is. What is refused:
 *  - a body that is not a JSON object, or that has no keys at all
 *    (invalid_field, @field 'body');
 *  - any key outside the five editable ones, so an attempt to change mail,
 *    name, roles or uid never looks like it worked (invalid_field, @field the
 *    key);
 *  - a value that breaks its rule (see below).
 *
 * Validation stops at the first error, checking unknown keys first and then
 * the five fields in the order of the spec's rules table. Text values are
 * trimmed before they are checked, and lengths are counted in characters.
 *
 * Rules:
 *  - first_name, last_name: string of 1 to 128 characters; never NULL; no
 *    control characters (line breaks, tabs, NUL... anywhere inside the value,
 *    since trim() already removes them at the edges) and no characters outside
 *    the Basic Multilingual Plane (4 bytes in UTF-8, such as emoji), which the
 *    utf8mb3 field columns cannot store.
 *  - phone: string of 7 to 20 characters, only digits, spaces, '+' and '-';
 *    NULL clears the phone.
 *  - dni: string of exactly 10 or 13 digits; never NULL.
 *  - language: exactly 'es' or 'en'; never NULL.
 *
 * @param mixed $body
 *   The decoded JSON body.
 *
 * @return array
 *   ['ok' => TRUE, 'values' => [key => value]] with only the received keys,
 *   trimmed, or ['ok' => FALSE, 'error_code' => string, 'field' => string].
 */
function myapi_user_profile_validate($body) {
  if (!is_array($body) || $body === []) {
    return _myapi_user_profile_invalid('invalid_field', 'body');
  }

  $editable = ['first_name', 'last_name', 'phone', 'dni', 'language'];

  foreach (array_keys($body) as $key) {
    if (!in_array($key, $editable, TRUE)) {
      return _myapi_user_profile_invalid('invalid_field', (string) $key);
    }
  }

  $values = [];

  foreach (['first_name', 'last_name'] as $key) {
    if (!array_key_exists($key, $body)) {
      continue;
    }
    if (!is_string($body[$key])) {
      return _myapi_user_profile_invalid('invalid_field', $key);
    }
    $value = trim($body[$key]);
    if (drupal_strlen($value) < 1) {
      return _myapi_user_profile_invalid('field_too_short', $key);
    }
    if (drupal_strlen($value) > 128) {
      return _myapi_user_profile_invalid('field_too_long', $key);
    }
    // \p{Cc}: C0 and C1 controls and DEL. [\x{10000}-\x{10FFFF}]: every
    // code point that takes 4 bytes in UTF-8. json_decode() only ever hands
    // over valid UTF-8, so the /u match cannot fail on malformed input.
    if (preg_match('/[\p{Cc}\x{10000}-\x{10FFFF}]/u', $value)) {
      return _myapi_user_profile_invalid('invalid_field', $key);
    }
    $values[$key] = $value;
  }

  if (array_key_exists('phone', $body)) {
    if ($body['phone'] === NULL) {
      $values['phone'] = NULL;
    }
    else {
      if (!is_string($body['phone'])) {
        return _myapi_user_profile_invalid('invalid_field', 'phone');
      }
      $value = trim($body['phone']);
      if (drupal_strlen($value) < 7) {
        return _myapi_user_profile_invalid('field_too_short', 'phone');
      }
      if (drupal_strlen($value) > 20) {
        return _myapi_user_profile_invalid('field_too_long', 'phone');
      }
      if (!preg_match('/^[0-9 +\-]+$/D', $value)) {
        return _myapi_user_profile_invalid('invalid_field', 'phone');
      }
      $values['phone'] = $value;
    }
  }

  if (array_key_exists('dni', $body)) {
    if (!is_string($body['dni'])) {
      return _myapi_user_profile_invalid('invalid_field', 'dni');
    }
    $value = trim($body['dni']);
    if (!preg_match('/^([0-9]{10}|[0-9]{13})$/D', $value)) {
      return _myapi_user_profile_invalid('invalid_field', 'dni');
    }
    $values['dni'] = $value;
  }

  if (array_key_exists('language', $body)) {
    if (!is_string($body['language'])) {
      return _myapi_user_profile_invalid('invalid_field', 'language');
    }
    $value = trim($body['language']);
    if (!myapi_lang_is_supported($value)) {
      return _myapi_user_profile_invalid('invalid_field', 'language');
    }
    $values['language'] = $value;
  }

  return ['ok' => TRUE, 'values' => $values];
}

/**
 * The failure shape of myapi_user_profile_validate().
 *
 * @param string $error_code
 *   Catalogue key.
 * @param string $field
 *   The offending key, for the @field placeholder.
 *
 * @return array
 */
function _myapi_user_profile_invalid($error_code, $field) {
  return ['ok' => FALSE, 'error_code' => $error_code, 'field' => $field];
}
