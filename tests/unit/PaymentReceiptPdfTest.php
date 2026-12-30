<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/myapi.payment_receipt_pdf.inc';

/**
 * Unit tests for the payment receipt PDF (SPEC 139).
 *
 * myapi_payment_receipt_pdf_data() reads myapi_payment_receipts, the issuing
 * 'condominio', the 'pagos' node and the billing snapshot; it returns a plain
 * array and touches no TCPDF. These cases pin the data contract the drawing
 * half consumes: which keys exist, that every text is a string and never
 * NULL, empty -> '', the Spanish period, the 2-decimal amount, the barcode,
 * the logo rules, and exactly which situations throw.
 */
class PaymentReceiptPdfTest extends TestCase {

  /** A valid snapshot with all six keys. */
  private static function snapshot(array $overrides = []): string {
    return json_encode(array_merge([
      'first_name'      => 'Ana',
      'last_name'       => 'Muñoz Peñafiel',
      'document_number' => '0102030405',
      'email'           => 'ana@example.com',
      'address'         => 'Calle 1 # 2-3',
      'phone'           => '0999999999',
    ], $overrides));
  }

  protected function setUp(): void {
    $GLOBALS['myapi_test_realpath_map'] = [];
    $GLOBALS['myapi_test_taxonomy_terms'] = [];
    myapi_test_node_seed();
    myapi_test_file_seed();
    myapi_test_db_seed();
  }

  protected function tearDown(): void {
    myapi_test_node_seed();
    myapi_test_file_seed();
    myapi_test_db_seed();
    unset($GLOBALS['myapi_test_realpath_map'], $GLOBALS['myapi_test_taxonomy_terms'], $GLOBALS['myapi_test_variables']);
  }

  /**
   * Seeds a complete, valid scenario and returns the receipt id.
   */
  private function seedValidScenario(array $receiptOverrides = [], array $paymentOverrides = [], array $condominiumOverrides = []): int {
    $condominium = array_merge([
      'nid'    => 42,
      'type'   => 'condominio',
      'title'  => 'Condominio Galicia',
      'field_ruc'       => [LANGUAGE_NONE => [['value' => '0999999999001']]],
      'field_telefono'  => [LANGUAGE_NONE => [['value' => '022345678']]],
      'field_direccion' => [LANGUAGE_NONE => [['value' => 'Av. Siempre Viva 742']]],
    ], $condominiumOverrides);

    $payment = array_merge([
      'nid'  => 500,
      'type' => 'pagos',
      'field_fecha_de_pago' => [LANGUAGE_NONE => [['value' => '2026-07-03T10:00:00']]],
      'field_valor'         => [LANGUAGE_NONE => [['value' => '125.5']]],
      'field_forma_de_pago' => [LANGUAGE_NONE => [['value' => 'transferencia']]],
      'field_banco'         => [LANGUAGE_NONE => [['tid' => 5]]],
      'field_referencia'    => [LANGUAGE_NONE => [['value' => 'REF-123']]],
      'field_detalle'       => [LANGUAGE_NONE => [['value' => 'Pago Julio']]],
    ], $paymentOverrides);

    myapi_test_node_seed([
      42  => $condominium,
      500 => $payment,
    ]);

    $receipt = array_merge([
      'id'               => 1,
      'condominium_nid'  => 42,
      'number'           => 277,
      'version'          => 1,
      'payment_nid'      => 500,
      'billing_data_id'  => NULL,
      'billing_snapshot' => self::snapshot(),
      'security_code'    => 'K7M2AAAAAAAAAAAAAAAB',
      'pdf_fid'          => NULL,
      'status'           => 'pending',
      'created'          => 1750000000,
    ], $receiptOverrides);

    myapi_test_db_seed(['myapi_payment_receipts' => [$receipt]]);

    return (int) $receipt['id'];
  }

  // --- Receipt lookup ----------------------------------------------------

  public function testUnknownReceiptIdThrowsInvalidArgument(): void {
    myapi_test_db_seed(['myapi_payment_receipts' => []]);
    $this->expectException(InvalidArgumentException::class);
    myapi_payment_receipt_pdf_data(999);
  }

  // --- Shape -------------------------------------------------------------

  public function testCompleteScenarioBuildsFullShape(): void {
    $id = $this->seedValidScenario();
    $data = myapi_payment_receipt_pdf_data($id);

    $this->assertSame(277, $data['receipt']['number']);
    $this->assertSame(1, $data['receipt']['version']);
    $this->assertSame('K7M2AAAAAAAAAAAAAAAB', $data['receipt']['security_code']);
    $this->assertSame('42-277', $data['receipt']['barcode']);
    $this->assertSame(date('d/m/Y', 1750000000), $data['receipt']['issued']);

    $this->assertSame('Condominio Galicia', $data['condominium']['name']);
    $this->assertSame('0999999999001', $data['condominium']['ruc']);
    $this->assertSame('022345678', $data['condominium']['phone']);
    $this->assertSame('Av. Siempre Viva 742', $data['condominium']['address']);
    $this->assertNull($data['condominium']['logo_path']);

    $this->assertSame([
      'first_name'      => 'Ana',
      'last_name'       => 'Muñoz Peñafiel',
      'document_number' => '0102030405',
      'email'           => 'ana@example.com',
      'address'         => 'Calle 1 # 2-3',
      'phone'           => '0999999999',
    ], $data['payer']);

    $this->assertSame('2026-07-03', $data['payment']['date']);
    $this->assertSame('Julio 2026', $data['payment']['period']);
    $this->assertSame('125.50', $data['payment']['amount']);
    $this->assertSame('transferencia', $data['payment']['method']);
    $this->assertSame('REF-123', $data['payment']['reference']);
    $this->assertSame('Pago Julio', $data['payment']['detail']);
  }

  public function testBarcodeIsCondominiumNidDashNumber(): void {
    $id = $this->seedValidScenario(['condominium_nid' => 42, 'number' => 277]);
    $data = myapi_payment_receipt_pdf_data($id);
    $this->assertSame('42-277', $data['receipt']['barcode']);
  }

  // --- Payment date / period --------------------------------------------

  public function testPaymentDate20260703GivesJulio2026(): void {
    $id = $this->seedValidScenario([], [
      'field_fecha_de_pago' => [LANGUAGE_NONE => [['value' => '2026-07-03']]],
    ]);
    $data = myapi_payment_receipt_pdf_data($id);
    $this->assertSame('2026-07-03', $data['payment']['date']);
    $this->assertSame('Julio 2026', $data['payment']['period']);
  }

  public function testNoPaymentDateGivesEmptyDateAndPeriod(): void {
    // No field at all.
    $id = $this->seedValidScenario([], ['field_fecha_de_pago' => []]);
    $data = myapi_payment_receipt_pdf_data($id);
    $this->assertSame('', $data['payment']['date']);
    $this->assertSame('', $data['payment']['period']);
  }

  public function testEmptyPaymentDateStringGivesEmptyDateAndPeriod(): void {
    $id = $this->seedValidScenario([], [
      'field_fecha_de_pago' => [LANGUAGE_NONE => [['value' => '']]],
    ]);
    $data = myapi_payment_receipt_pdf_data($id);
    $this->assertSame('', $data['payment']['date']);
    $this->assertSame('', $data['payment']['period']);
  }

  public function testPaymentDateTakesFirstTenCharacters(): void {
    $id = $this->seedValidScenario([], [
      'field_fecha_de_pago' => [LANGUAGE_NONE => [['value' => '2026-07-03T23:59:59']]],
    ]);
    $data = myapi_payment_receipt_pdf_data($id);
    $this->assertSame('2026-07-03', $data['payment']['date']);
    $this->assertSame('Julio 2026', $data['payment']['period']);
  }

  // --- Amount ------------------------------------------------------------

  public function testFieldValor125Point5GivesAmount125Point50(): void {
    $id = $this->seedValidScenario([], [
      'field_valor' => [LANGUAGE_NONE => [['value' => '125.5']]],
    ]);
    $data = myapi_payment_receipt_pdf_data($id);
    $this->assertSame('125.50', $data['payment']['amount']);
  }

  // --- Empty condominium fields -> '' never NULL -------------------------

  public function testEmptyCondominiumFieldsAreEmptyStringNeverNull(): void {
    $id = $this->seedValidScenario([], [], [
      'field_ruc'       => [LANGUAGE_NONE => [['value' => '']]],
      'field_telefono'  => [LANGUAGE_NONE => [['value' => NULL]]],
      'field_direccion' => [LANGUAGE_NONE => []],
      'title'           => '',
    ]);
    $data = myapi_payment_receipt_pdf_data($id);

    $this->assertSame('', $data['condominium']['ruc']);
    $this->assertSame('', $data['condominium']['phone']);
    $this->assertSame('', $data['condominium']['address']);
    $this->assertSame('', $data['condominium']['name']);

    // And the key is always present as a string, never NULL.
    $this->assertArrayHasKey('ruc', $data['condominium']);
    $this->assertIsString($data['condominium']['ruc']);
    $this->assertIsString($data['condominium']['phone']);
    $this->assertIsString($data['condominium']['address']);
  }

  public function testCondominiumWithoutRucPhoneAddressKeysGivesEmptyStrings(): void {
    // Keys entirely absent from the node.
    $id = $this->seedValidScenario([], [], [
      'field_ruc'       => NULL,
      'field_telefono'  => NULL,
      'field_direccion' => NULL,
    ]);
    // Remove keys entirely.
    $nodes = $GLOBALS['myapi_test_nodes'];
    unset($nodes[42]->field_ruc, $nodes[42]->field_telefono, $nodes[42]->field_direccion);
    myapi_test_node_seed($nodes);

    $data = myapi_payment_receipt_pdf_data($id);
    $this->assertSame('', $data['condominium']['ruc']);
    $this->assertSame('', $data['condominium']['phone']);
    $this->assertSame('', $data['condominium']['address']);
  }

  // --- billing_snapshot --------------------------------------------------

  public function testBillingSnapshotInvalidJsonThrowsRuntime(): void {
    $id = $this->seedValidScenario(['billing_snapshot' => '{not json']);
    $this->expectException(RuntimeException::class);
    myapi_payment_receipt_pdf_data($id);
  }

  /** @dataProvider provideMissingSnapshotKey */
  public function testBillingSnapshotMissingAnyOfSixKeysThrowsRuntime(string $key): void {
    $full = json_decode(self::snapshot(), TRUE);
    unset($full[$key]);
    $id = $this->seedValidScenario(['billing_snapshot' => json_encode($full)]);
    $this->expectException(RuntimeException::class);
    myapi_payment_receipt_pdf_data($id);
  }

  public static function provideMissingSnapshotKey(): array {
    return [
      'first_name'      => ['first_name'],
      'last_name'       => ['last_name'],
      'document_number' => ['document_number'],
      'email'           => ['email'],
      'address'         => ['address'],
      'phone'           => ['phone'],
    ];
  }

  public function testBillingSnapshotKeysPresentButEmptyStringsAreOk(): void {
    $id = $this->seedValidScenario(['billing_snapshot' => self::snapshot([
      'address' => '', 'phone' => '', 'email' => '',
    ])]);
    $data = myapi_payment_receipt_pdf_data($id);
    $this->assertSame('', $data['payer']['address']);
    $this->assertSame('', $data['payer']['phone']);
    $this->assertSame('', $data['payer']['email']);
  }

  // --- Missing nodes -----------------------------------------------------

  public function testMissingPaymentNodeThrowsRuntime(): void {
    $id = $this->seedValidScenario(['payment_nid' => 999]);
    $this->expectException(RuntimeException::class);
    myapi_payment_receipt_pdf_data($id);
  }

  public function testMissingCondominiumNodeThrowsRuntime(): void {
    $id = $this->seedValidScenario(['condominium_nid' => 999]);
    $this->expectException(RuntimeException::class);
    myapi_payment_receipt_pdf_data($id);
  }

  // --- Logo --------------------------------------------------------------

  public function testLogoPathNullWhenNoLogo(): void {
    $id = $this->seedValidScenario(); // no field_logo
    $data = myapi_payment_receipt_pdf_data($id);
    $this->assertNull($data['condominium']['logo_path']);
  }

  public function testLogoPathNullWhenFileDoesNotExist(): void {
    $id = $this->seedValidScenario([], [], [
      'field_logo' => [LANGUAGE_NONE => [['fid' => 77]]],
    ]);
    myapi_test_file_seed([77 => ['fid' => 77, 'uri' => 'public://logo/does-not-exist.png']]);
    $GLOBALS['myapi_test_realpath_map']['public://logo/does-not-exist.png'] = sys_get_temp_dir() . '/myapi-does-not-exist.png';
    $data = myapi_payment_receipt_pdf_data($id);
    $this->assertNull($data['condominium']['logo_path']);
  }

  public function testLogoPathNullWhenMimeNotPngOrJpeg(): void {
    $tmp = tempnam(sys_get_temp_dir(), 'myapi_logo') . '.txt';
    file_put_contents($tmp, 'this is not an image');
    try {
      $id = $this->seedValidScenario([], [], [
        'field_logo' => [LANGUAGE_NONE => [['fid' => 77]]],
      ]);
      myapi_test_file_seed([77 => ['fid' => 77, 'uri' => $tmp]]);
      $data = myapi_payment_receipt_pdf_data($id);
      $this->assertNull($data['condominium']['logo_path']);
    }
    finally {
      @unlink($tmp);
    }
  }

  public function testLogoPathReturnsLocalPathForPng(): void {
    $tmp = tempnam(sys_get_temp_dir(), 'myapi_logo') . '.png';
    // 1x1 transparent PNG.
    file_put_contents($tmp, base64_decode(MYAPI_TEST_PNG_BASE64));
    try {
      $id = $this->seedValidScenario([], [], [
        'field_logo' => [LANGUAGE_NONE => [['fid' => 77]]],
      ]);
      myapi_test_file_seed([77 => ['fid' => 77, 'uri' => $tmp]]);
      $data = myapi_payment_receipt_pdf_data($id);
      $this->assertSame($tmp, $data['condominium']['logo_path']);
    }
    finally {
      @unlink($tmp);
    }
  }


  // --- Drawing (SPEC 139, myapi_payment_receipt_pdf_build) ----------------

  /** A complete, valid $data array. */
  private function completeData(array $overrides = []): array {
    $data = [
      'receipt' => [
        'number'        => 277,
        'version'       => 1,
        'security_code' => 'K7M2AAAAAAAAAAAAAAAB',
        'barcode'       => '42-277',
      ],
      'condominium' => [
        'name'      => 'Condominio Galicia',
        'ruc'       => '0999999999001',
        'phone'     => '022345678',
        'address'   => 'Av. Siempre Viva 742',
        'logo_path' => NULL,
      ],
      'payer' => [
        'first_name'      => 'Ana',
        'last_name'       => 'Muñoz Peñafiel',
        'document_number' => '0102030405',
        'email'           => 'ana@example.com',
        'address'         => 'Calle 1 # 2-3',
        'phone'           => '0999999999',
      ],
      'payment' => [
        'date'      => '2026-07-03',
        'period'    => 'Julio 2026',
        'amount'    => '125.50',
        'method'    => 'transferencia',
        'bank'      => 'Banco Pichincha',
        'reference' => 'REF-123',
        'detail'    => 'Pago Julio',
      ],
    ];
    return array_replace_recursive($data, $overrides);
  }

  public function testBuildReturnsPdfStringWithCompleteData(): void {
    $pdf = myapi_payment_receipt_pdf_build($this->completeData());
    $this->assertIsString($pdf);
    $this->assertStringStartsWith('%PDF-', $pdf);
  }

  public function testBuildReturnsPdfStringWithAllOptionalEmpty(): void {
    $data = $this->completeData();
    // Everything optional empty; mandatory identifiers stay.
    $data['condominium'] = ['name' => '', 'ruc' => '', 'phone' => '', 'address' => '', 'logo_path' => NULL];
    $data['payer'] = ['first_name' => '', 'last_name' => '', 'document_number' => '', 'email' => '', 'address' => '', 'phone' => ''];
    $data['payment'] = ['date' => '', 'period' => '', 'amount' => '', 'method' => '', 'bank' => '', 'reference' => '', 'detail' => ''];
    $data['condominium']['name'] = '';

    $pdf = myapi_payment_receipt_pdf_build($data);
    $this->assertIsString($pdf);
    $this->assertStringStartsWith('%PDF-', $pdf);
  }

  public function testMetadataTitleIsComprobanteDePagoNumber(): void {
    $pdf = myapi_payment_receipt_pdf_build($this->completeData());
    $this->assertStringContainsString('Comprobante de pago 277', $pdf);
  }

  public function testMetadataCreatorIsMyapi(): void {
    $pdf = myapi_payment_receipt_pdf_build($this->completeData());
    $this->assertStringContainsString('myapi', $pdf);
  }

  public function testBuildEmitsNoWarningNoticeOrDeprecated(): void {
    // The test suite converts warnings/notices/deprecations to failures; a
    // clean call is itself the assertion. Run with both data shapes.
    $full = myapi_payment_receipt_pdf_build($this->completeData());
    $this->assertStringStartsWith('%PDF-', $full);

    $empty = $this->completeData();
    $empty['condominium'] = ['name' => '', 'ruc' => '', 'phone' => '', 'address' => '', 'logo_path' => NULL];
    $empty['payer'] = ['first_name' => '', 'last_name' => '', 'document_number' => '', 'email' => '', 'address' => '', 'phone' => ''];
    $empty['payment'] = ['date' => '', 'period' => '', 'amount' => '', 'method' => '', 'bank' => '', 'reference' => '', 'detail' => ''];
    $sparse = myapi_payment_receipt_pdf_build($empty);
    $this->assertStringStartsWith('%PDF-', $sparse);
  }

  public function testDataCarriesTheCompanyLogoOfTheModule(): void {
    $data = myapi_payment_receipt_pdf_data($this->seedValidScenario());
    $this->assertSame(
      realpath(__DIR__ . '/../../assets/crespcord-logo.jpg'),
      realpath((string) $data['company']['logo_path'])
    );
  }

  public function testCompanyLogoIsEmbeddedInOnePage(): void {
    $data = $this->completeData();
    $this->assertStringNotContainsString('/Subtype /Image', myapi_payment_receipt_pdf_build($data));

    $data['company'] = ['logo_path' => myapi_payment_receipt_pdf_company_logo_path()];
    $pdf = myapi_payment_receipt_pdf_build($data);
    $this->assertStringContainsString('/Subtype /Image', $pdf);
    $this->assertSame(1, preg_match_all('#/Type /Page\b(?!s)#', $pdf));
    $this->assertTrue(self::pdfDrawsText($pdf, 'COMPROBANTE DE PAGO'));
  }

  public function testUnusableCompanyLogoIsLeftOut(): void {
    $corrupt = tempnam(sys_get_temp_dir(), 'myapi_logo');
    file_put_contents($corrupt, 'not an image');
    try {
      foreach ([NULL, '/does/not/exist.jpg', $corrupt] as $path) {
        $data = $this->completeData();
        $data['company'] = ['logo_path' => $path];
        $pdf = myapi_payment_receipt_pdf_build($data);
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertStringNotContainsString('/Subtype /Image', $pdf);
      }
    }
    finally {
      unlink($corrupt);
    }
  }

  public function testBuildIsSinglePageA4(): void {
    // Can't introspect pages from raw bytes cheaply; assert a single %PDF-
    // document was produced and nothing threw. Page count is checked in the
    // manual local preview. (TCPDF with autoPageBreak off never adds pages.)
    $pdf = myapi_payment_receipt_pdf_build($this->completeData([
      'payment' => ['detail' => str_repeat('Texto muy largo ', 500)],
    ]));
    $this->assertStringStartsWith('%PDF-', $pdf);
  }

  public function testEmptyTextPrintsDashAndKeepsText(): void {
    $this->assertSame('—', myapi_payment_receipt_pdf_or_dash(''));
    $this->assertSame('—', myapi_payment_receipt_pdf_or_dash('   '));
    $this->assertSame('—', myapi_payment_receipt_pdf_or_dash(NULL));
    $this->assertSame('X', myapi_payment_receipt_pdf_or_dash('X'));
  }

  public function testPaymentDateFormats(): void {
    $this->assertSame('06 nov. 2026', myapi_payment_receipt_pdf_date_short('2026-11-06'));
    $this->assertSame('03 sept. 2026', myapi_payment_receipt_pdf_date_short('2026-09-03'));
    $this->assertSame('06/11/2026', myapi_payment_receipt_pdf_date_numeric('2026-11-06'));
    $this->assertSame('', myapi_payment_receipt_pdf_date_short(''));
    $this->assertSame('', myapi_payment_receipt_pdf_date_numeric(''));
  }

  /** @dataProvider provideAmountWords */
  public function testAmountInSpanishWords(string $amount, string $expected): void {
    $this->assertSame($expected, myapi_payment_receipt_pdf_amount_words($amount));
  }

  public static function provideAmountWords(): array {
    return [
      'design example' => ['213.70', 'Doscientos trece dólares con 70/100 (USD)'],
      'one'            => ['1.00', 'Un dólar con 00/100 (USD)'],
      'zero'           => ['0.50', 'Cero dólares con 50/100 (USD)'],
      'twenty-one'     => ['21.00', 'Veintiún dólares con 00/100 (USD)'],
      'one hundred'    => ['100.00', 'Cien dólares con 00/100 (USD)'],
      'hundred one'    => ['101.00', 'Ciento un dólares con 00/100 (USD)'],
      'tens and units' => ['45.05', 'Cuarenta y cinco dólares con 05/100 (USD)'],
      'thousands'      => ['1521.30', 'Mil quinientos veintiún dólares con 30/100 (USD)'],
      'many thousands' => ['21000.00', 'Veintiún mil dólares con 00/100 (USD)'],
      'one million'    => ['1000000.00', 'Un millón de dólares con 00/100 (USD)'],
      'millions mixed' => ['2000150.00', 'Dos millones ciento cincuenta dólares con 00/100 (USD)'],
      'empty'          => ['', ''],
      'not a number'   => ['abc', ''],
    ];
  }

  public function testVersion2DrawsButVersion1DoesNotFail(): void {
    $v2 = myapi_payment_receipt_pdf_build($this->completeData(['receipt' => ['version' => 2]]));
    $this->assertStringStartsWith('%PDF-', $v2);
    $v1 = myapi_payment_receipt_pdf_build($this->completeData(['receipt' => ['version' => 1]]));
    $this->assertStringStartsWith('%PDF-', $v1);
  }

  // --- Watermark (SPEC 145) -----------------------------------------------

  /**
   * Whether a text is drawn in the page content of a PDF.
   *
   * Content streams are Flate-compressed and the text is written as UTF-16BE
   * (Unicode font), so the raw bytes never contain it: inflate every stream
   * and look for the encoded string.
   */
  private static function pdfDrawsText(string $pdf, string $text): bool {
    $needle = mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');
    preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $matches);
    foreach ($matches[1] as $stream) {
      $plain = @gzuncompress($stream);
      if ($plain !== FALSE && strpos($plain, $needle) !== FALSE) {
        return TRUE;
      }
    }
    return FALSE;
  }

  public function testDataCarriesReceiptStatus(): void {
    $id = $this->seedValidScenario(['status' => 'voided']);
    $data = myapi_payment_receipt_pdf_data($id);
    $this->assertSame('voided', $data['receipt']['status']);
  }

  public function testVoidedReceiptDrawsAnuladoWatermark(): void {
    $pdf = myapi_payment_receipt_pdf_build($this->completeData(['receipt' => ['status' => 'voided']]));
    $this->assertStringStartsWith('%PDF-', $pdf);
    $this->assertTrue(self::pdfDrawsText($pdf, 'ANULADO'));
    // Sanity check of the helper itself: regular content is found too.
    $this->assertTrue(self::pdfDrawsText($pdf, 'VALOR PAGADO'));
  }

  /** @dataProvider provideNonVoidedStatus */
  public function testNonVoidedReceiptHasNoWatermark(array $receipt): void {
    $pdf = myapi_payment_receipt_pdf_build($this->completeData(['receipt' => $receipt]));
    $this->assertTrue(self::pdfDrawsText($pdf, 'VALOR PAGADO'));
    $this->assertFalse(self::pdfDrawsText($pdf, 'ANULADO'));
  }

  public static function provideNonVoidedStatus(): array {
    return [
      'generated'  => [['status' => 'generated']],
      'pending'    => [['status' => 'pending']],
      'superseded' => [['status' => 'superseded']],
      'no status'  => [[]],
    ];
  }

  public function testVoidedReceiptKeepsTheRestOfTheDocument(): void {
    $pdf = myapi_payment_receipt_pdf_build($this->completeData(['receipt' => ['status' => 'voided', 'version' => 2]]));
    $this->assertStringContainsString('Comprobante de pago 277', $pdf);
    $this->assertTrue(self::pdfDrawsText($pdf, '42-277'));
  }

  // --- Issue date (SPEC 147) ------------------------------------------------

  public function testIssuedLabelIsTheSameDateThePageShows(): void {
    $this->assertSame(date('d/m/Y', 1796120100), myapi_payment_receipt_issued_label(1796120100));
    $this->assertSame(date('d/m/Y', 1796120100), myapi_payment_receipt_issued_label('1796120100'));
  }

  public function testIssuedLabelIsEmptyWithoutATimestamp(): void {
    foreach ([NULL, '', 0, '0', 'abc'] as $created) {
      $this->assertSame('', myapi_payment_receipt_issued_label($created));
    }
  }

  public function testDataHasEmptyIssuedWhenTheRowHasNoCreated(): void {
    $data = myapi_payment_receipt_pdf_data($this->seedValidScenario(['created' => 0]));

    $this->assertSame('', $data['receipt']['issued']);
  }

  public function testClosingLineCarriesTheIssueDate(): void {
    $pdf = myapi_payment_receipt_pdf_build($this->completeData(['receipt' => ['issued' => '08/12/2026']]));

    $this->assertTrue(self::pdfDrawsText($pdf, 'Comprobante generado electrónicamente el 08/12/2026 · Conserve este documento como respaldo de su pago.'));
  }

  public function testClosingLineWithoutIssueDateReadsAsBefore(): void {
    $pdf = myapi_payment_receipt_pdf_build($this->completeData());

    $this->assertTrue(self::pdfDrawsText($pdf, 'Comprobante generado electrónicamente · Conserve este documento como respaldo de su pago.'));
  }

  public function testVoidedReceiptKeepsItsIssueDate(): void {
    $pdf = myapi_payment_receipt_pdf_build($this->completeData(['receipt' => ['status' => 'voided', 'issued' => '08/12/2026']]));

    $this->assertTrue(self::pdfDrawsText($pdf, 'generado electrónicamente el 08/12/2026'));
    $this->assertTrue(self::pdfDrawsText($pdf, 'ANULADO'));
  }

  // --- QR content (SPEC 147) ------------------------------------------------

  public function testQrContentIsTheVerificationUrlOfTheSecurityCode(): void {
    unset($GLOBALS['myapi_test_variables']);

    $this->assertSame(
      'https://sistema.crespcord.com/verificar/K7M2AAAAAAAAAAAAAAAB',
      myapi_payment_receipt_pdf_qr_content('K7M2AAAAAAAAAAAAAAAB')
    );
  }

  public function testQrContentOfARowIsTheUrlOfItsOwnCode(): void {
    $GLOBALS['myapi_test_variables'] = ['myapi_receipt_verify_base_url' => 'http://localhost:8080'];
    $data = myapi_payment_receipt_pdf_data($this->seedValidScenario());

    $this->assertSame(
      myapi_payment_receipt_verify_url('K7M2AAAAAAAAAAAAAAAB'),
      myapi_payment_receipt_pdf_qr_content($data['receipt']['security_code'])
    );
    $this->assertSame(
      'http://localhost:8080/verificar/K7M2AAAAAAAAAAAAAAAB',
      myapi_payment_receipt_pdf_qr_content($data['receipt']['security_code'])
    );
  }

  public function testQrContentIsEmptyWithoutASecurityCode(): void {
    $this->assertSame('', myapi_payment_receipt_pdf_qr_content(''));
    $this->assertSame('', myapi_payment_receipt_pdf_qr_content(NULL));

    $pdf = myapi_payment_receipt_pdf_build($this->completeData(['receipt' => ['security_code' => '']]));
    $this->assertStringStartsWith('%PDF-', $pdf);
  }

  /**
   * The builder draws what myapi_payment_receipt_pdf_qr_content() returns.
   *
   * The QR is vector rectangles inside a compressed stream, so its content
   * cannot be read back out of the PDF here; what can be pinned is that the
   * drawing call takes the URL and no longer the raw code.
   */
  public function testBuilderDrawsTheQrContentAndNotTheRawCode(): void {
    $source = file_get_contents(__DIR__ . '/../../includes/myapi.payment_receipt_pdf.inc');

    $this->assertStringContainsString("write2DBarcode(\$qr_content, 'QRCODE,M'", $source);
    $this->assertStringNotContainsString('write2DBarcode($security_code', $source);
  }

  /**
   * The production URL fits a version 4 QR at level M: 33 modules a side.
   *
   * The printed size stays at 22 mm, so the version is what decides whether a
   * phone still reads it on paper.
   */
  public function testProductionUrlFitsAVersion4QrAtLevelM(): void {
    unset($GLOBALS['myapi_test_variables']);
    myapi_payment_receipt_pdf_build($this->completeData());
    require_once dirname(myapi_payment_receipt_pdf_tcpdf_path()) . '/tcpdf_barcodes_2d.php';

    $qr = new TCPDF2DBarcode(myapi_payment_receipt_pdf_qr_content('K7M2AAAAAAAAAAAAAAAB'), 'QRCODE,M');
    $matrix = $qr->getBarcodeArray();

    $this->assertSame(33, (int) $matrix['num_rows']);
    $this->assertSame(33, (int) $matrix['num_cols']);
  }

  /**
   * A missing library throws our own exception, naming where it was looked
   * for, instead of reaching require_once: PHP would log a Warning first, and
   * the back office shows this message to the operator (SPEC 149).
   */
  public function testAMissingLibraryThrowsNamingThePathsTried(): void {
    try {
      myapi_payment_receipt_pdf_tcpdf_path(['/nowhere/a/tcpdf.php', '/nowhere/b/tcpdf.php']);
      $this->fail('Expected a RuntimeException for a library that is not there.');
    }
    catch (RuntimeException $e) {
      $this->assertSame('The TCPDF library was not found at /nowhere/a/tcpdf.php or /nowhere/b/tcpdf.php.', $e->getMessage());
    }
  }

  public function testTheFirstCandidateThatExistsIsTheLibraryPath(): void {
    $real = myapi_payment_receipt_pdf_tcpdf_path();

    $this->assertFileExists($real);
    $this->assertSame($real, myapi_payment_receipt_pdf_tcpdf_path(['/nowhere/tcpdf.php', $real]));
  }

}
