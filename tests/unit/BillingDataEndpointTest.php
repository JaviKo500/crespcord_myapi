<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/myapi.request.inc';
require_once __DIR__ . '/../../includes/myapi.response.inc';
require_once __DIR__ . '/../../includes/myapi.i18n.inc';
require_once __DIR__ . '/../../includes/myapi.token.inc';
require_once __DIR__ . '/../../includes/myapi.auth.inc';
require_once __DIR__ . '/../../includes/myapi.unit_access.inc';
require_once __DIR__ . '/../../includes/myapi.payment_receipt.inc';
require_once __DIR__ . '/../../resources/billing_data.resource.inc';

/**
 * End-to-end unit tests for /api/v1/units/%/billing-data (SPEC 142).
 *
 * myapi_billing_data_dispatch() is called the way hook_menu() calls it, over a
 * fixture token, a fixture account, fixture profile fields and fixture rows of
 * {myapi_receipt_billing_data}. The writes apply to the fixtures (SPEC 121),
 * so a case can assert both the answer and the rows left behind.
 *
 * Fixture world: unit 45 is owned by user 3 (the token's user) and occupied by
 * user 8; unit 46 is also user 3's; unit 99 belongs to nobody the token knows.
 */
class BillingDataEndpointTest extends TestCase {

  const TOKEN = 'a-valid-access-token';
  const UID = 3;
  const OTHER_UID = 8;
  const UNIT = 45;
  const OTHER_UNIT = 46;
  const FOREIGN_UNIT = 99;

  /**
   * The ten keys of the billing_data object, in order.
   */
  const ITEM_KEYS = ['id', 'first_name', 'last_name', 'document_number', 'email', 'address', 'phone', 'active', 'created', 'changed'];

  protected function setUp(): void {
    $this->assertSame('es', myapi_get_lang(), 'suite precondition: language resolves to the default');

    myapi_test_db_seed();
    $GLOBALS['myapi_test_users'] = [];
    $GLOBALS['myapi_test_db_writes'] = [];
    $_GET = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    unset($_SERVER['HTTP_AUTHORIZATION'], $GLOBALS['myapi_test_profile_fields'], $GLOBALS['myapi_test_request_body']);
  }

  protected function tearDown(): void {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    unset($_SERVER['HTTP_AUTHORIZATION'], $GLOBALS['myapi_test_profile_fields'], $GLOBALS['myapi_test_request_body']);
    $GLOBALS['myapi_test_users'] = [];
    $GLOBALS['myapi_test_db_writes'] = [];
    myapi_test_db_seed();
    myapi_set_user_lang(NULL);
  }

  /* -------------------------------------------------------------------------
   * Fixtures.
   * ---------------------------------------------------------------------- */

  /**
   * One {myapi_receipt_billing_data} row.
   */
  private function billingRow($id, array $values = []) {
    $time = mktime(10, 15, 0, 12, 2, 2026);

    return $values + [
      'id'              => (string) $id,
      'uid'             => (string) self::UID,
      'unit_nid'        => (string) self::UNIT,
      'first_name'      => 'Name' . $id,
      'last_name'       => 'Surname' . $id,
      'document_number' => '1712345678001',
      'email'           => 'billing' . $id . '@example.com',
      'address'         => 'Address ' . $id,
      'phone'           => '+593 99 123 4567',
      'status'          => MYAPI_RECEIPT_BILLING_DATA_STATUS_INACTIVE,
      'created'         => (string) $time,
      'changed'         => (string) $time,
    ];
  }

  /**
   * Seeds the fixture world, authenticated as UID unless told otherwise.
   *
   * @param array $billing
   *   Rows of {myapi_receipt_billing_data}.
   * @param bool $authenticated
   *   Whether the request carries the token.
   */
  private function seed(array $billing = [], $authenticated = TRUE) {
    if ($authenticated) {
      $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . self::TOKEN;
    }
    $GLOBALS['myapi_test_users'][self::UID] = [
      'uid'      => (string) self::UID,
      'name'     => 'jperez',
      'mail'     => 'jperez@example.com',
      'status'   => 1,
      'language' => '',
      'roles'    => [2 => 'authenticated user'],
    ];
    $GLOBALS['myapi_test_profile_fields'] = [
      'first_name' => 'Juan',
      'last_name'  => 'Pérez',
      'dni'        => '1712345678',
      'phone'      => '+593 99 123 4567',
    ];

    myapi_test_db_seed([
      'my_api_tokens' => [[
        'id'                => '1',
        'uid'               => (string) self::UID,
        'access_token_hash' => myapi_token_hash(self::TOKEN),
        'revoked'           => '0',
        'access_expires_at' => REQUEST_TIME + 1800,
      ]],
      'field_data_field_propietario' => [
        ['entity_id' => (string) self::UNIT, 'field_propietario_target_id' => (string) self::UID, 'deleted' => '0', 'entity_type' => 'node'],
        ['entity_id' => (string) self::OTHER_UNIT, 'field_propietario_target_id' => (string) self::UID, 'deleted' => '0', 'entity_type' => 'node'],
      ],
      'field_data_field_ocupante' => [
        ['entity_id' => (string) self::UNIT, 'field_ocupante_target_id' => (string) self::OTHER_UID, 'deleted' => '0', 'entity_type' => 'node'],
      ],
      'myapi_receipt_billing_data' => $billing,
    ]);
  }

  /**
   * Runs the endpoint the way hook_menu() does.
   *
   * @param string $method
   *   HTTP method.
   * @param mixed $unit
   *   The unit segment of the route.
   * @param mixed $id
   *   The record segment, or NULL for the collection.
   */
  private function request($method = 'GET', $unit = self::UNIT, $id = NULL) {
    $_SERVER['REQUEST_METHOD'] = $method;

    return myapi_test_capture(function () use ($unit, $id) {
      if ($id === NULL) {
        myapi_billing_data_dispatch($unit);
      }
      else {
        myapi_billing_data_dispatch($unit, $id);
      }
    });
  }

  private function ids(array $result) {
    return array_column($result['json']['data']['items'], 'id');
  }

  /**
   * A complete, valid body for POST.
   */
  private function validBody(array $overrides = []) {
    return $overrides + [
      'first_name'      => 'Juan',
      'last_name'       => 'Pérez',
      'document_number' => '1712345678001',
      'email'           => 'facturas@example.com',
      'address'         => 'Av. Amazonas N34-12, Quito',
      'phone'           => '+593 99 123 4567',
    ];
  }

  /**
   * Runs the POST handler with a body, as UID on UNIT.
   *
   * myapi_request_body() reads php://input, which a unit test cannot write, so
   * the body cases call myapi_billing_data_create() — everything the
   * dispatcher does after the token and the unit — with the body as an
   * argument. The token and unit half goes through the dispatcher in the guard
   * cases below.
   *
   * The write log is reset first, so what a case reads back is this request's
   * writes only, even after earlier requests in the same case succeeded.
   */
  private function post($body, $uid = self::UID, $unit = self::UNIT) {
    $GLOBALS['myapi_test_db_writes'] = [];

    return myapi_test_capture(function () use ($body, $uid, $unit) {
      myapi_billing_data_create($uid, $unit, $body);
    });
  }

  /**
   * Runs the PUT handler with a body, as UID on UNIT. Same reason and same
   * write-log reset as post().
   */
  private function put($id, $body, $uid = self::UID, $unit = self::UNIT) {
    $GLOBALS['myapi_test_db_writes'] = [];

    return myapi_test_capture(function () use ($id, $body, $uid, $unit) {
      myapi_billing_data_update($uid, $unit, $id, $body);
    });
  }

  /**
   * Runs the DELETE handler, as UID on UNIT, with the write log reset.
   */
  private function delete($id, $uid = self::UID, $unit = self::UNIT) {
    $GLOBALS['myapi_test_db_writes'] = [];

    return myapi_test_capture(function () use ($id, $uid, $unit) {
      myapi_billing_data_delete($uid, $unit, $id);
    });
  }

  /**
   * One fixture row of the table, by id.
   */
  private function row($id) {
    foreach ($GLOBALS['myapi_test_db']['myapi_receipt_billing_data'] ?? [] as $row) {
      $row = (array) $row;
      if ((int) $row['id'] === $id) {
        return $row;
      }
    }
    $this->fail('no fixture row ' . $id);
  }

  /**
   * Asserts a 404 billing_data_not_found and that nothing was written.
   */
  private function assert404(array $result, $label = '') {
    $this->assertSame(404, $result['status'], $label);
    $this->assertFalse($result['json']['success'], $label);
    $this->assertSame('billing_data_not_found', $result['json']['error_code'], $label);
    $this->assertSame(myapi_t('billing_data_not_found'), $result['json']['error'], $label);
    $this->assertSame([], myapi_test_db_writes('myapi_receipt_billing_data'), $label . ': wrote to the table');
  }

  /**
   * The fixture rows of the table, as id => status, for one user and unit.
   */
  private function statuses($uid = self::UID, $unit = self::UNIT) {
    $statuses = [];
    foreach ($GLOBALS['myapi_test_db']['myapi_receipt_billing_data'] ?? [] as $row) {
      $row = (array) $row;
      if ((int) $row['uid'] === $uid && (int) $row['unit_nid'] === $unit) {
        $statuses[(int) $row['id']] = $row['status'];
      }
    }
    ksort($statuses);

    return $statuses;
  }

  /**
   * Asserts a 422 with the given error_code and @field, and that nothing was
   * written.
   */
  private function assert422(array $result, $error_code, $field, $label = '') {
    $this->assertSame(422, $result['status'], $label);
    $this->assertFalse($result['json']['success'], $label);
    $this->assertSame($error_code, $result['json']['error_code'], $label);
    $this->assertSame(myapi_t($error_code, ['@field' => $field]), $result['json']['error'], $label);
    $this->assertSame([], myapi_test_db_writes('myapi_receipt_billing_data'), $label . ': wrote to the table');
  }

  /* -------------------------------------------------------------------------
   * GET.
   * ---------------------------------------------------------------------- */

  /**
   * No records: items is [] and defaults carries the six profile values, with
   * address always "".
   */
  public function testGetWithoutRecordsAnswersAnEmptyListAndTheProfileDefaults() {
    $this->seed();

    $result = $this->request();

    $this->assertSame(200, $result['status']);
    $this->assertTrue($result['json']['success']);
    $this->assertSame([], $result['json']['data']['items']);
    $this->assertSame([
      'first_name'      => 'Juan',
      'last_name'       => 'Pérez',
      'document_number' => '1712345678',
      'email'           => 'jperez@example.com',
      'address'         => '',
      'phone'           => '+593 99 123 4567',
    ], $result['json']['data']['defaults']);
    $this->assertArrayNotHasKey('message', $result['json']);
  }

  /**
   * An empty profile still answers six strings.
   */
  public function testGetDefaultsFromAnEmptyProfileAreEmptyStrings() {
    $this->seed();
    $GLOBALS['myapi_test_profile_fields'] = [];

    $defaults = $this->request()['json']['data']['defaults'];

    $this->assertSame([
      'first_name'      => '',
      'last_name'       => '',
      'document_number' => '',
      'email'           => 'jperez@example.com',
      'address'         => '',
      'phone'           => '',
    ], $defaults);
  }

  /**
   * Records come by id descending, each with the ten keys, exactly one active.
   */
  public function testGetListsTheRecordsByIdDescendingWithOneActive() {
    $this->seed([
      $this->billingRow(4),
      $this->billingRow(9, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE]),
      $this->billingRow(6),
    ]);

    $result = $this->request();

    $this->assertSame(200, $result['status']);
    $this->assertSame([9, 6, 4], $this->ids($result));
    foreach ($result['json']['data']['items'] as $item) {
      $this->assertSame(self::ITEM_KEYS, array_keys($item));
    }
    $this->assertSame([TRUE, FALSE, FALSE], array_column($result['json']['data']['items'], 'active'));
  }

  /**
   * The object, value by value.
   */
  public function testGetMapsTheRowToTheObject() {
    $this->seed([
      $this->billingRow(12, [
        'first_name'      => 'Juan',
        'last_name'       => 'Pérez',
        'document_number' => '1712345678001',
        'email'           => 'facturas@example.com',
        'address'         => 'Av. Amazonas N34-12, Quito',
        'phone'           => '+593 99 123 4567',
        'status'          => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE,
        'changed'         => (string) mktime(11, 30, 5, 12, 2, 2026),
      ]),
    ]);

    $this->assertSame([[
      'id'              => 12,
      'first_name'      => 'Juan',
      'last_name'       => 'Pérez',
      'document_number' => '1712345678001',
      'email'           => 'facturas@example.com',
      'address'         => 'Av. Amazonas N34-12, Quito',
      'phone'           => '+593 99 123 4567',
      'active'          => TRUE,
      'created'         => '2026-12-02T10:15:00',
      'changed'         => '2026-12-02T11:30:05',
    ]], $this->request()['json']['data']['items']);
  }

  /**
   * Another user's records on the same unit, the same user's records on
   * another unit, and deleted records are never listed.
   */
  public function testGetListsOnlyTheUsersOwnRecordsOfThisUnitThatAreNotDeleted() {
    $this->seed([
      $this->billingRow(1, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE]),
      $this->billingRow(2, ['uid' => (string) self::OTHER_UID, 'status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE]),
      $this->billingRow(3, ['unit_nid' => (string) self::OTHER_UNIT, 'status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE]),
      $this->billingRow(4, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_DELETED]),
    ]);

    $this->assertSame([1], $this->ids($this->request()));
  }

  /**
   * An occupant gets access to the unit like an owner.
   */
  public function testAnOccupantCanReadTheUnit() {
    $this->seed([
      $this->billingRow(2, ['uid' => (string) self::OTHER_UID]),
    ]);
    $GLOBALS['myapi_test_users'][self::OTHER_UID] = ['uid' => (string) self::OTHER_UID, 'name' => 'occupant', 'mail' => 'occupant@example.com', 'status' => 1, 'language' => '', 'roles' => [2 => 'authenticated user']];
    $GLOBALS['myapi_test_db']['my_api_tokens'][0]['uid'] = (string) self::OTHER_UID;

    $result = $this->request();

    $this->assertSame(200, $result['status']);
    $this->assertSame([2], $this->ids($result));
  }

  /* -------------------------------------------------------------------------
   * Guards.
   * ---------------------------------------------------------------------- */

  /**
   * Every implemented method, on the route it belongs to.
   */
  private function implementedRequests() {
    return [
      ['GET', NULL],
      ['POST', NULL],
      ['PUT', 1],
      ['DELETE', 1],
    ];
  }

  /**
   * No token: 401 missing_authorization, on every method.
   */
  public function testWithoutTokenIs401() {
    $this->seed([], FALSE);

    foreach ($this->implementedRequests() as [$method, $id]) {
      $result = $this->request($method, self::UNIT, $id);

      $this->assertSame(401, $result['status'], $method);
      $this->assertSame('missing_authorization', $result['json']['error_code'], $method);
    }
  }

  /**
   * An unknown token: 401 invalid_token, on every method.
   */
  public function testWithAnUnknownTokenIs401() {
    $this->seed();
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer not-a-real-access-token';

    foreach ($this->implementedRequests() as [$method, $id]) {
      $result = $this->request($method, self::UNIT, $id);

      $this->assertSame(401, $result['status'], $method);
      $this->assertSame('invalid_token', $result['json']['error_code'], $method);
    }
  }

  /**
   * A unit the user neither owns nor occupies: 403 unit_access_denied, on
   * every method, and nothing written.
   */
  public function testAForeignUnitIs403() {
    $this->seed();

    foreach ($this->implementedRequests() as [$method, $id]) {
      $result = $this->request($method, self::FOREIGN_UNIT, $id);

      $this->assertSame(403, $result['status'], $method);
      $this->assertSame('unit_access_denied', $result['json']['error_code'], $method);
    }
    $this->assertSame([], myapi_test_db_writes('myapi_receipt_billing_data'));
  }

  /**
   * A unit segment that only starts with the user's unit is not that unit.
   */
  public function testANonNumericUnitSegmentIs403() {
    $this->seed();

    foreach ([self::UNIT . 'abc', '-' . self::UNIT, '', ' ' . self::UNIT] as $unit) {
      $result = $this->request('GET', $unit);

      $this->assertSame(403, $result['status'], var_export($unit, TRUE));
      $this->assertSame('unit_access_denied', $result['json']['error_code']);
    }
  }

  /**
   * PUT and DELETE on the collection, GET and POST on a record, and any other
   * method: 405 method_not_allowed.
   */
  public function testMethodsThatDoNotFitTheRouteAre405() {
    $this->seed([$this->billingRow(1, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE])]);

    $cases = [
      ['PUT', NULL],
      ['DELETE', NULL],
      ['PATCH', NULL],
      ['GET', 1],
      ['POST', 1],
      ['PATCH', 1],
    ];
    foreach ($cases as [$method, $id]) {
      $result = $this->request($method, self::UNIT, $id);

      $this->assertSame(405, $result['status'], $method . ' ' . var_export($id, TRUE));
      $this->assertSame('method_not_allowed', $result['json']['error_code']);
    }
  }

  /* -------------------------------------------------------------------------
   * POST: validation.
   * ---------------------------------------------------------------------- */

  /**
   * Each of the six keys is required: missing_field naming it.
   */
  public function testPostWithoutAnyOfTheSixKeysIs422MissingField() {
    $this->seed();

    foreach (array_keys($this->validBody()) as $key) {
      $body = $this->validBody();
      unset($body[$key]);

      $this->assert422($this->post($body), 'missing_field', $key, $key);
    }
  }

  /**
   * An empty object is missing its first key.
   */
  public function testPostWithAnEmptyObjectIs422MissingFirstName() {
    $this->seed();

    $this->assert422($this->post([]), 'missing_field', 'first_name');
  }

  /**
   * No body, or a body that is not an object: invalid_field 'body'.
   */
  public function testPostWithoutAnObjectBodyIs422() {
    $this->seed();

    foreach ([NULL, 'text', 12, TRUE] as $body) {
      $this->assert422($this->post($body), 'invalid_field', 'body', var_export($body, TRUE));
    }
  }

  /**
   * A key outside the six is invalid_field naming it, 'active' included.
   */
  public function testPostWithAnUnknownKeyIs422() {
    $this->seed();

    foreach (['active' => TRUE, 'uid' => 8, 'status' => 'active', 'id' => 1, 'unit_nid' => 46] as $key => $value) {
      $this->assert422($this->post($this->validBody([$key => $value])), 'invalid_field', $key, $key);
    }
  }

  /**
   * null and "" are refused on every key.
   */
  public function testPostWithNullOrEmptyValuesIs422() {
    $this->seed();

    foreach (array_keys($this->validBody()) as $key) {
      $this->assert422($this->post($this->validBody([$key => NULL])), 'invalid_field', $key, $key . ' null');

      $result = $this->post($this->validBody([$key => '']));
      $this->assertSame(422, $result['status'], $key . ' ""');
      $this->assertSame([], myapi_test_db_writes('myapi_receipt_billing_data'));
    }
  }

  /**
   * Non-string values are invalid_field.
   */
  public function testPostWithNonStringValuesIs422() {
    $this->seed();

    foreach (array_keys($this->validBody()) as $key) {
      foreach ([1712345678, ['a'], TRUE] as $value) {
        $this->assert422($this->post($this->validBody([$key => $value])), 'invalid_field', $key, $key);
      }
    }
  }

  /**
   * Validation stops at the first error, in the order of the rules table.
   */
  public function testPostReportsTheFirstErrorInTableOrder() {
    $this->seed();

    $body = $this->validBody(['phone' => 'x', 'email' => 'x', 'last_name' => '']);

    $this->assert422($this->post($body), 'field_too_short', 'last_name');
  }

  /**
   * first_name and last_name: 1 to 128 characters after trim, no control and
   * no 4-byte characters.
   */
  public function testPostNameLimits() {
    $this->seed();

    foreach (['first_name', 'last_name'] as $key) {
      $this->assertSame(201, $this->post($this->validBody([$key => 'J']))['status'], $key . ' 1');
      $this->assertSame(201, $this->post($this->validBody([$key => str_repeat('ñ', 128)]))['status'], $key . ' 128');
      $this->assert422($this->post($this->validBody([$key => str_repeat('a', 129)])), 'field_too_long', $key, $key . ' 129');
      $this->assert422($this->post($this->validBody([$key => '   '])), 'field_too_short', $key, $key . ' blank');
      $this->assert422($this->post($this->validBody([$key => "Ju\x07an"])), 'invalid_field', $key, $key . ' control');
      $this->assert422($this->post($this->validBody([$key => "Juan \u{1F600}"])), 'invalid_field', $key, $key . ' 4-byte');
    }
  }

  /**
   * document_number: exactly 10 or 13 digits.
   */
  public function testPostDocumentNumberLimits() {
    $this->seed();

    $this->assertSame(201, $this->post($this->validBody(['document_number' => '1712345678']))['status'], '10 digits');
    $this->assertSame(201, $this->post($this->validBody(['document_number' => '1712345678001']))['status'], '13 digits');
    $this->assertSame(201, $this->post($this->validBody(['document_number' => ' 1712345678 ']))['status'], 'trimmed');

    foreach (['171234567', '17123456780', '17123456780012', '171234567A', '1712-345678'] as $value) {
      $this->assert422($this->post($this->validBody(['document_number' => $value])), 'invalid_field', 'document_number', $value);
    }
  }

  /**
   * email: 1 to 254 characters and a valid address.
   */
  public function testPostEmailLimits() {
    $this->seed();

    // 64 + 1 + 189 = 254 characters, every label under 64.
    $domain = str_repeat('b', 63) . '.' . str_repeat('c', 63) . '.' . str_repeat('d', 57) . '.com';
    $email254 = str_repeat('a', 64) . '@' . $domain;
    $this->assertSame(254, strlen($email254), 'fixture sanity');

    $this->assertSame(201, $this->post($this->validBody(['email' => $email254]))['status'], '254');
    $this->assert422($this->post($this->validBody(['email' => 'a' . $email254])), 'field_too_long', 'email', '255');
    $this->assert422($this->post($this->validBody(['email' => 'facturas.example.com'])), 'invalid_field', 'email', 'no @');
    $this->assert422($this->post($this->validBody(['email' => '  '])), 'field_too_short', 'email', 'blank');
  }

  /**
   * address: 1 to 255 characters, no control and no 4-byte characters.
   */
  public function testPostAddressLimits() {
    $this->seed();

    $this->assertSame(201, $this->post($this->validBody(['address' => 'A']))['status'], '1');
    $this->assertSame(201, $this->post($this->validBody(['address' => str_repeat('é', 255)]))['status'], '255');
    $this->assert422($this->post($this->validBody(['address' => str_repeat('a', 256)])), 'field_too_long', 'address', '256');
    $this->assert422($this->post($this->validBody(['address' => ''])), 'field_too_short', 'address', 'empty');
    $this->assert422($this->post($this->validBody(['address' => "Av.\nAmazonas"])), 'invalid_field', 'address', 'newline');
    $this->assert422($this->post($this->validBody(['address' => "Av. \u{1F3E0}"])), 'invalid_field', 'address', '4-byte');
  }

  /**
   * phone: 7 to 20 characters of digits, spaces, '+' and '-'.
   */
  public function testPostPhoneLimits() {
    $this->seed();

    $this->assertSame(201, $this->post($this->validBody(['phone' => '0999999']))['status'], '7');
    $this->assertSame(201, $this->post($this->validBody(['phone' => '+593 99-123-4567 890']))['status'], '20');
    $this->assert422($this->post($this->validBody(['phone' => '099999'])), 'field_too_short', 'phone', '6');
    $this->assert422($this->post($this->validBody(['phone' => '+593 99-123-4567 8901'])), 'field_too_long', 'phone', '21');
    $this->assert422($this->post($this->validBody(['phone' => '0999 ABC 999'])), 'invalid_field', 'phone', 'letters');
  }

  /* -------------------------------------------------------------------------
   * POST: saving.
   * ---------------------------------------------------------------------- */

  /**
   * The first record: 201 with the message, first in items and active, the
   * values trimmed, uid and unit from the token and the route.
   */
  public function testPostCreatesTheFirstRecordAsActive() {
    $this->seed();

    $result = $this->post($this->validBody(['first_name' => '  Juan  ', 'phone' => ' +593 99 123 4567 ']));

    $this->assertSame(201, $result['status']);
    $this->assertTrue($result['json']['success']);
    $this->assertSame(myapi_t('billing_data_created'), $result['json']['message']);
    $this->assertSame('Datos de facturación guardados.', $result['json']['message']);

    $items = $result['json']['data']['items'];
    $this->assertCount(1, $items);
    $this->assertSame(self::ITEM_KEYS, array_keys($items[0]));
    $this->assertSame([
      'first_name'      => 'Juan',
      'last_name'       => 'Pérez',
      'document_number' => '1712345678001',
      'email'           => 'facturas@example.com',
      'address'         => 'Av. Amazonas N34-12, Quito',
      'phone'           => '+593 99 123 4567',
      'active'          => TRUE,
    ], array_intersect_key($items[0], array_flip(['first_name', 'last_name', 'document_number', 'email', 'address', 'phone', 'active'])));
    $this->assertSame(format_date(REQUEST_TIME, 'custom', 'Y-m-d\TH:i:s'), $items[0]['created']);
    $this->assertSame($items[0]['created'], $items[0]['changed']);
    $this->assertArrayHasKey('defaults', $result['json']['data']);

    $inserts = array_values(array_filter(myapi_test_db_writes('myapi_receipt_billing_data'), function ($write) {
      return $write['call'] === 'db_insert';
    }));
    $this->assertCount(1, $inserts);
    $this->assertSame(self::UID, $inserts[0]['rows'][0]['uid']);
    $this->assertSame(self::UNIT, $inserts[0]['rows'][0]['unit_nid']);
  }

  /**
   * A second record becomes the active one and the first goes inactive.
   */
  public function testASecondPostLeavesOnlyTheNewRecordActive() {
    $this->seed();

    $this->post($this->validBody(['first_name' => 'First']));
    $result = $this->post($this->validBody(['first_name' => 'Second']));

    $this->assertSame(201, $result['status']);
    $items = $result['json']['data']['items'];
    $this->assertSame(['Second', 'First'], array_column($items, 'first_name'));
    $this->assertSame([TRUE, FALSE], array_column($items, 'active'));
    $this->assertSame([
      1 => MYAPI_RECEIPT_BILLING_DATA_STATUS_INACTIVE,
      2 => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE,
    ], $this->statuses());
  }

  /**
   * Two active rows left by a race are both deactivated by the next POST.
   */
  public function testAPostHealsTwoActiveRows() {
    $this->seed([
      $this->billingRow(1, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE]),
      $this->billingRow(2, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE]),
    ]);

    $this->post($this->validBody());

    $this->assertSame([
      1 => MYAPI_RECEIPT_BILLING_DATA_STATUS_INACTIVE,
      2 => MYAPI_RECEIPT_BILLING_DATA_STATUS_INACTIVE,
      3 => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE,
    ], $this->statuses());
  }

  /**
   * A POST leaves alone the active record of another user on the same unit,
   * the same user's on another unit, and deleted records.
   */
  public function testAPostTouchesOnlyTheUsersRecordsOfThisUnit() {
    $other_user = $this->billingRow(1, ['uid' => (string) self::OTHER_UID, 'status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE]);
    $other_unit = $this->billingRow(2, ['unit_nid' => (string) self::OTHER_UNIT, 'status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE]);
    $deleted = $this->billingRow(3, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_DELETED]);
    $this->seed([$other_user, $other_unit, $deleted]);

    $result = $this->post($this->validBody());

    $this->assertSame([4], $this->ids($result));
    $this->assertSame([1 => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE], $this->statuses(self::OTHER_UID));
    $this->assertSame([2 => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE], $this->statuses(self::UID, self::OTHER_UNIT));
    $this->assertSame([
      3 => MYAPI_RECEIPT_BILLING_DATA_STATUS_DELETED,
      4 => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE,
    ], $this->statuses());
  }

  /**
   * Deactivating another record does not touch its 'changed'.
   */
  public function testDeactivatingARecordKeepsItsChangedTime() {
    $before = $this->billingRow(1, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE]);
    $this->seed([$before]);

    $items = $this->post($this->validBody())['json']['data']['items'];

    $this->assertSame(1, $items[1]['id']);
    $this->assertSame(format_date((int) $before['changed'], 'custom', 'Y-m-d\TH:i:s'), $items[1]['changed']);
  }

  /**
   * A failed write rolls back, is logged, and answers 500 server_error.
   */
  public function testAFailedWriteRollsBackAndIs500() {
    $this->seed([$this->billingRow(1, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE])]);
    $GLOBALS['myapi_test_transaction_rollbacks'] = 0;
    $GLOBALS['myapi_test_watchdog'] = [];
    myapi_test_db_fail_writes('myapi_receipt_billing_data');

    try {
      $result = $this->post($this->validBody());
    }
    finally {
      myapi_test_db_fail_writes([]);
    }

    $this->assertSame(500, $result['status']);
    $this->assertSame('server_error', $result['json']['error_code']);
    $this->assertSame(1, $GLOBALS['myapi_test_transaction_rollbacks']);
    $this->assertNotEmpty($GLOBALS['myapi_test_watchdog']);
    $this->assertSame(0, $GLOBALS['myapi_test_transactions_open'] ?? 0, 'the transaction is closed');
  }

  /**
   * The message in English.
   */
  public function testTheCreatedMessageIsTranslated() {
    $this->assertSame('Billing data saved.', myapi_t('billing_data_created', [], 'en'));
  }

  /* -------------------------------------------------------------------------
   * PUT: editing.
   * ---------------------------------------------------------------------- */

  /**
   * Only address sent: address and changed move, the other five keys and the
   * active flag stay.
   */
  public function testPutWithOnlyAddressChangesOnlyTheAddressAndChanged() {
    $before = $this->billingRow(5, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE]);
    $this->seed([$before]);

    $result = $this->put(5, ['address' => '  Calle Larga 7-89  ']);

    $this->assertSame(200, $result['status']);
    $this->assertSame(myapi_t('billing_data_updated'), $result['json']['message']);
    $this->assertSame('Datos de facturación actualizados.', $result['json']['message']);

    $item = $result['json']['data']['items'][0];
    $this->assertSame('Calle Larga 7-89', $item['address']);
    $this->assertTrue($item['active']);
    $this->assertSame(format_date(REQUEST_TIME, 'custom', 'Y-m-d\TH:i:s'), $item['changed']);
    $this->assertSame(format_date((int) $before['created'], 'custom', 'Y-m-d\TH:i:s'), $item['created']);
    foreach (['first_name', 'last_name', 'document_number', 'email', 'phone'] as $key) {
      $this->assertSame($before[$key], $item[$key], $key);
    }

    $updates = myapi_test_db_writes('myapi_receipt_billing_data');
    $this->assertCount(1, $updates);
    $this->assertSame('db_update', $updates[0]['call']);
    $this->assertSame(1, $updates[0]['changed'], 'one row');
  }

  /**
   * All six keys sent: all six change.
   */
  public function testPutWithTheSixKeysChangesThemAll() {
    $this->seed([$this->billingRow(5, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE])]);

    $body = $this->validBody();
    $result = $this->put(5, $body);

    $this->assertSame(200, $result['status']);
    $item = $result['json']['data']['items'][0];
    $this->assertSame($body, array_intersect_key($item, $body));
    $row = $this->row(5);
    $this->assertSame($body, array_intersect_key($row, $body));
    $this->assertSame(MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE, $row['status']);
  }

  /**
   * Editing an inactive record without 'active' leaves it inactive, and the
   * active one stays active.
   */
  public function testPutOnAnInactiveRecordLeavesItInactive() {
    $this->seed([
      $this->billingRow(1),
      $this->billingRow(2, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE]),
    ]);

    $result = $this->put(1, ['first_name' => 'Edited']);

    $this->assertSame(200, $result['status']);
    $this->assertSame([
      1 => MYAPI_RECEIPT_BILLING_DATA_STATUS_INACTIVE,
      2 => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE,
    ], $this->statuses());
    $this->assertSame('Edited', $this->row(1)['first_name']);
  }

  /**
   * An empty object, or no object at all: invalid_field 'body', nothing saved.
   */
  public function testPutWithoutEditableKeysIs422() {
    $this->seed([$this->billingRow(5)]);

    foreach ([[], NULL, 'text', 12] as $body) {
      $this->assert422($this->put(5, $body), 'invalid_field', 'body', var_export($body, TRUE));
    }
  }

  /**
   * A key outside the six is invalid_field naming it, even next to valid
   * ones, and nothing is saved.
   */
  public function testPutWithAnUnknownKeyIs422() {
    $this->seed([$this->billingRow(5)]);

    foreach (['uid' => 8, 'status' => 'deleted', 'id' => 9, 'unit_nid' => 46, 'created' => 1] as $key => $value) {
      $this->assert422($this->put(5, ['address' => 'Calle Larga', $key => $value]), 'invalid_field', $key, $key);
    }
    $this->assertSame('Address 5', $this->row(5)['address']);
  }

  /**
   * null or "" on any key: 422, nothing saved, even when another key is valid.
   */
  public function testPutWithNullOrEmptyValuesIs422() {
    $this->seed([$this->billingRow(5)]);

    foreach (array_keys($this->validBody()) as $key) {
      foreach ([NULL, ''] as $value) {
        $body = ($key === 'address' ? ['phone' => '0999999999'] : ['address' => 'Calle Larga']) + [$key => $value];
        $result = $this->put(5, $body);

        $label = $key . ' ' . var_export($value, TRUE);
        $this->assertSame(422, $result['status'], $label);
        $this->assertSame(myapi_t($result['json']['error_code'], ['@field' => $key]), $result['json']['error'], $label . ': names the key');
        $this->assertSame([], myapi_test_db_writes('myapi_receipt_billing_data'), $label);
      }
    }
    $this->assertSame('Address 5', $this->row(5)['address']);
  }

  /**
   * The same rules as POST apply to each key sent.
   */
  public function testPutAppliesTheSameRules() {
    $this->seed([$this->billingRow(5)]);

    $this->assert422($this->put(5, ['first_name' => str_repeat('a', 129)]), 'field_too_long', 'first_name');
    $this->assert422($this->put(5, ['document_number' => '12345678901']), 'invalid_field', 'document_number');
    $this->assert422($this->put(5, ['email' => 'no-at-sign']), 'invalid_field', 'email');
    $this->assert422($this->put(5, ['phone' => '099999']), 'field_too_short', 'phone');
    $this->assert422($this->put(5, ['address' => str_repeat('a', 256)]), 'field_too_long', 'address');
  }

  /**
   * An id of another user, of another unit, that does not exist, that is
   * deleted, or that is not a positive integer: 404, nothing saved.
   */
  public function testPutOnARecordThatIsNotTheUsersIs404() {
    $this->seed([
      $this->billingRow(1, ['uid' => (string) self::OTHER_UID]),
      $this->billingRow(2, ['unit_nid' => (string) self::OTHER_UNIT]),
      $this->billingRow(3, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_DELETED]),
    ]);

    foreach ([1 => 'other user', 2 => 'other unit', 3 => 'deleted', 99 => 'missing', '0' => 'zero', '2x' => 'suffix', '-2' => 'negative'] as $id => $label) {
      $this->assert404($this->put($id, ['address' => 'Calle Larga']), $label);
    }
    $this->assertSame('Address 1', $this->row(1)['address']);
    $this->assertSame('Address 2', $this->row(2)['address']);
    $this->assertSame('Address 3', $this->row(3)['address']);
  }

  /**
   * The 404 comes before the body is looked at.
   */
  public function testPutOnAForeignRecordIs404EvenWithAnInvalidBody() {
    $this->seed([$this->billingRow(1, ['uid' => (string) self::OTHER_UID])]);

    $this->assert404($this->put(1, ['nope' => TRUE]));
  }

  /**
   * A failed update rolls back, is logged, and answers 500 server_error.
   */
  public function testAFailedUpdateIs500() {
    $this->seed([$this->billingRow(5)]);
    $GLOBALS['myapi_test_transaction_rollbacks'] = 0;
    $GLOBALS['myapi_test_watchdog'] = [];
    myapi_test_db_fail_writes('myapi_receipt_billing_data');

    try {
      $result = $this->put(5, ['address' => 'Calle Larga']);
    }
    finally {
      myapi_test_db_fail_writes([]);
    }

    $this->assertSame(500, $result['status']);
    $this->assertSame('server_error', $result['json']['error_code']);
    $this->assertSame(1, $GLOBALS['myapi_test_transaction_rollbacks']);
    $this->assertNotEmpty($GLOBALS['myapi_test_watchdog']);
  }

  /* -------------------------------------------------------------------------
   * PUT: activation.
   * ---------------------------------------------------------------------- */

  /**
   * "active": true on an inactive record makes it the only active one, and
   * selecting it is not an edit: its 'changed' stays.
   */
  public function testPutActiveTrueOnAnInactiveRecordMakesItTheOnlyActive() {
    $inactive = $this->billingRow(1);
    $this->seed([
      $inactive,
      $this->billingRow(2, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE]),
      $this->billingRow(3),
    ]);

    $result = $this->put(1, ['active' => TRUE]);

    $this->assertSame(200, $result['status']);
    $this->assertSame(myapi_t('billing_data_updated'), $result['json']['message']);
    $this->assertSame([3, 2, 1], $this->ids($result));
    $this->assertSame([FALSE, FALSE, TRUE], array_column($result['json']['data']['items'], 'active'));
    $this->assertSame([
      1 => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE,
      2 => MYAPI_RECEIPT_BILLING_DATA_STATUS_INACTIVE,
      3 => MYAPI_RECEIPT_BILLING_DATA_STATUS_INACTIVE,
    ], $this->statuses());
    $this->assertSame($inactive['changed'], $this->row(1)['changed']);
  }

  /**
   * "active": true on the record that is already active changes nothing and
   * writes nothing.
   */
  public function testPutActiveTrueOnTheActiveRecordWritesNothing() {
    $this->seed([
      $this->billingRow(1),
      $this->billingRow(2, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE]),
    ]);

    $result = $this->put(2, ['active' => TRUE]);

    $this->assertSame(200, $result['status']);
    $this->assertSame([2, 1], $this->ids($result));
    $this->assertSame([TRUE, FALSE], array_column($result['json']['data']['items'], 'active'));
    $this->assertSame([], myapi_test_db_writes('myapi_receipt_billing_data'));
  }

  /**
   * Any 'active' other than the boolean true: 422 invalid_field 'active',
   * nothing saved.
   */
  public function testPutActiveOtherThanTrueIs422() {
    $this->seed([
      $this->billingRow(1),
      $this->billingRow(2, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE]),
    ]);

    foreach ([FALSE, 'true', 1, NULL, [TRUE]] as $value) {
      $this->assert422($this->put(1, ['active' => $value]), 'invalid_field', 'active', var_export($value, TRUE));
      $this->assert422($this->put(2, ['active' => $value]), 'invalid_field', 'active', 'on the active one: ' . var_export($value, TRUE));
    }
    $this->assertSame([
      1 => MYAPI_RECEIPT_BILLING_DATA_STATUS_INACTIVE,
      2 => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE,
    ], $this->statuses());
  }

  /**
   * 'active' together with other keys: the keys and 'changed' are saved and
   * the record becomes the only active one, in one transaction.
   */
  public function testPutActiveTogetherWithOtherKeysSavesBoth() {
    $this->seed([
      $this->billingRow(1),
      $this->billingRow(2, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE]),
    ]);

    $result = $this->put(1, ['address' => 'Calle Larga 7-89', 'active' => TRUE]);

    $this->assertSame(200, $result['status']);
    $row = $this->row(1);
    $this->assertSame('Calle Larga 7-89', $row['address']);
    $this->assertSame(REQUEST_TIME, $row['changed']);
    $this->assertSame([
      1 => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE,
      2 => MYAPI_RECEIPT_BILLING_DATA_STATUS_INACTIVE,
    ], $this->statuses());
  }

  /**
   * 'active' next to an invalid key: the key's error, and nothing saved —
   * not even the activation.
   */
  public function testPutActiveWithAnInvalidKeySavesNothing() {
    $this->seed([
      $this->billingRow(1),
      $this->billingRow(2, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE]),
    ]);

    $this->assert422($this->put(1, ['active' => TRUE, 'phone' => 'abc']), 'field_too_short', 'phone');
    $this->assertSame([
      1 => MYAPI_RECEIPT_BILLING_DATA_STATUS_INACTIVE,
      2 => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE,
    ], $this->statuses());
  }

  /**
   * Activation touches only the user's records of this unit, and also heals
   * two active rows left by a race.
   */
  public function testPutActivationTouchesOnlyTheUsersRecordsOfThisUnit() {
    $this->seed([
      $this->billingRow(1, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE]),
      $this->billingRow(2, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE]),
      $this->billingRow(3),
      $this->billingRow(4, ['uid' => (string) self::OTHER_UID, 'status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE]),
      $this->billingRow(5, ['unit_nid' => (string) self::OTHER_UNIT, 'status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE]),
    ]);

    $this->put(3, ['active' => TRUE]);

    $this->assertSame([
      1 => MYAPI_RECEIPT_BILLING_DATA_STATUS_INACTIVE,
      2 => MYAPI_RECEIPT_BILLING_DATA_STATUS_INACTIVE,
      3 => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE,
    ], $this->statuses());
    $this->assertSame([4 => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE], $this->statuses(self::OTHER_UID));
    $this->assertSame([5 => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE], $this->statuses(self::UID, self::OTHER_UNIT));
  }

  /**
   * A failed activation rolls back, is logged, and answers 500 server_error.
   */
  public function testAFailedActivationIs500() {
    $this->seed([
      $this->billingRow(1),
      $this->billingRow(2, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE]),
    ]);
    $GLOBALS['myapi_test_transaction_rollbacks'] = 0;
    $GLOBALS['myapi_test_watchdog'] = [];
    myapi_test_db_fail_writes('myapi_receipt_billing_data');

    try {
      $result = $this->put(1, ['active' => TRUE]);
    }
    finally {
      myapi_test_db_fail_writes([]);
    }

    $this->assertSame(500, $result['status']);
    $this->assertSame('server_error', $result['json']['error_code']);
    $this->assertSame(1, $GLOBALS['myapi_test_transaction_rollbacks']);
    $this->assertNotEmpty($GLOBALS['myapi_test_watchdog']);
  }

  /**
   * The messages in English.
   */
  public function testTheUpdateMessagesAreTranslated() {
    $this->assertSame('Billing data updated.', myapi_t('billing_data_updated', [], 'en'));
    $this->assertSame('Billing data not found.', myapi_t('billing_data_not_found', [], 'en'));
  }

  /* -------------------------------------------------------------------------
   * DELETE.
   * ---------------------------------------------------------------------- */

  /**
   * Deleting an inactive record takes it out of items, leaves the active one
   * as it was, and keeps the row as 'deleted'.
   */
  public function testDeleteOfAnInactiveRecordKeepsTheActiveOne() {
    $this->seed([
      $this->billingRow(1),
      $this->billingRow(2, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE]),
    ]);

    $result = $this->delete(1);

    $this->assertSame(200, $result['status']);
    $this->assertSame(myapi_t('billing_data_deleted'), $result['json']['message']);
    $this->assertSame('Datos de facturación eliminados.', $result['json']['message']);
    $this->assertSame([2], $this->ids($result));
    $this->assertSame([TRUE], array_column($result['json']['data']['items'], 'active'));
    $this->assertSame([
      1 => MYAPI_RECEIPT_BILLING_DATA_STATUS_DELETED,
      2 => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE,
    ], $this->statuses());
  }

  /**
   * Deleting the active record promotes the remaining one with the highest
   * id, whether it is above or below the deleted one.
   */
  public function testDeleteOfTheActiveRecordPromotesTheHighestRemainingId() {
    $this->seed([
      $this->billingRow(1),
      $this->billingRow(2, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE]),
      $this->billingRow(3),
      $this->billingRow(4),
      $this->billingRow(6, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_DELETED]),
    ]);

    $result = $this->delete(2);

    $this->assertSame([4, 3, 1], $this->ids($result));
    $this->assertSame([TRUE, FALSE, FALSE], array_column($result['json']['data']['items'], 'active'));

    $result = $this->delete(4);

    $this->assertSame([3, 1], $this->ids($result));
    $this->assertSame([TRUE, FALSE], array_column($result['json']['data']['items'], 'active'));
    $this->assertSame(MYAPI_RECEIPT_BILLING_DATA_STATUS_DELETED, $this->row(6)['status'], 'a deleted row is never promoted');
  }

  /**
   * With two active rows left by a race, deleting one leaves the other as the
   * only active one: the inactive record is not promoted on top of it.
   */
  public function testDeleteOfOneOfTwoActiveRowsPromotesNothing() {
    $this->seed([
      $this->billingRow(1, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE]),
      $this->billingRow(2, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE]),
      $this->billingRow(3),
    ]);

    $result = $this->delete(2);

    $this->assertSame(200, $result['status']);
    $this->assertSame([
      1 => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE,
      2 => MYAPI_RECEIPT_BILLING_DATA_STATUS_DELETED,
      3 => MYAPI_RECEIPT_BILLING_DATA_STATUS_INACTIVE,
    ], $this->statuses());
    $this->assertSame([3, 1], $this->ids($result));
    $this->assertSame([FALSE, TRUE], array_column($result['json']['data']['items'], 'active'));
  }

  /**
   * Every UPDATE by id carries uid, unit and status <> 'deleted': a write on a
   * deleted record, or on another user's or unit's, changes nothing. This is
   * what keeps a PUT racing a DELETE from bringing the deleted record back.
   */
  public function testAnUpdateByIdNeverReachesADeletedOrForeignRecord() {
    $this->seed([
      $this->billingRow(1, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_DELETED]),
      $this->billingRow(2, ['uid' => (string) self::OTHER_UID]),
      $this->billingRow(3, ['unit_nid' => (string) self::OTHER_UNIT]),
      $this->billingRow(4),
    ]);

    foreach ([1, 2, 3] as $id) {
      myapi_billing_data_update_record(self::UID, self::UNIT, $id, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE]);
    }
    $this->assertSame(MYAPI_RECEIPT_BILLING_DATA_STATUS_DELETED, $this->row(1)['status'], 'deleted');
    $this->assertSame(MYAPI_RECEIPT_BILLING_DATA_STATUS_INACTIVE, $this->row(2)['status'], 'other user');
    $this->assertSame(MYAPI_RECEIPT_BILLING_DATA_STATUS_INACTIVE, $this->row(3)['status'], 'other unit');

    myapi_billing_data_update_record(self::UID, self::UNIT, 4, ['address' => 'Calle Larga']);
    $this->assertSame('Calle Larga', $this->row(4)['address']);
  }

  /**
   * PUT and DELETE re-read the record with FOR UPDATE inside the transaction,
   * which is what the 404 for a record deleted concurrently rests on.
   */
  public function testPutAndDeleteLockTheRecordInsideTheTransaction() {
    $this->seed([
      $this->billingRow(1),
      $this->billingRow(2, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE]),
    ]);

    $GLOBALS['myapi_test_db_locks'] = [];
    $this->put(1, ['address' => 'Calle Larga']);
    $this->assertSame([['table' => 'myapi_receipt_billing_data', 'in_transaction' => TRUE]], $GLOBALS['myapi_test_db_locks'], 'PUT');

    $GLOBALS['myapi_test_db_locks'] = [];
    $this->delete(1);
    $this->assertSame([['table' => 'myapi_receipt_billing_data', 'in_transaction' => TRUE]], $GLOBALS['myapi_test_db_locks'], 'DELETE');
  }

  /**
   * Two identical PUTs in a row both answer 200.
   *
   * The second one changes no column, so MySQL reports 0 affected rows. The
   * fixture database counts matched rows and cannot reproduce that 0; what
   * this case pins down is that the answer does not come from the UPDATE's
   * count at all (myapi_billing_data_update_record() returns nothing). The
   * real 0 was checked against MariaDB with curl.
   */
  public function testTwoIdenticalPutsBothAnswer200() {
    $this->seed([$this->billingRow(5, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE])]);

    $first = $this->put(5, ['address' => 'Calle Larga 7-89', 'active' => TRUE]);
    $second = $this->put(5, ['address' => 'Calle Larga 7-89', 'active' => TRUE]);

    $this->assertSame(200, $first['status']);
    $this->assertSame(200, $second['status']);
    $this->assertSame($first['json']['data'], $second['json']['data']);
  }

  /**
   * The promotion never reaches another user's or another unit's records.
   */
  public function testDeletePromotesOnlyTheUsersRecordsOfThisUnit() {
    $this->seed([
      $this->billingRow(1),
      $this->billingRow(2, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE]),
      $this->billingRow(3, ['uid' => (string) self::OTHER_UID]),
      $this->billingRow(4, ['unit_nid' => (string) self::OTHER_UNIT]),
    ]);

    $this->delete(2);

    $this->assertSame([
      1 => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE,
      2 => MYAPI_RECEIPT_BILLING_DATA_STATUS_DELETED,
    ], $this->statuses());
    $this->assertSame([3 => MYAPI_RECEIPT_BILLING_DATA_STATUS_INACTIVE], $this->statuses(self::OTHER_UID));
    $this->assertSame([4 => MYAPI_RECEIPT_BILLING_DATA_STATUS_INACTIVE], $this->statuses(self::UID, self::OTHER_UNIT));
  }

  /**
   * Deleting the only record leaves items empty, the row in the table as
   * 'deleted', and the receipt back on the profile.
   */
  public function testDeleteOfTheOnlyRecordLeavesNoActiveOne() {
    $this->seed([$this->billingRow(1, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE])]);

    $result = $this->delete(1);

    $this->assertSame(200, $result['status']);
    $this->assertSame([], $result['json']['data']['items']);
    $this->assertArrayHasKey('defaults', $result['json']['data']);
    $this->assertSame([1 => MYAPI_RECEIPT_BILLING_DATA_STATUS_DELETED], $this->statuses());

    $snapshot = myapi_payment_receipt_billing_snapshot(self::UID, self::UNIT);
    $this->assertNull($snapshot['billing_data_id']);
    $this->assertSame('Juan', $snapshot['snapshot']['first_name']);
  }

  /**
   * PUT and DELETE on a record that is already deleted: 404.
   */
  public function testPutOrDeleteOnADeletedRecordIs404() {
    $this->seed([
      $this->billingRow(1),
      $this->billingRow(2, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE]),
    ]);
    $this->delete(1);

    $this->assert404($this->delete(1), 'DELETE');
    $this->assert404($this->put(1, ['address' => 'Calle Larga']), 'PUT');
    $this->assert404($this->put(1, ['active' => TRUE]), 'PUT active');
    $this->assertSame(MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE, $this->row(2)['status']);
  }

  /**
   * An id of another user, of another unit, or that does not exist: 404,
   * nothing written.
   */
  public function testDeleteOnARecordThatIsNotTheUsersIs404() {
    $this->seed([
      $this->billingRow(1, ['uid' => (string) self::OTHER_UID, 'status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE]),
      $this->billingRow(2, ['unit_nid' => (string) self::OTHER_UNIT, 'status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE]),
    ]);

    foreach ([1 => 'other user', 2 => 'other unit', 99 => 'missing', '0' => 'zero', 'abc' => 'text'] as $id => $label) {
      $this->assert404($this->delete($id), $label);
    }
    $this->assertSame(MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE, $this->row(1)['status']);
    $this->assertSame(MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE, $this->row(2)['status']);
  }

  /**
   * A failed delete rolls back, is logged, and answers 500 server_error.
   */
  public function testAFailedDeleteIs500() {
    $this->seed([$this->billingRow(1, ['status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_ACTIVE])]);
    $GLOBALS['myapi_test_transaction_rollbacks'] = 0;
    $GLOBALS['myapi_test_watchdog'] = [];
    myapi_test_db_fail_writes('myapi_receipt_billing_data');

    try {
      $result = $this->delete(1);
    }
    finally {
      myapi_test_db_fail_writes([]);
    }

    $this->assertSame(500, $result['status']);
    $this->assertSame('server_error', $result['json']['error_code']);
    $this->assertSame(1, $GLOBALS['myapi_test_transaction_rollbacks']);
    $this->assertNotEmpty($GLOBALS['myapi_test_watchdog']);
  }

  /**
   * The message in English.
   */
  public function testTheDeletedMessageIsTranslated() {
    $this->assertSame('Billing data deleted.', myapi_t('billing_data_deleted', [], 'en'));
  }

}
