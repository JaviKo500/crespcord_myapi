<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/myapi.i18n.inc';
require_once __DIR__ . '/../../includes/myapi.payment_receipt.inc';
require_once __DIR__ . '/../../includes/myapi.payment_receipt_pdf.inc';
require_once __DIR__ . '/../../includes/myapi.payment_receipt_verify.inc';

/**
 * Unit tests for the public verification of a payment receipt (SPEC 147).
 *
 * The lookup is the part with a contract worth pinning: which stored states
 * are shown, which are hidden behind the same NULL as a code that does not
 * exist, that a malformed code never reaches the database, and that the result
 * carries six keys and nothing from the payer.
 */
class PaymentReceiptVerifyTest extends TestCase {

  const CODE = 'K7M2P9QRST4VWXYZ23AB';
  const PAYMENT = 5123;
  const CONDOMINIUM = 101;

  protected function setUp(): void {
    myapi_test_db_seed();
    $this->seedNodes();
  }

  protected function tearDown(): void {
    myapi_test_db_seed();
    myapi_test_node_seed();
  }

  /**
   * The payment and the condominium of the default row.
   *
   * @param array $without
   *   Node ids to leave out, to simulate a deleted node.
   */
  private function seedNodes(array $without = []) {
    $nodes = [
      self::PAYMENT => [
        'nid'         => self::PAYMENT,
        'type'        => 'pagos',
        'title'       => 'Pago 5123',
        'field_valor' => [LANGUAGE_NONE => [['value' => '125.5']]],
      ],
      self::CONDOMINIUM => [
        'nid'   => self::CONDOMINIUM,
        'type'  => 'condominio',
        'title' => 'Conjunto Los Álamos',
      ],
    ];

    myapi_test_node_seed(array_diff_key($nodes, array_flip($without)));
  }

  /**
   * One {myapi_payment_receipts} row with sensible defaults.
   */
  private function receiptRow(array $overrides = []) {
    return $overrides + [
      'id'               => 1,
      'condominium_nid'  => self::CONDOMINIUM,
      'number'           => 277,
      'version'          => 2,
      'payment_nid'      => self::PAYMENT,
      'billing_data_id'  => NULL,
      'payer_uid'        => 15,
      'billing_snapshot' => '{"first_name":"Ana","last_name":"Paredes","document_number":"1712345678","email":"ana@example.com","address":"Av. Siempre Viva 742","phone":"0991234567"}',
      'security_code'    => self::CODE,
      'pdf_fid'          => 77,
      'status'           => MYAPI_PAYMENT_RECEIPT_STATUS_GENERATED,
      'created'          => 1796120100,
    ];
  }

  private function seedReceipts(array ...$rows) {
    myapi_test_db_seed(['myapi_payment_receipts' => $rows]);
  }

  /* -------------------------------------------------------------------------
   * Normalization and shape of the code.
   * ---------------------------------------------------------------------- */

  public function testNormalizeDropsSpacesAndHyphensAndUpperCases() {
    $this->assertSame(self::CODE, myapi_payment_receipt_verify_normalize(" k7m2-p9qr st4v-wxyz\t23ab \n"));
  }

  public function testNormalizeOfANonStringIsEmpty() {
    $this->assertSame('', myapi_payment_receipt_verify_normalize(NULL));
    $this->assertSame('', myapi_payment_receipt_verify_normalize(['K7M2']));
  }

  public function testAGeneratedCodeIsAValidCode() {
    $this->assertTrue(myapi_payment_receipt_verify_code_is_valid(myapi_payment_receipt_security_code()));
  }

  /**
   * @dataProvider malformedCodes
   */
  public function testMalformedCodeIsNotValid($code) {
    $this->assertFalse(myapi_payment_receipt_verify_code_is_valid($code));
  }

  /**
   * @dataProvider malformedCodes
   */
  public function testMalformedCodeIsNullWithoutAnyQuery($code) {
    $this->seedReceipts($this->receiptRow());

    $this->assertNull(myapi_payment_receipt_verify_lookup($code));
    $this->assertSame([], myapi_test_db_queries(), 'a malformed code must not reach the database');
  }

  public function malformedCodes() {
    return [
      'empty'          => [''],
      '19 characters'  => [substr(self::CODE, 0, 19)],
      '21 characters'  => [self::CODE . 'K'],
      'with a zero'    => ['K7M2P9QRST4VWXYZ23A0'],
      'with letter O'  => ['K7M2P9QRST4VWXYZ23AO'],
      'with a one'     => ['K7M2P9QRST4VWXYZ23A1'],
      'with letter I'  => ['K7M2P9QRST4VWXYZ23AI'],
      'with a symbol'  => ['K7M2P9QRST4VWXYZ23A%'],
      'trailing line'  => [self::CODE . "\nX"],
    ];
  }

  /* -------------------------------------------------------------------------
   * The five stored states.
   * ---------------------------------------------------------------------- */

  /**
   * @dataProvider visibleStatuses
   */
  public function testVisibleStatusMapsToItsResult($status, $expected) {
    $this->seedReceipts($this->receiptRow(['status' => $status]));

    $found = myapi_payment_receipt_verify_lookup(self::CODE);

    $this->assertIsArray($found);
    $this->assertSame($expected, $found['result']);
  }

  public function visibleStatuses() {
    return [
      'generated'  => ['generated', 'valid'],
      'voided'     => ['voided', 'voided'],
      'superseded' => ['superseded', 'superseded'],
    ];
  }

  /**
   * @dataProvider hiddenStatuses
   */
  public function testHiddenStatusIsNull($status) {
    $this->seedReceipts($this->receiptRow(['status' => $status]));

    $this->assertNull(myapi_payment_receipt_verify_lookup(self::CODE));
  }

  public function hiddenStatuses() {
    return [
      'pending' => ['pending'],
      'failed'  => ['failed'],
      'unknown' => ['archived'],
    ];
  }

  public function testWellFormedCodeThatDoesNotExistIsNull() {
    $this->seedReceipts($this->receiptRow());

    $this->assertNull(myapi_payment_receipt_verify_lookup('AAAAAAAAAAAAAAAAAAAA'));
    $this->assertCount(1, myapi_test_db_queries('myapi_payment_receipts'));
  }

  public function testLookupFindsOnlyTheRowOfItsOwnCode() {
    $this->seedReceipts(
      $this->receiptRow(['id' => 1, 'version' => 1, 'security_code' => 'BBBBBBBBBBBBBBBBBBBB', 'status' => 'voided']),
      $this->receiptRow(['id' => 2, 'version' => 2])
    );

    $old = myapi_payment_receipt_verify_lookup('BBBBBBBBBBBBBBBBBBBB');
    $new = myapi_payment_receipt_verify_lookup(self::CODE);

    $this->assertSame(['voided', 1], [$old['result'], $old['version']]);
    $this->assertSame(['valid', 2], [$new['result'], $new['version']]);
  }

  public function testLookupNormalizesTheCodeBeforeSearching() {
    $this->seedReceipts($this->receiptRow());

    $found = myapi_payment_receipt_verify_lookup('k7m2-p9qr-st4v wxyz 23ab');

    $this->assertIsArray($found);
    $this->assertSame('valid', $found['result']);
  }

  /* -------------------------------------------------------------------------
   * The six data of the result.
   * ---------------------------------------------------------------------- */

  public function testResultHasExactlyTheSixKeys() {
    $this->seedReceipts($this->receiptRow());

    $this->assertSame(
      ['result', 'number', 'version', 'issued', 'amount', 'condominium'],
      array_keys(myapi_payment_receipt_verify_lookup(self::CODE))
    );
  }

  public function testResultCarriesTheMinimumDataOfTheReceipt() {
    $this->seedReceipts($this->receiptRow());

    $this->assertSame(
      [
        'result'      => 'valid',
        'number'      => '000277',
        'version'     => 2,
        'issued'      => 1796120100,
        'amount'      => '$125.50',
        'condominium' => 'Conjunto Los Álamos',
      ],
      myapi_payment_receipt_verify_lookup(self::CODE)
    );
  }

  public function testDeletedPaymentLeavesADashAndTheSameResult() {
    $this->seedReceipts($this->receiptRow(['status' => 'voided']));
    $this->seedNodes([self::PAYMENT]);

    $found = myapi_payment_receipt_verify_lookup(self::CODE);

    $this->assertSame('—', $found['amount']);
    $this->assertSame('voided', $found['result']);
    $this->assertSame('Conjunto Los Álamos', $found['condominium']);
  }

  public function testDeletedCondominiumLeavesADashAndTheSameResult() {
    $this->seedReceipts($this->receiptRow());
    $this->seedNodes([self::CONDOMINIUM]);

    $found = myapi_payment_receipt_verify_lookup(self::CODE);

    $this->assertSame('—', $found['condominium']);
    $this->assertSame('valid', $found['result']);
    $this->assertSame('$125.50', $found['amount']);
  }

  public function testPaymentWithoutAmountLeavesADash() {
    $this->seedReceipts($this->receiptRow());
    myapi_test_node_seed([
      self::PAYMENT     => ['nid' => self::PAYMENT, 'type' => 'pagos'],
      self::CONDOMINIUM => ['nid' => self::CONDOMINIUM, 'type' => 'condominio', 'title' => 'Conjunto Los Álamos'],
    ]);

    $this->assertSame('—', myapi_payment_receipt_verify_lookup(self::CODE)['amount']);
  }

  public function testResultCarriesNothingFromTheBillingSnapshotNorTheCode() {
    $this->seedReceipts($this->receiptRow());

    $flat = json_encode(myapi_payment_receipt_verify_lookup(self::CODE));

    foreach (['Ana', 'Paredes', '1712345678', 'ana@example.com', 'Siempre Viva', '0991234567', self::CODE] as $secret) {
      $this->assertStringNotContainsString($secret, $flat);
    }
  }

  /* -------------------------------------------------------------------------
   * The texts of the page.
   * ---------------------------------------------------------------------- */

  public function testTextsAreTranslatedInBothLanguages() {
    $es = myapi_payment_receipt_verify_texts('es');
    $en = myapi_payment_receipt_verify_texts('en');

    $this->assertSame('Comprobante válido', $es['valid']);
    $this->assertSame('Comprobante anulado', $es['voided']);
    $this->assertSame('Reemplazado por una versión más reciente', $es['superseded']);
    $this->assertSame('Comprobante no encontrado', $es['not_found']);
    $this->assertSame('Valid receipt', $en['valid']);
    $this->assertSame(array_keys($es), array_keys($en));
  }

  public function testNoTextFallsBackToItsCatalogueKey() {
    foreach (['es', 'en'] as $lang) {
      foreach (myapi_payment_receipt_verify_texts($lang) as $name => $text) {
        $this->assertStringNotContainsString('receipt_verify_', $text, $lang . ': ' . $name);
      }
    }
  }

}
