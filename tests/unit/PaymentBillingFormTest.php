<?php

use PHPUnit\Framework\TestCase;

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
    $GLOBALS['myapi_test_db_writes'] = [];
    $GLOBALS['myapi_test_watchdog'] = [];
    $this->user = $GLOBALS['user'] ?? NULL;
    $GLOBALS['user'] = (object) ['uid' => 42, 'roles' => [2 => 'authenticated user']];
  }

  protected function tearDown(): void {
    myapi_test_db_seed();
    myapi_test_db_fail_writes();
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
    $this->assertSame(array_keys(self::VALUES), array_values(array_filter(array_keys($form['myapi_billing']), function ($key) {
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
