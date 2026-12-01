<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/myapi.request.inc';
require_once __DIR__ . '/../../includes/myapi.response.inc';
require_once __DIR__ . '/../../includes/myapi.i18n.inc';
require_once __DIR__ . '/../../includes/myapi.token.inc';
require_once __DIR__ . '/../../includes/myapi.auth.inc';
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
  }

  protected function tearDown(): void {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    unset($_SERVER['HTTP_AUTHORIZATION'], $GLOBALS['myapi_test_profile_fields']);
    $GLOBALS['myapi_test_users'] = [];
    myapi_test_db_seed();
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
