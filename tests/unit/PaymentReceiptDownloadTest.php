<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/myapi.payment_receipt.inc';
require_once __DIR__ . '/../../includes/myapi.payment_receipt_access.inc';

/**
 * Unit tests for reading and downloading payment receipts (SPEC 143).
 *
 * The first half is the 'receipt' object: which row is current, how each
 * stored state maps onto the two states the app sees, who gets NULL, and which
 * columns must never leak.
 */
class PaymentReceiptDownloadTest extends TestCase {

  const PAYER = 15;
  const OTHER_OCCUPANT = 16;
  const PAYMENT = 5123;

  protected function setUp(): void {
    myapi_test_db_seed();
  }

  protected function tearDown(): void {
    myapi_test_db_seed();
  }

  /**
   * One {myapi_payment_receipts} row with sensible defaults.
   */
  private function receiptRow(array $overrides = []) {
    return $overrides + [
      'id'               => 1,
      'condominium_nid'  => 101,
      'number'           => 8,
      'version'          => 1,
      'payment_nid'      => self::PAYMENT,
      'billing_data_id'  => NULL,
      'payer_uid'        => self::PAYER,
      'billing_snapshot' => '{"first_name":"Ana"}',
      'security_code'    => 'ABCDEFGHJKLMNPQRSTUV',
      'pdf_fid'          => 77,
      'status'           => MYAPI_PAYMENT_RECEIPT_STATUS_GENERATED,
      'created'          => mktime(10, 15, 0, 12, 1, 2026),
    ];
  }

  private function seedReceipts(array ...$rows) {
    myapi_test_db_seed(['myapi_payment_receipts' => $rows]);
  }

  /* -------------------------------------------------------------------------
   * The current receipt.
   * ---------------------------------------------------------------------- */

  public function testCurrentIsFalseForAPaymentWithoutRows() {
    $this->seedReceipts($this->receiptRow(['payment_nid' => 9999]));

    $this->assertFalse(myapi_payment_receipt_current(self::PAYMENT));
  }

  public function testCurrentIsTheRowWithTheHighestVersion() {
    $this->seedReceipts(
      $this->receiptRow(['id' => 1, 'version' => 1, 'status' => MYAPI_PAYMENT_RECEIPT_STATUS_SUPERSEDED]),
      $this->receiptRow(['id' => 3, 'version' => 3]),
      $this->receiptRow(['id' => 2, 'version' => 2, 'status' => MYAPI_PAYMENT_RECEIPT_STATUS_SUPERSEDED])
    );

    $current = myapi_payment_receipt_current(self::PAYMENT);

    $this->assertSame(3, (int) $current->id);
    $this->assertSame(3, (int) $current->version);
  }

  /* -------------------------------------------------------------------------
   * The 'receipt' object.
   * ---------------------------------------------------------------------- */

  public function testAGeneratedReceiptIsAvailableToThePayer() {
    $this->seedReceipts($this->receiptRow());

    $item = myapi_payment_receipt_build_item(self::PAYMENT, self::PAYER);

    $this->assertSame(['number', 'status', 'issued', 'download_url'], array_keys($item));
    $this->assertSame('000008', $item['number']);
    $this->assertMatchesRegularExpression('/^\d{6}$/', $item['number']);
    $this->assertSame('available', $item['status']);
    $this->assertSame('2026-12-01T10:15:00', $item['issued']);
    $this->assertMatchesRegularExpression('#^https?://[^/]+/#', $item['download_url']);
    $this->assertStringEndsWith('/api/v1/payments/' . self::PAYMENT . '/receipt', $item['download_url']);
  }

  /**
   * @dataProvider notYetAvailableProvider
   */
  public function testAReceiptWithoutAPdfIsPendingWithoutUrl(array $overrides) {
    $this->seedReceipts($this->receiptRow($overrides));

    $item = myapi_payment_receipt_build_item(self::PAYMENT, self::PAYER);

    $this->assertSame('pending', $item['status']);
    $this->assertArrayHasKey('download_url', $item);
    $this->assertNull($item['download_url']);
    $this->assertSame('000008', $item['number']);
  }

  public function notYetAvailableProvider() {
    return [
      'pending'                => [['status' => MYAPI_PAYMENT_RECEIPT_STATUS_PENDING, 'pdf_fid' => NULL]],
      'failed'                 => [['status' => MYAPI_PAYMENT_RECEIPT_STATUS_FAILED, 'pdf_fid' => NULL]],
      'generated with no fid'  => [['status' => MYAPI_PAYMENT_RECEIPT_STATUS_GENERATED, 'pdf_fid' => NULL]],
    ];
  }

  public function testTheObjectIsNullWithoutARow() {
    $this->assertNull(myapi_payment_receipt_build_item(self::PAYMENT, self::PAYER));
  }

  public function testTheObjectIsNullForAVoidedReceipt() {
    $this->seedReceipts($this->receiptRow(['status' => MYAPI_PAYMENT_RECEIPT_STATUS_VOIDED]));

    $this->assertNull(myapi_payment_receipt_build_item(self::PAYMENT, self::PAYER));
  }

  public function testASupersededCurrentRowIsTreatedAsVoided() {
    $this->seedReceipts($this->receiptRow(['status' => MYAPI_PAYMENT_RECEIPT_STATUS_SUPERSEDED]));

    $this->assertNull(myapi_payment_receipt_build_item(self::PAYMENT, self::PAYER));
  }

  public function testTheObjectIsNullForSomeoneWhoIsNotThePayer() {
    $this->seedReceipts($this->receiptRow());

    $this->assertNull(myapi_payment_receipt_build_item(self::PAYMENT, self::OTHER_OCCUPANT));
  }

  public function testTheObjectIsNullForEveryoneWhenThePayerIsUnknown() {
    $this->seedReceipts($this->receiptRow(['payer_uid' => NULL]));

    $this->assertNull(myapi_payment_receipt_build_item(self::PAYMENT, self::PAYER));
    $this->assertNull(myapi_payment_receipt_build_item(self::PAYMENT, 0));
  }

  public function testThePayerIsMatchedAgainstTheStringTheDatabaseAnswers() {
    $this->seedReceipts($this->receiptRow(['payer_uid' => (string) self::PAYER]));

    $this->assertSame('available', myapi_payment_receipt_build_item(self::PAYMENT, self::PAYER)['status']);
  }

  public function testWithSeveralVersionsTheObjectDescribesTheHighest() {
    $this->seedReceipts(
      $this->receiptRow(['id' => 1, 'version' => 1, 'status' => MYAPI_PAYMENT_RECEIPT_STATUS_SUPERSEDED, 'created' => mktime(9, 0, 0, 11, 1, 2026)]),
      $this->receiptRow(['id' => 2, 'version' => 2, 'status' => MYAPI_PAYMENT_RECEIPT_STATUS_PENDING, 'pdf_fid' => NULL])
    );

    $item = myapi_payment_receipt_build_item(self::PAYMENT, self::PAYER);

    $this->assertSame('pending', $item['status']);
    $this->assertSame('2026-12-01T10:15:00', $item['issued']);
  }

  public function testTheObjectNeverExposesInternalColumns() {
    $this->seedReceipts($this->receiptRow());

    $item = myapi_payment_receipt_build_item(self::PAYMENT, self::PAYER);

    foreach (['version', 'security_code', 'billing_snapshot', 'payer_uid', 'pdf_fid', 'id', 'condominium_nid'] as $key) {
      $this->assertArrayNotHasKey($key, $item);
    }
    $this->assertStringNotContainsString('ABCDEFGHJKLMNPQRSTUV', json_encode($item));
  }

}
