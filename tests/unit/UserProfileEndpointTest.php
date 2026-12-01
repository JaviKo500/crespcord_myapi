<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/myapi.request.inc';
require_once __DIR__ . '/../../includes/myapi.response.inc';
require_once __DIR__ . '/../../includes/myapi.i18n.inc';
require_once __DIR__ . '/../../includes/myapi.token.inc';
require_once __DIR__ . '/../../includes/myapi.auth.inc';
require_once __DIR__ . '/../../includes/myapi.flood.inc';
require_once __DIR__ . '/../../includes/myapi.user.inc';
require_once __DIR__ . '/../../resources/user.resource.inc';

/**
 * End-to-end unit tests for /api/v1/users/me (SPEC 141).
 *
 * myapi_user_me_dispatch() is called the way hook_menu() calls it, over a
 * fixture my_api_tokens row, a fixture account in $GLOBALS['myapi_test_users']
 * and fixture profile fields in $GLOBALS['myapi_test_profile_fields'] (the
 * stub of myapi_user_fetch_profile_fields() in bootstrap.php). What gets
 * asserted is the JSON body and the status code the app receives.
 *
 * The shape of the "user" object itself, key by key, is AuthUserPayloadTest's;
 * here the point is that GET answers that same object for the token's user,
 * directly in data.
 */
class UserProfileEndpointTest extends TestCase {

  /**
   * The plaintext token every fixture request sends.
   */
  const TOKEN = 'a-valid-access-token';

  protected function setUp(): void {
    $this->assertSame('es', myapi_get_lang(), 'suite precondition: language resolves to the default');

    myapi_test_db_seed();
    $GLOBALS['myapi_test_users'] = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    unset($_SERVER['HTTP_AUTHORIZATION'], $GLOBALS['myapi_test_profile_fields']);
    $GLOBALS['myapi_test_user_saves'] = [];
    $GLOBALS['myapi_test_flood_calls'] = [];
    $GLOBALS['myapi_test_variables'] = [];
    $GLOBALS['myapi_test_watchdog'] = [];
    unset($GLOBALS['myapi_test_flood_counting'], $GLOBALS['myapi_test_flood_allowed'], $GLOBALS['myapi_test_flood_denied'], $GLOBALS['myapi_test_user_save_fails']);
  }

  protected function tearDown(): void {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    unset($_SERVER['HTTP_AUTHORIZATION'], $GLOBALS['myapi_test_profile_fields']);
    $GLOBALS['myapi_test_users'] = [];
    $GLOBALS['myapi_test_user_saves'] = [];
    $GLOBALS['myapi_test_flood_calls'] = [];
    $GLOBALS['myapi_test_variables'] = [];
    unset($GLOBALS['myapi_test_flood_counting'], $GLOBALS['myapi_test_user_save_fails']);
    myapi_test_db_seed();
    // The middleware registers the token user's language for the request, and
    // in a test process the "request" never ends: forget it, or the next
    // class's 'es' precondition reads this one's 'en'.
    myapi_set_user_lang(NULL);
  }

  /**
   * A my_api_tokens row for the plaintext token above.
   */
  private function tokenRow($uid) {
    return [
      'id'                => '1',
      'uid'               => (string) $uid,
      'access_token_hash' => myapi_token_hash(self::TOKEN),
      'revoked'           => '0',
      'access_expires_at' => REQUEST_TIME + 1800,
    ];
  }

  /**
   * Sends the request as an authenticated, active user.
   *
   * @param int $uid
   *   The account behind the token.
   * @param array $account
   *   Account property overrides.
   */
  private function authenticateAs($uid, array $account = []) {
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . self::TOKEN;
    $GLOBALS['myapi_test_users'][$uid] = $account + [
      'uid'      => (string) $uid,
      'name'     => 'user' . $uid,
      'mail'     => 'user' . $uid . '@example.com',
      'status'   => 1,
      'language' => '',
      'roles'    => [2 => 'authenticated user'],
    ];

    myapi_test_db_seed(['my_api_tokens' => [$this->tokenRow($uid)]]);
  }

  /**
   * Runs the endpoint with the given method, the way hook_menu() does.
   */
  private function request($method = 'GET') {
    $_SERVER['REQUEST_METHOD'] = $method;

    return myapi_test_capture('myapi_user_me_dispatch');
  }

  /**
   * GET answers the ten keys of the "user" object, with the values of the
   * token's user, directly in data.
   */
  public function testGetAnswersTheTokenUser() {
    $this->authenticateAs(42, [
      'name'     => 'jperez',
      'mail'     => 'jperez@example.com',
      'language' => 'en',
      'roles'    => ['2' => 'authenticated user', '4' => 'residente'],
    ]);
    $GLOBALS['myapi_test_profile_fields'] = [
      'first_name' => 'Juan',
      'last_name'  => 'Pérez',
      'dni'        => '1712345678',
      'phone'      => '+593 99 123 4567',
    ];

    $result = $this->request();

    $this->assertSame(200, $result['status']);
    $this->assertTrue($result['json']['success']);
    $this->assertSame([
      'uid'        => 42,
      'name'       => 'jperez',
      'mail'       => 'jperez@example.com',
      'first_name' => 'Juan',
      'last_name'  => 'Pérez',
      'dni'        => '1712345678',
      'phone'      => '+593 99 123 4567',
      'language'   => 'en',
      'picture'    => NULL,
      'roles'      => [
        ['name' => 'authenticated user', 'uid' => 2],
        ['name' => 'residente', 'uid' => 4],
      ],
    ], $result['json']['data']);
    $this->assertArrayNotHasKey('message', $result['json']);
  }

  /**
   * The object is the same one login and refresh build: same builder, same
   * account, same bytes.
   */
  public function testGetAnswersTheLoginObject() {
    $this->authenticateAs(7);

    $result = $this->request();

    $this->assertSame(myapi_user_build_payload(user_load(7)), $result['json']['data']);
  }

  /**
   * An account with an empty users.language answers 'es'.
   */
  public function testGetLanguageDefaultsToEs() {
    $this->authenticateAs(7, ['language' => '']);

    $this->assertSame('es', $this->request()['json']['data']['language']);
  }

  /**
   * No token: 401 missing_authorization.
   */
  public function testGetWithoutTokenIs401() {
    $result = $this->request();

    $this->assertSame(401, $result['status']);
    $this->assertSame('missing_authorization', $result['json']['error_code']);
  }

  /**
   * A token that matches no row: 401 invalid_token.
   */
  public function testGetWithUnknownTokenIs401() {
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer not-a-known-token';

    $result = $this->request();

    $this->assertSame(401, $result['status']);
    $this->assertSame('invalid_token', $result['json']['error_code']);
  }

  /**
   * A blocked account behind a valid token: 401 invalid_token.
   */
  public function testGetForBlockedUserIs401() {
    $this->authenticateAs(7, ['status' => 0]);

    $result = $this->request();

    $this->assertSame(401, $result['status']);
    $this->assertSame('invalid_token', $result['json']['error_code']);
  }

  /**
   * PUT without a token: 401 missing_authorization, before the body is read.
   */
  public function testPutWithoutTokenIs401() {
    $result = $this->request('PUT');

    $this->assertSame(401, $result['status']);
    $this->assertSame('missing_authorization', $result['json']['error_code']);
  }

  /**
   * Runs the PUT handler for an authenticated account with a given body.
   *
   * myapi_request_body() reads php://input, which a unit test cannot write, so
   * the PUT cases call myapi_user_me_update() — everything the handler does
   * after reading the body — with the body as an argument. The token half of
   * the PUT is covered by testPutWithoutTokenIs401() through the dispatcher.
   */
  private function put($body, $uid = 7, array $account = []) {
    $this->authenticateAs($uid, $account);
    $loaded = user_load($uid);

    return myapi_test_capture(function () use ($loaded, $body) {
      myapi_user_me_update($loaded, $body);
    });
  }

  /**
   * Asserts a 422 with the given error_code and @field.
   */
  private function assert422(array $result, $error_code, $field, $label = '') {
    $this->assertSame(422, $result['status'], $label);
    $this->assertFalse($result['json']['success'], $label);
    $this->assertSame($error_code, $result['json']['error_code'], $label);
    $this->assertSame(myapi_t($error_code, ['@field' => $field]), $result['json']['error'], $label);
  }

  /**
   * Seeds a filled-in profile for the account the PUT runs as.
   */
  private function seedProfile() {
    $GLOBALS['myapi_test_profile_fields'] = [
      'first_name' => 'Juan',
      'last_name'  => 'Pérez',
      'dni'        => '1712345678',
      'phone'      => '0999123456',
    ];
  }

  /**
   * A valid body answers 200 with the profile object and the message.
   */
  public function testPutValidBodyAnswersTheProfile() {
    $result = $this->put(['first_name' => 'Ana']);

    $this->assertSame(200, $result['status']);
    $this->assertTrue($result['json']['success']);
    $this->assertSame(
      ['uid', 'name', 'mail', 'first_name', 'last_name', 'dni', 'phone', 'language', 'picture', 'roles'],
      array_keys($result['json']['data'])
    );
    $this->assertSame(myapi_t('profile_updated'), $result['json']['message']);
  }

  /**
   * A PUT with only phone saves only phone: the other four editable keys are
   * not in $edit, so Drupal leaves them as they are.
   */
  public function testPutOnlyPhoneChangesOnlyPhone() {
    $this->seedProfile();

    $result = $this->put(['phone' => ' +593 98 765 4321 '], 7, ['language' => 'en']);

    $this->assertSame(200, $result['status']);
    $this->assertSame([
      ['uid' => 7, 'edit' => ['field_telefono' => [LANGUAGE_NONE => [['value' => '+593 98 765 4321']]]]],
    ], $GLOBALS['myapi_test_user_saves']);

    $data = $result['json']['data'];
    $this->assertSame('+593 98 765 4321', $data['phone']);
    $this->assertSame('Juan', $data['first_name']);
    $this->assertSame('Pérez', $data['last_name']);
    $this->assertSame('1712345678', $data['dni']);
    $this->assertSame('en', $data['language']);
  }

  /**
   * A PUT with the five keys saves all of them and answers the updated object
   * with the message.
   */
  public function testPutAllKeysChangesAll() {
    $this->seedProfile();

    $result = $this->put([
      'first_name' => 'Ana',
      'last_name'  => 'Gómez',
      'phone'      => '0987654321',
      'dni'        => '0912345678001',
      'language'   => 'en',
    ]);

    $this->assertSame(200, $result['status']);
    $this->assertSame([
      'field_nombre'    => [LANGUAGE_NONE => [['value' => 'Ana']]],
      'field_apellidos' => [LANGUAGE_NONE => [['value' => 'Gómez']]],
      'field_cedula'    => [LANGUAGE_NONE => [['value' => '0912345678001']]],
      'field_telefono'  => [LANGUAGE_NONE => [['value' => '0987654321']]],
      'language'        => 'en',
    ], $GLOBALS['myapi_test_user_saves'][0]['edit']);

    $data = $result['json']['data'];
    $this->assertSame('Ana', $data['first_name']);
    $this->assertSame('Gómez', $data['last_name']);
    $this->assertSame('0987654321', $data['phone']);
    $this->assertSame('0912345678001', $data['dni']);
    $this->assertSame('en', $data['language']);
    $this->assertArrayHasKey('message', $result['json']);
  }

  /**
   * phone: null clears the phone (an empty field array is Field API's delete)
   * and the object answers phone: null.
   */
  public function testPutPhoneNullClearsThePhone() {
    $this->seedProfile();

    $result = $this->put(['phone' => NULL]);

    $this->assertSame(200, $result['status']);
    $this->assertSame(
      ['field_telefono' => [LANGUAGE_NONE => []]],
      $GLOBALS['myapi_test_user_saves'][0]['edit']
    );
    $this->assertNull($result['json']['data']['phone']);
    $this->assertSame('Juan', $result['json']['data']['first_name']);
  }

  /**
   * The save never carries a password, so the hook that revokes sessions on a
   * password change has nothing to react to.
   */
  public function testPutNeverSendsAPassword() {
    $this->put(['first_name' => 'Ana', 'language' => 'en']);

    $this->assertArrayNotHasKey('pass', $GLOBALS['myapi_test_user_saves'][0]['edit']);
  }

  /**
   * A refused body saves nothing — including a valid key next to an invalid
   * one, and an unknown key next to a valid one.
   */
  public function testRefusedBodySavesNothing() {
    $this->assert422($this->put(['first_name' => 'Ana', 'dni' => '123']), 'invalid_field', 'dni');
    $this->assert422($this->put(['first_name' => 'Ana', 'roles' => []]), 'invalid_field', 'roles');
    $this->assert422($this->put(['uid' => 1]), 'invalid_field', 'uid');

    $this->assertSame([], $GLOBALS['myapi_test_user_saves']);
  }

  /**
   * Seeds field_cedula rows, as uid => DNI.
   *
   * myapi_test_db_seed() replaces every table, so the token row of the
   * authenticated user is seeded again next to them.
   */
  private function seedDnis(array $dnis, $uid = 7) {
    $rows = [];
    foreach ($dnis as $entity_id => $dni) {
      $rows[] = [
        'entity_type'        => 'user',
        'entity_id'          => (string) $entity_id,
        'deleted'            => '0',
        'field_cedula_value' => $dni,
      ];
    }
    myapi_test_db_seed([
      'my_api_tokens'           => [$this->tokenRow($uid)],
      'field_data_field_cedula' => $rows,
    ]);
  }

  /**
   * Runs the PUT handler over the DNI rows already seeded (put() would reseed
   * the tables and drop them).
   */
  private function putOverDnis($body, $uid = 7) {
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . self::TOKEN;
    $GLOBALS['myapi_test_users'][$uid] = [
      'uid'      => (string) $uid,
      'name'     => 'user' . $uid,
      'mail'     => 'user' . $uid . '@example.com',
      'status'   => 1,
      'language' => '',
      'roles'    => [2 => 'authenticated user'],
    ];
    $loaded = user_load($uid);

    return myapi_test_capture(function () use ($loaded, $body) {
      myapi_user_me_update($loaded, $body);
    });
  }

  /**
   * A DNI another user already has: 409 dni_already_in_use, nothing saved.
   */
  public function testDniOfAnotherUserIs409() {
    $GLOBALS['myapi_test_profile_fields'] = ['dni' => '1712345678'];
    $this->seedDnis([7 => '1712345678', 9 => '0912345678']);

    $result = $this->putOverDnis(['first_name' => 'Ana', 'dni' => '0912345678']);

    $this->assertSame(409, $result['status']);
    $this->assertFalse($result['json']['success']);
    $this->assertSame('dni_already_in_use', $result['json']['error_code']);
    $this->assertSame(myapi_t('dni_already_in_use'), $result['json']['error']);
    $this->assertSame([], $GLOBALS['myapi_test_user_saves']);
  }

  /**
   * The user's own DNI sent back unchanged is 200, even when another user has
   * the same one: duplicates may already exist, and they must not lock the
   * rest of the profile.
   */
  public function testOwnUnchangedDniIs200EvenIfDuplicated() {
    $GLOBALS['myapi_test_profile_fields'] = ['dni' => '1712345678'];
    $this->seedDnis([7 => '1712345678', 9 => '1712345678']);

    $result = $this->putOverDnis(['dni' => '1712345678', 'first_name' => 'Ana']);

    $this->assertSame(200, $result['status']);
    $this->assertCount(1, $GLOBALS['myapi_test_user_saves']);
  }

  /**
   * A DNI nobody has: 200 and saved.
   */
  public function testFreeDniIs200() {
    $GLOBALS['myapi_test_profile_fields'] = ['dni' => '1712345678'];
    $this->seedDnis([7 => '1712345678', 9 => '0912345678']);

    $result = $this->putOverDnis(['dni' => '1312345678001']);

    $this->assertSame(200, $result['status']);
    $this->assertSame('1312345678001', $result['json']['data']['dni']);
  }

  /**
   * A user with no DNI yet who sets one that is free: 200.
   */
  public function testFirstDniIs200() {
    $this->seedDnis([9 => '0912345678']);

    $this->assertSame(200, $this->putOverDnis(['dni' => '1712345678'])['status']);
  }

  /**
   * A 422 wins over a 409: an invalid field elsewhere in the body is reported
   * before the DNI is looked up.
   */
  public function testValidationRunsBeforeTheDniLookup() {
    $GLOBALS['myapi_test_profile_fields'] = ['dni' => '1712345678'];
    $this->seedDnis([7 => '1712345678', 9 => '0912345678']);

    $this->assert422($this->putOverDnis(['dni' => '0912345678', 'language' => 'fr']), 'invalid_field', 'language');
  }

  /**
   * myapi_user_dni_in_use() on its own: excludes the given user and ignores
   * other entity types and deleted rows.
   */
  public function testDniInUseHelper() {
    myapi_test_db_seed(['field_data_field_cedula' => [
      ['entity_type' => 'user', 'entity_id' => '7', 'deleted' => '0', 'field_cedula_value' => '1712345678'],
      ['entity_type' => 'node', 'entity_id' => '9', 'deleted' => '0', 'field_cedula_value' => '0912345678'],
      ['entity_type' => 'user', 'entity_id' => '9', 'deleted' => '1', 'field_cedula_value' => '1312345678'],
    ]]);

    $this->assertTrue(myapi_user_dni_in_use('1712345678', 9));
    $this->assertFalse(myapi_user_dni_in_use('1712345678', 7));
    $this->assertFalse(myapi_user_dni_in_use('0912345678', 7), 'node rows are not users');
    $this->assertFalse(myapi_user_dni_in_use('1312345678', 7), 'deleted rows do not count');
    $this->assertFalse(myapi_user_dni_in_use('9999999999', 7));
  }

  /**
   * The 11th PUT of the same user inside the window is 429 too_many_attempts,
   * and it saves nothing. The first ten — valid or not — go through.
   */
  public function testEleventhPutIs429() {
    $GLOBALS['myapi_test_flood_counting'] = TRUE;

    for ($i = 1; $i <= 10; $i++) {
      // Odd attempts invalid, even ones valid: both count.
      $body = $i % 2 ? ['language' => 'fr'] : ['first_name' => 'Ana'];
      $this->assertNotSame(429, $this->put($body)['status'], 'attempt ' . $i);
    }
    $saves = count($GLOBALS['myapi_test_user_saves']);

    $result = $this->put(['first_name' => 'Ana']);

    $this->assertSame(429, $result['status']);
    $this->assertSame('too_many_attempts', $result['json']['error_code']);
    $this->assertCount($saves, $GLOBALS['myapi_test_user_saves'], 'the 11th saved nothing');
  }

  /**
   * The counter is per user: another uid still gets through.
   */
  public function testFloodIsPerUser() {
    $GLOBALS['myapi_test_flood_counting'] = TRUE;
    for ($i = 1; $i <= 10; $i++) {
      $this->put(['first_name' => 'Ana'], 7);
    }

    $this->assertSame(429, $this->put(['first_name' => 'Ana'], 7)['status']);
    $this->assertSame(200, $this->put(['first_name' => 'Ana'], 8)['status']);
  }

  /**
   * The check and the register run before the body is validated, with the
   * event, the uid, and the default limit and window of the spec.
   */
  public function testFloodIsCheckedAndRegisteredBeforeValidation() {
    $this->put(NULL, 42);

    $this->assertSame([
      ['call' => 'is_allowed', 'event' => 'myapi_profile_update', 'threshold' => 10, 'window' => 3600, 'identifier' => '42'],
      ['call' => 'register', 'event' => 'myapi_profile_update', 'window' => 3600, 'identifier' => '42'],
    ], $GLOBALS['myapi_test_flood_calls']);
  }

  /**
   * The limit and the window are read from their Drupal variables.
   */
  public function testFloodVariablesOverrideTheDefaults() {
    $GLOBALS['myapi_test_variables'] = [
      'myapi_flood_profile_update_limit'  => 3,
      'myapi_flood_profile_update_window' => 600,
    ];

    $this->put(['first_name' => 'Ana']);

    $this->assertSame(3, $GLOBALS['myapi_test_flood_calls'][0]['threshold']);
    $this->assertSame(600, $GLOBALS['myapi_test_flood_calls'][0]['window']);
    $this->assertSame(600, $GLOBALS['myapi_test_flood_calls'][1]['window']);
  }

  /**
   * A PUT that changes language answers in the NEW language when nothing else
   * decides it: no ?lang, no Accept-Language.
   */
  public function testPutChangingLanguageAnswersInTheNewOne() {
    unset($_GET['lang'], $_SERVER['HTTP_ACCEPT_LANGUAGE']);

    $result = $this->put(['language' => 'en'], 7, ['language' => 'es']);

    $this->assertSame('Profile updated successfully.', $result['json']['message']);
    $this->assertSame('en', myapi_get_lang());
  }

  /**
   * ...but Accept-Language still outranks it, on the PUT as everywhere else.
   */
  public function testPutChangingLanguageKeepsAcceptLanguage() {
    unset($_GET['lang']);
    $_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'es';

    try {
      $result = $this->put(['language' => 'en'], 7, ['language' => 'es']);
    }
    finally {
      unset($_SERVER['HTTP_ACCEPT_LANGUAGE']);
    }

    $this->assertSame('Perfil actualizado correctamente.', $result['json']['message']);
  }

  /**
   * The edit mapping on its own: only received keys, NULL phone as an empty
   * field array.
   */
  public function testProfileEditMapping() {
    $this->assertSame([], myapi_user_profile_edit([]));
    $this->assertSame(['language' => 'es'], myapi_user_profile_edit(['language' => 'es']));
    $this->assertSame(
      ['field_nombre' => [LANGUAGE_NONE => [['value' => 'Ana']]], 'field_telefono' => [LANGUAGE_NONE => []]],
      myapi_user_profile_edit(['phone' => NULL, 'first_name' => 'Ana'])
    );
  }

  /**
   * Any key outside the five editable ones is 422 invalid_field naming it, so
   * an attempt to change mail, name, roles or uid never looks like it worked.
   */
  public function testUnknownKeyIs422() {
    foreach (['mail' => 'x@example.com', 'name' => 'x', 'roles' => [], 'uid' => 1, 'picture' => NULL] as $key => $value) {
      $this->assert422($this->put([$key => $value]), 'invalid_field', $key, $key);
    }
  }

  /**
   * An unknown key next to valid ones is still 422: nothing partial goes
   * through.
   */
  public function testUnknownKeyNextToValidOnesIs422() {
    $this->assert422($this->put(['first_name' => 'Ana', 'mail' => 'x@example.com']), 'invalid_field', 'mail');
  }

  /**
   * An empty body, an absent or unparseable one (NULL), an empty object, and a
   * JSON scalar are 422 invalid_field on 'body'.
   */
  public function testEmptyOrNonObjectBodyIs422() {
    foreach (['null' => NULL, 'empty' => [], 'string' => 'hola', 'int' => 5] as $label => $body) {
      $this->assert422($this->put($body), 'invalid_field', 'body', $label);
    }
  }

  /**
   * A JSON list has no editable keys: its first index is the unknown key.
   */
  public function testListBodyIs422() {
    $this->assert422($this->put(['Ana']), 'invalid_field', '0');
  }

  /**
   * first_name and last_name: 1 and 128 characters are accepted; empty (also
   * after trim) is too short, 129 is too long; NULL or a non-string is invalid.
   */
  public function testNameLengthBounds() {
    foreach (['first_name', 'last_name'] as $key) {
      $this->assertSame(200, $this->put([$key => 'A'])['status'], $key . ' 1');
      $this->assertSame(200, $this->put([$key => str_repeat('á', 128)])['status'], $key . ' 128 multibyte');
      $this->assert422($this->put([$key => '']), 'field_too_short', $key, $key . ' empty');
      $this->assert422($this->put([$key => '   ']), 'field_too_short', $key, $key . ' blank');
      $this->assert422($this->put([$key => str_repeat('a', 129)]), 'field_too_long', $key, $key . ' 129');
      $this->assert422($this->put([$key => NULL]), 'invalid_field', $key, $key . ' null');
      $this->assert422($this->put([$key => 12]), 'invalid_field', $key, $key . ' int');
    }
  }

  /**
   * first_name and last_name refuse control characters inside the value: a
   * line break, a tab, NUL, DEL and a C1 control. At the edges trim() removes
   * the common ones first, so those still pass.
   */
  public function testNameRefusesControlCharacters() {
    foreach (['first_name', 'last_name'] as $key) {
      $cases = [
        'newline' => "<b>x</b>\nline2",
        'carriage return' => "Ana\rMaría",
        'tab'     => "Ana\tMaría",
        'NUL'     => "Ana\0María",
        'DEL'     => "Ana\x7FMaría",
        'C1'      => "Ana\u{0085}María",
      ];
      foreach ($cases as $label => $value) {
        $this->assert422($this->put([$key => $value]), 'invalid_field', $key, $key . ' ' . $label);
      }
      $this->assertSame(200, $this->put([$key => "\tAna María\n"])['status'], $key . ' controls at the edges are trimmed');
    }
    // Only the two edge-trimmed values were saved, already clean.
    $this->assertSame([
      ['field_nombre' => [LANGUAGE_NONE => [['value' => 'Ana María']]]],
      ['field_apellidos' => [LANGUAGE_NONE => [['value' => 'Ana María']]]],
    ], array_column($GLOBALS['myapi_test_user_saves'], 'edit'));
  }

  /**
   * first_name and last_name refuse characters outside the Basic Multilingual
   * Plane (4 bytes in UTF-8): the utf8mb3 columns cannot store them, and the
   * save would end in a PDOException. Accented letters, ñ and 3-byte symbols
   * are fine.
   */
  public function testNameRefusesFourByteCharacters() {
    foreach (['first_name', 'last_name'] as $key) {
      $this->assert422($this->put([$key => 'Ana 😀']), 'invalid_field', $key, $key . ' emoji');
      $this->assert422($this->put([$key => '𝓐na']), 'invalid_field', $key, $key . ' math letter');
      $this->assertSame(200, $this->put([$key => 'Ñandú Ángel-Müller'])['status'], $key . ' accents');
      $this->assertSame(200, $this->put([$key => 'Ana €'])['status'], $key . ' 3-byte symbol');
    }
  }

  /**
   * A user_save() that throws answers a 500 in the envelope, not Drupal's
   * HTML error page, and logs the exception.
   */
  public function testSaveExceptionIs500InTheEnvelope() {
    $GLOBALS['myapi_test_user_save_fails'] = 'throw';

    $result = $this->put(['first_name' => 'Ana']);

    $this->assertSame(500, $result['status']);
    $this->assertFalse($result['json']['success']);
    $this->assertSame('server_error', $result['json']['error_code']);
    $this->assertSame(myapi_t('server_error'), $result['json']['error']);
    $this->assertCount(1, $GLOBALS['myapi_test_watchdog']);
    $this->assertSame('myapi', $GLOBALS['myapi_test_watchdog'][0]['type']);
    $this->assertSame(WATCHDOG_ERROR, $GLOBALS['myapi_test_watchdog'][0]['severity']);
    $this->assertSame('7', $GLOBALS['myapi_test_watchdog'][0]['variables']['@uid']);
  }

  /**
   * A user_save() that answers FALSE is the same 500.
   */
  public function testSaveReturningFalseIs500() {
    $GLOBALS['myapi_test_user_save_fails'] = FALSE;

    $result = $this->put(['first_name' => 'Ana']);

    $this->assertSame(500, $result['status']);
    $this->assertSame('server_error', $result['json']['error_code']);
  }

  /**
   * The length is measured after trim().
   */
  public function testNameIsTrimmedBeforeMeasuring() {
    $this->assertSame(200, $this->put(['first_name' => '  ' . str_repeat('a', 128) . '  '])['status']);
  }

  /**
   * phone: 7 and 20 characters are accepted, with digits, spaces, '+' and '-';
   * 6 is too short, 21 too long, letters or other symbols are invalid; NULL is
   * accepted (it clears the phone).
   */
  public function testPhoneBounds() {
    $this->assertSame(200, $this->put(['phone' => '1234567'])['status'], '7');
    $this->assertSame(200, $this->put(['phone' => '+593 99-123 4567 890'])['status'], '20');
    $this->assertSame(200, $this->put(['phone' => NULL])['status'], 'null');
    $this->assert422($this->put(['phone' => '123456']), 'field_too_short', 'phone', '6');
    $this->assert422($this->put(['phone' => str_repeat('1', 21)]), 'field_too_long', 'phone', '21');
    $this->assert422($this->put(['phone' => '0999abc123']), 'invalid_field', 'phone', 'letters');
    $this->assert422($this->put(['phone' => '(099) 123-4567']), 'invalid_field', 'phone', 'parentheses');
    $this->assert422($this->put(['phone' => "0999\n123456"]), 'invalid_field', 'phone', 'inner newline');
    $this->assertSame(200, $this->put(['phone' => " 0999123456\n"])['status'], 'outer whitespace is trimmed');
  }

  /**
   * phone that is not a string or NULL is invalid.
   */
  public function testPhoneNonStringIs422() {
    $this->assert422($this->put(['phone' => 999123456]), 'invalid_field', 'phone');
  }

  /**
   * dni: exactly 10 or 13 digits; 9, 11, 14, letters, NULL, an empty string
   * or a JSON number are invalid.
   */
  public function testDniBounds() {
    $this->assertSame(200, $this->put(['dni' => '1712345678'])['status'], '10');
    $this->assertSame(200, $this->put(['dni' => '1712345678001'])['status'], '13');
    $this->assertSame(200, $this->put(['dni' => ' 1712345678 '])['status'], 'trimmed');
    foreach (['9' => '171234567', '11' => '17123456780', '14' => '17123456780012', 'letters' => '17123456AB', 'empty' => '', 'null' => NULL, 'int' => 1712345678] as $label => $value) {
      $this->assert422($this->put(['dni' => $value]), 'invalid_field', 'dni', $label);
    }
  }

  /**
   * language: exactly 'es' or 'en' (after trim); anything else is invalid.
   */
  public function testLanguageValues() {
    $this->assertSame(200, $this->put(['language' => 'es'])['status'], 'es');
    $this->assertSame(200, $this->put(['language' => 'en'])['status'], 'en');
    foreach (['fr' => 'fr', 'EN' => 'EN', 'null' => NULL, 'empty' => '', 'en-US' => 'en-US', 'array' => ['en']] as $label => $value) {
      $this->assert422($this->put(['language' => $value]), 'invalid_field', 'language', $label);
    }
  }

  /**
   * Validation stops at the first error, in the order of the rules table:
   * first_name, last_name, phone, dni, language — whatever the body's order.
   */
  public function testFirstErrorWinsInRulesOrder() {
    $result = $this->put(['language' => 'fr', 'dni' => '1', 'phone' => 'x', 'last_name' => '', 'first_name' => '']);
    $this->assert422($result, 'field_too_short', 'first_name');

    $result = $this->put(['language' => 'fr', 'dni' => '1', 'phone' => '123']);
    $this->assert422($result, 'field_too_short', 'phone');
  }

  /**
   * The validator returns only the received keys, trimmed.
   */
  public function testValidatorReturnsOnlyReceivedKeysTrimmed() {
    $this->assertSame(
      ['ok' => TRUE, 'values' => ['first_name' => 'Ana', 'phone' => NULL, 'language' => 'en']],
      myapi_user_profile_validate(['language' => ' en ', 'phone' => NULL, 'first_name' => ' Ana '])
    );
  }

  /**
   * POST and DELETE are 405, before the token is even looked at.
   */
  public function testPostAndDeleteAre405() {
    foreach (['POST', 'DELETE'] as $method) {
      $result = $this->request($method);

      $this->assertSame(405, $result['status'], $method);
      $this->assertSame('method_not_allowed', $result['json']['error_code'], $method);
    }
  }

}
