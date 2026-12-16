<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../myapi.module';
require_once __DIR__ . '/../../includes/myapi.payment_billing.inc';

/**
 * Unit tests for the billing block of the back office payment form (SPEC 144).
 *
 * The data side comes first: one {myapi_payment_billing_data} row per payment,
 * written only when the node carries the form's myapi_billing property, deleted
 * when the block arrives empty, and never touched once the payment has a
 * receipt.
 */
class PaymentBillingFormTest extends TestCase {

  const VALUES = [
    'first_name'      => 'Rosa',
    'last_name'       => 'Vera',
    'document_number' => '0102030405',
    'email'           => 'rosa@example.com',
    'address'         => 'Calle Larga 4-12',
    'phone'           => '0991234567',
  ];

  private $user;

  protected function setUp(): void {
    myapi_test_db_seed();
    myapi_test_db_fail_writes();
    myapi_test_db_fail_reads();
    $GLOBALS['myapi_test_db_writes'] = [];
    $GLOBALS['myapi_test_watchdog'] = [];
    $this->user = $GLOBALS['user'] ?? NULL;
    $GLOBALS['user'] = (object) ['uid' => 42, 'roles' => [2 => 'authenticated user']];
  }

  protected function tearDown(): void {
    myapi_test_db_seed();
    myapi_test_db_fail_writes();
    myapi_test_db_fail_reads();
    $GLOBALS['myapi_test_db_writes'] = [];
    $GLOBALS['myapi_test_watchdog'] = [];
    $GLOBALS['myapi_test_form_errors'] = [];
    $GLOBALS['user'] = $this->user;
  }

  private function node(array $billing = NULL, $nid = 500) {
    $node = (object) ['nid' => $nid, 'type' => 'pagos'];
    if ($billing !== NULL) {
      $node->myapi_billing = $billing;
    }
    return $node;
  }

  private function emptyBlock() {
    return array_fill_keys(array_keys(self::VALUES), '');
  }

  private function rows() {
    return array_map(function ($row) {
      return (array) $row;
    }, $GLOBALS['myapi_test_db']['myapi_payment_billing_data'] ?? []);
  }

  private function storedRow(array $values, $nid = 500, $uid = 7, $created = 1000) {
    return ['payment_nid' => $nid] + $values + ['uid' => $uid, 'created' => $created, 'changed' => $created];
  }

  public function testLoadAnswersNullWithoutARow() {
    $this->assertNull(myapi_payment_billing_load(500));
  }

  public function testLoadAnswersTheSixKeysOfTheRow() {
    myapi_test_db_seed(['myapi_payment_billing_data' => [$this->storedRow(self::VALUES)]]);

    $this->assertSame(self::VALUES, myapi_payment_billing_load(500));
  }

  public function testAnUnreadableTableIsNoRowAndTheFormStillBuilds() {
    myapi_test_db_seed(['myapi_payment_billing_data' => [$this->storedRow(self::VALUES)]]);
    myapi_test_db_fail_reads('myapi_payment_billing_data');

    $this->assertNull(myapi_payment_billing_load(500));
    $this->assertStringContainsString('read failed for payment 500', $GLOBALS['myapi_test_watchdog'][0]['text']);

    $form = $this->buildForm($this->node());
    $this->assertSame($this->emptyBlock(), $this->blockValues($form));
  }

  public function testABlankOnlyBlockDeletesTheRowLikeAnEmptyOne() {
    myapi_test_db_seed(['myapi_payment_billing_data' => [$this->storedRow(self::VALUES)]]);

    myapi_payment_billing_save_from_node($this->node(array_fill_keys(array_keys(self::VALUES), " \t ")));

    $this->assertNull(myapi_payment_billing_load(500));
  }

  public function testSavingTheSixValuesCreatesTheTrimmedRowWithTheOperator() {
    $padded = array_map(function ($value) {
      return "  $value \t";
    }, self::VALUES);

    myapi_payment_billing_save_from_node($this->node($padded));

    $rows = $this->rows();
    $this->assertCount(1, $rows);
    $this->assertSame(500, $rows[0]['payment_nid']);
    $this->assertSame(42, $rows[0]['uid']);
    $this->assertSame(REQUEST_TIME, $rows[0]['created']);
    $this->assertSame(REQUEST_TIME, $rows[0]['changed']);
    $this->assertSame(self::VALUES, myapi_payment_billing_load(500));
  }

  public function testSavingAgainReplacesTheRowAndKeepsItsCreationTime() {
    myapi_test_db_seed(['myapi_payment_billing_data' => [$this->storedRow(self::VALUES)]]);
    $changed = array_replace(self::VALUES, ['first_name' => 'María', 'email' => 'maria@example.com']);

    myapi_payment_billing_save_from_node($this->node($changed));

    $rows = $this->rows();
    $this->assertCount(1, $rows);
    $this->assertSame(1000, $rows[0]['created']);
    $this->assertSame(42, $rows[0]['uid']);
    $this->assertSame($changed, myapi_payment_billing_load(500));
  }

  public function testAnEmptyBlockDeletesThePreviousRow() {
    myapi_test_db_seed(['myapi_payment_billing_data' => [
      $this->storedRow(self::VALUES),
      $this->storedRow(self::VALUES, 501),
    ]]);

    myapi_payment_billing_save_from_node($this->node($this->emptyBlock()));

    $this->assertNull(myapi_payment_billing_load(500));
    $this->assertNotNull(myapi_payment_billing_load(501));
  }

  public function testAnEmptyBlockWithoutARowWritesNothingButADelete() {
    myapi_payment_billing_save_from_node($this->node($this->emptyBlock()));

    $this->assertSame([], $this->rows());
    $this->assertSame(['db_delete'], array_column(myapi_test_db_writes('myapi_payment_billing_data'), 'call'));
  }

  public function testANodeSaveWithoutThePropertyNeitherCreatesNorDeletes() {
    myapi_test_db_seed(['myapi_payment_billing_data' => [$this->storedRow(self::VALUES)]]);

    myapi_payment_billing_save_from_node($this->node());
    myapi_payment_billing_save_from_node($this->node(NULL, 501));

    $this->assertSame([], myapi_test_db_writes('myapi_payment_billing_data'));
    $this->assertSame(self::VALUES, myapi_payment_billing_load(500));
  }

  public function testANodeWithoutNidWritesNothing() {
    $node = $this->node(self::VALUES);
    unset($node->nid);

    myapi_payment_billing_save_from_node($node);

    $this->assertSame([], myapi_test_db_writes('myapi_payment_billing_data'));
  }

  public function testAHalfFilledBlockWritesNothing() {
    myapi_test_db_seed(['myapi_payment_billing_data' => [$this->storedRow(self::VALUES)]]);
    $half = array_replace(self::VALUES, ['phone' => '']);

    myapi_payment_billing_save_from_node($this->node($half));

    $this->assertSame([], myapi_test_db_writes('myapi_payment_billing_data'));
    $this->assertSame(self::VALUES, myapi_payment_billing_load(500));
  }

  public function testWithAReceiptDifferentValuesDoNotChangeTheRow() {
    myapi_test_db_seed([
      'myapi_payment_billing_data' => [$this->storedRow(self::VALUES)],
      'myapi_payment_receipts'     => [['id' => 3, 'payment_nid' => 500, 'status' => 'generated']],
    ]);

    myapi_payment_billing_save_from_node($this->node(array_replace(self::VALUES, ['first_name' => 'Otra'])));
    myapi_payment_billing_save_from_node($this->node($this->emptyBlock()));

    $this->assertSame([], myapi_test_db_writes('myapi_payment_billing_data'));
    $this->assertSame(self::VALUES, myapi_payment_billing_load(500));
  }

  public function testWithAReceiptOfAnyStatusNoRowIsCreated() {
    myapi_test_db_seed([
      'myapi_payment_receipts' => [['id' => 3, 'payment_nid' => 500, 'status' => 'voided']],
    ]);

    myapi_payment_billing_save_from_node($this->node(self::VALUES));

    $this->assertSame([], $this->rows());
  }

  public function testDeleteRemovesOnlyThatPaymentsRow() {
    myapi_test_db_seed(['myapi_payment_billing_data' => [
      $this->storedRow(self::VALUES),
      $this->storedRow(self::VALUES, 501),
    ]]);

    myapi_payment_billing_delete(500);

    $this->assertNull(myapi_payment_billing_load(500));
    $this->assertSame(self::VALUES, myapi_payment_billing_load(501));
  }

  public function testDeletingThePaymentDeletesTheRow() {
    require_once __DIR__ . '/../../myapi.module';
    myapi_test_db_seed(['myapi_payment_billing_data' => [
      $this->storedRow(self::VALUES),
      $this->storedRow(self::VALUES, 501),
    ]]);

    myapi_node_delete($this->node());

    $this->assertNull(myapi_payment_billing_load(500));
    $this->assertSame(self::VALUES, myapi_payment_billing_load(501));
  }

  public function testADeleteFailureIsLoggedAndSwallowed() {
    myapi_test_db_fail_writes('myapi_payment_billing_data');

    myapi_payment_billing_delete(500);

    $this->assertCount(1, $GLOBALS['myapi_test_watchdog']);
  }

  public function testAWriteFailureIsLoggedAndSwallowed() {
    myapi_test_db_fail_writes('myapi_payment_billing_data');

    myapi_payment_billing_save_from_node($this->node(self::VALUES));

    $this->assertCount(1, $GLOBALS['myapi_test_watchdog']);
    $this->assertStringContainsString('500', $GLOBALS['myapi_test_watchdog'][0]['text']);
  }

  /* -------------------------------------------------------------------------
   * The block of the node form.
   * ---------------------------------------------------------------------- */

  private function buildForm($node) {
    $form = ['#node' => $node];
    $form_state = [];
    myapi_payment_billing_form_alter($form, $form_state);
    return $form;
  }

  private function blockValues(array $form) {
    $values = [];
    foreach (array_keys(self::VALUES) as $key) {
      $values[$key] = $form['myapi_billing'][$key]['#default_value'];
    }
    return $values;
  }

  private function assertEditable(array $form) {
    foreach (array_keys(self::VALUES) as $key) {
      $this->assertFalse($form['myapi_billing'][$key]['#disabled'], "$key is editable");
    }
  }

  public function testTheAddFormHasTheEmptyEditableBlock() {
    $form = $this->buildForm((object) ['type' => 'pagos']);

    $this->assertSame('fieldset', $form['myapi_billing']['#type']);
    $this->assertTrue($form['myapi_billing']['#tree']);
    $this->assertSame(array_merge(array_keys(self::VALUES), ['prefill', 'prefill_message']), array_values(array_filter(array_keys($form['myapi_billing']), function ($key) {
      return $key[0] !== '#';
    })));
    $this->assertSame($this->emptyBlock(), $this->blockValues($form));
    $this->assertEditable($form);
    $this->assertSame([], myapi_test_db_queries(), 'a new payment reads nothing');
  }

  public function testAPaymentWithoutReceiptShowsItsRowEditable() {
    myapi_test_db_seed(['myapi_payment_billing_data' => [$this->storedRow(self::VALUES)]]);

    $form = $this->buildForm($this->node());

    $this->assertSame(self::VALUES, $this->blockValues($form));
    $this->assertEditable($form);
  }

  public function testAPaymentWithoutReceiptNorRowShowsAnEmptyEditableBlock() {
    $form = $this->buildForm($this->node());

    $this->assertSame($this->emptyBlock(), $this->blockValues($form));
    $this->assertEditable($form);
  }

  public function testACorruptSnapshotShowsAnEmptyDisabledBlock() {
    myapi_test_db_seed([
      'myapi_payment_receipts' => [
        ['id' => 3, 'payment_nid' => 500, 'version' => 1, 'status' => 'generated', 'billing_snapshot' => '{not json'],
      ],
    ]);

    $form = $this->buildForm($this->node());

    $this->assertSame($this->emptyBlock(), $this->blockValues($form));
    $this->assertTrue($form['myapi_billing']['first_name']['#disabled'], 'still locked: the payment has a receipt');
    $this->assertArrayNotHasKey('prefill', $form['myapi_billing']);
  }

  public function testAPaymentWithReceiptShowsTheSnapshotDisabled() {
    $snapshot = array_replace(self::VALUES, ['address' => '']);
    myapi_test_db_seed([
      'myapi_payment_billing_data' => [$this->storedRow(array_replace(self::VALUES, ['first_name' => 'Row']))],
      'myapi_payment_receipts'     => [
        ['id' => 3, 'payment_nid' => 500, 'version' => 1, 'status' => 'voided', 'billing_snapshot' => json_encode($snapshot)],
      ],
    ]);

    $form = $this->buildForm($this->node());

    $this->assertSame($snapshot, $this->blockValues($form), 'the receipt snapshot, not the row');
    foreach (array_keys(self::VALUES) as $key) {
      $this->assertTrue($form['myapi_billing'][$key]['#disabled'], "$key is disabled");
    }
    $this->assertStringContainsString('ya tiene comprobante', $form['myapi_billing']['#description']);
  }

  /* -------------------------------------------------------------------------
   * The "Ver comprobante" link (SPEC 146).
   * ---------------------------------------------------------------------- */

  /**
   * A payment voided and re-issued: two rows, the current one is the v2.
   */
  private function seedTwoVersions() {
    myapi_test_db_seed([
      'myapi_payment_receipts' => [
        ['id' => 3, 'payment_nid' => 500, 'version' => 1, 'status' => 'voided', 'billing_snapshot' => json_encode(self::VALUES)],
        ['id' => 9, 'payment_nid' => 500, 'version' => 2, 'status' => 'generated', 'billing_snapshot' => json_encode(self::VALUES)],
        ['id' => 12, 'payment_nid' => 501, 'version' => 1, 'status' => 'generated', 'billing_snapshot' => json_encode(self::VALUES)],
      ],
    ]);
  }

  /**
   * With a receipt and access to the receipts list, the block links to the
   * detail of the highest version.
   */
  public function testTheBlockLinksToTheCurrentReceiptForTheBackOffice() {
    foreach ([[3 => 'backend'], [4 => 'administrator']] as $roles) {
      $this->seedTwoVersions();
      $GLOBALS['user'] = (object) ['uid' => 42, 'roles' => [2 => 'authenticated user'] + $roles];

      $form = $this->buildForm($this->node());

      $this->assertSame(
        '<p><a href="/admin/content/payment-receipts/9">Ver comprobante</a></p>',
        $form['myapi_billing']['receipt_link']['#markup']
      );
      $this->assertTrue($form['myapi_billing']['first_name']['#disabled'], 'the block stays locked');
    }

    $this->seedTwoVersions();
    $GLOBALS['user'] = (object) ['uid' => 1, 'roles' => [2 => 'authenticated user']];
    $this->assertArrayHasKey('receipt_link', $this->buildForm($this->node())['myapi_billing'], 'uid 1');
  }

  /**
   * Without access to the list there is no link: it would end in a 403. The
   * 'administrador edificio' edits payments but is out of the list (SPEC 146,
   * decision 2).
   */
  public function testTheBlockHasNoLinkWithoutAccessToTheList() {
    foreach ([[], [5 => 'administrador edificio']] as $roles) {
      $this->seedTwoVersions();
      $GLOBALS['user'] = (object) ['uid' => 42, 'roles' => [2 => 'authenticated user'] + $roles];

      $form = $this->buildForm($this->node());

      $this->assertArrayNotHasKey('receipt_link', $form['myapi_billing']);
      $this->assertTrue($form['myapi_billing']['first_name']['#disabled']);
    }
  }

  /**
   * Without a receipt there is nothing to link to, whoever is looking.
   */
  public function testTheBlockHasNoLinkWithoutAReceipt() {
    $GLOBALS['user'] = (object) ['uid' => 42, 'roles' => [2 => 'authenticated user', 3 => 'backend']];

    $this->assertArrayNotHasKey('receipt_link', $this->buildForm($this->node())['myapi_billing']);
    $this->assertArrayNotHasKey('receipt_link', $this->buildForm((object) ['type' => 'pagos'])['myapi_billing']);
  }

  /* -------------------------------------------------------------------------
   * The preview of the receipt's data (SPEC 148).
   * ---------------------------------------------------------------------- */

  private function appPayment() {
    $node = $this->node();
    $node->uid = 15;
    $node->field_vivienda = [LANGUAGE_NONE => [['target_id' => 700]]];
    return $node;
  }

  private function seedPayer() {
    $GLOBALS['myapi_test_users'] = [
      15 => ['uid' => 15, 'mail' => 'ana@example.com', 'status' => 1, 'roles' => [2 => 'authenticated user']],
    ];
    $GLOBALS['myapi_test_profile_fields'] = ['first_name' => 'Ana', 'last_name' => 'Muñoz', 'dni' => '0102030405', 'phone' => '0999999999'];
  }

  private function clearPayer() {
    unset($GLOBALS['myapi_test_users'], $GLOBALS['myapi_test_profile_fields']);
  }

  public function testAnAppPaymentLoadsThePayersBillingDataOfTheUnitIntoTheInputs() {
    $this->seedPayer();
    myapi_test_db_seed([
      'myapi_receipt_billing_data' => [
        ['id' => 7, 'uid' => 15, 'unit_nid' => 700, 'status' => 'active'] + self::VALUES,
        ['id' => 8, 'uid' => 15, 'unit_nid' => 701, 'status' => 'active'] + array_replace(self::VALUES, ['first_name' => 'Other']),
      ],
    ]);

    $form = $this->buildForm($this->appPayment());
    $this->clearPayer();

    $this->assertSame(self::VALUES, $this->blockValues($form));
    $this->assertEditable($form);
    $this->assertSame('value', $form['myapi_billing']['prefilled']['#type']);
    $this->assertSame(self::VALUES, $form['myapi_billing']['prefilled']['#value']);
    $this->assertStringContainsString('registró en la app', $form['myapi_billing']['prefilled_note']['#markup']);
    $this->assertArrayNotHasKey('preview', $form['myapi_billing']);
    $this->assertArrayHasKey('prefill', $form['myapi_billing']);
    $this->assertSame([], $GLOBALS['myapi_test_db_writes'], 'opening the form stores nothing');
  }

  public function testTheLoadedDataSentBackUnchangedIsNeitherValidatedNorStored() {
    // A profile-like copy with no address would fail "all or nothing".
    $loaded = array_replace(self::VALUES, ['address' => '']);
    $billing = $loaded + ['prefilled' => $loaded];

    $this->assertSame([], $this->validate($billing, 500));
    myapi_payment_billing_save_from_node($this->node($billing));

    $this->assertSame([], $this->rows());
    $this->assertSame([], $GLOBALS['myapi_test_db_writes']);
  }

  public function testTheLoadedDataChangedByTheOperatorIsValidatedAndStored() {
    $changed = array_replace(self::VALUES, ['first_name' => 'María']);
    $billing = $changed + ['prefilled' => self::VALUES];

    $this->assertSame([], $this->validate($billing, 500));
    $this->assertArrayHasKey('myapi_billing][address', $this->validate(array_replace($billing, ['address' => '']), 500));
    myapi_payment_billing_save_from_node($this->node($billing));

    $this->assertSame($changed, myapi_payment_billing_load(500));
  }

  public function testTheLoadedDataEmptiedByTheOperatorStoresNoRow() {
    myapi_payment_billing_save_from_node($this->node($this->emptyBlock() + ['prefilled' => self::VALUES]));

    $this->assertSame([], $this->rows());
  }

  public function testWithoutBillingDataTheInputsStayEmptyAndTheProfileIsPreviewed() {
    $this->seedPayer();

    $form = $this->buildForm($this->appPayment());
    $this->clearPayer();

    $this->assertSame($this->emptyBlock(), $this->blockValues($form));
    $this->assertArrayNotHasKey('prefilled', $form['myapi_billing']);
    $this->assertStringContainsString('perfil', $form['myapi_billing']['preview']['#markup']);
  }

  public function testWithoutBillingDataThePreviewIsTheProfile() {
    $this->seedPayer();

    $preview = myapi_payment_billing_preview($this->appPayment());
    $this->clearPayer();

    $this->assertSame('profile', $preview['source']);
    $this->assertSame([
      'first_name'      => 'Ana',
      'last_name'       => 'Muñoz',
      'document_number' => '0102030405',
      'email'           => 'ana@example.com',
      'address'         => '',
      'phone'           => '0999999999',
    ], $preview['values']);
    $markup = myapi_payment_billing_preview_markup($preview);
    $this->assertStringContainsString('perfil', $markup);
    $this->assertStringContainsString('<strong>Dirección:</strong> —', $markup);
  }

  public function testThePreviewEscapesItsValues() {
    $markup = myapi_payment_billing_preview_markup([
      'source' => 'unit',
      'values' => array_replace(self::VALUES, ['address' => '<script>x</script>']),
    ]);

    $this->assertStringNotContainsString('<script>', $markup);
    $this->assertStringContainsString('&lt;script&gt;', $markup);
  }

  public function testNothingIsLoadedWithAnOperatorRowAReceiptOrANewPayment() {
    $this->seedPayer();
    myapi_test_db_seed(['myapi_payment_billing_data' => [$this->storedRow(self::VALUES)]]);
    $with_row = $this->buildForm($this->appPayment());

    myapi_test_db_seed([
      'myapi_payment_receipts' => [
        ['id' => 3, 'payment_nid' => 500, 'version' => 1, 'status' => 'generated', 'billing_snapshot' => json_encode(self::VALUES)],
      ],
    ]);
    $with_receipt = $this->buildForm($this->appPayment());

    myapi_test_db_seed();
    $new = $this->buildForm((object) ['type' => 'pagos', 'uid' => 15]);
    $this->clearPayer();

    foreach ([$with_row, $with_receipt, $new] as $form) {
      $this->assertArrayNotHasKey('preview', $form['myapi_billing']);
      $this->assertArrayNotHasKey('prefilled', $form['myapi_billing']);
    }
  }

  public function testNoPreviewWithoutAUnitOrWithNothingToShow() {
    $this->assertArrayNotHasKey('preview', $this->buildForm($this->node())['myapi_billing'], 'no unit');

    $GLOBALS['myapi_test_users'] = [];
    $form = $this->buildForm($this->appPayment());
    $this->clearPayer();

    $this->assertArrayNotHasKey('preview', $form['myapi_billing'], 'six empty values');
  }

  /* -------------------------------------------------------------------------
   * The notice about the condominium's receipt data (SPEC 151).
   * ---------------------------------------------------------------------- */

  /**
   * Unit 700 in condominium 12, which has RUC, address and phone but no logo.
   */
  private function seedCondominium(array $overrides = []) {
    myapi_test_node_seed([
      700 => ['nid' => 700, 'type' => 'vivienda', 'field_condominio' => [LANGUAGE_NONE => [['target_id' => 12]]]],
      12  => $overrides + [
        'nid'             => 12,
        'type'            => 'condominio',
        'title'           => 'Torres <b>del</b> Parque',
        'field_ruc'       => [LANGUAGE_NONE => [['value' => '1790012345001']]],
        'field_direccion' => [LANGUAGE_NONE => [['value' => 'Av. Amazonas N34-120']]],
        'field_telefono'  => [LANGUAGE_NONE => [['value' => '022345678']]],
      ],
    ]);
  }

  private function clearCondominium() {
    myapi_test_node_seed();
    myapi_test_file_seed();
    unset($GLOBALS['myapi_test_node_access']);
  }

  public function testAPaymentOfAnIncompleteCondominiumShowsTheNotice() {
    $this->seedCondominium(['field_ruc' => [LANGUAGE_NONE => [['value' => '  ']]]]);
    $GLOBALS['myapi_test_node_access']['update:12'] = TRUE;

    $form = $this->buildForm($this->appPayment());
    $this->clearCondominium();

    $this->assertSame(
      '<p class="myapi-billing-condominium-notice"><strong>El comprobante de este pago saldrá sin: RUC / Cédula, Logo.'
      . ' Son datos del condominio <a href="/node/12/edit">Torres &lt;b&gt;del&lt;/b&gt; Parque</a>.</strong></p>',
      $form['myapi_billing']['condominium_notice']['#markup']
    );
    $this->assertEditable($form);
    $this->assertArrayHasKey('prefill', $form['myapi_billing']);
  }

  public function testTheNoticeHasNoLinkWithoutEditPermission() {
    $this->seedCondominium();
    $GLOBALS['myapi_test_node_access']['update:12'] = FALSE;

    $form = $this->buildForm($this->appPayment());
    $this->clearCondominium();

    $markup = $form['myapi_billing']['condominium_notice']['#markup'];
    $this->assertStringContainsString('saldrá sin: Logo. Son datos del condominio Torres &lt;b&gt;del&lt;/b&gt; Parque.', $markup);
    $this->assertStringNotContainsString('<a ', $markup);
  }

  public function testNoNoticeWhenTheCondominiumIsComplete() {
    $logo = tempnam(sys_get_temp_dir(), 'myapi_logo');
    file_put_contents($logo, base64_decode(MYAPI_TEST_PNG_BASE64));
    try {
      $this->seedCondominium(['field_logo' => [LANGUAGE_NONE => [['fid' => 77]]]]);
      myapi_test_file_seed([77 => ['fid' => 77, 'uri' => $logo]]);

      $form = $this->buildForm($this->appPayment());
    }
    finally {
      @unlink($logo);
      $this->clearCondominium();
    }

    $this->assertArrayNotHasKey('condominium_notice', $form['myapi_billing']);
  }

  public function testNoNoticeOnANewPaymentWithoutAUnitOrWithAReceipt() {
    $this->seedCondominium();

    $new = $this->appPayment();
    unset($new->nid);
    $new_form = $this->buildForm($new);

    $no_unit_form = $this->buildForm($this->node());

    myapi_test_db_seed([
      'myapi_payment_receipts' => [
        ['id' => 3, 'payment_nid' => 500, 'version' => 1, 'status' => 'generated', 'billing_snapshot' => json_encode(self::VALUES)],
      ],
    ]);
    $receipt_form = $this->buildForm($this->appPayment());
    $this->clearCondominium();

    foreach (['new' => $new_form, 'no unit' => $no_unit_form, 'receipt' => $receipt_form] as $case => $form) {
      $this->assertArrayNotHasKey('condominium_notice', $form['myapi_billing'], $case);
    }
  }

  public function testAFailureBuildingTheNoticeIsLoggedAndTheFormStillBuilds() {
    // A title that cannot be turned into a string breaks the notice.
    $this->seedCondominium(['title' => new stdClass()]);

    $form = $this->buildForm($this->appPayment());
    $this->clearCondominium();

    $this->assertArrayNotHasKey('condominium_notice', $form['myapi_billing']);
    $this->assertEditable($form);
    $this->assertArrayHasKey('prefill', $form['myapi_billing']);
    $texts = array_column($GLOBALS['myapi_test_watchdog'], 'text');
    $this->assertCount(1, preg_grep('/Condominium receipt notice failed for payment 500/', $texts));
  }

  public function testNoNoticeWhenTheUnitOrItsCondominiumDoesNotLoad() {
    myapi_test_node_seed();
    $unit_missing = $this->buildForm($this->appPayment());

    myapi_test_node_seed([
      700 => ['nid' => 700, 'type' => 'vivienda', 'field_condominio' => [LANGUAGE_NONE => [['target_id' => 12]]]],
    ]);
    $condominium_missing = $this->buildForm($this->appPayment());
    $this->clearCondominium();

    $this->assertArrayNotHasKey('condominium_notice', $unit_missing['myapi_billing']);
    $this->assertArrayNotHasKey('condominium_notice', $condominium_missing['myapi_billing']);
  }

  /* -------------------------------------------------------------------------
   * The validation.
   * ---------------------------------------------------------------------- */

  private function validate(array $billing = NULL, $nid = NULL) {
    $GLOBALS['myapi_test_form_errors'] = [];
    $node = (object) ['type' => 'pagos'];
    if ($nid !== NULL) {
      $node->nid = $nid;
    }
    if ($billing !== NULL) {
      $node->myapi_billing = $billing;
    }
    $form = [];
    $form_state = [];
    myapi_payment_billing_validate($node, $form, $form_state);
    return $GLOBALS['myapi_test_form_errors'];
  }

  public function testAnEmptyBlockIsValidAndWritesNoRow() {
    $this->assertSame([], $this->validate($this->emptyBlock()));
    $this->assertSame([], $this->validate(array_fill_keys(array_keys(self::VALUES), "  \t")), 'blanks count as empty');

    myapi_payment_billing_save_from_node($this->node($this->emptyBlock()));
    $this->assertSame([], $this->rows());
  }

  public function testSixValidValuesAreValid() {
    $this->assertSame([], $this->validate(self::VALUES));
    $this->assertSame([], $this->validate(array_replace(self::VALUES, ['document_number' => '0102030405001'])), 'a 13-digit RUC');
  }

  public function testWithOneFieldFilledEachOfTheOtherFiveGetsItsError() {
    foreach (array_keys(self::VALUES) as $filled) {
      $block = $this->emptyBlock();
      $block[$filled] = self::VALUES[$filled];

      $errors = $this->validate($block);

      $expected = [];
      foreach (array_keys(self::VALUES) as $key) {
        if ($key !== $filled) {
          $expected[] = 'myapi_billing][' . $key;
        }
      }
      $this->assertSame($expected, array_keys($errors), "only $filled filled");
      foreach ($errors as $message) {
        $this->assertStringContainsString('es obligatorio', $message);
      }
    }
  }

  /**
   * @dataProvider invalidValues
   */
  public function testEachRuleRaisesAnErrorOnItsField($key, $value) {
    $errors = $this->validate(array_replace(self::VALUES, [$key => $value]));

    $this->assertSame(['myapi_billing][' . $key], array_keys($errors));
  }

  public static function invalidValues() {
    return [
      'a 9-digit cédula'        => ['document_number', '010203040'],
      'a cédula with a dash'    => ['document_number', '010203040-5'],
      'an invalid email'        => ['email', 'rosa@'],
      'a phone with letters'    => ['phone', '099ABC4567'],
      'a too short phone'       => ['phone', '099123'],
      'a first name with emoji' => ['first_name', 'Rosa 😀'],
      'a last name with emoji'  => ['last_name', 'Vera 😀'],
      'an address with emoji'   => ['address', 'Calle 😀'],
      'a too long first name'   => ['first_name', str_repeat('a', 129)],
      'a too long address'      => ['address', str_repeat('a', 256)],
    ];
  }

  public function testATooLongValueSaysTheLimit() {
    $errors = $this->validate(array_replace(self::VALUES, ['first_name' => str_repeat('a', 129)]));

    $this->assertSame('Nombres: máximo 128 caracteres.', $errors['myapi_billing][first_name']);
  }

  public function testWithoutTheBlockNothingIsValidated() {
    $this->assertSame([], $this->validate(NULL));
  }

  public function testAPaymentWithReceiptIsNotValidated() {
    myapi_test_db_seed(['myapi_payment_receipts' => [['id' => 3, 'payment_nid' => 500, 'status' => 'generated']]]);

    $this->assertSame([], $this->validate(['first_name' => 'Solo'] + $this->emptyBlock(), 500));
    $this->assertNotSame([], $this->validate(['first_name' => 'Solo'] + $this->emptyBlock(), 501), 'another payment still is');
  }

  /* -------------------------------------------------------------------------
   * The prefill.
   * ---------------------------------------------------------------------- */

  const UNIT = 2873;
  const OTHER_UNIT = 2874;
  const CONDOMINIUM = 12;
  const OTHER_CONDOMINIUM = 13;

  private function unitPayment($payment_nid, $unit_nid) {
    return ['entity_id' => (string) $payment_nid, 'entity_type' => 'node', 'bundle' => 'pagos', 'deleted' => '0', 'field_vivienda_target_id' => (string) $unit_nid];
  }

  private function receiptRow($id, $payment_nid, $created, $status, array $values) {
    return ['id' => $id, 'payment_nid' => $payment_nid, 'version' => 1, 'created' => $created, 'status' => $status, 'billing_snapshot' => json_encode($values)];
  }

  private function value($first_name) {
    return array_replace(self::VALUES, ['first_name' => $first_name]);
  }

  /**
   * Unit 2873 (condominium 12) has three payments with receipts: an old one,
   * the newest which is voided, and a newer valid one. Unit 2874 (condominium
   * 13) has one.
   */
  private function seedPrefill() {
    myapi_test_static_reset();
    myapi_test_db_seed([
      'field_data_field_vivienda' => [
        $this->unitPayment(600, self::UNIT),
        $this->unitPayment(601, self::UNIT),
        $this->unitPayment(602, self::UNIT),
        $this->unitPayment(700, self::OTHER_UNIT),
      ],
      'myapi_payment_receipts' => [
        $this->receiptRow(1, 600, 1000, 'generated', $this->value('Old')),
        $this->receiptRow(2, 601, 3000, 'voided', $this->value('Voided')),
        $this->receiptRow(3, 602, 2000, 'failed', $this->value('Latest')),
        $this->receiptRow(4, 700, 5000, 'generated', $this->value('Other unit')),
      ],
      'field_data_field_condominio' => [
        ['entity_id' => (string) self::UNIT, 'entity_type' => 'node', 'deleted' => '0', 'field_condominio_target_id' => (string) self::CONDOMINIUM],
        ['entity_id' => (string) self::OTHER_UNIT, 'entity_type' => 'node', 'deleted' => '0', 'field_condominio_target_id' => (string) self::OTHER_CONDOMINIUM],
      ],
    ]);
  }

  private function buildingAdmin() {
    return (object) [
      'uid'   => 88,
      'roles' => [2 => 'authenticated user', 9 => 'administrador edificio'],
      'field_condominio_admin' => [LANGUAGE_NONE => [['target_id' => self::CONDOMINIUM]]],
    ];
  }

  public function testThePrefillIsTheLatestReceiptThatIsNotVoided() {
    $this->seedPrefill();

    $this->assertSame($this->value('Latest'), myapi_payment_billing_last_snapshot(self::UNIT, $GLOBALS['user']));
    $this->assertSame($this->value('Other unit'), myapi_payment_billing_last_snapshot(self::OTHER_UNIT, $GLOBALS['user']));
  }

  public function testOnlyAVoidedReceiptMeansNoPrefill() {
    myapi_test_db_seed([
      'field_data_field_vivienda' => [$this->unitPayment(601, self::UNIT)],
      'myapi_payment_receipts'    => [$this->receiptRow(2, 601, 3000, 'voided', $this->value('Voided'))],
    ]);

    $this->assertNull(myapi_payment_billing_last_snapshot(self::UNIT, $GLOBALS['user']));
  }

  public function testWithoutReceiptsThePrefillIsNull() {
    myapi_test_db_seed(['field_data_field_vivienda' => [$this->unitPayment(600, self::UNIT)]]);
    $this->assertNull(myapi_payment_billing_last_snapshot(self::UNIT, $GLOBALS['user']));

    myapi_test_db_seed();
    $this->assertNull(myapi_payment_billing_last_snapshot(self::UNIT, $GLOBALS['user']), 'a unit without payments');
    $this->assertNull(myapi_payment_billing_last_snapshot(0, $GLOBALS['user']), 'no unit');
  }

  public function testABuildingAdminGetsTheUnitsOfTheirCondominiumsOnly() {
    $this->seedPrefill();
    $admin = $this->buildingAdmin();

    $this->assertSame($this->value('Latest'), myapi_payment_billing_last_snapshot(self::UNIT, $admin));
    $this->assertNull(myapi_payment_billing_last_snapshot(self::OTHER_UNIT, $admin));
    myapi_test_static_reset();
  }

  public function testTheBlockOfAPaymentWithoutReceiptHasThePrefillButton() {
    $form_state = [];
    $form = ['#node' => (object) ['type' => 'pagos']];
    myapi_payment_billing_form_alter($form, $form_state);

    $button = $form['myapi_billing']['prefill'];
    $this->assertSame('myapi_payment_billing_prefill_ajax', $button['#ajax']['callback']);
    $this->assertSame([], $button['#submit'], 'it never saves the payment');
    $this->assertSame([['field_vivienda']], $button['#limit_validation_errors']);
    $this->assertSame(['myapi_billing_prefill'], $button['#parents'], 'outside the six values');
    $this->assertArrayHasKey('myapi:includes/myapi.payment_billing.inc', $form_state['build_info']['files']);
  }

  public function testTheBlockKeepsTheFieldsetProcessAndAddsTheGuardLast() {
    $form_state = [];
    $form = ['#node' => (object) ['type' => 'pagos']];
    myapi_payment_billing_form_alter($form, $form_state);

    $this->assertSame(
      ['form_process_fieldset', 'ajax_process_form', 'myapi_payment_billing_process_block'],
      $form['myapi_billing']['#process']
    );
  }

  /**
   * The hide_submit case: a regular "Guardar" POST that also carries the
   * prefill button's value must not be taken as a prefill.
   */
  public function testARegularPostDropsThePrefillValue() {
    $value = 'Usar los datos del último comprobante de esta vivienda';
    foreach ([
      'Guardar with the leftover hidden input' => ['op' => 'Guardar', 'myapi_billing_prefill' => $value],
      'prefill alone, not through AJAX'       => ['myapi_billing_prefill' => $value],
      'another AJAX button (file upload)'     => ['_triggering_element_name' => 'field_archivo_und_0_upload_button', 'myapi_billing_prefill' => $value],
    ] as $case => $input) {
      $form_state = ['input' => $input];
      $element = ['#type' => 'fieldset'];

      $this->assertSame($element, myapi_payment_billing_process_block($element, $form_state), $case);
      $this->assertArrayNotHasKey('myapi_billing_prefill', $form_state['input'], $case);
      if (isset($input['op'])) {
        $this->assertSame('Guardar', $form_state['input']['op'], "$case: Guardar is left alone");
      }
    }
  }

  public function testTheAjaxPrefillKeepsItsValue() {
    $value = 'Usar los datos del último comprobante de esta vivienda';
    $form_state = ['input' => ['_triggering_element_name' => 'myapi_billing_prefill', 'myapi_billing_prefill' => $value]];

    myapi_payment_billing_process_block(['#type' => 'fieldset'], $form_state);

    $this->assertSame($value, $form_state['input']['myapi_billing_prefill']);
  }

  public function testTheDisabledBlockHasNoPrefillButton() {
    myapi_test_db_seed(['myapi_payment_receipts' => [$this->receiptRow(3, 500, 1, 'generated', self::VALUES)]]);

    $form = $this->buildForm($this->node());

    $this->assertArrayNotHasKey('prefill', $form['myapi_billing']);
    $this->assertArrayNotHasKey('prefill_message', $form['myapi_billing']);
  }

  public function testThePrefillCallbackFillsTheSixInputs() {
    $this->seedPrefill();
    $form_state = ['values' => ['field_vivienda' => [LANGUAGE_NONE => [['target_id' => (string) self::UNIT]]]]];

    $result = myapi_payment_billing_prefill_ajax([], $form_state);

    $this->assertSame('ajax', $result['#type']);
    $invokes = array_values(array_filter($result['#commands'], function ($command) {
      return $command['command'] === 'invoke';
    }));
    $this->assertCount(6, $invokes);
    $filled = [];
    foreach ($invokes as $command) {
      $this->assertSame('val', $command['method']);
      $this->assertSame(1, preg_match('/^input\[name="myapi_billing\[(\w+)\]"\]$/', $command['selector'], $match));
      $filled[$match[1]] = $command['arguments'][0];
    }
    $this->assertSame($this->value('Latest'), $filled);
    $this->assertSame([], myapi_test_db_writes(), 'nothing is saved');
  }

  public function testWithoutUnitOrReceiptsTheBlockIsLeftAndAMessageShown() {
    $this->seedPrefill();

    foreach ([
      'no unit'       => [[], 'Elija primero la vivienda'],
      'no receipts'   => [['field_vivienda' => [LANGUAGE_NONE => [['target_id' => '9999']]]], 'no tiene comprobantes'],
    ] as $case => [$values, $text]) {
      $commands = myapi_payment_billing_prefill_ajax([], ['values' => $values])['#commands'];

      $this->assertCount(1, $commands, $case);
      $this->assertSame('html', $commands[0]['method'], $case);
      $this->assertSame('#myapi-billing-prefill-message', $commands[0]['selector'], $case);
      $this->assertStringContainsString($text, $commands[0]['data'], $case);
    }
  }

  /* -------------------------------------------------------------------------
   * The glue in myapi.module.
   * ---------------------------------------------------------------------- */

  public function testTheModuleWiresTheBlockAndItsValidation() {
    require_once __DIR__ . '/../../myapi.module';
    myapi_test_db_seed(['myapi_payment_billing_data' => [$this->storedRow(self::VALUES)]]);

    $form = ['#node' => $this->node()];
    $form_state = [];
    myapi_form_pagos_node_form_alter($form, $form_state, 'pagos_node_form');
    $this->assertSame(self::VALUES, $this->blockValues($form));

    $GLOBALS['myapi_test_form_errors'] = [];
    $node = $this->node(['first_name' => 'Solo'] + $this->emptyBlock());
    myapi_node_validate($node, $form, $form_state);
    $this->assertCount(5, $GLOBALS['myapi_test_form_errors']);
  }

}
