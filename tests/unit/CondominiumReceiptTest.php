<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/myapi.condominium_receipt.inc';

/**
 * Unit tests for the condominium receipt data helpers (SPEC 151).
 *
 * What is pinned here: which of the four receipt data a condominium lacks
 * (the logo judged by the same function the PDF uses), the last receipt
 * number in the PDF's six-digit format, and the three notice texts, with the
 * condominium name escaped and linked only when the operator may edit it.
 *
 * node_access() is a fixture, so nothing here proves who may edit a
 * condominium; only that the link follows that answer.
 */
class CondominiumReceiptTest extends TestCase {

  /**
   * Temporary files to remove after each test.
   *
   * @var string[]
   */
  private $tmp = [];

  protected function setUp(): void {
    myapi_test_db_seed();
    myapi_test_file_seed();
    myapi_test_db_fail_reads();
    $GLOBALS['myapi_test_realpath_map'] = [];
    $GLOBALS['myapi_test_watchdog'] = [];
    unset($GLOBALS['myapi_test_node_access'], $GLOBALS['myapi_test_node_access_default']);
  }

  protected function tearDown(): void {
    foreach ($this->tmp as $path) {
      @unlink($path);
    }
    $this->tmp = [];

    myapi_test_db_seed();
    myapi_test_db_fail_reads();
    myapi_test_file_seed();
    $GLOBALS['myapi_test_watchdog'] = [];
    unset(
      $GLOBALS['myapi_test_realpath_map'],
      $GLOBALS['myapi_test_node_access'],
      $GLOBALS['myapi_test_node_access_default']
    );
  }

  /**
   * A condominium with the four data, a real PNG as logo.
   */
  private function completeCondominium(array $overrides = []) {
    $this->seedLogo(77, base64_decode(MYAPI_TEST_PNG_BASE64), '.png');

    return (object) ($overrides + [
      'nid'             => 10,
      'type'            => 'condominio',
      'title'           => 'Torres del Parque',
      'field_ruc'       => [LANGUAGE_NONE => [['value' => '1790012345001']]],
      'field_direccion' => [LANGUAGE_NONE => [['value' => 'Av. Amazonas N34-120']]],
      'field_telefono'  => [LANGUAGE_NONE => [['value' => '022345678']]],
      'field_logo'      => [LANGUAGE_NONE => [['fid' => 77]]],
    ]);
  }

  /**
   * Writes a file and seeds it as the managed file $fid.
   */
  private function seedLogo($fid, $bytes, $extension) {
    $path = tempnam(sys_get_temp_dir(), 'myapi_logo') . $extension;
    file_put_contents($path, $bytes);
    $this->tmp[] = $path;
    $this->tmp[] = substr($path, 0, -strlen($extension));

    myapi_test_file_seed([$fid => ['fid' => $fid, 'uri' => $path]]);
  }

  // --- Missing data --------------------------------------------------------

  public function testCompleteCondominiumHasNothingMissing(): void {
    $this->assertSame([], myapi_condominium_receipt_missing($this->completeCondominium()));
  }

  public function testWhitespaceOnlyRucIsMissing(): void {
    $condominium = $this->completeCondominium([
      'field_ruc' => [LANGUAGE_NONE => [['value' => "  \t "]]],
    ]);

    $this->assertSame(['ruc'], myapi_condominium_receipt_missing($condominium));
  }

  public function testEmptyAddressAndPhoneAreMissing(): void {
    $condominium = $this->completeCondominium([
      'field_direccion' => [LANGUAGE_NONE => [['value' => '']]],
      'field_telefono'  => [],
    ]);

    $this->assertSame(['address', 'phone'], myapi_condominium_receipt_missing($condominium));
  }

  public function testCondominiumWithoutAnyFieldLacksTheFourInOrder(): void {
    $condominium = (object) ['nid' => 11, 'type' => 'condominio', 'title' => 'Vacío'];

    $this->assertSame(['ruc', 'address', 'phone', 'logo'], myapi_condominium_receipt_missing($condominium));
  }

  public function testLogoThatIsNotPngOrJpegIsMissing(): void {
    $condominium = $this->completeCondominium();
    $this->seedLogo(77, 'this is not an image', '.txt');

    $this->assertSame(['logo'], myapi_condominium_receipt_missing($condominium));
  }

  public function testLogoWhoseFileDoesNotExistIsMissing(): void {
    $condominium = $this->completeCondominium();
    myapi_test_file_seed([77 => ['fid' => 77, 'uri' => sys_get_temp_dir() . '/myapi-does-not-exist.png']]);

    $this->assertSame(['logo'], myapi_condominium_receipt_missing($condominium));
  }

  public function testLogoIsJudgedByThePdfFunction(): void {
    $condominium = $this->completeCondominium();
    $this->assertNotNull(myapi_payment_receipt_pdf_logo_path($condominium));
    $this->assertNotContains('logo', myapi_condominium_receipt_missing($condominium));

    $this->seedLogo(77, 'this is not an image', '.txt');
    $this->assertNull(myapi_payment_receipt_pdf_logo_path($condominium));
    $this->assertContains('logo', myapi_condominium_receipt_missing($condominium));
  }

  public function testMissingTextListsTheLabelsInOrder(): void {
    $this->assertSame('RUC / Cédula, Logo', myapi_condominium_receipt_missing_text(['ruc', 'logo']));
    $this->assertSame(
      'RUC / Cédula, Dirección, Teléfono, Logo',
      myapi_condominium_receipt_missing_text(['ruc', 'address', 'phone', 'logo'])
    );
    $this->assertSame('', myapi_condominium_receipt_missing_text([]));
  }

  // --- Last number ---------------------------------------------------------

  public function testLastNumberUsesTheSixDigitFormatOfThePdf(): void {
    myapi_test_db_seed(['myapi_receipt_sequences' => [
      ['condominium_nid' => 10, 'last_number' => 26, 'changed' => 1],
      ['condominium_nid' => 12, 'last_number' => 1234567, 'changed' => 1],
    ]]);

    $this->assertSame('000026', myapi_condominium_receipt_last_number(10));
    $this->assertSame(myapi_payment_receipt_number_label(26), myapi_condominium_receipt_last_number(10));
    $this->assertSame('1234567', myapi_condominium_receipt_last_number(12));
  }

  public function testLastNumberIsNullWithoutCounterRow(): void {
    myapi_test_db_seed(['myapi_receipt_sequences' => [
      ['condominium_nid' => 10, 'last_number' => 26, 'changed' => 1],
    ]]);

    $this->assertNull(myapi_condominium_receipt_last_number(11));
  }

  public function testLastNumberText(): void {
    $this->assertSame(
      'Último comprobante emitido: 000026',
      myapi_condominium_receipt_last_number_text('000026')
    );
    $this->assertSame(
      'Este condominio todavía no ha emitido comprobantes. El primero llevará el número inicial indicado abajo.',
      myapi_condominium_receipt_last_number_text(NULL)
    );
  }

  // --- Notices -------------------------------------------------------------

  public function testFormNotice(): void {
    $this->assertSame(
      'Los comprobantes de este condominio saldrán sin: RUC / Cédula, Logo. Complete esos datos en este formulario.',
      myapi_condominium_receipt_form_notice(['ruc', 'logo'])
    );
    $this->assertSame('', myapi_condominium_receipt_form_notice([]));
  }

  public function testPaymentNoticeLinksTheCondominiumWhenEditable(): void {
    $condominium = (object) ['nid' => 10, 'title' => 'Torres del Parque'];
    $GLOBALS['myapi_test_node_access']['update:10'] = TRUE;

    $this->assertSame(
      'El comprobante de este pago saldrá sin: RUC / Cédula, Logo. Son datos del condominio <a href="/node/10/edit">Torres del Parque</a>.',
      myapi_condominium_receipt_payment_notice($condominium, ['ruc', 'logo'])
    );
  }

  public function testPaymentNoticeHasNoLinkWithoutEditPermission(): void {
    $condominium = (object) ['nid' => 10, 'title' => 'Torres del Parque'];
    $GLOBALS['myapi_test_node_access']['update:10'] = FALSE;

    $notice = myapi_condominium_receipt_payment_notice($condominium, ['phone']);

    $this->assertSame(
      'El comprobante de este pago saldrá sin: Teléfono. Son datos del condominio Torres del Parque.',
      $notice
    );
    $this->assertStringNotContainsString('<a ', $notice);
  }

  public function testPaymentNoticeIsEmptyWhenNothingIsMissing(): void {
    $condominium = (object) ['nid' => 10, 'title' => 'Torres del Parque'];

    $this->assertSame('', myapi_condominium_receipt_payment_notice($condominium, []));
  }

  public function testListLine(): void {
    $condominium = (object) ['nid' => 10, 'title' => 'Torres del Parque'];
    $GLOBALS['myapi_test_node_access']['update:10'] = TRUE;

    $this->assertSame(
      '<a href="/node/10/edit">Torres del Parque</a>: Dirección, Logo',
      myapi_condominium_receipt_list_line($condominium, ['address', 'logo'])
    );
    $this->assertSame('', myapi_condominium_receipt_list_line($condominium, []));
  }

  /**
   * @dataProvider editPermissions
   */
  public function testCondominiumNameIsEscaped(bool $editable): void {
    $condominium = (object) ['nid' => 10, 'title' => 'Torres <script>alert(1)</script> & Cía'];
    $GLOBALS['myapi_test_node_access']['update:10'] = $editable;

    foreach ([
      myapi_condominium_receipt_name($condominium),
      myapi_condominium_receipt_payment_notice($condominium, ['logo']),
      myapi_condominium_receipt_list_line($condominium, ['logo']),
    ] as $html) {
      $this->assertStringNotContainsString('<script>', $html);
      $this->assertStringContainsString('Torres &lt;script&gt;alert(1)&lt;/script&gt; &amp; Cía', $html);
    }
  }

  // --- Condominium form ----------------------------------------------------

  /**
   * The slice of the 'condominio' node form the alter touches.
   */
  private function condominiumForm($node): array {
    return [
      '#node' => $node,
      'field_receipt_start_number' => [
        '#weight'   => 7,
        '#language' => LANGUAGE_NONE,
        LANGUAGE_NONE => [
          0 => ['value' => ['#type' => 'textfield', '#description' => 'Solo se aplica al emitir el primer comprobante.']],
        ],
      ],
    ];
  }

  public function testNewCondominiumFormHasNoBlock(): void {
    $form = $this->condominiumForm((object) ['type' => 'condominio']);
    $before = $form;

    myapi_condominium_receipt_form_alter($form);

    $this->assertSame($before, $form);
  }

  public function testFormWithCounterShowsLastNumberAndDisablesStartNumber(): void {
    myapi_test_db_seed(['myapi_receipt_sequences' => [
      ['condominium_nid' => 10, 'last_number' => 26, 'changed' => 1],
    ]]);
    $form = $this->condominiumForm($this->completeCondominium());

    myapi_condominium_receipt_form_alter($form);

    $block = $form['myapi_condominium_receipt'];
    $this->assertSame('fieldset', $block['#type']);
    $this->assertSame('Comprobantes de pago', $block['#title']);
    $this->assertLessThan(7, $block['#weight']);
    $this->assertStringContainsString('Último comprobante emitido: 000026', $block['last_number']['#markup']);
    $this->assertArrayNotHasKey('missing', $block);

    $this->assertTrue($form['field_receipt_start_number']['#disabled']);
    $this->assertSame(
      'Ya no se puede cambiar: el condominio ya emitió comprobantes.',
      $form['field_receipt_start_number'][LANGUAGE_NONE][0]['value']['#description']
    );
  }

  public function testFormWithoutCounterKeepsStartNumberEditable(): void {
    $form = $this->condominiumForm($this->completeCondominium());

    myapi_condominium_receipt_form_alter($form);

    $this->assertStringContainsString(
      'Este condominio todavía no ha emitido comprobantes. El primero llevará el número inicial indicado abajo.',
      $form['myapi_condominium_receipt']['last_number']['#markup']
    );
    $this->assertArrayNotHasKey('#disabled', $form['field_receipt_start_number']);
    $this->assertSame(
      'Solo se aplica al emitir el primer comprobante.',
      $form['field_receipt_start_number'][LANGUAGE_NONE][0]['value']['#description']
    );
  }

  public function testFormOfIncompleteCondominiumShowsTheNotice(): void {
    $node = $this->completeCondominium([
      'field_ruc'  => [LANGUAGE_NONE => [['value' => ' ']]],
      'field_logo' => [],
    ]);
    $form = $this->condominiumForm($node);

    myapi_condominium_receipt_form_alter($form);

    $this->assertStringContainsString(
      'Los comprobantes de este condominio saldrán sin: RUC / Cédula, Logo. Complete esos datos en este formulario.',
      $form['myapi_condominium_receipt']['missing']['#markup']
    );
  }

  public function testAFailureBuildingTheFormBlockIsLoggedAndTheFormGoesWithoutIt(): void {
    myapi_test_db_seed(['myapi_receipt_sequences' => [
      ['condominium_nid' => 10, 'last_number' => 26, 'changed' => 1],
    ]]);
    myapi_test_db_fail_reads('myapi_receipt_sequences');
    $form = $this->condominiumForm($this->completeCondominium());
    $before = $form;

    myapi_condominium_receipt_form_alter($form);

    $this->assertSame($before, $form, 'no block and the start number left alone');
    $this->assertStringContainsString(
      'Condominium receipt block failed for node 10',
      $GLOBALS['myapi_test_watchdog'][0]['text']
    );
  }

  public function testTheModuleWiresTheCondominiumForm(): void {
    require_once __DIR__ . '/../../myapi.module';
    $form = $this->condominiumForm($this->completeCondominium());
    $form_state = [];

    myapi_form_condominio_node_form_alter($form, $form_state, 'condominio_node_form');

    $this->assertSame('Comprobantes de pago', $form['myapi_condominium_receipt']['#title']);
  }

  public static function editPermissions(): array {
    return [
      'may edit'     => [TRUE],
      'may not edit' => [FALSE],
    ];
  }

}
