<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../myapi.module';
require_once __DIR__ . '/../../includes/myapi.payment_receipt.inc';
require_once __DIR__ . '/../../includes/myapi.payment_receipt_access.inc';
require_once __DIR__ . '/../../includes/myapi.payment_receipt_void.inc';
require_once __DIR__ . '/../../includes/myapi.payment_workflow.inc';
require_once __DIR__ . '/../../includes/myapi.onesignal.inc';
require_once __DIR__ . '/../../includes/myapi.notification.inc';

/**
 * Unit tests for the voiding of a payment receipt (SPEC 145).
 *
 * myapi_payment_receipt_void() marks the current receipt of a cancelled
 * payment 'voided', clears its pdf_fid and enqueues it for the worker that
 * renders the watermarked PDF. It runs from hook_node_update() on any
 * "* -> Anulado" update, whether or not the save opted out of the "Pago
 * anulado" notification, and it never lets an exception reach node_save().
 */
class PaymentReceiptVoidTest extends TestCase {

  const PAYMENT = 9876;
  const UNIT = 700;
  const CONDOMINIUM = 42;
  const RECEIPT = 812;

  protected function setUp(): void {
    myapi_test_db_seed();
    myapi_test_db_fail_writes();
    myapi_test_db_fail_reads();
    myapi_test_queue_reset();
    myapi_test_node_seed();
    $GLOBALS['myapi_test_db_writes'] = [];
    $GLOBALS['myapi_test_watchdog'] = [];
    $GLOBALS['myapi_test_users'] = [
      15 => ['uid' => 15, 'mail' => 'ana@example.com', 'status' => 1],
    ];
  }

  protected function tearDown(): void {
    myapi_test_db_seed();
    myapi_test_db_fail_writes();
    myapi_test_db_fail_reads();
    myapi_test_queue_reset();
    myapi_test_node_seed();
    $GLOBALS['myapi_test_db_writes'] = [];
    $GLOBALS['myapi_test_watchdog'] = [];
    unset($GLOBALS['myapi_test_users']);
  }

  private function row(array $overrides = []) {
    return $overrides + [
      'id'               => self::RECEIPT,
      'condominium_nid'  => self::CONDOMINIUM,
      'number'           => 277,
      'version'          => 1,
      'payment_nid'      => self::PAYMENT,
      'billing_data_id'  => NULL,
      'payer_uid'        => 15,
      'billing_snapshot' => '{}',
      'security_code'    => 'K7M2AAAAAAAAAAAAAAAB',
      'pdf_fid'          => 77,
      'status'           => 'generated',
      'created'          => 1750000000,
    ];
  }

  private function seed(array $receipts) {
    myapi_test_node_seed([
      self::UNIT => [
        'nid'    => self::UNIT,
        'type'   => 'vivienda',
        'status' => 1,
        'field_condominio' => [LANGUAGE_NONE => [['target_id' => self::CONDOMINIUM]]],
      ],
    ]);
    myapi_test_db_seed([
      'myapi_payment_receipts' => $receipts,
      'myapi_notifications'    => [],
    ]);
  }

  /**
   * The 'pagos' node of an update from $previous to $status.
   */
  private function payment($status = 'Anulado', $previous = 'Completado') {
    $node = (object) [
      'nid'  => self::PAYMENT,
      'type' => 'pagos',
      'uid'  => 15,
      'field_vivienda'    => [LANGUAGE_NONE => [['target_id' => self::UNIT]]],
      'field_valor'       => [LANGUAGE_NONE => [['value' => '125.50']]],
      'field_referencia'  => [LANGUAGE_NONE => [['value' => '000123']]],
      'field_estado_pago' => [LANGUAGE_NONE => [['value' => $status]]],
    ];
    if ($previous !== NULL) {
      $node->original = clone $node;
      $node->original->field_estado_pago[LANGUAGE_NONE][0]['value'] = $previous;
    }

    return $node;
  }

  private function rows() {
    $rows = [];
    foreach ($GLOBALS['myapi_test_db']['myapi_payment_receipts'] as $row) {
      $row = (array) $row;
      $rows[$row['id']] = $row;
    }

    return $rows;
  }

  private function queued() {
    return array_column(myapi_test_queue_items(MYAPI_PAYMENT_RECEIPT_QUEUE), 'data');
  }

  private function notificationTypes() {
    $types = [];
    foreach (myapi_test_db_writes('myapi_notifications') as $write) {
      foreach ($write['rows'] ?? [] as $row) {
        $types[] = $row['type'];
      }
    }

    return $types;
  }

  /* -------------------------------------------------------------------------
   * myapi_payment_receipt_void().
   * ---------------------------------------------------------------------- */

  /** @dataProvider provideVoidableStatus */
  public function testAVoidableReceiptIsVoidedLosesItsPdfAndIsEnqueued($status, $pdf_fid) {
    $this->seed([$this->row(['status' => $status, 'pdf_fid' => $pdf_fid])]);

    $this->assertTrue(myapi_payment_receipt_void($this->payment()));

    $row = $this->rows()[self::RECEIPT];
    $this->assertSame('voided', $row['status']);
    $this->assertNull($row['pdf_fid']);
    $this->assertSame(277, $row['number'], 'the number stays with the receipt');
    $this->assertSame('K7M2AAAAAAAAAAAAAAAB', $row['security_code']);
    $this->assertSame([['receipt_id' => self::RECEIPT, 'attempts' => 0]], $this->queued());
    $this->assertSame([], $GLOBALS['myapi_test_watchdog']);
  }

  public static function provideVoidableStatus() {
    return [
      'generated' => ['generated', 77],
      'pending'   => ['pending', NULL],
      'failed'    => ['failed', NULL],
    ];
  }

  public function testAPaymentWithoutReceiptWritesAndEnqueuesNothing() {
    $this->seed([]);

    $this->assertFalse(myapi_payment_receipt_void($this->payment('Anulado', 'Pendiente de verificar')));

    $this->assertSame([], myapi_test_db_writes('myapi_payment_receipts'));
    $this->assertSame([], $this->queued());
    $this->assertSame([], $GLOBALS['myapi_test_watchdog']);
  }

  /** @dataProvider provideFinalStatus */
  public function testAnAlreadyVoidedOrSupersededReceiptWritesAndEnqueuesNothing($status) {
    $this->seed([$this->row(['status' => $status])]);

    $this->assertFalse(myapi_payment_receipt_void($this->payment()));

    $this->assertSame($status, $this->rows()[self::RECEIPT]['status']);
    $this->assertSame(77, $this->rows()[self::RECEIPT]['pdf_fid']);
    $this->assertSame([], myapi_test_db_writes('myapi_payment_receipts'));
    $this->assertSame([], $this->queued());
  }

  public static function provideFinalStatus() {
    return [
      'voided'     => ['voided'],
      'superseded' => ['superseded'],
    ];
  }

  public function testOnlyTheCurrentVersionIsVoided() {
    $this->seed([
      $this->row(['status' => 'voided', 'pdf_fid' => 77]),
      $this->row(['id' => 813, 'version' => 2, 'security_code' => 'K7M2AAAAAAAAAAAAAAAC', 'pdf_fid' => 78]),
    ]);

    $this->assertTrue(myapi_payment_receipt_void($this->payment()));

    $rows = $this->rows();
    $this->assertSame('voided', $rows[813]['status']);
    $this->assertNull($rows[813]['pdf_fid']);
    $this->assertSame(77, $rows[self::RECEIPT]['pdf_fid'], 'the earlier voided version keeps its PDF');
    $this->assertSame([['receipt_id' => 813, 'attempts' => 0]], $this->queued());
  }

  public function testAnotherPaymentsReceiptIsNotTouched() {
    $this->seed([$this->row(['payment_nid' => 1111])]);

    $this->assertFalse(myapi_payment_receipt_void($this->payment()));

    $this->assertSame('generated', $this->rows()[self::RECEIPT]['status']);
    $this->assertSame([], $this->queued());
  }

  public function testAWriteErrorDoesNotThrowAndIsLogged() {
    $this->seed([$this->row()]);
    myapi_test_db_fail_writes('myapi_payment_receipts');

    $this->assertFalse(myapi_payment_receipt_void($this->payment()));

    $this->assertSame([], $this->queued());
    $this->assertCount(1, $GLOBALS['myapi_test_watchdog']);
    $this->assertSame(WATCHDOG_ERROR, $GLOBALS['myapi_test_watchdog'][0]['severity']);
    $this->assertStringContainsString('not voided', $GLOBALS['myapi_test_watchdog'][0]['text']);
  }

  public function testAReadErrorDoesNotThrowAndIsLogged() {
    $this->seed([$this->row()]);
    myapi_test_db_fail_reads('myapi_payment_receipts');

    $this->assertFalse(myapi_payment_receipt_void($this->payment()));

    $this->assertSame([], $this->queued());
    $this->assertSame(WATCHDOG_ERROR, $GLOBALS['myapi_test_watchdog'][0]['severity']);
  }

  /* -------------------------------------------------------------------------
   * hook_node_update().
   * ---------------------------------------------------------------------- */

  public function testABackOfficeCancellationVoidsTheReceiptAndNotifies() {
    $this->seed([$this->row()]);

    myapi_node_update($this->payment());

    $this->assertSame('voided', $this->rows()[self::RECEIPT]['status']);
    $this->assertCount(1, $this->queued());
    $this->assertSame(['payment_cancelled'], $this->notificationTypes());
  }

  public function testTheOptOutSaveVoidsTheReceiptButDoesNotNotify() {
    $this->seed([$this->row()]);
    $node = $this->payment();
    $node->myapi_skip_cancel_notification = TRUE;

    myapi_node_update($node);

    $this->assertSame('voided', $this->rows()[self::RECEIPT]['status']);
    $this->assertNull($this->rows()[self::RECEIPT]['pdf_fid']);
    $this->assertCount(1, $this->queued());
    $this->assertSame([], $this->notificationTypes(), 'the flag still silences the notification');
  }

  public function testTheAppCancellationOfAPendingPaymentHasNothingToVoid() {
    $this->seed([]);
    $node = $this->payment('Anulado', 'Pendiente de verificar');
    $node->myapi_skip_cancel_notification = TRUE;

    myapi_node_update($node);

    $this->assertSame([], myapi_test_db_writes('myapi_payment_receipts'));
    $this->assertSame([], $this->queued());
    $this->assertSame([], $this->notificationTypes());
  }

  public function testAnUpdateThatLeavesThePaymentCancelledVoidsNothing() {
    $this->seed([$this->row()]);

    myapi_node_update($this->payment('Anulado', 'Anulado'));

    $this->assertSame('generated', $this->rows()[self::RECEIPT]['status']);
    $this->assertSame([], $this->queued());
  }

  public function testAnUpdateToAnotherStatusVoidsNothing() {
    $this->seed([$this->row()]);

    myapi_node_update($this->payment('Completado', 'Completado'));

    $this->assertSame('generated', $this->rows()[self::RECEIPT]['status']);
    $this->assertSame([], $this->queued());
  }

  public function testAFailingVoidDoesNotStopTheNotification() {
    $this->seed([$this->row()]);
    myapi_test_db_fail_writes('myapi_payment_receipts');

    myapi_node_update($this->payment());

    $this->assertSame('generated', $this->rows()[self::RECEIPT]['status']);
    $this->assertSame(['payment_cancelled'], $this->notificationTypes());
  }

}
