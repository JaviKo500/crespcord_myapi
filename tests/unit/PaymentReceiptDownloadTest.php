<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/myapi.payment_receipt.inc';
require_once __DIR__ . '/../../includes/myapi.payment_receipt_access.inc';
require_once __DIR__ . '/../../resources/payment_receipt.resource.inc';
require_once __DIR__ . '/../../includes/myapi.building_admin.inc';
require_once __DIR__ . '/../../includes/myapi.claims_files.inc';
require_once __DIR__ . '/../../includes/myapi.file_download.inc';
require_once __DIR__ . '/../../myapi.module';

/**
 * Unit tests for reading and downloading payment receipts (SPEC 143).
 *
 * The first half is the 'receipt' object: which row is current, how each
 * stored state maps onto the two states the app sees, who gets NULL, and which
 * columns must never leak.
 *
 * The second half is GET /api/v1/payments/%/receipt: its errors, in the order
 * of the spec's table, and the translation of its two new keys.
 */
class PaymentReceiptDownloadTest extends TestCase {

  const PAYER = 15;
  const OTHER_OCCUPANT = 16;
  const STRANGER = 17;
  const PAYMENT = 5123;
  const UNIT = 45;

  const PAYER_TOKEN = 'payer-access-token';
  const OCCUPANT_TOKEN = 'occupant-access-token';
  const STRANGER_TOKEN = 'stranger-access-token';

  protected function setUp(): void {
    myapi_test_db_seed();
    myapi_test_node_seed();
    myapi_test_file_seed();
    $GLOBALS['myapi_test_file_transfers'] = [];
    $GLOBALS['myapi_test_users'] = [];
    $GLOBALS['myapi_test_watchdog'] = [];
    $GLOBALS['myapi_test_flood_calls'] = [];
    unset($GLOBALS['myapi_test_flood_counting'], $GLOBALS['myapi_test_flood_allowed']);
    $_GET = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    unset($_SERVER['HTTP_AUTHORIZATION']);
  }

  protected function tearDown(): void {
    myapi_test_db_seed();
    myapi_test_node_seed();
    myapi_test_file_seed();
    $GLOBALS['myapi_test_users'] = [];
    $GLOBALS['myapi_test_flood_calls'] = [];
    unset($GLOBALS['myapi_test_flood_counting']);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    unset($_SERVER['HTTP_AUTHORIZATION']);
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

  public function testAVoidedReceiptWithPdfIsVoidedWithUrlForThePayer() {
    $this->seedReceipts($this->receiptRow(['status' => MYAPI_PAYMENT_RECEIPT_STATUS_VOIDED]));

    $item = myapi_payment_receipt_build_item(self::PAYMENT, self::PAYER);

    $this->assertSame(['number', 'status', 'issued', 'download_url'], array_keys($item));
    $this->assertSame('voided', $item['status']);
    $this->assertSame('000008', $item['number']);
    $this->assertStringEndsWith('/api/v1/payments/' . self::PAYMENT . '/receipt', $item['download_url']);
  }

  public function testAVoidedReceiptWithoutPdfIsVoidedWithoutUrl() {
    $this->seedReceipts($this->receiptRow(['status' => MYAPI_PAYMENT_RECEIPT_STATUS_VOIDED, 'pdf_fid' => NULL]));

    $item = myapi_payment_receipt_build_item(self::PAYMENT, self::PAYER);

    $this->assertSame('voided', $item['status']);
    $this->assertArrayHasKey('download_url', $item);
    $this->assertNull($item['download_url']);
  }

  public function testAVoidedReceiptIsNullForSomeoneWhoIsNotThePayer() {
    $this->seedReceipts($this->receiptRow(['status' => MYAPI_PAYMENT_RECEIPT_STATUS_VOIDED]));

    $this->assertNull(myapi_payment_receipt_build_item(self::PAYMENT, self::OTHER_OCCUPANT));
  }

  public function testAReissuedReceiptHidesTheVoidedVersionBelowIt() {
    $this->seedReceipts(
      $this->receiptRow(['id' => 1, 'version' => 1, 'pdf_fid' => 77, 'status' => MYAPI_PAYMENT_RECEIPT_STATUS_VOIDED]),
      $this->receiptRow(['id' => 2, 'version' => 2, 'pdf_fid' => 78])
    );

    $this->assertSame('available', myapi_payment_receipt_build_item(self::PAYMENT, self::PAYER)['status']);
  }

  public function testASupersededCurrentRowIsNull() {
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

  /* -------------------------------------------------------------------------
   * GET /api/v1/payments/%/receipt — the errors.
   * ---------------------------------------------------------------------- */

  /**
   * A token row for a user.
   */
  private function tokenRow($id, $uid, $token) {
    return [
      'id'                => (string) $id,
      'uid'               => (string) $uid,
      'access_token_hash' => myapi_token_hash($token),
      'revoked'           => '0',
      'access_expires_at' => REQUEST_TIME + 1800,
    ];
  }

  /**
   * A 'pagos' node of unit 45, as node_load() answers it.
   */
  private function paymentNode(array $overrides = []) {
    $overrides += ['nid' => self::PAYMENT, 'type' => 'pagos', 'status' => 'Completado', 'unit' => self::UNIT];

    $node = (object) ['nid' => $overrides['nid'], 'type' => $overrides['type'], 'status' => 1, 'title' => 'Pago'];
    if ($overrides['unit'] !== NULL) {
      $node->field_vivienda[LANGUAGE_NONE][0]['target_id'] = $overrides['unit'];
    }
    if ($overrides['status'] !== NULL) {
      $node->field_estado_pago[LANGUAGE_NONE][0]['value'] = $overrides['status'];
    }

    return $node;
  }

  /**
   * The payer owns unit 45, the other occupant lives in it, the stranger has
   * nothing to do with it. All three hold a valid token.
   *
   * @param array $receipts
   *   The {myapi_payment_receipts} rows.
   * @param array $nodes
   *   The nodes node_load() answers, keyed by nid. Payment 5123 by default.
   */
  private function seedDownload(array $receipts = [], array $nodes = NULL) {
    myapi_test_db_seed([
      'my_api_tokens' => [
        $this->tokenRow(1, self::PAYER, self::PAYER_TOKEN),
        $this->tokenRow(2, self::OTHER_OCCUPANT, self::OCCUPANT_TOKEN),
        $this->tokenRow(3, self::STRANGER, self::STRANGER_TOKEN),
      ],
      'field_data_field_propietario' => [
        ['entity_id' => (string) self::UNIT, 'field_propietario_target_id' => (string) self::PAYER, 'deleted' => '0', 'entity_type' => 'node'],
      ],
      'field_data_field_ocupante' => [
        ['entity_id' => (string) self::UNIT, 'field_ocupante_target_id' => (string) self::OTHER_OCCUPANT, 'deleted' => '0', 'entity_type' => 'node'],
      ],
      'myapi_payment_receipts' => $receipts,
    ]);
    foreach ([self::PAYER, self::OTHER_OCCUPANT, self::STRANGER] as $uid) {
      $GLOBALS['myapi_test_users'][$uid] = ['uid' => $uid, 'name' => 'user' . $uid, 'status' => 1, 'mail' => $uid . '@example.com', 'roles' => []];
    }
    myapi_test_node_seed($nodes !== NULL ? $nodes : [self::PAYMENT => $this->paymentNode()]);
  }

  private function download($payment_id = self::PAYMENT, $token = self::PAYER_TOKEN, $method = 'GET') {
    $_SERVER['REQUEST_METHOD'] = $method;
    if ($token === NULL) {
      unset($_SERVER['HTTP_AUTHORIZATION']);
    }
    else {
      $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
    }

    return myapi_test_capture(function () use ($payment_id) {
      myapi_payment_receipt_dispatch($payment_id);
    });
  }

  private function assertError(array $result, $status, $code, $label = '') {
    $this->assertTrue($result['exited'], $label);
    $this->assertSame($status, $result['status'], $label);
    $this->assertFalse($result['json']['success'], $label);
    $this->assertSame($code, $result['json']['error_code'], $label);
  }

  public function testEveryMethodButGetIs405() {
    $this->seedDownload([$this->receiptRow()]);

    foreach (['POST', 'PUT', 'DELETE'] as $method) {
      $this->assertError($this->download(self::PAYMENT, self::PAYER_TOKEN, $method), 405, 'method_not_allowed', $method);
    }
  }

  public function testGetWithoutATokenIs401() {
    $this->seedDownload([$this->receiptRow()]);

    $this->assertError($this->download(self::PAYMENT, NULL), 401, 'missing_authorization');
    $this->assertError($this->download(self::PAYMENT, 'not-a-token'), 401, 'invalid_token');
  }

  public function testEveryUnresolvablePaymentIsTheSame404() {
    $this->seedDownload([$this->receiptRow()], [
      self::PAYMENT => $this->paymentNode(),
      600           => $this->paymentNode(['nid' => 600, 'type' => 'recibo']),
      601           => $this->paymentNode(['nid' => 601, 'status' => 'Nuevo']),
    ]);

    $cases = [
      'non numeric'     => 'abc',
      'missing'         => 4242,
      'another bundle'  => 600,
      'excluded state'  => 601,
    ];
    foreach ($cases as $label => $id) {
      $this->assertError($this->download($id), 404, 'payment_not_found', $label);
    }
  }

  public function testAUserWithNoRelationToTheUnitIs403() {
    $this->seedDownload([$this->receiptRow()]);

    $this->assertError($this->download(self::PAYMENT, self::STRANGER_TOKEN), 403, 'unit_access_denied');
  }

  public function testAPaymentWithoutAReceiptIs404() {
    $this->seedDownload([]);

    $this->assertError($this->download(), 404, 'receipt_not_found');
  }

  public function testAVoidedReceiptWithoutItsPdfYetIs409AndNotLogged() {
    $this->seedDownload([$this->receiptRow(['status' => MYAPI_PAYMENT_RECEIPT_STATUS_VOIDED, 'pdf_fid' => NULL])]);
    // The original PDF is still on disk: it must not be served.
    $this->seedPdf();
    $GLOBALS['myapi_test_file_transfers'] = [];
    $GLOBALS['myapi_test_watchdog'] = [];

    $this->assertError($this->download(), 409, 'receipt_not_ready');

    $this->assertSame([], myapi_test_file_transfers());
    $this->assertSame([], $GLOBALS['myapi_test_watchdog'], 'waiting for the queue is not an error');
  }

  public function testAVoidedReceiptIs404ForAnOccupantWhoIsNotThePayer() {
    $this->seedDownload([$this->receiptRow(['status' => MYAPI_PAYMENT_RECEIPT_STATUS_VOIDED])]);
    $this->seedPdf();
    $GLOBALS['myapi_test_file_transfers'] = [];

    $this->assertError($this->download(self::PAYMENT, self::OCCUPANT_TOKEN), 404, 'receipt_not_found');
    $this->assertSame([], myapi_test_file_transfers());
  }

  public function testAnOccupantWhoIsNotThePayerIs404() {
    $this->seedDownload([$this->receiptRow()]);

    $this->assertError($this->download(self::PAYMENT, self::OCCUPANT_TOKEN), 404, 'receipt_not_found');
  }

  /**
   * The occupant who is not the payer gets exactly the bytes of "no receipt":
   * the answer never reveals a receipt in somebody else's name.
   */
  public function testTheNotThePayer404IsIndistinguishableFromNoReceipt() {
    $this->seedDownload([$this->receiptRow()]);
    $not_payer = $this->download(self::PAYMENT, self::OCCUPANT_TOKEN)['output'];

    $this->seedDownload([]);
    $no_receipt = $this->download(self::PAYMENT, self::OCCUPANT_TOKEN)['output'];

    $this->assertSame($no_receipt, $not_payer);
  }

  /**
   * @dataProvider notReadyProvider
   */
  public function testAReceiptWithoutAPdfYetIs409($status) {
    $this->seedDownload([$this->receiptRow(['status' => $status, 'pdf_fid' => NULL])]);

    $this->assertError($this->download(), 409, 'receipt_not_ready', $status);
  }

  public function notReadyProvider() {
    return [
      'pending' => [MYAPI_PAYMENT_RECEIPT_STATUS_PENDING],
      'failed'  => [MYAPI_PAYMENT_RECEIPT_STATUS_FAILED],
    ];
  }

  /* -------------------------------------------------------------------------
   * GET /api/v1/payments/%/receipt — the PDF.
   * ---------------------------------------------------------------------- */

  /**
   * The managed file of a receipt. __FILE__ stands in for the PDF on disk.
   */
  private function seedPdf($fid = 77, $filename = 'receipt-000008-v1.pdf', $uri = __FILE__) {
    myapi_test_file_seed([$fid => [
      'fid'      => $fid,
      'uri'      => $uri,
      'filename' => $filename,
      'filemime' => 'application/pdf',
      'filesize' => '48213',
    ]]);
  }

  public function testThePayerDownloadsTheGeneratedPdfWithItsHeaders() {
    $this->seedDownload([$this->receiptRow()]);
    $this->seedPdf();
    $GLOBALS['myapi_test_file_transfers'] = [];

    $result = $this->download();

    $this->assertTrue($result['exited']);
    $this->assertNull($result['json'], 'the PDF never travels in the envelope');
    $transfers = myapi_test_file_transfers();
    $this->assertCount(1, $transfers);
    $this->assertSame(__FILE__, $transfers[0]['uri']);
    $this->assertSame([
      'Content-Type'           => 'application/pdf',
      'Content-Length'         => '48213',
      'Content-Disposition'    => 'inline; filename="receipt-000008-v1.pdf"',
      'X-Content-Type-Options' => 'nosniff',
      'Cache-Control'          => 'private, no-store',
    ], $transfers[0]['headers']);
  }

  public function testThePayerDownloadsTheVoidedPdf() {
    $this->seedDownload([$this->receiptRow(['status' => MYAPI_PAYMENT_RECEIPT_STATUS_VOIDED])]);
    $this->seedPdf();
    $GLOBALS['myapi_test_file_transfers'] = [];

    $result = $this->download();

    $this->assertTrue($result['exited']);
    $this->assertNull($result['json'], 'the PDF never travels in the envelope');
    $transfers = myapi_test_file_transfers();
    $this->assertCount(1, $transfers);
    $this->assertSame(__FILE__, $transfers[0]['uri']);
    $this->assertSame('application/pdf', $transfers[0]['headers']['Content-Type']);
    $this->assertSame('inline; filename="receipt-000008-v1.pdf"', $transfers[0]['headers']['Content-Disposition']);
    $this->assertSame('private, no-store', $transfers[0]['headers']['Cache-Control']);
  }

  public function testAVoidedReceiptWhoseFileIsGoneIs409AndLogged() {
    $this->seedDownload([$this->receiptRow(['status' => MYAPI_PAYMENT_RECEIPT_STATUS_VOIDED])]);
    myapi_test_file_seed();
    $GLOBALS['myapi_test_watchdog'] = [];

    $this->assertError($this->download(), 409, 'receipt_not_ready');

    $this->assertCount(1, $GLOBALS['myapi_test_watchdog']);
    $this->assertStringContainsString('is voided but', $GLOBALS['myapi_test_watchdog'][0]['text']);
  }

  public function testWithTwoVersionsTheDownloadServesTheHighest() {
    $this->seedDownload([
      $this->receiptRow(['id' => 1, 'version' => 1, 'pdf_fid' => 77, 'status' => MYAPI_PAYMENT_RECEIPT_STATUS_SUPERSEDED]),
      $this->receiptRow(['id' => 2, 'version' => 2, 'pdf_fid' => 78]),
    ]);
    myapi_test_file_seed([
      77 => ['fid' => 77, 'uri' => '/tmp/version-one-' . __LINE__, 'filename' => 'receipt-000008-v1.pdf', 'filemime' => 'application/pdf', 'filesize' => '1'],
      78 => ['fid' => 78, 'uri' => __FILE__, 'filename' => 'receipt-000008-v2.pdf', 'filemime' => 'application/pdf', 'filesize' => '2'],
    ]);
    $GLOBALS['myapi_test_file_transfers'] = [];

    $this->download();

    $transfers = myapi_test_file_transfers();
    $this->assertCount(1, $transfers);
    $this->assertSame(__FILE__, $transfers[0]['uri']);
    $this->assertSame('inline; filename="receipt-000008-v2.pdf"', $transfers[0]['headers']['Content-Disposition']);
  }

  /**
   * @dataProvider unreadablePdfProvider
   */
  public function testAGeneratedReceiptWithoutAReadablePdfIs409AndLogged($pdf_fid, $seed_file, $uri, $problem) {
    $this->seedDownload([$this->receiptRow(['pdf_fid' => $pdf_fid])]);
    myapi_test_file_seed($seed_file ? [77 => ['fid' => 77, 'uri' => $uri, 'filename' => 'receipt-000008-v1.pdf', 'filemime' => 'application/pdf', 'filesize' => '1']] : []);
    $GLOBALS['myapi_test_file_transfers'] = [];
    $GLOBALS['myapi_test_watchdog'] = [];

    $this->assertError($this->download(), 409, 'receipt_not_ready');

    $this->assertSame([], myapi_test_file_transfers(), 'nothing is streamed');
    $this->assertCount(1, $GLOBALS['myapi_test_watchdog']);
    $entry = $GLOBALS['myapi_test_watchdog'][0];
    $this->assertSame('myapi', $entry['type']);
    $this->assertSame(WATCHDOG_ERROR, $entry['severity']);
    $this->assertStringContainsString('payment ' . self::PAYMENT, $entry['text']);
    $this->assertStringContainsString($problem, $entry['text']);
  }

  public function unreadablePdfProvider() {
    return [
      'null pdf_fid'           => [NULL, FALSE, NULL, 'has no pdf_fid'],
      'no file_managed row'    => [77, FALSE, NULL, 'missing file_managed row'],
      'file not on disk'       => [77, TRUE, '/tmp/a-receipt-that-does-not-exist', 'not on disk'],
    ];
  }

  public function testTheTwoNewKeysAreTranslated() {
    $this->assertSame('Este pago no tiene un comprobante disponible.', myapi_t('receipt_not_found', [], 'es'));
    $this->assertSame('This payment has no receipt available.', myapi_t('receipt_not_found', [], 'en'));
    $this->assertSame('El comprobante del pago aún no está listo. Inténtalo de nuevo en unos minutos.', myapi_t('receipt_not_ready', [], 'es'));
    $this->assertSame('The payment receipt is not ready yet. Try again in a few minutes.', myapi_t('receipt_not_ready', [], 'en'));
  }

  /* -------------------------------------------------------------------------
   * system/files/payment_receipts/... — the back office.
   * ---------------------------------------------------------------------- */

  const RECEIPT_URI = 'private://payment_receipts/101/2026/12/receipt-000008-v1.pdf';

  /**
   * An account as the hook receives it: rid => name roles, and the building
   * admin's condominiums on the loaded field when given.
   */
  private function account($uid, array $roles = [], ?array $condominiums = NULL) {
    $account = (object) ['uid' => $uid, 'roles' => $roles];

    if ($condominiums !== NULL) {
      $account->{MYAPI_BUILDING_ADMIN_CONDO_FIELD}[LANGUAGE_NONE] = array_map(function ($nid) {
        return ['target_id' => $nid];
      }, $condominiums);
    }

    return $account;
  }

  /**
   * One receipt of condominium 101 whose PDF is fid 77 at RECEIPT_URI.
   */
  private function seedBackoffice(array $receipts = NULL) {
    myapi_test_db_seed([
      'file_managed' => [['fid' => '77', 'uri' => self::RECEIPT_URI]],
      'myapi_payment_receipts' => $receipts !== NULL ? $receipts : [$this->receiptRow()],
    ]);
    myapi_test_file_seed([77 => [
      'fid'      => 77,
      'uri'      => self::RECEIPT_URI,
      'filename' => 'receipt-000008-v1.pdf',
      'filemime' => 'application/pdf',
      'filesize' => '48213',
    ]]);
    myapi_test_static_reset();
  }

  private function hook($account, $uri = self::RECEIPT_URI) {
    return myapi_payment_receipt_file_download_headers($uri, $account);
  }

  public function testAForeignUriIsNotOursAndCostsNoQuery() {
    $this->seedBackoffice();
    $GLOBALS['myapi_test_db_queries'] = [];

    foreach (['private://claims/2026-08/fuga.jpg', 'private://comprobantes_pago/x.pdf', 'private://payment_receiptsX/a.pdf', 'public://payment_receipts/a.pdf', NULL] as $uri) {
      $this->assertNull($this->hook($this->account(1), $uri), (string) $uri);
    }
    $this->assertSame([], $GLOBALS['myapi_test_db_queries']);
  }

  public function testAFileOfTheDirectoryWithoutARowIsDeniedToEveryoneEvenUidOne() {
    $this->seedBackoffice([]);
    $this->assertSame(-1, $this->hook($this->account(1)), 'file_managed row, no receipt row');

    myapi_test_db_seed(['myapi_payment_receipts' => [$this->receiptRow()]]);
    $this->assertSame(-1, $this->hook($this->account(1), 'private://payment_receipts/101/orphan.pdf'), 'no file_managed row');
  }

  public function testTheSuperuserAdministratorAndBackendGetTheHeaders() {
    $expected = [
      'Content-Type'           => 'application/pdf',
      'Content-Length'         => '48213',
      'Content-Disposition'    => 'inline; filename="receipt-000008-v1.pdf"',
      'X-Content-Type-Options' => 'nosniff',
    ];
    $accounts = [
      'uid 1'         => $this->account(1),
      'administrator' => $this->account(20, [3 => 'administrator']),
      'backend'       => $this->account(21, [4 => 'backend']),
    ];

    foreach ($accounts as $label => $account) {
      $this->seedBackoffice();
      $this->assertSame($expected, $this->hook($account), $label);
    }
  }

  public function testABuildingAdminGetsTheReceiptsOfTheirCondominiumOnly() {
    $this->seedBackoffice();
    $own = $this->account(30, [5 => 'administrador edificio'], [101, 102]);
    $this->assertIsArray($this->hook($own));

    $this->seedBackoffice();
    $other = $this->account(31, [5 => 'administrador edificio'], [102]);
    $this->assertSame(-1, $this->hook($other));

    $this->seedBackoffice();
    $none = $this->account(32, [5 => 'administrador edificio'], []);
    $this->assertSame(-1, $this->hook($none));
  }

  public function testThePayerAndTheAnonymousUserAreDenied() {
    $this->seedBackoffice();
    $this->assertSame(-1, $this->hook($this->account(self::PAYER, [2 => 'authenticated user'])), 'payer');

    $this->seedBackoffice();
    $this->assertSame(-1, $this->hook($this->account(0, [1 => 'anonymous user'])), 'anonymous');
  }

  public function testTheBackOfficeReadsAnyVersionAndStatus() {
    $this->seedBackoffice([
      $this->receiptRow(['id' => 1, 'version' => 1, 'pdf_fid' => 77, 'status' => MYAPI_PAYMENT_RECEIPT_STATUS_SUPERSEDED]),
      $this->receiptRow(['id' => 2, 'version' => 2, 'pdf_fid' => 78]),
    ]);
    $this->assertIsArray($this->hook($this->account(20, [3 => 'administrator'])), 'superseded');

    $this->seedBackoffice([$this->receiptRow(['status' => MYAPI_PAYMENT_RECEIPT_STATUS_VOIDED])]);
    $this->assertIsArray($this->hook($this->account(20, [3 => 'administrator'])), 'voided');
  }

  /**
   * Between the voiding and the worker the row has no pdf_fid: the original
   * file is still on disk, and nobody reads it (SPEC 145).
   */
  public function testTheBackOfficeCannotReadTheOriginalOfAVoidedReceiptWithoutItsPdf() {
    $this->seedBackoffice([$this->receiptRow(['status' => MYAPI_PAYMENT_RECEIPT_STATUS_VOIDED, 'pdf_fid' => NULL])]);

    $this->assertSame(-1, $this->hook($this->account(1)), 'uid 1');
    $this->assertSame(-1, $this->hook($this->account(20, [3 => 'administrator'])), 'administrator');
  }

  public function testARowWhoseFileNoLongerLoadsIsDenied() {
    $this->seedBackoffice();
    myapi_test_file_seed();

    $this->assertSame(-1, $this->hook($this->account(1)));
  }

  /**
   * 'backend' wins over the scoped role held at the same time: the account
   * sees the receipts of every condominium, not only its assigned ones.
   */
  public function testBackendPlusBuildingAdminIsNotScoped() {
    $this->seedBackoffice();
    $account = $this->account(33, [4 => 'backend', 5 => 'administrador edificio'], [999]);

    $this->assertIsArray($this->hook($account));
  }

  /**
   * myapi_file_download() as a whole decides a receipt file: headers for the
   * back office, -1 for the payer.
   */
  public function testTheModuleHookDecidesAReceiptFile() {
    $this->seedBackoffice();
    $previous = isset($GLOBALS['user']) ? $GLOBALS['user'] : NULL;

    try {
      $GLOBALS['user'] = $this->account(20, [3 => 'administrator']);
      $this->assertIsArray(myapi_file_download(self::RECEIPT_URI));

      $this->seedBackoffice();
      $GLOBALS['user'] = $this->account(self::PAYER, [2 => 'authenticated user']);
      $this->assertSame(-1, myapi_file_download(self::RECEIPT_URI));
    }
    finally {
      $GLOBALS['user'] = $previous;
    }
  }

  /**
   * THE ORDER OF THE CHAIN. fid 77 is, impossibly but usefully, also an image
   * of claim 140, of condominium 30. A building admin of condominium 101 is
   * denied the claim file (-1) and WOULD be granted the receipt. The -1 of
   * the first owner must stand, and the receipts owner must not even be
   * asked: no query reaches {myapi_payment_receipts}.
   */
  public function testADenialOfAnEarlierOwnerNeverReachesTheReceiptsOwner() {
    $this->seedBackoffice();
    $GLOBALS['myapi_test_db']['field_data_field_images'] = [[
      'entity_id' => 140, 'entity_type' => 'node', 'deleted' => 0, 'field_images_fid' => 77,
      'nid' => 140, 'type' => 'reclamo', 'claim_nid' => NULL,
    ]];
    myapi_test_node_seed([140 => [
      'nid' => 140, 'type' => 'reclamo',
      'field_condominium' => [LANGUAGE_NONE => [['target_id' => 30]]],
    ]]);
    $building_admin = $this->account(34, [5 => 'administrador edificio'], [101]);
    $this->assertIsArray($this->hook($building_admin), 'precondition: the receipts owner alone would grant it');

    $this->seedBackoffice();
    $GLOBALS['myapi_test_db']['field_data_field_images'] = [[
      'entity_id' => 140, 'entity_type' => 'node', 'deleted' => 0, 'field_images_fid' => 77,
      'nid' => 140, 'type' => 'reclamo', 'claim_nid' => NULL,
    ]];
    $previous = isset($GLOBALS['user']) ? $GLOBALS['user'] : NULL;

    try {
      $GLOBALS['user'] = $building_admin;
      $this->assertSame(-1, myapi_file_download(self::RECEIPT_URI));
    }
    finally {
      $GLOBALS['user'] = $previous;
    }
    $this->assertSame([], myapi_test_db_queries('myapi_payment_receipts'), 'the receipts owner was not asked');
  }

  /* -------------------------------------------------------------------------
   * Gaps of the download, and the watchdog throttle.
   * ---------------------------------------------------------------------- */

  public function testASupersededCurrentRowIs404OnTheDownload() {
    $this->seedDownload([$this->receiptRow(['status' => MYAPI_PAYMENT_RECEIPT_STATUS_SUPERSEDED])]);
    $this->seedPdf();

    $this->assertError($this->download(), 404, 'receipt_not_found');
    $this->assertSame([], myapi_test_file_transfers());
  }

  public function testAReceiptWithoutPayerIs404OnTheDownload() {
    $this->seedDownload([$this->receiptRow(['payer_uid' => NULL])]);
    $this->seedPdf();

    $this->assertError($this->download(), 404, 'receipt_not_found');
    $this->assertSame([], myapi_test_file_transfers());
  }

  /**
   * Retrying a broken receipt answers 409 every time but logs it once per
   * receipt per window; another broken receipt still gets its own entry.
   */
  public function testAnUnreadablePdfIsLoggedOncePerReceiptPerWindow() {
    $GLOBALS['myapi_test_flood_counting'] = TRUE;
    $this->seedDownload([
      $this->receiptRow(['id' => 1, 'pdf_fid' => NULL]),
      $this->receiptRow(['id' => 2, 'payment_nid' => 5124, 'pdf_fid' => NULL]),
    ], [
      self::PAYMENT => $this->paymentNode(),
      5124          => $this->paymentNode(['nid' => 5124]),
    ]);

    $this->assertError($this->download(), 409, 'receipt_not_ready', 'first');
    $this->assertError($this->download(), 409, 'receipt_not_ready', 'retry');
    $this->assertError($this->download(), 409, 'receipt_not_ready', 'retry again');
    $this->assertCount(1, $GLOBALS['myapi_test_watchdog'], 'one entry for receipt 1');

    $this->assertError($this->download(5124), 409, 'receipt_not_ready', 'another receipt');
    $this->assertCount(2, $GLOBALS['myapi_test_watchdog'], 'receipt 2 gets its own entry');

    $registered = array_values(array_filter($GLOBALS['myapi_test_flood_calls'], function ($call) {
      return $call['call'] === 'register';
    }));
    $this->assertSame(['myapi_receipt_unreadable'], array_values(array_unique(array_column($registered, 'event'))));
    $this->assertSame(['1', '2'], array_column($registered, 'identifier'));
    $this->assertSame([3600, 3600], array_column($registered, 'window'));
  }

}
