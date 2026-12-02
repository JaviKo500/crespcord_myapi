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
   * No token: 401 missing_authorization, before any table is read.
   */
  public function testGetWithoutTokenIs401() {
    $this->seed([], FALSE);

    $result = $this->request();

    $this->assertSame(401, $result['status']);
    $this->assertSame('missing_authorization', $result['json']['error_code']);
  }

  /**
   * An unknown token: 401 invalid_token.
   */
  public function testGetWithAnUnknownTokenIs401() {
    $this->seed();
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer not-a-real-access-token';

    $result = $this->request();

    $this->assertSame(401, $result['status']);
    $this->assertSame('invalid_token', $result['json']['error_code']);
  }

  /**
   * A unit the user neither owns nor occupies: 403 unit_access_denied.
   */
  public function testGetOnAForeignUnitIs403() {
    $this->seed();

    $result = $this->request('GET', self::FOREIGN_UNIT);

    $this->assertSame(403, $result['status']);
    $this->assertSame('unit_access_denied', $result['json']['error_code']);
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

}
