<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/myapi.payment_receipt.inc';
require_once __DIR__ . '/../../includes/myapi.onesignal.inc';
require_once __DIR__ . '/../../includes/myapi.notification.inc';
require_once __DIR__ . '/../../includes/myapi.payment_receipt_issue.inc';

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
 *
 * The emission in the hook is the third: myapi_payment_receipt_issue()
 * reserves the number inside a transaction, inserts one 'pending' row, enqueues
 * it, is idempotent per payment and never lets an exception reach node_save().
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
    $GLOBALS['myapi_test_receipt_sequences'] = [];
    $GLOBALS['myapi_test_receipt_sequence_locks'] = [];
    $GLOBALS['myapi_test_transactions_open'] = 0;
    myapi_test_node_seed();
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
    myapi_test_node_seed();
    unset($GLOBALS['myapi_test_receipt_sequences'], $GLOBALS['myapi_test_receipt_sequence_locks']);
    $GLOBALS['myapi_test_transactions_open'] = 0;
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

  /* -------------------------------------------------------------------------
   * The emission in the hook.
   * ---------------------------------------------------------------------- */

  const PAYMENT = 9876;
  const UNIT = 700;
  const CONDOMINIUM = 42;

  /**
   * A unit in condominium 42, whose counter starts at 277, and a payment of
   * that unit authored by uid 15.
   */
  private function seedEmission(array $unit = []) {
    myapi_test_node_seed([
      self::UNIT => $unit + [
        'nid'  => self::UNIT,
        'type' => 'vivienda',
        'field_condominio' => [LANGUAGE_NONE => [['target_id' => self::CONDOMINIUM]]],
      ],
      self::CONDOMINIUM => [
        'nid'  => self::CONDOMINIUM,
        'type' => 'condominio',
        'field_receipt_start_number' => [LANGUAGE_NONE => [['value' => 277]]],
      ],
    ]);
    myapi_test_db_seed([
      'myapi_payment_receipts'     => [],
      'myapi_receipt_billing_data' => [],
    ]);
    $GLOBALS['myapi_test_profile_fields'] = [
      'first_name' => 'Ana',
      'last_name'  => 'Muñoz Peñafiel',
      'dni'        => '0102030405',
      'phone'      => '0999999999',
    ];
  }

  private function payment(array $overrides = []) {
    return (object) ($overrides + [
      'nid'  => self::PAYMENT,
      'type' => 'pagos',
      'uid'  => 15,
      'field_vivienda' => [LANGUAGE_NONE => [['target_id' => self::UNIT]]],
    ]);
  }

  private function receiptRows() {
    return $GLOBALS['myapi_test_db']['myapi_payment_receipts'] ?? [];
  }

  public function testIssueInsertsOnePendingRowAndEnqueuesIt() {
    $this->seedEmission();

    $id = myapi_payment_receipt_issue($this->payment());

    $rows = $this->receiptRows();
    $this->assertCount(1, $rows);
    $row = (array) $rows[0];
    $this->assertSame($id, (int) $row['id']);
    $this->assertSame(self::CONDOMINIUM, $row['condominium_nid']);
    $this->assertSame(277, $row['number']);
    $this->assertSame(1, $row['version']);
    $this->assertSame(self::PAYMENT, $row['payment_nid']);
    $this->assertNull($row['billing_data_id']);
    $this->assertNull($row['pdf_fid']);
    $this->assertSame('pending', $row['status']);
    $this->assertMatchesRegularExpression('/^[23456789ABCDEFGHJKLMNPQRSTUVWXYZ]{20}$/', $row['security_code']);
    $this->assertSame([
      'first_name'      => 'Ana',
      'last_name'       => 'Muñoz Peñafiel',
      'document_number' => '0102030405',
      'email'           => 'ana@example.com',
      'address'         => '',
      'phone'           => '0999999999',
    ], json_decode($row['billing_snapshot'], TRUE));

    $this->assertSame(
      [['receipt_id' => $id, 'attempts' => 0]],
      array_column(myapi_test_queue_items(MYAPI_PAYMENT_RECEIPT_QUEUE), 'data')
    );
    $this->assertSame([['condominium_nid' => self::CONDOMINIUM, 'in_transaction' => TRUE]], $GLOBALS['myapi_test_receipt_sequence_locks']);
    $this->assertSame(0, $GLOBALS['myapi_test_transactions_open'], 'the nested transaction is closed');
    $this->assertSame([], $GLOBALS['myapi_test_watchdog']);
  }

  public function testTheSnapshotPointsAtTheActiveBillingRow() {
    $this->seedEmission();
    $GLOBALS['myapi_test_db']['myapi_receipt_billing_data'] = [
      ['id' => 5, 'uid' => 15, 'unit_nid' => self::UNIT, 'status' => 'active', 'first_name' => 'Ana', 'last_name' => 'M', 'document_number' => '1', 'email' => 'b@example.com', 'address' => 'Calle 1', 'phone' => '2'],
    ];

    myapi_payment_receipt_issue($this->payment());

    $row = (array) $this->receiptRows()[0];
    $this->assertSame(5, $row['billing_data_id']);
    $this->assertSame('Calle 1', json_decode($row['billing_snapshot'], TRUE)['address']);
  }

  public function testASecondIssueOnTheSamePaymentInsertsAndEnqueuesNothing() {
    $this->seedEmission();

    myapi_payment_receipt_issue($this->payment());
    $this->assertSame(0, myapi_payment_receipt_issue($this->payment()));

    $this->assertCount(1, $this->receiptRows());
    $this->assertCount(1, myapi_test_queue_items(MYAPI_PAYMENT_RECEIPT_QUEUE));
    $this->assertSame(277, $GLOBALS['myapi_test_receipt_sequences'][self::CONDOMINIUM], 'no second number reserved');
  }

  public function testAFailedRowAlsoBlocksANewEmission() {
    $this->seedEmission();
    $GLOBALS['myapi_test_db']['myapi_payment_receipts'] = [
      ['id' => 1, 'payment_nid' => self::PAYMENT, 'status' => 'failed'],
    ];

    $this->assertSame(0, myapi_payment_receipt_issue($this->payment()));
    $this->assertCount(1, $this->receiptRows());
    $this->assertSame([], myapi_test_queue_items(MYAPI_PAYMENT_RECEIPT_QUEUE));
  }

  public function testAPaymentWithoutUnitIssuesNothingAndWarns() {
    $this->seedEmission();

    $this->assertSame(0, myapi_payment_receipt_issue($this->payment(['field_vivienda' => []])));

    $this->assertSame([], $this->receiptRows());
    $this->assertSame([], myapi_test_queue_items(MYAPI_PAYMENT_RECEIPT_QUEUE));
    $this->assertCount(1, $GLOBALS['myapi_test_watchdog']);
    $this->assertSame(WATCHDOG_WARNING, $GLOBALS['myapi_test_watchdog'][0]['severity']);
    $this->assertStringContainsString('no unit', $GLOBALS['myapi_test_watchdog'][0]['text']);
  }

  public function testAUnitWithoutCondominiumIssuesNothingAndWarns() {
    $this->seedEmission(['field_condominio' => []]);

    $this->assertSame(0, myapi_payment_receipt_issue($this->payment()));

    $this->assertSame([], $this->receiptRows());
    $this->assertSame([], myapi_test_queue_items(MYAPI_PAYMENT_RECEIPT_QUEUE));
    $this->assertCount(1, $GLOBALS['myapi_test_watchdog']);
    $this->assertSame(WATCHDOG_WARNING, $GLOBALS['myapi_test_watchdog'][0]['severity']);
    $this->assertStringContainsString('no condominium', $GLOBALS['myapi_test_watchdog'][0]['text']);
  }

  public function testWithAnAdministratorAuthorThePayerIsTheLowestOccupant() {
    $this->seedEmission();
    $GLOBALS['myapi_test_users'] = [
      1  => ['uid' => 1, 'mail' => 'admin@example.com', 'status' => 1, 'roles' => [3 => 'administrator']],
      15 => ['uid' => 15, 'mail' => 'ana@example.com', 'status' => 1],
      22 => ['uid' => 22, 'mail' => 'luis@example.com', 'status' => 1],
    ];
    $GLOBALS['myapi_test_db']['field_data_field_ocupante'] = [
      ['entity_id' => self::UNIT, 'entity_type' => 'node', 'deleted' => 0, 'field_ocupante_target_id' => '22'],
    ];
    $GLOBALS['myapi_test_db']['field_data_field_ocupantes'] = [
      ['entity_id' => self::UNIT, 'entity_type' => 'node', 'deleted' => 0, 'field_ocupantes_target_id' => '15'],
    ];

    myapi_payment_receipt_issue($this->payment(['uid' => 1]));

    $this->assertSame(15, myapi_payment_receipt_issue_payer_uid($this->payment(['uid' => 1]), self::UNIT));
    $snapshot = json_decode(((array) $this->receiptRows()[0])['billing_snapshot'], TRUE);
    $this->assertSame('ana@example.com', $snapshot['email']);
  }

  public function testAnExceptionInsideIssueDoesNotPropagate() {
    $this->seedEmission();
    myapi_test_db_fail_writes('myapi_payment_receipts');

    $this->assertSame(0, myapi_payment_receipt_issue($this->payment()));

    $this->assertSame([], myapi_test_queue_items(MYAPI_PAYMENT_RECEIPT_QUEUE));
    $this->assertSame(0, $GLOBALS['myapi_test_transactions_open'], 'the nested transaction is closed');
    $last = end($GLOBALS['myapi_test_watchdog']);
    $this->assertSame(WATCHDOG_ERROR, $last['severity']);
    $this->assertStringContainsString((string) self::PAYMENT, $last['text']);
  }

  public function testOnlyADuplicateOnTheSecurityCodeIsACodeCollision() {
    $collision = new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'ABC' for key 'security_code'");
    $collision->errorInfo = ['23000', 1062, "Duplicate entry 'ABC' for key 'security_code'"];
    $this->assertTrue(myapi_payment_receipt_issue_is_code_collision($collision));

    $other = new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '9876-1' for key 'payment_version'");
    $other->errorInfo = ['23000', 1062, "Duplicate entry '9876-1' for key 'payment_version'"];
    $this->assertFalse(myapi_payment_receipt_issue_is_code_collision($other));

    $this->assertFalse(myapi_payment_receipt_issue_is_code_collision(new RuntimeException("for key 'security_code'")));
  }

}
