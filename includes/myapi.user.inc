<?php

/**
 * @file
 * User profile field helpers for the myapi module.
 */

module_load_include('inc', 'myapi', 'includes/myapi.i18n');

/**
 * Fetches profile fields (first name, last name, DNI, phone) for a user.
 *
 * Reads the underlying Field API tables directly (field_data_field_nombre,
 * field_apellidos, field_cedula, field_telefono) rather than user_load(),
 * since these are Field API values, not properties on the user object.
 *
 * The function_exists() guard is here for tests/unit/bootstrap.php, which
 * declares a fixture stub of this same function (SPEC 73) and is loaded before
 * any production file. Since SPEC 89 this file also holds
 * myapi_user_display_names(), which unit tests DO exercise for real, so the
 * bootstrap has to be able to require this file without a redeclare fatal.
 * The guard covers this function only: everything else here is the real thing.
 *
 * @param int $uid  User id.
 *
 * @return array  ['first_name' => string|NULL, 'last_name' => string|NULL,
 *                  'dni' => string|NULL, 'phone' => string|NULL].
 */
if (!function_exists('myapi_user_fetch_profile_fields')) {
function myapi_user_fetch_profile_fields($uid) {
  $query = db_select('users', 'u')
    ->fields('u', ['uid'])
    ->condition('u.uid', $uid);

  $query->leftJoin('field_data_field_nombre', 'fn', "fn.entity_id = u.uid AND fn.entity_type = 'user' AND fn.deleted = 0");
  $query->addField('fn', 'field_nombre_value', 'first_name');

  $query->leftJoin('field_data_field_apellidos', 'fa', "fa.entity_id = u.uid AND fa.entity_type = 'user' AND fa.deleted = 0");
  $query->addField('fa', 'field_apellidos_value', 'last_name');

  $query->leftJoin('field_data_field_cedula', 'fc', "fc.entity_id = u.uid AND fc.entity_type = 'user' AND fc.deleted = 0");
  $query->addField('fc', 'field_cedula_value', 'dni');

  $query->leftJoin('field_data_field_telefono', 'ft', "ft.entity_id = u.uid AND ft.entity_type = 'user' AND ft.deleted = 0");
  $query->addField('ft', 'field_telefono_value', 'phone');

  $row = $query->execute()->fetchObject();

  return [
    'first_name' => $row && $row->first_name !== NULL && $row->first_name !== '' ? $row->first_name : NULL,
    'last_name'  => $row && $row->last_name !== NULL && $row->last_name !== '' ? $row->last_name : NULL,
    'dni'        => $row && $row->dni !== NULL && $row->dni !== '' ? $row->dni : NULL,
    'phone'      => $row && $row->phone !== NULL && $row->phone !== '' ? $row->phone : NULL,
  ];
}
}

/**
 * Language of a user account: 'en' when users.language is 'en', 'es' otherwise.
 *
 * SPEC 141. An empty column (the site default), any other language code, or a
 * missing account all answer 'es', the first language of the i18n catalogue.
 * The receipt mail (SPEC 140), the "user" object and the response language
 * fallback all read the account's language through here, so they cannot
 * disagree on what an unset or unsupported value means.
 *
 * @param object|false|null $account  Loaded user account.
 *
 * @return string  'es' or 'en'.
 */
function myapi_user_language($account) {
  return is_object($account) && isset($account->language) && myapi_lang_is_supported($account->language)
    ? $account->language
    : 'es';
}

/**
 * Builds the "user" object returned by login, refresh and /users/me.
 *
 * SPEC 141 moved it here from myapi_auth_build_user_payload() (SPEC 73): the
 * auth and user resources both answer it, and a resource never calls another
 * resource's functions (rules 3 and 5 of CLAUDE.md). One builder keeps the
 * object identical across the four endpoints.
 *
 * Combines account properties, mapped roles, profile fields read via
 * myapi_user_fetch_profile_fields(), and the account language.
 *
 * @param object $account  Loaded user account.
 *
 * @return array  The "user" object.
 */
function myapi_user_build_payload($account) {
  // Map $account->roles (rid => name) to a list of {name, uid} objects, where
  // uid is the role id (rid) per the client requirement.
  $roles = [];
  foreach ($account->roles as $rid => $name) {
    $roles[] = ['name' => $name, 'uid' => (int) $rid];
  }

  $profile = myapi_user_fetch_profile_fields($account->uid);

  return [
    'uid'        => (int) $account->uid,
    'name'       => $account->name,
    'mail'       => $account->mail,
    'first_name' => $profile['first_name'],
    'last_name'  => $profile['last_name'],
    'dni'        => $profile['dni'],
    'phone'      => $profile['phone'],
    'language'   => myapi_user_language($account),
    'picture'    => NULL,
    'roles'      => $roles,
  ];
}

/**
 * Tells whether a user other than $exclude_uid has this DNI (SPEC 141).
 *
 * Reads field_cedula directly, like myapi_user_fetch_profile_fields(). There
 * is no unique index behind it: Drupal does not require the DNI to be unique
 * and the back office can still save duplicates, so this is a check the app's
 * profile update makes, not a guarantee of the data (two simultaneous PUTs can
 * both pass it; the spec accepts that risk).
 *
 * @param string $dni          The DNI to look for, already trimmed.
 * @param int    $exclude_uid  The user making the change.
 *
 * @return bool  TRUE when another user's field_cedula holds this value.
 */
function myapi_user_dni_in_use($dni, $exclude_uid) {
  $uid = db_select('field_data_field_cedula', 'fc')
    ->fields('fc', ['entity_id'])
    ->condition('fc.entity_type', 'user')
    ->condition('fc.deleted', 0)
    ->condition('fc.field_cedula_value', $dni)
    ->condition('fc.entity_id', (int) $exclude_uid, '<>')
    ->range(0, 1)
    ->execute()
    ->fetchField();

  return $uid !== FALSE && $uid !== NULL;
}

/**
 * Fetches display names for a set of user ids.
 *
 * Uses "$field_nombre $field_apellidos" when both are non-empty; falls back to
 * the full users.name otherwise, so a user with only one of the two parts
 * filled in never answers a hybrid name mixing a real part with a username.
 *
 * This rule used to live in myapi_unit_fetch_user_names()
 * (resources/unit.resource.inc, SPECS 08/09). SPEC 89 moved it here because
 * the service request detail became its second consumer, which is exactly when
 * Rule 3 of CLAUDE.md applies: shared logic goes to includes/, written once.
 * Copying it into the resource would have duplicated it, and calling the unit
 * resource's function from another resource would have broken Rule 5.
 * myapi_unit_fetch_user_names() stays as a one-line wrapper so neither its
 * callers nor the GET /api/v1/units contract had to change.
 *
 * @param array $uids  User ids to fetch.
 *
 * @return array  Map of uid => name. Ids with no users row are absent.
 */
function myapi_user_display_names(array $uids) {
  if (empty($uids)) {
    return [];
  }

  $query = db_select('users', 'u')
    ->fields('u', ['uid', 'name'])
    ->condition('u.uid', $uids, 'IN');

  $query->leftJoin('field_data_field_nombre', 'fn', "fn.entity_id = u.uid AND fn.entity_type = 'user' AND fn.deleted = 0");
  $query->addField('fn', 'field_nombre_value', 'first_name');

  $query->leftJoin('field_data_field_apellidos', 'fa', "fa.entity_id = u.uid AND fa.entity_type = 'user' AND fa.deleted = 0");
  $query->addField('fa', 'field_apellidos_value', 'last_name');

  $result = $query->execute();

  $names = [];
  foreach ($result as $account) {
    if ($account->first_name !== NULL && $account->first_name !== '' && $account->last_name !== NULL && $account->last_name !== '') {
      $names[$account->uid] = $account->first_name . ' ' . $account->last_name;
    }
    else {
      $names[$account->uid] = $account->name;
    }
  }

  return $names;
}

/**
 * Loads an account from a login identifier: a username OR an email address.
 *
 * SPEC 120. Both forms resolve to the same account, and the username wins:
 * user_load_by_name() is always tried first, so an account whose NAME happens
 * to be an email string keeps logging in exactly as it did before this
 * function existed, even if that same string is another account's mail.
 *
 * The mail lookup only runs when the identifier contains an '@'. Without one
 * the query cannot match a valid address, so skipping it keeps the ordinary
 * username path at the single lookup it has always cost.
 *
 * Lives here and not in the auth resource because the identifier is not
 * login's alone: password/forgot resolves the same two columns, and any future
 * endpoint that takes "who you are" as a string needs the same rule (rule 3 of
 * CLAUDE.md).
 *
 * @param string $identifier  Username or email address, as typed by the user.
 *
 * @return object|false  The loaded account, or FALSE when nothing matches.
 *                        Callers still have to check uid and status: this
 *                        function answers "who is this", not "may they in".
 */
function myapi_user_load_by_identifier($identifier) {
  if (!is_string($identifier)) {
    return FALSE;
  }

  $identifier = trim($identifier);
  if ($identifier === '') {
    return FALSE;
  }

  $account = user_load_by_name($identifier);

  if (!$account && strpos($identifier, '@') !== FALSE) {
    $account = user_load_by_mail($identifier);
  }

  return $account ? $account : FALSE;
}
