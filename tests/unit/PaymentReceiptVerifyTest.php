<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/myapi.i18n.inc';
require_once __DIR__ . '/../../includes/myapi.flood.inc';
require_once __DIR__ . '/../../includes/myapi.request.inc';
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
    $this->resetRequest();
  }

  protected function tearDown(): void {
    myapi_test_db_seed();
    myapi_test_node_seed();
    $this->resetRequest();
  }

  /**
   * A plain GET without query, in the default language.
   */
  private function resetRequest($accept_language = NULL) {
    $_GET = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    unset($_SERVER['HTTP_ACCEPT_LANGUAGE']);
    if ($accept_language !== NULL) {
      $_SERVER['HTTP_ACCEPT_LANGUAGE'] = $accept_language;
    }

    $state = &_myapi_lang_state();
    $state['resolved'] = NULL;
    $state['user'] = NULL;

    $GLOBALS['myapi_test_flood_calls'] = [];
    unset(
      $GLOBALS['myapi_test_flood_counting'],
      $GLOBALS['myapi_test_flood_allowed'],
      $GLOBALS['myapi_test_variables'],
      $GLOBALS['myapi_test_ip']
    );
  }

  /**
   * GET verificar/<code>, captured.
   */
  private function verify($code) {
    return myapi_test_capture(function () use ($code) {
      myapi_payment_receipt_verify_page($code);
    });
  }

  /**
   * GET verificar[?code=…], captured.
   */
  private function form($typed = NULL) {
    if ($typed !== NULL) {
      $_GET['code'] = $typed;
    }

    return myapi_test_capture(function () {
      myapi_payment_receipt_verify_form_page();
    });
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
        'field_fecha_de_pago' => [LANGUAGE_NONE => [['value' => '2026-07-03 00:00:00']]],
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

  public function testResultHasExactlyTheSevenKeys() {
    $this->seedReceipts($this->receiptRow());

    $this->assertSame(
      ['result', 'number', 'paid', 'version', 'issued', 'amount', 'condominium'],
      array_keys(myapi_payment_receipt_verify_lookup(self::CODE))
    );
  }

  public function testResultCarriesTheMinimumDataOfTheReceipt() {
    $this->seedReceipts($this->receiptRow());

    $this->assertSame(
      [
        'result'      => 'valid',
        'number'      => '000277',
        'paid'        => '03/07/2026',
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
    $this->assertSame('—', $found['paid']);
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

    $found = myapi_payment_receipt_verify_lookup(self::CODE);

    $this->assertSame('—', $found['amount']);
    $this->assertSame('—', $found['paid'], 'a payment without date leaves a dash too');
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

  /* -------------------------------------------------------------------------
   * The result page: verificar/%.
   * ---------------------------------------------------------------------- */

  public function testValidReceiptAnswers200WithItsFiveData() {
    $this->seedReceipts($this->receiptRow());

    $response = $this->verify(self::CODE);

    $this->assertTrue($response['exited']);
    $this->assertSame(200, $response['status']);
    foreach (['Comprobante válido', '000277', '03/07/2026', '$125.50', 'Conjunto Los Álamos', date('d/m/Y', 1796120100)] as $text) {
      $this->assertStringContainsString($text, $response['output']);
    }
    $this->assertStringContainsString(
      '<dd>000277</dd></div><div class="row"><dt>Fecha de pago</dt><dd>03/07/2026</dd></div><div class="row"><dt>Versión</dt>',
      $response['output'],
      'the payment date sits between the number and the version'
    );
    $this->assertStringContainsString('<dt>Versión</dt><dd>2</dd>', $response['output']);
  }

  public function testVoidedAndSupersededAnswer200WithTheirOwnResult() {
    $this->seedReceipts($this->receiptRow(['status' => 'voided']));
    $voided = $this->verify(self::CODE);

    $this->seedReceipts($this->receiptRow(['status' => 'superseded']));
    $superseded = $this->verify(self::CODE);

    $this->assertSame(200, $voided['status']);
    $this->assertStringContainsString('Comprobante anulado', $voided['output']);
    $this->assertStringContainsString('000277', $voided['output']);
    $this->assertSame(200, $superseded['status']);
    $this->assertStringContainsString('Reemplazado por una versión más reciente', $superseded['output']);
    $this->assertStringContainsString('000277', $superseded['output']);
    $this->assertStringNotContainsString('verificar/', $superseded['output'], 'no link to the newer version');
  }

  public function testNotFoundIsTheSame404ForItsFourCases() {
    $this->seedReceipts($this->receiptRow());
    $unknown = $this->verify('AAAAAAAAAAAAAAAAAAAA');
    $malformed = $this->verify('not-a-code');

    $this->seedReceipts($this->receiptRow(['status' => 'pending']));
    $pending = $this->verify(self::CODE);

    $this->seedReceipts($this->receiptRow(['status' => 'failed']));
    $failed = $this->verify(self::CODE);

    foreach ([$unknown, $malformed, $pending, $failed] as $response) {
      $this->assertSame(404, $response['status']);
      $this->assertSame($unknown['output'], $response['output']);
      $this->assertSame($unknown['headers'], $response['headers']);
    }
    $this->assertStringContainsString('Comprobante no encontrado', $unknown['output']);
    $this->assertStringNotContainsString('<dl>', $unknown['output']);
  }

  /**
   * @dataProvider visibleStatuses
   */
  public function testResultHtmlHasNothingFromTheBillingSnapshotNorTheCode($status) {
    $this->seedReceipts($this->receiptRow(['status' => $status]));

    $html = $this->verify(self::CODE)['output'];

    foreach (['Ana', 'Paredes', '1712345678', 'ana@example.com', 'Siempre Viva', '0991234567', self::CODE] as $secret) {
      $this->assertStringNotContainsString($secret, $html);
    }
  }

  public function testEveryResponseCarriesThePrivacyHeaders() {
    $this->seedReceipts($this->receiptRow());

    $responses = [
      $this->verify(self::CODE),
      $this->verify('AAAAAAAAAAAAAAAAAAAA'),
      $this->form(),
      $this->form('k7m2-p9qr'),
    ];

    foreach ($responses as $response) {
      $this->assertSame('no-store', $response['headers']['Cache-Control']);
      $this->assertSame('no-referrer', $response['headers']['Referrer-Policy']);
      $this->assertSame('noindex, nofollow', $response['headers']['X-Robots-Tag']);
      $this->assertSame('text/html; charset=utf-8', $response['headers']['Content-Type']);
      $this->assertSame('DENY', $response['headers']['X-Frame-Options']);
      $this->assertStringContainsString("frame-ancestors 'none'", $response['headers']['Content-Security-Policy']);
      $this->assertStringContainsString("default-src 'none'", $response['headers']['Content-Security-Policy']);
    }
  }

  public function testPageIsAStandaloneDocumentWithTheManualField() {
    $this->seedReceipts($this->receiptRow());

    $html = $this->verify(self::CODE)['output'];

    $this->assertStringStartsWith('<!DOCTYPE html><html lang="es">', $html);
    $this->assertStringContainsString('name="viewport"', $html);
    $this->assertStringContainsString('<form method="get" action="/verificar">', $html);
    $this->assertStringContainsString('<label for="code">Verificar otro comprobante</label>', $html);
    $this->assertStringContainsString('name="code"', $html);
    $this->assertStringContainsString('src="data:image/png;base64,', $html);
    $this->assertStringNotContainsString('<script', $html);
    $this->assertSame(0, preg_match('/(src|href)="(https?:)?\/\//', $html), 'no external resource');
  }

  public function testPageIsInEnglishWithAcceptLanguageEn() {
    $this->seedReceipts($this->receiptRow());
    $this->resetRequest('en-US,en;q=0.9');

    $html = $this->verify(self::CODE)['output'];

    $this->assertStringContainsString('<html lang="en">', $html);
    $this->assertStringContainsString('Valid receipt', $html);
    $this->assertStringContainsString('Issue date', $html);
    $this->assertStringNotContainsString('Comprobante', $html);
  }

  public function testNodeTitleIsEscaped() {
    $this->seedReceipts($this->receiptRow());
    myapi_test_node_seed([
      self::CONDOMINIUM => ['nid' => self::CONDOMINIUM, 'type' => 'condominio', 'title' => '<b>Álamos</b> & Co'],
    ]);

    $html = $this->verify(self::CODE)['output'];

    $this->assertStringContainsString('&lt;b&gt;Álamos&lt;/b&gt; &amp; Co', $html);
    $this->assertStringNotContainsString('<b>', $html);
  }

  public function testExtraPathSegmentsAreTheSameNotFound() {
    $this->seedReceipts($this->receiptRow());
    $unknown = $this->verify('AAAAAAAAAAAAAAAAAAAA');
    myapi_test_db_seed(['myapi_payment_receipts' => [$this->receiptRow()]]);
    $GLOBALS['myapi_test_flood_calls'] = [];

    $response = myapi_test_capture(function () {
      myapi_payment_receipt_verify_page(self::CODE, 'anything', 'else');
    });

    $this->assertSame(404, $response['status']);
    $this->assertSame($unknown['output'], $response['output']);
    $this->assertSame([], myapi_test_db_queries(), 'the receipt is not even looked up');
    $this->assertSame(
      ['is_allowed', 'register'],
      array_column($GLOBALS['myapi_test_flood_calls'], 'call'),
      'it counts towards the attempt limit like any other miss'
    );
  }

  public function testResultPageRejectsAWriteMethod() {
    $this->seedReceipts($this->receiptRow());
    $_SERVER['REQUEST_METHOD'] = 'POST';

    $response = $this->verify(self::CODE);

    $this->assertSame(405, $response['status']);
    $this->assertSame('GET, HEAD', $response['headers']['Allow']);
    $this->assertSame([], myapi_test_db_queries());
  }

  /* -------------------------------------------------------------------------
   * The manual field: verificar.
   * ---------------------------------------------------------------------- */

  public function testFormPageShowsOnlyTheField() {
    $response = $this->form();

    $this->assertTrue($response['exited']);
    $this->assertSame(200, $response['status']);
    $this->assertStringContainsString('name="code"', $response['output']);
    $this->assertStringContainsString('<label for="code">Código del comprobante</label>', $response['output']);
    $this->assertStringNotContainsString('class="result', $response['output']);
    $this->assertStringNotContainsString('<dl>', $response['output']);
    $this->assertSame([], myapi_test_db_queries());
  }

  public function testTypedCodeIsNormalizedAndRedirected() {
    $response = $this->form(' k7m2-p9qr-st4v wxyz 23ab ');

    $this->assertSame(302, $response['status']);
    $this->assertSame('/verificar/' . self::CODE, $response['headers']['Location']);
    $this->assertSame('', $response['output']);
    $this->assertSame([], myapi_test_db_queries(), 'the redirect itself reads nothing');
  }

  public function testTypedGarbageNeverLeavesTheVerificationPath() {
    $response = $this->form('../../admin?x=<script>&y=' . str_repeat('z', 200));

    $this->assertSame(302, $response['status']);
    $this->assertMatchesRegularExpression('#^/verificar/[A-Z0-9]{1,40}$#D', $response['headers']['Location']);
  }

  public function testBlankOrNonScalarCodeShowsTheFormAgain() {
    $this->assertSame(200, $this->form(" - 	")['status']);

    $_GET['code'] = ['K7M2'];
    $response = myapi_test_capture(function () {
      myapi_payment_receipt_verify_form_page();
    });

    $this->assertSame(200, $response['status']);
    $this->assertArrayNotHasKey('Location', $response['headers']);
  }

  /* -------------------------------------------------------------------------
   * The attempt limit.
   * ---------------------------------------------------------------------- */

  public function testRequest31OfTheSameIpAnswers429() {
    $this->seedReceipts($this->receiptRow());
    $GLOBALS['myapi_test_flood_counting'] = TRUE;

    for ($i = 1; $i <= 30; $i++) {
      // Valid and invalid lookups alike: every one of them counts.
      $response = $this->verify($i % 2 ? self::CODE : 'AAAAAAAAAAAAAAAAAAAA');
      $this->assertContains($response['status'], [200, 404], 'request ' . $i);
    }
    myapi_test_db_seed(['myapi_payment_receipts' => [$this->receiptRow()]]);

    $blocked = $this->verify(self::CODE);

    $this->assertSame(429, $blocked['status']);
    $this->assertStringContainsString('Demasiados intentos', $blocked['output']);
    $this->assertStringNotContainsString('000277', $blocked['output']);
    $this->assertSame('no-store', $blocked['headers']['Cache-Control']);
    $this->assertSame([], myapi_test_db_queries(), 'a blocked request does not reach the database');
  }

  public function testTheLimitIsPerIp() {
    $this->seedReceipts($this->receiptRow());
    $GLOBALS['myapi_test_flood_counting'] = TRUE;

    for ($i = 1; $i <= 30; $i++) {
      $this->verify(self::CODE);
    }
    $GLOBALS['myapi_test_ip'] = '198.51.100.9';

    $this->assertSame(200, $this->verify(self::CODE)['status']);
  }

  public function testTheFormPageDoesNotCount() {
    $GLOBALS['myapi_test_flood_counting'] = TRUE;

    for ($i = 1; $i <= 40; $i++) {
      $this->assertSame(200, $this->form()['status']);
    }
    $this->form('k7m2-p9qr-st4v-wxyz-23ab');

    $this->assertSame([], $GLOBALS['myapi_test_flood_calls']);
  }

  public function testEveryLookupIsCheckedAndRegisteredWithItsOwnVariables() {
    $this->seedReceipts($this->receiptRow());

    $this->verify('not-a-code');

    $this->assertSame(
      [
        ['call' => 'is_allowed', 'event' => 'myapi_receipt_verify_ip', 'threshold' => 30, 'window' => 3600, 'identifier' => '203.0.113.7'],
        ['call' => 'register', 'event' => 'myapi_receipt_verify_ip', 'window' => 3600, 'identifier' => '203.0.113.7'],
      ],
      $GLOBALS['myapi_test_flood_calls']
    );
  }

  public function testLimitAndWindowAreConfigurable() {
    $this->seedReceipts($this->receiptRow());
    $GLOBALS['myapi_test_flood_counting'] = TRUE;
    $GLOBALS['myapi_test_variables'] = [
      'myapi_flood_receipt_verify_ip_limit'  => 2,
      'myapi_flood_receipt_verify_ip_window' => 600,
    ];

    $this->assertSame(200, $this->verify(self::CODE)['status']);
    $this->assertSame(200, $this->verify(self::CODE)['status']);
    $this->assertSame(429, $this->verify(self::CODE)['status']);
    $this->assertSame(600, $GLOBALS['myapi_test_flood_calls'][0]['window']);
  }

}
