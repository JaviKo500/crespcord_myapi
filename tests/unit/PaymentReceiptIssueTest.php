<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/myapi.payment_receipt.inc';
require_once __DIR__ . '/../../includes/myapi.onesignal.inc';
require_once __DIR__ . '/../../includes/myapi.notification.inc';

/**
 * Unit tests for the payment receipt emission (SPEC 140).
 *
 * The billing snapshot is the first piece: the six keys a receipt freezes,
 * taken from the payer's active billing row when there is one and from the
 * profile otherwise.
 *
 * The push in two languages is the second: OneSignal and the notification
 * fan-out accept one text per language, and a plain string still goes out as
 * the same text in 'en' and 'es', byte for byte as before.
 */
class PaymentReceiptIssueTest extends TestCase {

  const SNAPSHOT_KEYS = ['first_name', 'last_name', 'document_number', 'email', 'address', 'phone'];

  protected function setUp(): void {
    myapi_test_db_seed();
    myapi_test_db_fail_writes();
    myapi_test_queue_reset();
    myapi_test_http_reset();
    $GLOBALS['myapi_test_db_writes'] = [];
    $GLOBALS['myapi_test_watchdog'] = [];
    $GLOBALS['myapi_test_variables'] = [];
    unset($GLOBALS['myapi_test_profile_fields']);
    $GLOBALS['myapi_test_users'] = [
      15 => ['uid' => 15, 'mail' => 'ana@example.com', 'status' => 1],
    ];
  }

  protected function tearDown(): void {
    myapi_test_db_seed();
    myapi_test_db_fail_writes();
    myapi_test_queue_reset();
    myapi_test_http_reset();
    $GLOBALS['myapi_test_watchdog'] = [];
    $GLOBALS['myapi_test_variables'] = [];
    unset($GLOBALS['myapi_test_profile_fields'], $GLOBALS['myapi_test_users']);
  }

  private function assertSixStringKeys(array $snapshot) {
    $this->assertSame(self::SNAPSHOT_KEYS, array_keys($snapshot));
    foreach ($snapshot as $key => $value) {
      $this->assertIsString($value, "snapshot key '$key' must be a string");
    }
  }

  public function testSnapshotUsesTheActiveBillingRow() {
    myapi_test_db_seed([
      'myapi_receipt_billing_data' => [
        ['id' => 3, 'uid' => 15, 'unit_nid' => 700, 'status' => 'inactive', 'first_name' => 'Old', 'last_name' => 'Row', 'document_number' => '1', 'email' => 'old@example.com', 'address' => 'Old', 'phone' => '1'],
        ['id' => 7, 'uid' => 15, 'unit_nid' => 700, 'status' => 'active', 'first_name' => 'Ana', 'last_name' => 'Muñoz', 'document_number' => '0102030405', 'email' => 'billing@example.com', 'address' => 'Av. Siempre Viva 1', 'phone' => '0999999999'],
        ['id' => 9, 'uid' => 15, 'unit_nid' => 701, 'status' => 'active', 'first_name' => 'Other', 'last_name' => 'Unit', 'document_number' => '2', 'email' => 'unit@example.com', 'address' => 'Other', 'phone' => '2'],
      ],
    ]);
    $GLOBALS['myapi_test_profile_fields'] = ['first_name' => 'Profile'];

    $result = myapi_payment_receipt_billing_snapshot(15, 700);

    $this->assertSame(7, $result['billing_data_id']);
    $this->assertSame([
      'first_name'      => 'Ana',
      'last_name'       => 'Muñoz',
      'document_number' => '0102030405',
      'email'           => 'billing@example.com',
      'address'         => 'Av. Siempre Viva 1',
      'phone'           => '0999999999',
    ], $result['snapshot']);
    $this->assertSixStringKeys($result['snapshot']);
  }

  public function testSnapshotFallsBackToTheProfileWithANullBillingDataId() {
    myapi_test_db_seed([
      'myapi_receipt_billing_data' => [
        ['id' => 3, 'uid' => 15, 'unit_nid' => 700, 'status' => 'inactive', 'first_name' => 'Old', 'last_name' => 'Row', 'document_number' => '1', 'email' => 'old@example.com', 'address' => 'Old', 'phone' => '1'],
      ],
    ]);
    $GLOBALS['myapi_test_profile_fields'] = [
      'first_name' => 'Ana',
      'last_name'  => 'Muñoz Peñafiel',
      'dni'        => '0102030405',
      'phone'      => '0999999999',
    ];

    $result = myapi_payment_receipt_billing_snapshot(15, 700);

    $this->assertNull($result['billing_data_id']);
    $this->assertSame([
      'first_name'      => 'Ana',
      'last_name'       => 'Muñoz Peñafiel',
      'document_number' => '0102030405',
      'email'           => 'ana@example.com',
      'address'         => '',
      'phone'           => '0999999999',
    ], $result['snapshot']);
    $this->assertSixStringKeys($result['snapshot']);
  }

  public function testSnapshotFromAnEmptyProfileIsStillSixStrings() {
    $GLOBALS['myapi_test_users'] = [];

    $result = myapi_payment_receipt_billing_snapshot(15, 700);

    $this->assertNull($result['billing_data_id']);
    $this->assertSame(array_fill_keys(self::SNAPSHOT_KEYS, ''), $result['snapshot']);
    $this->assertSixStringKeys($result['snapshot']);
  }

  /* -------------------------------------------------------------------------
   * The push in two languages.
   * ---------------------------------------------------------------------- */

  private function configureOneSignal() {
    $GLOBALS['myapi_test_variables'] = [
      'myapi_onesignal_app_id'       => 'app',
      'myapi_onesignal_rest_api_key' => 'key',
    ];
  }

  private function sentPayload() {
    $requests = myapi_test_http_requests();
    $this->assertCount(1, $requests);

    return $requests[0]['payload'];
  }

  public function testAStringItemSendsTheSameTextInBothLanguagesAsBefore() {
    $this->configureOneSignal();

    myapi_onesignal_queue_worker([
      'external_ids' => ['3'],
      'title'        => 'Corte de agua',
      'body'         => 'Mañana de 9 a 12',
      'data'         => ['target' => 'bulletin', 'id' => 812],
    ]);

    $this->assertSame([
      'app_id'                    => 'app',
      'include_external_user_ids' => ['3'],
      'headings'                  => ['en' => 'Corte de agua', 'es' => 'Corte de agua'],
      'contents'                  => ['en' => 'Mañana de 9 a 12', 'es' => 'Mañana de 9 a 12'],
      'data'                      => ['target' => 'bulletin', 'id' => 812],
    ], $this->sentPayload());
  }

  public function testAPerLanguageItemSendsEachLanguageItsOwnText() {
    $this->configureOneSignal();

    myapi_onesignal_queue_worker([
      'external_ids' => ['3'],
      'title'        => ['es' => 'Comprobante N.º 000277 generado', 'en' => 'Receipt No. 000277 generated'],
      'body'         => ['es' => 'Código: 42-277.', 'en' => 'Code: 42-277.'],
      'data'         => [],
    ]);

    $payload = $this->sentPayload();
    $this->assertSame(['en' => 'Receipt No. 000277 generated', 'es' => 'Comprobante N.º 000277 generado'], $payload['headings']);
    $this->assertSame(['en' => 'Code: 42-277.', 'es' => 'Código: 42-277.'], $payload['contents']);
  }

  public function testEachLanguageOfTheBodyIsTruncatedOnItsOwn() {
    $this->configureOneSignal();
    $long = str_repeat('a', 300);

    myapi_onesignal_send(['3'], 'T', ['es' => $long, 'en' => 'short'], []);

    $contents = $this->sentPayload()['contents'];
    $this->assertSame(MYAPI_ONESIGNAL_MAX_BODY_LENGTH, strlen($contents['es']));
    $this->assertSame('short', $contents['en']);
  }

  public function testAMissingLanguageFallsBackToTheOther() {
    $this->assertSame(['en' => 'Hola', 'es' => 'Hola'], myapi_onesignal_localize(['es' => 'Hola']));
    $this->assertSame(['en' => 'Hi', 'es' => 'Hi'], myapi_onesignal_localize(['en' => 'Hi']));
  }

  private function notification(array $extra = []) {
    return myapi_notification_create($extra + [
      'source_type'      => 'payment',
      'source_nid'       => 9876,
      'type'             => 'payment',
      'title'            => 'Título es',
      'body'             => 'Cuerpo es',
      'deep_link_target' => 'payment',
      'deep_link_id'     => 9876,
      'uids'             => [15, 22],
    ]);
  }

  public function testNotificationCreateQueuesThePerLanguageTextsAndStoresTheStrings() {
    $this->notification([
      'title_i18n' => ['es' => 'Título es', 'en' => 'Title en'],
      'body_i18n'  => ['es' => 'Cuerpo es', 'en' => 'Body en'],
    ]);

    $rows = myapi_test_db_writes('myapi_notifications')[0]['rows'];
    $this->assertCount(2, $rows);
    foreach ($rows as $row) {
      $this->assertSame('Título es', $row['title']);
      $this->assertSame('Cuerpo es', $row['body']);
    }

    $item = myapi_test_queue_items(MYAPI_ONESIGNAL_QUEUE)[0]['data'];
    $this->assertSame(['es' => 'Título es', 'en' => 'Title en'], $item['title']);
    $this->assertSame(['es' => 'Cuerpo es', 'en' => 'Body en'], $item['body']);
  }

  public function testNotificationCreateWithoutI18nQueuesTheStringsAsBefore() {
    $this->notification();

    $item = myapi_test_queue_items(MYAPI_ONESIGNAL_QUEUE)[0]['data'];
    $this->assertSame('Título es', $item['title']);
    $this->assertSame('Cuerpo es', $item['body']);
  }

}
