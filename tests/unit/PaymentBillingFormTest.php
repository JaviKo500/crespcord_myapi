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

  public function testAWriteFailureIsLoggedAndSwallowed() {
    myapi_test_db_fail_writes('myapi_payment_billing_data');

    myapi_payment_billing_save_from_node($this->node(self::VALUES));

    $this->assertCount(1, $GLOBALS['myapi_test_watchdog']);
    $this->assertStringContainsString('500', $GLOBALS['myapi_test_watchdog'][0]['text']);
  }

}
