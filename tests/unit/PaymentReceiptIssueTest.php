<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../myapi.module';
require_once __DIR__ . '/../../includes/myapi.payment_receipt.inc';
require_once __DIR__ . '/../../includes/myapi.onesignal.inc';
require_once __DIR__ . '/../../includes/myapi.notification.inc';
require_once __DIR__ . '/../../includes/myapi.payment_receipt_issue.inc';
require_once __DIR__ . '/../../includes/myapi.mail_queue.inc';
require_once __DIR__ . '/../../includes/myapi.mail.inc';
require_once __DIR__ . '/../../includes/myapi.i18n.inc';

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
 *
 * The PDF worker is the fourth: it renders with the real TCPDF (as
 * PaymentReceiptPdfTest does), stores a permanent private managed file of the
 * payment and moves the row to 'generated', or to 'failed' with a bounded
 * retry.
 *
 * The mail is the fifth: once the PDF is stored the worker enqueues one mail
 * to the payer, in the payer's language, and the formatter attaches the PDF
 * read by fid at send time.
 *
 * The notification is the sixth: inbox rows in Spanish for every "payment
 * approved" recipient, and a push with both languages, deep-linked to the
 * payment, showing {condominium_nid}-{number} and never the security code.
 */
class PaymentReceiptIssueTest extends TestCase {

  const SNAPSHOT_KEYS = ['first_name', 'last_name', 'document_number', 'email', 'address', 'phone'];

  protected function setUp(): void {
    myapi_test_db_seed();
    myapi_test_db_fail_writes();
    myapi_test_db_fail_reads();
    myapi_test_queue_reset();
    myapi_test_http_reset();
    $GLOBALS['myapi_test_db_writes'] = [];
    $GLOBALS['myapi_test_watchdog'] = [];
    $GLOBALS['myapi_test_variables'] = [];
    $GLOBALS['myapi_test_receipt_sequences'] = [];
    $GLOBALS['myapi_test_receipt_sequence_locks'] = [];
    $GLOBALS['myapi_test_transactions_open'] = 0;
    $GLOBALS['myapi_test_locks'] = [];
    $GLOBALS['myapi_test_locks_taken'] = [];
    $GLOBALS['myapi_test_lock_log'] = [];
    unset($GLOBALS['myapi_test_lock_throws'], $GLOBALS['user'], $GLOBALS['myapi_test_valid_email_answers']);
    myapi_test_node_seed();
    myapi_test_file_seed();
    $GLOBALS['myapi_test_taxonomy_terms'] = [];
    $GLOBALS['myapi_test_realpath_map'] = [];
    $GLOBALS['myapi_test_file_usage'] = [];
    $GLOBALS['myapi_test_prepared_directories'] = [];
    $GLOBALS['myapi_test_saved_data'] = [];
    unset($GLOBALS['myapi_test_file_prepare_fails'], $GLOBALS['myapi_test_file_save_fails'], $GLOBALS['myapi_test_file_prepare_callback']);
    unset($GLOBALS['myapi_test_profile_fields']);
    $GLOBALS['myapi_test_users'] = [
      15 => ['uid' => 15, 'mail' => 'ana@example.com', 'status' => 1],
    ];
  }

  protected function tearDown(): void {
    myapi_test_db_seed();
    myapi_test_db_fail_writes();
    myapi_test_db_fail_reads();
    myapi_test_queue_reset();
    myapi_test_http_reset();
    $GLOBALS['myapi_test_watchdog'] = [];
    $GLOBALS['myapi_test_variables'] = [];
    myapi_test_node_seed();
    myapi_test_file_seed();
    unset($GLOBALS['myapi_test_taxonomy_terms'], $GLOBALS['myapi_test_realpath_map']);
    unset($GLOBALS['myapi_test_file_usage'], $GLOBALS['myapi_test_prepared_directories'], $GLOBALS['myapi_test_saved_data']);
    unset($GLOBALS['myapi_test_file_prepare_fails'], $GLOBALS['myapi_test_file_save_fails'], $GLOBALS['myapi_test_file_prepare_callback']);
    unset($GLOBALS['myapi_test_receipt_sequences'], $GLOBALS['myapi_test_receipt_sequence_locks']);
    $GLOBALS['myapi_test_transactions_open'] = 0;
    unset($GLOBALS['myapi_test_profile_fields'], $GLOBALS['myapi_test_users']);
    unset($GLOBALS['myapi_test_locks'], $GLOBALS['myapi_test_locks_taken'], $GLOBALS['myapi_test_lock_log']);
    unset($GLOBALS['myapi_test_lock_throws'], $GLOBALS['user']);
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

  public function testADeletedBillingRowIsIgnoredAndTheSnapshotComesFromTheProfile() {
    myapi_test_db_seed([
      'myapi_receipt_billing_data' => [
        ['id' => 4, 'uid' => 15, 'unit_nid' => 700, 'status' => MYAPI_RECEIPT_BILLING_DATA_STATUS_DELETED, 'first_name' => 'Deleted', 'last_name' => 'Row', 'document_number' => '1712345678', 'email' => 'deleted@example.com', 'address' => 'Gone', 'phone' => '0999999999'],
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
    $this->assertSame(15, $row['payer_uid'], 'the payer is stored on the row');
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

  /* -------------------------------------------------------------------------
   * The payment's own billing data (SPEC 144).
   * ---------------------------------------------------------------------- */

  const PAYMENT_BILLING = [
    'first_name'      => 'Rosa',
    'last_name'       => 'Vera',
    'document_number' => '0912345678001',
    'email'           => 'rosa@example.com',
    'address'         => 'Calle Larga 4-12',
    'phone'           => '0991234567',
  ];

  private function paymentBillingRow($payment_nid = self::PAYMENT) {
    return ['payment_nid' => $payment_nid] + self::PAYMENT_BILLING + ['uid' => 3, 'created' => 1000, 'changed' => 1000];
  }

  private function activeBillingRow() {
    return ['id' => 5, 'uid' => 15, 'unit_nid' => self::UNIT, 'status' => 'active', 'first_name' => 'Ana', 'last_name' => 'M', 'document_number' => '1', 'email' => 'b@example.com', 'address' => 'Calle 1', 'phone' => '2'];
  }

  public function testThePaymentRowWinsOverTheActiveRowAndTheProfile() {
    myapi_test_db_seed([
      'myapi_payment_billing_data' => [$this->paymentBillingRow(), $this->paymentBillingRow(self::PAYMENT + 1)],
      'myapi_receipt_billing_data' => [$this->activeBillingRow()],
    ]);
    $GLOBALS['myapi_test_profile_fields'] = ['first_name' => 'Profile'];

    $result = myapi_payment_receipt_billing_snapshot(15, self::UNIT, self::PAYMENT);

    $this->assertNull($result['billing_data_id']);
    $this->assertSame(self::PAYMENT_BILLING, $result['snapshot']);
    $this->assertSixStringKeys($result['snapshot']);
  }

  public function testWithoutAPaymentRowTheSnapshotIsTheSameAsWithoutThePayment() {
    myapi_test_db_seed([
      'myapi_payment_billing_data' => [$this->paymentBillingRow(self::PAYMENT + 1)],
      'myapi_receipt_billing_data' => [$this->activeBillingRow()],
    ]);
    $this->assertSame(
      myapi_payment_receipt_billing_snapshot(15, self::UNIT),
      myapi_payment_receipt_billing_snapshot(15, self::UNIT, self::PAYMENT)
    );

    myapi_test_db_seed(['myapi_payment_billing_data' => [$this->paymentBillingRow(self::PAYMENT + 1)]]);
    $GLOBALS['myapi_test_profile_fields'] = ['first_name' => 'Ana', 'dni' => '0102030405'];
    $this->assertSame(
      myapi_payment_receipt_billing_snapshot(15, self::UNIT),
      myapi_payment_receipt_billing_snapshot(15, self::UNIT, self::PAYMENT)
    );
  }

  public function testWithoutThePaymentItsRowIsNotRead() {
    myapi_test_db_seed(['myapi_payment_billing_data' => [$this->paymentBillingRow()]]);

    myapi_payment_receipt_billing_snapshot(15, self::UNIT);

    $this->assertSame([], myapi_test_db_queries('myapi_payment_billing_data'));
  }

  public function testIssueFreezesThePaymentRowWithANullBillingDataId() {
    $this->seedEmission();
    $GLOBALS['myapi_test_db']['myapi_receipt_billing_data'] = [$this->activeBillingRow()];
    $GLOBALS['myapi_test_db']['myapi_payment_billing_data'] = [$this->paymentBillingRow()];

    myapi_payment_receipt_issue($this->payment());

    $row = (array) $this->receiptRows()[0];
    $this->assertNull($row['billing_data_id']);
    $this->assertSame(self::PAYMENT_BILLING, json_decode($row['billing_snapshot'], TRUE));
  }

  public function testTheReceiptMailIsQueuedToThePaymentRowAddress() {
    $this->seedEmission();
    $GLOBALS['myapi_test_db']['myapi_payment_billing_data'] = [$this->paymentBillingRow()];
    $payment = $this->payment();
    $GLOBALS['myapi_test_nodes'][self::PAYMENT] = $payment;

    $receipt = myapi_payment_receipt_load(myapi_payment_receipt_issue($payment));
    $receipt->pdf_fid = 5531;
    myapi_payment_receipt_issue_enqueue_mail($receipt);

    $items = $this->mailItems();
    $this->assertCount(1, $items);
    $this->assertSame('rosa@example.com', $items[0]['to']);
    $this->assertSame('Rosa Vera', $items[0]['params']['payer_name']);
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

  /* -------------------------------------------------------------------------
   * Re-issue after the payment is completed again (SPEC 145).
   * ---------------------------------------------------------------------- */

  const VOIDED_SNAPSHOT = '{"first_name":"Antes","last_name":"Anulado","document_number":"1","email":"old@example.com","address":"","phone":""}';

  private function voidedRow(array $overrides = []) {
    return $overrides + [
      'id'               => 5,
      'condominium_nid'  => self::CONDOMINIUM,
      'number'           => 300,
      'version'          => 1,
      'payment_nid'      => self::PAYMENT,
      'billing_data_id'  => NULL,
      'payer_uid'        => 15,
      'billing_snapshot' => self::VOIDED_SNAPSHOT,
      'security_code'    => 'K7M2AAAAAAAAAAAAAAAB',
      'pdf_fid'          => 77,
      'status'           => 'voided',
      'created'          => 1750000000,
    ];
  }

  /**
   * The emission fixture plus the receipts the payment already has.
   */
  private function seedReissue(array $receipts) {
    $this->seedEmission(['status' => 1]);
    $GLOBALS['myapi_test_db']['myapi_payment_receipts'] = $receipts;
    $GLOBALS['myapi_test_db']['myapi_notifications'] = [];
    $GLOBALS['myapi_test_receipt_sequences'] = [self::CONDOMINIUM => 300];
  }

  private function rowsById() {
    $rows = [];
    foreach ($this->receiptRows() as $row) {
      $row = (array) $row;
      $rows[(int) $row['id']] = $row;
    }

    return $rows;
  }

  public function testAVoidedCurrentReceiptIsReissuedAsTheNextVersionWithTheSameNumber() {
    $this->seedReissue([$this->voidedRow()]);

    $id = myapi_payment_receipt_issue($this->payment());

    $rows = $this->rowsById();
    $this->assertCount(2, $rows);
    $this->assertGreaterThan(0, $id);
    $new = $rows[$id];
    $this->assertSame(self::CONDOMINIUM, $new['condominium_nid']);
    $this->assertSame(300, $new['number'], 'the same number');
    $this->assertSame(2, $new['version']);
    $this->assertSame(self::PAYMENT, $new['payment_nid']);
    $this->assertSame('pending', $new['status']);
    $this->assertNull($new['pdf_fid']);
    $this->assertSame(15, $new['payer_uid']);
    $this->assertMatchesRegularExpression('/^[23456789ABCDEFGHJKLMNPQRSTUVWXYZ]{20}$/', $new['security_code']);
    $this->assertNotSame('K7M2AAAAAAAAAAAAAAAB', $new['security_code'], 'its own security code');
    $this->assertSame('Ana', json_decode($new['billing_snapshot'], TRUE)['first_name'], 'a fresh snapshot');

    $this->assertSame($this->voidedRow(), $rows[5], 'the voided version is left as it was');

    $this->assertSame(300, $GLOBALS['myapi_test_receipt_sequences'][self::CONDOMINIUM], 'the counter does not move');
    $this->assertSame([], $GLOBALS['myapi_test_receipt_sequence_locks']);
    $this->assertSame(
      [['receipt_id' => $id, 'attempts' => 0]],
      array_column(myapi_test_queue_items(MYAPI_PAYMENT_RECEIPT_QUEUE), 'data')
    );
    $this->assertSame(0, $GLOBALS['myapi_test_transactions_open']);
    $this->assertSame([], $GLOBALS['myapi_test_watchdog']);
  }

  public function testTheReissueFreezesThePaymentBillingRowOfNow() {
    $this->seedReissue([$this->voidedRow()]);
    $GLOBALS['myapi_test_db']['myapi_payment_billing_data'] = [$this->paymentBillingRow()];

    $id = myapi_payment_receipt_issue($this->payment());

    $snapshot = json_decode($this->rowsById()[$id]['billing_snapshot'], TRUE);
    $this->assertSame(self::PAYMENT_BILLING['first_name'], $snapshot['first_name']);
    $this->assertSame(self::VOIDED_SNAPSHOT, $this->rowsById()[5]['billing_snapshot']);
  }

  public function testAReissuedReceiptThatWasVoidedAgainGetsVersionThree() {
    $this->seedReissue([
      $this->voidedRow(),
      $this->voidedRow(['id' => 6, 'version' => 2, 'security_code' => 'K7M2AAAAAAAAAAAAAAAC']),
    ]);

    $id = myapi_payment_receipt_issue($this->payment());

    $new = $this->rowsById()[$id];
    $this->assertSame(3, $new['version']);
    $this->assertSame(300, $new['number']);
  }

  public function testTheReissueKeepsTheCondominiumOfTheVoidedReceipt() {
    $this->seedReissue([$this->voidedRow(['condominium_nid' => 55])]);

    $id = myapi_payment_receipt_issue($this->payment());

    $this->assertSame(55, $this->rowsById()[$id]['condominium_nid'], 'the number belongs to that sequence');
  }

  /** @dataProvider provideLiveStatus */
  public function testALiveCurrentReceiptStillBlocksTheEmission($status) {
    $this->seedReissue([$this->voidedRow(['status' => $status])]);

    $this->assertSame(0, myapi_payment_receipt_issue($this->payment()));

    $this->assertCount(1, $this->receiptRows());
    $this->assertSame([], myapi_test_queue_items(MYAPI_PAYMENT_RECEIPT_QUEUE));
  }

  public static function provideLiveStatus() {
    return [
      'pending'    => ['pending'],
      'failed'     => ['failed'],
      'generated'  => ['generated'],
      'superseded' => ['superseded'],
    ];
  }

  public function testALiveNewVersionBlocksEvenWithAnOlderVoidedOne() {
    $this->seedReissue([
      $this->voidedRow(),
      $this->voidedRow(['id' => 6, 'version' => 2, 'status' => 'generated', 'security_code' => 'K7M2AAAAAAAAAAAAAAAC']),
    ]);

    $this->assertSame(0, myapi_payment_receipt_issue($this->payment()));
    $this->assertCount(2, $this->receiptRows());
  }

  public function testTheDirectRecompletionReissuesAVoidedReceipt() {
    $this->seedReissue([$this->voidedRow()]);

    myapi_node_update($this->paymentNode('Completado', 'Anulado'));

    $rows = $this->rowsById();
    $this->assertCount(2, $rows);
    $this->assertSame(2, end($rows)['version']);
    $this->assertCount(1, myapi_test_queue_items(MYAPI_PAYMENT_RECEIPT_QUEUE));
    $this->assertSame([], $this->approvedNotifications(), 'no approval notice: the payment was not verified again');
  }

  public function testTheDirectRecompletionOfAPaymentWithoutReceiptIssuesNothing() {
    $this->seedReissue([]);

    myapi_node_update($this->paymentNode('Completado', 'Anulado'));

    $this->assertSame([], $this->receiptRows(), 'it never went through the verification');
    $this->assertSame([], myapi_test_queue_items(MYAPI_PAYMENT_RECEIPT_QUEUE));
    $this->assertSame([], $GLOBALS['myapi_test_watchdog']);
  }

  public function testTheDirectRecompletionWithALiveReceiptIssuesNothing() {
    $this->seedReissue([$this->voidedRow(['status' => 'generated'])]);

    myapi_node_update($this->paymentNode('Completado', 'Anulado'));

    $this->assertCount(1, $this->receiptRows());
    $this->assertSame([], myapi_test_queue_items(MYAPI_PAYMENT_RECEIPT_QUEUE));
  }

  public function testAReissueThatCannotReadTheReceiptsDoesNotThrow() {
    $this->seedReissue([$this->voidedRow()]);
    myapi_test_db_fail_reads('myapi_payment_receipts');

    $this->assertSame(0, myapi_payment_receipt_reissue($this->paymentNode('Completado', 'Anulado')));
    $this->assertSame(WATCHDOG_ERROR, $GLOBALS['myapi_test_watchdog'][0]['severity']);
  }

  public function testTheVerificationOfAPaymentWithAVoidedReceiptReissuesIt() {
    $this->seedReissue([$this->voidedRow()]);
    $node = $this->paymentNode('Nuevo', 'Pendiente de verificar');

    myapi_payment_apply_verification($node);

    $this->assertSame('Completado', $node->field_estado_pago[LANGUAGE_NONE][0]['value']);
    $rows = $this->rowsById();
    $this->assertCount(2, $rows);
    $this->assertSame(2, end($rows)['version']);
    $this->assertSame(300, end($rows)['number']);
    $this->assertSame(['payment_approved'], $this->approvedNotifications());
  }

  public function testTheReissuedVersionIsGeneratedAndMailedLikeAnyEmission() {
    $this->seedPendingReceipt(['status' => 'voided', 'pdf_fid' => 77]);
    $nodes = $GLOBALS['myapi_test_nodes'];
    $nodes[self::UNIT] = (object) [
      'nid'    => self::UNIT,
      'type'   => 'vivienda',
      'status' => 1,
      'field_condominio' => [LANGUAGE_NONE => [['target_id' => self::CONDOMINIUM]]],
    ];
    myapi_test_node_seed($nodes);
    $GLOBALS['myapi_test_db']['myapi_notifications'] = [];

    $id = myapi_payment_receipt_issue($this->payment());
    $this->assertGreaterThan(0, $id);
    $this->assertSame(1, $this->cronRun());

    $rows = $this->rowsById();
    $this->assertSame('generated', $rows[$id]['status']);
    $this->assertSame(2, $rows[$id]['version']);
    $this->assertStringEndsWith('/receipt-000277-v2.pdf', $GLOBALS['myapi_test_saved_data'][0]['uri'], 'its own file');
    $this->assertSame('voided', $rows[self::RECEIPT]['status']);
    $this->assertSame(77, $rows[self::RECEIPT]['pdf_fid'], 'the voided PDF stays for the back office');
    $this->assertCount(1, myapi_test_queue_items(MYAPI_MAIL_QUEUE));
    $this->assertCount(1, myapi_test_queue_items(MYAPI_ONESIGNAL_QUEUE));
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
    $this->assertSame(15, ((array) $this->receiptRows()[0])['payer_uid']);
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

  /* -------------------------------------------------------------------------
   * The PDF worker.
   * ---------------------------------------------------------------------- */

  const RECEIPT = 812;

  /**
   * A 'pending' receipt of payment 9876, complete enough for the real render.
   */
  private function seedPendingReceipt(array $receipt = []) {
    myapi_test_node_seed([
      self::CONDOMINIUM => [
        'nid'   => self::CONDOMINIUM,
        'type'  => 'condominio',
        'title' => 'Condominio Galicia',
      ],
      self::PAYMENT => [
        'nid'  => self::PAYMENT,
        'type' => 'pagos',
        'uid'  => 15,
        'field_vivienda'      => [LANGUAGE_NONE => [['target_id' => self::UNIT]]],
        'field_fecha_de_pago' => [LANGUAGE_NONE => [['value' => '2026-07-03T10:00:00']]],
        'field_valor'         => [LANGUAGE_NONE => [['value' => '125.5']]],
        'field_referencia'    => [LANGUAGE_NONE => [['value' => '000123']]],
      ],
    ]);
    myapi_test_db_seed([
      'myapi_payment_receipts' => [$receipt + [
        'id'               => self::RECEIPT,
        'condominium_nid'  => self::CONDOMINIUM,
        'number'           => 277,
        'version'          => 1,
        'payment_nid'      => self::PAYMENT,
        'billing_data_id'  => NULL,
        'payer_uid'        => 15,
        'billing_snapshot' => json_encode(['email' => 'billing@example.com'] + array_fill_keys(self::SNAPSHOT_KEYS, 'x')),
        'security_code'    => 'K7M2AAAAAAAAAAAAAAAB',
        'pdf_fid'          => NULL,
        'status'           => 'pending',
        'created'          => mktime(10, 0, 0, 7, 3, 2026),
      ]],
    ]);
  }

  private function receipt() {
    return (array) $this->receiptRows()[0];
  }

  /**
   * The items parked for the next cron.
   */
  private function requeued() {
    return array_column(myapi_test_queue_items(MYAPI_PAYMENT_RECEIPT_RETRY_QUEUE), 'data');
  }

  /**
   * One run of the queue, in the order drupal_cron_run() and `drush queue-run`
   * follow: hook_cron_queue_info() (which releases the parked items), then the
   * receipt queue is drained until it is empty.
   */
  private function cronRun() {
    $info = myapi_cron_queue_info();
    $this->assertSame('myapi_payment_receipt_queue_worker', $info[MYAPI_PAYMENT_RECEIPT_QUEUE]['worker callback']);

    $queue = DrupalQueue::get(MYAPI_PAYMENT_RECEIPT_QUEUE);
    $processed = 0;
    while ($claimed = $queue->claimItem()) {
      myapi_payment_receipt_queue_worker($claimed->data);
      $queue->deleteItem($claimed);
      $processed++;
      $this->assertLessThan(10, $processed, 'a cron pass must end');
    }

    return $processed;
  }

  public function testASuccessfulRunStoresThePdfAndMarksTheRowGenerated() {
    $this->seedPendingReceipt();

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $row = $this->receipt();
    $this->assertSame('generated', $row['status']);
    $this->assertSame(1, $row['pdf_fid']);

    $uri = 'private://payment_receipts/42/2026/07/receipt-000277-v1.pdf';
    $this->assertSame([['directory' => 'private://payment_receipts/42/2026/07', 'options' => FILE_CREATE_DIRECTORY | FILE_MODIFY_PERMISSIONS]], $GLOBALS['myapi_test_prepared_directories']);
    $this->assertCount(1, $GLOBALS['myapi_test_saved_data']);
    $this->assertSame($uri, $GLOBALS['myapi_test_saved_data'][0]['uri']);
    $this->assertSame(FILE_EXISTS_REPLACE, $GLOBALS['myapi_test_saved_data'][0]['replace']);
    $this->assertStringStartsWith('%PDF-', $GLOBALS['myapi_test_saved_data'][0]['data']);
    $this->assertSame(FILE_STATUS_PERMANENT, file_load(1)->status);
    $this->assertSame([['op' => 'add', 'fid' => 1, 'module' => 'myapi', 'type' => 'node', 'id' => self::PAYMENT]], $GLOBALS['myapi_test_file_usage']);

    $this->assertSame([], $this->requeued());
    $this->assertCount(1, myapi_test_queue_items(MYAPI_MAIL_QUEUE), 'one mail, to the payer');
    $this->assertCount(1, myapi_test_db_writes('myapi_notifications'), 'one notification fan-out');
    $this->assertCount(1, myapi_test_queue_items(MYAPI_ONESIGNAL_QUEUE));
    $this->assertSame([], $GLOBALS['myapi_test_watchdog']);
  }

  public function testARetryOfAFailedRowReusesNumberAndCode() {
    $this->seedPendingReceipt(['status' => 'failed']);

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 1]);

    $row = $this->receipt();
    $this->assertSame('generated', $row['status']);
    $this->assertSame(277, $row['number']);
    $this->assertSame('K7M2AAAAAAAAAAAAAAAB', $row['security_code']);
  }

  public function testAFailedRenderMarksTheRowFailedAndRequeuesWithOneMoreAttempt() {
    $this->seedPendingReceipt(['billing_snapshot' => 'not json']);

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $this->assertSame('failed', $this->receipt()['status']);
    $this->assertNull($this->receipt()['pdf_fid']);
    $this->assertSame([['receipt_id' => self::RECEIPT, 'attempts' => 1]], $this->requeued());
    $this->assertSame([], myapi_test_queue_items(MYAPI_PAYMENT_RECEIPT_QUEUE), 'not back in the queue this cron drains');
    $this->assertSame([], $GLOBALS['myapi_test_saved_data']);
    $this->assertSame(WATCHDOG_WARNING, end($GLOBALS['myapi_test_watchdog'])['severity']);
  }

  public function testAFailedItemIsRetriedOnTheNextCronNotInTheSamePass() {
    $this->seedPendingReceipt(['billing_snapshot' => 'not json']);
    DrupalQueue::get(MYAPI_PAYMENT_RECEIPT_QUEUE)->createItem(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $this->assertSame(1, $this->cronRun(), 'one attempt in the first cron, however long it could run');
    $this->assertSame([['receipt_id' => self::RECEIPT, 'attempts' => 1]], $this->requeued());

    $this->assertSame(1, $this->cronRun(), 'one attempt in the second cron');
    $this->assertSame([['receipt_id' => self::RECEIPT, 'attempts' => 2]], $this->requeued());
  }

  public function testTheThirdCronFailureIsFinalAndLogsAnError() {
    $this->seedPendingReceipt(['billing_snapshot' => 'not json']);
    DrupalQueue::get(MYAPI_PAYMENT_RECEIPT_QUEUE)->createItem(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $this->cronRun();
    $this->cronRun();
    $this->cronRun();

    $this->assertSame('failed', $this->receipt()['status']);
    $this->assertSame([], $this->requeued(), 'the third failure parks nothing');
    $this->assertSame([], myapi_test_queue_items(MYAPI_PAYMENT_RECEIPT_QUEUE));
    $this->assertSame(0, $this->cronRun(), 'a fourth cron has nothing to do');
    $this->assertSame([], myapi_test_queue_items(MYAPI_MAIL_QUEUE), 'no mail for a failed receipt');
    $this->assertSame([], myapi_test_db_writes('myapi_notifications'), 'no notification for a failed receipt');
    $this->assertSame([], myapi_test_queue_items(MYAPI_ONESIGNAL_QUEUE));

    $severities = array_column($GLOBALS['myapi_test_watchdog'], 'severity');
    $this->assertSame([WATCHDOG_WARNING, WATCHDOG_WARNING, WATCHDOG_ERROR], $severities);
    $this->assertStringContainsString('giving up', end($GLOBALS['myapi_test_watchdog'])['text']);
  }

  /**
   * Two administrators, one blocked, and a backend operator.
   */
  private function seedAdministrators() {
    $GLOBALS['myapi_test_db']['users'] = [
      ['uid' => '1', 'status' => '1', 'r.name' => 'administrator'],
      ['uid' => '3', 'status' => '1', 'r.name' => 'administrator'],
      ['uid' => '4', 'status' => '0', 'r.name' => 'administrator'],
      ['uid' => '2', 'status' => '1', 'r.name' => 'backend'],
    ];
    foreach ([1, 2, 3, 4] as $uid) {
      $GLOBALS['myapi_test_users'][$uid] = ['uid' => $uid, 'status' => $uid === 4 ? 0 : 1, 'mail' => "user$uid@example.com"];
    }
  }

  public function testTheThirdFailureIsMailedToTheAdministratorsOnly() {
    $this->seedPendingReceipt(['billing_snapshot' => 'not <json>']);
    $this->seedAdministrators();
    DrupalQueue::get(MYAPI_PAYMENT_RECEIPT_QUEUE)->createItem(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $this->cronRun();
    $this->cronRun();
    $this->assertSame([], $this->mailItems(), 'nothing while attempts remain');
    $this->cronRun();

    $items = $this->mailItems();
    $this->assertSame(['user1@example.com', 'user3@example.com'], array_column($items, 'to'));
    $this->assertSame('payment_receipt_failed_admin', $items[0]['key']);
    $this->assertSame(MYAPI_PAYMENT_RECEIPT_VERIFY_BASE_URL . '/admin/content/payment-receipts/' . self::RECEIPT, $items[0]['params']['url']);
    $this->assertSame([], myapi_test_queue_items(MYAPI_ONESIGNAL_QUEUE), 'a mail, not a push');

    $message = ['subject' => '', 'body' => [], 'headers' => []];
    myapi_mail($items[0]['key'], $message, $items[0]['params']);
    $this->assertSame('No se pudo generar el comprobante N.º 000277 — Pago #' . self::PAYMENT, $message['subject']);
    $this->assertStringContainsString('Condominio Galicia', $message['body'][0]);
    $this->assertStringContainsString($items[0]['params']['url'], $message['body'][0]);
    $this->assertStringContainsString('text/html', $message['headers']['Content-Type']);
  }

  public function testTheReasonOfTheFailureTravelsEscaped() {
    $this->seedPendingReceipt();
    $this->seedAdministrators();

    $this->assertSame(2, myapi_payment_receipt_issue_notify_failure(self::RECEIPT, new RuntimeException('<b>boom</b>')));

    $this->assertSame('&lt;b&gt;boom&lt;/b&gt;', $this->mailItems()[0]['params']['error']);
  }

  public function testTheFailureOfAReceiptWithoutPaymentIsNotMailed() {
    $this->seedPendingReceipt(['status' => 'voided']);
    $this->seedAdministrators();
    unset($GLOBALS['myapi_test_nodes'][self::PAYMENT]);

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 2]);

    $this->assertSame([], $this->mailItems());
  }

  public function testAFailingFailureNoticeDoesNotThrow() {
    $this->seedPendingReceipt(['billing_snapshot' => 'not json']);
    myapi_test_db_fail_reads('users');

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 2]);

    $this->assertSame('failed', $this->receipt()['status']);
    $this->assertStringContainsString('could not be told', end($GLOBALS['myapi_test_watchdog'])['text']);
  }

  /* -------------------------------------------------------------------------
   * Deleting the payment.
   * ---------------------------------------------------------------------- */

  /**
   * @dataProvider provideStatusBeforeDeletion
   */
  public function testDeletingThePaymentVoidsItsReceiptAndRendersThePdfAtOnce($status, $pdf_fid) {
    $this->seedPendingReceipt(['status' => $status, 'pdf_fid' => $pdf_fid]);

    myapi_node_delete($GLOBALS['myapi_test_nodes'][self::PAYMENT]);

    $row = $this->receipt();
    $this->assertSame('voided', $row['status']);
    $this->assertSame('payment_deleted', $row['void_reason']);
    $this->assertSame(1, $row['pdf_fid'], 'the watermarked PDF, stored in this request');
    $this->assertCount(1, $GLOBALS['myapi_test_saved_data']);
    $this->assertStringEndsWith('/receipt-000277-v1.pdf', $GLOBALS['myapi_test_saved_data'][0]['uri'], 'over the original');
    $this->assertSame([], myapi_test_queue_items(MYAPI_PAYMENT_RECEIPT_QUEUE), 'the queue could not draw a deleted payment');
    $this->assertSame([], $this->mailItems());
    $this->assertSame([], myapi_test_db_writes('myapi_notifications'));
    $this->assertSame([], $GLOBALS['myapi_test_locks'] ?? [], 'the lock is released');
  }

  public static function provideStatusBeforeDeletion() {
    return [
      'generated' => ['generated', 77],
      'pending'   => ['pending', NULL],
      'failed'    => ['failed', NULL],
    ];
  }

  public function testDeletingACancelledPaymentOnlyBuildsThePdfItWasOwed() {
    $this->seedPendingReceipt(['status' => 'voided', 'pdf_fid' => NULL]);

    myapi_node_delete($GLOBALS['myapi_test_nodes'][self::PAYMENT]);

    $this->assertSame(1, $this->receipt()['pdf_fid']);
    $this->assertArrayNotHasKey('void_reason', $this->receipt(), 'the cancellation voided it, not the deletion');
  }

  public function testDeletingACancelledPaymentWithItsPdfChangesNothing() {
    $this->seedPendingReceipt(['status' => 'voided', 'pdf_fid' => 77]);

    myapi_node_delete($GLOBALS['myapi_test_nodes'][self::PAYMENT]);

    $this->assertSame(77, $this->receipt()['pdf_fid']);
    $this->assertSame([], $GLOBALS['myapi_test_saved_data'] ?? []);
  }

  public function testAPdfThatFailsWhileDeletingLeavesTheReceiptVoidedWithoutIt() {
    $this->seedPendingReceipt(['status' => 'generated', 'pdf_fid' => 77]);
    $GLOBALS['myapi_test_file_prepare_fails'] = TRUE;

    myapi_node_delete($GLOBALS['myapi_test_nodes'][self::PAYMENT]);

    $row = $this->receipt();
    $this->assertSame('voided', $row['status']);
    $this->assertNull($row['pdf_fid'], 'the unmarked original cannot be downloaded');
    $this->assertNotEmpty($row['last_error']);
    $this->assertSame([], $this->requeued());
  }

  public function testDeletingWhileTheWorkerHoldsTheLockStillVoids() {
    $this->seedPendingReceipt();
    $GLOBALS['myapi_test_locks_taken'] = [myapi_payment_receipt_issue_lock_name(self::RECEIPT)];

    myapi_node_delete($GLOBALS['myapi_test_nodes'][self::PAYMENT]);

    $this->assertSame('voided', $this->receipt()['status']);
    $this->assertNull($this->receipt()['pdf_fid']);
  }

  public function testAFailingVoidDoesNotStopTheDeletion() {
    $this->seedPendingReceipt(['status' => 'generated', 'pdf_fid' => 77]);
    myapi_test_db_fail_writes('myapi_payment_receipts');

    myapi_node_delete($GLOBALS['myapi_test_nodes'][self::PAYMENT]);

    $this->assertSame('generated', $this->receipt()['status']);
    $this->assertStringContainsString('not voided for deleted payment', $GLOBALS['myapi_test_watchdog'][0]['text']);
  }

  public function testAFailureThatHealsIsGeneratedOnTheNextCron() {
    $this->seedPendingReceipt();
    $GLOBALS['myapi_test_file_prepare_fails'] = TRUE;
    DrupalQueue::get(MYAPI_PAYMENT_RECEIPT_QUEUE)->createItem(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $this->cronRun();
    $this->assertSame('failed', $this->receipt()['status']);

    unset($GLOBALS['myapi_test_file_prepare_fails']);
    $this->cronRun();

    $this->assertSame('generated', $this->receipt()['status']);
    $this->assertSame([], $this->requeued());
    $this->assertCount(1, myapi_test_queue_items(MYAPI_MAIL_QUEUE));
  }

  public function testReleasingRetriesMovesEveryParkedItemOnce() {
    $retry = DrupalQueue::get(MYAPI_PAYMENT_RECEIPT_RETRY_QUEUE);
    $retry->createItem(['receipt_id' => 1, 'attempts' => 1]);
    $retry->createItem(['receipt_id' => 2, 'attempts' => 2]);

    $this->assertSame(2, myapi_payment_receipt_issue_release_retries());
    $this->assertSame(0, myapi_payment_receipt_issue_release_retries(), 'nothing left to release');

    $this->assertSame([], $this->requeued());
    $this->assertSame([
      ['receipt_id' => 1, 'attempts' => 1],
      ['receipt_id' => 2, 'attempts' => 2],
    ], array_column(myapi_test_queue_items(MYAPI_PAYMENT_RECEIPT_QUEUE), 'data'));
  }

  public function testHookCronQueueInfoReleasesTheParkedReceipts() {
    DrupalQueue::get(MYAPI_PAYMENT_RECEIPT_RETRY_QUEUE)->createItem(['receipt_id' => 1, 'attempts' => 1]);

    $info = myapi_cron_queue_info();

    $this->assertArrayNotHasKey(MYAPI_PAYMENT_RECEIPT_RETRY_QUEUE, $info, 'nothing drains the holding queue');
    $this->assertSame([], $this->requeued());
    $this->assertSame([['receipt_id' => 1, 'attempts' => 1]], array_column(myapi_test_queue_items(MYAPI_PAYMENT_RECEIPT_QUEUE), 'data'));
  }

  public function testHookCronNoLongerTouchesTheReceiptQueues() {
    $GLOBALS['myapi_test_db']['myapi_tokens'] = [];
    $GLOBALS['myapi_test_db']['myapi_password_reset_tokens'] = [];
    DrupalQueue::get(MYAPI_PAYMENT_RECEIPT_RETRY_QUEUE)->createItem(['receipt_id' => 1, 'attempts' => 1]);

    myapi_cron();

    $this->assertCount(1, $this->requeued(), 'the release lives in hook_cron_queue_info() only');
  }

  public function testAnUnwritablePrivateDirectoryFailsTheRow() {
    $this->seedPendingReceipt();
    $GLOBALS['myapi_test_file_prepare_fails'] = TRUE;

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $this->assertSame('failed', $this->receipt()['status']);
    $this->assertSame([], $GLOBALS['myapi_test_saved_data']);
    $this->assertStringContainsString('not writable', end($GLOBALS['myapi_test_watchdog'])['text']);
  }

  public function testAFileThatCannotBeSavedFailsTheRow() {
    $this->seedPendingReceipt();
    $GLOBALS['myapi_test_file_save_fails'] = TRUE;

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $this->assertSame('failed', $this->receipt()['status']);
    $this->assertSame([], $GLOBALS['myapi_test_file_usage']);
  }

  public function testAMissingReceiptIsIgnoredAndLogged() {
    myapi_test_db_seed(['myapi_payment_receipts' => []]);

    myapi_payment_receipt_queue_worker(['receipt_id' => 999, 'attempts' => 0]);

    $this->assertSame([], $this->requeued());
    $this->assertSame([], $GLOBALS['myapi_test_saved_data']);
    $this->assertStringContainsString('does not exist', $GLOBALS['myapi_test_watchdog'][0]['text']);
  }

  public function testAGeneratedRowIsNotRenderedAgain() {
    $this->seedPendingReceipt(['status' => 'generated', 'pdf_fid' => 77]);

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $this->assertSame(77, $this->receipt()['pdf_fid']);
    $this->assertSame([], $GLOBALS['myapi_test_saved_data']);
  }

  /* -------------------------------------------------------------------------
   * The voided PDF (SPEC 145).
   * ---------------------------------------------------------------------- */

  const RECEIPT_URI = 'private://payment_receipts/42/2026/07/receipt-000277-v1.pdf';

  /**
   * The original PDF of the receipt, already stored with its usage.
   */
  private function seedStoredOriginal($fid = 77) {
    myapi_test_file_seed([$fid => ['fid' => $fid, 'uri' => self::RECEIPT_URI, 'status' => FILE_STATUS_PERMANENT]]);
    $GLOBALS['myapi_test_file_usage'] = [['op' => 'add', 'fid' => $fid, 'module' => 'myapi', 'type' => 'node', 'id' => self::PAYMENT]];
  }

  private function assertNothingWasSent() {
    $this->assertSame([], myapi_test_queue_items(MYAPI_MAIL_QUEUE), 'no mail');
    $this->assertSame([], myapi_test_db_writes('myapi_notifications'), 'no notification');
    $this->assertSame([], myapi_test_queue_items(MYAPI_ONESIGNAL_QUEUE), 'no push');
  }

  public function testAVoidedRowWithoutPdfGetsItsVoidedPdfOverTheOriginal() {
    $this->seedPendingReceipt(['status' => 'voided']);
    $this->seedStoredOriginal();

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $row = $this->receipt();
    $this->assertSame('voided', $row['status'], 'the row stays voided');
    $this->assertSame(77, $row['pdf_fid'], 'the file of the original is reused');

    $this->assertCount(1, $GLOBALS['myapi_test_saved_data']);
    $this->assertSame(self::RECEIPT_URI, $GLOBALS['myapi_test_saved_data'][0]['uri']);
    $this->assertSame(FILE_EXISTS_REPLACE, $GLOBALS['myapi_test_saved_data'][0]['replace']);
    $this->assertStringStartsWith('%PDF-', $GLOBALS['myapi_test_saved_data'][0]['data']);
    $this->assertCount(1, $GLOBALS['myapi_test_file_usage'], 'no second file_usage for the reused file');

    $this->assertNothingWasSent();
    $this->assertSame([], $this->requeued());
    $this->assertSame([], myapi_test_queue_items(MYAPI_PAYMENT_RECEIPT_QUEUE));
    $this->assertSame([], $GLOBALS['myapi_test_watchdog']);
  }

  public function testAVoidedRowThatNeverHadAPdfGetsOneToo() {
    $this->seedPendingReceipt(['status' => 'voided']);

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $row = $this->receipt();
    $this->assertSame('voided', $row['status']);
    $this->assertSame(1, $row['pdf_fid']);
    $this->assertSame([['op' => 'add', 'fid' => 1, 'module' => 'myapi', 'type' => 'node', 'id' => self::PAYMENT]], $GLOBALS['myapi_test_file_usage']);
    $this->assertNothingWasSent();
  }

  public function testAVoidedRowWithPdfIsIgnored() {
    $this->seedPendingReceipt(['status' => 'voided', 'pdf_fid' => 77]);

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $this->assertSame('voided', $this->receipt()['status']);
    $this->assertSame(77, $this->receipt()['pdf_fid']);
    $this->assertSame([], $GLOBALS['myapi_test_saved_data']);
    $this->assertNothingWasSent();
  }

  public function testASupersededRowIsIgnored() {
    $this->seedPendingReceipt(['status' => 'superseded']);

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $this->assertSame('superseded', $this->receipt()['status']);
    $this->assertSame([], $GLOBALS['myapi_test_saved_data']);
  }

  public function testARowVoidedDuringTheRenderIsNotGeneratedNorMailedAndIsEnqueuedAgain() {
    $this->seedPendingReceipt();
    // The payment is voided after the worker read the row, while the PDF is
    // being stored.
    $GLOBALS['myapi_test_file_prepare_callback'] = function () {
      unset($GLOBALS['myapi_test_file_prepare_callback']);
      $GLOBALS['myapi_test_db']['myapi_payment_receipts'][0]['status'] = 'voided';
      $GLOBALS['myapi_test_db']['myapi_payment_receipts'][0]['pdf_fid'] = NULL;
    };

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $row = $this->receipt();
    $this->assertSame('voided', $row['status'], 'never overwritten with generated');
    $this->assertNull($row['pdf_fid'], 'the unmarked file is not served');
    $this->assertNothingWasSent();
    $this->assertSame([['receipt_id' => self::RECEIPT, 'attempts' => 0]], array_column(myapi_test_queue_items(MYAPI_PAYMENT_RECEIPT_QUEUE), 'data'));
    $this->assertSame([], $this->requeued(), 'not a failure: nothing is parked');
    $this->assertSame([WATCHDOG_INFO], array_column($GLOBALS['myapi_test_watchdog'], 'severity'));

    // The fresh item rebuilds the file for the current status, at the same URI.
    $this->assertSame(1, $this->cronRun());

    $row = $this->receipt();
    $this->assertSame('voided', $row['status']);
    $this->assertSame(1, $row['pdf_fid']);
    $this->assertSame([self::RECEIPT_URI, self::RECEIPT_URI], array_column($GLOBALS['myapi_test_saved_data'], 'uri'));
    $this->assertCount(1, $GLOBALS['myapi_test_file_usage'], 'the reused file keeps one usage');
    $this->assertNothingWasSent();
  }

  public function testAReenqueueThatFailsDoesNotThrowAndIsLogged() {
    $this->seedPendingReceipt();
    $GLOBALS['myapi_test_file_prepare_callback'] = function () {
      unset($GLOBALS['myapi_test_file_prepare_callback']);
      $GLOBALS['myapi_test_db']['myapi_payment_receipts'][0]['status'] = 'voided';
      $GLOBALS['myapi_test_db']['myapi_payment_receipts'][0]['pdf_fid'] = NULL;
      $GLOBALS['myapi_test_queue_create_fails'] = [MYAPI_PAYMENT_RECEIPT_QUEUE];
    };

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $row = $this->receipt();
    $this->assertSame('voided', $row['status']);
    $this->assertNull($row['pdf_fid']);
    $this->assertSame([], myapi_test_queue_items(MYAPI_PAYMENT_RECEIPT_QUEUE));
    $this->assertSame([], $this->requeued(), 'not parked either: it is not a render failure');
    $this->assertNothingWasSent();
    $this->assertCount(1, $GLOBALS['myapi_test_watchdog']);
    $this->assertSame(WATCHDOG_ERROR, $GLOBALS['myapi_test_watchdog'][0]['severity']);
    $this->assertStringContainsString('could not be enqueued again', $GLOBALS['myapi_test_watchdog'][0]['text']);
  }

  public function testAFailedRenderOfAVoidedRowKeepsItVoidedAndParksIt() {
    $this->seedPendingReceipt(['status' => 'voided', 'billing_snapshot' => 'not json']);

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $this->assertSame('voided', $this->receipt()['status'], 'never failed');
    $this->assertNull($this->receipt()['pdf_fid']);
    $this->assertSame([['receipt_id' => self::RECEIPT, 'attempts' => 1]], $this->requeued());
    $this->assertSame(WATCHDOG_WARNING, end($GLOBALS['myapi_test_watchdog'])['severity']);
  }

  public function testAVoidedRowThatAlwaysFailsStaysVoidedWithoutPdfAndLogsAnError() {
    $this->seedPendingReceipt(['status' => 'voided', 'billing_snapshot' => 'not json']);
    DrupalQueue::get(MYAPI_PAYMENT_RECEIPT_QUEUE)->createItem(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $this->cronRun();
    $this->cronRun();
    $this->cronRun();

    $this->assertSame('voided', $this->receipt()['status']);
    $this->assertNull($this->receipt()['pdf_fid']);
    $this->assertSame([], $this->requeued());
    $this->assertSame(0, $this->cronRun());
    $this->assertSame([WATCHDOG_WARNING, WATCHDOG_WARNING, WATCHDOG_ERROR], array_column($GLOBALS['myapi_test_watchdog'], 'severity'));
    $this->assertNothingWasSent();
  }

  public function testARowVoidedDuringAFailedRenderIsNotMarkedFailed() {
    $this->seedPendingReceipt();
    $GLOBALS['myapi_test_file_prepare_fails'] = TRUE;
    $GLOBALS['myapi_test_file_prepare_callback'] = function () {
      $GLOBALS['myapi_test_db']['myapi_payment_receipts'][0]['status'] = 'voided';
    };

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $this->assertSame('voided', $this->receipt()['status']);
    $this->assertSame([['receipt_id' => self::RECEIPT, 'attempts' => 1]], $this->requeued());
  }

  public function testARetryThatReusesAStoredFileDoesNotAddASecondUsage() {
    $this->seedPendingReceipt(['status' => 'failed']);
    $this->seedStoredOriginal();

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 1]);

    $this->assertSame('generated', $this->receipt()['status']);
    $this->assertSame(77, $this->receipt()['pdf_fid']);
    $this->assertCount(1, $GLOBALS['myapi_test_file_usage']);
  }

  /* -------------------------------------------------------------------------
   * The reason of the last failed attempt (SPEC 149).
   * ---------------------------------------------------------------------- */

  public function testAFailedAttemptStoresItsReasonAndItsTime() {
    $this->seedPendingReceipt();
    $GLOBALS['myapi_test_file_prepare_fails'] = TRUE;

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $row = $this->receipt();
    $this->assertSame('failed', $row['status']);
    $this->assertSame('The directory private://payment_receipts/42/2026/07 cannot be created or is not writable.', $row['last_error']);
    $this->assertSame(REQUEST_TIME, $row['last_error_time']);
  }

  public function testAFailedAttemptOfAVoidedRowStoresItsReasonAndKeepsItVoided() {
    $this->seedPendingReceipt(['status' => 'voided']);
    $GLOBALS['myapi_test_file_prepare_fails'] = TRUE;

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $row = $this->receipt();
    $this->assertSame('voided', $row['status']);
    $this->assertStringContainsString('cannot be created', $row['last_error']);
    $this->assertSame(REQUEST_TIME, $row['last_error_time']);
  }

  public function testEveryFailedAttemptOverwritesTheReasonOfThePreviousOne() {
    $this->seedPendingReceipt(['status' => 'failed', 'last_error' => 'An older reason.', 'last_error_time' => 1]);
    $GLOBALS['myapi_test_file_save_fails'] = TRUE;

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 1]);

    $row = $this->receipt();
    $this->assertStringContainsString('could not be saved', $row['last_error']);
    $this->assertSame(REQUEST_TIME, $row['last_error_time']);
  }

  public function testTheStoredReasonIsCutToTheLengthOfTheColumn() {
    $this->seedPendingReceipt();

    myapi_payment_receipt_issue_fail(self::RECEIPT, ['receipt_id' => self::RECEIPT, 'attempts' => 0], 1, new RuntimeException(str_repeat('ñ', 300)));

    $this->assertSame(str_repeat('ñ', 255), $this->receipt()['last_error'], '255 characters, not 255 bytes');
  }

  public function testTheReasonTextSurvivesAnEmptyOrBrokenMessage() {
    $this->assertSame('RuntimeException', myapi_payment_receipt_issue_error_text(new RuntimeException('')));
    $this->assertSame('LogicException', myapi_payment_receipt_issue_error_text(new LogicException("  \n")));

    $text = myapi_payment_receipt_issue_error_text(new RuntimeException("broken \xC3 byte"));
    $this->assertTrue(mb_check_encoding($text, 'UTF-8'), 'the database refuses invalid UTF-8');
    $this->assertStringStartsWith('broken ', $text);
  }

  /**
   * @dataProvider statusesAFailureNeverWrites
   */
  public function testAFailureNeverWritesAReasonOnARowThatNeedsNoPdf($status) {
    $this->seedPendingReceipt(['status' => $status, 'pdf_fid' => 77, 'last_error' => NULL, 'last_error_time' => NULL]);

    myapi_payment_receipt_issue_fail(self::RECEIPT, ['receipt_id' => self::RECEIPT, 'attempts' => 0], 1, new RuntimeException('Late failure.'));

    $row = $this->receipt();
    $this->assertSame($status, $row['status']);
    $this->assertNull($row['last_error']);
    $this->assertNull($row['last_error_time']);
  }

  /**
   * 'voided' is here WITH its PDF (the test seeds pdf_fid 77): a stale queue
   * item of a voided receipt that is complete must not leave a reason on it.
   * Without a PDF it does store one, see
   * testAFailedAttemptOfAVoidedRowStoresItsReasonAndKeepsItVoided().
   */
  public static function statusesAFailureNeverWrites() {
    return [['generated'], ['superseded'], ['voided']];
  }

  public function testAStoredPdfClearsTheReason() {
    $this->seedPendingReceipt(['status' => 'failed', 'last_error' => 'An older reason.', 'last_error_time' => 1]);

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 1]);

    $row = $this->receipt();
    $this->assertSame('generated', $row['status']);
    $this->assertNull($row['last_error']);
    $this->assertNull($row['last_error_time']);
  }

  public function testAStoredVoidedPdfClearsTheReasonToo() {
    $this->seedPendingReceipt(['status' => 'voided', 'last_error' => 'An older reason.', 'last_error_time' => 1]);

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 1]);

    $row = $this->receipt();
    $this->assertSame('voided', $row['status']);
    $this->assertSame(1, $row['pdf_fid']);
    $this->assertNull($row['last_error']);
    $this->assertNull($row['last_error_time']);
  }

  public function testAFailureThatHealsLeavesNoReasonBehind() {
    $this->seedPendingReceipt();
    $GLOBALS['myapi_test_file_prepare_fails'] = TRUE;
    DrupalQueue::get(MYAPI_PAYMENT_RECEIPT_QUEUE)->createItem(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $this->cronRun();
    $this->assertNotNull($this->receipt()['last_error']);

    unset($GLOBALS['myapi_test_file_prepare_fails']);
    $this->cronRun();

    $this->assertSame('generated', $this->receipt()['status']);
    $this->assertNull($this->receipt()['last_error']);
    $this->assertNull($this->receipt()['last_error_time']);
  }

  /* -------------------------------------------------------------------------
   * The lock and the operator's retry (SPEC 149).
   * ---------------------------------------------------------------------- */

  const LOCK = 'myapi_payment_receipt_812';

  private function seedOperator() {
    $GLOBALS['user'] = (object) ['uid' => 7];
  }

  private function lockOps() {
    return array_map(function ($entry) {
      return $entry['op'] . ' ' . $entry['name'];
    }, $GLOBALS['myapi_test_lock_log']);
  }

  private function retryLog() {
    $entry = end($GLOBALS['myapi_test_watchdog']);
    $this->assertStringContainsString('retried by user 7', $entry['text']);

    return $entry;
  }

  public function testTheLockNameIsPerReceipt() {
    $this->assertSame(812, self::RECEIPT, 'the LOCK constant of this test spells the id out');
    $this->assertSame(self::LOCK, myapi_payment_receipt_issue_lock_name(self::RECEIPT));
    $this->assertNotSame(self::LOCK, myapi_payment_receipt_issue_lock_name(self::RECEIPT + 1));
  }

  public function testTheWorkerTakesAndReleasesTheLockOfTheReceipt() {
    $this->seedPendingReceipt();

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $this->assertSame(['acquire ' . self::LOCK, 'release ' . self::LOCK], $this->lockOps());
    $this->assertSame([], $GLOBALS['myapi_test_locks']);
  }

  public function testTheWorkerReleasesTheLockWhenTheRenderFails() {
    $this->seedPendingReceipt();
    $GLOBALS['myapi_test_file_prepare_fails'] = TRUE;

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $this->assertSame('failed', $this->receipt()['status']);
    $this->assertSame([], $GLOBALS['myapi_test_locks']);
  }

  public function testTheWorkerParksAnItemWhoseReceiptIsLockedWithoutSpendingAnAttempt() {
    $this->seedPendingReceipt();
    $GLOBALS['myapi_test_locks_taken'] = [self::LOCK];

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 1]);

    $this->assertSame('pending', $this->receipt()['status'], 'the row is not touched');
    $this->assertSame([], $GLOBALS['myapi_test_saved_data'], 'nothing is rendered');
    $this->assertSame([['receipt_id' => self::RECEIPT, 'attempts' => 1]], $this->requeued(), 'same attempts');
    $this->assertSame(['acquire ' . self::LOCK], $this->lockOps(), 'a lock that was not taken is not released');
    $this->assertSame([WATCHDOG_INFO], array_column($GLOBALS['myapi_test_watchdog'], 'severity'));
  }

  public function testTheWorkerDoesNotThrowWhenTheLockBackendIsDown() {
    $this->seedPendingReceipt();
    $GLOBALS['myapi_test_lock_throws'] = TRUE;

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $this->assertSame([['receipt_id' => self::RECEIPT, 'attempts' => 1]], $this->requeued());
  }

  /**
   * @dataProvider statusesTheRetryGenerates
   */
  public function testARetryGeneratesThePdfInTheSameCall($status) {
    $this->seedPendingReceipt(['status' => $status, 'last_error' => 'An older reason.', 'last_error_time' => 1]);
    $this->seedOperator();

    $result = myapi_payment_receipt_retry(self::RECEIPT);

    $this->assertSame(['result' => 'generated', 'error' => NULL], $result);
    $row = $this->receipt();
    $this->assertSame('generated', $row['status']);
    $this->assertSame(1, $row['pdf_fid']);
    $this->assertNull($row['last_error']);
    $this->assertNull($row['last_error_time']);
    $this->assertSame(277, $row['number'], 'the number is reused');
    $this->assertSame('K7M2AAAAAAAAAAAAAAAB', $row['security_code'], 'the security code is reused');

    $this->assertCount(1, myapi_test_queue_items(MYAPI_MAIL_QUEUE), 'the mail, as in the regular emission');
    $this->assertCount(1, myapi_test_db_writes('myapi_notifications'));
    $this->assertCount(1, myapi_test_queue_items(MYAPI_ONESIGNAL_QUEUE));
    $this->assertSame([], myapi_test_queue_items(MYAPI_PAYMENT_RECEIPT_QUEUE));
    $this->assertSame([], $this->requeued());

    $this->assertSame(['acquire ' . self::LOCK, 'release ' . self::LOCK], $this->lockOps());
    $this->assertCount(1, $GLOBALS['myapi_test_watchdog']);
    $log = $this->retryLog();
    $this->assertSame(WATCHDOG_INFO, $log['severity']);
    $this->assertSame('Payment receipt 812 retried by user 7: generated', $log['text']);
  }

  public static function statusesTheRetryGenerates() {
    return [['failed'], ['pending']];
  }

  public function testARetryOfAVoidedRowStoresItsPdfAndSendsNothing() {
    $this->seedPendingReceipt(['status' => 'voided', 'last_error' => 'An older reason.', 'last_error_time' => 1]);
    $this->seedOperator();

    $result = myapi_payment_receipt_retry(self::RECEIPT);

    $this->assertSame(['result' => 'voided_generated', 'error' => NULL], $result);
    $row = $this->receipt();
    $this->assertSame('voided', $row['status']);
    $this->assertSame(1, $row['pdf_fid']);
    $this->assertNull($row['last_error']);
    $this->assertNothingWasSent();
    $this->assertStringEndsWith(': voided_generated', $this->retryLog()['text']);
  }

  public function testAFailedRetryStoresTheReasonAndSchedulesNothing() {
    $this->seedPendingReceipt(['status' => 'failed']);
    $this->seedOperator();
    $GLOBALS['myapi_test_file_prepare_fails'] = TRUE;

    $result = myapi_payment_receipt_retry(self::RECEIPT);

    $reason = 'The directory private://payment_receipts/42/2026/07 cannot be created or is not writable.';
    $this->assertSame(['result' => 'failed', 'error' => $reason], $result);
    $row = $this->receipt();
    $this->assertSame('failed', $row['status']);
    $this->assertNull($row['pdf_fid']);
    $this->assertSame($reason, $row['last_error']);
    $this->assertSame(REQUEST_TIME, $row['last_error_time']);

    $this->assertSame([], $this->requeued(), 'no automatic retry');
    $this->assertSame([], myapi_test_queue_items(MYAPI_PAYMENT_RECEIPT_QUEUE));
    $this->assertNothingWasSent();
    $this->assertSame([], $GLOBALS['myapi_test_locks'], 'the lock is released');

    $log = $this->retryLog();
    $this->assertSame(WATCHDOG_ERROR, $log['severity']);
    $this->assertStringContainsString(': failed (' . $reason . ')', $log['text']);
  }

  public function testAFailedRetryOfAPendingRowMarksItFailed() {
    $this->seedPendingReceipt();
    $GLOBALS['myapi_test_file_save_fails'] = TRUE;

    $this->assertSame('failed', myapi_payment_receipt_retry(self::RECEIPT)['result']);
    $this->assertSame('failed', $this->receipt()['status']);
  }

  public function testAFailedRetryOfAVoidedRowKeepsItVoided() {
    $this->seedPendingReceipt(['status' => 'voided']);
    $GLOBALS['myapi_test_file_save_fails'] = TRUE;

    $result = myapi_payment_receipt_retry(self::RECEIPT);

    $this->assertSame('failed', $result['result']);
    $this->assertSame('voided', $this->receipt()['status']);
    $this->assertSame($result['error'], $this->receipt()['last_error']);
    $this->assertSame([], $this->requeued());
  }

  public function testAnOperatorRetryLeavesTheAutomaticAttemptsAlone() {
    $this->seedPendingReceipt(['status' => 'failed']);
    $GLOBALS['myapi_test_file_prepare_fails'] = TRUE;
    DrupalQueue::get(MYAPI_PAYMENT_RECEIPT_RETRY_QUEUE)->createItem(['receipt_id' => self::RECEIPT, 'attempts' => 2]);

    myapi_payment_receipt_retry(self::RECEIPT);

    $this->assertSame([['receipt_id' => self::RECEIPT, 'attempts' => 2]], $this->requeued(), 'neither counted nor restarted');
  }

  public function testARetryWhileTheLockIsTakenChangesNothing() {
    $this->seedPendingReceipt(['status' => 'failed']);
    $this->seedOperator();
    $GLOBALS['myapi_test_locks_taken'] = [self::LOCK];
    $before = $this->receipt();

    $result = myapi_payment_receipt_retry(self::RECEIPT);

    $this->assertSame(['result' => 'locked', 'error' => NULL], $result);
    $this->assertSame($before, $this->receipt());
    $this->assertSame([], $GLOBALS['myapi_test_saved_data']);
    $this->assertSame(['acquire ' . self::LOCK], $this->lockOps(), 'somebody else\'s lock is not released');
    $this->assertStringEndsWith(': locked', $this->retryLog()['text']);
  }

  /**
   * @dataProvider rowsThatNeedNoRetry
   */
  public function testARetryOfARowThatNoLongerQualifiesChangesNothing(array $receipt) {
    $this->seedPendingReceipt($receipt);
    $this->seedOperator();
    $before = $this->receipt();

    $result = myapi_payment_receipt_retry(self::RECEIPT);

    $this->assertSame(['result' => 'not_needed', 'error' => NULL], $result);
    $this->assertSame($before, $this->receipt());
    $this->assertSame([], $GLOBALS['myapi_test_saved_data']);
    $this->assertNothingWasSent();
    $this->assertSame([], $GLOBALS['myapi_test_locks']);
    $this->assertStringEndsWith(': not_needed', $this->retryLog()['text']);
  }

  public static function rowsThatNeedNoRetry() {
    return [
      'generated'         => [['status' => 'generated', 'pdf_fid' => 77]],
      'superseded'        => [['status' => 'superseded']],
      'voided with PDF'   => [['status' => 'voided', 'pdf_fid' => 77]],
      'failed with a PDF' => [['status' => 'failed', 'pdf_fid' => 77]],
    ];
  }

  public function testARetryOfAnEarlierVersionChangesNothing() {
    $this->seedPendingReceipt(['status' => 'voided']);
    $GLOBALS['myapi_test_db']['myapi_payment_receipts'][] = ['id' => 813, 'version' => 2, 'status' => 'generated', 'pdf_fid' => 78]
      + $GLOBALS['myapi_test_db']['myapi_payment_receipts'][0];

    $this->assertSame('not_needed', myapi_payment_receipt_retry(self::RECEIPT)['result']);
    $this->assertSame([], $GLOBALS['myapi_test_saved_data']);
  }

  public function testARetryOfAReceiptThatDoesNotExistIsNotNeeded() {
    $this->seedPendingReceipt();

    $this->assertSame('not_needed', myapi_payment_receipt_retry(999)['result']);
    $this->assertSame('not_needed', myapi_payment_receipt_retry(0)['result']);
    $this->assertSame('pending', $this->receipt()['status']);
  }

  public function testARowThatChangesDuringTheRetryIsLeftToTheQueue() {
    $this->seedPendingReceipt(['status' => 'failed']);
    $GLOBALS['myapi_test_file_prepare_callback'] = function () {
      unset($GLOBALS['myapi_test_file_prepare_callback']);
      $GLOBALS['myapi_test_db']['myapi_payment_receipts'][0]['status'] = 'voided';
    };

    $result = myapi_payment_receipt_retry(self::RECEIPT);

    $this->assertSame(['result' => 'not_needed', 'error' => NULL], $result);
    $this->assertSame('voided', $this->receipt()['status']);
    $this->assertNull($this->receipt()['pdf_fid']);
    $this->assertNothingWasSent();
    $this->assertSame([['receipt_id' => self::RECEIPT, 'attempts' => 0]], array_column(myapi_test_queue_items(MYAPI_PAYMENT_RECEIPT_QUEUE), 'data'));
  }

  public function testARetryNeverThrowsWhenTheLockBackendIsDown() {
    $this->seedPendingReceipt(['status' => 'failed']);
    $GLOBALS['myapi_test_lock_throws'] = TRUE;

    $result = myapi_payment_receipt_retry(self::RECEIPT);

    $this->assertSame(['result' => 'failed', 'error' => 'The lock backend is not available.'], $result);
    $this->assertSame([], $GLOBALS['myapi_test_saved_data']);
  }

  public function testARetryNeverThrowsWhenTheReceiptsCannotBeRead() {
    $this->seedPendingReceipt(['status' => 'failed']);
    myapi_test_db_fail_reads('myapi_payment_receipts');

    $result = myapi_payment_receipt_retry(self::RECEIPT);

    $this->assertSame('failed', $result['result']);
    $this->assertNotSame('', (string) $result['error']);
    $this->assertSame([], $GLOBALS['myapi_test_locks'], 'the lock is released');
  }

  public function testARetryNeverThrowsWhenTheRowCannotBeWritten() {
    $this->seedPendingReceipt(['status' => 'failed']);
    myapi_test_db_fail_writes('myapi_payment_receipts');

    $result = myapi_payment_receipt_retry(self::RECEIPT);

    $this->assertSame('failed', $result['result']);
    $this->assertSame([], $this->requeued());
    $this->assertSame([], $GLOBALS['myapi_test_locks']);
  }

  /**
   * @dataProvider retryAllowedCases
   */
  public function testRetryIsAllowedOnlyWithTheThreeConditions($expected, array $receipt) {
    $this->seedPendingReceipt($receipt);

    $this->assertSame($expected, myapi_payment_receipt_retry_allowed(myapi_payment_receipt_load(self::RECEIPT)));
  }

  public static function retryAllowedCases() {
    return [
      'failed'             => [TRUE, ['status' => 'failed']],
      'pending'            => [TRUE, ['status' => 'pending']],
      'voided without PDF' => [TRUE, ['status' => 'voided']],
      'voided with PDF'    => [FALSE, ['status' => 'voided', 'pdf_fid' => 77]],
      'generated'          => [FALSE, ['status' => 'generated', 'pdf_fid' => 77]],
      'superseded'         => [FALSE, ['status' => 'superseded']],
    ];
  }

  public function testRetryIsNotAllowedOnAnEarlierVersionNorWithoutARow() {
    $this->seedPendingReceipt(['status' => 'failed']);
    $GLOBALS['myapi_test_db']['myapi_payment_receipts'][] = ['id' => 813, 'version' => 2, 'status' => 'pending']
      + $GLOBALS['myapi_test_db']['myapi_payment_receipts'][0];

    $this->assertFalse(myapi_payment_receipt_retry_allowed(myapi_payment_receipt_load(self::RECEIPT)));
    $this->assertTrue(myapi_payment_receipt_retry_allowed(myapi_payment_receipt_load(813)));
    $this->assertFalse(myapi_payment_receipt_retry_allowed(FALSE));
  }

  /* -------------------------------------------------------------------------
   * The mail.
   * ---------------------------------------------------------------------- */

  private function mailItems() {
    return array_column(myapi_test_queue_items(MYAPI_MAIL_QUEUE), 'data');
  }

  private function runWorkerWithPayer(array $account, array $receipt = []) {
    $GLOBALS['myapi_test_users'] = [15 => $account + ['uid' => 15, 'mail' => 'ana@example.com', 'status' => 1]];
    $this->seedPendingReceipt($receipt);
    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $items = $this->mailItems();
    $this->assertCount(1, $items);

    return $items[0];
  }

  public function testTheMailItemCarriesTheDocumentedParams() {
    $item = $this->runWorkerWithPayer([]);

    $this->assertSame('payment_receipt', $item['key']);
    $this->assertSame('billing@example.com', $item['to'], 'the snapshot e-mail wins');
    $this->assertSame(0, $item['attempts']);
    $this->assertSame('myapi_payment_receipt_mail_result', $item['result_callback']);
    $this->assertSame([
      'lang'        => 'es',
      'receipt_id'  => self::RECEIPT,
      'receipt_fid' => 1,
      'filename'    => 'comprobante-000277.pdf',
      'number'      => '000277',
      'code'        => '42-277',
      'reference'   => '000123',
      'amount'      => '125.50',
      'date'        => '03/07/2026',
      'condominium' => 'Condominio Galicia',
      'payer_name'  => 'x x',
    ], $item['params']);
    $this->assertStringNotContainsString('K7M2AAAAAAAAAAAAAAAB', serialize($item), 'the security code never travels');
  }

  public function testTheMailFallsBackToTheAccountAddress() {
    $snapshot = json_encode(['email' => ''] + array_fill_keys(self::SNAPSHOT_KEYS, 'x'));

    $item = $this->runWorkerWithPayer([], ['billing_snapshot' => $snapshot]);

    $this->assertSame('ana@example.com', $item['to']);
  }

  public function testTheMailIsEnglishWhenTheAccountLanguageIsEnglish() {
    $item = $this->runWorkerWithPayer(['language' => 'en']);

    $this->assertSame('en', $item['params']['lang']);
    $this->assertSame('receipt-000277.pdf', $item['params']['filename']);
  }

  public function testTheMailIsSpanishForSpanishOrAnEmptyLanguage() {
    $this->assertSame('es', $this->runWorkerWithPayer(['language' => 'es'])['params']['lang']);

    myapi_test_queue_reset();
    $this->assertSame('es', $this->runWorkerWithPayer(['language' => ''])['params']['lang']);
  }

  public function testTheMailGoesToTheStoredPayerEvenIfTheOccupantsChanged() {
    $GLOBALS['myapi_test_users'] = [
      1  => ['uid' => 1, 'mail' => 'admin@example.com', 'status' => 1, 'roles' => [3 => 'administrator']],
      15 => ['uid' => 15, 'mail' => 'ana@example.com', 'status' => 1, 'language' => 'en'],
      22 => ['uid' => 22, 'mail' => 'luis@example.com', 'status' => 1, 'language' => 'es'],
    ];
    // Issued for uid 15; by the time cron runs, only 22 occupies the unit.
    $this->seedPendingReceipt(['billing_snapshot' => json_encode(['email' => ''] + array_fill_keys(self::SNAPSHOT_KEYS, 'x'))]);
    $GLOBALS['myapi_test_nodes'][self::PAYMENT]->uid = 1;
    $GLOBALS['myapi_test_db']['field_data_field_ocupante'] = [
      ['entity_id' => self::UNIT, 'entity_type' => 'node', 'deleted' => 0, 'field_ocupante_target_id' => '22'],
    ];

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $items = $this->mailItems();
    $this->assertCount(1, $items);
    $this->assertSame('ana@example.com', $items[0]['to']);
    $this->assertSame('en', $items[0]['params']['lang']);
  }

  public function testWithAnAdministratorAuthorIssueAndMailAreForTheLowestOccupantOnly() {
    $this->seedEmission();
    $GLOBALS['myapi_test_users'] = [
      1  => ['uid' => 1, 'mail' => 'admin@example.com', 'status' => 1, 'roles' => [3 => 'administrator']],
      15 => ['uid' => 15, 'mail' => 'ana@example.com', 'status' => 1, 'language' => 'en'],
      22 => ['uid' => 22, 'mail' => 'luis@example.com', 'status' => 1, 'language' => 'es'],
    ];
    $GLOBALS['myapi_test_db']['field_data_field_ocupante'] = [
      ['entity_id' => self::UNIT, 'entity_type' => 'node', 'deleted' => 0, 'field_ocupante_target_id' => '22'],
      ['entity_id' => self::UNIT, 'entity_type' => 'node', 'deleted' => 0, 'field_ocupante_target_id' => '15'],
    ];
    $GLOBALS['myapi_test_profile_fields'] = [];

    $payment = $this->payment(['uid' => 1]);
    $GLOBALS['myapi_test_nodes'][self::PAYMENT] = $payment;

    $id = myapi_payment_receipt_issue($payment);
    $receipt = myapi_payment_receipt_load($id);
    $this->assertSame(15, $receipt->payer_uid);

    $receipt->pdf_fid = 5531;
    myapi_payment_receipt_issue_enqueue_mail($receipt);

    $items = $this->mailItems();
    $this->assertCount(1, $items);
    $this->assertSame('ana@example.com', $items[0]['to']);
    $this->assertSame('en', $items[0]['params']['lang']);
  }

  public function testARowWithoutPayerUsesTheSnapshotAddressInSpanish() {
    $item = $this->runWorkerWithPayer(['language' => 'en'], ['payer_uid' => NULL]);

    $this->assertSame('billing@example.com', $item['to']);
    $this->assertSame('es', $item['params']['lang']);
  }

  /**
   * A stored PDF the formatter can read, as fid 5531.
   */
  private function storedPdf() {
    $path = tempnam(sys_get_temp_dir(), 'myapi-receipt-');
    file_put_contents($path, "%PDF-1.7 test");
    $GLOBALS['myapi_test_files'][5531] = (object) ['fid' => 5531, 'uri' => 'private://payment_receipts/42/2026/07/receipt-000277-v1.pdf'];
    $GLOBALS['myapi_test_realpath_map']['private://payment_receipts/42/2026/07/receipt-000277-v1.pdf'] = $path;
    $this->seedMailReceipt();

    return $path;
  }

  /**
   * The receipt row the mail's file belongs to.
   */
  private function seedMailReceipt(array $receipt = []) {
    $GLOBALS['myapi_test_db']['myapi_payment_receipts'] = [$receipt + [
      'id'          => self::RECEIPT,
      'payment_nid' => self::PAYMENT,
      'version'     => 1,
      'pdf_fid'     => 5531,
      'status'      => 'generated',
    ]];
  }

  private function mailParams($lang) {
    return [
      'lang'        => $lang,
      'receipt_fid' => 5531,
      'filename'    => $lang === 'en' ? 'receipt-000277.pdf' : 'comprobante-000277.pdf',
      'number'      => '000277',
      'code'        => '42-277',
      'reference'   => '000123',
      'amount'      => '125.50',
      'date'        => '03/07/2026',
      'condominium' => 'Condominio Galicia',
      'payer_name'  => 'Ana Muñoz Peñafiel',
    ];
  }

  private function format($lang) {
    $message = ['subject' => '', 'body' => [], 'headers' => [], 'params' => $this->mailParams($lang), 'send' => TRUE];
    myapi_mail_format_payment_receipt($message, $this->mailParams($lang));

    return $message;
  }

  public function testTheSpanishMail() {
    $path = $this->storedPdf();

    $message = $this->format('es');

    $this->assertSame('Comprobante de pago N.º 000277', $message['subject']);
    $body = implode('', $message['body']);
    $this->assertStringContainsString('Tu comprobante de pago', $body);
    $this->assertStringContainsString('Hola Ana Muñoz Peñafiel, adjuntamos el comprobante de tu pago en Condominio Galicia.', $body);
    $this->assertStringContainsString('Fecha de pago', $body);
    $this->assertStringContainsString('$125.50', $body);
    $this->assertStringContainsString('42-277', $body);
    $this->assertStringContainsString('Conserve este documento como respaldo de su pago.', $body);
    $this->assertStringContainsString('<html lang="es">', $body);
    $this->assertSame('text/html; charset=UTF-8', $message['headers']['Content-Type']);
    $this->assertSame([[
      'filecontent' => '%PDF-1.7 test',
      'filename'    => 'comprobante-000277.pdf',
      'filemime'    => 'application/pdf',
    ]], $message['params']['attachments']);
    $this->assertTrue($message['send']);

    unlink($path);
  }

  public function testTheEnglishMail() {
    $path = $this->storedPdf();

    $message = $this->format('en');

    $this->assertSame('Payment receipt No. 000277', $message['subject']);
    $body = implode('', $message['body']);
    $this->assertStringContainsString('Your payment receipt', $body);
    $this->assertStringContainsString('Hello Ana Muñoz Peñafiel, please find attached the receipt for your payment at Condominio Galicia.', $body);
    $this->assertStringContainsString('Payment date', $body);
    $this->assertStringContainsString('Keep this document as proof of your payment.', $body);
    $this->assertStringContainsString('<html lang="en">', $body);
    $this->assertSame('receipt-000277.pdf', $message['params']['attachments'][0]['filename']);
    $this->assertSame('application/pdf', $message['params']['attachments'][0]['filemime']);

    unlink($path);
  }

  public function testAnEmptyPayerNameGetsTheAnonymousGreetingInSpanish() {
    $path = $this->storedPdf();
    $params = ['payer_name' => ''] + $this->mailParams('es');
    $message = ['subject' => '', 'body' => [], 'headers' => [], 'params' => $params, 'send' => TRUE];

    myapi_mail_format_payment_receipt($message, $params);

    $body = implode('', $message['body']);
    $this->assertStringContainsString('Hola, adjuntamos el comprobante de tu pago en Condominio Galicia.', $body);
    $this->assertStringNotContainsString('Hola ,', $body);

    unlink($path);
  }

  public function testAnEmptyPayerNameGetsTheAnonymousGreetingInEnglish() {
    $path = $this->storedPdf();
    $params = ['payer_name' => '  '] + $this->mailParams('en');
    $message = ['subject' => '', 'body' => [], 'headers' => [], 'params' => $params, 'send' => TRUE];

    myapi_mail_format_payment_receipt($message, $params);

    $body = implode('', $message['body']);
    $this->assertStringContainsString('Hello, please find attached the receipt for your payment at Condominio Galicia.', $body);
    $this->assertStringNotContainsString('Hello ,', $body);

    unlink($path);
  }

  public function testTheMailOfAReceiptVoidedAndNotRebuiltYetIsNotSent() {
    $path = $this->storedPdf();
    // The payment was cancelled after the mail was enqueued: the row lost its
    // pdf_fid and the original PDF is still on disk.
    $this->seedMailReceipt(['status' => 'voided', 'pdf_fid' => NULL]);

    $message = $this->format('es');

    $this->assertFalse($message['send']);
    $this->assertTrue($message['myapi_cancelled'], 'cancelled on purpose: the mail queue does not retry it');
    $this->assertArrayNotHasKey('attachments', $message['params'], 'the unmarked original is not mailed');
    $this->assertSame([], $message['body']);
    $this->assertCount(1, $GLOBALS['myapi_test_watchdog']);
    $this->assertSame(WATCHDOG_NOTICE, $GLOBALS['myapi_test_watchdog'][0]['severity']);
    $this->assertStringContainsString('not the PDF of a generated receipt', $GLOBALS['myapi_test_watchdog'][0]['text']);

    unlink($path);
  }

  public function testTheMailOfAReceiptVoidedAndAlreadyRebuiltIsNotSent() {
    $path = $this->storedPdf();
    // The worker already wrote the watermarked PDF over the original: same
    // fid, status voided.
    $this->seedMailReceipt(['status' => 'voided']);

    $message = $this->format('en');

    $this->assertFalse($message['send']);
    $this->assertTrue($message['myapi_cancelled']);
    $this->assertArrayNotHasKey('attachments', $message['params'], 'the ANULADO PDF is never mailed as a receipt');
    $this->assertSame(WATCHDOG_NOTICE, $GLOBALS['myapi_test_watchdog'][0]['severity']);

    unlink($path);
  }

  public function testTheMailOfAFileWithoutAReceiptRowIsNotSent() {
    $path = $this->storedPdf();
    $GLOBALS['myapi_test_db']['myapi_payment_receipts'] = [];

    $message = $this->format('es');
    $this->assertFalse($message['send']);
    $this->assertTrue($message['myapi_cancelled']);

    unlink($path);
  }

  public function testTheMailIsNotSentWhenTheReceiptsCannotBeRead() {
    $path = $this->storedPdf();
    myapi_test_db_fail_reads('myapi_payment_receipts');

    $message = $this->format('es');

    $this->assertFalse($message['send']);
    $this->assertArrayNotHasKey('myapi_cancelled', $message, 'a read error is a failure: the queue retries it');
    $this->assertArrayNotHasKey('attachments', $message['params']);
    $this->assertCount(1, $GLOBALS['myapi_test_watchdog']);
    $this->assertSame(WATCHDOG_ERROR, $GLOBALS['myapi_test_watchdog'][0]['severity']);

    unlink($path);
  }

  public function testTheMailOfTheReissuedVersionIsSentWithItsOwnFile() {
    $path = $this->storedPdf();
    $GLOBALS['myapi_test_db']['myapi_payment_receipts'] = [
      ['id' => 1, 'payment_nid' => self::PAYMENT, 'version' => 1, 'pdf_fid' => 77, 'status' => 'voided'],
      ['id' => 2, 'payment_nid' => self::PAYMENT, 'version' => 2, 'pdf_fid' => 5531, 'status' => 'generated'],
    ];

    $message = $this->format('es');

    $this->assertTrue($message['send']);
    $this->assertCount(1, $message['params']['attachments']);

    unlink($path);
  }

  public function testWithoutTheFileTheMailIsNotSentAndAnErrorIsLogged() {
    $this->seedMailReceipt();
    $GLOBALS['myapi_test_files'][5531] = (object) ['fid' => 5531, 'uri' => 'private://gone.pdf'];
    $GLOBALS['myapi_test_realpath_map']['private://gone.pdf'] = sys_get_temp_dir() . '/myapi-does-not-exist.pdf';

    $message = $this->format('es');

    $this->assertFalse($message['send']);
    $this->assertArrayNotHasKey('myapi_cancelled', $message, 'a missing file is a failure, still retried');
    $this->assertArrayNotHasKey('attachments', $message['params']);
    $this->assertSame(WATCHDOG_ERROR, $GLOBALS['myapi_test_watchdog'][0]['severity']);
    $this->assertStringContainsString('no longer exists', $GLOBALS['myapi_test_watchdog'][0]['text']);
  }

  /* -------------------------------------------------------------------------
   * The state of the mail on the row (SPEC 150).
   * ---------------------------------------------------------------------- */

  /**
   * The three columns of the row, in the order the back office reads them.
   */
  private function mailState() {
    $row = $this->receipt();

    return [
      isset($row['mail_to']) ? $row['mail_to'] : NULL,
      isset($row['mail_status']) ? $row['mail_status'] : NULL,
      isset($row['mail_time']) ? $row['mail_time'] : NULL,
    ];
  }

  /**
   * Generates the PDF of the seeded receipt and returns its one mail item.
   */
  private function generatedMailItem(array $receipt = []) {
    $this->seedPendingReceipt($receipt);
    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $items = $this->mailItems();
    $this->assertCount(1, $items);

    return $items[0];
  }

  private function snapshotWithEmail($email) {
    return json_encode(['email' => $email] + array_fill_keys(self::SNAPSHOT_KEYS, 'x'));
  }

  public function testAGeneratedPdfLeavesTheRowQueuedWithTheAddress() {
    $this->generatedMailItem();

    $this->assertSame('generated', $this->receipt()['status']);
    $this->assertSame(['billing@example.com', 'queued', REQUEST_TIME], $this->mailState());
  }

  public function testTheRowIsQueuedWithTheAccountAddressWhenTheSnapshotHasNone() {
    $this->generatedMailItem(['billing_snapshot' => $this->snapshotWithEmail('')]);

    $this->assertSame(['ana@example.com', 'queued', REQUEST_TIME], $this->mailState());
  }

  public function testWithoutAnyAddressTheRowIsSkippedAndNothingIsEnqueued() {
    $GLOBALS['myapi_test_users'] = [15 => ['uid' => 15, 'mail' => '', 'status' => 1]];
    $this->seedPendingReceipt(['billing_snapshot' => $this->snapshotWithEmail('')]);

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $this->assertSame([], $this->mailItems());
    $this->assertSame('generated', $this->receipt()['status'], 'the receipt is generated anyway');
    $this->assertSame([NULL, 'skipped', REQUEST_TIME], $this->mailState());
  }

  public function testWithAnInvalidAddressTheRowIsSkippedAndKeepsWhatWasTried() {
    $this->seedPendingReceipt(['billing_snapshot' => $this->snapshotWithEmail('ana@@roto')]);

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $this->assertSame([], $this->mailItems());
    $this->assertSame(['ana@@roto', 'skipped', REQUEST_TIME], $this->mailState());
  }

  public function testAnInvalidAddressLongerThanTheColumnIsCut() {
    $this->seedPendingReceipt(['billing_snapshot' => $this->snapshotWithEmail(str_repeat('a', 300))]);

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $this->assertSame(254, strlen($this->mailState()[0]));
    $this->assertSame('skipped', $this->mailState()[1]);
  }

  /**
   * A voided PDF is never mailed (SPEC 145), so it records no send either.
   */
  public function testAVoidedPdfRecordsNoSend() {
    $this->seedPendingReceipt(['status' => 'voided']);

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $this->assertSame([], $this->mailItems());
    $this->assertSame([NULL, NULL, NULL], $this->mailState());
  }

  public function testAMailThatCannotBeEnqueuedLeavesTheRowFailed() {
    $this->seedPendingReceipt();
    $GLOBALS['myapi_test_queue_create_fails'] = [MYAPI_MAIL_QUEUE];

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $this->assertSame('generated', $this->receipt()['status'], 'the receipt itself is not failed');
    $this->assertSame(['billing@example.com', 'failed', REQUEST_TIME], $this->mailState());
  }

  /**
   * THE QUEUE HAS THE LAST WORD. Both sides validate with the same function
   * today, so they agree; if the queue ever refuses an address this side took
   * for valid, the row must not stay 'queued' with no item behind it.
   */
  public function testARowWrittenQueuedIsCorrectedWhenTheQueueRefusesTheAddress() {
    $this->seedPendingReceipt(['status' => 'generated', 'pdf_fid' => 77]);
    $receipt = myapi_payment_receipt_load(self::RECEIPT);
    // Valid for the receipt, refused by the mail queue.
    $GLOBALS['myapi_test_valid_email_answers'] = [TRUE, FALSE];

    $this->assertFalse(myapi_payment_receipt_issue_enqueue_mail($receipt));

    $this->assertSame([], $GLOBALS['myapi_test_valid_email_answers'], 'both sides asked');
    $this->assertSame([], $this->mailItems());
    $this->assertSame(['billing@example.com', 'skipped', REQUEST_TIME], $this->mailState());
  }

  /**
   * The whole path: the item the receipt enqueued, through the real mail
   * worker, back to the row.
   *
   * @dataProvider mailOutcomes
   */
  public function testTheMailWorkerWritesTheOutcomeOnTheRow($expected, $mail_result, array $message, $attempts) {
    $item = $this->generatedMailItem();
    $GLOBALS['myapi_test_db']['myapi_payment_receipts'][0]['mail_time'] = 1;
    myapi_test_queue_reset();
    myapi_test_mail_reset($mail_result);
    $GLOBALS['myapi_test_mail_message'] = $message;

    myapi_mail_queue_worker(['attempts' => $attempts] + $item);
    myapi_test_mail_reset();

    $this->assertSame(['billing@example.com', $expected, REQUEST_TIME], $this->mailState());
  }

  public static function mailOutcomes() {
    return [
      'accepted by the mail system'  => ['sent', TRUE, [], 0],
      'dropped after the last attempt' => ['failed', FALSE, [], MYAPI_MAIL_QUEUE_MAX_ATTEMPTS - 1],
      'cancelled by the formatter'   => ['cancelled', FALSE, ['send' => FALSE, 'myapi_cancelled' => TRUE], 0],
    ];
  }

  public function testAFailedAttemptThatWillBeRetriedLeavesTheRowQueued() {
    $item = $this->generatedMailItem();
    $GLOBALS['myapi_test_db']['myapi_payment_receipts'][0]['mail_time'] = 1;
    myapi_test_queue_reset();
    myapi_test_mail_reset(FALSE);

    myapi_mail_queue_worker($item);
    myapi_test_mail_reset();

    $this->assertCount(1, $this->mailItems(), 'requeued');
    $this->assertSame(['billing@example.com', 'queued', 1], $this->mailState());
  }

  /**
   * The mail of a receipt voided before it left: 'cancelled' lands on that
   * voided version, whatever its status is by then.
   */
  public function testACancelledMailIsRecordedOnAVoidedRow() {
    $this->seedPendingReceipt(['status' => 'voided', 'pdf_fid' => 77, 'mail_to' => 'billing@example.com', 'mail_status' => 'queued', 'mail_time' => 1]);

    myapi_payment_receipt_mail_result(['to' => 'billing@example.com', 'params' => ['receipt_id' => self::RECEIPT]], 'cancelled');

    $this->assertSame('voided', $this->receipt()['status']);
    $this->assertSame(['billing@example.com', 'cancelled', REQUEST_TIME], $this->mailState());
  }

  /**
   * Two sends close together: the row describes the one that finished last,
   * with ITS address.
   */
  public function testTheResultStoresTheAddressOfTheItemThatFinished() {
    $this->seedPendingReceipt(['status' => 'generated', 'pdf_fid' => 77, 'mail_to' => 'second@example.com', 'mail_status' => 'queued', 'mail_time' => 1]);

    myapi_payment_receipt_mail_result(['to' => 'first@example.com', 'params' => ['receipt_id' => self::RECEIPT]], 'sent');

    $this->assertSame(['first@example.com', 'sent', REQUEST_TIME], $this->mailState());
  }

  /**
   * @dataProvider resultsThatWriteNothing
   */
  public function testAResultThatNamesNoReceiptOrNoKnownOutcomeWritesNothing(array $item, $result) {
    $this->seedPendingReceipt(['status' => 'generated', 'pdf_fid' => 77, 'mail_to' => 'billing@example.com', 'mail_status' => 'queued', 'mail_time' => 1]);

    myapi_payment_receipt_mail_result($item, $result);

    $this->assertSame(['billing@example.com', 'queued', 1], $this->mailState());
    $this->assertSame([], $GLOBALS['myapi_test_watchdog']);
  }

  public static function resultsThatWriteNothing() {
    $item = ['to' => 'x@example.com', 'params' => ['receipt_id' => self::RECEIPT]];

    return [
      'no params'             => [['to' => 'x@example.com'], 'sent'],
      'no receipt id'         => [['to' => 'x@example.com', 'params' => ['receipt_fid' => 77]], 'sent'],
      'a zero receipt id'     => [['to' => 'x@example.com', 'params' => ['receipt_id' => 0]], 'sent'],
      'another receipt'       => [['to' => 'x@example.com', 'params' => ['receipt_id' => 999]], 'sent'],
      'queued is not a result' => [$item, 'queued'],
      'skipped is not a result' => [$item, 'skipped'],
      'an unknown outcome'    => [$item, 'delivered'],
      'an empty outcome'      => [$item, ''],
    ];
  }

  /**
   * THE RECORD NEVER COSTS THE MAIL. Before `drush updb` runs the 7057 the
   * columns do not exist and the write throws: it is logged, not propagated.
   */
  public function testAStatusThatCannotBeStoredIsLoggedAndDoesNotThrow() {
    $this->seedPendingReceipt(['status' => 'generated', 'pdf_fid' => 77]);
    myapi_test_db_fail_writes('myapi_payment_receipts');

    $this->assertFalse(myapi_payment_receipt_issue_mail_status_write(self::RECEIPT, 'billing@example.com', 'queued'));
    myapi_payment_receipt_mail_result(['to' => 'billing@example.com', 'params' => ['receipt_id' => self::RECEIPT]], 'sent');

    $this->assertCount(2, $GLOBALS['myapi_test_watchdog']);
    $this->assertSame(WATCHDOG_ERROR, $GLOBALS['myapi_test_watchdog'][0]['severity']);
    $this->assertStringContainsString('mail status "queued" could not be stored', $GLOBALS['myapi_test_watchdog'][0]['text']);
  }

  public function testTheMailIsStillEnqueuedWhenItsStatusCannotBeStored() {
    $this->seedPendingReceipt(['status' => 'generated', 'pdf_fid' => 77]);
    $receipt = myapi_payment_receipt_load(self::RECEIPT);
    myapi_test_db_fail_writes('myapi_payment_receipts');

    $this->assertTrue(myapi_payment_receipt_issue_enqueue_mail($receipt));

    $this->assertCount(1, $this->mailItems());
  }

  /**
   * The name that travels in the queue is one the mail queue will call: it
   * has the module prefix and hook_cron_queue_info() loads its file.
   */
  public function testTheResultCallbackIsCallableByTheMailQueue() {
    $this->assertSame('myapi_payment_receipt_mail_result', MYAPI_PAYMENT_RECEIPT_MAIL_RESULT_CALLBACK);
    $this->assertTrue(function_exists(MYAPI_PAYMENT_RECEIPT_MAIL_RESULT_CALLBACK));
    $this->assertSame(MYAPI_MAIL_RESULT_SENT, MYAPI_PAYMENT_RECEIPT_MAIL_SENT);
    $this->assertSame(MYAPI_MAIL_RESULT_FAILED, MYAPI_PAYMENT_RECEIPT_MAIL_FAILED);
    $this->assertSame(MYAPI_MAIL_RESULT_CANCELLED, MYAPI_PAYMENT_RECEIPT_MAIL_CANCELLED);
  }

  /* -------------------------------------------------------------------------
   * The notification and the push.
   * ---------------------------------------------------------------------- */

  private function runWorkerForNotification() {
    $this->seedPendingReceipt();
    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);
  }

  public function testTheInboxRowsMatchTheDataModel() {
    $this->runWorkerForNotification();

    $rows = myapi_test_db_writes('myapi_notifications')[0]['rows'];
    $this->assertCount(1, $rows);
    $row = $rows[0];
    $this->assertSame(15, $row['uid']);
    $this->assertSame('payment', $row['source_type']);
    $this->assertSame(self::PAYMENT, $row['source_nid']);
    $this->assertSame('payment_receipt_generated', $row['type']);
    $this->assertSame('Comprobante N.º 000277 generado', $row['title']);
    $this->assertSame('Tu comprobante de pago (Ref. 000123) ya está disponible. Código: 42-277.', $row['body']);
    $this->assertSame('payment', $row['deep_link_target']);
    $this->assertSame(self::PAYMENT, $row['deep_link_id']);
    $this->assertSame(self::CONDOMINIUM, $row['condominium_id']);
    $this->assertSame(self::UNIT, $row['unit_id']);
  }

  public function testTheNoticeGoesToTheStoredPayerOnly() {
    $GLOBALS['myapi_test_users'] = [
      1  => ['uid' => 1, 'mail' => 'admin@example.com', 'status' => 1, 'roles' => [3 => 'administrator']],
      15 => ['uid' => 15, 'mail' => 'ana@example.com', 'status' => 1],
      22 => ['uid' => 22, 'mail' => 'luis@example.com', 'status' => 1],
    ];
    $this->seedPendingReceipt();
    $GLOBALS['myapi_test_nodes'][self::PAYMENT]->uid = 1;
    $GLOBALS['myapi_test_db']['field_data_field_ocupante'] = [
      ['entity_id' => self::UNIT, 'entity_type' => 'node', 'deleted' => 0, 'field_ocupante_target_id' => '22'],
      ['entity_id' => self::UNIT, 'entity_type' => 'node', 'deleted' => 0, 'field_ocupante_target_id' => '15'],
    ];

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $this->assertSame([15], $this->notifiedUids('payment_receipt_generated'), 'not the other occupant');
    $this->assertCount(1, myapi_test_queue_items(MYAPI_MAIL_QUEUE));
  }

  public function testTheNoticeGoesToTheStoredPayerEvenIfTheOccupantsChanged() {
    $this->seedPendingReceipt();
    $this->seedBillingOwner();
    $GLOBALS['myapi_test_db']['myapi_payment_billing_data'] = [];
    $GLOBALS['myapi_test_nodes'][self::PAYMENT]->uid = 2;
    $GLOBALS['myapi_test_nodes'][self::PAYMENT]->field_canal = [LANGUAGE_NONE => [['value' => 'backoffice']]];

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $this->assertSame([15], $this->notifiedUids('payment_receipt_generated'), 'not the current occupant (22)');
  }

  public function testTheNoticeOfARowWithoutPayerGoesToTheResolvedPayer() {
    $this->seedPendingReceipt(['payer_uid' => NULL]);

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $this->assertSame([15], $this->notifiedUids('payment_receipt_generated'));
  }

  public function testWithABackendAuthorThePayerIsTheResident() {
    $this->seedTriggers();
    $this->seedBillingOwner();
    $GLOBALS['myapi_test_db']['myapi_payment_billing_data'] = [];
    $node = $this->paymentNode('Nuevo', 'Pendiente de verificar');
    $node->uid = 2;
    $node->field_canal = [LANGUAGE_NONE => [['value' => 'backoffice']]];

    myapi_payment_apply_verification($node);

    $this->assertSame(22, ((array) $this->receiptRows()[0])['payer_uid']);
    $this->assertSame([22], $this->notifiedUids('payment_approved'));
  }

  public function testThePushCarriesBothLanguagesAndNeverTheSecurityCode() {
    $this->runWorkerForNotification();
    $item = myapi_test_queue_items(MYAPI_ONESIGNAL_QUEUE)[0]['data'];

    $this->configureOneSignal();
    myapi_onesignal_queue_worker($item);
    $payload = $this->sentPayload();

    $this->assertSame([
      'en' => 'Receipt No. 000277 generated',
      'es' => 'Comprobante N.º 000277 generado',
    ], $payload['headings']);
    $this->assertSame([
      'en' => 'Your payment receipt (Ref. 000123) is now available. Code: 42-277.',
      'es' => 'Tu comprobante de pago (Ref. 000123) ya está disponible. Código: 42-277.',
    ], $payload['contents']);
    $this->assertSame('payment', $payload['data']['target']);
    $this->assertSame(self::PAYMENT, $payload['data']['id']);
    $this->assertSame('payment_receipt_generated', $payload['data']['notification_type']);

    foreach ([$payload['headings'], $payload['contents'], $payload['data']] as $part) {
      $this->assertStringNotContainsString('K7M2AAAAAAAAAAAAAAAB', json_encode($part, JSON_UNESCAPED_UNICODE));
    }
    $this->assertStringNotContainsString('K7M2AAAAAAAAAAAAAAAB', serialize(myapi_test_db_writes('myapi_notifications')));
  }

  public function testAFailingNotificationDoesNotFailTheReceipt() {
    $this->seedPendingReceipt();
    myapi_test_db_fail_writes('myapi_notifications');

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $this->assertSame('generated', $this->receipt()['status']);
    $this->assertCount(1, myapi_test_queue_items(MYAPI_MAIL_QUEUE), 'the mail still goes');
    $this->assertSame([], $this->requeued());
    $this->assertStringContainsString('notification could not be created', end($GLOBALS['myapi_test_watchdog'])['text']);
  }

  /* -------------------------------------------------------------------------
   * The triggers: the three "payment approved" paths of SPEC 27.
   * ---------------------------------------------------------------------- */

  /**
   * A 'pagos' node in a given status, optionally with the stored original
   * Drupal hands an update hook.
   */
  private function paymentNode($status, $original_status = NULL) {
    $node = $this->payment([
      'field_valor'       => [LANGUAGE_NONE => [['value' => '125.50']]],
      'field_referencia'  => [LANGUAGE_NONE => [['value' => '000123']]],
      'field_estado_pago' => [LANGUAGE_NONE => [['value' => $status]]],
    ]);
    if ($original_status !== NULL) {
      $node->original = clone $node;
      $node->original->field_estado_pago[LANGUAGE_NONE][0]['value'] = $original_status;
    }

    return $node;
  }

  private function seedTriggers() {
    $this->seedEmission(['status' => 1]);
    $GLOBALS['myapi_test_db']['myapi_notifications'] = [];
  }

  private function approvedNotifications() {
    $types = [];
    foreach (myapi_test_db_writes('myapi_notifications') as $write) {
      foreach ($write['rows'] ?? [] as $row) {
        $types[] = $row['type'];
      }
    }

    return $types;
  }

  public function testApplyVerificationIssuesTheReceipt() {
    $this->seedTriggers();
    $node = $this->paymentNode('Nuevo', 'Pendiente de verificar');

    myapi_payment_apply_verification($node);

    $this->assertSame('Completado', $node->field_estado_pago[LANGUAGE_NONE][0]['value']);
    $this->assertCount(1, $this->receiptRows());
    $this->assertSame('pending', ((array) $this->receiptRows()[0])['status']);
    $this->assertCount(1, myapi_test_queue_items(MYAPI_PAYMENT_RECEIPT_QUEUE));
    $this->assertSame(['payment_approved'], $this->approvedNotifications(), 'the approval notice still goes, once');
  }

  public function testTheVerificationTransitionOfPresaveIssuesTheReceipt() {
    $this->seedTriggers();

    myapi_node_presave($this->paymentNode('Nuevo', 'Pendiente de verificar'));

    $this->assertCount(1, $this->receiptRows());
  }

  /**
   * A backend operator (2), an owner of the unit (7) whose mail is the
   * payment row's email, and an occupant (22) who must not be told.
   */
  private function seedBillingOwner() {
    $GLOBALS['myapi_test_users'] = [
      2  => ['uid' => 2, 'mail' => 'ops@example.com', 'status' => 1, 'roles' => [4 => 'backend']],
      7  => ['uid' => 7, 'mail' => 'ROSA@example.com', 'status' => 1, 'roles' => [], 'language' => 'en'],
      22 => ['uid' => 22, 'mail' => 'luis@example.com', 'status' => 1, 'roles' => []],
    ];
    $GLOBALS['myapi_test_db']['field_data_field_propietario'] = [
      ['entity_id' => self::UNIT, 'entity_type' => 'node', 'deleted' => 0, 'field_propietario_target_id' => '7'],
    ];
    $GLOBALS['myapi_test_db']['field_data_field_ocupante'] = [
      ['entity_id' => self::UNIT, 'entity_type' => 'node', 'deleted' => 0, 'field_ocupante_target_id' => '22'],
    ];
    $GLOBALS['myapi_test_db']['myapi_payment_billing_data'] = [$this->paymentBillingRow()];
  }

  private function notifiedUids($type) {
    $uids = [];
    foreach (myapi_test_db_writes('myapi_notifications') as $write) {
      foreach ($write['rows'] ?? [] as $row) {
        if ($row['type'] === $type) {
          $uids[] = $row['uid'];
        }
      }
    }
    return $uids;
  }

  public function testWithABillingOwnerThePayerAndTheApprovalAreTheOwnersOnly() {
    $this->seedTriggers();
    $this->seedBillingOwner();
    $node = $this->paymentNode('Nuevo', 'Pendiente de verificar');
    $node->uid = 2;

    myapi_payment_apply_verification($node);

    $this->assertSame(7, ((array) $this->receiptRows()[0])['payer_uid']);
    $this->assertSame([7], $this->notifiedUids('payment_approved'));
  }

  public function testWithABillingOwnerTheReceiptGeneratedNoticeAndMailAreTheOwners() {
    $this->seedPendingReceipt(['payer_uid' => 7, 'billing_snapshot' => json_encode(self::PAYMENT_BILLING)]);
    $GLOBALS['myapi_test_nodes'][self::PAYMENT]->uid = 2;
    $this->seedBillingOwner();

    myapi_payment_receipt_queue_worker(['receipt_id' => self::RECEIPT, 'attempts' => 0]);

    $this->assertSame([7], $this->notifiedUids('payment_receipt_generated'));
    $items = $this->mailItems();
    $this->assertCount(1, $items);
    $this->assertSame('rosa@example.com', $items[0]['to'], 'the address the operator typed');
    $this->assertSame('en', $items[0]['params']['lang'], "in the owner's language");
  }

  public function testApplyVerificationThatFailsItsPreconditionsIssuesNothing() {
    $this->seedTriggers();
    $node = $this->paymentNode('Nuevo', 'Pendiente de verificar');
    $node->field_valor[LANGUAGE_NONE][0]['value'] = '0';

    myapi_payment_apply_verification($node);

    $this->assertSame('Nuevo', $node->field_estado_pago[LANGUAGE_NONE][0]['value']);
    $this->assertSame([], $this->receiptRows());
  }

  public function testAPaymentCreatedCompletedIssuesTheReceipt() {
    $this->seedTriggers();

    myapi_node_insert($this->paymentNode('Completado'));

    $this->assertCount(1, $this->receiptRows());
    $this->assertCount(1, myapi_test_queue_items(MYAPI_PAYMENT_RECEIPT_QUEUE));
    $this->assertSame(['payment_approved'], $this->approvedNotifications());
  }

  public function testAPaymentCreatedPendingOrNewIssuesNothingOnInsert() {
    $this->seedTriggers();

    myapi_node_insert($this->paymentNode('Pendiente de verificar'));
    myapi_node_insert($this->paymentNode('Nuevo'));

    $this->assertSame([], $this->receiptRows());
    $this->assertSame([], myapi_test_queue_items(MYAPI_PAYMENT_RECEIPT_QUEUE));
  }

  public function testTheRuleCompletionOnUpdateIssuesTheReceipt() {
    $this->seedTriggers();

    myapi_node_update($this->paymentNode('Completado', 'Nuevo'));

    $this->assertCount(1, $this->receiptRows());
    $this->assertSame(['payment_approved'], $this->approvedNotifications());
  }

  public function testAPaymentThatStaysPendingIssuesNothing() {
    $this->seedTriggers();
    $node = $this->paymentNode('Pendiente de verificar', 'Pendiente de verificar');

    myapi_node_presave($node);
    myapi_node_update($node);

    $this->assertSame([], $this->receiptRows());
    $this->assertSame([], myapi_test_queue_items(MYAPI_PAYMENT_RECEIPT_QUEUE));
  }

  /* -------------------------------------------------------------------------
   * SPEC 144: the billing block is stored before every emission.
   * ---------------------------------------------------------------------- */

  private function withBlock($node) {
    $node->myapi_billing = array_map(function ($value) {
      return " $value ";
    }, self::PAYMENT_BILLING);
    return $node;
  }

  /**
   * The receipt froze the block, and the billing row was written before the
   * receipt row: the order of the hooks, not only their result.
   */
  private function assertTheReceiptCarriesTheBlock() {
    $this->assertCount(1, $this->receiptRows());
    $row = (array) $this->receiptRows()[0];
    $this->assertSame(self::PAYMENT_BILLING, json_decode($row['billing_snapshot'], TRUE));
    $this->assertNull($row['billing_data_id']);

    $tables = array_column(myapi_test_db_writes(), 'table');
    $billing = array_search('myapi_payment_billing_data', $tables, TRUE);
    $receipt = array_search('myapi_payment_receipts', $tables, TRUE);
    $this->assertNotFalse($billing, 'the billing row was written');
    $this->assertLessThan($receipt, $billing, 'before the receipt row');
  }

  public function testTheVerificationInPresaveIssuesWithTheBlock() {
    $this->seedTriggers();

    myapi_node_presave($this->withBlock($this->paymentNode('Nuevo', 'Pendiente de verificar')));

    $this->assertTheReceiptCarriesTheBlock();
  }

  public function testACreationInCompletedIssuesWithTheBlock() {
    $this->seedTriggers();
    $node = $this->withBlock($this->paymentNode('Completado'));
    unset($node->nid);

    // node_save(): presave without nid stores nothing, then the nid, then insert.
    myapi_node_presave($node);
    $this->assertSame([], myapi_test_db_writes('myapi_payment_billing_data'));
    $node->nid = self::PAYMENT;
    myapi_node_insert($node);

    $this->assertTheReceiptCarriesTheBlock();
  }

  public function testTheRuleCompletionIssuesWithTheBlockStoredOnInsert() {
    $this->seedTriggers();
    $node = $this->withBlock($this->paymentNode('Nuevo'));

    myapi_node_insert($node);
    $this->assertSame([], $this->receiptRows(), 'nothing is issued in "Nuevo"');
    $this->assertCount(1, $GLOBALS['myapi_test_db']['myapi_payment_billing_data']);

    // The Rule completes the same object and saves it a second time.
    $node->original = clone $node;
    $node->field_estado_pago[LANGUAGE_NONE][0]['value'] = 'Completado';
    myapi_node_presave($node);
    myapi_node_update($node);

    $this->assertTheReceiptCarriesTheBlock();
    $this->assertCount(1, $GLOBALS['myapi_test_db']['myapi_payment_billing_data']);
  }

  public function testACreationPendingStoresTheBlockForTheLaterVerification() {
    $this->seedTriggers();

    myapi_node_insert($this->withBlock($this->paymentNode('Pendiente de verificar')));
    $this->assertSame([], $this->receiptRows());
    $this->assertCount(1, $GLOBALS['myapi_test_db']['myapi_payment_billing_data']);

    // Verified later, from a save that does not carry the block.
    myapi_node_presave($this->paymentNode('Nuevo', 'Pendiente de verificar'));

    $this->assertCount(1, $this->receiptRows());
    $row = (array) $this->receiptRows()[0];
    $this->assertSame(self::PAYMENT_BILLING, json_decode($row['billing_snapshot'], TRUE));
  }

  /**
   * The window between uploading the code and `drush updb`: the table does not
   * exist. A payment created in "Completado" still notifies and issues its
   * receipt with the payer's data, and nothing reaches node_save().
   */
  public function testWithoutTheBillingTableAPaymentStillCompletesAsBefore() {
    $this->seedTriggers();
    myapi_test_db_fail_reads('myapi_payment_billing_data');
    myapi_test_db_fail_writes('myapi_payment_billing_data');

    myapi_node_insert($this->withBlock($this->paymentNode('Completado')));

    $this->assertSame(['payment_approved'], $this->approvedNotifications());
    $this->assertCount(1, $this->receiptRows());
    $snapshot = json_decode(((array) $this->receiptRows()[0])['billing_snapshot'], TRUE);
    $this->assertSame('Ana', $snapshot['first_name'], "the payer's profile, as before SPEC 144");
  }

  public function testAnEditOfAPaymentWithReceiptKeepsRowAndSnapshot() {
    $this->seedTriggers();
    myapi_node_insert($this->withBlock($this->paymentNode('Completado')));

    $node = $this->paymentNode('Completado', 'Completado');
    $node->myapi_billing = array_replace(self::PAYMENT_BILLING, ['first_name' => 'Otra']);
    myapi_node_presave($node);
    myapi_node_update($node);

    $this->assertSame('Rosa', $GLOBALS['myapi_test_db']['myapi_payment_billing_data'][0]['first_name']);
    $this->assertCount(1, $this->receiptRows());
    $this->assertSame('Rosa', json_decode(((array) $this->receiptRows()[0])['billing_snapshot'], TRUE)['first_name']);
  }

  public function testAPaymentThatIsCancelledIssuesNothing() {
    $this->seedTriggers();
    $node = $this->paymentNode('Anulado', 'Pendiente de verificar');

    myapi_node_presave($node);
    myapi_node_update($node);

    $this->assertSame([], $this->receiptRows());
    $this->assertSame([], myapi_test_queue_items(MYAPI_PAYMENT_RECEIPT_QUEUE));
    $this->assertSame(['payment_cancelled'], $this->approvedNotifications());
  }

  public function testEditingACompletedPaymentWithoutChangingItsStatusIssuesNothing() {
    $this->seedTriggers();
    $node = $this->paymentNode('Completado', 'Completado');

    myapi_node_presave($node);
    myapi_node_update($node);

    $this->assertSame([], $this->receiptRows());
    $this->assertSame([], myapi_test_queue_items(MYAPI_PAYMENT_RECEIPT_QUEUE));
    $this->assertSame([], $this->approvedNotifications());
  }

}
