<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/myapi.i18n.inc';
require_once __DIR__ . '/../../includes/myapi.unit_access.inc';
require_once __DIR__ . '/../../includes/myapi.onesignal.inc';
require_once __DIR__ . '/../../includes/myapi.notification.inc';
require_once __DIR__ . '/../../includes/myapi.fee_notification.inc';

/**
 * Unit tests for myapi_fee_notify_issued() (SPEC 28, texts of SPEC 154).
 *
 * The notice a resident gets when a fee ('recibo') or an extra fee
 * ('alicuota_extra') of their unit is issued. Its words moved to the
 * catalogue in SPEC 154 so the notice exists in English too, and the rule of
 * that move is what this class pins: THE SPANISH DID NOT CHANGE A LETTER, and
 * the English carries the same unit and the same amount.
 */
class FeeNotificationTest extends TestCase {

  const FEE = 801;
  const UNIT = 45;
  const CONDOMINIUM = 12;
  const OCCUPANT = 7;

  protected function setUp(): void {
    myapi_test_db_seed();
    myapi_test_db_fail_writes();
    myapi_test_node_seed();
    myapi_test_queue_reset();
    myapi_test_static_reset();
    $GLOBALS['myapi_test_db_writes'] = [];
  }

  protected function tearDown(): void {
    myapi_test_db_seed();
    myapi_test_node_seed();
    myapi_test_queue_reset();
    myapi_test_static_reset();
  }

  /**
   * A unit of a condominium with one occupant, and nothing written yet.
   */
  private function seedUnit() {
    $unit = (object) ['nid' => self::UNIT, 'type' => 'vivienda', 'status' => 1, 'title' => 'A-101'];
    $unit->field_condominio[LANGUAGE_NONE][0]['target_id'] = self::CONDOMINIUM;

    myapi_test_node_seed([self::UNIT => $unit]);
    myapi_test_db_seed([
      'field_data_field_ocupante' => [
        ['entity_id' => (string) self::UNIT, 'field_ocupante_target_id' => (string) self::OCCUPANT, 'deleted' => '0', 'entity_type' => 'node'],
      ],
      'field_data_field_ocupantes' => [],
    ]);
    $GLOBALS['myapi_test_db_writes'] = [];
  }

  /**
   * A fee node of the given type with its amount in the field of that type.
   */
  private function fee($type, $amount) {
    $node = (object) ['nid' => self::FEE, 'type' => $type, 'status' => 1, 'title' => 'Fee'];
    $node->field_vivienda[LANGUAGE_NONE][0]['target_id'] = self::UNIT;
    $field = $type === 'recibo' ? 'field_total_mes' : 'field_valor_extra';
    $node->{$field}[LANGUAGE_NONE][0]['value'] = $amount;

    return $node;
  }

  private function insertedRow() {
    $writes = myapi_test_db_writes('myapi_notifications');
    $this->assertNotEmpty($writes, 'the notice was written');

    return $writes[0]['rows'][0];
  }

  private function queuedPush() {
    return myapi_test_queue_items(MYAPI_ONESIGNAL_QUEUE)[0]['data'];
  }

  /**
   * type => [node type, Spanish title, Spanish body, English title, English body].
   */
  private function cases() {
    return [
      MYAPI_NOTIFICATION_TYPE_RECEIPT_SENT => [
        'node'     => 'recibo',
        'title'    => 'Nueva alícuota generada',
        'body'     => "Nueva alícuota registrada para A-101\nValor total: 1,234.50",
        'title_en' => 'New fee issued',
        'body_en'  => "New fee recorded for A-101\nTotal amount: 1,234.50",
      ],
      MYAPI_NOTIFICATION_TYPE_EXTRA_FEE_SENT => [
        'node'     => 'alicuota_extra',
        'title'    => 'Nueva alícuota extra generada',
        'body'     => "Nueva alícuota extra registrada para A-101\nValor total: 1,234.50",
        'title_en' => 'New extra fee issued',
        'body_en'  => "New extra fee recorded for A-101\nTotal amount: 1,234.50",
      ],
    ];
  }

  /**
   * THE SPANISH DID NOT MOVE: the exact title and body both notices had
   * before SPEC 154, in the row and in the push, addressed to the occupant.
   */
  public function testBothNoticesKeepTheirSpanishTextByteForByte() {
    foreach ($this->cases() as $type => $case) {
      $this->seedUnit();
      myapi_test_queue_reset();
      myapi_test_static_reset();

      myapi_fee_notify_issued($this->fee($case['node'], '1234.5'));

      $row = $this->insertedRow();
      $this->assertSame($type, $row['type']);
      $this->assertSame(self::OCCUPANT, $row['uid'], $type);
      $this->assertSame(self::UNIT, $row['unit_id'], $type);
      $this->assertSame(self::CONDOMINIUM, $row['condominium_id'], $type);
      $this->assertSame($case['title'], $row['title'], $type);
      $this->assertSame($case['body'], $row['body'], $type);

      $push = $this->queuedPush();
      $this->assertSame($case['title'], is_array($push['title']) ? $push['title']['es'] : $push['title'], $type);
      $this->assertSame($case['body'], is_array($push['body']) ? $push['body']['es'] : $push['body'], $type);
    }
  }

  /**
   * The English of both notices: same unit, same amount, stored in the row
   * and sent in the push next to the Spanish.
   */
  public function testBothNoticesHaveTheirEnglishText() {
    foreach ($this->cases() as $type => $case) {
      $this->seedUnit();
      myapi_test_queue_reset();
      myapi_test_static_reset();

      myapi_fee_notify_issued($this->fee($case['node'], '1234.5'));

      $row = $this->insertedRow();
      $this->assertSame($case['title_en'], $row['title_en'], $type);
      $this->assertSame($case['body_en'], $row['body_en'], $type);

      $push = $this->queuedPush();
      $this->assertSame(['es' => $case['title'], 'en' => $case['title_en']], $push['title'], $type);
      $this->assertSame(['es' => $case['body'], 'en' => $case['body_en']], $push['body'], $type);
    }
  }

  /**
   * A fee whose unit no longer loads still has a well-formed text in both
   * languages (empty unit name) and, with nobody to tell, writes nothing.
   */
  public function testAFeeWithoutAUnitWritesNothing() {
    $node = (object) ['nid' => self::FEE, 'type' => 'recibo', 'status' => 1, 'title' => 'Fee'];

    myapi_fee_notify_issued($node);

    $this->assertSame([], myapi_test_db_writes('myapi_notifications'));
    $this->assertSame([], myapi_test_queue_items(MYAPI_ONESIGNAL_QUEUE));
  }

}
