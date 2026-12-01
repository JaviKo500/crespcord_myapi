<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/myapi.payment_receipt.inc';

/**
 * Unit tests for the payment receipt emission (SPEC 140).
 *
 * The billing snapshot is the first piece: the six keys a receipt freezes,
 * taken from the payer's active billing row when there is one and from the
 * profile otherwise.
 */
class PaymentReceiptIssueTest extends TestCase {

  const SNAPSHOT_KEYS = ['first_name', 'last_name', 'document_number', 'email', 'address', 'phone'];

  protected function setUp(): void {
    myapi_test_db_seed();
    unset($GLOBALS['myapi_test_profile_fields']);
    $GLOBALS['myapi_test_users'] = [
      15 => ['uid' => 15, 'mail' => 'ana@example.com', 'status' => 1],
    ];
  }

  protected function tearDown(): void {
    myapi_test_db_seed();
    unset($GLOBALS['myapi_test_profile_fields'], $GLOBALS['myapi_test_users']);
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

  public function testSnapshotFromAnEmptyProfileIsStillSixStrings() {
    $GLOBALS['myapi_test_users'] = [];

    $result = myapi_payment_receipt_billing_snapshot(15, 700);

    $this->assertNull($result['billing_data_id']);
    $this->assertSame(array_fill_keys(self::SNAPSHOT_KEYS, ''), $result['snapshot']);
    $this->assertSixStringKeys($result['snapshot']);
  }

}
